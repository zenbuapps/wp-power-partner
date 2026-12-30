<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\PowerCloud\Core;

use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Domains\PowerCloud\Services\CustomerSites;
use J7\PowerPartner\Domains\Site\Services\SiteDisabler;
use J7\PowerPartner\Plugin;

/**
 * 前台「我的網站」新架構分頁：瀏覽器 → 本站 → PowerCloud
 *
 * PowerCloud API key 可以操作經銷商底下的所有站台，不可送到客戶的瀏覽器。
 * 由 PHP 持 key 呼叫 API，只回傳屬於當前使用者的站台與 CustomerSites::PUBLIC_FIELDS。
 * 寫入操作先確認歸屬，而且不轉送上游回應（回應可能帶站台憑證）。
 */
final class CustomerSiteApi {
	use \J7\WpUtils\Traits\SingletonTrait;

	/** @var string 路由前綴 */
	const ROUTE_PREFIX = 'powercloud/sites';

	/** @var string 站台 id 的路由 regex（PowerCloud websiteId 是 UUID） */
	const SITE_ID_PATTERN = '(?P<id>[A-Za-z0-9\-]+)';

	/** @var string 與 UserApp 變更域名表單相同的規則；D：`$` 不接受結尾換行 */
	const DOMAIN_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/D';

	/** @var int RFC 1035 網域長度上限 */
	const DOMAIN_MAX_LENGTH = 253;

	/** @var int 每位使用者在 DOMAIN_CHECK_WINDOW 內可以檢查網域的次數 */
	const DOMAIN_CHECK_LIMIT = 10;

	/** @var int 檢查網域的計數區間（秒） */
	const DOMAIN_CHECK_WINDOW = 600;

	/** Constructor */
	public function __construct() {
		\add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * 註冊路由
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$routes = [
			[ self::ROUTE_PREFIX, 'GET', [ $this, 'get_sites_callback' ] ],
			[ self::ROUTE_PREFIX . '/' . self::SITE_ID_PATTERN . '/start', 'POST', [ $this, 'post_start_callback' ] ],
			[ self::ROUTE_PREFIX . '/' . self::SITE_ID_PATTERN . '/stop', 'POST', [ $this, 'post_stop_callback' ] ],
			[ self::ROUTE_PREFIX . '/' . self::SITE_ID_PATTERN . '/domain', 'POST', [ $this, 'post_domain_callback' ] ],
			[ self::ROUTE_PREFIX . '/' . self::SITE_ID_PATTERN . '/domain-check', 'POST', [ $this, 'post_domain_check_callback' ] ],
			[ self::ROUTE_PREFIX . '/' . self::SITE_ID_PATTERN . '/domain-failure/dismiss', 'POST', [ $this, 'post_dismiss_domain_failure_callback' ] ],
		];

		foreach ( $routes as [ $path, $method, $callback ] ) {
			\register_rest_route(
				Plugin::$kebab,
				$path,
				[
					'methods'             => $method,
					'callback'            => $callback,
					'permission_callback' => 'is_user_logged_in',
				]
			);
		}
	}

	/**
	 * 取得當前使用者的站台
	 *
	 * @return \WP_REST_Response
	 */
	public function get_sites_callback(): \WP_REST_Response {
		$owned = $this->owned_sites();
		if ( $owned instanceof \WP_REST_Response ) {
			return $owned;
		}

		$sites = array_map( [ CustomerSites::class, 'to_public' ], array_values( $owned ) );

		return new \WP_REST_Response(
			[
				'data'  => $sites,
				'total' => count( $sites ),
			],
			200
		);
	}

