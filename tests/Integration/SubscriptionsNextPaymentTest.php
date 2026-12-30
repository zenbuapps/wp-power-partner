<?php
/**
 * GET /subscriptions/next-payment 整合測試
 *
 * 授權碼「期限」欄位的提示靠這支 API 判斷「自動續約日」或「已關閉自動續約」：
 * 回傳的 id 必須是整數，才對得上 CloudServer 授權碼的 subscription_id。
 * HPOS 與傳統訂單表各跑一次。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * @group happy
 * @group edge
 */
class SubscriptionsNextPaymentTest extends TestCase {

	private const ROUTE = '/power-partner/subscriptions/next-payment';

	/** @var int 會員 ID */
	private int $member_id = 0;

	/** 設定（每個測試前執行） */
	public function set_up(): void {
		parent::set_up();
		$this->skip_if_no_subscriptions();
		$this->member_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		\wp_set_current_user( $this->member_id );
	}

	/** 清理（每個測試後執行）；option 由交易回滾，這裡只還原記憶體中的狀態 */
	public function tear_down(): void {
		\delete_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION );
		\wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * 兩種訂單儲存方式
	 *
	 * @return array<string, array{bool}>
	 */
	public function order_storage_provider(): array {
		return [
			'傳統訂單表' => [ false ],
			'HPOS'       => [ true ],
		];
	}

	/**
	 * 切換訂單儲存方式，並確認真的切換了
	 *
	 * @param bool $hpos 是否使用 HPOS
	 */
	private function use_order_storage( bool $hpos ): void {
		if ( $hpos ) {
			\wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		}
		\update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled(), '前提：訂單儲存方式已切換' );
		$this->assertSame(
			$hpos,
			\str_contains( \WC_Data_Store::load( 'subscription' )->get_current_class_name(), 'Orders_Table' ),
			'前提：訂閱讀寫的是對應的資料表'
		);
	}

	/**
	 * 建立啟用中的訂閱
	 *
	 * @param int $next_payment 下次付款時間（unix timestamp），0 代表沒有
	 * @return \WC_Subscription
	 */
	private function create_active_subscription( int $next_payment ): \WC_Subscription {
		$subscription = \wcs_create_subscription(
			[
				'customer_id'      => $this->member_id,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'start_date'       => \gmdate( 'Y-m-d H:i:s', \time() - DAY_IN_SECONDS ),
				'status'           => 'pending',
			]
		);
		$this->assertInstanceOf( \WC_Subscription::class, $subscription );

		$subscription->update_status( 'active' );
		if ( $next_payment ) {
			$subscription->update_dates( [ 'next_payment' => \gmdate( 'Y-m-d H:i:s', $next_payment ) ] );
		} else {
			$subscription->delete_date( 'next_payment' );
		}
		$subscription->save();

		return $subscription;
	}

	/**
	 * 以瀏覽器的方式查詢：query string 的 id 一律是字串
	 *
	 * @param array<int|string> $ids 訂閱 id
	 * @return array<int, array{id: mixed, time: mixed}>
	 */
	private function query( array $ids ): array {
		$request = new \WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( [ 'ids' => \array_map( 'strval', $ids ) ] );
		$response = \rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * @dataProvider order_storage_provider
	 * @param bool $hpos 是否使用 HPOS
	 */
	public function test_字串id查詢時回傳整數id與下次付款時間( bool $hpos ): void {
		$this->use_order_storage( $hpos );
		$next_payment = \time() + 30 * DAY_IN_SECONDS;
		$first        = $this->create_active_subscription( $next_payment );
		$second       = $this->create_active_subscription( $next_payment + DAY_IN_SECONDS );

		$this->assertSame(
			[
				[
					'id'   => $first->get_id(),
					'time' => $next_payment,
				],
				[
					'id'   => $second->get_id(),
					'time' => $next_payment + DAY_IN_SECONDS,
				],
			],
			$this->query( [ $first->get_id(), $second->get_id() ] )
		);
	}

	/**
	 * @dataProvider order_storage_provider
	 * @param bool $hpos 是否使用 HPOS
	 */
	public function test_沒有下次付款日或已取消的訂閱time為0( bool $hpos ): void {
		$this->use_order_storage( $hpos );
		$no_next_payment = $this->create_active_subscription( 0 );
		$pending_cancel  = $this->create_active_subscription( \time() + 30 * DAY_IN_SECONDS );
		$pending_cancel->update_status( 'pending-cancel' );
		$cancelled = $this->create_active_subscription( \time() + 30 * DAY_IN_SECONDS );
		$cancelled->update_status( 'cancelled' );

		$ids = [ $no_next_payment->get_id(), $pending_cancel->get_id(), $cancelled->get_id() ];

		$this->assertSame(
			\array_map(
				static fn( int $id ): array => [
					'id'   => $id,
					'time' => 0,
				],
				$ids
			),
			$this->query( $ids )
		);
	}

	/**
	 * @dataProvider order_storage_provider
	 * @param bool $hpos 是否使用 HPOS
	 */
	public function test_略過不存在的訂閱且查詢不改動訂閱( bool $hpos ): void {
		$this->use_order_storage( $hpos );
		$next_payment = \time() + 30 * DAY_IN_SECONDS;
		$subscription = $this->create_active_subscription( $next_payment );
		$subscription->add_meta_data( 'lc_id', '777' );
		$subscription->save();

		$result = $this->query( [ $subscription->get_id(), 99999999 ] );

		$this->assertSame( [ $subscription->get_id() ], \array_column( $result, 'id' ) );
		$reloaded = \wcs_get_subscription( $subscription->get_id() );
		$this->assertSame( 'active', $reloaded->get_status() );
		$this->assertSame( $next_payment, $reloaded->get_time( 'next_payment' ) );
		$this->assertSame( '777', $reloaded->get_meta( 'lc_id' ) );
	}

	/** ids 不是陣列時維持原本的錯誤 */
	public function test_ids不是陣列時回傳錯誤(): void {
		$request = new \WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( [ 'ids' => '1' ] );
		$response = \rest_do_request( $request );

		$this->assertSame( 'invalid_subscription_ids', $response->get_data()['code'] );
	}
}
