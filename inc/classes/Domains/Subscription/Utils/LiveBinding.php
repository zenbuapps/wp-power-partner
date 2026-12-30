<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Subscription\Utils;

use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\Powerhouse\Domains\Subscription\Shared\Enums\Status;

/**
 * 停用授權碼／網站之前，確認它沒有綁在其他仍有效的訂閱上
 *
 * 保守原則：只有明確是「已取消」或「已過期」的訂閱才算結束。
 * 其餘一律視為仍有效：啟用中、保留、待取消、待處理、已切換、垃圾桶、不認得的狀態、讀不到的訂閱。
 */
abstract class LiveBinding {

	/**
	 * 找出綁定了同一個值、而且仍有效的其他訂閱
	 *
	 * @param string $meta_key   存放綁定的 meta key，一個值一筆
	 * @param string $meta_value 授權碼 id 或網站 id
	 * @param int    $exclude_id 要停用的訂閱自己
	 * @return array<int, int>|null 訂閱 id；null 代表查詢失敗、無法判斷，呼叫端必須當成仍有效
	 */
	public static function find_others( string $meta_key, string $meta_value, int $exclude_id ): array|null {
		$subscription_ids = self::query( $meta_key, $meta_value );
		if ( null === $subscription_ids ) {
			return null;
		}

		return array_values(
			array_filter(
				$subscription_ids,
				static fn( int $id ): bool => $id !== $exclude_id && ! self::is_ended( \wcs_get_subscription( $id ) )
			)
		);
	}

	/**
	 * 訂閱是否明確已結束
	 *
	 * @param mixed $subscription 訂閱，讀不到時 wcs_get_subscription() 會回 false
	 * @return bool
	 */
	private static function is_ended( mixed $subscription ): bool {
		return $subscription instanceof \WC_Subscription
		&& in_array( $subscription->get_status(), [ Status::CANCELLED->value, Status::EXPIRED->value ], true );
	}

	/**
	 * 直接查資料表：wc_get_orders() 與 WP_Query 只查得到已註冊的狀態，會漏掉垃圾桶與自訂狀態
	 *
	 * @param string $meta_key   meta key
	 * @param string $meta_value meta value
	 * @return array<int, int>|null 訂閱 id，查詢失敗回 null
	 */
	private static function query( string $meta_key, string $meta_value ): array|null {
		global $wpdb;

		$sql = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled()
		? "SELECT DISTINCT o.id FROM {$wpdb->prefix}wc_orders o INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id WHERE o.type = 'shop_subscription' AND m.meta_key = %s AND m.meta_value = %s"
		: "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'shop_subscription' AND m.meta_key = %s AND m.meta_value = %s";

		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $meta_key, $meta_value ) ); // phpcs:ignore WordPress.DB
		return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : null;
	}
}
