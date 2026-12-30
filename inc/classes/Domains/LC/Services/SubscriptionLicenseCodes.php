<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\LC\Services;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * 訂閱綁定的授權碼：讀取，以及「哪些授權碼可以停用」的唯一判斷
 *
 * WooCommerce 開啟 HPOS 且關閉同步時，lc_id 只存在 HPOS 的訂單 meta 表，
 * get_post_meta() 讀不到（在 HPOS 下建立的訂閱），或只讀得到搬移當下的舊值（從傳統搬過來的訂閱）。
 */
abstract class SubscriptionLicenseCodes {

	/** @var string 訂閱上存放授權碼 id 的 meta key，一個授權碼一筆 */
	const META_KEY = 'lc_id';

	/**
	 * 訂閱目前綁定的所有授權碼 id
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return array<int, string> 不重複的授權碼 id
	 */
	public static function get_ids( \WC_Subscription $subscription ): array {
		if ( ! self::is_hpos() ) {
			return self::get_post_meta_ids( $subscription->get_id() );
		}

		// 重新取得訂閱：傳進來的實例可能是別處改綁定之前就載入的
		$fresh  = \wcs_get_subscription( $subscription->get_id() );
		$metas  = ( $fresh ?: $subscription )->get_meta( self::META_KEY, false );
		$values = [];
		foreach ( is_array( $metas ) ? $metas : [] as $meta ) {
			if ( $meta instanceof \WC_Meta_Data ) {
				$values[] = $meta->get_data()['value'] ?? null;
			}
		}
		return self::normalize( $values );
	}

	/**
	 * 訂閱失敗時可以停用的授權碼 id —— 停用範圍只在這裡決定
	 *
	 * 刻意「只減不增」：只停用修正前就會被停用（postmeta 讀得到）、而且現在仍綁定的授權碼。
	 * HPOS 關閉同步時，在 HPOS 下建立的訂閱從來沒有真的停用過授權碼，
	 * 直接改成停用 get_ids() 會讓這些用戶在更新後突然掉授權。
	 * 若決定讓停用在 HPOS 完整生效，把這裡改成 return self::get_ids( $subscription ) 即可；
	 * 改之前要先處理舊版換綁留下的重複綁定（同一個授權碼掛在兩筆訂閱上）。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return array<int, string>
	 */
	public static function get_expirable_ids( \WC_Subscription $subscription ): array {
		return self::only_bound( $subscription, self::get_post_meta_ids( $subscription->get_id() ) );
	}

	/**
	 * 只留下目前仍綁定在訂閱上的授權碼 id
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param array<mixed>     $lc_ids       授權碼 id
	 * @return array<int, string>
	 */
	public static function only_bound( \WC_Subscription $subscription, array $lc_ids ): array {
		return array_values( array_intersect( self::normalize( $lc_ids ), self::get_ids( $subscription ) ) );
	}

	/**
	 * 找出綁定了某個授權碼的所有訂閱
	 *
	 * @param int $lc_id 授權碼 id
	 * @return array<int, int> 訂閱 id
	 */
	public static function find_subscription_ids( int $lc_id ): array {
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
							'key'   => self::META_KEY,
							'value' => (string) $lc_id,
						],
					],
				]
			);
			return array_values( array_map( 'intval', $ids ) );
		}

		$query = new \WP_Query(
			[
				'post_type'      => 'shop_subscription',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::META_KEY,
				'meta_value'     => $lc_id,
			]
		);
		return array_map( static fn( $post ): int => $post instanceof \WP_Post ? $post->ID : (int) $post, $query->posts );
	}

	/**
	 * 訂單是否以 HPOS 為準
	 *
	 * @return bool
	 */
	private static function is_hpos(): bool {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * 直接讀 postmeta
	 *
	 * @param int $subscription_id 訂閱 id
	 * @return array<int, string>
	 */
	private static function get_post_meta_ids( int $subscription_id ): array {
		$values = \get_post_meta( $subscription_id, self::META_KEY, false );
		return self::normalize( is_array( $values ) ? $values : [] );
	}

	/**
	 * 轉成不重複、非空的字串
	 *
	 * @param array<mixed> $values 原始值
	 * @return array<int, string>
	 */
	private static function normalize( array $values ): array {
		$ids = array_map( static fn( $value ): string => is_scalar( $value ) ? trim( (string) $value ) : '', $values );
		return array_values( array_unique( array_filter( $ids, static fn( string $id ): bool => '' !== $id ) ) );
	}
}
