<?php
/**
 * 停用與恢復互相交錯、程序中斷、雲端回應不明（issue #62 審查）× WooCommerce 訂單儲存方式
 *
 * 模擬的主機端有自己的狀態：新架構排進佇列後才完成、同時只能做一件事；舊架構可以先逾時、之後才停下來。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Api\PowerCloudApiKey;
use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Domains\Site\Services\SiteDisabler;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;

/**
 * @group site
 * @group hpos
 */
class SiteStopStartTest extends TestCase {

	private const WPCD  = '5001';
	private const WPCD2 = '5002';
	// 雲端以 (int) 轉網站編號會變成 51234
	private const CLOUD = '51234a7b-0000-4000-8000-00000000000a';
	private const RETRY = 'power_partner/3.7.0/site/disable_retry';
	private const META  = '_pp_disable_site_state_';

	private string $storage = 'legacy';

	/** @var array<string, bool> 網站 id => 是否開著 */
	private array $open = [];

	/** @var array<string, string> 網站 id => 還沒做完的操作 */
	private array $jobs = [];

	/** @var array<int, string> 送到主機端的寫入請求，例如 "wpcd stop 5001" */
	private array $requests = [];

	/** @var array<int, array{0: int, 1: string}> 下幾次停用直接回這些，不執行 */
	private array $stop_replies = [];

	/** @var array<int, array{0: int, 1: string}> 下幾次啟用直接回這些，不執行 */
	private array $start_replies = [];

	/** @var array{0: int, 1: string}|null 舊架構停用先回這個，之後才停下來 */
	private ?array $late_reply = null;

	/** @var array<string, mixed> 新架構網站的額外欄位 */
	private array $site_extra = [];

	private bool $is_down = false;

	/** @var (callable(string): void)|null 主機端處理請求時同時發生的事 */
	private $meanwhile = null;

	private int $customer_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();

