<?php
/**
 * 停用失敗自動重試，而且停用成功過一次就不再停（issue #62）× WooCommerce 訂單儲存方式
 *
 * 每個案例都走真實的訂閱狀態轉換、ActionScheduler 與 REST，只模擬雲端回應。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\Powerhouse\Domains\Subscription\Shared\Enums\Action;
use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Api\PowerCloudApiKey;
use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Domains\Site\Services\SiteDisabler;
use J7\PowerPartner\Domains\Site\Services\SiteState;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * @group site
 * @group hpos
 */
class SiteDisableRetryTest extends TestCase {

	private const WPCD  = '5001';
	private const CLOUD = 'aaaaaaaa-0000-4000-8000-00000000000a';

	private string $storage = 'legacy';

	/** @var array<int, string> 送出停用的網站 id */
	private array $stops = [];

	/** @var array<int, string> 送出啟用的網站 id */
	private array $starts = [];

	/** @var array{0: int, 1: string} 停用請求的回應 */
	private array $stop_response = [ 200, '{"status":200}' ];

	/** @var array{0: int, 1: string} 查詢單一網站的回應 */
	private array $site_response = [ 200, '{"status":"running"}' ];

	/** @var array<int, string> 舊架構已停用的網站 id */
	private array $closed = [];

	/** 沒有收到回應時的錯誤 */
	private string $transport_error = 'cURL error 28: Operation timed out';

	/** @var array{0: int, 1: string} 手動啟用或停用的回應 */
	private array $toggle_response = [ 200, '{"status":200}' ];

	private int $customer_id = 0;

	private int $product_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();

