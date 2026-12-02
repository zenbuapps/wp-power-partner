<?php

declare(strict_types=1);

namespace J7\PowerPartner\Api;

/**
 * PowerCloud API Key 的儲存
 *
 * 正本存正式 option（不 autoload）：transient 是暫存，搬站、清快取、最佳化外掛清 transient
 * 都會刪掉它。2026-09 起已有經銷商的商店站這樣丟了 key，每日計費推送在 no_api_key 中止，
 * 兩個多月沒扣點也沒人發現（issue #36）。
 *
 * 向後相容：
 * - 升級：舊版只存在 transient（全域或更舊的 per-user）的 key，讀取時自動搬進 option。
 * - 降版：另外保留一份不過期的全域 transient 鏡像（`Main::POWERCLOUD_API_KEY_TRANSIENT_KEY`），
 *   外掛降回舊版時仍讀得到 key。鏡像被清掉時，下次讀取會從 option 補回。
 * - 降版期間舊版寫入的新 key（全域 transient 與 option 不同）：再升級時以 transient 為準。
 *   正常運作下兩者由 set() 同步寫入，只有舊版程式會讓它們不一致。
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
		$key    = self::to_key( \get_option( self::OPTION_NAME, '' ) );
		$mirror = self::to_key( \get_transient( self::legacy_transient_key() ) );

		if ( null !== $key ) {
			if ( null === $mirror ) {
				// 鏡像被清掉（清快取、搬站）：補回，讓降版後的舊版仍讀得到
				self::write_mirror( $key );
				return $key;
			}
			if ( $mirror !== $key ) {
				// 只有舊版程式會讓兩者不一致：降版期間重新認證過，再升級回來 → 以新寫入的為準
				self::set( $mirror );
				return $mirror;
			}
			return $key;
		}

		// 舊版：全域 transient，其次更舊的 per-user transient → 搬進 option
		$legacy = $mirror;
		if ( null === $legacy && '' !== $user_id && '0' !== $user_id ) {
			$legacy = self::to_key( \get_transient( self::legacy_transient_key( $user_id ) ) );
		}

		if ( null !== $legacy ) {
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
		if ( '' === $api_key ) {
			return;
		}
		\update_option( self::OPTION_NAME, $api_key, false );
		self::write_mirror( $api_key );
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
	 * 刪除 key（option、全域 transient 鏡像、舊版 per-user transient）
	 *
	 * Per-user transient 要全部刪：只刪目前用戶的，別的管理員下次讀取時又會把舊 key 搬回來。
	 *
	 * @param string $user_id 一併刪除此用戶的舊版 per-user transient（其餘用戶的也會盡量清除）
	 * @return void
	 */
	public static function delete( string $user_id = '' ): void {
		\delete_option( self::OPTION_NAME );
		\delete_transient( self::legacy_transient_key() );

		foreach ( self::legacy_user_ids( $user_id ) as $id ) {
			\delete_transient( self::legacy_transient_key( $id ) );
		}
	}

	/**
	 * 寫入不過期的全域 transient 鏡像（給降版後的舊版讀）
	 *
	 * @param string $api_key API key
	 * @return void
	 */
	private static function write_mirror( string $api_key ): void {
		\set_transient( self::legacy_transient_key(), $api_key );
	}

	/**
	 * 舊版 transient 名稱
	 *
	 * @param string $user_id 空字串為全域，否則為 per-user
	 * @return string
	 */
	private static function legacy_transient_key( string $user_id = '' ): string {
		// phpcs:ignore -- 刻意使用 @deprecated 常數：舊版儲存位置，搬遷與降版相容都要用到
		$base = Main::POWERCLOUD_API_KEY_TRANSIENT_KEY;
		return '' === $user_id ? $base : $base . '_' . $user_id;
	}

	/**
	 * 可能存有舊版 per-user transient 的用戶 ID
	 *
	 * 來源：資料庫中既有的 transient 名稱（沒有外部物件快取時）、指定用戶、所有管理員
	 * （舊版只有能進後台設定頁的管理員會寫入；有外部物件快取時 transient 不在資料庫）。
	 *
	 * @param string $user_id 指定用戶
	 * @return array<int, string>
	 */
	private static function legacy_user_ids( string $user_id ): array {
		global $wpdb;

		$ids = [];
		if ( '' !== $user_id && '0' !== $user_id ) {
			$ids[] = $user_id;
		}

		$prefix = '_transient_' . self::legacy_transient_key() . '_';
		/** @var array<int, string> $names */
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		foreach ( $names as $name ) {
			$suffix = substr( (string) $name, strlen( $prefix ) );
			if ( '' !== $suffix && ctype_digit( $suffix ) ) {
				$ids[] = $suffix;
			}
		}

		$admin_ids = \get_users(
			[
				'role__in' => [ 'administrator' ],
				'fields'   => 'ID',
				'number'   => 200,
			]
		);
		foreach ( $admin_ids as $admin_id ) {
			$ids[] = (string) $admin_id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * 正規化讀到的值：只有非空字串才算 key
	 *
	 * @param mixed $value get_option / get_transient 的回傳值
	 * @return string|null
	 */
	private static function to_key( $value ): ?string {
		return \is_string( $value ) && '' !== $value ? $value : null;
	}
}
