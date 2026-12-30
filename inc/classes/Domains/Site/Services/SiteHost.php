<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Api\Fetch;
use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Product\DataTabs\LinkedSites;

/**
 * 向網站所在的主機端查詢狀態、停用、啟用，新舊架構回傳同一種結果（issue #62）
 *
 * @phpstan-type Site array{status: string, action: string, request_id: string, error: string, suspended: bool}
 * @phpstan-type Result array{outcome: string, request_id: string, reason: string}
 */
abstract class SiteHost {

	/** 已完成 */
	const DONE = 'done';

	/** 送出前就已經是要求的狀態 */
	const ALREADY = 'already';

	/** 主機端已收下，還沒做完 */
	const ACCEPTED = 'accepted';

	/** 明確失敗 */
	const FAILED = 'failed';

	/** 請求可能已送達，不知道做了沒有 */
	const UNKNOWN = 'unknown';

	/**
	 * 查詢網站目前狀態
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return Site|null 查不到時為 null
	 */
	public static function find( \WC_Subscription $subscription, string $site_id ): ?array {
		if ( ! self::is_wpcd( $site_id ) ) {
			return FetchPowerCloud::fetch_website_state( self::api_user_id( $subscription ), $site_id );
		}
		$is_disabled = Fetch::is_site_disabled( $site_id );
		return null === $is_disabled ? null : [
			'status'     => $is_disabled ? 'stopped' : 'running',
			'action'     => '',
			'request_id' => '',
			'error'      => '',
			'suspended'  => false,
		];
	}

	/**
	 * 停用網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param string           $reason       停用原因
	 * @return Result
	 */
	public static function stop( \WC_Subscription $subscription, string $site_id, string $reason ): array {
		return self::is_wpcd( $site_id )
		? self::from_wpcd( Fetch::request_disable_site( $site_id, $reason ) )
		: self::from_powercloud( FetchPowerCloud::patch_website( self::api_user_id( $subscription ), $site_id, 'stop' ) );
	}

	/**
	 * 啟用網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return Result
	 */
	public static function start( \WC_Subscription $subscription, string $site_id ): array {
		return self::is_wpcd( $site_id )
		? self::from_wpcd( Fetch::request_enable_site( $site_id ) )
		: self::from_powercloud( FetchPowerCloud::patch_website( self::api_user_id( $subscription ), $site_id, 'start' ) );
	}

	/**
	 * 請求最久會等幾秒；超過還沒寫下結果，代表程序已中斷
	 *
	 * @param string $site_id 網站 id
	 * @return int
	 */
	public static function get_timeout( string $site_id ): int {
		return self::is_wpcd( $site_id ) ? Fetch::TOGGLE_SITE_TIMEOUT : FetchPowerCloud::CUSTOMER_ACTION_TIMEOUT;
	}

	/**
	 * 失敗備註裡的檢查提示
	 *
	 * @param string $site_id 網站 id
	 * @return string
	 */
	public static function get_hint( string $site_id ): string {
		return self::is_wpcd( $site_id ) ? '請檢查 WPCD API 與 partner_id 設定' : '請檢查 PowerCloud API';
	}

	/**
	 * @param array{ok: bool, status: int, message: string, unknown: bool} $response 舊架構的回應
	 * @return Result
	 */
	private static function from_wpcd( array $response ): array {
		if ( $response['ok'] ) {
			// 雲端做完才回應；本來就是要求的狀態時，訊息是「… is already disabled / enabled」
			return self::result( str_contains( $response['message'], ' already ' ) ? self::ALREADY : self::DONE );
		}
		return self::result( $response['unknown'] ? self::UNKNOWN : self::FAILED, self::describe( $response ) );
	}

	/**
	 * @param array{ok: bool, status: int, message: string, request_id?: string, unknown?: bool} $response 新架構的回應
	 * @return Result
	 */
	private static function from_powercloud( array $response ): array {
		if ( $response['ok'] ) {
			$request_id = $response['request_id'] ?? '';
			return self::result( '' === $request_id ? self::ALREADY : self::ACCEPTED, '', $request_id );
		}
		// 主機端派工後才失去回應時會回 502，5xx 一律當成可能已收下
		$is_unknown = ! empty( $response['unknown'] ) || $response['status'] >= 500;
		return self::result( $is_unknown ? self::UNKNOWN : self::FAILED, self::describe( $response ) );
	}

	/**
	 * @param array{status: int, message: string} $response 失敗的回應
	 * @return string 失敗原因
	 */
	private static function describe( array $response ): string {
		return $response['message'] ?: ( 0 === $response['status'] ? '無法連線' : "HTTP {$response['status']}" );
	}

	/**
	 * @param string $outcome    結果
	 * @param string $reason     失敗原因
	 * @param string $request_id 主機端的工作編號
	 * @return Result
	 */
	private static function result( string $outcome, string $reason = '', string $request_id = '' ): array {
		return [
			'outcome'    => $outcome,
			'request_id' => $request_id,
			'reason'     => self::UNKNOWN === $outcome ? '沒有收到明確回應，無法確認結果' : $reason,
		];
	}

	/**
	 * 是否為舊架構
	 *
	 * @param string $site_id 網站 id
	 * @return bool
	 */
	private static function is_wpcd( string $site_id ): bool {
		return LinkedSites::WPCD_HOST_TYPE === LinkedSites::get_host_type( $site_id );
	}

	/**
	 * 呼叫 PowerCloud 用的 user id（只影響舊版 per-user API key 的 fallback）
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return string
	 */
	private static function api_user_id( \WC_Subscription $subscription ): string {
		$parent_order = $subscription->get_parent();
		return (string) ( $parent_order instanceof \WC_Order ? $parent_order->get_customer_id() : $subscription->get_customer_id() );
	}
}
