<?php
/**
 * 授權碼生命週期 × WooCommerce 訂單儲存方式
 *
 * lc_id 在 HPOS 關閉同步時只存在 HPOS 的 meta 表，用 get_post_meta() 讀會讀不到或讀到舊值。
 * 每個案例都走真實的訂閱狀態轉換與 ActionScheduler，只模擬 CloudServer 回應。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use J7\Powerhouse\Domains\Subscription\Shared\Enums\Action;
use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Domains\LC\Core\Api;
use J7\PowerPartner\Domains\LC\Services\ExpireHandler;

/**
 * @group lc
 * @group hpos
 */
class LcOrderStorageTest extends TestCase {

	private const LEGACY    = 'legacy';
	private const HPOS_SYNC = 'hpos_sync';
	private const HPOS_ONLY = 'hpos_only';

	private const EXPIRE_HOOK = 'power_partner/3.1.0/lc/expire';

	/** @var string 目前模擬的訂單儲存方式 */
	private string $storage = self::LEGACY;

	/** @var array<int, array{0: string, 1: array<int, string>}> 送往 CloudServer 的授權碼請求 [動作, ids] */
	private array $requests = [];

	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();

		\update_option( Connect::PARTNER_ID_OPTION_NAME, '777' );
		if ( ! \has_action( self::EXPIRE_HOOK ) ) {
			ExpireHandler::register();
		}

		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => self::LEGACY === $this->storage ? 'no' : 'yes' );
		\add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => self::HPOS_SYNC === $this->storage ? 'yes' : 'no' );
		\add_filter( 'pre_wp_mail', '__return_false' );
		// WCS 不允許 expired 直接恢復；放行才能驗證「到期後恢復」
		\add_filter( 'woocommerce_can_subscription_be_updated_to_pending-cancel', '__return_true' );
		\add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( str_contains( (string) $url, '/license-codes/' ) ) {
					$body = json_decode( (string) $args['body'], true );
					$ids  = $body['ids'] ?? [];
					sort( $ids );
					$this->requests[] = [ basename( (string) $url ), $ids ];
				}
				return [
					'headers'  => [],
					'body'     => '{}',
					'response' => [
						'code'    => 200,
						'message' => '',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);
	}

	/**
	 * @param array<int, string> $lc_ids 授權碼 id
	 * @return int 訂閱 id
	 */
	private function create_subscription( array $lc_ids ): int {
		$customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$order       = \wc_create_order( [ 'customer_id' => $customer_id ] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$subscription = \wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'customer_id'      => $customer_id,
			]
		);
		$this->assertInstanceOf( \WC_Subscription::class, $subscription );
		foreach ( $lc_ids as $lc_id ) {
			$subscription->add_meta_data( 'lc_id', $lc_id );
		}
		$subscription->update_dates( [ 'next_payment' => $this->days_later( 20 ) ] );
		$subscription->save();
		return $subscription->get_id();
	}

	/**
	 * 在傳統訂單表建立訂閱，再搬到 HPOS
	 *
	 * @param array<int, string> $lc_ids  授權碼 id
	 * @param string             $storage 搬移後的儲存方式
	 * @return int 訂閱 id
	 */
	private function create_migrated_subscription( array $lc_ids, string $storage ): int {
		$this->storage = self::LEGACY;
		$id            = $this->create_subscription( $lc_ids );
		\wc_get_container()->get( DataSynchronizer::class )->process_batch( [ $id ] );
		$this->storage = $storage;
		\wp_cache_flush();
		return $id;
	}

	private function days_later( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
	}

	private function subscription( int $id ): \WC_Subscription {
		$subscription = \wcs_get_subscription( $id );
		$this->assertInstanceOf( \WC_Subscription::class, $subscription );
		return $subscription;
	}

	/**
	 * 依序轉換狀態；RUN 代表 4 小時到了，執行停用排程
	 *
	 * @param int                $id    訂閱 id
	 * @param array<int, string> $steps 狀態或 RUN
	 */
	private function transition( int $id, array $steps ): void {
		foreach ( $steps as $step ) {
			if ( 'RUN' === $step ) {
				foreach ( array_keys( $this->pending() ) as $action_id ) {
					\ActionScheduler_QueueRunner::instance()->process_action( $action_id );
				}
				continue;
			}
			$subscription = $this->subscription( $id );
			$status       = $subscription->get_status();
			if ( 'pending-cancel' === $step && 'active' !== $status ) {
				$subscription->delete_date( 'end' );
				$subscription->save();
			}
			if ( 'active' === $step && 'pending-cancel' === $status ) {
				$subscription->update_dates( [ 'end' => $this->days_later( 40 ) ] );
				$subscription->save();
			}
			$subscription->update_status( $step );
			$this->assertSame( $step, $this->subscription( $id )->get_status() );
		}
	}

	/** 直接改資料庫的狀態，不觸發狀態轉換 */
	private function force_status( int $id, string $status ): void {
		global $wpdb;
		$db_status = 'trash' === $status ? $status : "wc-{$status}";
		$wpdb->update( $wpdb->posts, [ 'post_status' => $db_status ], [ 'ID' => $id ] );
		$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'status' => $db_status ], [ 'id' => $id ] );
		\wp_cache_flush();
		$this->assertSame( $status, $this->subscription( $id )->get_status() );
	}

	/** @return array<int, \ActionScheduler_Action> 等待中的停用排程 */
	private function pending(): array {
		return \as_get_scheduled_actions(
			[
				'hook'     => self::EXPIRE_HOOK,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			]
		);
	}

	/** @return array<int, string> 訂閱目前綁定的授權碼（排序後） */
	private function bound( int $id ): array {
		$ids = array_map( static fn( $meta ) => (string) $meta->value, array_values( $this->subscription( $id )->get_meta( 'lc_id', false ) ) );
		sort( $ids );
		return $ids;
	}

	private function notes( int $id ): string {
		return implode( "\n", array_map( static fn( $note ) => (string) $note->content, \wc_get_order_notes( [ 'order_id' => $id ] ) ) );
	}

	/** @return array<string, array{0: string, 1: array<int, string>, 2: array<int, array{0: string, 1: array<int, string>}>}> */
	public function provide_transitions(): array {
		$expire  = [ 'expire', [ '101', '102' ] ];
		$recover = [ 'recover', [ '101', '102' ] ];
		$paths   = [
			'保留'               => [ [ 'on-hold', 'RUN' ], [] ],
			'保留後恢復'         => [ [ 'on-hold', 'active', 'RUN' ], [] ],
			'待取消'             => [ [ 'pending-cancel', 'RUN' ], [] ],
			'待取消後恢復'       => [ [ 'pending-cancel', 'active', 'RUN' ], [ $recover ] ],
			'取消'               => [ [ 'cancelled', 'RUN' ], [ $expire ] ],
			'到期'               => [ [ 'expired', 'RUN' ], [ $expire ] ],
			'取消並停用後恢復'   => [ [ 'cancelled', 'RUN', 'pending-cancel', 'active', 'RUN' ], [ $expire, $recover ] ],
			'到期並停用後恢復'   => [ [ 'expired', 'RUN', 'pending-cancel', 'active', 'RUN' ], [ $expire, $recover ] ],
			'取消後排程執行前恢復' => [ [ 'cancelled', 'pending-cancel', 'active', 'RUN' ], [ $recover ] ],
		];

		$cases = [];
		foreach ( [ self::LEGACY, self::HPOS_SYNC, self::HPOS_ONLY ] as $storage ) {
			foreach ( $paths as $name => [ $steps, $expected ] ) {
				$cases[ "{$storage}：{$name}" ] = [ $storage, $steps, $expected ];
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider provide_transitions
	 * @param string             $storage  儲存方式
	 * @param array<int, string> $steps    狀態轉換
	 * @param array<mixed>       $expected 預期送出的請求
	 */
	public function test_各儲存方式的狀態轉換送出正確的授權碼請求( string $storage, array $steps, array $expected ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101', '102' ] );

		$this->transition( $id, $steps );

		$this->assertSame( $expected, $this->requests );
		$this->assertSame( [], $this->pending() );
	}

	/** @return array<string, array{0: string}> */
	public function provide_hpos(): array {
		return [
			'同步'     => [ self::HPOS_SYNC ],
			'關閉同步' => [ self::HPOS_ONLY ],
		];
	}

	/** @dataProvider provide_hpos */
	public function test_從傳統搬到HPOS的舊訂閱照常停用與重啟( string $storage ): void {
		$id = $this->create_migrated_subscription( [ '101', '102' ], $storage );

		$this->transition( $id, [ 'cancelled', 'RUN', 'pending-cancel', 'active' ] );

		$this->assertSame( [ [ 'expire', [ '101', '102' ] ], [ 'recover', [ '101', '102' ] ] ], $this->requests );
	}

	/** postmeta 停在搬移當下：101 已解綁不可停用，後來加綁的 103 要停用 */
	public function test_搬移後改過綁定時不停用已解綁的授權碼(): void {
		$id           = $this->create_migrated_subscription( [ '101', '102' ], self::HPOS_ONLY );
		$subscription = $this->subscription( $id );
		$subscription->delete_meta_data_value( 'lc_id', '101' );
		$subscription->add_meta_data( 'lc_id', '103' );
		$subscription->save();

		$this->transition( $id, [ 'cancelled', 'RUN', 'pending-cancel', 'active' ] );

		$this->assertSame( [ [ 'expire', [ '102', '103' ] ], [ 'recover', [ '102', '103' ] ] ], $this->requests );
	}

	/** @return array<string, array{0: string}> */
	public function provide_storages(): array {
		return [ '傳統' => [ self::LEGACY ] ] + $this->provide_hpos();
	}

	/** @dataProvider provide_storages */
	public function test_換綁後原訂閱解除綁定( string $storage ): void {
		$this->storage = $storage;
		$from          = $this->create_subscription( [ '201', '202' ] );
		$to            = $this->create_subscription( [ '301' ] );

		$result = Api::instance()->handle_bind_subscription(
			[
				'ids'             => [ '201' ],
				'subscription_id' => $to,
				'post_status'     => 'follow_subscription',
			]
		);

		$this->assertSame( 'available', $result['post_status'] );
		$this->assertSame( [ '202' ], $this->bound( $from ) );
		$this->assertSame( [ '201', '301' ], $this->bound( $to ) );

		// 重複綁到同一筆訂閱不會變成兩筆
		Api::instance()->handle_bind_subscription(
			[
				'ids'             => [ '201' ],
				'subscription_id' => $to,
				'post_status'     => 'follow_subscription',
			]
		);
		$this->assertSame( [ '201', '301' ], $this->bound( $to ) );
	}

	/** @dataProvider provide_storages */
	public function test_排程後才換綁的授權碼不會被停用( string $storage ): void {
		$this->storage = $storage;
		$from          = $this->create_subscription( [ '201' ] );
		$to            = $this->create_subscription( [] );

		$this->transition( $from, [ 'cancelled' ] );
		Api::instance()->handle_bind_subscription(
			[
				'ids'             => [ '201' ],
				'subscription_id' => $to,
				'post_status'     => 'follow_subscription',
			]
		);
		$this->transition( $from, [ 'RUN' ] );

		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '此訂閱沒有綁定授權碼', $this->notes( $from ) );
	}

	/** @dataProvider provide_storages */
	public function test_沒有可停用的授權碼時不送請求也不記成功( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [] );

		$this->transition( $id, [ 'cancelled', 'RUN' ] );

		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '未送出《過期》授權碼請求：此訂閱沒有綁定授權碼', $this->notes( $id ) );
		$this->assertStringNotContainsString( '《過期》授權碼 成功', $this->notes( $id ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_other_status(): array {
		$cases = [];
		foreach ( [ self::LEGACY, self::HPOS_SYNC, self::HPOS_ONLY ] as $storage ) {
			foreach ( [ 'active', 'on-hold', 'pending-cancel', 'pending', 'switched', 'trash', 'cancelled', 'expired' ] as $status ) {
				$cases[ "{$storage}：另一筆是 {$status}" ] = [ $storage, $status ];
			}
		}
		return $cases;
	}

	/**
	 * 舊版換綁留下的重複綁定：只有另一筆明確已取消或到期才停用
	 *
	 * @dataProvider provide_other_status
	 */
	public function test_仍綁在其他有效訂閱的授權碼不停用( string $storage, string $other_status ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101', '102' ] );
		$other_id      = $this->create_subscription( [ '101' ] );
		$this->force_status( $other_id, $other_status );

		$this->transition( $id, [ 'cancelled', 'RUN' ] );

		if ( in_array( $other_status, [ 'cancelled', 'expired' ], true ) ) {
			$this->assertSame( [ [ 'expire', [ '101', '102' ] ] ], $this->requests );
			return;
		}
		$this->assertSame( [ [ 'expire', [ '102' ] ] ], $this->requests );
		$notes = $this->notes( $id );
		$this->assertStringContainsString( "保留授權碼，未停用：#101（仍綁在其他有效訂閱 #{$other_id}）", $notes );
		$this->assertStringContainsString( '《過期》授權碼 成功（#102）', $notes );
	}

	/** @dataProvider provide_storages */
	public function test_全部授權碼都要保留時不送請求( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101' ] );
		$other_id      = $this->create_subscription( [ '101' ] );

		$this->transition( $id, [ 'cancelled', 'RUN' ] );
		$this->assertSame( [], $this->requests );
		$this->assertStringNotContainsString( '《過期》', $this->notes( $id ) );

		// 最後一筆有效訂閱也取消時才停用
		$this->transition( $other_id, [ 'cancelled', 'RUN' ] );
		$this->assertSame( [ [ 'expire', [ '101' ] ] ], $this->requests );
	}

	/** @dataProvider provide_storages */
	public function test_查不出其他綁定時不停用( string $storage ): void {
		global $wpdb;
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101' ] );
		$this->transition( $id, [ 'cancelled' ] );

		$break = static fn( $sql ) => str_contains( $sql, 'SELECT DISTINCT' ) && str_contains( $sql, 'lc_id' ) ? 'SELECT broken FROM no_such_table' : $sql;
		\add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		$this->transition( $id, [ 'RUN' ] );
		$wpdb->suppress_errors( $suppress );
		\remove_filter( 'query', $break );

		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '#101（無法確認是否綁在其他訂閱）', $this->notes( $id ) );
	}

	/** @dataProvider provide_storages */
	public function test_執行當下訂閱不是已取消或到期就不停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101' ] );

		$this->transition( $id, [ 'cancelled', 'pending-cancel', 'RUN' ] );

		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '未停用授權碼：訂閱目前不是已取消或已過期', $this->notes( $id ) );
	}

	/** @dataProvider provide_storages */
	public function test_取消後移到垃圾桶仍會停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101' ] );
		$this->transition( $id, [ 'cancelled' ] );
		// WCS 丟垃圾桶時會記下丟棄前的狀態
		$subscription = $this->subscription( $id );
		$subscription->update_meta_data( '_wp_trash_meta_status', 'wc-cancelled' );
		$subscription->save();
		$this->force_status( $id, 'trash' );

		$this->transition( $id, [ 'RUN' ] );

		$this->assertSame( [ [ 'expire', [ '101' ] ] ], $this->requests );
	}

	/** 舊版在 HPOS 關閉同步時排入的是空清單，更新後執行不可改讀目前綁定的授權碼 */
	public function test_更新前已排入的停用不會停用授權碼(): void {
		$this->storage = self::HPOS_ONLY;
		$id            = $this->create_subscription( [ '101', '102' ] );
		$this->force_status( $id, 'cancelled' );
		\as_schedule_single_action(
			time() + HOUR_IN_SECONDS,
			self::EXPIRE_HOOK,
			[
				[
					'lc_ids'          => [],
					'subscription_id' => $id,
				],
			]
		);

		$this->transition( $id, [ 'RUN' ] );

		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '#101, #102 狀態維持不變', $this->notes( $id ) );
	}

	/**
	 * Compatibility 升級時會以 from_status = 'cancelled' 重新觸發，讓舊的關站排程改用新 hook
	 *
	 * @dataProvider provide_storages
	 */
	public function test_升級時重新觸發的失敗事件不排入停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '101' ] );
		$this->force_status( $id, 'cancelled' );

		\do_action(
			Action::SUBSCRIPTION_FAILED->get_action_hook(),
			$this->subscription( $id ),
			[
				'from_status' => 'cancelled',
				'to_status'   => 'cancelled',
			]
		);

		$this->assertSame( [], $this->pending() );
	}

	/** 剛開啟同步、還沒回填 postmeta 的訂閱，原本不會停用，修正後也不可增加 */
	public function test_開啟同步但尚未回填時不增加停用(): void {
		$this->storage = self::HPOS_ONLY;
		$id            = $this->create_subscription( [ '101' ] );
		$this->storage = self::HPOS_SYNC;

		( new ExpireHandler( $this->subscription( $id ) ) )->schedule_single( time() );

		$args = array_values( $this->pending() )[0]->get_args();
		$this->assertSame( [], $args[0]['lc_ids'] );
	}

	/** 更新前已排程的停用（空清單、或順序不同）在恢復時要取消，且不可取消到別筆訂閱的 */
	public function test_恢復時取消舊版排程且不影響其他訂閱(): void {
		$this->storage = self::HPOS_ONLY;
		$id            = $this->create_subscription( [ '101', '102' ] );
		$other_id      = (int) ( $id . '0' );
		foreach ( [ [ [], $id ], [ [ '102', '101' ], $id ], [ [ '101' ], $other_id ] ] as [ $lc_ids, $subscription_id ] ) {
			\as_schedule_single_action(
				time() + HOUR_IN_SECONDS,
				self::EXPIRE_HOOK,
				[
					[
						'lc_ids'          => $lc_ids,
						'subscription_id' => $subscription_id,
					],
				]
			);
		}

		$this->transition( $id, [ 'pending-cancel', 'active' ] );

		$this->assertSame( [ [ 'recover', [ '101', '102' ] ] ], $this->requests );
		$left = array_values( array_map( static fn( $action ) => $action->get_args()[0]['subscription_id'], $this->pending() ) );
		$this->assertSame( [ $other_id ], $left );
	}

	public function test_重複的lc_id只送一次(): void {
		$this->storage = self::HPOS_ONLY;
		$id            = $this->create_subscription( [ '101', '101', '102' ] );

		$this->transition( $id, [ 'pending-cancel', 'active' ] );

		$this->assertSame( [ [ 'recover', [ '101', '102' ] ] ], $this->requests );
	}
}
