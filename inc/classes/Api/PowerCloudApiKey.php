<?php

declare(strict_types=1);

namespace J7\PowerPartner\Api;

/**
 * PowerCloud API Key 的儲存
 *
 * 存正式 option（不 autoload），不再用 transient：transient 是暫存，搬站、清快取、
 * 最佳化外掛清 transient 都會刪掉它。2026-09 起已有經銷商的商店站這樣
 * 丟了 key，每日計費推送在 no_api_key 中止，兩個多月沒扣點也沒人發現。
 *
 * 舊版只存在 transient（全域或更舊的 per-user）的 key，讀取時自動搬進 option。
 */
final class PowerCloudApiKey {

	/** @var string option 名稱（與舊 transient 同名不衝突：transient 實際存為 _transient_ 前綴） */
	const OPTION_NAME = 'power_partner_powercloud_api_key';

	/**
	 * 取得 key
	 *
	 * @param string $user_id 舊版 per-user transient 的用戶 ID（排程情境沒有登入者時為 '0'）
	 * @return string|null
	 */
	public static function get( string $user_id = '0' ): ?string {
		$key = \get_option( self::OPTION_NAME, '' );
		if ( \is_string( $key ) && '' !== $key ) {
			return $key;
		}

		// 舊版：全域 transient，其次更舊的 per-user transient → 搬進 option
		$legacy = \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY );
		if ( ! \is_string( $legacy ) || '' === $legacy ) {
			$legacy = \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY . '_' . $user_id );
		}

		if ( \is_string( $legacy ) && '' !== $legacy ) {
			self::set( $legacy );
			return $legacy;
		}

		return null;
	}

	/**
	 * 儲存 key（覆寫）
	 *
	 * @param string $api_key API key
	 * @return void
	 */
	public static function set( string $api_key ): void {
		\update_option( self::OPTION_NAME, $api_key, false );
		// 搬完就清掉舊的全域 transient，避免兩處不一致
		\delete_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY );
	}

	/**
	 * 是否已有 key
	 *
	 * @return bool
	 */
	public static function has(): bool {
		return null !== self::get();
	}

	/**
	 * 刪除 key（含舊版 transient）
	 *
	 * @param string $user_id 一併刪除此用戶的舊版 per-user transient
	 * @return void
	 */
	public static function delete( string $user_id = '' ): void {
		\delete_option( self::OPTION_NAME );
		\delete_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY );
		if ( '' !== $user_id ) {
			\delete_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY . '_' . $user_id );
		}
	}
}
