<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Core;

use J7\Powerhouse\Domains\Subscription\Shared\Enums\Action;
use J7\PowerPartner\Api\Fetch;
use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Domains\Site\Services\SiteOwnership;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * 註冊 Disable Site 相關的 action hook
 * 排程時間到之後，停用網站
 *  */
final class DisableHooks {

	use \J7\WpUtils\Traits\SingletonTrait;

	/** Constructor */
	public function __construct() {
		DisableSiteScheduler::register();

		// 訂閱成功 -> 失敗時，排程 禁用網站
		\add_action(Action::SUBSCRIPTION_FAILED->get_action_hook(), [ $this, 'schedule_disable_site' ], 10, 2);

		// // 訂閱失敗 -> 成功時，取消 禁用網站 的排程
		\add_action(Action::SUBSCRIPTION_SUCCESS->get_action_hook(), [ $this, 'cancel_disable_site_schedule' ], 10, 2);

		// 訂閱成功 -> 成功時，重新啟用所有停止的網站，並且取消 禁用網站 的排程
		\add_action(Action::SUBSCRIPTION_SUCCESS->get_action_hook(), [ $this, 'restart_all_stopped_sites_scheduler' ], 20, 2);
	}

	/**
	 * 排程停用網站
	 *
	 * @param \WC_Subscription     $subscription post
	 * @param array<string, mixed> $args 排程的參數
	 * @return void
	 */
	public function schedule_disable_site( $subscription, $args ): void {
		$power_partner_settings    = \get_option('power_partner_settings', []);
		$power_partner_settings    = is_array($power_partner_settings) ? $power_partner_settings : [];
		$disable_site_after_n_days = (int) ( $power_partner_settings['power_partner_disable_site_after_n_days'] ?? '7' );
		$timestamp                 = time() + ( 86400 * $disable_site_after_n_days );

		$disable_site_scheduler = new DisableSiteScheduler($subscription);
		$disable_site_scheduler->maybe_unschedule('', true);
		$disable_site_scheduler->schedule_single($timestamp);
	}



	/**
	 * 訂閱成功時，取消  禁用網站 的排程
	 *
	 * @param \WC_Subscription     $subscription post
	 * @param array<string, mixed> $args 排程的參數
	 * @return void
	 */
	public function cancel_disable_site_schedule( $subscription, $args ): void {
		$disable_site_scheduler = new DisableSiteScheduler($subscription);
		$disable_site_scheduler->unschedule();
	}

