<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Core;

use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Domains\Site\Services\SiteDisabler;
use J7\PowerPartner\Domains\Site\Services\SiteOwnership;
use J7\PowerPartner\Domains\Site\Services\SiteState;
use J7\PowerPartner\Domains\Subscription\Utils\Base as SubscriptionUtils;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * 後台網站列表：網站對應的訂閱是否已結束、預計何時停用、停用失敗的原因（issue #62）
 *
 * 只讀本站資料，不向主機端查詢；網站是否還開著由列表本身的資料判斷。
 *
 * @phpstan-import-type State from SiteState
 */
final class SiteStatusApi {
	use \J7\WpUtils\Traits\SingletonTrait;

	/** @var int 一次最多查幾個網站（列表每頁最多 100 筆） */
	const MAX_SITE_IDS = 100;

	/** 手動啟用之前的進度，後面接 token */
	private const PREVIOUS_TRANSIENT_PREFIX = 'pp_site_manual_start_';

	/** 訂閱已結束，停用還沒完成 */
	private const STOP_STEPS = [ SiteState::STEP_VERIFYING, SiteState::STEP_RETRYING, SiteState::STEP_FAILED ];

	/** 訂閱仍有效，網站還沒打開 */
	private const START_STEPS = [ SiteState::STEP_STARTING, SiteState::STEP_START_FAILED ];

	/** Constructor */
	public function __construct() {
		\add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * 註冊路由
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$routes = [
			'site-subscriptions'         => [ 'GET', [ $this, 'get_site_subscriptions_callback' ] ],
			'ended-sites'                => [ 'GET', [ $this, 'get_ended_sites_callback' ] ],
			'site-disable-retry/cancel'  => [ 'POST', [ $this, 'post_cancel_retry_callback' ] ],
			'site-disable-retry/restore' => [ 'POST', [ $this, 'post_restore_retry_callback' ] ],
		];
		foreach ( $routes as $path => [ $method, $callback ] ) {
			\register_rest_route(
				Plugin::$kebab,
				$path,
				[
					'methods'             => $method,
					'callback'            => $callback,
					'permission_callback' => static fn(): bool => \current_user_can( 'manage_options' ),
				]
			);
		}
	}

