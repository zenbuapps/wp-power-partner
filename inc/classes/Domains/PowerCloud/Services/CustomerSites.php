<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\PowerCloud\Services;

use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Domains\Cloud\Shared\Arr;
use J7\PowerPartner\ShopSubscription;

/**
 * 判斷 PowerCloud 站台屬於哪位前台客戶，並決定客戶看得到哪些欄位
 *
 * PowerCloud API key 的範圍是整個經銷商帳號，API 不認識本站的客戶，所以歸屬只能由本站判斷：
 * 1. 站台綁在這位客戶的訂閱上（pp_linked_site_ids）→ 屬於他
 * 2. 站台的 adminEmail 與這位客戶的 email 相同 → 屬於他
 *
 * 兩條是「或」：經銷商用自己的帳號代客戶下單時，訂閱屬於經銷商，adminEmail 卻是客戶填的帳單 email
 * （SiteSync 取 $parent_order->get_billing_email()），雙方都要看得到，否則更新後客戶的站會消失。
 *
 * 已知限制：WordPress 不允許兩個帳號用同一個 email，但註冊與改 email 都不驗證信箱。
 * 如果某站的 adminEmail 沒有任何帳號在用（例如原客戶後來改了 email），別人用它註冊就能取得該站。
 */
abstract class CustomerSites {

	/**
	 * 客戶看得到的欄位（UserApp 實際用到的）
	 *
	 * 用允許清單而不是遮罩清單：/websites 另外帶資料庫、SSH 等憑證，對端新增欄位時預設也不外流。
	 * adminPassword 是客戶自己站台的登入密碼，開站信也會寄給客戶，UserApp 提供複製。
	 */
	const PUBLIC_FIELDS = [
		'id',
		'name',
		'domain',
		'primaryDomain',
		'subDomain',
		'wildcardDomain',
		'status',
		'ipAddress',
		'adminEmail',
		'adminPassword',
		'memo',
		'createdAt',
	];

	/**
	 * 取得屬於指定使用者的站台（原始資料，含憑證，不可直接回給瀏覽器）
	 *
	 * @param int $user_id 使用者 ID
	 * @return array<string, array<string, mixed>>|null 以站台 id 為 key；清單抓取失敗時為 null，不可當成「沒有站台」
	 */
	public static function owned_by( int $user_id ): ?array {
		$user = \get_userdata( $user_id );
		if ( ! ( $user instanceof \WP_User ) ) {
			return [];
		}

		$websites = FetchPowerCloud::fetch_websites( (string) $user_id );
		if ( null === $websites ) {
			return null;
		}

		$linked_ids = self::linked_site_ids( $user_id );
		$email      = self::normalize_email( $user->user_email );
		$owned      = [];

		foreach ( $websites as $website ) {
			$site = Arr::assoc( $website );
			$id   = self::scalar_string( $site['id'] ?? null );
			if ( '' === $id ) {
				continue;
			}

			$is_email_match = '' !== $email && self::normalize_email( $site['adminEmail'] ?? null ) === $email;

			if ( isset( $linked_ids[ $id ] ) || $is_email_match ) {
				$owned[ $id ] = $site;
			}
		}

		return $owned;
	}

	/**
	 * 只留下客戶看得到的欄位，另加整理過的換網域狀態（domainChange）
	 *
	 * @param array<string, mixed> $site 站台原始資料
	 * @return array<string, mixed>
	 */
	public static function to_public( array $site ): array {
		return [
			...array_intersect_key( $site, array_flip( self::PUBLIC_FIELDS ) ),
			'domainChange' => self::domain_change( $site ),
		];
	}

	/**
	 * 換網域的目前狀態（issue #59）
	 *
	 * 主機端的原文可能帶其他網站的名稱、IP 與內部連結，不可原樣給客戶，原因一律經 public_failure_reason()。
	 *
	 * @param array<string, mixed> $site 站台原始資料
	 * @return array{supported: bool, pending: bool, requestId: string|null, failure: array{from: string|null, to: string|null, reason: string, rolledBack: bool, at: string}|null}
	 */
	private static function domain_change( array $site ): array {
		$pending = 'SWITCH_DOMAIN' === ( $site['pendingAction'] ?? null );
		$failure = Arr::assoc( $site['lastDomainSwitchFailure'] ?? null );
		$or_null = static fn( mixed $value ): ?string => '' === self::scalar_string( $value ) ? null : self::scalar_string( $value );

		return [
			// 舊版主機端沒有這個欄位：查不到結果，前端顯示「已送出，請稍後確認」
			'supported' => array_key_exists( 'pendingAction', $site ),
			'pending'   => $pending,
			'requestId' => $pending ? $or_null( $site['pendingRequestId'] ?? null ) : null,
			'failure'   => [] === $failure ? null : [
				'from'       => $or_null( $failure['from'] ?? null ),
				'to'         => $or_null( $failure['to'] ?? null ),
				'reason'     => self::public_failure_reason( self::scalar_string( $failure['message'] ?? null ) ),
				'rolledBack' => true === ( $failure['rolledBack'] ?? null ),
				'at'         => self::scalar_string( $failure['at'] ?? null ),
			],
		];
	}

	/**
	 * 把主機端的失敗訊息換成客戶看得懂、不含內部資訊的原因
	 *
	 * @param string $message 主機端的訊息
	 * @return string
	 */
	private static function public_failure_reason( string $message ): string {
		// 依序比對，第一個符合的為準
		$reasons = [
			'DNS 沒有指向' => '網域的 DNS 沒有指向網站 IP，請先設定 A 紀錄再重新變更',
			'DNS 失敗'   => '暫時查不到網域的 DNS，請稍後再試',
			'已被'       => '這個網域已被其他網站使用',
			'額度已用完'    => '這個網域的 SSL 憑證申請次數已達上限，請一週後再試',
			'驗收'       => '新網域無法正常開啟網站，請確認 DNS 設定後再試',
			'憑證'       => 'SSL 憑證申請失敗，請確認網域的 DNS 已指向網站 IP 後再試',
			'逾時'       => '等候太久沒有結果',
		];
		foreach ( $reasons as $keyword => $reason ) {
			if ( str_contains( $message, $keyword ) ) {
				return $reason;
			}
		}
		return '主機沒有完成網域變更，請稍後再試或聯絡網站服務商';
	}

	/**
	 * 這位使用者所有訂閱綁定的站台 id
	 *
	 * @param int $user_id 使用者 ID
	 * @return array<string, true>
	 */
	private static function linked_site_ids( int $user_id ): array {
		$linked_ids = [];
		foreach ( \wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			foreach ( ShopSubscription::get_linked_site_ids( $subscription->get_id() ) as $site_id ) {
				$linked_ids[ self::scalar_string( $site_id ) ] = true;
			}
		}
		return $linked_ids;
	}

	/**
	 * 正規化 email
	 *
	 * @param mixed $email email
	 * @return string
	 */
	private static function normalize_email( mixed $email ): string {
		return strtolower( trim( self::scalar_string( $email ) ) );
	}

	/**
	 * 把外部資料的值收斂成字串，不是純量時回空字串
	 *
	 * @param mixed $value 外部資料的值
	 * @return string
	 */
	private static function scalar_string( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