	/**
	 * 啟動站台
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_start_callback( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->patch_owned_site( $request, 'start' );
	}

	/**
	 * 停止站台
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_stop_callback( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->patch_owned_site( $request, 'stop' );
	}

	/**
	 * 變更站台網域
	 *
	 * 成功只代表主機端已收下並排進佇列，結果要看 GET 站台列表的 domainChange（issue #59）。
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_domain_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$domain = self::valid_domain( $request );
		if ( null === $domain ) {
			return self::error( 'invalid_domain', '請輸入不含 http(s):// 的合格的網址', 400 );
		}

		// 網域變更可能要等數分鐘：瀏覽器或反向代理先斷線時，仍要讓這個請求跑完
		\ignore_user_abort( true );

		return $this->patch_owned_site( $request, 'domain', [ 'domain' => $domain ] );
	}

	/**
	 * 變更網域前檢查網域目前指到哪裡（issue #63）
	 *
	 * 只能用來替自己的站台檢查，並限制次數，避免變成任何人都能用的 DNS 查詢工具。
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_domain_check_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$domain = self::valid_domain( $request );
		if ( null === $domain ) {
			return self::error( 'invalid_domain', '請輸入不含 http(s):// 的合格的網址', 400 );
		}

		// 確認歸屬要抓整份站台清單，所以先計次
		if ( ! self::consume_domain_check() ) {
			return self::error( 'pp_too_many_checks', '檢查次數過多，請 10 分鐘後再試', 429 );
		}

		$owned = $this->owned_sites();
		if ( $owned instanceof \WP_REST_Response ) {
			return $owned;
		}

		$site_id = (string) $request->get_param( 'id' );
		if ( ! isset( $owned[ $site_id ] ) ) {
			return self::error( 'not_owner', '你沒有權限操作這個網站', 403 );
		}

		$result = FetchPowerCloud::check_domain( (string) \get_current_user_id(), $site_id, $domain );
		if ( null === $result ) {
			return self::error( 'pp_upstream_unavailable', '目前無法檢查網域', 502 );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * 客戶看過失敗原因後，關閉「網域變更失敗」提示
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_dismiss_domain_failure_callback( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->patch_owned_site( $request, 'domain-failure/dismiss' );
	}

	/**
	 * 確認站台屬於當前使用者後，對 PowerCloud 發出 PATCH
	 *
	 * @param \WP_REST_Request     $request 請求
	 * @param string               $action  start / stop / domain / domain-failure/dismiss
	 * @param array<string, mixed> $body    請求內容
	 * @return \WP_REST_Response
	 */
	private function patch_owned_site( \WP_REST_Request $request, string $action, array $body = [] ): \WP_REST_Response {
		$owned = $this->owned_sites();
		if ( $owned instanceof \WP_REST_Response ) {
			return $owned;
		}

		$site_id = (string) $request->get_param( 'id' );
		if ( ! isset( $owned[ $site_id ] ) ) {
			return self::error( 'not_owner', '你沒有權限操作這個網站', 403 );
		}

		$result = FetchPowerCloud::patch_website( (string) \get_current_user_id(), $site_id, $action, $body );
		if ( $result['ok'] ) {
			if ( in_array( $action, [ 'start', 'stop' ], true ) ) {
				SiteDisabler::on_manual_toggle( $site_id );
			}
			$data = [ 'success' => true ];
			if ( 'domain' === $action ) {
				$data['request_id'] = $result['request_id'] ?? '';
			}
			return new \WP_REST_Response( $data, 200 );
		}

		// status 0：沒有收到上游回應（含逾時），操作可能仍在進行，前端不能直接說失敗
		// 閘道錯誤（5xx 且沒有主機端的訊息）也一樣，只有換網域會等這麼久
		$is_gateway_error = 'domain' === $action && $result['status'] >= 500 && '' === $result['message'];
		if ( 0 === $result['status'] || $is_gateway_error ) {
			return self::error( 'pp_upstream_unavailable', '暫時無法確認操作結果，請稍後重新整理列表確認', 502 );
		}

		return self::error( 'pp_upstream_error', '' !== $result['message'] ? $result['message'] : '操作失敗，請稍後再試', 502 );
	}

	/**
	 * 取出請求中的網域，格式不合法時為 null
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return string|null
	 */
	private static function valid_domain( \WP_REST_Request $request ): ?string {
		$domain = $request->get_param( 'domain' );
		$valid  = is_string( $domain ) && strlen( $domain ) <= self::DOMAIN_MAX_LENGTH && 1 === preg_match( self::DOMAIN_PATTERN, $domain );
		return $valid ? $domain : null;
	}

	/**
	 * 記錄一次網域檢查；當前使用者已達上限時回傳 false
	 *
	 * @return bool
	 */
	private static function consume_domain_check(): bool {
		$key    = 'pp_domain_check_' . \get_current_user_id();
		$now    = time();
		$stored = \get_transient( $key );
		$checks = array_filter(
			is_array( $stored ) ? $stored : [],
			static fn( mixed $at ): bool => is_int( $at ) && $at > $now - self::DOMAIN_CHECK_WINDOW
		);
		if ( count( $checks ) >= self::DOMAIN_CHECK_LIMIT ) {
			return false;
		}

		\set_transient( $key, [ ...array_values( $checks ), $now ], self::DOMAIN_CHECK_WINDOW );
		return true;
	}

	/**
	 * 取得當前使用者的站台；無法取得時回傳要給瀏覽器的錯誤
	 *
	 * @return array<string, array<string, mixed>>|\WP_REST_Response
	 */
	private function owned_sites(): array|\WP_REST_Response {
		$user_id = \get_current_user_id();

		if ( empty( FetchPowerCloud::get_powercloud_api_key( (string) $user_id ) ) ) {
			return self::error( 'pp_powercloud_not_connected', '此網站尚未連結新架構帳號', 409 );
		}

		// 清單不完整時不可當成「沒有站台」或「不屬於你」
		return CustomerSites::owned_by( $user_id ) ?? self::error( 'pp_upstream_unavailable', '暫時無法取得網站資料，請稍後再試', 502 );
	}

	/**
	 * 組出錯誤回應
	 *
	 * @param string $code    錯誤代碼
	 * @param string $message 訊息
	 * @param int    $status  HTTP status
	 * @return \WP_REST_Response
	 */
	private static function error( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			[
				'code'    => $code,
				'message' => $message,
			],
			$status
		);
	}
}
