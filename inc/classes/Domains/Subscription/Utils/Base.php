<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Subscription\Utils;

use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\PowerPartner\Product\SiteSync;

/** Base  */
abstract class Base {

	/**
	 * 是否是 Power Partner 開站訂閱
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return bool
	 */
	public static function is_site_sync( \WC_Subscription $subscription ): bool {
		$is_power_partner_subscription = $subscription->get_meta( SiteSync::LINKED_SITE_IDS_META_KEY, true );
		return (bool) $is_power_partner_subscription;
	}

	/**
	 * 訂單是否以 HPOS 為準
	 *
	 * @return bool
	 */
	public static function is_hpos(): bool {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * 找出某個 meta 帶有指定值的所有訂閱（不含垃圾桶）
	 *
	 * @param string $meta_key   meta key
	 * @param string $meta_value meta value
	 * @return array<int, int> 訂閱 id
	 */
	public static function find_ids_by_meta( string $meta_key, string $meta_value ): array {
		if ( self::is_hpos() ) {
			// 關閉同步時 posts 表只有 shop_order_placehold，WP_Query 查不到訂閱
			/** @var array<int, int> $ids return => ids 時回傳的是 id 陣列 */
			$ids = \wc_get_orders(
				[
					'type'       => 'shop_subscription',
					'status'     => array_keys( \wcs_get_subscription_statuses() ),
					'limit'      => -1,
					'return'     => 'ids',
					'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'   => $meta_key,
							'value' => $meta_value,
						],
					],
				]
			);
			return array_values( array_map( 'intval', $ids ) );
		}

		$query = new \WP_Query(
			[
				'post_type'        => 'shop_subscription',
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => $meta_key,
				'meta_value'       => $meta_value,
			]
		);
		return array_map( static fn( $post ): int => $post instanceof \WP_Post ? $post->ID : (int) $post, $query->posts );
	}
}
