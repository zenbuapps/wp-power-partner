<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Product\DataTabs\LinkedLC;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * 同一張訂單拆成多筆訂閱時（WCS 混合結帳、訂閱切換），判斷網站屬於哪一筆
 *
 * 舊版把整張訂單的網站都綁在第一筆訂閱，綁定紀錄本身不能當作歸屬依據。
 * 依據是訂單項目：開站紀錄 → 訂單項目 → 結帳時含有同一個商品的唯一一筆訂閱（切換過方案時沿著切換紀錄找）。
 * 任何一步無法確定就回 null，呼叫端必須保守處理。
 */
abstract class SiteOwnership {

	/** 訂閱項目的類型：目前的、切換方案後留下的、客戶自行移除的 */
	private const ALL_ITEM_TYPES = [ 'line_item', 'line_item_switched', 'line_item_removed' ];

	/**
	 * 現在不可以停用這個網站的原因
	 *
	 * @param \WC_Subscription $subscription 已結束的訂閱
	 * @param string           $site_id      網站 id
	 * @return string|null null 代表可以停用
	 */
	public static function get_keep_reason( \WC_Subscription $subscription, string $site_id ): string|null {
		$bound_ids = LiveBinding::find_others( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id, $subscription->get_id() );
		if ( null === $bound_ids ) {
			return '無法確認是否綁在其他訂閱';
		}
		if ( $bound_ids ) {
			return '仍綁在其他有效訂閱 #' . implode( '、#', $bound_ids );
		}

		$sibling_ids = LiveBinding::find_sibling_ids( $subscription );
		if ( null === $sibling_ids ) {
			return '無法確認同一張訂單是否還有其他訂閱';
		}
		$parent_order = $subscription->get_parent();
		$live_ids     = LiveBinding::filter_live( $sibling_ids );
		if ( in_array( $site_id, array_map( static fn( $id ): string => (string) $id, ShopSubscription::get_linked_site_ids( $subscription->get_id() ) ), true ) ) {
			// 目前綁在這筆訂閱，而且另一筆曾明確解除過它：經銷商已經決定歸屬，不再看原始開站紀錄
			$live_ids = array_values( array_filter( $live_ids, static fn( int $id ): bool => ! self::has_unlinked( $id, $site_id ) ) );
			if ( $parent_order instanceof \WC_Order && self::is_foreign_site( $parent_order, $site_id ) ) {
				return null;
			}
		}
		if ( ! $live_ids ) {
			return null;
		}

		$owner_id = $parent_order instanceof \WC_Order ? self::get_site_owner_id( $parent_order, $site_id, [ $subscription->get_id(), ...$sibling_ids ] ) : null;
		if ( null === $owner_id ) {
			return '同一張訂單還有其他有效訂閱 #' . implode( '、#', $live_ids ) . '，無法判斷網站屬於哪一筆；這些訂閱都結束後如需停用，請手動處理';
		}

		return in_array( $owner_id, $live_ids, true ) ? "屬於同一張訂單的其他有效訂閱 #{$owner_id}" : null;
	}

	/**
	 * 訂閱是否曾明確解除過這個網站的綁定
	 *
	 * @param int    $subscription_id 訂閱 id
	 * @param string $site_id         網站 id
	 * @return bool
	 */
	private static function has_unlinked( int $subscription_id, string $site_id ): bool {
		$subscription = \wcs_get_subscription( $subscription_id );
		return $subscription instanceof \WC_Subscription && in_array( $site_id, ShopSubscription::get_unlinked_site_ids( $subscription ), true );
	}

