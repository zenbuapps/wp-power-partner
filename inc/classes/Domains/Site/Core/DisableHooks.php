<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Core;

use J7\Powerhouse\Domains\Subscription\Shared\Enums\Action;
use J7\Powerhouse\Domains\Subscription\Shared\Enums\Status;
use J7\PowerPartner\Api\Fetch;
use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Domains\Site\Services\DisableSiteScheduler;
use J7\PowerPartner\Domains\Site\Services\SiteDisabler;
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
		SiteDisabler::register();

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

		// 升級時會對早已取消的訂閱重新觸發，那不是新的一輪，停用過的紀錄要留著
		if ( ! in_array( $args['from_status'] ?? '', [ Status::CANCELLED->value, Status::EXPIRED->value ], true ) ) {
			SiteDisabler::cancel( $subscription );
		}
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
		SiteDisabler::cancel( $subscription );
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
		$parent_order    = $subscription->get_parent();
		$is_linked       = [] !== array_filter( ShopSubscription::get_linked_site_ids( $subscription_id ) );

		if ( ! $is_linked && ! $parent_order instanceof \WC_Order ) {
			Plugin::logger( "訂閱 #{$subscription_id} 找不到父訂單", 'error' );
			return;
		}

		// 綁定是被明確解除的：原始開站紀錄裡的網站已經不歸這筆訂閱管（與停用一致）
		if ( ! $is_linked && $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY ) ) {
			$subscription->add_order_note( '未重新啟用網站：此訂閱的網站綁定已解除' );
			return;
		}

		$current_user_id = $parent_order instanceof \WC_Order ? $parent_order->get_customer_id() : $subscription->get_customer_id();

		foreach ( DisableSiteScheduler::get_sites( $subscription ) as $site_id => $host_type ) {
			$site_id = (string) $site_id;

			if ( ! $is_linked && $parent_order instanceof \WC_Order ) {
				$new_owner_id = self::get_new_owner_id( $subscription, $parent_order, $site_id );
				if ( $new_owner_id ) {
					$subscription->add_order_note( "未重新啟用網站：{$site_id}（屬於訂閱 #{$new_owner_id}）" );
					continue;
				}
			}

			$is_wpcd = LinkedSites::WPCD_HOST_TYPE === $host_type;
			$success = $is_wpcd
			? Fetch::enable_site( $site_id )
			: FetchPowerCloud::enable_site( (string) $current_user_id, $site_id );

			if ( ! $success ) {
				$hint     = $is_wpcd ? '請檢查 WPCD API 與 partner_id 設定' : '請檢查 PowerCloud API';
				$id_label = $is_wpcd ? "網站ID: {$site_id}" : "websiteId: {$site_id}";
				$subscription->add_order_note( "重新啟用網站失敗，{$id_label}，{$hint}" );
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
