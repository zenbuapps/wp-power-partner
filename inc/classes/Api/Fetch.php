<?php

declare(strict_types=1);

namespace J7\PowerPartner\Api;

use J7\PowerPartner\Bootstrap;
use J7\PowerPartner\Domains\Cloud\Services\CloudClient;
use J7\PowerPartner\Plugin;

/** Class Fetch */
abstract class Fetch {

	const ALLOWED_TEMPLATE_OPTIONS_TRANSIENT_KEY = 'power_partner_allowed_template_options';

	/**
	 * 模板列表抓取失敗時的負面快取秒數
	 *
	 * 成功的結果不設 TTL（由 POST /partner-id 與「清除快取」維護），但失敗時若不寫快取，
	 * 每一次載入 AdminApp / 商品編輯頁都會再打一次 CloudServer（timeout 120 秒）。
	 * CloudServer 撤銷共用帳號或經銷商尚未重新連線時，失敗會是常態，必須擋住重打。
	 */
	const ALLOWED_TEMPLATE_OPTIONS_FAILURE_TTL = 5 * MINUTE_IN_SECONDS;

	/** @var int 停用、啟用的逾時秒數；雲端做完才回應 */
	const TOGGLE_SITE_TIMEOUT = 600;

	/** @var array<int, int> 中間的代理伺服器沒等到雲端回應，雲端可能還在做 */
	private const GATEWAY_ERRORS = [ 502, 503, 504, 520, 521, 522, 523, 524 ];

	/**
	 * 呼叫 CloudServer（power-partner-server）共用的 request headers
	 *
	 * X-PP-Client-Version / X-PP-Site 供 CloudServer 統計「還有哪些站用舊版、舊憑證」，
	 * 是撤銷共用帳號前判斷能否關閉的依據，不參與任何驗證。
	 *
	 * Authorization 這裡給的是共用帳號（legacy）；實際送出前由 CloudClient 依認證模式覆寫，
	 * 呼叫 CloudServer 一律經過 CloudClient，不要直接拿這組 headers 去 wp_remote_*。
	 *
	 * @return array<string, string>
	 */
	public static function cloud_headers(): array {
		return [
			'Content-Type'        => 'application/json',
			'Authorization'       => 'Basic ' . \base64_encode( Bootstrap::instance()->username . ':' . Bootstrap::instance()->psw ), // phpcs:ignore
			'X-PP-Client-Version' => (string) Plugin::$version,
			'X-PP-Site'           => \site_url(),
		];
	}

	/**
	 * 發 API 開站
	 *
	 * @param array{
	 *     site_url: string,
	 *     site_id: string, // 複製的模板站 id，如果是 0 就是開空的 WP
	 *     server_id?: string, // 指定的伺服器 id，不帶就是隨機
	 *     host_position: string,
	 *     partner_id: string,
	 *          customer: array{
	 *     id: int,
	 *     first_name: string,
	 *     last_name: string,
	 *     username: string,
	 *     email: string,
	 *     phone: string,
	 *     },
	 *     subscription_id?: int,
	 * } $props 開站所需的參數
	 *
	 * @return object{
	 * status: int,
	 * message: string,
	 * data: mixed,
	 * }
	 *
	 * @throws \Exception When the request fails.
	 */
	public static function site_sync( array $props ) {
		$response = CloudClient::instance()->remote_post( 'site-sync', $props, [ 'timeout' => 600 ] );

		if (\is_wp_error($response)) {
			throw new \Exception("開站失敗: {$response->get_error_message()}");
		}

		/** @var object{status: int, message: string, data: mixed} $response_obj */
		$response_obj = json_decode( (string) \wp_remote_retrieve_body( $response ) );

		\do_action( 'pp_after_site_sync', $response_obj );

		return $response_obj;
	}


	/**
	 * 發 API 關站 disable
	 *
	 * @param string $site_id 網站 ID
	 * @param string $reason  停用原因
	 * @return bool 是否停用成功（partner_id 為空、連線失敗、雲端回報失敗時回 false）
	 */
	public static function disable_site( string $site_id, string $reason = '停用網站' ): bool {
		return self::request_disable_site( $site_id, $reason )['ok'];
	}