	/**
	 * 網站是否確定不是這張訂單開的（經銷商在後台手動加綁的）
	 *
	 * 每個可能開過站的項目都有開站完成標記與網站 id 才能確定；
	 * 沒有標記的是舊版開的站，當時可能重複開站而只留下最後一筆紀錄。
	 *
	 * @param \WC_Order $parent_order 父訂單
	 * @param string    $site_id      網站 id
	 * @return bool
	 */
	private static function is_foreign_site( \WC_Order $parent_order, string $site_id ): bool {
		$has_site_item = false;
		foreach ( self::get_line_items( $parent_order ) as $item ) {
			if ( ! self::may_have_site( $item ) ) {
				continue;
			}
			$recorded_id = self::get_recorded_site_id( $item );
			if ( '' === $recorded_id || $recorded_id === $site_id || ! $item->get_meta( SiteSync::SITE_SYNC_DONE_META_KEY ) ) {
				return false;
			}
			$has_site_item = true;
		}
		// 沒有開過站的項目時，訂單上也不能有開站紀錄
		return $has_site_item || ! SiteSync::get_create_site_responses( $parent_order );
	}

	/**
	 * 授權碼不可停用的原因：同一張訂單還有其他有效訂閱，而且授權碼可能屬於那一筆的商品
	 *
	 * 每筆訂閱都會為整張訂單的商品建立授權碼，本站只存授權碼 id，分不出是哪個商品的。
	 *
	 * @param \WC_Subscription $subscription 已結束的訂閱
	 * @return string|null null 代表可以停用
	 */
	public static function get_license_keep_reason( \WC_Subscription $subscription ): string|null {
		$sibling_ids = LiveBinding::find_sibling_ids( $subscription );
		if ( null === $sibling_ids ) {
			return '無法確認同一張訂單是否還有其他訂閱';
		}
		$live_ids     = LiveBinding::filter_live( $sibling_ids );
		$parent_order = $subscription->get_parent();
		if ( ! $live_ids || ! $parent_order instanceof \WC_Order ) {
			return null;
		}

		$subscription_ids = [ $subscription->get_id(), ...$sibling_ids ];
		foreach ( self::get_line_items( $parent_order ) as $item ) {
			$has_license = ! $item->get_product() || \get_post_meta( self::get_product_id( $item ), LinkedLC::FIELD_NAME, true );
			if ( $has_license && self::get_item_owner_id( $item, $subscription_ids ) !== $subscription->get_id() ) {
				return '同一張訂單還有其他有效訂閱 #' . implode( '、#', $live_ids ) . '，無法判斷屬於哪一筆；這些訂閱都結束後如需停用，請手動處理';
			}
		}
		return null;
	}

	/**
	 * 訂單項目所屬的訂閱
	 *
	 * 從當初結帳建立的訂閱項目找起，再沿著 WCS 的切換紀錄找到它現在在哪一筆訂閱；
	 * 切換方案後的新商品不能當作依據，它可能剛好是另一筆原本的商品。
	 *
	 * @param \WC_Order_Item_Product $item             父訂單的項目
	 * @param array<int, int>        $subscription_ids 候選的訂閱 id
	 * @return int|null 只有一筆符合、而且沒有互相矛盾的跡象時才回傳，否則 null
	 */
	public static function get_item_owner_id( \WC_Order_Item_Product $item, array $subscription_ids ): int|null {
		$product_id    = self::get_product_id( $item );
		$parent_order  = \wc_get_order( $item->get_order_id() );
		$subscriptions = [];
		foreach ( array_unique( $subscription_ids ) as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( ! $subscription instanceof \WC_Subscription ) {
				return null;
			}
			$subscriptions[ $subscription_id ] = $subscription;
		}
		if ( ! $product_id || ! $parent_order instanceof \WC_Order || self::is_edited( $parent_order, $subscriptions ) ) {
			return null;
		}

		$owner_ids = [];
		foreach ( $subscriptions as $subscription_id => $subscription ) {
			foreach ( self::get_original_items( $subscription, $parent_order ) as $subscription_item ) {
				if ( self::get_product_id( $subscription_item ) === $product_id ) {
					$owner_ids[] = self::follow_switches( $subscription_item, $subscription_id, $subscriptions, $parent_order->get_id() );
				}
			}
		}
		$owner_ids = array_unique( $owner_ids );
		return 1 === count( $owner_ids ) ? reset( $owner_ids ) : null;
	}

