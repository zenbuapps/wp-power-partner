<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\LC\Services;

use J7\Powerhouse\Domains\AsSchedulerHandler\Shared\Base;
use J7\Powerhouse\Domains\Subscription\Shared\Enums\Status;
use J7\PowerPartner\Domains\Cloud\Services\CloudClient as CloudApi;
use J7\PowerPartner\Domains\LC\Core\LifeCycle;
use J7\WpUtils\Classes\General;
use J7\WpUtils\Classes\WP;

/**
 * LC 生命週期
 *
 * Status:
 * active 已啟用
 * cancelled 已取消
 * expired 已過期
 * on-hold 保留
 * pending-cancel 待取消
 */
final class ExpireHandler extends Base {

	/** @var string 排程的 hook */
	protected static string $hook = 'power_partner/3.1.0/lc/expire';

	/** @var array<int, string> 這次可以停用的授權碼 ids */
	private array $lc_ids = [];

	/**
	 * Constructor，每次傳入的資源實例可能不同
	 *
	 * @param \WC_Subscription $item 訂閱
	 * @throws \Exception 如果 $item 不是 \WC_Subscription 實例
	 */
	public function __construct(
		/** @var \WC_Subscription 訂閱 */
		protected $item,
	) {
		parent::__construct( $item );
	}

	/**
	 * 取得排程的參數，執行時會傳入 action_callback
	 *
	 * @return array{lc_ids: array<int|string>, subscription_id: int}
	 * */
	protected function get_args(): array {
		$subscription_id = $this->item->get_id();
		$this->lc_ids    = SubscriptionLicenseCodes::get_expirable_ids( $this->item );

		return [
			'lc_ids'          => $this->lc_ids,
			'subscription_id' => $subscription_id,
		];
	}

	/**
	 * 取得排程的 callback
	 *
	 * @param array{lc_ids: array<int|string>, subscription_id: int} $args 排程的參數
	 * @return void
	 */
	public static function action_callback( $args ): void {
		$subscription_id = $args['subscription_id'];

		$subscription = \wcs_get_subscription($subscription_id);
		if ( ! $subscription ) {
			return;
		}

		// 排程到執行之間隔了 4 小時，再確認一次狀態；垃圾桶是取消之後才進去的
		$status = $subscription->get_status();
		if ( ! in_array( $status, [ Status::CANCELLED->value, Status::EXPIRED->value, 'trash' ], true ) ) {
			$subscription->add_order_note( '未停用授權碼：訂閱目前不是已取消或已過期（' . \wcs_get_subscription_status_name( $status ) . '）' );
			return;
		}

		[ 'expire' => $lc_ids, 'keep' => $kept ] = SubscriptionLicenseCodes::partition_expirable( $subscription, $args['lc_ids'] );
		if ( $kept ) {
			$subscription->add_order_note( '保留授權碼，未停用：' . implode( '、', $kept ) );
		}
		if ( ! $lc_ids ) {
			if ( ! $kept ) {
				self::add_skipped_note( $subscription );
			}
			return;
		}

		// 發API停用授權碼
		// 訂閱失敗，發API停用授權碼
		// ids 來自本站訂閱的 lc_id meta，作者不符時允許以 legacy 重送（見 CloudClient::LEGACY_ON_NOT_OWNER_ENDPOINTS）
		$api_instance = CloudApi::instance();
		$response     = $api_instance->remote_post(
			'license-codes/expire',
			[
				'ids' => $lc_ids,
			],
			[ 'legacy_on_not_owner' => true ]
		);
		if (!CloudApi::is_success($response)) {
			LifeCycle::log_failure($subscription, '《過期》', $lc_ids, $response);
			return;
		}

		$body = \wp_remote_retrieve_body($response);
		$data = General::json_parse($body, []);

		$subscription->add_order_note('站長路可《過期》授權碼 成功（#' . implode( '、#', $lc_ids ) . "）: \n" . WP::array_to_html( is_array($data) ? $data : [] ));
	}

	/**
	 * 沒有授權碼可停用、因此沒有送出請求時，在訂單備註如實說明
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return void
	 */
	private static function add_skipped_note( \WC_Subscription $subscription ): void {
		$bound_ids = SubscriptionLicenseCodes::get_ids( $subscription );
		$subscription->add_order_note(
			$bound_ids
				? '未送出《過期》授權碼請求：這次排程沒有可停用的授權碼，此訂閱目前綁定的授權碼 #' . implode( ', #', $bound_ids ) . ' 狀態維持不變'
				: '未送出《過期》授權碼請求：此訂閱沒有綁定授權碼'
		);
	}

	/**
	 * 取消這筆訂閱所有等待中的停用排程
	 *
	 * 以訂閱 id 比對，不比對 lc_ids：排程後綁定可能變動、舊版在 HPOS 下排的是空清單，
	 * 用完整參數比對會找不到，訂閱恢復後授權碼仍會被停用。
	 *
	 * @param string $group 排程的群組
	 * @return int|null 第一個被取消的排程 action_id
	 */
	public function unschedule( $group = '' ): int|null {
		$subscription_id = $this->item->get_id();
		$actions         = \as_get_scheduled_actions(
			[
				'hook'     => self::$hook,
				'group'    => $group,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'search'   => "\"subscription_id\":{$subscription_id}}",
			]
		);

		$first_action_id = null;
		foreach ( $actions as $action_id => $action ) {
			$args = $action->get_args()[0] ?? null;
			if ( ! is_array( $args ) || (int) ( $args['subscription_id'] ?? 0 ) !== $subscription_id ) {
				continue;
			}
			\ActionScheduler_Store::instance()->delete_action( (int) $action_id );
			$this->after_unschedule( (int) $action_id, $group );
			$first_action_id ??= (int) $action_id;
		}

		return $first_action_id;
	}

	/**
	 * 單次排程後，寫入訂單備註
	 *
	 * @param int|null $action_id 排程的 action_id
	 * @param int      $timestamp 排程的時間
	 * @param string   $group     排程的群組
	 *
	 * @return void
	 */
	public function after_schedule_single( int|null $action_id, int $timestamp, string $group ): void {
		if ( ! $this->lc_ids ) {
			return;
		}

		if ( ! $action_id ) {
			// 失敗也不讓用戶知道他沒被停用
			return;
		}

		$date = \wp_date('Y-m-d H:i', $timestamp);
		$this->item->add_order_note("已排程動作 #{$action_id}， 於 {$date} 停用授權碼");
	}

	/**
	 * 取消排程後
	 *
	 * @param int    $action_id 排程的 action_id
	 * @param string $group     排程的群組
	 * @return void
	 */
	public function after_unschedule( int $action_id, string $group ): void {
		$this->item->add_order_note("已取消排程動作 #{$action_id}");
	}
}
