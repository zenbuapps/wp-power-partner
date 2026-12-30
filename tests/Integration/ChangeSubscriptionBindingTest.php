<?php
/**
 * 後台網站列表的「綁定訂閱」／「解除綁定」（issue #60）
 *
 * linked_site_ids 是「完整清單」：帶一個站等於宣告這張訂閱只有這個站。
 * 「綁定訂閱」只知道自己這一站，必須帶 mode=append，由 PHP 保留訂閱原本已綁的站。
 */

declare( strict_types=1 );

namespace Tests\Integration;

use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * @group happy
 * @group edge
 */
class ChangeSubscriptionBindingTest extends TestCase {

	private const SITE_A = 'aaaaaaaa-0000-4000-8000-00000000000a';
	private const SITE_B = 'bbbbbbbb-0000-4000-8000-00000000000b';
	private const SITE_C = 'cccccccc-0000-4000-8000-00000000000c';

	/** @var array<int, array{0: int, 1: array<int, string>}> pp_linked_site_ids_updated 收到的（訂閱 id, 新 site ids） */
	private array $events = [];

	/** @var callable */
	private $listener;

	protected function configure_dependencies(): void {
		$this->skip_if_no_subscriptions();
		\wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->listener = function ( $subscription, $new_ids ) {
			$this->events[] = [ $subscription->get_id(), array_map( 'strval', array_values( $new_ids ) ) ];
		};
		\add_action( ShopSubscription::LINKED_SITE_IDS_UPDATED_ACTION, $this->listener, 10, 2 );

		rest_get_server();
	}

	public function tear_down(): void {
		if ( isset( $this->listener ) ) {
			\remove_action( ShopSubscription::LINKED_SITE_IDS_UPDATED_ACTION, $this->listener, 10 );
		}
		\wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * @param array<int, string> $site_ids 已綁定的站台
	 * @return int 訂閱 id
	 */
	private function subscription( array $site_ids ): int {
		$customer_id = $this->factory()->user->create( [ 'role' => 'customer' ] );
		$order       = \wc_create_order( [ 'customer_id' => $customer_id ] );
		$this->assertInstanceOf( \WC_Order::class, $order );

		$subscription = \wcs_create_subscription(
			[
				'order_id'         => $order->get_id(),
				'status'           => 'active',
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'customer_id'      => $customer_id,
			]
		);
		$this->assertInstanceOf( \WC_Subscription::class, $subscription );
		foreach ( $site_ids as $site_id ) {
			$subscription->add_meta_data( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id, false );
		}
		$subscription->save();
		return $subscription->get_id();
	}

	/**
	 * @param string               $route 路由
	 * @param array<string, mixed> $body  body
	 * @return array<string, mixed>
	 */
	private function post( string $route, array $body ): array {
		$request = new \WP_REST_Request( 'POST', "/power-partner/{$route}" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) \wp_json_encode( $body ) );
		return (array) rest_do_request( $request )->get_data();
	}

	/**
	 * 與 SubscriptionBinding.tsx 送出的內容相同
	 *
	 * @param int    $subscription_id 訂閱
	 * @param string $site_id         站台
	 * @return array<string, mixed>
	 */
	private function bind( int $subscription_id, string $site_id ): array {
		return $this->post(
			'change-subscription',
			[
				'subscription_id' => (string) $subscription_id,
				'site_id'         => $site_id,
				'mode'            => 'append',
			]
		);
	}

	/**
	 * @param int $subscription_id 訂閱
	 * @return array<int, string>
	 */
	private function linked( int $subscription_id ): array {
		return array_values( ShopSubscription::get_linked_site_ids( $subscription_id ) );
	}

	public function test_已有一站再綁一站時保留原本的站(): void {
		$subscription_id = $this->subscription( [ self::SITE_A ] );

		$this->assertSame( 200, $this->bind( $subscription_id, self::SITE_B )['status'] );

		$this->assertSame( [ self::SITE_A, self::SITE_B ], $this->linked( $subscription_id ) );
	}

	public function test_重複綁同一站時綁定不變(): void {
		$subscription_id = $this->subscription( [ self::SITE_A, self::SITE_B ] );

		$this->assertSame( 200, $this->bind( $subscription_id, self::SITE_B )['status'] );

		$this->assertSame( [ self::SITE_A, self::SITE_B ], $this->linked( $subscription_id ) );
		$this->assertSame( [], $this->events, '沒有變更時不可觸發 pp_linked_site_ids_updated' );
	}

	public function test_解除其中一站時只移除那一站(): void {
		$subscription_id = $this->subscription( [ self::SITE_A, self::SITE_B, self::SITE_C ] );

		$this->assertSame( 200, $this->post( 'unbind-site', [ 'site_id' => self::SITE_B ] )['status'] );

		$this->assertSame( [ self::SITE_A, self::SITE_C ], $this->linked( $subscription_id ) );
	}

	public function test_改綁到另一張訂閱時從舊訂閱移除且兩邊的其他站不受影響(): void {
		$old = $this->subscription( [ self::SITE_A, self::SITE_B ] );
		$new = $this->subscription( [ self::SITE_C ] );

		$this->assertSame( 200, $this->bind( $new, self::SITE_B )['status'] );

		$this->assertSame( [ self::SITE_A ], $this->linked( $old ) );
		$this->assertSame( [ self::SITE_C, self::SITE_B ], $this->linked( $new ) );
	}

	public function test_已綁多站的訂閱再綁一站時不會先變成空的(): void {
		$subscription_id = $this->subscription( [ self::SITE_A, self::SITE_B ] );

		$this->bind( $subscription_id, self::SITE_C );

		// 先移除再寫回會多觸發一次「沒有任何網站」，讓監聽者取消這張訂閱已排程的信
		$this->assertSame( [ [ $subscription_id, [ self::SITE_A, self::SITE_B, self::SITE_C ] ] ], $this->events );
	}

	public function test_不帶mode時linked_site_ids仍是完整清單(): void {
		$subscription_id = $this->subscription( [ self::SITE_A, self::SITE_B ] );

		$response = $this->post(
			'change-subscription',
			[
				'subscription_id' => (string) $subscription_id,
				'site_id'         => self::SITE_C,
				'linked_site_ids' => [ self::SITE_A, self::SITE_C ],
			]
		);

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( [ self::SITE_A, self::SITE_C ], $this->linked( $subscription_id ) );
	}

	public function test_綁定時沒帶site_id回失敗且綁定不變(): void {
		$subscription_id = $this->subscription( [ self::SITE_A ] );

		$this->assertSame( 500, $this->bind( $subscription_id, '' )['status'] );
		$this->assertSame( [ self::SITE_A ], $this->linked( $subscription_id ) );
	}
}