	/**
	 * 多筆訂閱的商品是否和父訂單對不上：後台直接增刪或換掉商品時沒有切換紀錄，不能再用商品判斷歸屬
	 *
	 * @param \WC_Order                    $parent_order  父訂單
	 * @param array<int, \WC_Subscription> $subscriptions 候選的訂閱
	 * @return bool
	 */
	private static function is_edited( \WC_Order $parent_order, array $subscriptions ): bool {
		$subscriptions = array_filter( $subscriptions, static fn( $subscription ): bool => $subscription->get_parent_id() === $parent_order->get_id() );
		if ( count( $subscriptions ) < 2 ) {
			return false;
		}

		$ordered_ids  = [];
		$required_ids = [];
		foreach ( self::get_line_items( $parent_order ) as $item ) {
			$product       = $item->get_product();
			$ordered_ids[] = self::get_product_id( $item );
			if ( $product instanceof \WC_Product && \WC_Subscriptions_Product::is_subscription( $product ) ) {
				$required_ids[] = self::get_product_id( $item );
			}
		}

		$found_ids = [];
		foreach ( $subscriptions as $subscription ) {
			$original_items = self::get_original_items( $subscription, $parent_order );
			if ( ! $original_items ) {
				return true;
			}
			foreach ( $original_items as $item ) {
				$found_ids[] = self::get_product_id( $item );
				// 沒有切換過的訂閱，週期應該和商品一致；不一致可能是兩筆的商品被互換
				$product = $item->get_product();
				if ( $product && 'line_item' === $item->get_type() && ! $subscription->get_items( 'line_item_switched' )
					&& ( \WC_Subscriptions_Product::get_period( $product ) !== $subscription->get_billing_period()
						|| (int) \WC_Subscriptions_Product::get_interval( $product ) !== (int) $subscription->get_billing_interval() ) ) {
					return true;
				}
			}
		}
		return array_diff( $found_ids, $ordered_ids ) || array_diff( $required_ids, $found_ids );
	}

	/**
	 * 訂閱建立時就有的項目，包含後來切換掉或移除的；切換進來的不算
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param \WC_Order        $parent_order 要比對的訂單；訂閱是由這張切換訂單建立的話，切換進來的就是原始項目
	 * @return array<int, \WC_Order_Item_Product>
	 */
	private static function get_original_items( \WC_Subscription $subscription, \WC_Order $parent_order ): array {
		$is_switch_order = $subscription->get_parent_id() === $parent_order->get_id() && \wcs_order_contains_switch( $parent_order );
		return array_filter(
			self::get_line_items( $subscription, self::ALL_ITEM_TYPES ),
			static fn( $item ): bool => $is_switch_order || ! $item->get_meta( '_switched_subscription_item_id' )
		);
	}

	/**
	 * 沿著 WCS 的切換紀錄，找出原始項目現在在哪一筆訂閱
	 *
	 * @param \WC_Order_Item_Product       $item            訂閱的原始項目
	 * @param int                          $subscription_id 原始項目所在的訂閱
	 * @param array<int, \WC_Subscription> $subscriptions   候選的訂閱
	 * @param int                          $parent_order_id 父訂單 id
	 * @return int|null 項目已切換、但可能移到哪一筆無法確定時為 null
	 */
	private static function follow_switches( \WC_Order_Item_Product $item, int $subscription_id, array $subscriptions, int $parent_order_id ): int|null {
		$next = [];
		foreach ( $subscriptions as $id => $subscription ) {
			foreach ( self::get_line_items( $subscription, self::ALL_ITEM_TYPES ) as $new_item ) {
				$next[ (int) $new_item->get_meta( '_switched_subscription_item_id' ) ] = [ $new_item, $id ];
			}
		}
		$seen = [];
		while ( 'line_item_switched' === $item->get_type() && ! isset( $seen[ $item->get_id() ] ) ) {
			$seen[ $item->get_id() ] = true;
			if ( ! isset( $next[ $item->get_id() ] ) ) {
				// 找不到換成了什麼：有切換訂單建立的訂閱時，可能移到那一筆
				$has_new_subscription = (bool) array_filter( $subscriptions, static fn( $subscription ): bool => $subscription->get_parent_id() !== $parent_order_id );
				return $has_new_subscription ? null : $subscription_id;
			}
			[ $item, $subscription_id ] = $next[ $item->get_id() ];
		}
		return $subscription_id;
	}

