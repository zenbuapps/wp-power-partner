<?php
/**
 * 後台網站列表的「訂閱已結束」標示與篩選（issue #62），以及 append 綁定（issue #60）× WooCommerce 訂單儲存方式
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Api\PowerCloudApiKey;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * @group site
 * @group hpos
 */
class SiteStatusApiTest extends TestCase {

	private const WPCD  = '5001';
	private const CLOUD = 'aaaaaaaa-0000-4000-8000-00000000000a';

	private string $storage = 'legacy';

	/** @var array<int, string> 送出停用的請求 */
	private array $stops = [];

	private int $customer_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();

		\update_option( Connect::PARTNER_ID_OPTION_NAME, '777' );
		PowerCloudApiKey::set( 'test-key' );
		if ( ! \has_action( DisableSiteScheduler::get_hook() ) ) {
			DisableSiteScheduler::register();
		}
		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer', 'display_name' => '測試客戶' ] );
		\wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		\rest_get_server();

		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => 'legacy' === $this->storage ? 'no' : 'yes' );
		\add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => 'hpos_sync' === $this->storage ? 'yes' : 'no' );
		\add_filter( 'pre_wp_mail', '__return_false' );
		\add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( str_contains( (string) $url, '/disable-site' ) || str_contains( (string) $url, '/stop' ) ) {
					$this->stops[] = (string) $url;
				}
				return new \WP_Error( 'http_request_failed', 'blocked' );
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
	/** @param array<int, string> $site_ids 綁定的網站 */
	private function create_subscription( array $site_ids ): int {
		$product_id = $this->create_subscription_product();
		\wp_set_object_terms( $product_id, 'subscription', 'product_type' );
		$order = \wc_create_order( [ 'customer_id' => $this->customer_id ] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->add_product( \wc_get_product( $product_id ) );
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
		$this->assertInstanceOf( \WC_Subscription::class, $subscription );
		foreach ( $site_ids as $site_id ) {
			$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id );
		}
		$subscription->save();
		return $subscription->get_id();
	}
	/** @param array<string, mixed> $params 參數 */
	private function get( string $path, array $params = [] ): mixed {
		$request = new \WP_REST_Request( 'GET', "/power-partner/{$path}" );
		$request->set_query_params( $params );
		$response = \rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		return json_decode( (string) \wp_json_encode( $response->get_data() ), true );
	}

	/** @return array<string, mixed>|null */
	private function status( string $site_id ): ?array {
		return $this->get( 'site-subscriptions', [ 'site_ids' => [ $site_id ] ] )[ $site_id ] ?? null;
	}

	/** @dataProvider storages */
	public function test_標示_有效訂閱與寬限期與以前漏停的站( string $storage ): void {
		$this->storage = $storage;
		$ended         = $this->create_subscription( [ self::WPCD, '5002', '5003' ] );
		$live          = $this->create_subscription( [ '5002' ] );
		\wcs_get_subscription( $ended )->update_status( 'cancelled' );

		// 寬限期：寫出預計停用日期，不算漏停
		$this->assertTrue( $this->status( self::WPCD )['ended'] );
		$this->assertSame( \wp_date( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ), substr( $this->status( self::WPCD )['disable_at'], 0, 10 ) );
		$this->assertSame( [], $this->get( 'ended-sites' )['site_ids'] );

		// 以前漏停的站：沒有任何排程，只標示，不會自動停用
		\as_unschedule_all_actions( DisableSiteScheduler::get_hook() );
		$this->assertEqualsCanonicalizing( [ self::WPCD, '5003' ], $this->get( 'ended-sites' )['site_ids'] );
		$this->assertNull( $this->status( self::WPCD )['disable_at'] );
		$this->assertSame( [], $this->stops );

		// 還綁著有效訂閱就不標；確認視窗要的客戶名稱與狀態都在
		$status = $this->status( '5002' );
		$this->assertFalse( $status['ended'] );
		$this->assertEqualsCanonicalizing( [ $ended, $live ], array_column( $status['subscriptions'], 'id' ) );
		$this->assertSame( '測試客戶', $status['subscriptions'][0]['customer'] );

		// 解除綁定後不標
		ShopSubscription::remove_linked_site_ids( [ self::WPCD, '5002', '5003' ] );
		$this->assertSame( [], $this->get( 'ended-sites' )['site_ids'] );
		$this->assertNull( $this->status( self::WPCD ) );
	}
	/** @return array<string, array{0: string, 1: string}> 儲存方式 × 不算結束的狀態 */
	public function live_statuses(): array {
		$cases = [];
		foreach ( $this->storages() as $label => [ $storage ] ) {
			foreach ( [ 'wc-active', 'wc-on-hold', 'wc-pending-cancel', 'wc-pending', 'trash', 'wc-unknown' ] as $status ) {
				$cases[ "{$label}：{$status}" ] = [ $storage, $status ];
			}
		}
		return $cases;
	}

	/** @dataProvider live_statuses */
	public function test_不是已取消或已過期就不標示( string $storage, string $status ): void {
		global $wpdb;
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::CLOUD ] );
		if ( 'legacy' === $storage ) {
			$wpdb->update( $wpdb->posts, [ 'post_status' => $status ], [ 'ID' => $id ] );
		} else {
			$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'status' => $status ], [ 'id' => $id ] );
		}
		\wp_cache_flush();

		$this->assertSame( [], $this->get( 'ended-sites' )['site_ids'] );
		$this->assertFalse( $this->status( self::CLOUD )['ended'] ?? false );
	}

	public function test_查詢失敗時回錯誤_不當成沒有(): void {
		global $wpdb;
		$break = static fn( $sql ) => str_contains( (string) $sql, 'HAVING SUM' ) ? 'SELECT broken FROM no_such_table' : $sql;
		\add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );
		$status     = \rest_do_request( new \WP_REST_Request( 'GET', '/power-partner/ended-sites' ) )->get_status();
		$wpdb->suppress_errors( $suppressed );
		\remove_filter( 'query', $break );

		$this->assertSame( 500, $status );
	}

	public function test_只有管理員可以查詢(): void {
		\wp_set_current_user( $this->customer_id );
		foreach ( [ 'ended-sites', 'site-subscriptions' ] as $path ) {
			$this->assertSame( 403, \rest_do_request( new \WP_REST_Request( 'GET', "/power-partner/{$path}" ) )->get_status() );
		}
	}
	/** @dataProvider storages */
	public function test_append_保留原本的網站_並從其他訂閱移除( string $storage ): void {
		$this->storage = $storage;
		$from          = $this->create_subscription( [ self::WPCD ] );
		$to            = $this->create_subscription( [ self::CLOUD, '5002' ] );
		$sites         = static fn( int $id ): array => array_values( ShopSubscription::get_linked_site_ids( $id ) );

		$this->assertTrue( ShopSubscription::append_linked_site_id( $to, self::WPCD ) );
		$this->assertSame( [ self::CLOUD, '5002', self::WPCD ], $sites( $to ) );
		$this->assertSame( [], $sites( $from ) );
	}
}
