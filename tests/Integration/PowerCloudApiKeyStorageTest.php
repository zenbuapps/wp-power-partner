<?php
/**
 * PowerCloud API Key 的儲存位置
 *
 * 背景（2026-12-01 事件）：API key 原本存成 transient。transient 是暫存，搬站、清快取、
 * 最佳化外掛清 transient 都會把它刪掉 —— 已有經銷商的商店站就是這樣丟了 key，
 * 每日 05:00 的新架構計費推送在 no_api_key 中止，連續兩個多月沒扣點也沒人發現。
 *
 * 規則：key 存正式 option（不 autoload）；舊站只有 transient 時讀取即自動搬進 option。
 *
 * @group powercloud
 * @group billing
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\PowerPartner\Api\Connect;
use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Api\Main;
use J7\PowerPartner\Api\PowerCloudApiKey;
use J7\PowerPartner\Domains\Billing\Core\DailyBillingCron;

/**
 * Class PowerCloudApiKeyStorageTest
 */
class PowerCloudApiKeyStorageTest extends TestCase {

	/** @var string 測試用 key */
	private const KEY = 'pc-key-0123456789';

	/** 每個測試從乾淨狀態開始 */
	public function set_up(): void {
		parent::set_up();
		PowerCloudApiKey::delete();
	}

	/** 清理 */
	public function tear_down(): void {
		PowerCloudApiKey::delete();
		parent::tear_down();
	}

	/**
	 * 模擬快取／最佳化外掛清空全部 transient
	 *
	 * @return void
	 */
	private function wipe_all_transients(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%'" ); // phpcs:ignore
		\wp_cache_flush();
	}