	/**
	 * 網站所屬的訂閱
	 *
	 * @param \WC_Order       $parent_order     開站的父訂單
	 * @param string          $site_id          網站 id
	 * @param array<int, int> $subscription_ids 候選的訂閱 id
	 * @return int|null 無法確定時為 null
	 */
	public static function get_site_owner_id( \WC_Order $parent_order, string $site_id, array $subscription_ids ): int|null {
		$recorded   = [];
		$site_items = [];
		foreach ( self::get_line_items( $parent_order ) as $item ) {
			if ( ! self::may_have_site( $item ) ) {
				continue;
			}
			$recorded_id = self::get_recorded_site_id( $item );
			if ( $recorded_id === $site_id ) {
				$recorded[] = $item;
			}
			// WPCD 的網站 id（數字）不會記在訂單項目上，已經記著 PowerCloud 網站的項目可以排除
			if ( '' === $recorded_id || ! ctype_digit( $site_id ) ) {
				$site_items[] = $item;
			}
		}

		if ( $recorded ) {
			return 1 === count( $recorded ) ? self::get_item_owner_id( $recorded[0], $subscription_ids ) : null;
		}

		// 沒有逐項紀錄：所有可能開過站的商品都屬於同一筆訂閱時才能確定
		$owner_ids = array_unique( array_map( static fn( $item ): int => self::get_item_owner_id( $item, $subscription_ids ) ?? 0, $site_items ) );
		return 1 === count( $owner_ids ) && reset( $owner_ids ) ? (int) reset( $owner_ids ) : null;
	}

	/**
	 * 訂單項目開站紀錄裡的 PowerCloud websiteId
	 *
	 * 舊版會把整張訂單累積的回應都寫進每個項目，項目自己的那一筆是最後一筆。
	 *
	 * @param \WC_Order_Item_Product $item 父訂單的項目
	 * @return string 沒有紀錄時為空字串
	 */
	public static function get_recorded_site_id( \WC_Order_Item_Product $item ): string {
		$raw       = $item->get_meta( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY );
		$responses = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$response  = is_array( $responses ) ? end( $responses ) : null;
		$data      = is_array( $response ) ? ( $response['data'] ?? null ) : null;
		$site_id   = is_array( $data ) ? ( $data['websiteId'] ?? '' ) : '';
		return is_scalar( $site_id ) ? (string) $site_id : '';
	}

	/**
	 * 這個項目是否可能開過站；商品已刪除、無從得知時視為可能
	 *
	 * @param \WC_Order_Item_Product $item 父訂單的項目
	 * @return bool
	 */
	private static function may_have_site( \WC_Order_Item_Product $item ): bool {
		if ( ! $item->get_product() || $item->get_meta( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY ) || $item->get_meta( SiteSync::SITE_SYNC_DONE_META_KEY ) ) {
			return true;
		}
		return (bool) \get_post_meta( self::get_product_id( $item ), LinkedSites::LINKED_SITE_FIELD_NAME, true );
	}

	/**
	 * @param \WC_Order_Item_Product $item 訂單或訂閱的項目
	 * @return int 可變商品回傳 variation id
	 */
	private static function get_product_id( \WC_Order_Item_Product $item ): int {
		return $item->get_variation_id() ?: $item->get_product_id();
	}

	/**
	 * @param \WC_Abstract_Order $order 訂單或訂閱
	 * @param array<int, string> $types 項目類型
	 * @return array<int, \WC_Order_Item_Product>
	 */
	public static function get_line_items( \WC_Abstract_Order $order, array $types = [ 'line_item' ] ): array {
		return array_values( array_filter( $order->get_items( $types ), static fn( $item ): bool => $item instanceof \WC_Order_Item_Product ) );
	}
}
