<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Subscription\Utils;

use J7\Powerhouse\Domains\Subscription\Shared\Enums\Status;

/**
 * 停用授權碼／網站之前，確認它沒有綁在其他仍有效的訂閱上
 *
 * 保守原則：只有明確是「已取消」或「已過期」的訂閱才算結束，垃圾桶看丟棄前的狀態。
 * 其餘一律視為仍有效：啟用中、保留、待取消、待處理、已切換、不認得的狀態、讀不到的訂閱、看不出丟棄前狀態的垃圾桶。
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
		$subscription_ids = self::find_bound( $meta_key, $meta_value );
		return null === $subscription_ids ? null : self::filter_live( array_diff( $subscription_ids, [ $exclude_id ] ) );
	}

	/**
	 * 只留下仍有效的訂閱
	 *
	 * @param array<int, int> $subscription_ids 訂閱 id
	 * @return array<int, int>
	 */
	public static function filter_live( array $subscription_ids ): array {
		return array_values( array_filter( $subscription_ids, static fn( int $id ): bool => ! self::is_ended( \wcs_get_subscription( $id ) ) ) );
	}

	/**
	 * 訂閱是否明確已結束；停用網站與授權碼的排程執行當下也用它複查訂閱自己
	 *
	 * @param mixed $subscription 訂閱，讀不到時 wcs_get_subscription() 會回 false
	 * @return bool
	 */
	public static function is_ended( mixed $subscription ): bool {
		if ( ! $subscription instanceof \WC_Subscription ) {
			return false;
		}
		$status = $subscription->get_status();
		if ( 'trash' === $status ) {
			// WCS 丟棄前會先取消，並把這個 meta 修正成取消後的狀態
			$trashed_from = $subscription->get_meta( '_wp_trash_meta_status' );
			$status       = is_string( $trashed_from ) ? (string) preg_replace( '/^wc-/', '', $trashed_from ) : '';
		}
		return in_array( $status, [ Status::CANCELLED->value, Status::EXPIRED->value ], true );
	}

	/**
	 * 同一張父訂單的其他訂閱，以及從這筆訂閱切換出去的訂閱（不論狀態）
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return array<int, int>|null 訂閱 id，查詢失敗回 null
	 */
	public static function find_sibling_ids( \WC_Subscription $subscription ): array|null {
		global $wpdb;

		$order_ids = array_filter( array_map( 'intval', [ $subscription->get_parent_id(), ...array_values( $subscription->get_related_orders( 'ids', 'switch' ) ) ] ) );
		if ( ! $order_ids ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
		$sql          = Base::is_hpos()
		? "SELECT id FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_subscription' AND parent_order_id IN ({$placeholders})"
		: "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_subscription' AND post_parent IN ({$placeholders})";

		$ids = self::get_ids( $wpdb->prepare( $sql, $order_ids ) ); // phpcs:ignore WordPress.DB
		return null === $ids ? null : array_values( array_diff( $ids, [ $subscription->get_id() ] ) );
	}

	/**
	 * 找出綁定了指定值的所有訂閱（不論狀態）
	 *
	 * 直接查資料表：wc_get_orders() 與 WP_Query 只查得到已註冊的狀態，會漏掉垃圾桶與自訂狀態
	 *
	 * @param string $meta_key   meta key
	 * @param string $meta_value meta value
	 * @return array<int, int>|null 訂閱 id，查詢失敗回 null
	 */
	public static function find_bound( string $meta_key, string $meta_value ): array|null {
		global $wpdb;

		$sql = Base::is_hpos()
		? "SELECT DISTINCT o.id FROM {$wpdb->prefix}wc_orders o INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id WHERE o.type = 'shop_subscription' AND m.meta_key = %s AND m.meta_value = %s"
		: "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'shop_subscription' AND m.meta_key = %s AND m.meta_value = %s";

		return self::get_ids( $wpdb->prepare( $sql, $meta_key, $meta_value ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * @param string $sql 已經 prepare 過的 SQL
	 * @return array<int, int>|null 查詢失敗回 null
	 */
	private static function get_ids( string $sql ): array|null {
		global $wpdb;

		$ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB
		return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : null;
	}
}