		\update_option( Connect::PARTNER_ID_OPTION_NAME, '777' );
		PowerCloudApiKey::set( 'test-key' );
		if ( ! \has_action( DisableSiteScheduler::get_hook() ) ) {
			DisableSiteScheduler::register();
		}
		if ( ! \has_action( self::RETRY ) ) {
			SiteDisabler::register();
		}
		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		\wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		\rest_get_server();

		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => 'legacy' === $this->storage ? 'no' : 'yes' );
		\add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => 'hpos_sync' === $this->storage ? 'yes' : 'no' );
		\add_filter( 'woocommerce_can_subscription_be_updated_to_active', '__return_true' );
		\add_filter( 'pre_wp_mail', '__return_false' );
		\add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				[ $code, $body ] = $this->handle( (string) ( $args['method'] ?? 'GET' ), (string) $url, (string) ( is_string( $args['body'] ?? '' ) ? $args['body'] : '' ) );
				return 0 === $code ? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) : [
					'headers'  => [],
					'body'     => $body,
					'response' => [
						'code'    => $code,
						'message' => '',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);
	}

	// ========== 模擬的主機端 ==========

	/** @return array{0: int, 1: string} */
	private function handle( string $method, string $url, string $body ): array {
		$path = (string) \wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/v2/(disable|enable)-site$#', $path, $matches ) ) {
			$id = (string) ( json_decode( $body, true )['site_id'] ?? '' );
			return $this->write_wpcd( 'disable' === $matches[1] ? 'stop' : 'start', $id );
		}
		if ( preg_match( '#/wordpress/([^/]+)/(stop|start)$#', $path, $matches ) ) {
			return $this->write_cloud( $matches[2], $matches[1] );
		}
		if ( str_ends_with( $path, '/apps' ) ) {
			$this->notify( 'query' );
			$closed = array_keys( array_filter( $this->open, static fn( $is_open, $id ): bool => ! $is_open && ctype_digit( (string) $id ), ARRAY_FILTER_USE_BOTH ) );
			return $this->is_down ? [ 503, '<html></html>' ] : [ 200, (string) \wp_json_encode( [ 'status' => 200, 'data' => [ 'list' => array_map( static fn( $id ): array => [ 'ID' => (int) $id, 'wpapp_site_status' => 'off' ], $closed ) ] ] ) ];
		}
		if ( preg_match( '#/websites/([^/]+)$#', $path, $matches ) ) {
			$this->notify( 'query' );
			$id = $matches[1];
			return $this->is_down ? [ 503, '' ] : [
				200,
				(string) \wp_json_encode(
					[
						'status'           => isset( $this->jobs[ $id ] ) ? 'updating' : ( $this->open[ $id ] ? 'running' : 'stopped' ),
						'pendingAction'    => isset( $this->jobs[ $id ] ) ? strtoupper( $this->jobs[ $id ] ) : null,
						'pendingRequestId' => isset( $this->jobs[ $id ] ) ? "{$this->jobs[ $id ]}-{$id}" : null,
						'lastActionError'  => null,
						...$this->site_extra,
					]
				),
			];
		}
		return [ 200, '{"status":200}' ];
	}

	/** @return array{0: int, 1: string} */
	private function write_wpcd( string $action, string $id ): array {
		$this->requests[] = "wpcd {$action} {$id}";
		$this->notify( "{$action} {$id}" );
		$forced = 'stop' === $action ? array_shift( $this->stop_replies ) : array_shift( $this->start_replies );
		if ( $forced ) {
			return $forced;
		}
		if ( 'stop' === $action && $this->late_reply ) {
			$this->jobs[ $id ] = 'stop';
			return $this->late_reply;
		}
		$to_open = 'start' === $action;
		$word    = $to_open ? 'enabled' : 'disabled';
		if ( $this->open[ $id ] === $to_open ) {
			return [ 200, '{"status":200,"message":"site #' . $id . ' is already ' . $word . '"}' ];
		}
		$this->open[ $id ] = $to_open;
		return [ 200, '{"status":200,"message":"' . $word . ' site #' . $id . ' success"}' ];
	}

	/** @return array{0: int, 1: string} */
	private function write_cloud( string $action, string $id ): array {
		$this->requests[] = "cloud {$action} {$id}";
		$this->notify( "{$action} {$id}" );
		$forced = 'stop' === $action ? array_shift( $this->stop_replies ) : array_shift( $this->start_replies );
		if ( $forced ) {
			return $forced;
		}
		if ( isset( $this->jobs[ $id ] ) ) {
			return [ 409, '{"message":"網站有進行中的操作"}' ];
		}
		if ( $this->open[ $id ] === ( 'start' === $action ) ) {
			return [ 200, '{"success":true}' ];
		}
		$this->jobs[ $id ] = $action;
		return [ 200, '{"success":true,"requestId":"' . "{$action}-{$id}" . '"}' ];
	}

	private function notify( string $event ): void {
		if ( $this->meanwhile ) {
			( $this->meanwhile )( $event );
		}
	}

	/** 在指定的請求處理期間執行一次 */
	private function during( string $event, callable $callback ): void {
		$this->meanwhile = function ( string $current ) use ( $event, $callback ): void {
			if ( $event === $current ) {
				$this->meanwhile = null;
				$callback();
			}
		};
	}

	/** 主機端把排進佇列、還在執行的操作做完 */
	private function finish_jobs(): void {
		foreach ( $this->jobs as $id => $action ) {
			$this->open[ $id ] = 'start' === $action;
		}
		$this->jobs = [];
	}

	// ========== 操作 ==========

	/** @return array<string, array{0: string}> */
	public function storages(): array {
		return [
			'傳統訂單表'    => [ 'legacy' ],
			'HPOS 同步'  => [ 'hpos_sync' ],
			'HPOS 不同步' => [ 'hpos_only' ],
		];
	}

	/** @return array<string, array<int, mixed>> 儲存方式 × 指定的資料 */
	private function with_storages( array $rows ): array {
		$cases = [];
		foreach ( $this->storages() as $label => [ $storage ] ) {
			foreach ( $rows as $name => $row ) {
				$cases[ "{$label}：{$name}" ] = [ $storage, ...$row ];
			}
		}
		return $cases;
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function hosts(): array {
		return $this->with_storages(
			[
				'舊架構' => [ self::WPCD ],
				'新架構' => [ self::CLOUD ],
			]
		);
	}

	/**
	 * @param array<int, string> $site_ids   綁定的網站
	 * @param array<int, string> $host_types 訂單裡各商品設定的架構
	 */
	private function create_subscription( array $site_ids, array $host_types = [ '' ] ): int {
		$order = \wc_create_order( [ 'customer_id' => $this->customer_id ] );
		foreach ( $host_types as $host_type ) {
			$product_id = $this->create_subscription_product();
			\wp_set_object_terms( $product_id, 'subscription', 'product_type' );
			\update_post_meta( $product_id, LinkedSites::HOST_TYPE_FIELD_NAME, $host_type );
			$order->add_product( \wc_get_product( $product_id ) );
		}
		$order->save();
		$subscription = \wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'customer_id'      => $this->customer_id,
			]
		);
		foreach ( $site_ids as $site_id ) {
			$this->open[ $site_id ] ??= true;
			$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id );
		}
		$subscription->save();
		return $subscription->get_id();
	}

	private function set_status( int $id, string $status ): void {
		\wcs_get_subscription( $id )->update_status( $status );
	}

	/** 只改資料表，快取裡還是舊狀態：模擬別的程序 */
	private function set_status_elsewhere( int $id, string $status ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_status' => "wc-{$status}" ], [ 'ID' => $id ] );
		$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'status' => "wc-{$status}" ], [ 'id' => $id ] );
	}

	/** @return array<int, \ActionScheduler_Action> */
	private function pending( string $hook, int $id ): array {
		return array_filter(
			\as_get_scheduled_actions( [ 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ] ),
			static fn( $action ): bool => (int) ( $action->get_args()[0]['subscription_id'] ?? 0 ) === $id
		);
	}

	private function run_pending( string $hook, int $id ): int {
		$actions = $this->pending( $hook, $id );
		foreach ( array_keys( $actions ) as $action_id ) {
			\ActionScheduler_QueueRunner::instance()->process_action( $action_id );
		}
		return count( $actions );
	}

	private function end_and_disable( int $id ): void {
		$this->set_status( $id, 'cancelled' );
		$this->assertSame( 1, $this->run_pending( DisableSiteScheduler::get_hook(), $id ) );
	}

	/** 讓所有等待中的確認與重試跑到完 */
	private function run_all( int $id, bool $finish_jobs = true ): int {
		for ( $count = 0; $count < 30; $count++ ) {
			if ( $finish_jobs ) {
				$this->finish_jobs();
			}
			if ( ! $this->run_pending( self::RETRY, $id ) ) {
				return $count;
			}
		}
		$this->fail( '重試沒有上限' );
	}

	/** 把送出時間往前推，模擬過了一段時間 */
	private function pass_time( int $id, string $site_id, int $seconds ): void {
		$subscription = \wcs_get_subscription( $id );
		$state        = $subscription->get_meta( self::META . $site_id );
		foreach ( [ 'sent_at', 'seen_at' ] as $key ) {
			$state[ $key ] = empty( $state[ $key ] ) ? 0 : $state[ $key ] - $seconds;
		}
		$subscription->update_meta_data( self::META . $site_id, $state );
		$subscription->save();
	}

	/** @return array<int, string> */
	private function sent( string $action ): array {
		return array_values( array_filter( $this->requests, static fn( string $request ): bool => str_contains( $request, " {$action} " ) ) );
	}

	private function notes( int $id ): string {
		return implode( "\n", array_column( \wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) );
	}

	/** @return array<string, mixed>|null */
	private function listed( string $site_id ): ?array {
		$request = new \WP_REST_Request( 'GET', '/power-partner/site-subscriptions' );
		$request->set_query_params( [ 'site_ids' => [ $site_id ] ] );
		return json_decode( (string) \wp_json_encode( \rest_do_request( $request )->get_data() ), true )[ $site_id ] ?? null;
	}

	// ========== 1. 每個網站每次送出前都重新確認訂閱 ==========

	/** @dataProvider storages */
	public function test_停第一個網站時訂閱恢復_第二個不停_第一個重新打開( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD, self::WPCD2 ] );
		$this->during( 'stop ' . self::WPCD, fn() => $this->set_status( $id, 'active' ) );
		$this->end_and_disable( $id );

		$this->assertSame( [ 'wpcd stop ' . self::WPCD ], $this->sent( 'stop' ) );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::WPCD ] );
		$this->assertTrue( $this->open[ self::WPCD2 ] );
	}

	/** @dataProvider storages */
	public function test_其他程序恢復訂閱_快取還是舊的也不再停( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD, self::WPCD2 ] );
		$this->during( 'stop ' . self::WPCD, fn() => $this->set_status_elsewhere( $id, 'active' ) );
		$this->end_and_disable( $id );

		$this->assertSame( [ 'wpcd stop ' . self::WPCD ], $this->sent( 'stop' ) );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::WPCD ] );
	}

	/** @dataProvider hosts */
	public function test_重試前查狀態的期間訂閱恢復就不送( string $storage, string $site_id ): void {
		$this->storage      = $storage;
		$this->stop_replies = [ [ ctype_digit( $site_id ) ? 500 : 409, '{"message":"x"}' ] ];
		$id                 = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->assertCount( 1, $this->sent( 'stop' ) );

		$this->during( 'query', fn() => $this->set_status_elsewhere( $id, 'active' ) );
		$this->run_pending( self::RETRY, $id );
		$this->assertCount( 1, $this->sent( 'stop' ) );
		$this->assertTrue( $this->open[ $site_id ] );
	}

	// ========== 2. 停用處理中恢復訂閱 ==========

	/** @dataProvider storages */
	public function test_新架構停用還在處理時恢復_停完後自動打開( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		$this->assertSame( [ self::CLOUD => 'stop' ], $this->jobs );

		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::CLOUD ] );
		$this->assertStringContainsString( '已重新啟用網站', $this->notes( $id ) );
		$this->assertNull( $this->listed( self::CLOUD )['progress'] );
	}

	/** @dataProvider storages */
	public function test_舊架構逾時後才停下來_恢復時仍會打開( string $storage ): void {
		$this->storage    = $storage;
		$this->late_reply = [ 504, '<html></html>' ];
		$id               = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );

		// 恢復的當下雲端還看到網站開著，之後停用才完成
		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::WPCD ] );
		$this->assertStringContainsString( '已重新啟用網站', $this->notes( $id ) );
	}

	/** @return array<string, array<int, mixed>> */
	public function start_failures(): array {
		return $this->with_storages(
			[
				'舊架構逾時'     => [ self::WPCD, [ 0, '' ] ],
				'舊架構 5xx'   => [ self::WPCD, [ 500, '{"status":500,"message":"x"}' ] ],
				'舊架構 200 失敗' => [ self::WPCD, [ 200, '{"status":500,"message":"x"}' ] ],
				'新架構 409'   => [ self::CLOUD, [ 409, '{"message":"網站有進行中的操作"}' ] ],
				'新架構逾時'     => [ self::CLOUD, [ 0, '' ] ],
				'新架構 5xx'   => [ self::CLOUD, [ 502, '' ] ],
			]
		);
	}

	/**
	 * @dataProvider start_failures
	 * @param array{0: int, 1: string} $reply 啟用的回應
	 */
	public function test_啟用失敗時重試到成功( string $storage, string $site_id, array $reply ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->assertFalse( $this->open[ $site_id ] );

		$this->start_replies = [ $reply, $reply ];
		$this->set_status( $id, 'active' );
		$this->assertStringContainsString( '重新啟用網站失敗', $this->notes( $id ) );
		$this->assertSame( [ true, 'starting' ], [ $this->listed( $site_id )['active'], $this->listed( $site_id )['progress']['step'] ] );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ $site_id ] );
		$this->assertCount( 3, $this->sent( 'start' ) );
	}

	/** @dataProvider hosts */
	public function test_一直啟用失敗_有上限_留備註並在列表標示( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );

		$this->start_replies = array_fill( 0, 50, [ 500, '{"status":500,"message":"boom"}' ] );
		$this->set_status( $id, 'active' );
		$this->assertLessThan( 10, $this->run_all( $id ) );
		$this->assertStringContainsString( '不再自動重試，請手動啟用', $this->notes( $id ) );
		$listed = $this->listed( $site_id );
		$this->assertSame( [ false, true, 'start_failed' ], [ $listed['ended'], $listed['active'], $listed['progress']['step'] ] );
	}

	/** @dataProvider hosts */
	public function test_重試打開之前訂閱又結束_不再打開_下次恢復仍記得是本站停的( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->start_replies = [ [ 409, '{"message":"x"}' ] ];
		$this->set_status( $id, 'active' );
		$this->assertCount( 1, $this->sent( 'start' ) );

		$this->set_status( $id, 'cancelled' );
		$this->run_all( $id );
		$this->assertCount( 1, $this->sent( 'start' ) );
		$this->run_pending( DisableSiteScheduler::get_hook(), $id );
		$this->run_all( $id );
		$this->assertFalse( $this->open[ $site_id ] );

		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ $site_id ] );
	}

	/** @dataProvider hosts */
	public function test_送出啟用時訂閱又結束_不重試( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->start_replies = [ [ 0, '' ] ];
		$this->during( "start {$site_id}", fn() => $this->set_status( $id, 'cancelled' ) );
		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertCount( 1, $this->sent( 'start' ) );
	}

	/** @dataProvider hosts */
	public function test_本來就停著的網站_恢復時不打開只留提示( string $storage, string $site_id ): void {
		$this->storage          = $storage;
		$this->open[ $site_id ] = false; // 經銷商手動停用，或點數不足被停
		$id                     = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->assertStringContainsString( '網站已是停用狀態', $this->notes( $id ) );

		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertFalse( $this->open[ $site_id ] );
		$this->assertSame( [], $this->sent( 'start' ) );
		$this->assertStringContainsString( '未自動重新啟用網站', $this->notes( $id ) );
		$this->assertTrue( $this->listed( $site_id )['active'] );
	}

	/** @dataProvider hosts */
	public function test_寬限期內恢復_不送啟用_停著的只留提示( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->set_status( $id, 'cancelled' );
		$this->set_status( $id, 'active' );
		$this->assertStringNotContainsString( '未自動重新啟用網站', $this->notes( $id ) );

		$this->set_status( $id, 'cancelled' );
		$this->open[ $site_id ] = false;
		$this->set_status( $id, 'active' );
		$this->assertStringContainsString( '未自動重新啟用網站', $this->notes( $id ) );
		$this->assertSame( [], $this->requests );
		$this->assertCount( 0, $this->pending( DisableSiteScheduler::get_hook(), $id ) );
	}

	/** @dataProvider hosts */
	public function test_停用後有人手動操作過_恢復時不自動打開( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );

		// 從後台打開、之後又停掉
		$request = new \WP_REST_Request( 'POST', '/power-partner/site-disable-retry/cancel' );
		$request->set_body_params( [ 'site_id' => $site_id ] );
		$this->assertSame( 200, \rest_do_request( $request )->get_status() );

		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertSame( [], $this->sent( 'start' ) );
	}

	/** @dataProvider storages */
	public function test_主機端因試用到期停用的網站_不自動打開( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->site_extra = [ 'suspendedAt' => '2026-12-30T00:00:00Z' ];
		$this->set_status( $id, 'active' );
		$this->assertSame( [], $this->sent( 'start' ) );
		$this->assertStringContainsString( '試用到期', $this->notes( $id ) );
	}

	/** @dataProvider hosts */
	public function test_停用期間綁著同一個網站的另一筆訂閱恢復_網站要打開( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$first         = $this->create_subscription( [ $site_id ] );
		$second        = $this->create_subscription( [ $site_id ] );
		$this->set_status( $second, 'cancelled' );
		$this->during( "stop {$site_id}", fn() => $this->set_status( $second, 'active' ) );
		$this->end_and_disable( $first );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->finish_jobs();
			$this->run_pending( self::RETRY, $first );
			$this->run_pending( self::RETRY, $second );
		}
		$this->assertCount( 1, $this->sent( 'stop' ) );
		$this->assertTrue( $this->open[ $site_id ] );
	}

	/** @return array<string, array<int, mixed>> 更新前的版本停用網站後留下的備註 */
	public function old_versions(): array {
		$rows = [];
		foreach ( [ self::WPCD => '網站ID', self::CLOUD => 'websiteId' ] as $site_id => $label ) {
			foreach ( [ '直接恢復' => [ 'active' ], '先變成待取消' => [ 'pending-cancel', 'active' ] ] as $name => $path ) {
				// v3.0.27～v3.3.9 沒有「已」字
				foreach ( [ '已停用網站', '停用網站' ] as $text ) {
					$rows[ "{$text}，{$label}，{$name}" ] = [ (string) $site_id, "{$text}，訂閱ID: 1，上層訂單號碼: 1，{$label}: {$site_id}", $path ];
				}
			}
		}
		return $this->with_storages( $rows );
	}

	/**
	 * @dataProvider old_versions
	 * @param array<int, string> $path 恢復經過的狀態
	 */
	public function test_更新前就停用的網站_恢復時仍會打開( string $storage, string $site_id, string $note, array $path ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->set_status( $id, 'cancelled' );
		\as_unschedule_all_actions( DisableSiteScheduler::get_hook() );
		\wcs_get_subscription( $id )->add_order_note( $note );
		$this->open[ $site_id ] = false;

		$from = 'cancelled';
		foreach ( $path as $status ) {
			// 測試訂閱沒有付款日期，WCS 不讓它變成待取消，這裡只重現狀態與事件
			$this->set_status_elsewhere( $id, $status );
			\wp_cache_flush();
			\do_action( 'woocommerce_subscription_status_updated', \wcs_get_subscription( $id ), $status, $from );
			$from = $status;
		}
		$this->run_all( $id );
		$this->assertTrue( $this->open[ $site_id ] );

		// 之後手動停用、再於寬限期內恢復：舊備註不可再當成依據
		$this->open[ $site_id ] = false;
		$this->requests         = [];
		$this->set_status( $id, 'cancelled' );
		$this->set_status( $id, 'active' );
		$this->assertSame( [], $this->requests );
	}

	/** @dataProvider hosts */
	public function test_更新前停用失敗的備註_不當成停用過( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->set_status( $id, 'cancelled' );
		\as_unschedule_all_actions( DisableSiteScheduler::get_hook() );
		foreach ( [ '網站ID', 'websiteId' ] as $label ) {
			\wcs_get_subscription( $id )->add_order_note( "停用網站失敗，訂閱ID: {$id}，上層訂單號碼: 1，{$label}: {$site_id}" );
			\wcs_get_subscription( $id )->add_order_note( "停用網站失敗，訂閱ID: {$id}，上層訂單號碼: 1，{$label}: {$site_id}，請檢查 PowerCloud API" );
		}
		$this->open[ $site_id ] = false;
		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '未自動重新啟用網站', $this->notes( $id ) );
	}

	// ========== 確認網站開著，才算不是本站停的 ==========

	/** @dataProvider storages */
	public function test_停用還在處理時又恢復又取消_之後恢復仍會打開( string $storage ): void {
		foreach ( [ '還沒停完就恢復' => false, '停完才恢復' => true ] as $name => $is_finished ) {
			$this->storage  = $storage;
			$this->requests = [];
			$this->jobs     = [];
			$this->open     = [];
			$id             = $this->create_subscription( [ self::CLOUD ] );
			$this->end_and_disable( $id );
			$this->set_status( $id, 'active' );
			$this->end_and_disable( $id );
			$this->assertCount( 1, $this->sent( 'stop' ), "{$name}：主機端還在停，不再送一次" );
			if ( $is_finished ) {
				$this->run_all( $id );
				$this->assertFalse( $this->open[ self::CLOUD ] );
			}
			$this->set_status( $id, 'active' );
			$this->run_all( $id );
			$this->assertTrue( $this->open[ self::CLOUD ], $name );
			\wcs_get_subscription( $id )->delete( true );
		}
	}

	/** @return array<string, array<int, mixed>> */
	public function outages(): array {
		return $this->with_storages(
			[
				'舊架構，稍後恢復'  => [ self::WPCD, false ],
				'舊架構，一直查不到' => [ self::WPCD, true ],
				'新架構，稍後恢復'  => [ self::CLOUD, false ],
				'新架構，一直查不到' => [ self::CLOUD, true ],
			]
		);
	}

	/** @dataProvider outages */
	public function test_上次沒打開又結束時查不到狀態_之後恢復仍會打開( string $storage, string $site_id, bool $is_long ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->start_replies = [ [ 409, '{"message":"x"}' ] ];
		$this->set_status( $id, 'active' );
		$this->assertFalse( $this->open[ $site_id ] );

		$this->is_down = true;
		$this->end_and_disable( $id );
		$this->assertCount( 1, $this->sent( 'stop' ), '查不到狀態時先不送' );
		$this->assertCount( 1, $this->pending( self::RETRY, $id ) );
		if ( $is_long ) {
			$this->run_all( $id );
		}
		$this->is_down = false;
		$this->run_all( $id );
		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ $site_id ] );
	}

	/** @dataProvider hosts */
	public function test_寬限期內恢復時查不到狀態_稍後再確認( string $storage, string $site_id ): void {
		foreach ( [ true, false ] as $is_open ) {
			$this->storage = $storage;
			$this->is_down = true;
			$id            = $this->create_subscription( [ $site_id ] );
			$this->set_status( $id, 'cancelled' );
			$this->set_status( $id, 'active' );
			$this->assertCount( 1, $this->pending( self::RETRY, $id ) );

			$this->is_down          = false;
			$this->open[ $site_id ] = $is_open;
			$this->run_all( $id );
			$this->assertSame( [], $this->requests );
			$this->assertSame( ! $is_open, str_contains( $this->notes( $id ), '未自動重新啟用網站' ) );
			\wcs_get_subscription( $id )->delete( true );
		}
	}

	// ========== 手動啟用失敗 ==========

	/** @param array<string, mixed> $params */
	private function post( string $path, array $params ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', "/power-partner/site-disable-retry/{$path}" );
		$request->set_body_params( $params );
		return \rest_do_request( $request );
	}

	/** @dataProvider storages */
	public function test_停用還在處理時手動啟用被拒絕_留備註並恢復自動打開( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		$this->set_status( $id, 'active' );
		$before = $this->listed( self::CLOUD )['progress'];

		$token = $this->post( 'cancel', [ 'site_id' => self::CLOUD ] )->get_data()['token'] ?? '';
		$this->assertCount( 0, $this->pending( self::RETRY, $id ) );
		$response = $this->post( 'restore', [ 'site_id' => self::CLOUD, 'token' => $token, 'reason' => '網站有進行中的操作', 'rejected' => true ] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, $this->listed( self::CLOUD )['progress'] );
		$this->assertStringContainsString( '手動啟用網站失敗，websiteId: ' . self::CLOUD . '（網站有進行中的操作），已恢復自動重試', $this->notes( $id ) );
		$this->assertCount( 1, $this->pending( self::RETRY, $id ) );

		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::CLOUD ] );
	}

	/** @dataProvider storages */
	public function test_訂閱已結束時手動啟用失敗_之後恢復仍會打開( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$token = $this->post( 'cancel', [ 'site_id' => self::CLOUD ] )->get_data()['token'] ?? '';
		$this->post( 'restore', [ 'site_id' => self::CLOUD, 'token' => $token, 'reason' => 'x', 'rejected' => true ] );
		$this->assertStringContainsString( '手動啟用網站失敗', $this->notes( $id ) );
		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::CLOUD ] );
	}

	/** @dataProvider storages */
	public function test_手動啟用不知道結果_或已有新的進度_不恢復自動停用( string $storage ): void {
		$this->storage      = $storage;
		$this->stop_replies = [ [ 409, '{"message":"x"}' ] ];
		$id                 = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		$this->assertCount( 1, $this->pending( self::RETRY, $id ) );
		$token = $this->post( 'cancel', [ 'site_id' => self::CLOUD ] )->get_data()['token'] ?? '';

		// 沒有收到回應：網站可能已經打開，不可恢復停用的重試
		$this->post( 'restore', [ 'site_id' => self::CLOUD, 'token' => $token, 'reason' => '', 'rejected' => false ] );
		$this->assertStringContainsString( '手動啟用網站失敗', $this->notes( $id ) );
		$this->assertStringNotContainsString( '已恢復自動重試', $this->notes( $id ) );
		$this->assertCount( 0, $this->pending( self::RETRY, $id ) );

		// 同一個 token 不能再用；沒有權限的人不能用
		$this->post( 'restore', [ 'site_id' => self::CLOUD, 'token' => $token, 'reason' => 'x', 'rejected' => true ] );
		$this->assertCount( 0, $this->pending( self::RETRY, $id ) );
		\wp_set_current_user( $this->customer_id );
		$this->assertSame( 403, $this->post( 'restore', [ 'site_id' => self::CLOUD ] )->get_status() );
	}

	// ========== 兩筆訂閱共用一個網站 ==========

	/** @return array<string, array<int, mixed>> */
	public function shared_sites(): array {
		return $this->with_storages(
			[
				'舊架構，由先恢復的停' => [ self::WPCD, true ],
				'舊架構，由後恢復的停' => [ self::WPCD, false ],
				'新架構，由先恢復的停' => [ self::CLOUD, true ],
				'新架構，由後恢復的停' => [ self::CLOUD, false ],
			]
		);
	}

	/** @dataProvider shared_sites */
	public function test_網站打開後_另一筆訂閱恢復時不再自動打開( string $storage, string $site_id, bool $is_first ): void {
		$this->storage = $storage;
		$first         = $this->create_subscription( [ $site_id ] );
		$second        = $this->create_subscription( [ $site_id ] );
		$this->set_status( $first, 'cancelled' );
		$this->set_status( $second, 'cancelled' );
		$this->run_pending( DisableSiteScheduler::get_hook(), $is_first ? $first : $second );
		$this->run_all( $first );
		$this->run_all( $second );
		$this->run_pending( DisableSiteScheduler::get_hook(), $is_first ? $second : $first );
		$this->assertFalse( $this->open[ $site_id ] );

		$this->set_status( $first, 'active' );
		$this->run_all( $first );
		$this->assertTrue( $this->open[ $site_id ] );

		// 之後因點數不足，或有人在主機端停用
		$this->open[ $site_id ] = false;
		$this->requests         = [];
		$this->set_status( $second, 'active' );
		$this->run_all( $second );
		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '未自動重新啟用網站', $this->notes( $second ) );
	}

	// ========== 3. 架構由網站編號判斷 ==========

	/** @return array<string, array<int, mixed>> */
	public function product_orders(): array {
		return $this->with_storages(
			[
				'先舊後新'  => [ [ 'wpcd', 'powercloud' ] ],
				'先新後舊'  => [ [ 'powercloud', 'wpcd' ] ],
				'都設成舊架構' => [ [ 'wpcd', 'wpcd' ] ],
			]
		);
	}

	/**
	 * @dataProvider product_orders
	 * @param array<int, string> $host_types 商品設定的架構
	 */
	public function test_同一張訂單混用兩種架構_停用與啟用都送到正確的主機( string $storage, array $host_types ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD, self::CLOUD ], $host_types );
		$this->end_and_disable( $id );
		$this->assertSame( [ 'wpcd stop ' . self::WPCD, 'cloud stop ' . self::CLOUD ], $this->requests );

		$this->run_all( $id );
		$this->requests = [];
		$this->set_status( $id, 'active' );
		$this->assertSame( [ 'wpcd start ' . self::WPCD, 'cloud start ' . self::CLOUD ], $this->requests );
	}

	/** @dataProvider storages */
	public function test_網站編號格式不正確_停用與啟用都不送出並留備註( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ '51234abc', 'site.example.com', self::CLOUD . '0' ], [ 'wpcd' ] );
		$this->end_and_disable( $id );
		$this->assertStringContainsString( '未停用網站：51234abc（網站編號的格式不正確', $this->notes( $id ) );
		$this->set_status( $id, 'active' );
		$this->assertStringContainsString( '未重新啟用網站：51234abc（網站編號的格式不正確', $this->notes( $id ) );
		$this->assertSame( [], $this->requests );
	}

	// ========== 4. 程序中斷 ==========

	/** @dataProvider hosts */
	public function test_停到一半程序中斷_排程會接手_後面的網站也不漏( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id, self::WPCD2 ] );
		$this->during( "stop {$site_id}", static fn() => throw new \Error( '程序中斷' ) );
		$this->set_status( $id, 'cancelled' );
		$this->run_pending( DisableSiteScheduler::get_hook(), $id );

		$this->assertCount( 2, $this->pending( self::RETRY, $id ) );
		$this->assertSame( 'verifying', $this->listed( $site_id )['progress']['step'] );
		$this->pass_time( $id, $site_id, 1000 );
		$this->run_all( $id );
		$this->assertFalse( $this->open[ $site_id ] );
		$this->assertFalse( $this->open[ self::WPCD2 ] );
	}

	/** @dataProvider hosts */
	public function test_重試途中程序中斷_仍有下一次( string $storage, string $site_id ): void {
		$this->storage      = $storage;
		$this->stop_replies = [ [ 409, '{"message":"x"}' ] ];
		$id                 = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->during( "stop {$site_id}", static fn() => throw new \Error( '程序中斷' ) );
		$this->run_pending( self::RETRY, $id );
		$this->assertCount( 1, $this->pending( self::RETRY, $id ) );
		$this->pass_time( $id, $site_id, 1000 );
		$this->run_all( $id );
		$this->assertFalse( $this->open[ $site_id ] );
	}

	/** @dataProvider hosts */
	public function test_啟用途中程序中斷_仍會打開( string $storage, string $site_id ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->during( "start {$site_id}", static fn() => throw new \Error( '程序中斷' ) );
		try {
			$this->set_status( $id, 'active' );
		} catch ( \Error $e ) {
			$this->assertSame( '程序中斷', $e->getMessage() );
		}
		$this->run_all( $id );
		$this->assertTrue( $this->open[ $site_id ] );
	}

	// ========== 5、6. 舊架構不知道結果 ==========

	/** @return array<string, array<int, mixed>> */
	public function unknown_replies(): array {
		return $this->with_storages(
			[
				'502'         => [ [ 502, '<html></html>' ] ],
				'504'         => [ [ 504, '<html></html>' ] ],
				'524'         => [ [ 524, '<html></html>' ] ],
				'逾時'          => [ [ 0, '' ] ],
				'200 空內容'     => [ [ 200, '' ] ],
				'200 HTML'    => [ [ 200, '<html>維護中</html>' ] ],
				'200 沒有 status' => [ [ 200, '{"message":"ok"}' ] ],
			]
		);
	}

	/**
	 * @dataProvider unknown_replies
	 * @param array{0: int, 1: string} $reply 停用的回應
	 */
	public function test_舊架構不知道結果_其實已停用_不再重送也不當成失敗( string $storage, array $reply ): void {
		$this->storage    = $storage;
		$this->late_reply = $reply;
		$id               = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );
		$this->assertSame( 'verifying', $this->listed( self::WPCD )['progress']['step'] );
		$this->assertStringNotContainsString( '已停用網站', $this->notes( $id ) );

		$this->run_all( $id );
		$this->assertCount( 1, $this->sent( 'stop' ) );
		$this->assertStringContainsString( '已停用網站', $this->notes( $id ) );

		// 停用後被打開，不可再停
		$this->open[ self::WPCD ] = true;
		$this->run_all( $id );
		$this->assertTrue( $this->open[ self::WPCD ] );
	}

	/**
	 * @dataProvider unknown_replies
	 * @param array{0: int, 1: string} $reply 停用的回應
	 */
	public function test_舊架構不知道結果_確定沒停成才重試( string $storage, array $reply ): void {
		$this->storage      = $storage;
		$this->stop_replies = [ $reply ];
		$id                 = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );

		$this->run_pending( self::RETRY, $id );
		$this->assertCount( 1, $this->sent( 'stop' ), '雲端可能還在執行，先不重送' );
		$this->pass_time( $id, self::WPCD, 1000 );
		$this->run_pending( self::RETRY, $id );
		$this->assertSame( 'retrying', $this->listed( self::WPCD )['progress']['step'] );
		$this->run_all( $id );
		$this->assertCount( 2, $this->sent( 'stop' ) );
		$this->assertFalse( $this->open[ self::WPCD ] );
	}

	/** @dataProvider storages */
	public function test_查不到狀態時不重送也不宣稱成功( string $storage ): void {
		$this->storage    = $storage;
		$this->late_reply = [ 524, '' ];
		$this->is_down    = true;
		$id               = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );
		$this->run_pending( self::RETRY, $id );
		$this->pass_time( $id, self::WPCD, 2000 );
		$this->run_all( $id, false );
		$this->assertCount( 1, $this->sent( 'stop' ) );
		$this->assertSame( 'failed', $this->listed( self::WPCD )['progress']['step'] );
	}

	// ========== 混合結帳：同一站的請求不重複送出，也不漏送 ==========

	private const CLOUD2 = 'aaaaaaaa-0000-4000-8000-000000000002';

	/**
	 * 一張訂單拆成月繳、年繳兩筆訂閱，各開一個新架構網站
	 *
	 * @param bool $is_old_data 舊版把兩個網站都綁在第一筆，第二筆沒有綁定；否則兩筆都綁著兩個網站
	 * @return array{0: int, 1: int}
	 */
	private function create_pair( bool $is_old_data = true ): array {
		$order = \wc_create_order( [ 'customer_id' => $this->customer_id ] );
		$ids   = [];
		foreach ( [ 'month' => self::CLOUD, 'year' => self::CLOUD2 ] as $period => $site_id ) {
			$this->open[ $site_id ] = true;
			$product                = new \WC_Product_Subscription();
			$product->set_regular_price( '100' );
			$product->update_meta_data( '_subscription_price', '100' );
			$product->update_meta_data( '_subscription_period', $period );
			$product->update_meta_data( '_subscription_period_interval', '1' );
			$product->update_meta_data( LinkedSites::HOST_TYPE_FIELD_NAME, 'powercloud' );
			$product->update_meta_data( LinkedSites::LINKED_SITE_FIELD_NAME, 'template' );
			$product->save();
			$item = $order->get_item( $order->add_product( $product ) );
			$item->update_meta_data( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY, (string) \wp_json_encode( [ [ 'status' => 201, 'data' => [ 'websiteId' => $site_id ] ] ] ) );
			$item->save();
			$order->save();

			$subscription = \wcs_create_subscription(
				[
					'order_id'         => $order->get_id(),
					'status'           => 'active',
					'billing_period'   => $period,
					'billing_interval' => 1,
					'customer_id'      => $this->customer_id,
				]
			);
			$subscription->add_product( $product );
			if ( ! $ids || ! $is_old_data ) {
				$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, self::CLOUD );
				$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, self::CLOUD2 );
			}
			$subscription->save();
			$ids[] = $subscription->get_id();
		}
		return $ids;
	}

	/** 兩筆都結束，停用排程緊接著執行 */
	private function end_both( int $first, int $second ): void {
		$this->set_status( $first, 'cancelled' );
		$this->set_status( $second, 'cancelled' );
		$this->run_pending( DisableSiteScheduler::get_hook(), $first );
		$this->run_pending( DisableSiteScheduler::get_hook(), $second );
	}

	private function run_both( int $first, int $second ): void {
		for ( $count = 0; $count < 40; $count++ ) {
			$this->finish_jobs();
			if ( 0 === $this->run_pending( self::RETRY, $first ) + $this->run_pending( self::RETRY, $second ) ) {
				return;
			}
		}
		$this->fail( '重試沒有上限' );
	}

	/** @param array<int, string> $expected 送出的請求，不計順序 */
	private function assert_sent( string $action, array $expected ): void {
		$this->assertEqualsCanonicalizing( array_map( static fn( string $id ): string => "cloud {$action} {$id}", $expected ), $this->sent( $action ) );
	}

	/** @return array<string, array<int, mixed>> 儲存方式 × 哪一筆先執行 × 綁定方式 */
	public function pairs(): array {
		return $this->with_storages(
			[
				'舊資料，綁著網站的先執行'  => [ true, 0 ],
				'舊資料，沒有綁定的先執行' => [ true, 1 ],
				'兩筆都綁著，第一筆先執行' => [ false, 0 ],
				'兩筆都綁著，第二筆先執行' => [ false, 1 ],
			]
		);
	}

	/** @dataProvider storages */
	public function test_一筆訂閱多個商品_每站停用與啟用都只送一次( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD, self::CLOUD ], [ 'powercloud', 'wpcd', 'powercloud' ] );
		$this->end_and_disable( $id );
		$this->run_all( $id );
		$this->assertEqualsCanonicalizing( [ 'wpcd stop ' . self::WPCD, 'cloud stop ' . self::CLOUD ], $this->sent( 'stop' ) );

		$this->set_status( $id, 'active' );
		$this->run_all( $id );
		$this->assertEqualsCanonicalizing( [ 'wpcd start ' . self::WPCD, 'cloud start ' . self::CLOUD ], $this->sent( 'start' ) );
		$this->assertSame( [ true, true ], [ $this->open[ self::WPCD ], $this->open[ self::CLOUD ] ] );
	}

	/** @dataProvider pairs */
	public function test_兩筆訂閱都結束又都恢復_每站停用與啟用都只送一次( string $storage, bool $is_old_data, int $first ): void {
		$this->storage = $storage;
		$pair          = $this->create_pair( $is_old_data );
		$this->end_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assert_sent( 'stop', [ self::CLOUD, self::CLOUD2 ] );
		$this->assertSame( [ false, false ], array_values( $this->open ) );

		$this->set_status( $pair[ $first ], 'active' );
		$this->set_status( $pair[ 1 - $first ], 'active' );
		$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assert_sent( 'start', [ self::CLOUD, self::CLOUD2 ] );
		$this->assertSame( [ true, true ], array_values( $this->open ) );
	}

	/** @dataProvider pairs */
	public function test_兩筆都結束後只恢復一筆_它的網站會打開( string $storage, bool $is_old_data, int $first ): void {
		$this->storage = $storage;
		foreach ( [ self::CLOUD, self::CLOUD2 ] as $index => $site_id ) {
			$pair = $this->create_pair( $is_old_data );
			$this->end_both( $pair[ $first ], $pair[ 1 - $first ] );
			$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
			$this->set_status( $pair[ $index ], 'active' );
			$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
			$this->assertTrue( $this->open[ $site_id ] );

			// 換下一張訂單；同一個網站不再綁著上一張的訂閱
			foreach ( $pair as $id ) {
				\wcs_get_subscription( $id )->delete( true );
			}
		}
	}

	/** @dataProvider pairs */
	public function test_停用失敗時只有一筆重試_不加倍送出( string $storage, bool $is_old_data, int $first ): void {
		$this->storage      = $storage;
		$pair               = $this->create_pair( $is_old_data );
		$this->stop_replies = [ [ 500, '' ], [ 500, '' ] ];
		$this->end_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assertCount( 2, $this->sent( 'stop' ) );
		$this->assertStringContainsString( "訂閱 #{$pair[ $first ]} 正在停用", $this->notes( $pair[ 1 - $first ] ) );

		$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assert_sent( 'stop', [ self::CLOUD, self::CLOUD, self::CLOUD2, self::CLOUD2 ] );
		$this->assertSame( [ false, false ], array_values( $this->open ) );
	}

	/** @dataProvider pairs */
	public function test_重試用完時_等著的另一筆不再重來一輪( string $storage, bool $is_old_data, int $first ): void {
		$this->storage      = $storage;
		$pair               = $this->create_pair( $is_old_data );
		$this->stop_replies = array_fill( 0, 100, [ 500, '' ] );
		$this->end_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assertCount( 2 * ( 1 + count( SiteDisabler::RETRY_DELAYS ) ), $this->sent( 'stop' ) );
		foreach ( $pair as $id ) {
			$this->assertStringContainsString( '請手動處理', $this->notes( $id ) );
			$this->assertSame( [], $this->pending( self::RETRY, $id ) );
		}
		$this->assertSame( 'failed', $this->listed( self::CLOUD )['progress']['step'] );
	}

	/** @dataProvider pairs */
	public function test_正在停用的那筆解除綁定或刪除_另一筆接著停用( string $storage, bool $is_old_data, int $first ): void {
		$this->storage      = $storage;
		$pair               = $this->create_pair( $is_old_data );
		$this->stop_replies = [ [ 500, '' ], [ 500, '' ] ];
		$this->end_both( $pair[ $first ], $pair[ 1 - $first ] );
		if ( $is_old_data ) {
			\wcs_get_subscription( $pair[ $first ] )->delete( true );
		} else {
			\J7\PowerPartner\ShopSubscription::change_linked_site_ids( $pair[ $first ], [] );
		}
		$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assert_sent( 'stop', [ self::CLOUD, self::CLOUD, self::CLOUD2, self::CLOUD2 ] );
		$this->assertSame( [ false, false ], array_values( $this->open ) );
	}

	/** @dataProvider pairs */
	public function test_停用處理中等著的那筆恢復_它的網站會打開( string $storage, bool $is_old_data, int $first ): void {
		$this->storage = $storage;
		$pair          = $this->create_pair( $is_old_data );
		$this->end_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assertCount( 2, $this->jobs );
		$this->set_status( $pair[ 1 - $first ], 'active' );
		$this->run_both( $pair[ $first ], $pair[ 1 - $first ] );
		$this->assertTrue( $this->open[ 1 === $first ? self::CLOUD : self::CLOUD2 ] );
	}

	/** @dataProvider pairs */
	public function test_送出停用的期間另一筆同時執行_不重複送出( string $storage, bool $is_old_data, int $first ): void {
		$this->storage = $storage;
		$pair          = $this->create_pair( $is_old_data );
		$this->set_status( $pair[0], 'cancelled' );
		$this->set_status( $pair[1], 'cancelled' );
		$this->during( 'stop ' . self::CLOUD, fn() => SiteDisabler::disable_all( \wcs_get_subscription( $pair[ 1 - $first ] ), [ self::CLOUD, self::CLOUD2 ] ) );
		$this->run_pending( DisableSiteScheduler::get_hook(), $pair[ $first ] );
		$this->run_both( $pair[0], $pair[1] );
		$this->assert_sent( 'stop', [ self::CLOUD, self::CLOUD2 ] );
		$this->assertSame( [ false, false ], array_values( $this->open ) );
	}

	/** @dataProvider storages */
	public function test_舊架構逾時_兩筆綁同一站也只送一次( string $storage ): void {
		$this->storage    = $storage;
		$this->late_reply = [ 504, '' ];
		$first            = $this->create_subscription( [ self::WPCD ] );
		$second           = $this->create_subscription( [ self::WPCD ] );
		$this->end_both( $first, $second );
		$this->run_both( $first, $second );
		$this->assertCount( 1, $this->sent( 'stop' ) );
		$this->assertFalse( $this->open[ self::WPCD ] );
	}

	/** @dataProvider storages */
	public function test_看到網站本來就停著_不蓋掉另一筆停用過的紀錄( string $storage ): void {
		$this->storage = $storage;
		$first         = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $first );
		// 停用後才綁上、又結束的另一筆
		$second = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $second );
		$this->assertCount( 1, $this->sent( 'stop' ) );

		$this->set_status( $first, 'active' );
		$this->run_both( $first, $second );
		$this->assertTrue( $this->open[ self::WPCD ] );
	}
}