		\update_option( Connect::PARTNER_ID_OPTION_NAME, '777' );
		PowerCloudApiKey::set( 'test-key' );
		if ( ! \has_action( DisableSiteScheduler::get_hook() ) ) {
			DisableSiteScheduler::register();
		}
		if ( ! \has_action( SiteState::RETRY_HOOK ) ) {
			SiteDisabler::register();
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
				$response = [ 200, '{"status":200}' ];
				if ( str_contains( (string) $url, '/disable-site' ) ) {
					$this->stops[] = (string) ( json_decode( (string) $args['body'], true )['site_id'] ?? '' );
					$response      = $this->stop_response;
				} elseif ( preg_match( '#/wordpress/([^/]+)/stop#', (string) $url, $matches ) ) {
					$this->stops[] = $matches[1];
					$response      = $this->stop_response;
				} elseif ( str_contains( (string) $url, '/enable-site' ) ) {
					$this->starts[] = (string) ( json_decode( (string) $args['body'], true )['site_id'] ?? '' );
				} elseif ( preg_match( '#/wordpress/([^/]+)/start#', (string) $url, $matches ) ) {
					$this->starts[] = $matches[1];
				} elseif ( str_contains( (string) $url, '/toggle-site' ) ) {
					$response = $this->toggle_response;
				} elseif ( str_contains( (string) $url, '/apps?' ) ) {
					$response = [ 200, (string) \wp_json_encode( [ 'status' => 200, 'data' => [ 'list' => array_map( static fn( $id ): array => [ 'ID' => $id ], $this->closed ) ] ] ) ];
				} elseif ( str_contains( (string) $url, '/websites/' ) ) {
					$response = $this->site_response;
				}
				return 0 === $response[0] ? new \WP_Error( 'http_request_failed', $this->transport_error ) : [
					'headers'  => [],
					'body'     => $response[1],
					'response' => [
						'code'    => $response[0],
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

	/** @return array<string, array{0: string, 1: string, 2: array{0: int, 1: string}, 3: string}> 儲存方式 × 各種失敗 */
	public function failures(): array {
		$cases = [];
		foreach ( $this->storages() as $label => [ $storage ] ) {
			$cases[ "{$label}：舊架構 HTTP 500" ]            = [ $storage, self::WPCD, [ 500, '' ], 'HTTP 500' ];
			$cases[ "{$label}：舊架構 HTTP 200 但 body 是 500" ] = [ $storage, self::WPCD, [ 200, '{"status":500,"message":"disabled failed"}' ], 'disabled failed' ];
			$cases[ "{$label}：新架構忙碌" ]                  = [ $storage, self::CLOUD, [ 409, '{"message":"網站有進行中的操作"}' ], '網站有進行中的操作' ];
		}
		return $cases;
	}

	/** @param array<int, string> $site_ids 綁定的網站 */
	private function create_subscription( array $site_ids ): int {
		$this->product_id = $this->create_subscription_product();
		\wp_set_object_terms( $this->product_id, 'subscription', 'product_type' );
		$order = \wc_create_order( [ 'customer_id' => $this->customer_id ] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->add_product( \wc_get_product( $this->product_id ) );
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

	/** @return array<int, \ActionScheduler_Action> 這筆訂閱等待中的排程 */
	private function pending( string $hook, int $id ): array {
		return array_filter(
			\as_get_scheduled_actions( [ 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ] ),
			static fn( $action ): bool => (int) ( $action->get_args()[0]['subscription_id'] ?? 0 ) === $id
		);
	}

	/** 執行這筆訂閱等待中的排程，回傳執行了幾個 */
	private function run_pending( string $hook, int $id ): int {
		$actions = $this->pending( $hook, $id );
		foreach ( array_keys( $actions ) as $action_id ) {
			\ActionScheduler_QueueRunner::instance()->process_action( $action_id );
		}
		return count( $actions );
	}

	private function end_and_disable( int $id ): void {
		\wcs_get_subscription( $id )->update_status( 'cancelled' );
		$this->assertSame( 1, $this->run_pending( DisableSiteScheduler::get_hook(), $id ) );
	}

	/** @param array{0: int, 1: string} $response 停用請求的回應 */
	private function stop_on_cloud( array $response ): int {
		$this->stop_response = $response;
		$id                  = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		return $id;
	}

	/** @return array<string, mixed>|null 停用紀錄 */
	private function state( int $id, string $site_id ): ?array {
		return SiteState::get( \wcs_get_subscription( $id ), $site_id );
	}

	/** 把送出時間往前推，模擬排程很晚才執行 */
	private function rewind( int $id, string $site_id ): void {
		$subscription     = \wcs_get_subscription( $id );
		$state            = $this->state( $id, $site_id );
		$state['seen_at'] = time() - SiteDisabler::CONFIRM_WINDOW - 60;
		$subscription->update_meta_data( SiteState::META_PREFIX . $site_id, $state );
		$subscription->save();
	}

	private function notes( int $id ): string {
		return implode( "\n", array_column( \wc_get_order_notes( [ 'order_id' => $id ] ), 'content' ) );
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

	// ========== 自動重試 ==========

	/**
	 * @dataProvider failures
	 * @param array{0: int, 1: string} $response 停用請求的回應
	 */
	public function test_重試成功後停止重試並清除進度( string $storage, string $site_id, array $response, string $reason ): void {
		$this->storage       = $storage;
		$this->stop_response = $response;
		$id                  = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );

		$progress = $this->status( $site_id )['progress'];
		$this->assertSame( [ SiteState::STEP_RETRYING, $reason ], [ $progress['step'], $progress['reason'] ] );
		$this->assertNotNull( $progress['next_at'] );
		$this->assertStringContainsString( '停用網站失敗', $this->notes( $id ) );
		$this->assertStringNotContainsString( '已停用網站', $this->notes( $id ) );
		$this->assertSame( [ $site_id ], $this->get( 'ended-sites' )['site_ids'] );

		$this->stop_response = [ 200, '{"status":200}' ];
		$this->assertSame( 1, $this->run_pending( SiteState::RETRY_HOOK, $id ) );

		$this->assertSame( [ $site_id, $site_id ], $this->stops );
		$this->assertStringContainsString( '已停用網站', $this->notes( $id ) );
		$this->assertNull( $this->status( $site_id )['progress'] );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
	}

	/** @dataProvider storages */
	public function test_重試間隔逐次拉長_用完後保留原因不再重試( string $storage ): void {
		$this->storage       = $storage;
		$this->stop_response = [ 500, '{"message":"boom"}' ];
		$id                  = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );

		foreach ( SiteDisabler::RETRY_DELAYS as $delay ) {
			$actions = $this->pending( SiteState::RETRY_HOOK, $id );
			$this->assertCount( 1, $actions );
			$this->assertEqualsWithDelta( time() + $delay, reset( $actions )->get_schedule()->get_date()->getTimestamp(), 60 );
			$this->run_pending( SiteState::RETRY_HOOK, $id );
		}

		$this->assertCount( 1 + count( SiteDisabler::RETRY_DELAYS ), $this->stops );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
		$this->assertSame(
			[
				'step'    => SiteState::STEP_FAILED,
				'reason'  => 'boom',
				'next_at' => null,
			],
			$this->status( self::WPCD )['progress']
		);
		$this->assertStringContainsString( '不再自動重試，請手動處理', $this->notes( $id ) );
	}

	/** @dataProvider storages */
	public function test_重試期間訂閱恢復時取消重試( string $storage ): void {
		$this->storage       = $storage;
		$this->stop_response = [ 500, '' ];
		$id                  = $this->create_subscription( [ self::WPCD, self::CLOUD ] );
		$this->end_and_disable( $id );
		$this->assertCount( 2, $this->pending( SiteState::RETRY_HOOK, $id ) );
		$this->stops = [];

		// 付款方式不支援重新啟用時 WCS 會擋，這裡只關心恢復之後的事
		\add_filter( 'woocommerce_can_subscription_be_updated_to_active', '__return_true' );
		\wcs_get_subscription( $id )->update_status( 'active' );

		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
		$this->assertNull( SiteState::get( \wcs_get_subscription( $id ), self::WPCD ) );
		$this->assertNull( SiteState::get( \wcs_get_subscription( $id ), self::CLOUD ) );
		$this->assertSame( [], $this->stops );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function live_statuses(): array {
		$cases = [];
		foreach ( $this->storages() as $label => [ $storage ] ) {
			foreach ( [ 'active', 'on-hold', 'pending-cancel', 'pending' ] as $status ) {
				$cases[ "{$label}：{$status}" ] = [ $storage, $status ];
			}
		}
		return $cases;
	}

	/** 直接改資料表，模擬沒有觸發恢復事件的狀態變更 */
	private function force_status( int $id, string $status ): void {
		global $wpdb;
		if ( 'legacy' === $this->storage ) {
			$wpdb->update( $wpdb->posts, [ 'post_status' => "wc-{$status}" ], [ 'ID' => $id ] );
		} else {
			$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'status' => "wc-{$status}" ], [ 'id' => $id ] );
		}
		\wp_cache_flush();
	}

	/** @dataProvider live_statuses */
	public function test_執行當下訂閱不是結束狀態時_第一次與重試都不停用( string $storage, string $status ): void {
		$this->storage = $storage;
		$first         = $this->create_subscription( [ self::WPCD ] );
		\wcs_get_subscription( $first )->update_status( 'cancelled' );
		$this->force_status( $first, $status );
		$this->run_pending( DisableSiteScheduler::get_hook(), $first );
		$this->assertSame( [], $this->stops );
		$this->assertStringContainsString( '未停用網站：訂閱目前不是已取消或已過期', $this->notes( $first ) );

		$retry               = $this->create_subscription( [ '5002' ] );
		$this->stop_response = [ 500, '' ];
		$this->end_and_disable( $retry );
		$this->stops = [];
		$this->force_status( $retry, $status );
		$this->assertSame( 1, $this->run_pending( SiteState::RETRY_HOOK, $retry ) );

		$this->assertSame( [], $this->stops );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $retry ) );
		$this->assertStringContainsString( '取消停用網站的重試', $this->notes( $retry ) );
	}

	/** @dataProvider storages */
	public function test_重試前網站綁到其他有效訂閱或解除綁定時不停用( string $storage ): void {
		$this->storage       = $storage;
		$this->stop_response = [ 500, '' ];
		$ended               = $this->create_subscription( [ self::WPCD, '5002' ] );
		$this->end_and_disable( $ended );
		$this->stops = [];

		// 5001 同時綁到有效訂閱；5002 解除綁定
		$live = $this->create_subscription( [ self::WPCD ] );
		ShopSubscription::remove_linked_site_ids( [ '5002' ] );
		$this->assertSame( 2, $this->run_pending( SiteState::RETRY_HOOK, $ended ) );

		$this->assertSame( [], $this->stops );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $ended ) );
		$this->assertStringContainsString( "仍綁在其他有效訂閱 #{$live}", $this->notes( $ended ) );
		$this->assertStringContainsString( '網站已不綁在此訂閱', $this->notes( $ended ) );
	}

	/** @dataProvider storages */
	public function test_查不到綁定的訂閱時_第一次與重試都不停用( string $storage ): void {
		global $wpdb;
		$this->storage = $storage;
		$break         = static fn( $sql ) => str_contains( (string) $sql, 'SELECT DISTINCT' ) && str_contains( (string) $sql, SiteSync::LINKED_SITE_IDS_META_KEY ) ? 'SELECT broken FROM no_such_table' : $sql;
		$run_broken    = static function ( callable $run ) use ( $wpdb, $break ): void {
			\add_filter( 'query', $break );
			$suppressed = $wpdb->suppress_errors( true );
			$run();
			$wpdb->suppress_errors( $suppressed );
			\remove_filter( 'query', $break );
		};

		$first = $this->create_subscription( [ self::WPCD ] );
		$run_broken( fn() => $this->end_and_disable( $first ) );
		$this->assertSame( [], $this->stops );
		$this->assertStringContainsString( '無法確認是否綁在其他訂閱', $this->notes( $first ) );

		$this->stop_response = [ 500, '' ];
		$retry               = $this->create_subscription( [ '5002' ] );
		$this->end_and_disable( $retry );
		$this->stops = [];
		$run_broken( fn() => $this->run_pending( SiteState::RETRY_HOOK, $retry ) );
		$this->assertSame( [], $this->stops );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $retry ) );
	}

	/** @return array<string, array{0: array{0: int, 1: string}, 1: string, 2: string}> */
	public function verifications(): array {
		return [
			'已停止'        => [ [ 200, '{"status":"stopped"}' ], SiteState::STEP_DONE, '主機端已確認' ],
			'停用後又被啟動'    => [ [ 200, '{"status":"running","lastActionError":null}' ], SiteState::STEP_DONE, '又被啟動' ],
			'主機端停用失敗'    => [ [ 200, '{"status":"running","lastActionError":"stop failed"}' ], SiteState::STEP_RETRYING, 'stop failed' ],
			'仍在處理這次停用'   => [ [ 200, '{"status":"updating","pendingAction":"STOP","pendingRequestId":"r1"}' ], SiteState::STEP_VERIFYING, '已送出停用網站' ],
			'正在執行其他操作'   => [ [ 200, '{"status":"updating","pendingAction":"START","pendingRequestId":"r2"}' ], SiteState::STEP_FAILED, '不再自動重試' ],
			'暫時查不到狀態'    => [ [ 503, '' ], SiteState::STEP_VERIFYING, '已送出停用網站' ],
		];
	}

	/**
	 * 新架構回 2xx 只代表排進佇列
	 *
	 * @dataProvider verifications
	 * @param array{0: int, 1: string} $response 查詢單一網站的回應
	 */
	public function test_新架構排進佇列後回頭確認結果( array $response, string $step, string $note ): void {
		$id = $this->stop_on_cloud( [ 200, '{"success":true,"requestId":"r1"}' ] );
		$this->assertStringNotContainsString( '已停用網站', $this->notes( $id ) );

		$this->site_response = $response;
		$this->run_pending( SiteState::RETRY_HOOK, $id );

		$this->assertSame( [ self::CLOUD ], $this->stops, '確認結果時不可再送出停用' );
		$this->assertSame( $step, $this->state( $id, self::CLOUD )['step'] );
		$this->assertStringContainsString( $note, $this->notes( $id ) );
		$is_waiting = in_array( $step, [ SiteState::STEP_VERIFYING, SiteState::STEP_RETRYING ], true );
		$this->assertCount( $is_waiting ? 1 : 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
	}

	/** @return array<string, array{0: array{0: int, 1: string}, 1: array{0: int, 1: string}, 2: string}> */
	public function late_verifications(): array {
		$accepted = [ 200, '{"requestId":"r1"}' ];
		$failed   = [ 200, '{"status":"running","lastActionError":"x"}' ];
		return [
			'主機端有錯誤，但不知道是哪個操作' => [ $accepted, $failed, SiteState::STEP_FAILED ],
			'沒收到回應，網站開著'       => [ [ 0, '' ], [ 200, '{"status":"running"}' ], SiteState::STEP_FAILED ],
			'一直查不到狀態'          => [ $accepted, [ 503, '' ], SiteState::STEP_FAILED ],
			'已停止'              => [ $accepted, [ 200, '{"status":"stopped"}' ], SiteState::STEP_DONE ],
		];
	}

	/**
	 * 排程晚了很久才執行：期間可能停用成功、又被打開，分不出來就不可重送
	 *
	 * @dataProvider late_verifications
	 * @param array{0: int, 1: string} $stop 停用請求的回應
	 * @param array{0: int, 1: string} $site 查詢單一網站的回應
	 */
	public function test_太晚才確認結果時不重送( array $stop, array $site, string $step ): void {
		$id = $this->stop_on_cloud( $stop );
		$this->rewind( $id, self::CLOUD );
		$this->site_response = $site;
		$this->run_pending( SiteState::RETRY_HOOK, $id );

		$this->assertSame( [ self::CLOUD ], $this->stops );
		$this->assertSame( $step, $this->state( $id, self::CLOUD )['step'] );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
	}

	/** @return array<string, array{0: array{0: int, 1: string}}> */
	public function unknown_responses(): array {
		return [
			'逾時'        => [ [ 0, '' ] ],
			'主機端回應不明'  => [ [ 502, '{"message":"操作可能已開始"}' ] ],
		];
	}

	/**
	 * @dataProvider unknown_responses
	 * @param array{0: int, 1: string} $response 停用請求的回應
	 */
	public function test_新架構沒收到明確回應時先查狀態_確定沒停成才重試( array $response ): void {
		$id = $this->stop_on_cloud( $response );
		$this->assertSame( SiteState::STEP_VERIFYING, $this->state( $id, self::CLOUD )['step'] );

		$this->run_pending( SiteState::RETRY_HOOK, $id );
		$this->assertSame( SiteState::STEP_RETRYING, $this->state( $id, self::CLOUD )['step'] );
		$this->assertSame( [ self::CLOUD ], $this->stops );

		$this->stop_response = [ 200, '{"status":200}' ];
		$this->run_pending( SiteState::RETRY_HOOK, $id );
		$this->assertSame( [ self::CLOUD, self::CLOUD ], $this->stops );
		$this->assertSame( SiteState::STEP_DONE, $this->state( $id, self::CLOUD )['step'] );
	}

	/** @return array<string, array{0: array{0: int, 1: string}, 1: string, 2: int}> */
	public function pre_retry_states(): array {
		return [
			'沒有人動過'      => [ [ 200, '{"status":"running","lastActionError":"stop failed"}' ], SiteState::STEP_DONE, 2 ],
			'已停用'        => [ [ 200, '{"status":"stopped"}' ], SiteState::STEP_DONE, 1 ],
			'停用後又被打開'    => [ [ 200, '{"status":"running","lastActionError":null}' ], SiteState::STEP_FAILED, 1 ],
			'正在啟動'       => [ [ 200, '{"status":"updating","pendingAction":"START"}' ], SiteState::STEP_FAILED, 1 ],
			'查不到'        => [ [ 503, '' ], SiteState::STEP_RETRYING, 1 ],
		];
	}

	/**
	 * @dataProvider pre_retry_states
	 * @param array{0: int, 1: string} $site 重試前查到的狀態
	 */
	public function test_新架構重試前確認上次失敗後沒有人動過網站( array $site, string $step, int $stops ): void {
		$id                  = $this->stop_on_cloud( [ 200, '{"requestId":"r1"}' ] );
		$this->site_response = [ 200, '{"status":"running","lastActionError":"stop failed"}' ];
		$this->run_pending( SiteState::RETRY_HOOK, $id );
		$this->assertSame( SiteState::STEP_RETRYING, $this->state( $id, self::CLOUD )['step'] );

		$this->site_response = $site;
		$this->stop_response = [ 200, '{"status":200}' ];
		$this->run_pending( SiteState::RETRY_HOOK, $id );
		$this->assertCount( $stops, $this->stops );
		$this->assertSame( $step, $this->state( $id, self::CLOUD )['step'] );
	}

	public function test_舊架構沒收到回應時盡快重送_太晚就不再重送(): void {
		$this->stop_response = [ 0, '' ];
		$id                  = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );
		$actions = $this->pending( SiteState::RETRY_HOOK, $id );
		$this->assertEqualsWithDelta( time() + SiteState::VERIFY_DELAY, reset( $actions )->get_schedule()->get_date()->getTimestamp(), 60 );

		$this->rewind( $id, self::WPCD );
		$this->run_pending( SiteState::RETRY_HOOK, $id );
		$this->assertSame( [ self::WPCD ], $this->stops );
		$this->assertSame( SiteState::STEP_FAILED, $this->state( $id, self::WPCD )['step'] );
	}

	/** @return array<string, array{0: string}> */
	public function both_hosts(): array {
		return [
			'舊架構' => [ self::WPCD ],
			'新架構' => [ self::CLOUD ],
		];
	}

	/** @dataProvider both_hosts */
	public function test_確定沒有連上時照一般間隔重試( string $site_id ): void {
		$this->transport_error = 'cURL error 7: Failed to connect';
		$this->stop_response   = [ 0, '' ];
		$id                    = $this->create_subscription( [ $site_id ] );
		$this->end_and_disable( $id );
		$this->assertSame( SiteState::STEP_RETRYING, $this->state( $id, $site_id )['step'] );
		$actions = $this->pending( SiteState::RETRY_HOOK, $id );
		$this->assertEqualsWithDelta( time() + SiteDisabler::RETRY_DELAYS[0], reset( $actions )->get_schedule()->get_date()->getTimestamp(), 60 );
	}

	// ========== 停用成功過一次就結束 ==========

	/** @dataProvider storages */
	public function test_停用成功後又被打開_不再自動停用只留標示( string $storage ): void {
		$this->storage = $storage;
		$sites         = [ self::WPCD, self::CLOUD ];
		$id            = $this->create_subscription( $sites );
		$this->end_and_disable( $id );
		$this->assertSame( $sites, $this->stops );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );

		// 有人把網站打開之後，停用排程或殘留的重試又執行一次
		DisableSiteScheduler::action_callback( [ 'subscription_id' => $id ] );
		foreach ( $sites as $site_id ) {
			SiteDisabler::retry_callback(
				[
					'subscription_id' => $id,
					'site_id'         => $site_id,
				]
			);
		}
		// 升級時對早已取消的訂閱重新觸發失敗事件，也不算新的一輪
		\do_action( Action::SUBSCRIPTION_FAILED->get_action_hook(), \wcs_get_subscription( $id ), [ 'from_status' => 'cancelled' ] );
		$this->run_pending( DisableSiteScheduler::get_hook(), $id );

		$this->assertSame( $sites, $this->stops );
		$this->assertStringContainsString( '這次訂閱結束後已停用過，不再自動停用', $this->notes( $id ) );
		$this->assertEqualsCanonicalizing( $sites, $this->get( 'ended-sites' )['site_ids'] );
		$this->assertNull( $this->status( self::WPCD )['progress'] );
	}

	/** @dataProvider storages */
	public function test_同一個網站綁在兩筆已結束的訂閱時只停一次( string $storage ): void {
		$this->storage = $storage;
		$first         = $this->create_subscription( [ self::WPCD ] );
		$second        = $this->create_subscription( [ self::WPCD ] );
		\wcs_get_subscription( $second )->update_status( 'cancelled' );
		$this->end_and_disable( $first );
		$this->run_pending( DisableSiteScheduler::get_hook(), $second );
		$this->assertSame( [ self::WPCD ], $this->stops );
	}

	/** @dataProvider storages */
	public function test_訂閱恢復後再次結束_重新停用( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );
		\add_filter( 'woocommerce_can_subscription_be_updated_to_active', '__return_true' );
		\wcs_get_subscription( $id )->update_status( 'active' );
		$this->assertNull( $this->state( $id, self::WPCD ) );
		$this->end_and_disable( $id );
		$this->assertSame( [ self::WPCD, self::WPCD ], $this->stops );
	}

	public function test_重試期間從後台手動操作網站後不再重試_操作失敗則照常(): void {
		$this->stop_response = [ 500, '' ];
		$id                  = $this->create_subscription( [ self::WPCD ] );
		$this->end_and_disable( $id );

		$toggle = static function (): void {
			$request = new \WP_REST_Request( 'POST', '/power-partner/cloud/v2/toggle-site' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) \wp_json_encode( [ 'site_id' => self::WPCD ] ) );
			\rest_do_request( $request );
		};
		$this->toggle_response = [ 200, '{"status":500}' ];
		$toggle();
		$this->assertCount( 1, $this->pending( SiteState::RETRY_HOOK, $id ) );

		$this->toggle_response = [ 200, '{"status":200}' ];
		$toggle();
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
		$this->assertSame( SiteState::STEP_DONE, $this->state( $id, self::WPCD )['step'] );
		$this->assertSame( [ self::WPCD ], $this->stops );
	}

	/** @dataProvider storages */
	public function test_後台啟用新架構網站後取消重試_只有管理員可以( string $storage ): void {
		$this->storage       = $storage;
		$this->stop_response = [ 409, '' ];
		$id                  = $this->create_subscription( [ self::CLOUD ] );
		$this->end_and_disable( $id );
		$cancel = static function (): int {
			$request = new \WP_REST_Request( 'POST', '/power-partner/site-disable-retry/cancel' );
			$request->set_body_params( [ 'site_id' => self::CLOUD ] );
			return \rest_do_request( $request )->get_status();
		};

		$admin_id = \get_current_user_id();
		\wp_set_current_user( $this->customer_id );
		$this->assertSame( 403, $cancel() );
		$this->assertCount( 1, $this->pending( SiteState::RETRY_HOOK, $id ) );

		\wp_set_current_user( $admin_id );
		$this->assertSame( 200, $cancel() );
		$this->assertCount( 0, $this->pending( SiteState::RETRY_HOOK, $id ) );
		$this->assertSame( SiteState::STEP_DONE, $this->state( $id, self::CLOUD )['step'] );
	}

	public function test_同一張訂單有兩個商品時每個網站只停一次(): void {
		$id    = $this->create_subscription( [ self::WPCD, self::CLOUD ] );
		$order = \wcs_get_subscription( $id )->get_parent();
		$order->add_product( \wc_get_product( $this->create_subscription_product() ) );
		$order->save();
		$this->end_and_disable( $id );
		$this->assertSame( [ self::WPCD, self::CLOUD ], $this->stops );
	}

	/** @dataProvider storages */
	public function test_商品已刪除或改類型時照樣停用並留下紀錄( string $storage ): void {
		$this->storage = $storage;
		$deleted       = $this->create_subscription( [ self::WPCD ] );
		\wp_delete_post( $this->product_id, true );
		$simple = $this->create_subscription( [ self::CLOUD ] );
		\wp_set_object_terms( $this->product_id, 'simple', 'product_type' );
		\clean_post_cache( $this->product_id );

		$this->end_and_disable( $deleted );
		$this->end_and_disable( $simple );

		$this->assertSame( [ self::WPCD, self::CLOUD ], $this->stops );
		$this->assertStringContainsString( '已停用網站', $this->notes( $deleted ) );
		$this->assertStringContainsString( '已停用網站', $this->notes( $simple ) );
	}

	/** 直接改資料表，讓訂閱找不到父訂單 */
	private function detach_parent( int $id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_parent' => 0 ], [ 'ID' => $id ] );
		$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'parent_order_id' => 0 ], [ 'id' => $id ] );
		\wp_cache_flush();
		$this->assertFalse( \wcs_get_subscription( $id )->get_parent() );
	}

	/** @dataProvider storages */
	public function test_沒有父訂單但有綁定網站_照樣停用與保留_恢復時重新啟用( string $storage ): void {
		$this->storage       = $storage;
		$this->stop_response = [ 200, '{"status":200,"requestId":"r1"}' ];
		$id            = $this->create_subscription( [ self::WPCD, self::CLOUD, '5002' ] );
		$live          = $this->create_subscription( [ '5002' ] );
		$this->detach_parent( $id );
		$this->end_and_disable( $id );

		$this->assertSame( [ self::WPCD, self::CLOUD ], $this->stops );
		$this->assertStringContainsString( "保留網站，未停用：5002（仍綁在其他有效訂閱 #{$live}）", $this->notes( $id ) );

		$this->closed        = [ self::WPCD ];
		$this->site_response = [ 200, '{"status":"stopped"}' ];
		\add_filter( 'woocommerce_can_subscription_be_updated_to_active', '__return_true' );
		\wcs_get_subscription( $id )->update_status( 'active' );
		$this->assertContains( self::WPCD, $this->starts );
		$this->assertContains( self::CLOUD, $this->starts );
	}

	/** @dataProvider storages */
	public function test_沒有父訂單也沒有綁定_不停用但留備註( string $storage ): void {
		$this->storage = $storage;
		$id            = $this->create_subscription( [] );
		$this->detach_parent( $id );
		$this->end_and_disable( $id );
		$this->assertSame( [], $this->stops );
		$this->assertStringContainsString( '未停用網站：找不到上層訂單，此訂閱也沒有綁定網站，無法確定是哪個網站', $this->notes( $id ) );
	}

	/** @dataProvider storages */
	public function test_商品已刪除或改類型_沒有綁定時依開站紀錄停用_沒有紀錄就留備註( string $storage ): void {
		$this->storage = $storage;
		foreach ( [ 'deleted', 'simple' ] as $change ) {
			foreach ( [ true, false ] as $has_record ) {
				$this->stops = [];
				$id          = $this->create_subscription( [] );
				$sub         = \wcs_get_subscription( $id );
				$sub->update_meta_data( ShopSubscription::IS_POWER_PARTNER_SUBSCRIPTION, '1' );
				$sub->save();
				if ( $has_record ) {
					$items = $sub->get_parent()->get_items();
					$item  = reset( $items );
					$item->update_meta_data( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY, (string) \wp_json_encode( [ [ 'status' => 201, 'data' => [ 'websiteId' => self::CLOUD ] ] ] ) );
					$item->save();
				}
				if ( 'deleted' === $change ) {
					\wp_delete_post( $this->product_id, true );
				} else {
					\wp_set_object_terms( $this->product_id, 'simple', 'product_type' );
					\clean_post_cache( $this->product_id );
				}
				$this->end_and_disable( $id );
				$this->assertSame( $has_record ? [ self::CLOUD ] : [], $this->stops, $change );
				$this->assertStringContainsString( $has_record ? '已停用網站' : '沒有綁定網站，也沒有開站紀錄，無法確定是哪個網站', $this->notes( $id ) );
			}
		}
	}
}
