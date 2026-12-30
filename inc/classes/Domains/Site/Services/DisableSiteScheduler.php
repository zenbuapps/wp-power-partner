<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Plugin;
use J7\Powerhouse\Domains\AsSchedulerHandler\Shared\Base;
use J7\PowerPartner\Api\Fetch;
use J7\PowerPartner\ShopSubscription;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\Api\FetchPowerCloud;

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

		$linked_site_ids = ShopSubscription::get_linked_site_ids( $subscription_id );
		$order_id        = $subscription->get_parent_id();

		// 從訂閱的父訂單獲取產品資訊，取得 host_type
		$parent_order = $subscription->get_parent();
		if ( ! $parent_order instanceof \WC_Order ) {
			Plugin::logger( "訂閱 #{$subscription_id} 找不到父訂單", 'error' );
			return;
		}

		$current_user_id = $parent_order->get_customer_id();
		self::note_unlinked_sites( $subscription, $parent_order );

		/** @var array<int|string, mixed>|null $sites_to_disable 每次執行只判斷一次，避免多商品訂單重複寫備註 */
		$sites_to_disable = null;

		/** @var array<int|string, mixed> $handled_ids 這次已經停用或在備註說明過的網站 */
		$handled_ids = $linked_site_ids;

		$items = $parent_order->get_items();
		foreach ( $items as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$product_id = $item->get_variation_id() ?: $item->get_product_id();
			$product    = \wc_get_product( $product_id );

			if ( ! $product || ! \in_array( $product->get_type(), [ 'subscription', 'subscription_variation' ], true ) ) {
				continue;
			}

			// 產品 host_type 欄位（migration 前的舊產品可能為空）
			$product_host_type = (string) \get_post_meta( $product_id, LinkedSites::HOST_TYPE_FIELD_NAME, true );

			// 有 pp_linked_site_ids：逐站依實際架構停用
			// 架構由 LinkedSites::resolve_host_type 判斷（明確 host_type 優先，空值時以 id 格式推斷：數字=WPCD、其餘=PowerCloud）
			// 不再「空值一律 powercloud」，避免把舊 WPCD 站（數字 id）誤導去 PowerCloud API 而靜默失敗（issue #18）
			if (!empty($linked_site_ids)) {
				// 仍綁在其他有效訂閱上的網站正在使用中，不可停用
				$sites_to_disable ??= array_filter( $linked_site_ids, static fn( $site_id ): bool => '' !== (string) $site_id && ! self::keep_if_in_use( $subscription, (string) $site_id ) );
				foreach ($sites_to_disable as $site_id) {
					$site_id   = (string) $site_id;
					$host_type = LinkedSites::resolve_host_type($product_host_type, $site_id);

					if (LinkedSites::WPCD_HOST_TYPE === $host_type) {
						// WPCD 舊架構（cloud.luke.cafe）
						$reason  = "停用網站，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，網站ID: {$site_id}";
						$success = Fetch::disable_site($site_id, $reason);
						$note    = $success
							? "已停用網站，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，網站ID: {$site_id}"
							: "停用網站失敗，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，網站ID: {$site_id}，請檢查 WPCD API 與 partner_id 設定";
					} else {
						// PowerCloud 新架構（api.wpsite.pro）
						$success = FetchPowerCloud::disable_site((string) $current_user_id, $site_id);
						$note    = $success
							? "已停用網站，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，websiteId: {$site_id}"
							: "停用網站失敗，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，websiteId: {$site_id}，請檢查 PowerCloud API";
					}

					$subscription->add_order_note($note);
					$subscription->save();
					Plugin::logger($note, $success ? 'info' : 'error');
				}
				continue;
			}

			// 綁定是被明確解除的：原始開站紀錄裡的網站已經不歸這筆訂閱管
			if ( $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY ) ) {
				break;
			}

			// Fallback: 無 pp_linked_site_ids 時，從 order item meta 提取 PowerCloud websiteId（相容舊資料）
			$website_id = SiteOwnership::get_recorded_site_id( $item );

			if (empty($website_id)) {
				Plugin::logger(
					"訂閱 #{$subscription_id} 的訂單項目 #{$item->get_id()} 找不到 websiteId",
					'error',
					[
						'order_item' => $item->get_meta( SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY ),
						'item_id'    => $item->get_id(),
					]
				);
				continue;
			}

			$handled_ids[] = $website_id;
			if ( self::keep_if_in_use( $subscription, $website_id ) ) {
				continue;
			}

			$success = FetchPowerCloud::disable_site((string) $current_user_id, $website_id);
			if ($success) {
				$note = "已停用網站，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，websiteId: {$website_id}";
			} else {
				$note = "停用網站失敗，訂閱ID: {$subscription_id}，上層訂單號碼: {$order_id}，websiteId: {$website_id}，請檢查 PowerCloud API";
			}
			$subscription->add_order_note($note);
			$subscription->save();
			Plugin::logger($note, $success ? 'info' : 'error');
			continue;
		}

		self::note_sibling_sites( $subscription, $parent_order, array_values( array_map( static fn( $id ): string => (string) $id, $handled_ids ) ) );
	}

	/**
	 * 網站綁在同一張訂單已結束的訂閱、那一筆不會再處理，而且可能屬於這筆訂閱時，在備註列出來
	 *
	 * 例如 WPCD 兩個站都綁在 A：A 先取消時因為無法判斷而保留，之後這筆也取消，兩筆都不會再停用它們。
	 *
	 * @param \WC_Subscription   $subscription 訂閱
	 * @param \WC_Order          $parent_order 父訂單
	 * @param array<int, string> $handled_ids  已經處理過的網站 id
	 * @return void
	 */
	private static function note_sibling_sites( \WC_Subscription $subscription, \WC_Order $parent_order, array $handled_ids ): void {
		$sibling_ids = LiveBinding::find_sibling_ids( $subscription ) ?? [];
		foreach ( array_diff( $sibling_ids, LiveBinding::filter_live( $sibling_ids ) ) as $sibling_id ) {
			// 那一筆的停用排程還沒執行，會自己處理
			if ( \as_has_scheduled_action( self::$hook, [ [ 'subscription_id' => $sibling_id ] ] ) ) {
				continue;
			}
			$site_ids = array_filter(
				array_diff( array_map( static fn( $id ): string => (string) $id, ShopSubscription::get_linked_site_ids( $sibling_id ) ), $handled_ids ),
				static fn( string $id ): bool => '' !== $id
					&& in_array( SiteOwnership::get_site_owner_id( $parent_order, $id, [ $subscription->get_id(), ...$sibling_ids ] ), [ null, $subscription->get_id() ], true )
					&& null === SiteOwnership::get_keep_reason( $subscription, $id )
			);
			if ( $site_ids ) {
				$subscription->add_order_note( '此訂閱沒有停用以下網站：' . implode( '、', $site_ids ) . "（綁在同一張訂單已結束的訂閱 #{$sibling_id}，無法判斷屬於哪一筆）。請查看 #{$sibling_id} 的備註，當時若是保留、沒有停用，請手動處理" );
			}
		}
	}

	/**
	 * 網站可能仍有付費中的訂閱在使用時保留，並寫入訂單備註（規則見 SiteOwnership::get_keep_reason()）
	 *
	 * @param \WC_Subscription $subscription 要停用網站的訂閱
	 * @param string           $site_id      網站 id
	 * @return bool 是否保留
	 */
	private static function keep_if_in_use( \WC_Subscription $subscription, string $site_id ): bool {
		$reason = SiteOwnership::get_keep_reason( $subscription, $site_id );
		if ( null === $reason ) {
			return false;
		}

		$note = "保留網站，未停用：{$site_id}（{$reason}）";
		$subscription->add_order_note( $note );
		Plugin::logger( $note, 'info', [ 'subscription_id' => $subscription->get_id() ] );
		return true;
	}

	/**
	 * 曾經解除綁定、現在沒有綁在任何訂閱的網站不會自動停用，在備註列出 id 供手動處理
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param \WC_Order        $parent_order 父訂單
	 * @return void
	 */
	private static function note_unlinked_sites( \WC_Subscription $subscription, \WC_Order $parent_order ): void {
		$is_cleared = (bool) $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY );
		$site_ids   = ShopSubscription::get_unlinked_site_ids( $subscription );
		if ( $is_cleared ) {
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
