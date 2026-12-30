<?php
/**
 * 網站改綁／重複綁定 × WooCommerce 訂單儲存方式 × 取消訂閱後停用網站
 *
 * 每個案例都走真實的 REST 改綁、訂閱狀態轉換與 ActionScheduler，只模擬雲端回應。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Api\PowerCloudApiKey;
use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * @group site
 * @group hpos
 */
class SiteRebindDisableTest extends TestCase {

	private const WPCD    = '5001';
	private const CLOUD_U = 'aaaaaaaa-0000-4000-8000-00000000000a';
	private const CLOUD_V = 'bbbbbbbb-0000-4000-8000-00000000000b';

	/** @var string 目前模擬的訂單儲存方式 */
	private string $storage = 'legacy';

	/** @var array<int, string> 被停用的網站 id */
	private array $stopped = [];

	private int $customer_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();

		\update_option( Connect::PARTNER_ID_OPTION_NAME, '777' );
		PowerCloudApiKey::set( 'test-key' );
		if ( ! \has_action( DisableSiteScheduler::get_hook() ) ) {
			DisableSiteScheduler::register();
		}
		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		\wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		\rest_get_server();

		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => 'legacy' === $this->storage ? 'no' : 'yes' );
		\add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => 'hpos_sync' === $this->storage ? 'yes' : 'no' );
		\add_filter( 'pre_wp_mail', '__return_false' );
		\add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( str_contains( (string) $url, '/disable-site' ) ) {
					$this->stopped[] = (string) ( json_decode( (string) $args['body'], true )['site_id'] ?? '' );
				} elseif ( preg_match( '#/wordpress/([^/]+)/stop#', (string) $url, $matches ) ) {
					$this->stopped[] = $matches[1];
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

	/** @return array<string, array{0: string}> */
	public function storages(): array {
		return [
			'傳統訂單表'    => [ 'legacy' ],
			'HPOS 同步'  => [ 'hpos_sync' ],
			'HPOS 不同步' => [ 'hpos_only' ],
		];
	}

	/**
	 * @param array<int, string> $site_ids 綁定的網站
	 * @param string|null        $opened   原始訂單開站紀錄裡的 PowerCloud websiteId
	 * @return int 訂閱 id
	 */
	private function create_subscription( array $site_ids, ?string $opened = null ): int {
		$product_id = $this->create_subscription_product();
		\wp_set_object_terms( $product_id, 'subscription', 'product_type' );
		$order = \wc_create_order( [ 'customer_id' => $this->customer_id ] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->add_product( \wc_get_product( $product_id ) );
		$order->save();
		if ( $opened ) {
			foreach ( $order->get_items() as $item ) {
				$item->update_meta_data(
					SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY,
					(string) \wp_json_encode(
						[
							[
								'status' => 201,
								'data'   => [ 'websiteId' => $opened ],
							],
						]
					)
				);
				$item->save();
			}
		}
		$subscription = \wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'customer_id'      => $this->customer_id,
			]
		);
		$this->assertInstanceOf( \WC_Subscription::class, $subscription );
		foreach ( $site_ids as $site_id ) {
			$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id );
		}
		$subscription->save();
		return $subscription->get_id();
	}

	/**
	 * 取消訂閱並執行「這個訂閱」的停用排程
	 *
	 * @return array<int, string> 被停用的網站
	 */
	private function cancel( int $id ): array {
		$this->stopped = [];
		\wcs_get_subscription( $id )->update_status( 'cancelled' );
		$this->run_disable( $id );
		return $this->stopped;
	}

	private function run_disable( int $id ): void {
		$ran = 0;
		foreach ( \as_get_scheduled_actions( [ 'hook' => DisableSiteScheduler::get_hook(), 'status' => 'pending', 'per_page' => -1 ] ) as $action_id => $action ) {
			if ( str_contains( (string) \wp_json_encode( $action->get_args() ), "\"subscription_id\":{$id}" ) ) {
				\ActionScheduler_QueueRunner::instance()->process_action( $action_id );
				++$ran;
			}
		}
		$this->assertSame( 1, $ran, '停用排程應該存在並執行一次' );
	}

	/** @return array<int, string> */
	private function sites( int $id ): array {
		return array_values( ShopSubscription::get_linked_site_ids( $id ) );
	}

	private function notes( int $id ): string {
		return implode( "\n", array_column( \wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) );
	}

	/** @param array<string, mixed> $params 參數 */
	private function rest( string $method, string $path, array $params ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, "/power-partner/{$path}" );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) \wp_json_encode( $params ) );
		}
		return \rest_do_request( $request );
	}

	private function rebind( int $id, string $site_id ): void {
		$this->rest(
			'POST',
			'change-subscription',
			[
				'subscription_id' => $id,
				'site_id'         => $site_id,
				'linked_site_ids' => [ $site_id ],
			]
		);
	}

	/** @return array<string, array{0: string, 1: string, 2: string|null}> */
	public function rebinds(): array {
		$cases = [];
		foreach ( $this->storages() as $label => [ $storage ] ) {
			$cases[ "{$label}：WPCD" ]                    = [ $storage, self::WPCD, null ];
			$cases[ "{$label}：PowerCloud，原訂閱開的站" ]       = [ $storage, self::CLOUD_U, self::CLOUD_U ];
			$cases[ "{$label}：PowerCloud，原訂閱開的是另一個站" ] = [ $storage, self::CLOUD_U, self::CLOUD_V ];
		}
		return $cases;
	}

	/** @dataProvider rebinds */
	public function test_改綁後取消原訂閱不停任何網站_取消新訂閱才停( string $storage, string $site_id, ?string $opened ): void {
		$this->storage = $storage;
		$old           = $this->create_subscription( [ $site_id ], $opened );
		$new           = $this->create_subscription( [] );

		$this->rebind( $new, $site_id );

		$this->assertSame( [], $this->sites( $old ) );
		$this->assertSame( [ $site_id ], $this->sites( $new ) );
		$this->assertSame( [], $this->cancel( $old ) );
		$this->assertStringContainsString( '未停用網站：此訂閱的網站綁定已解除', $this->notes( $old ) );
		$this->assertSame( [ $site_id ], $this->cancel( $new ) );
	}

	/** @dataProvider storages */
	public function test_改綁只移走一個站時_其餘網站照常停用( string $storage ): void {
		$this->storage = $storage;
		$old           = $this->create_subscription( [ self::WPCD, '5002' ] );
		$new           = $this->create_subscription( [] );

		$this->rebind( $new, self::WPCD );

		$this->assertSame( [ '5002' ], $this->sites( $old ) );
		$this->assertSame( [ '5002' ], $this->cancel( $old ) );
	}

	/** @dataProvider storages */
	public function test_改綁回原訂閱後恢復正常停用( string $storage ): void {
		$this->storage = $storage;
		$old           = $this->create_subscription( [ self::CLOUD_U ], self::CLOUD_U );
		$new           = $this->create_subscription( [] );

		$this->rebind( $new, self::CLOUD_U );
		$this->rebind( $old, self::CLOUD_U );

		$this->assertSame( '', \wcs_get_subscription( $old )->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY ) );
		$this->assertSame( [], $this->cancel( $new ) );
		$this->assertSame( [ self::CLOUD_U ], $this->cancel( $old ) );
	}

	/** @dataProvider storages */
	public function test_一般訂閱與沒有綁定紀錄的舊訂閱照常停用( string $storage ): void {
		$this->storage = $storage;
		$this->assertSame( [ self::WPCD, self::CLOUD_U ], $this->cancel( $this->create_subscription( [ self::WPCD, self::CLOUD_U ] ) ) );
		$this->assertSame( [ self::CLOUD_V ], $this->cancel( $this->create_subscription( [], self::CLOUD_V ) ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: bool}> */
	public function duplicates(): array {
		$cases = [];
		foreach ( $this->storages() as $label => [ $storage ] ) {
			foreach ( [ 'active', 'on-hold', 'pending-cancel', 'pending', 'switched', 'trash', 'unknown' ] as $status ) {
				$cases[ "{$label}：另一個訂閱 {$status}" ] = [ $storage, $status, false ];
			}
			foreach ( [ 'cancelled', 'expired' ] as $status ) {
				$cases[ "{$label}：另一個訂閱 {$status}" ] = [ $storage, $status, true ];
			}
		}
		return $cases;
	}

	/** 直接改資料表：switched、不認得的狀態無法用正常流程產生 */
	private function force_status( int $id, string $status ): void {
		global $wpdb;
		$status = 'trash' === $status ? 'trash' : "wc-{$status}";
		if ( 'legacy' === $this->storage ) {
			$wpdb->update( $wpdb->posts, [ 'post_status' => $status ], [ 'ID' => $id ] );
		} else {
			$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'status' => $status ], [ 'id' => $id ] );
		}
		\wp_cache_flush();
	}

	/** @dataProvider duplicates */
	public function test_既有重複綁定_另一個訂閱確定結束才停用( string $storage, string $status, bool $should_stop ): void {
		$this->storage = $storage;
		// 一個站在綁定清單、一個站只在原始開站紀錄，兩條停用路徑都要保護
		$linked   = $this->create_subscription( [ self::WPCD, '5002' ] );
		$fallback = $this->create_subscription( [], self::CLOUD_U );
		$other    = $this->create_subscription( [ self::WPCD, self::CLOUD_U ] );
		$this->force_status( $other, $status );

		$this->assertSame( $should_stop ? [ self::WPCD, '5002' ] : [ '5002' ], $this->cancel( $linked ) );
		$this->assertSame( $should_stop ? [ self::CLOUD_U ] : [], $this->cancel( $fallback ) );
		if ( ! $should_stop ) {
			$this->assertStringContainsString( '保留網站，未停用：' . self::WPCD . "（仍綁在其他有效訂閱 #{$other}）", $this->notes( $linked ) );
			$this->assertStringContainsString( '保留網站，未停用：' . self::CLOUD_U . "（仍綁在其他有效訂閱 #{$other}）", $this->notes( $fallback ) );
		}
	}

	/** @dataProvider storages */
	public function test_查詢失敗時保留網站( string $storage ): void {
		global $wpdb;
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD ] );
		$break         = static fn( $sql ) => str_contains( (string) $sql, 'SELECT DISTINCT' ) && str_contains( (string) $sql, SiteSync::LINKED_SITE_IDS_META_KEY ) ? 'SELECT broken FROM no_such_table' : $sql;
		\add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );

		$stopped = $this->cancel( $id );

		$wpdb->suppress_errors( $suppressed );
		\remove_filter( 'query', $break );
		$this->assertSame( [], $stopped );
		$this->assertStringContainsString( '無法確認是否綁在其他訂閱', $this->notes( $id ) );
	}

	/** @dataProvider storages */
	public function test_後台查詢端點在三種儲存方式都找得到訂閱( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD ] );
		$cancelled     = $this->create_subscription( [ self::WPCD ] );
		\wcs_get_subscription( $cancelled )->update_status( 'cancelled' );
		$owner             = $this->customer_id;
		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$this->create_subscription( [ '5002' ] );

		$apps = (array) $this->rest( 'GET', 'apps', [ 'app_ids' => [ self::WPCD ] ] )->get_data();
		$this->assertEqualsCanonicalizing( [ $id, $cancelled ], $apps[0]['subscription_ids'] );

		$response = $this->rest( 'GET', 'subscriptions', [ 'user_id' => (string) $owner ] );
		$rows     = (array) $response->get_data();
		$this->assertCount( 1, $rows );
		$this->assertSame( [ 'id', 'status', 'post_title', 'post_date', 'linked_site_ids' ], array_keys( $rows[0] ) );
		$this->assertSame( [ (string) $id, 'wc-active', [ self::WPCD ] ], [ $rows[0]['id'], $rows[0]['status'], $rows[0]['linked_site_ids'] ] );
		$this->assertNotSame( '', $rows[0]['post_title'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $rows[0]['post_date'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
	}
}