	/**
	 * 發 API 關站，失敗時附上原因
	 *
	 * @param string $site_id 網站 ID
	 * @param string $reason  停用原因
	 * @return array{ok: bool, status: int, message: string, unknown: bool} unknown：請求可能已送達，不知道雲端做了沒有
	 */
	public static function request_disable_site( string $site_id, string $reason ): array {
		return self::toggle_site( 'disable_site', 'v2/disable-site', $site_id, [ 'reason' => $reason ] );
	}

	/**
	 * 發 API 啟用 WordPress 網站
	 *
	 * @param string $site_id 網站 ID
	 * @return bool 是否啟用成功（partner_id 為空、連線失敗、雲端回報失敗時回 false）
	 */
	public static function enable_site( string $site_id ): bool {
		return self::request_enable_site( $site_id )['ok'];
	}

	/**
	 * 發 API 啟用網站，附上雲端的訊息
	 *
	 * @param string $site_id 網站 ID
	 * @return array{ok: bool, status: int, message: string, unknown: bool} unknown：請求可能已送達，不知道雲端做了沒有
	 */
	public static function request_enable_site( string $site_id ): array {
		return self::toggle_site( 'enable_site', 'v2/enable-site', $site_id );
	}

	/**
	 * 查詢 WPCD 網站是否已停用
	 *
	 * 雲端沒有查詢單一網站的端點，改查這位經銷商已停用的網站清單。
	 *
	 * @param string $site_id 網站 ID
	 * @return bool|null 查不到時為 null
	 */
	public static function is_site_disabled( string $site_id ): ?bool {
		$partner_id = \get_option( Connect::PARTNER_ID_OPTION_NAME );
		if ( empty( $partner_id ) ) {
			return null;
		}

		$response = CloudClient::instance()->remote_get(
			'apps',
			[
				'user_id'     => $partner_id,
				'disabled'    => 1,
				'numberposts' => -1,
			],
			[ 'timeout' => 60 ]
		);
		$code     = \is_wp_error( $response ) ? 0 : (int) \wp_remote_retrieve_response_code( $response );
		$body     = 200 === $code ? json_decode( (string) \wp_remote_retrieve_body( $response ), true ) : null;
		$list     = is_array( $body ) && 200 === (int) ( $body['status'] ?? 0 ) && is_array( $body['data'] ?? null ) ? ( $body['data']['list'] ?? null ) : null;
		if ( ! is_array( $list ) ) {
			Plugin::logger(
				'is_site_disabled 查不到網站狀態',
				'error',
				[
					'site_id'       => $site_id,
					'response_code' => $code,
				]
			);
			return null;
		}
		return in_array( $site_id, array_map( 'strval', array_column( $list, 'ID' ) ), true );
	}

	/**
	 * 停用／啟用 WPCD 網站
	 *
	 * 雲端失敗時可能回 HTTP 200、把 500 寫在 body 的 status，兩個都要看（issue #62）。
	 *
	 * @param string                $name     log 用的名稱
	 * @param string                $endpoint 端點
	 * @param string                $site_id  網站 ID
	 * @param array<string, string> $extra    額外參數
	 * @return array{ok: bool, status: int, message: string, unknown: bool} unknown：請求可能已送達，不知道雲端做了沒有
	 */
	private static function toggle_site( string $name, string $endpoint, string $site_id, array $extra = [] ): array {
		$partner_id = \get_option( Connect::PARTNER_ID_OPTION_NAME );
		if ( empty( $partner_id ) ) {
			Plugin::logger(
				"{$name} 中止：partner_id 未設定，WPCD 後端無法辨識，請求不送出",
				'error',
				[ 'site_id' => $site_id ]
			);
			return [
				'ok'      => false,
				'status'  => 0,
				'message' => '尚未連結經銷商帳號',
				'unknown' => false,
			];
		}

		$response = CloudClient::instance()->remote_post(
			$endpoint,
			[
				'site_id'    => $site_id,
				'partner_id' => $partner_id,
				...$extra,
			],
			[ 'timeout' => self::TOGGLE_SITE_TIMEOUT ]
		);

		if ( \is_wp_error( $response ) ) {
			Plugin::logger(
				"{$name} error: {$response->get_error_message()}",
				'error',
				[ 'site_id' => $site_id ]
			);
			return [
				'ok'      => false,
				'status'  => 0,
				'message' => '',
				'unknown' => ! self::is_not_sent( $response ),
			];
		}

		$status = (int) \wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) \wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : [];
		// 各版雲端的正常回應都有 status；沒有的話是維護頁之類，不知道結果
		$body_status = is_numeric( $body['status'] ?? null ) ? (int) $body['status'] : 0;
		if ( ! $body_status || $status < 200 || $status >= 300 || $body_status >= 400 ) {
			Plugin::logger(
				"{$name} http error",
				'error',
				[
					'site_id'       => $site_id,
					'response_code' => $status,
					'body'          => \wp_remote_retrieve_body( $response ),
				]
			);
			return [
				'ok'      => false,
				'status'  => max( $status, $body_status ),
				'message' => is_string( $body['message'] ?? null ) ? \wp_strip_all_tags( $body['message'] ) : '',
				'unknown' => ( $status < 300 && ! $body_status ) || in_array( $status, self::GATEWAY_ERRORS, true ),
			];
		}