	/**
	 * 訂閱成功時 取消所有已排程的禁用網站的排程, 並且重新啟用所有停止的網站
	 *
	 * @param \WC_Subscription     $subscription post
	 * @param array<string, mixed> $args 排程的參數
	 * @return void
	 */
	public function restart_all_stopped_sites_scheduler( $subscription, $args ): void {
		$subscription_id = $subscription->get_id();

		// 拿到 subscription 的所有網站
		$parent_order = $subscription->get_parent();
		if ( ! $parent_order instanceof \WC_Order ) {
			Plugin::logger( "訂閱 #{$subscription_id} 找不到父訂單", 'error' );
			return;
		}
		$current_user_id = $parent_order->get_customer_id();
		$items           = $parent_order->get_items();

		$linked_site_ids = ShopSubscription::get_linked_site_ids($subscription_id);

		foreach ($items as $item) {
			/** @var \WC_Order_Item_Product $item */
			$product_id        = $item->get_variation_id() ?: $item->get_product_id();
			$product_host_type = (string) \get_post_meta($product_id, LinkedSites::HOST_TYPE_FIELD_NAME, true);

			// 有 pp_linked_site_ids：逐站依實際架構重新啟用
			// 架構由 LinkedSites::resolve_host_type 判斷（明確 host_type 優先，空值時以 id 格式推斷：數字=WPCD、其餘=PowerCloud）
			// 與停用路徑對齊，避免 enable/disable 對空值 host_type 判斷不一致（issue #18）
			if (!empty($linked_site_ids)) {
				foreach ($linked_site_ids as $site_id) {
					$site_id = (string) $site_id;
					if ('' === $site_id) {
						continue;
					}

					$host_type = LinkedSites::resolve_host_type($product_host_type, $site_id);
					$is_wpcd   = LinkedSites::WPCD_HOST_TYPE === $host_type;

					if ($is_wpcd) {
						// WPCD 舊架構（cloud.luke.cafe）
						$success = Fetch::enable_site($site_id);
					} else {
						// PowerCloud 新架構（api.wpsite.pro）
						$success = FetchPowerCloud::enable_site((string) $current_user_id, $site_id);
					}

					if (!$success) {
						$hint = $is_wpcd ? '請檢查 WPCD API 與 partner_id 設定' : '請檢查 PowerCloud API';
						$id_label = $is_wpcd ? "網站ID: {$site_id}" : "websiteId: {$site_id}";
						$subscription->add_order_note("重新啟用網站失敗，{$id_label}，{$hint}");
						$subscription->save();
					}
					Plugin::logger(
						$success ? 'restart WordPress site success' : 'restart WordPress site failed',
						$success ? 'info' : 'error',
						[
							'site_id'         => $site_id,
							'host_type'       => $host_type,
							'subscription_id' => $subscription_id,
						]
					);
				}
				continue;
			}

			// 綁定是被明確解除的：原始開站紀錄裡的網站已經不歸這筆訂閱管（與停用一致）
			if ( $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY ) ) {
				$subscription->add_order_note( '未重新啟用網站：此訂閱的網站綁定已解除' );
				return;
			}

			// Fallback: 無 pp_linked_site_ids 時，從 order item meta 提取 PowerCloud websiteId（相容舊資料）
			$website_id = null;
			$order_item = $item->get_meta(SiteSync::CREATE_SITE_RESPONSES_ITEM_META_KEY);

			if (is_string($order_item) && !empty($order_item)) {
				$responses = json_decode($order_item, true);
				if (\is_array($responses) && !empty($responses)) {
					$first_response = \reset($responses);
					if (is_array($first_response) && isset($first_response['data']) && is_array($first_response['data']) && isset($first_response['data']['websiteId'])) {
						$website_id = (string) $first_response['data']['websiteId'];
					}
				}
			}

			if (empty($website_id)) {
				Plugin::logger(
					"訂閱 #{$subscription_id} 的訂單項目 #{$item->get_id()} 找不到 websiteId",
					'error',
					[
						'order_item' => $order_item,
						'item_id'    => $item->get_id(),
					]
				);
				continue;
			}

			$new_owner_id = self::get_new_owner_id( $subscription, $parent_order, $website_id );
			if ( $new_owner_id ) {
				$subscription->add_order_note( "未重新啟用網站：{$website_id}（屬於訂閱 #{$new_owner_id}）" );
				continue;
			}

			$success = FetchPowerCloud::enable_site((string) $current_user_id, $website_id);
			if (!$success) {
				$subscription->add_order_note("重新啟用網站失敗，websiteId: {$website_id}，請檢查 PowerCloud API");
				$subscription->save();
			}
			Plugin::logger(
				$success ? 'restart WordPress site success' : 'restart WordPress site failed',
				$success ? 'info' : 'error',
				[
					'websiteId'       => $website_id,
					'subscription_id' => $subscription_id,
				]
			);
			continue;
		}
	}

	/**
	 * 原始開站紀錄裡的網站，現在明確屬於哪一筆其他訂閱
	 *
	 * 無法確定時回 null、照常啟用：啟用錯不傷客戶，漏啟用會讓付費客戶的網站停著。
	 *
	 * @param \WC_Subscription $subscription 恢復的訂閱
	 * @param \WC_Order        $parent_order 父訂單
	 * @param string           $site_id      網站 id
	 * @return int|null
	 */
	private static function get_new_owner_id( \WC_Subscription $subscription, \WC_Order $parent_order, string $site_id ): int|null {
		$sibling_ids = LiveBinding::find_sibling_ids( $subscription ) ?? [];
		$bound_ids   = LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [];

		// 舊版把同一張訂單的網站都綁在第一筆訂閱，綁在同訂單的訂閱不代表改綁
		$rebound_ids = array_values( array_diff( $bound_ids, $sibling_ids, [ $subscription->get_id() ] ) );
		if ( $rebound_ids ) {
			return $rebound_ids[0];
		}

		$owner_id = SiteOwnership::get_site_owner_id( $parent_order, $site_id, [ $subscription->get_id(), ...$sibling_ids ] );
		return $owner_id === $subscription->get_id() ? null : $owner_id;
	}
}
