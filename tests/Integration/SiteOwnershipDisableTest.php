<?php
/**
 * 同一張訂單有多筆訂閱、垃圾桶、狀態複查與恢復 × 訂單儲存方式
 *
 * 混合結帳走真實的購物車與結帳流程，只模擬雲端回應。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Api\PowerCloudApiKey;
use J7\PowerPartner\Domains\LC\Services\ExpireHandler;
use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Product\DataTabs\LinkedLC;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * @group site
 * @group hpos
 */
class SiteOwnershipDisableTest extends TestCase {

	private const X = 'aaaaaaaa-0000-4000-8000-000000000001';
	private const Y = 'aaaaaaaa-0000-4000-8000-000000000002';

	private const EXPIRE_HOOK = 'power_partner/3.1.0/lc/expire';

	/** @var string 目前模擬的訂單儲存方式 */
	private string $storage = 'legacy';

	/** @var array<int, string> 送往雲端的請求，例如 "stop X"、"expire 101" */
	private array $requests = [];

	/** @var int 模擬雲端已經開了幾個站 */
	private int $opened = 0;

	/** @var int 模擬雲端已經建立了幾個授權碼 */
	private int $licensed = 0;

	private int $customer_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();

		// 結帳會自己開交易並提交，擋掉才能由測試框架還原資料
		\add_filter( 'query', [ $this, 'skip_transaction' ] );
		// WCS 預設不允許從已取消直接恢復，經銷商常用程式或外掛放行
		\add_filter( 'woocommerce_can_subscription_be_updated_to_active', '__return_true' );
		\update_option( Connect::PARTNER_ID_OPTION_NAME, '777' );
		\update_option( 'woocommerce_subscriptions_multiple_purchase', 'yes' );
		PowerCloudApiKey::set( 'test-key' );
		$this->customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );

		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', fn() => 'legacy' === $this->storage ? 'no' : 'yes' );
		\add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', fn() => 'hpos_sync' === $this->storage ? 'yes' : 'no' );
		\add_filter( 'pre_wp_mail', '__return_false' );
		\add_filter( 'pre_http_request', [ $this, 'mock_cloud' ], 10, 3 );
	}

	public function tear_down(): void {
		\remove_filter( 'query', [ $this, 'skip_transaction' ] );
		parent::tear_down();
	}

	/** @param mixed $sql SQL */
	public function skip_transaction( $sql ): string {
		return preg_match( '/^\s*(START TRANSACTION|COMMIT|ROLLBACK|SAVEPOINT)/i', (string) $sql ) ? 'SELECT 1' : (string) $sql;
	}

	/**
	 * @param mixed                $pre  未使用
	 * @param array<string, mixed> $args 請求參數
	 * @param string               $url  網址
	 * @return array<string, mixed>
	 */
	public function mock_cloud( $pre, $args, $url ): array {
		$body   = is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : [];
		$status = 200;
		$data   = [];
		if ( preg_match( '#/wordpress/([^/]+)/(stop|start)#', $url, $matches ) ) {
			$this->requests[] = "{$matches[2]} {$matches[1]}";
		} elseif ( str_ends_with( $url, '/wordpress' ) ) {
			$status = 201;
			$data   = [ 'websiteId' => [ self::X, self::Y ][ $this->opened ] ?? "extra-{$this->opened}" ];
			++$this->opened;
		} elseif ( str_contains( $url, '/disable-site' ) ) {
			$this->requests[] = 'stop ' . $body['site_id'];
		} elseif ( str_contains( $url, '/enable-site' ) ) {
			$this->requests[] = 'start ' . $body['site_id'];
		} elseif ( preg_match( '#/license-codes/(expire|recover)#', $url, $matches ) ) {
			$this->requests[] = "{$matches[1]} " . implode( ',', $body['ids'] );
		} elseif ( str_ends_with( $url, '/license-codes' ) ) {
			$data = [
				'data' => [
					'license_codes' => [
						[
							'id'           => 100 + ( ++$this->licensed ),
							'code'         => 'TEST-CODE',
							'product_name' => 'Test',
							'product_slug' => 'power-shop',
							'download_url' => '',
						],
					],
				],
			];
		} elseif ( str_contains( $url, '/site-sync' ) ) {
			++$this->opened;
			$data = [
				'status'  => 200,
				'message' => 'ok',
				'data'    => [],
			];
		}
		return [
			'headers'  => [],
			'body'     => (string) \wp_json_encode( $data ),
			'response' => [
				'code'    => $status,
				'message' => '',
			],
			'cookies'  => [],
		];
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
	 * @param string      $period    訂閱週期
	 * @param string|null $host_type 開站架構，null 代表不開站的訂閱商品
	 * @param bool        $license   是否附授權碼
	 */
	private function create_product( string $period, ?string $host_type, bool $license = false ): int {
		$product = new \WC_Product_Subscription();
		$product->set_name( "開站方案 {$period}" );
		$product->set_regular_price( '100' );
		$product->set_virtual( true );
		$product->update_meta_data( '_subscription_price', '100' );
		$product->update_meta_data( '_subscription_period', $period );
		$product->update_meta_data( '_subscription_period_interval', '1' );
		$product->update_meta_data( '_subscription_length', '0' );
		if ( $host_type ) {
			$product->update_meta_data( LinkedSites::HOST_TYPE_FIELD_NAME, $host_type );
			$product->update_meta_data( LinkedSites::LINKED_SITE_FIELD_NAME, 'template' );
			$product->update_meta_data( LinkedSites::OPEN_SITE_PLAN_FIELD_NAME, 'plan' );
		}
		if ( $license ) {
			$product->update_meta_data(
				LinkedLC::FIELD_NAME,
				[
					[
						'product_slug' => 'power-shop',
						'quantity'     => '1',
					],
				]
			);
		}
		return $product->save();
	}

	/**
	 * 真實的購物車 → 結帳 → 付款完成
	 *
	 * @param array<int, int> $product_ids 商品
	 * @return array{0: \WC_Order, 1: array<int, int>} 訂單、依商品順序的訂閱 id
	 */
	private function checkout( array $product_ids ): array {
		\wp_set_current_user( $this->customer_id );
		\wc_load_cart();
		\WC()->session->init();
		\WC()->cart->empty_cart();
		foreach ( $product_ids as $product_id ) {
			$this->assertNotFalse( \WC()->cart->add_to_cart( $product_id ) );
		}
		\WC()->cart->calculate_totals();

		$data     = [
			'billing_first_name' => 'Test',
			'billing_last_name'  => 'Customer',
			'billing_email'      => 'customer@example.com',
			'payment_method'     => '',
			'terms'              => 1,
		];
		$order_id = \WC()->checkout()->create_order( $data );
		$this->assertIsInt( $order_id );
		$order = \wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );
		\do_action( 'woocommerce_checkout_order_processed', $order_id, $data, $order );
		$order->payment_complete();

		$subscription_ids = [];
		foreach ( \wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'parent' ] ) as $subscription ) {
			$this->assertSame( 'active', $subscription->get_status() );
			foreach ( $subscription->get_items() as $item ) {
				$subscription_ids[ array_search( $item->get_product_id(), $product_ids, true ) ] = $subscription->get_id();
			}
		}
		ksort( $subscription_ids );
		return [ \wc_get_order( $order_id ), $subscription_ids ];
	}

	/** @param array<int, mixed> $responses 開站回應 */
	private function record( \WC_Order_Item $item, array $responses ): void {
		$item->update_meta_data( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY, (string) \wp_json_encode( $responses ) );
		$item->save();
	}

	/** 改成舊版的資料：整張訂單的網站都綁在第一筆訂閱 */
	private function bind_all_to( int $holder, int $other, array $site_ids ): void {
		foreach ( [ [ $holder, $site_ids ], [ $other, [] ] ] as [ $id, $ids ] ) {
			$subscription = \wcs_get_subscription( $id );
			$subscription->delete_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY );
			foreach ( $ids as $site_id ) {
				$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id );
			}
			$subscription->save();
		}
	}

	/** @param array<int, string> $site_ids 綁定的網站 */
	private function create_subscription( array $site_ids, ?string $opened = null ): int {
		$product_id = $this->create_subscription_product();
		\wp_set_object_terms( $product_id, 'subscription', 'product_type' );
		$order = \wc_create_order( [ 'customer_id' => $this->customer_id ] );
		$order->add_product( \wc_get_product( $product_id ) );
		$order->save();
		if ( $opened ) {
			foreach ( $order->get_items() as $item ) {
				$item->update_meta_data( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY, (string) \wp_json_encode( [ [ 'status' => 201, 'data' => [ 'websiteId' => $opened ] ] ] ) );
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
		foreach ( $site_ids as $site_id ) {
			$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id );
		}
		$subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ) ] );
		$subscription->save();
		return $subscription->get_id();
	}

	private function add_license( int $id ): void {
		$subscription = \wcs_get_subscription( $id );
		$subscription->add_meta_data( 'lc_id', '101' );
		$subscription->save();
	}

	private function set_status( int $id, string $status ): void {
		\wcs_get_subscription( $id )->update_status( $status );
	}

	/** @return array<int, string> 執行這筆訂閱所有等待中的停用排程，回傳送出的請求（同一個請求只列一次） */
	private function run_schedules( int $id ): array {
		$this->requests = [];
		foreach ( [ DisableSiteScheduler::get_hook(), self::EXPIRE_HOOK ] as $hook ) {
			foreach ( \as_get_scheduled_actions( [ 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ] ) as $action_id => $action ) {
				if ( (int) ( $action->get_args()[0]['subscription_id'] ?? 0 ) === $id ) {
					\ActionScheduler_QueueRunner::instance()->process_action( $action_id );
				}
			}
		}
		return array_values( array_unique( $this->requests ) );
	}

	/** @return array<int, string> */
	private function cancel( int $id ): array {
		$this->set_status( $id, 'cancelled' );
		return $this->run_schedules( $id );
	}

	/** @return array<int, string> */
	private function recover( int $id ): array {
		$this->requests = [];
		$this->set_status( $id, 'active' );
		return array_values( array_unique( $this->requests ) );
	}

	/** @return array<int, string> */
	private function sites( int $id ): array {
		return array_values( ShopSubscription::get_linked_site_ids( $id ) );
	}

	private function notes( int $id ): string {
		return implode( "\n", array_column( \wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) );
	}

	/** 走真實的丟垃圾桶流程；HPOS 的 hook 是 WCS 載入時依設定掛上的，測試中途切換要補掛 */
	private function trash( int $id ): void {
		if ( 'legacy' !== $this->storage ) {
			\WC_Subscriptions_Manager::attach_wc_dependant_hooks();
		}
		\wcs_get_subscription( $id )->delete( false );
		\wp_cache_flush();
		$this->assertSame( 'trash', \wcs_get_subscription( $id )->get_status() );
	}

	// ========== M1：同一張訂單有多筆訂閱 ==========

	/** @dataProvider storages */
	public function test_混合結帳_新開的站綁到各自的訂閱並各自停用( string $storage ): void {
		$this->storage          = $storage;
		[ $order, [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );

		$this->assertNotSame( $a, $b );
		$this->assertSame( 2, $this->opened, '每個商品只開一個站' );
		$this->assertSame( [ [ self::X ], [ self::Y ] ], [ $this->sites( $a ), $this->sites( $b ) ] );
		foreach ( [ $a, $b ] as $id ) {
			$this->assertCount( 1, (array) \wcs_get_subscription( $id )->get_meta( 'email_payloads_tmp' ) );
			$this->assertNotSame( '', \wcs_get_subscription( $id )->get_meta( SiteSync::SITE_URL_META_KEY ) );
			$this->assertTrue( \as_has_scheduled_action( 'powerhouse_delay_send_email', [ 'to' => 'customer@example.com', 'subscription_id' => $id ] ) );
		}

		// 付款事件重送不會再開站
		foreach ( [ $a, $b ] as $id ) {
			SiteSync::instance()->site_sync_by_subscription( \wcs_get_subscription( $id ), [] );
		}
		$this->assertSame( 2, $this->opened );

		$this->assertSame( [ 'stop ' . self::X ], $this->cancel( $a ) );
		$this->assertSame( [ 'start ' . self::X ], $this->recover( $a ) );
		$this->assertSame( [ 'stop ' . self::Y ], $this->cancel( $b ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳_舊資料全綁在一筆時依開站紀錄判斷歸屬( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$this->bind_all_to( $a, $b, [ self::X, self::Y ] );

		// 更舊的版本把整張訂單累積的回應寫進每個項目，項目自己的是最後一筆
		$items     = array_values( \wcs_get_subscription( $a )->get_parent()->get_items() );
		$responses = array_map( static fn( $item ) => current( json_decode( $item->get_meta( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY ), true ) ), $items );
		$this->record( $items[1], $responses );

		$this->assertSame( [ 'stop ' . self::X ], $this->cancel( $a ) );
		$this->assertStringContainsString( '保留網站，未停用：' . self::Y . "（屬於同一張訂單的其他有效訂閱 #{$b}）", $this->notes( $a ) );

		$this->record( $items[1], [ $responses[1] ] );

		// 另一筆也結束後，原本保留的站照常停用；恢復它時只啟用自己的站
		$this->assertContains( 'stop ' . self::Y, $this->cancel( $b ) );
		$this->assertSame( [ 'start ' . self::Y ], $this->recover( $b ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳_取消沒有綁定紀錄的那一筆不影響另一筆( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$this->bind_all_to( $a, $b, [ self::X, self::Y ] );

		$this->assertSame( [], $this->cancel( $b ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳_WPCD_無法判斷歸屬時保留並寫明網站與原因( string $storage ): void {
		$this->storage             = $storage;
		[ $order, [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'wpcd' ), $this->create_product( 'year', 'wpcd' ) ] );
		$this->assertSame( 2, $this->opened );
		$this->wpcd_callback( $order, '5001' );
		$this->wpcd_callback( $order, '5002' );
		$holder = $this->sites( $a ) ? $a : $b;
		$other  = $holder === $a ? $b : $a;
		$this->assertSame( [ '5001', '5002' ], $this->sites( $holder ), '無法確定時維持現行綁法' );

		$this->assertSame( [], $this->cancel( $holder ) );
		$this->assertStringContainsString( "保留網站，未停用：5001（同一張訂單還有其他有效訂閱 #{$other}，無法判斷網站屬於哪一筆", $this->notes( $holder ) );
		$this->assertStringContainsString( '保留網站，未停用：5002（', $this->notes( $holder ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳_只有一筆會開站時網站歸那一筆( string $storage ): void {
		$this->storage = $storage;
		foreach ( [ 0, 1 ] as $site_index ) {
			$hosts                = [ null, null ];
			$hosts[ $site_index ] = 'wpcd';
			[ $order, $ids ]      = $this->checkout( [ $this->create_product( 'month', $hosts[0] ), $this->create_product( 'year', $hosts[1] ) ] );
			$this->wpcd_callback( $order, "600{$site_index}" );

			$this->assertSame( [ "600{$site_index}" ], $this->sites( $ids[ $site_index ] ) );
			$this->assertSame( [], $this->cancel( $ids[ 1 - $site_index ] ) );
			$this->assertContains( "stop 600{$site_index}", $this->cancel( $ids[ $site_index ] ) );
		}
	}

	private function wpcd_callback( \WC_Order $order, string $site_id ): void {
		$_SERVER['REMOTE_ADDR'] = '103.153.176.121';
		$request                = new \WP_REST_Request( 'POST', '/power-partner/customer-notification' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) \wp_json_encode(
				[
					'CUSTOMER_ID'  => $this->customer_id,
					'REF_ORDER_ID' => $order->get_id(),
					'NEW_SITE_ID'  => $site_id,
					'FRONTURL'     => "https://{$site_id}.example.com",
				]
			)
		);
		\rest_get_server();
		$this->assertSame( 200, \rest_do_request( $request )->get_data()['status'] );
	}

	/** @dataProvider storages */
	public function test_混合結帳_授權碼可能屬於另一筆的商品時保留( string $storage ): void {
		$this->storage = $storage;
		// 授權碼只掛在 B 的商品，但每筆訂閱都會為整張訂單建立一份
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', null ), $this->create_product( 'year', null, true ) ] );
		foreach ( [ $a => '101', $b => '102' ] as $id => $lc_id ) {
			$this->assertSame( $lc_id, (string) \wcs_get_subscription( $id )->get_meta( 'lc_id' ) );
		}

		$this->assertSame( [], $this->cancel( $a ) );
		$this->assertStringContainsString( "#101（同一張訂單還有其他有效訂閱 #{$b}", $this->notes( $a ) );
		$this->assertSame( [ 'expire 102' ], $this->cancel( $b ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳_授權碼只屬於取消的那一筆時照常停用( string $storage ): void {
		$this->storage   = $storage;
		[ , [ $a ] ] = $this->checkout( [ $this->create_product( 'month', null, true ), $this->create_product( 'year', null ) ] );
		$this->assertSame( [ 'expire 101' ], $this->cancel( $a ) );
	}

	/** @dataProvider storages */
	public function test_另一筆訂閱的每種狀態( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$this->bind_all_to( $a, $b, [ self::X, self::Y ] );
		$this->set_status( $a, 'cancelled' );

		foreach ( [ 'on-hold', 'active', 'pending-cancel' ] as $status ) {
			$this->set_status( $b, $status );
			$this->requests = [];
			DisableSiteScheduler::action_callback( [ 'subscription_id' => $a ] );
			$this->assertNotContains( 'stop ' . self::Y, $this->requests, $status );
			$this->assertContains( 'stop ' . self::X, $this->requests, $status );
		}

		$this->set_status( $b, 'cancelled' );
		$this->requests = [];
		DisableSiteScheduler::action_callback( [ 'subscription_id' => $a ] );
		$this->assertContains( 'stop ' . self::Y, $this->requests );
	}

	/** @dataProvider storages */
	public function test_同一商品在兩筆訂閱_查詢失敗_都視為無法判斷( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$this->bind_all_to( $a, $b, [ self::X, self::Y ] );

		$break = static fn( $sql ) => str_contains( (string) $sql, 'parent_order_id IN (' ) || str_contains( (string) $sql, 'post_parent IN (' ) ? 'SELECT broken FROM no_such_table' : $sql;
		\add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		$this->set_status( $a, 'cancelled' );
		$this->requests = [];
		DisableSiteScheduler::action_callback( [ 'subscription_id' => $a ] );
		\remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( false );
		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( '無法確認同一張訂單是否還有其他訂閱', $this->notes( $a ) );

		$product = current( \wcs_get_subscription( $a )->get_items() )->get_product();
		\wcs_get_subscription( $b )->add_product( $product );
		DisableSiteScheduler::action_callback( [ 'subscription_id' => $a ] );
		$this->assertSame( [], $this->requests );
		$this->assertStringContainsString( self::X . '（同一張訂單還有其他有效訂閱', $this->notes( $a ) );
	}

	/** @dataProvider storages */
	public function test_切換出去的訂閱仍有效時保留無法判斷的網站( string $storage ): void {
		$this->storage = $storage;
		$old           = $this->create_subscription( [ self::X ], self::X );
		$new           = $this->create_subscription( [] );
		$switch_order  = \wcs_get_subscription( $new )->get_parent();
		\WCS_Related_Order_Store::instance()->add_relation( $switch_order, \wcs_get_subscription( $old ), 'switch' );
		foreach ( \wcs_get_subscription( $old )->get_items() as $item ) {
			$item->delete( true );
		}

		$this->assertSame( [], $this->cancel( $old ) );
		$this->assertStringContainsString( "其他有效訂閱 #{$new}", $this->notes( $old ) );
	}

	// ========== M2：執行當下複查狀態 ==========

	/** @dataProvider storages */
	public function test_排程執行時訂閱不是已取消或已到期就不停用( string $storage ): void {
		$this->storage = $storage;
		\add_filter( 'woocommerce_can_subscription_be_updated_to_pending-cancel', '__return_true' );
		\add_filter( 'woocommerce_can_subscription_be_updated_to_on-hold', '__return_true' );
		foreach ( [ 'pending-cancel', 'on-hold' ] as $status ) {
			$id = $this->create_subscription( [ self::X ] );
			$this->set_status( $id, 'cancelled' );
			$subscription = \wcs_get_subscription( $id );
			$subscription->update_dates( [ 'end' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ) ] );
			$this->set_status( $id, $status );

			$this->assertSame( $status, \wcs_get_subscription( $id )->get_status() );
			$this->assertSame( [], $this->run_schedules( $id ), $status );
			$this->assertStringContainsString( '未停用網站：訂閱目前不是已取消或已過期', $this->notes( $id ) );

			// 之後真的結束時會重新排程，不會漏停
			$this->assertSame( [ 'stop ' . self::X ], $this->cancel( $id ), $status );
		}
	}

	/** @dataProvider storages */
	public function test_恢復後重複執行舊排程不停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::X ] );
		$this->add_license( $id );
		$this->cancel( $id );
		$this->recover( $id );

		$this->requests = [];
		DisableSiteScheduler::action_callback( [ 'subscription_id' => $id ] );
		ExpireHandler::action_callback(
			[
				'lc_ids'          => [ '101' ],
				'subscription_id' => $id,
			]
		);
		$this->assertSame( [], $this->requests );
	}

	/** @dataProvider storages */
	public function test_續訂失敗後補繳不停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::X ] );
		$this->set_status( $id, 'on-hold' );
		$this->assertSame( [], $this->run_schedules( $id ) );
		$this->set_status( $id, 'active' );
		$this->assertSame( [], $this->run_schedules( $id ) );
	}

	// ========== S1：垃圾桶 ==========

	/** @dataProvider storages */
	public function test_另一筆在垃圾桶_看丟棄前的狀態( string $storage ): void {
		$this->storage = $storage;
		$other         = $this->create_subscription( [ self::X ] );
		$this->add_license( $other );
		$this->set_status( $other, 'cancelled' );
		$this->trash( $other );
		$id = $this->create_subscription( [ self::X ] );
		$this->add_license( $id );
		$this->assertSame( [ 'stop ' . self::X, 'expire 101' ], $this->cancel( $id ) );

		// 看不出丟棄前狀態、或丟棄前不是已結束 → 保守保留
		foreach ( [ null, 'wc-pending', 'wc-active' ] as $trashed_from ) {
			$subscription = \wcs_get_subscription( $other );
			$subscription->delete_meta_data( '_wp_trash_meta_status' );
			if ( $trashed_from ) {
				$subscription->add_meta_data( '_wp_trash_meta_status', $trashed_from );
			}
			$subscription->save_meta_data();
			$id = $this->create_subscription( [ self::X ] );
			$this->add_license( $id );
			$this->assertSame( [], $this->cancel( $id ), (string) $trashed_from );
		}
	}

	/** @dataProvider storages */
	public function test_啟用中直接丟垃圾桶_WCS_會先取消_照常停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::X ] );
		$this->trash( $id );
		$this->assertSame( [ 'stop ' . self::X ], $this->run_schedules( $id ) );
	}

	// ========== S4：恢復已解除綁定的訂閱 ==========

	/** @dataProvider storages */
	public function test_恢復已改綁的舊訂閱不重啟網站( string $storage ): void {
		$this->storage = $storage;
		$old           = $this->create_subscription( [ self::X ], self::X );
		$new           = $this->create_subscription( [] );
		ShopSubscription::change_linked_site_ids( $new, [ self::X ] );
		$this->cancel( $old );
		$this->cancel( $new );

		$this->assertSame( [], $this->recover( $old ) );
		$this->assertStringContainsString( '未重新啟用網站：此訂閱的網站綁定已解除', $this->notes( $old ) );
		$this->assertSame( [ 'start ' . self::X ], $this->recover( $new ) );
	}

	/** @dataProvider storages */
	public function test_恢復_沒有解綁標記的舊資料( string $storage ): void {
		$this->storage = $storage;
		// 更新前就改綁：舊訂閱沒有標記，但網站已經綁在別的訂閱
		$old = $this->create_subscription( [], self::X );
		$new = $this->create_subscription( [ self::X ] );
		$this->cancel( $old );
		$this->assertSame( [], $this->recover( $old ) );
		$this->assertStringContainsString( "屬於訂閱 #{$new}", $this->notes( $old ) );

		// 從來沒有綁定紀錄的舊訂閱照常啟用
		$plain = $this->create_subscription( [], self::Y );
		$this->cancel( $plain );
		$this->assertSame( [ 'start ' . self::Y ], $this->recover( $plain ) );
	}

	// ========== S2：備註列出需要手動停用的網站 ==========

	/** @dataProvider storages */
	public function test_只解除綁定的網站寫在備註_改綁走的不寫( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::X, self::Y, '5001' ], self::X );
		$other         = $this->create_subscription( [] );
		ShopSubscription::change_linked_site_ids( $other, [ self::Y ] );
		ShopSubscription::remove_linked_site_ids( [ self::X, '5001' ] );

		$this->assertSame( [], $this->cancel( $id ) );
		$notes = $this->notes( $id );
		$this->assertStringContainsString( '如需停用請手動處理：' . self::X . '、5001', $notes );
		$this->assertStringNotContainsString( '手動處理：' . self::Y, $notes );
	}

	// ========== 改綁、加綁之後的歸屬 ==========

	/** @dataProvider storages */
	public function test_混合結帳的站改綁到同一張訂單的另一筆後跟著新訂閱( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$this->bind( $a, self::Y );
		$this->assertSame( [ [ self::X, self::Y ], [] ], [ $this->sites( $a ), $this->sites( $b ) ] );

		$this->assertSame( [ 'stop ' . self::X, 'stop ' . self::Y ], $this->cancel( $a ) );
		$this->assertSame( [ 'start ' . self::X, 'start ' . self::Y ], $this->recover( $a ) );
		$this->assertSame( [], $this->cancel( $b ) );
		$this->assertSame( [], $this->recover( $b ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳的站改綁到別張訂單的訂閱後跟著新訂閱( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$new                 = $this->create_subscription( [] );
		$this->bind( $new, self::Y );

		$this->assertSame( [], $this->cancel( $b ) );
		$this->assertSame( [ 'stop ' . self::X ], $this->cancel( $a ) );
		$this->assertSame( [ 'stop ' . self::Y ], $this->cancel( $new ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳的訂閱加綁別處的站後照常停用( string $storage ): void {
		$this->storage       = $storage;
		[ , [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		$this->bind( $a, 'manual-uuid' );
		$this->bind( $a, '5001' );

		$this->assertSame( [ 'stop ' . self::X, 'stop manual-uuid', 'stop 5001' ], $this->cancel( $a ) );
		$this->assertSame( [ 'stop ' . self::Y ], $this->cancel( $b ) );
	}

	/** @dataProvider storages */
	public function test_沒有開站完成標記的舊訂單_對不上紀錄的站仍保守保留( string $storage ): void {
		$this->storage             = $storage;
		[ $order, [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'powercloud' ), $this->create_product( 'year', 'powercloud' ) ] );
		foreach ( $order->get_items() as $item ) {
			$item->delete_meta_data( SiteSync::SITE_SYNC_DONE_META_KEY );
			$item->save();
		}
		$this->bind( $a, 'unknown-uuid' );

		$this->assertSame( [ 'stop ' . self::X ], $this->cancel( $a ) );
		$this->assertStringContainsString( '保留網站，未停用：unknown-uuid（', $this->notes( $a ) );
	}

	/** @dataProvider storages */
	public function test_混合結帳_WPCD_手動分開後各自停用( string $storage ): void {
		$this->storage             = $storage;
		[ $order, [ $a, $b ] ] = $this->checkout( [ $this->create_product( 'month', 'wpcd' ), $this->create_product( 'year', 'wpcd' ) ] );
		$this->wpcd_callback( $order, '5001' );
		$this->wpcd_callback( $order, '5002' );
		[ $holder, $other ] = $this->sites( $a ) ? [ $a, $b ] : [ $b, $a ];
		$this->bind( $other, '5002' );

		$this->assertSame( [ 'stop 5002' ], $this->cancel( $other ) );
		$this->recover( $other );
		// 5001 從來沒有明確指定給誰，仍保留
		$this->assertSame( [], $this->cancel( $holder ) );
	}

	/** 後台把一個網站綁到訂閱，並從其他訂閱移除 */
	private function bind( int $id, string $site_id ): void {
		$this->assertTrue( ShopSubscription::change_linked_site_ids( $id, [ ...$this->sites( $id ), $site_id ] ) );
	}
}
