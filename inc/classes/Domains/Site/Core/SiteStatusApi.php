<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Core;

use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Domains\Subscription\Utils\Base as SubscriptionUtils;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * 後台網站列表：網站對應的訂閱是否已結束、預計何時停用（issue #62）
 *
 * 只讀本站資料，不向主機端查詢；網站是否還開著由列表本身的資料判斷。
 */
final class SiteStatusApi {
	use \J7\WpUtils\Traits\SingletonTrait;

	/** @var int 一次最多查幾個網站（列表每頁最多 100 筆） */
	const MAX_SITE_IDS = 100;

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
			'site-subscriptions' => [ $this, 'get_site_subscriptions_callback' ],
			'ended-sites'        => [ $this, 'get_ended_sites_callback' ],
		];
		foreach ( $routes as $path => $callback ) {
			\register_rest_route(
				Plugin::$kebab,
				$path,
				[
					'methods'             => 'GET',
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
			$subscriptions = array_filter( array_map( 'wcs_get_subscription', SubscriptionUtils::find_ids_by_meta( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ) );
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
	 * 綁定的訂閱全部已取消或已過期的網站，規則與 LiveBinding 相同：其他狀態（含垃圾桶）都算仍有效
	 *
	 * 一次查完，不逐站查詢。
	 *
	 * @return array<int, string>|null 查詢失敗回 null
	 */
	private static function find_ended_site_ids(): ?array {
		global $wpdb;

		[ $from, $type, $status ] = SubscriptionUtils::is_hpos()
		? [ "{$wpdb->prefix}wc_orders s INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = s.id", 's.type', 's.status' ]
		: [ "{$wpdb->posts} s INNER JOIN {$wpdb->postmeta} m ON m.post_id = s.ID", 's.post_type', 's.post_status' ];

		$sql = "SELECT m.meta_value FROM {$from} WHERE {$type} = 'shop_subscription' AND m.meta_key = %s AND m.meta_value != ''
			GROUP BY m.meta_value HAVING SUM( CASE WHEN {$status} IN ( 'wc-cancelled', 'wc-expired' ) THEN 0 ELSE 1 END ) = 0";

		$site_ids = $wpdb->get_col( $wpdb->prepare( $sql, SiteSync::LINKED_SITE_IDS_META_KEY ) ); // phpcs:ignore WordPress.DB
		return '' === $wpdb->last_error ? array_map( 'strval', $site_ids ) : null;
	}

	/**
	 * 整理一個網站的訂閱狀態
	 *
	 * @param string                  $site_id       網站 id
	 * @param array<\WC_Subscription> $subscriptions 綁定這個網站的訂閱
	 * @return array{subscriptions: array<int, array{id: int, status: string, customer: string}>, ended: bool, disable_at: string|null}
	 */
	private static function describe( string $site_id, array $subscriptions ): array {
		// 與停用前的確認走同一個判斷：綁著任何有效訂閱、或無法判斷時都不算結束
		$ended      = [] === LiveBinding::find_others( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id, 0 );
		$disable_at = [];
		$rows       = [];

		foreach ( $subscriptions as $subscription ) {
			$rows[] = [
				'id'       => $subscription->get_id(),
				'status'   => (string) \wcs_get_subscription_status_name( $subscription->get_status() ),
				'customer' => trim( $subscription->get_formatted_billing_full_name() ) ?: ( \get_userdata( $subscription->get_customer_id() )->display_name ?? '' ),
			];
			if ( ! $ended ) {
				continue;
			}
			$scheduled = \as_next_scheduled_action( DisableSiteScheduler::get_hook(), [ [ 'subscription_id' => $subscription->get_id() ] ] );
			if ( is_int( $scheduled ) ) {
				$disable_at[] = $scheduled;
			}
		}

		return [
			'subscriptions' => $rows,
			'ended'         => $ended,
			'disable_at'    => $disable_at ? self::format( min( $disable_at ) ) : null,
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