	/**
	 * 指定網站的訂閱狀態
	 *
	 * @param \WP_REST_Request $request site_ids[] 網站 id
	 * @return \WP_REST_Response 以網站 id 為 key，沒有綁定訂閱的網站不在裡面
	 */
	public function get_site_subscriptions_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$site_ids = array_filter( (array) $request->get_param( 'site_ids' ), 'is_scalar' );
		$result   = [];
		foreach ( array_slice( array_unique( array_map( 'strval', $site_ids ) ), 0, self::MAX_SITE_IDS ) as $site_id ) {
			$subscriptions = self::get_subscriptions( $site_id );
			if ( '' !== $site_id && $subscriptions ) {
				$result[ $site_id ] = self::describe( $site_id, $subscriptions );
			}
		}
		return new \WP_REST_Response( (object) $result, 200 );
	}

	/**
	 * 訂閱全部已結束、而且不在寬限期內的網站 id
	 *
	 * @return \WP_REST_Response
	 */
	public function get_ended_sites_callback(): \WP_REST_Response {
		$site_ids = self::find_ended_site_ids();
		if ( null === $site_ids ) {
			return new \WP_REST_Response(
				[
					'code'    => 'pp_query_failed',
					'message' => '暫時查不到訂閱資料，請稍後再試',
				],
				500
			);
		}

		$pending = \as_get_scheduled_actions(
			[
				'hook'     => DisableSiteScheduler::get_hook(),
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			]
		);
		$grace   = [];
		foreach ( $pending as $action ) {
			$args = $action->get_args()[0] ?? null;
			$id   = is_array( $args ) ? (int) ( $args['subscription_id'] ?? 0 ) : 0;
			foreach ( ShopSubscription::get_linked_site_ids( $id ) as $site_id ) {
				$grace[] = is_scalar( $site_id ) ? (string) $site_id : '';
			}
		}

		return new \WP_REST_Response( [ 'site_ids' => array_values( array_diff( $site_ids, $grace ) ) ], 200 );
	}

	/**
	 * 取消這個網站的自動停用重試
	 *
	 * 後台新架構的啟用由瀏覽器直接呼叫主機端，要另外告訴本站，重試才不會把剛打開的網站停掉。
	 *
	 * @param \WP_REST_Request $request site_id 網站 id
	 * @return \WP_REST_Response 帶 token，啟用失敗時交給 restore 還原
	 */
	public function post_cancel_retry_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$site_id = $request->get_param( 'site_id' );
		$token   = \wp_generate_uuid4();
		if ( is_string( $site_id ) && '' !== $site_id ) {
			$previous = [
				'site_id' => $site_id,
				'states'  => SiteDisabler::on_manual_toggle( $site_id ),
			];
			\set_transient( self::PREVIOUS_TRANSIENT_PREFIX . $token, $previous, HOUR_IN_SECONDS );
		}
		return new \WP_REST_Response(
			[
				'success' => true,
				'token'   => $token,
			],
			200
		);
	}

	/**
	 * 手動啟用失敗後，留下訂單備註，並恢復取消前的自動處理
	 *
	 * @param \WP_REST_Request $request site_id 網站 id、token 取消時拿到的、reason 失敗原因、rejected 主機端是否明確拒絕
	 * @return \WP_REST_Response
	 */
	public function post_restore_retry_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$site_id = $request->get_param( 'site_id' );
		if ( ! is_string( $site_id ) || '' === $site_id ) {
			return new \WP_REST_Response(
				[
					'code'    => 'pp_missing_site_id',
					'message' => '缺少網站 id',
				],
				400
			);
		}

		$token    = $request->get_param( 'token' );
		$reason   = $request->get_param( 'reason' );
		$previous = false;
		if ( is_string( $token ) && \wp_is_uuid( $token ) ) {
			/** @var array{site_id: string, states: array<int, State|null>}|false $previous */
			$previous = \get_transient( self::PREVIOUS_TRANSIENT_PREFIX . $token );
			\delete_transient( self::PREVIOUS_TRANSIENT_PREFIX . $token );
		}
		SiteDisabler::on_manual_start_failed(
			$site_id,
			$previous && $site_id === $previous['site_id'] ? $previous['states'] : [],
			is_string( $reason ) ? mb_substr( \sanitize_text_field( $reason ), 0, 200 ) : '',
			in_array( $request->get_param( 'rejected' ), [ true, 'true', '1', 1 ], true )
		);
		return new \WP_REST_Response( [ 'success' => true ], 200 );
	}

	/**
	 * 綁定的訂閱全部已結束的網站
	 *
	 * 先以一次查詢排除綁著其他狀態的網站，剩下的才逐站走與停用相同的判斷。
	 *
	 * @return array<int, string>|null 查詢失敗回 null
	 */
	private static function find_ended_site_ids(): ?array {
		global $wpdb;

		[ $from, $type, $status ] = SubscriptionUtils::is_hpos()
		? [ "{$wpdb->prefix}wc_orders s INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = s.id", 's.type', 's.status' ]
		: [ "{$wpdb->posts} s INNER JOIN {$wpdb->postmeta} m ON m.post_id = s.ID", 's.post_type', 's.post_status' ];

		$sql = "SELECT m.meta_value FROM {$from} WHERE {$type} = 'shop_subscription' AND m.meta_key = %s AND m.meta_value != ''
			GROUP BY m.meta_value HAVING SUM( CASE WHEN {$status} IN ( 'wc-cancelled', 'wc-expired', 'trash' ) THEN 0 ELSE 1 END ) = 0";

		$site_ids = $wpdb->get_col( $wpdb->prepare( $sql, SiteSync::LINKED_SITE_IDS_META_KEY ) ); // phpcs:ignore WordPress.DB
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		return array_values( array_filter( array_map( 'strval', $site_ids ), static fn( string $id ): bool => self::is_ended( $id, self::get_subscriptions( $id ) ) ) );
	}

	/**
	 * 綁定這個網站的訂閱
	 *
	 * @param string $site_id 網站 id
	 * @return array<\WC_Subscription>
	 */
	private static function get_subscriptions( string $site_id ): array {
		return array_filter( array_map( 'wcs_get_subscription', LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [] ) );
	}

	/**
	 * 訂閱是否都已結束，與停用前的確認走同一個判斷
	 *
	 * 同一張訂單還有其他有效訂閱、網站可能屬於那一筆，或無法判斷時都不算結束，免得經銷商照著標示停錯。
	 *
	 * @param string                  $site_id       網站 id
	 * @param array<\WC_Subscription> $subscriptions 綁定這個網站的訂閱
	 * @return bool
	 */
	private static function is_ended( string $site_id, array $subscriptions ): bool {
		foreach ( $subscriptions as $subscription ) {
			if ( ! LiveBinding::is_ended( $subscription ) || null !== SiteOwnership::get_keep_reason( $subscription, $site_id ) ) {
				return false;
			}
		}
		return [] !== $subscriptions;
	}

	/**
	 * 整理一個網站的訂閱狀態
	 *
	 * @param string                  $site_id       網站 id
	 * @param array<\WC_Subscription> $subscriptions 綁定這個網站的訂閱
	 * @return array{subscriptions: array<int, array{id: int, status: string, customer: string}>, ended: bool, active: bool, disable_at: string|null, progress: array{step: string, reason: string, next_at: string|null}|null}
	 */
	private static function describe( string $site_id, array $subscriptions ): array {
		$ended      = self::is_ended( $site_id, $subscriptions );
		$disable_at = [];
		$progress   = null;
		$leftover   = null;
		$is_active  = false;
		$rows       = [];

		foreach ( $subscriptions as $subscription ) {
			$rows[]    = [
				'id'       => $subscription->get_id(),
				'status'   => (string) \wcs_get_subscription_status_name( $subscription->get_status() ),
				'customer' => trim( $subscription->get_formatted_billing_full_name() ) ?: ( \get_userdata( $subscription->get_customer_id() )->display_name ?? '' ),
			];
			$is_active = $is_active || in_array( $subscription->get_status(), [ 'active', 'pending-cancel' ], true );
			$state     = SiteState::get( $subscription, $site_id );
			if ( $state && in_array( $state['step'], $ended ? self::STOP_STEPS : self::START_STEPS, true ) ) {
				$progress ??= $state;
			} elseif ( $state && ! $ended ) {
				$leftover ??= self::describe_leftover( $state );
			}
			$scheduled = $ended ? \as_next_scheduled_action( DisableSiteScheduler::get_hook(), [ [ 'subscription_id' => $subscription->get_id() ] ] ) : false;
			if ( is_int( $scheduled ) ) {
				$disable_at[] = $scheduled;
			}
		}

		return [
			'subscriptions' => $rows,
			'ended'         => $ended,
			'active'        => $is_active,
			'disable_at'    => $disable_at ? self::format( min( $disable_at ) ) : null,
			'progress'      => ! $progress ? $leftover : [
				'step'    => $progress['step'],
				'reason'  => $progress['reason'],
				'next_at' => $progress['next_at'] ? self::format( $progress['next_at'] ) : null,
			],
		];
	}

	/**
	 * 訂閱仍有效，卻留著停用的進度：外掛停用期間恢復了訂閱，本站當時沒有處理
	 *
	 * @param State $state 進度
	 * @return array{step: string, reason: string, next_at: string|null}|null restored 會再確認並打開；stopped 是本站停的，但不會自動打開
	 */
	private static function describe_leftover( array $state ): ?array {
		if ( ! $state['next_at'] && ! $state['is_ours'] ) {
			return null;
		}
		return [
			'step'    => $state['next_at'] ? 'restored' : 'stopped',
			'reason'  => '',
			// 時間已過代表排程遺失，等著補排
			'next_at' => $state['next_at'] > time() ? self::format( $state['next_at'] ) : null,
		];
	}

	/**
	 * 以網站時區顯示時間
	 *
	 * @param int $timestamp 時間
	 * @return string
	 */
	private static function format( int $timestamp ): string {
		return (string) \wp_date( 'Y-m-d H:i', $timestamp );
	}
}