		Plugin::logger(
			"{$name} success",
			'info',
			[
				'site_id'       => $site_id,
				'response_code' => $status,
			]
		);
		return [
			'ok'      => true,
			'status'  => $status,
			'message' => is_string( $body['message'] ?? null ) ? \wp_strip_all_tags( $body['message'] ) : '',
			'unknown' => false,
		];
	}

	/**
	 * 請求是否確定沒有送達：網址解析失敗（6）、連線被拒（7）
	 *
	 * @param \WP_Error $error wp_remote_* 的錯誤
	 * @return bool
	 */
	public static function is_not_sent( \WP_Error $error ): bool {
		return 1 === preg_match( '/cURL error [67]:/', $error->get_error_message() );
	}

	/**
	 * 取得經銷商允許的模板站
	 * 會先判斷 transient 是否有資料，如果沒有則發 API 取得
	 *
	 * @return array<string, string>
	 */
	public static function get_allowed_template_options(): array {
		$allowed_template_options = \get_transient( self::ALLOWED_TEMPLATE_OPTIONS_TRANSIENT_KEY );

		if ( false === $allowed_template_options ) {
			$allowed_template_options = [];
			$result                   = self::fetch_template_sites_by_user();
			// null = 尚未連線（沒有 partner_id），根本沒發請求，不需要負面快取
			if ( null === $result ) {
				return [];
			}
			if (\is_wp_error($result)) {
				\set_transient( self::ALLOWED_TEMPLATE_OPTIONS_TRANSIENT_KEY, [], self::ALLOWED_TEMPLATE_OPTIONS_FAILURE_TTL );
				return [];
			}

			/** @var object{data?: object{list?: array<object{ID: int, post_title: string}>}}|null $result_obj */
			$result_obj     = $result;
			$template_sites = $result_obj->data->list ?? null;

			if (!$template_sites) {
				\set_transient( self::ALLOWED_TEMPLATE_OPTIONS_TRANSIENT_KEY, [], self::ALLOWED_TEMPLATE_OPTIONS_FAILURE_TTL );
				return [];
			}

			foreach ( $template_sites as $site ) {
				$allowed_template_options[ (string) $site->ID ] = $site->post_title;
			}

			\set_transient( self::ALLOWED_TEMPLATE_OPTIONS_TRANSIENT_KEY, $allowed_template_options );
		}

		/** @var array<string, string> $allowed_template_options */
		return $allowed_template_options;
	}

	/**
	 * 取得合作夥伴的模板站
	 *
	 * @return mixed — The response object, null, or WP_Error on failure.
	 */
	public static function fetch_template_sites_by_user() {
		$partner_id = \get_option( Connect::PARTNER_ID_OPTION_NAME );
		if ( ! $partner_id ) {
			return null;
		}

		$response = CloudClient::instance()->remote_get( 'template-sites', [ 'user_id' => (string) $partner_id ], [ 'timeout' => 120 ] );

		if ( \is_wp_error( $response ) ) {
			return new \WP_Error(
				'fetch_template_sites_by_user_error',
				$response->get_error_message(),
				[
					'status' => 500,
				]
			);
		}

		return json_decode( (string) \wp_remote_retrieve_body( $response ) );
	}
}