	/**
	 * 以管理員身分呼叫 REST
	 *
	 * @param string               $method HTTP method
	 * @param array<string, mixed> $body   JSON body
	 * @return \WP_REST_Response
	 */
	private function call_api_key_route( string $method, array $body = [] ): \WP_REST_Response {
		\wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new \WP_REST_Request( $method, '/power-partner/powercloud-api-key' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) \wp_json_encode( $body ) );
		/** @var \WP_REST_Response $response */
		$response = \rest_do_request( $request );
		return $response;
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 後台認證儲存的key_存成不autoload的正式option(): void {
		$response = $this->call_api_key_route( 'POST', [ 'api_key' => self::KEY ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::KEY, \get_option( PowerCloudApiKey::OPTION_NAME ) );
		$this->assertSame( self::KEY, \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY ), '保留不過期的 transient 鏡像，降版回舊版仍讀得到' );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", PowerCloudApiKey::OPTION_NAME ) ); // phpcs:ignore
		$this->assertContains( $autoload, [ 'no', 'off' ], 'key 只有後台與排程用得到，不該每個 request 都載入' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 清空全部transient後_key仍在(): void {
		$this->call_api_key_route( 'POST', [ 'api_key' => self::KEY ] );

		$this->wipe_all_transients();

		$this->assertSame( self::KEY, FetchPowerCloud::get_powercloud_api_key( '0' ) );
	}

	/**
	 * 已上線的站 key 還在 transient：升級後第一次讀取就搬進 option，之後清 transient 也不會丟
	 *
	 * @test
	 * @group edge
	 */
	public function 舊版只存在transient的key_讀取時自動搬進option(): void {
		\set_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY, self::KEY );

		$this->assertSame( self::KEY, FetchPowerCloud::get_powercloud_api_key( '0' ) );
		$this->assertSame( self::KEY, \get_option( PowerCloudApiKey::OPTION_NAME ) );

		$this->wipe_all_transients();
		$this->assertSame( self::KEY, FetchPowerCloud::get_powercloud_api_key( '0' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 更舊版本的per_user_transient_也會搬進option(): void {
		$user_id = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		\set_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY . '_' . $user_id, self::KEY );

		$this->assertSame( self::KEY, FetchPowerCloud::get_powercloud_api_key( (string) $user_id ) );
		$this->assertSame( self::KEY, \get_option( PowerCloudApiKey::OPTION_NAME ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function 解除認證會同時清掉option與transient(): void {
		$this->call_api_key_route( 'POST', [ 'api_key' => self::KEY ] );
		\set_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY, 'old' );

		$response = $this->call_api_key_route( 'DELETE' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( \get_option( PowerCloudApiKey::OPTION_NAME ) );
		$this->assertFalse( \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY ) );
		$this->assertNull( FetchPowerCloud::get_powercloud_api_key( '0' ) );
	}

	/**
	 * 每日計費推送在 transient 被清掉後仍拿得到 key（不再走 no_api_key 中止）
	 *
	 * @test
	 * @group happy
	 */
	public function 每日計費推送在transient被清空後_不會因no_api_key中止(): void {
		\update_option( Connect::PARTNER_ID_OPTION_NAME, '12345' );
		$this->call_api_key_route( 'POST', [ 'api_key' => self::KEY ] );
		$this->wipe_all_transients();

		// 不真的打外部 API：清單抓取失敗即可證明已越過 API key 檢查
		\add_filter( 'pre_http_request', static fn() => new \WP_Error( 'blocked', 'blocked in test' ) );

		$result = DailyBillingCron::run( [ 'billing_date' => '2026-12-01' ] );

		$this->assertNotSame( 'no_api_key', $result['reason'] );
		\as_unschedule_all_actions( DailyBillingCron::RETRY_HOOK );
		\delete_option( Connect::PARTNER_ID_OPTION_NAME );
	}

	/**
	 * 降版相容：transient 鏡像被清掉後，下次讀取會從 option 補回，舊版仍讀得到
	 *
	 * @test
	 * @group edge
	 */
	public function 鏡像transient被清掉後_讀取時從option補回(): void {
		PowerCloudApiKey::set( self::KEY );
		$this->wipe_all_transients();
		$this->assertFalse( \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY ) );

		$this->assertSame( self::KEY, PowerCloudApiKey::get() );
		$this->assertSame( self::KEY, \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY ) );
	}

	/**
	 * 降版期間舊版重新認證（只寫 transient）→ 再升級後以新 key 為準，不回到 option 裡的舊 key
	 *
	 * @test
	 * @group edge
	 */
	public function 降版期間舊版寫入的新key_再升級後以新key為準(): void {
		PowerCloudApiKey::set( self::KEY );
		\set_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY, 'pc-key-written-by-old-version' );

		$this->assertSame( 'pc-key-written-by-old-version', FetchPowerCloud::get_powercloud_api_key( '0' ) );
		$this->assertSame( 'pc-key-written-by-old-version', \get_option( PowerCloudApiKey::OPTION_NAME ) );
	}

	/**
	 * 解除認證要清掉所有管理員的舊版 per-user transient，否則別的管理員讀取時又搬回舊 key
	 *
	 * @test
	 * @group edge
	 */
	public function 解除認證會清掉其他管理員的舊版per_user_transient(): void {
		$other_admin = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		\set_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY . '_' . $other_admin, self::KEY );
		PowerCloudApiKey::set( self::KEY );

		$this->call_api_key_route( 'DELETE' );

		$this->assertFalse( \get_transient( Main::POWERCLOUD_API_KEY_TRANSIENT_KEY . '_' . $other_admin ) );
		$this->assertNull( FetchPowerCloud::get_powercloud_api_key( (string) $other_admin ) );
	}

	/**
	 * 解除認證後重新認證（key 遺失的站升級後的處置）：正常存回 option
	 *
	 * @test
	 * @group happy
	 */
	public function 解除認證後可重新認證(): void {
		$this->call_api_key_route( 'POST', [ 'api_key' => self::KEY ] );
		$this->call_api_key_route( 'DELETE' );
		$response = $this->call_api_key_route( 'POST', [ 'api_key' => 'pc-key-new' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pc-key-new', FetchPowerCloud::get_powercloud_api_key( '0' ) );
	}
}
