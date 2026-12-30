<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Plugin;
use J7\Powerhouse\Domains\AsSchedulerHandler\Shared\Base;
use J7\PowerPartner\ShopSubscription;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;

/**
 * 排程禁用網站
 */
final class DisableSiteScheduler extends Base {

	/** @var string 排程的 hook */
	protected static string $hook = 'power_partner/3.1.0/site/disable';

	/**
	 * Constructor，每次傳入的資源實例可能不同
	 *
	 * @param \WC_Subscription $item 訂閱
	 * @throws \Exception 如果 $item 不是 \WC_Subscription 實例
	 */
	public function __construct(
		/** @var \WC_Subscription 訂閱 */
		protected $item,
	) {
		parent::__construct( $item );
	}

	/**
	 * 取得排程的參數，執行時會傳入 action_callback
	 *
	 * @return array{subscription_id: int}
	 * */
	protected function get_args(): array {
		return [
			'subscription_id' => $this->item->get_id(),
		];
	}

	/**
	 * 取得排程的 callback
	 *
	 * @param array{subscription_id: int} $args 排程的參數
	 * @return void
	 */
	public static function action_callback( $args ): void {
		$subscription_id = $args['subscription_id'];

		if (!$subscription_id) {
			Plugin::logger( '找不到 subscription_id', 'error', $args );
			return;
		}

		$subscription = \wcs_get_subscription( $subscription_id );
		if (!$subscription) {
			Plugin::logger( "訂閱 #{$subscription_id} 不存在", 'error', [ 'subscription_id' => $subscription_id ] );
			return;
		}

		// 排程到執行之間隔了好幾天，再確認一次狀態
		if ( ! LiveBinding::is_ended( $subscription ) ) {
			$subscription->add_order_note( '未停用網站：訂閱目前不是已取消或已過期（' . \wcs_get_subscription_status_name( $subscription->get_status() ) . '）' );
			return;
		}

		self::note_unlinked_sites( $subscription );

		$sites = self::get_sites( $subscription );
		foreach ( $sites as $site_id => $host_type ) {
			SiteDisabler::disable( $subscription, (string) $site_id, $host_type );
		}

		if ( $sites || $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY ) ) {
			return;
		}
		if ( ! $subscription->get_parent() instanceof \WC_Order ) {
			$subscription->add_order_note( '未停用網站：找不到上層訂單，此訂閱也沒有綁定網站，無法確定是哪個網站，如需停用請手動處理' );
		} elseif ( $subscription->get_meta( ShopSubscription::IS_POWER_PARTNER_SUBSCRIPTION ) ) {
			$subscription->add_order_note( '未停用網站：此訂閱沒有綁定網站，也沒有開站紀錄，無法確定是哪個網站，如需停用請手動處理' );
		}
	}

	/**
	 * 這筆訂閱的網站，每個網站只出現一次；停用與恢復共用，才不會停了卻沒有重新啟用
	 *
	 * 商品已刪除、改成其他類型、或沒有父訂單時照樣處理：網站歸誰看綁定，與這些無關（issue #62）。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return array<int|string, string> 網站 id => 架構
	 */
	public static function get_sites( \WC_Subscription $subscription ): array {
		$sites        = [];
		$parent_order = $subscription->get_parent();
		$items        = $parent_order instanceof \WC_Order ? SiteOwnership::get_line_items( $parent_order ) : [];
		$linked_site_ids = array_filter( ShopSubscription::get_linked_site_ids( $subscription->get_id() ) );

		if ( $linked_site_ids ) {
			// 產品 host_type 欄位（migration 前的舊產品、已刪除的商品為空）
			$product_host_type = '';
			foreach ( $items as $item ) {
				$product_host_type = $product_host_type ?: (string) \get_post_meta( $item->get_variation_id() ?: $item->get_product_id(), LinkedSites::HOST_TYPE_FIELD_NAME, true );
			}
			// 架構逐站由 LinkedSites::resolve_host_type 判斷（數字=WPCD；其餘看明確 host_type，空值=PowerCloud）
			// 不可「空值一律 powercloud」，否則舊 WPCD 站（數字 id）會被導去 PowerCloud API 而靜默失敗（issue #18）
			foreach ( $linked_site_ids as $site_id ) {
				$sites[ (string) $site_id ] = LinkedSites::resolve_host_type( $product_host_type, (string) $site_id );
			}
			return $sites;
		}

		// 綁定是被明確解除的：原始開站紀錄裡的網站已經不歸這筆訂閱管
		if ( $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY ) ) {
			return [];
		}

		// Fallback: 無 pp_linked_site_ids 時，從 order item meta 提取 PowerCloud websiteId（相容舊資料）
		foreach ( $items as $item ) {
			$website_id = SiteOwnership::get_recorded_site_id( $item );
			if ( '' !== $website_id ) {
				$sites[ $website_id ] = LinkedSites::DEFAULT_HOST_TYPE;
				continue;
			}
			Plugin::logger(
				"訂閱 #{$subscription->get_id()} 的訂單項目 #{$item->get_id()} 找不到 websiteId",
				'error',
				[
					'order_item' => $item->get_meta( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY ),
					'item_id'    => $item->get_id(),
				]
			);
		}
		return $sites;
	}

	/**
	 * 曾經解除綁定、現在沒有綁在任何訂閱的網站不會自動停用，在備註列出 id 供手動處理
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return void
	 */
	private static function note_unlinked_sites( \WC_Subscription $subscription ): void {
		$parent_order = $subscription->get_parent();
		$is_cleared = (bool) $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY );
		$site_ids   = ShopSubscription::get_unlinked_site_ids( $subscription );
		if ( $is_cleared && $parent_order instanceof \WC_Order ) {
			// 解除綁定時還沒有逐站紀錄的訂閱，從原始開站紀錄補上
			$site_ids = [ ...$site_ids, ...array_map( [ SiteOwnership::class, 'get_recorded_site_id' ], SiteOwnership::get_line_items( $parent_order ) ) ];
		}
		// 可能還有付費中的訂閱在使用的網站不列，免得經銷商照著備註停錯
		$site_ids = array_filter(
			array_unique( $site_ids ),
			static fn( string $id ): bool => '' !== $id
				&& [] === LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $id )
				&& null === SiteOwnership::get_keep_reason( $subscription, $id )
		);

		if ( $site_ids ) {
			$subscription->add_order_note( '未停用網站：此訂閱的網站綁定已解除，以下網站目前沒有綁在任何訂閱，如需停用請手動處理：' . implode( '、', $site_ids ) );
		} elseif ( $is_cleared ) {
			$subscription->add_order_note( '未停用網站：此訂閱的網站綁定已解除' );
		}
	}

	/**
	 * 排程後，寫入 log
	 *
	 * @param int|null $action_id 排程的 action_id
	 * @param int      $timestamp 排程的時間
	 * @param string   $group     排程的群組
	 * @return void
	 */
	public function after_schedule_single( int|null $action_id, int $timestamp, string $group ): void {
		$date = \wp_date( 'Y-m-d H:i', $timestamp );
		$this->item->add_order_note( $action_id ? "已排程停用網站，預計於 {$date} 停用網站，action_id: {$action_id}" : "排程停用網站失敗，action_id: {$action_id}" );
		Plugin::logger( "訂閱 #{$this->item->get_id()} 排程停用網站", 'info', [ 'action_id' => $action_id ] );
	}

	/**
	 * 取消排程後，寫入 log
	 *
	 * @param int    $action_id 排程的 action_id
	 * @param string $group     排程的群組
	 * @return void
	 */
	public function after_unschedule( int $action_id, string $group ): void {
		Plugin::logger( "訂閱 #{$this->item->get_id()} 成功，取消排程停用網站", 'info', [ 'action_id' => $action_id ] );
	}

	/**
	 * 取得排程的 hook
	 *
	 * @return string
	 */
	public static function get_hook(): string {
		return self::$hook;
	}
}
