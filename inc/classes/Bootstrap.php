<?php

declare (strict_types = 1);

namespace J7\PowerPartner;

use J7\PowerPartner\Utils\Base;
use J7\PowerPartner\Api\Fetch;
use J7\PowerPartner\Api\Connect;

use Kucrut\Vite;

/** Bootstrap */
final class Bootstrap {
	use \J7\WpUtils\Traits\SingletonTrait;

	public string $username       = ''; // phpcs:ignore
	public string $psw           = ''; // phpcs:ignore
	public string $base_url      = ''; // phpcs:ignore
	public string $powercloud_api = ''; // phpcs:ignore
	public string $t             = ''; // phpcs:ignore

	/** Constructor */
	public function __construct() {

		if ( 'local' === \wp_get_environment_type() ) {
			Test\Retry::instance();
		}

		Domains\Email\Core\SubscriptionEmailHooks::instance();
		Domains\Site\Core\DisableHooks::instance();
		Domains\Site\Core\SiteStatusApi::instance();
		Domains\Billing\Core\DailyBillingCron::instance();
		// 環境變數，調整 api auth
		Base::set_api_auth( $this );

		Api\Main::instance();
		Api\Connect::instance();
		Api\User::instance();
		// CloudServer 連線：經銷商專屬密碼、瀏覽器 proxy、背景自動遷移
		Domains\Cloud\Core\ConnectionApi::instance();
		Domains\Cloud\Core\ProxyApi::instance();
		Domains\Cloud\Core\Migration::instance();
		Domains\Cloud\Core\Notices::instance();
		// 前台客戶的 PowerCloud 站台：瀏覽器不持有 API key
		Domains\PowerCloud\Core\CustomerSiteApi::instance();
		Order::instance();
		Product\DataTabs\LinkedSites::instance();
		Product\DataTabs\LinkedLC::instance();

		Product\SiteSync::instance();
		ShopSubscription::instance();
		Shortcode::instance();
		Domains\LC\Core\Api::instance();
		Domains\LC\Core\LifeCycle::instance();
		Domains\LC\Core\Deprecated::instance();
		Domains\Settings\Core\WatchSettingHooks::instance();
		Compatibility\Compatibility::instance();

		\add_action( 'admin_enqueue_scripts', [ $this, 'admin_enqueue_script' ], 99 );
		\add_action( 'wp_enqueue_scripts', [ $this, 'frontend_enqueue_script' ], 99 );

		// v2 to v3 欄位遷移  相容設定
		\add_action( 'admin_init', [ $this, 'compatibility_settings' ], 99 );
		\add_action( 'admin_notices', [ $this, 'notice' ] );
	}

	/**
	 * Admin Enqueue script
	 * You can load the script on demand
	 *
	 * @param string $hook current page hook
	 *
	 * @return void
	 */
	public function admin_enqueue_script( $hook ): void {
		if ( 'powerhouse_page_power-partner' !== $hook ) {
			return;
		}
		$this->enqueue_script();
	}

	/**
	 * Enqueue script
	 * You can load the script on demand
	 *
	 * @return void
	 */
	public function enqueue_script(): void {

		Vite\enqueue_asset(
			Plugin::$dir . '/js/dist',
			'js/src/main.tsx',
			[
				'handle'    => Plugin::$kebab,
				'in-footer' => true,
			]
		);

		$post_id                  = \get_the_ID();
		$permalink                = $post_id ? \get_permalink( $post_id ) : '';
		// 模板列表只有 AdminApp（手動開站）用得到；前台每個 page view 都會跑到這裡，
		// 快取空的時候會變成「每個訪客 × 每一頁」打一次 CloudServer
		$allowed_template_options = \is_admin() ? Fetch::get_allowed_template_options() : [];

		$power_partner_settings = (array) \get_option( 'power_partner_settings', [] );

		// ⛔ PowerCloud API key 可以操作經銷商底下的所有站台，只能給 wp-admin 的管理員（AdminApp）。
		// 前台 UserApp 一律打 /power-partner/powercloud/sites，由 Domains\PowerCloud\Core\CustomerSiteApi 代為呼叫
		$stored_key           = Api\PowerCloudApiKey::get();
		$has_powercloud_key   = \is_string( $stored_key ) && '' !== $stored_key;
		$can_access_key       = \is_admin() && \current_user_can( 'manage_options' );
		$powercloud_api_key   = $has_powercloud_key && $can_access_key ? $stored_key : '';
		$powercloud_connected = $has_powercloud_key && \is_user_logged_in();

		\wp_localize_script(
			Plugin::$kebab,
			Plugin::$snake . '_data',
			[
				'env' => [
					'siteUrl'                   => \site_url(),
					'ajaxUrl'                   => \admin_url( 'admin-ajax.php' ),
					'userId'                    => \wp_get_current_user()->data->ID ?? null,
					'userEmail'                 => \wp_get_current_user()->user_email ?? '',
					'postId'                    => $post_id,
					'permalink'                 => $permalink,
					'APP_NAME'                  => Plugin::$app_name,
					'KEBAB'                     => Plugin::$kebab,
					'SNAKE'                     => Plugin::$snake,
					'BASE_URL'                  => Base::BASE_URL,
					'APP1_SELECTOR'             => Base::APP1_SELECTOR,
					'APP2_SELECTOR'             => Base::APP2_SELECTOR,
					'API_TIMEOUT'               => Base::API_TIMEOUT,
					'nonce'                     => \wp_create_nonce( Plugin::$kebab ),
					'allowed_template_options'  => $allowed_template_options,
					'partner_id'                => \get_option( Connect::PARTNER_ID_OPTION_NAME ),
					'disable_site_after_n_days' => (int) ( $power_partner_settings['power_partner_disable_site_after_n_days'] ?? '7' ),
					'allow_delete_site'         => !empty( $power_partner_settings['power_partner_allow_delete_site'] ),
					// ⛔ 不可再輸出任何 CloudServer 憑證（原本的 `t` 就是這樣外洩的）：
					// 前端一律打本站 /power-partner/cloud/*，由 Domains\Cloud\Core\ProxyApi 加上認證後轉送
					'POWERCLOUD_API'            => $this->powercloud_api,
					'powercloud_api_key'        => $powercloud_api_key,
					'powercloud_connected'      => $powercloud_connected,
					'is_kiwissec'               => strpos( \site_url(), 'kiwissec.io' ) !== false,
					'myAccountUrl'              => \get_permalink( \wc_get_page_id( 'myaccount' ) ),
				],
			]
		);

		\wp_localize_script(
			Plugin::$kebab,
			'wpApiSettings',
			[
				'root'  => \untrailingslashit( \esc_url_raw( rest_url() ) ),
				'nonce' => \wp_create_nonce( 'wp_rest' ),
			]
		);
	}

	/**
	 * Frontend Enqueue script
	 * You can load the script on demand
	 * 按需載入?
	 * 前台 shortcode 會用到，所以先不用按需載入
	 *
	 * @return void
	 */
	public function frontend_enqueue_script(): void {
		$this->enqueue_script();
	}

	/**
	 * 相容設定
	 * 將 v2 的設定遷移到 v3
	 *
	 * @deprecated v4 可以刪除
	 *
	 * @return void
	 */
	public function compatibility_settings(): void {
		$v2_settings                                = (array) \get_option( 'power_plugins_settings', [] );
		$v2_power_partner_disable_site_after_n_days = $v2_settings['power_partner_disable_site_after_n_days'] ?? '';
		$v2_emails                                  = \get_option( 'power_partner_emails', [] );

		if ( !$v2_power_partner_disable_site_after_n_days && !$v2_emails ) {
			return;
		}

		// update to v3
		\update_option(
			'power_partner_settings',
			[
				'power_partner_disable_site_after_n_days' => $v2_power_partner_disable_site_after_n_days,
				'emails'                                  => $v2_emails,
			]
			);

		// remove v2 option
		\delete_option( 'power_plugins_settings' );
		\delete_option( 'power_partner_emails' );
	}

	/**
	 * 通知
	 * 將 v2 的設定遷移到 v3
	 *
	 * @deprecated v4 可以刪除
	 *
	 * @return void
	 */
	public function notice(): void {
		if (class_exists('J7\WpToolkit\Plugin')) {
			echo '<div class="notice notice-info is-dismissible"><p>Power Partner v3.0.0 以上版本已經不再依賴 WP Toolkit，可以直接刪除 WP Toolkit</p></div>';
		}
	}
}
