<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\ShopSubscription;

/**
 * 訂閱結束後停用網站、恢復後重新打開網站的進度（issue #62）
 *
 * 一個網站一筆訂閱 meta，最多一個等待中的排程，由 SiteDisabler 與 SiteStarter 共用。
 *
 * @phpstan-type State array{step: string, failures: int, reason: string, next_at: int, request_id: string, sent_at: int, seen_at: int, error: string, was_open: bool, is_ours: bool}
 */
abstract class SiteState {

	/** @var string 確認結果與重試的 hook，參數 {subscription_id, site_id} */
	const RETRY_HOOK = 'power_partner/3.7.0/site/disable_retry';

	/** @var string 訂閱 meta 前綴，後面接網站 id。一站一筆，多個網站同時重試時不會互相覆蓋 */
	const META_PREFIX = '_pp_disable_site_state_';

	/** @var int 不知道結果時，隔幾秒回頭確認。間隔短，才分得出「沒停成」與「停用後又被打開」 */
	const VERIFY_DELAY = 300;

	/** @var int 舊架構的請求逾時或中斷後，雲端最多可能還會執行幾秒 */
	const MAX_RUNNING_TIME = 900;

	/** 新的一輪還沒停用，但上一輪停用的網站沒有成功打開 */
	const STEP_PENDING = 'pending';

	/** 已送出停用，等著確認結果 */
	const STEP_VERIFYING = 'verifying';

	/** 停用失敗，等著重試 */
	const STEP_RETRYING = 'retrying';

	/** 不再自動重試停用，需要手動處理 */
	const STEP_FAILED = 'failed';

	/** 已停用過；留著紀錄，這次訂閱結束後不再自動停用同一個網站 */
	const STEP_DONE = 'done';

	/** 訂閱已恢復，正在重新打開網站 */
	const STEP_STARTING = 'starting';

	/** 訂閱已恢復，但網站沒有打開，不再自動重試 */
	const STEP_START_FAILED = 'start_failed';

	/** @var State 新的一輪 */
	const NEW_STATE = [
		'step'       => self::STEP_PENDING,
		'failures'   => 0,
		'reason'     => '',
		'next_at'    => 0,
		// 主機端的工作編號，用來確認進行中的操作是不是本站送出的
		'request_id' => '',
		// 送出停用的時間；已知道結果時為 0
		'sent_at'    => 0,
		// 上次確定網站還沒停用的時間；0 代表結果是明確失敗，不必看時間
		'seen_at'    => 0,
		// 上次失敗時主機端記錄的錯誤，任何操作開始都會清掉它，不同就代表有人動過網站
		'error'      => '',
		// 送出停用之前網站確定開著
		'was_open'   => false,
		// 網站確定是因為這次訂閱結束而停用的，恢復時才可以自動打開
		'is_ours'    => false,
	];

	/**
	 * 網站的進度
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return State|null 沒有紀錄時為 null
	 */
	public static function get( \WC_Subscription $subscription, string $site_id ): ?array {
		$state = $subscription->get_meta( self::META_PREFIX . $site_id );
		if ( ! is_array( $state ) || ! isset( $state['step'] ) ) {
			return null;
		}
		return [
			'step'       => (string) $state['step'],
			'failures'   => (int) ( $state['failures'] ?? 0 ),
			'reason'     => (string) ( $state['reason'] ?? '' ),
			'next_at'    => (int) ( $state['next_at'] ?? 0 ),
			'request_id' => (string) ( $state['request_id'] ?? '' ),
			'sent_at'    => (int) ( $state['sent_at'] ?? 0 ),
			'seen_at'    => (int) ( $state['seen_at'] ?? 0 ),
			'error'      => (string) ( $state['error'] ?? '' ),
			'was_open'   => ! empty( $state['was_open'] ),
			'is_ours'    => ! empty( $state['is_ours'] ),
		];
	}

	/**
	 * 這筆訂閱有紀錄的網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return array<int, string> 網站 id
	 */
	public static function get_site_ids( \WC_Subscription $subscription ): array {
		$site_ids = [];
		foreach ( $subscription->get_meta_data() as $meta ) {
			$key = (string) $meta->get_data()['key'];
			if ( str_starts_with( $key, self::META_PREFIX ) ) {
				$site_ids[] = substr( $key, strlen( self::META_PREFIX ) );
			}
		}
		return $site_ids;
	}

	/**
	 * 存下進度，並取消等待中的排程
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        進度
	 * @return void
	 */
	public static function save( \WC_Subscription $subscription, string $site_id, array $state ): void {
		self::unschedule( $subscription, $site_id );
		$state['reason'] = mb_substr( $state['reason'], 0, 200 );
		$subscription->update_meta_data( self::META_PREFIX . $site_id, $state );
		$subscription->save();
	}

	/**
	 * 存下進度並排下一次執行
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        進度
	 * @param int              $delay        幾秒後執行
	 * @return int 執行時間
	 */
	public static function schedule( \WC_Subscription $subscription, string $site_id, array $state, int $delay ): int {
		$state['next_at'] = time() + $delay;
		self::save( $subscription, $site_id, $state );
		\as_schedule_single_action( $state['next_at'], self::RETRY_HOOK, self::retry_args( $subscription, $site_id ) );
		return $state['next_at'];
	}

	/**
	 * 是否有等待中或執行中的排程
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return bool
	 */
	public static function has_schedule( \WC_Subscription $subscription, string $site_id ): bool {
		return \as_has_scheduled_action( self::RETRY_HOOK, self::retry_args( $subscription, $site_id ) );
	}

	/**
	 * 目前這個進度的排程是否被人取消
	 *
	 * 存新進度時也會取消舊排程，所以要比對時間：時間相同才是這個進度自己的排程。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return bool
	 */
	public static function is_schedule_canceled( \WC_Subscription $subscription, string $site_id, array $state ): bool {
		$query  = [
			'hook'     => self::RETRY_HOOK,
			'args'     => self::retry_args( $subscription, $site_id ),
			'orderby'  => 'action_id',
			'order'    => 'DESC',
			'per_page' => 1,
		];
		$latest = \as_get_scheduled_actions( $query, 'ids' );
		return $latest && $latest === \as_get_scheduled_actions(
			[
				...$query,
				'status'       => 'canceled',
				'date'         => $state['next_at'],
				'date_compare' => '=',
			],
			'ids'
		);
	}

	/**
	 * 清除進度與等待中的排程
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return void
	 */
	public static function clear( \WC_Subscription $subscription, string $site_id ): void {
		self::unschedule( $subscription, $site_id );
		$subscription->delete_meta_data( self::META_PREFIX . $site_id );
		$subscription->save();
	}

	/**
	 * 同一個網站一次只讓一個程序讀取並改寫進度，避免互相蓋掉
	 *
	 * 程序中斷時資料庫會自動釋放；等不到鎖仍照常執行，不可因此漏記結果。執行期間不可呼叫主機端。
	 *
	 * @template T
	 * @param string        $site_id  網站 id
	 * @param callable(): T $callback 要執行的動作
	 * @return T
	 */
	public static function with_lock( string $site_id, callable $callback ): mixed {
		global $wpdb;
		$name = 'pp_site_' . md5( DB_NAME . $wpdb->prefix . $site_id );
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * 略過快取，重新讀取訂閱
	 *
	 * 停用一個網站最長要十分鐘，期間其他程序可能已經恢復了訂閱。
	 *
	 * @param int $subscription_id 訂閱 id
	 * @return \WC_Subscription|null 讀不到時為 null
	 */
	public static function reload( int $subscription_id ): ?\WC_Subscription {
		self::clear_cache( $subscription_id );
		$subscription = \wcs_get_subscription( $subscription_id );
		if ( ! $subscription instanceof \WC_Subscription ) {
			return null;
		}
		$subscription->read_meta_data( true );
		return $subscription;
	}

	/**
	 * 清除訂閱的快取，三種訂單儲存方式都涵蓋
	 *
	 * @param int $subscription_id 訂閱 id
	 * @return void
	 */
	public static function clear_cache( int $subscription_id ): void {
		\clean_post_cache( $subscription_id );
		\WC_Cache_Helper::invalidate_cache_group( 'object_' . $subscription_id );

		$order_cache = \Automattic\WooCommerce\Caches\OrderCache::class;
		if ( class_exists( $order_cache ) ) {
			\wc_get_container()->get( $order_cache )->remove( $subscription_id );
		}
		$data_store = \WC_Data_Store::load( 'subscription' );
		if ( $data_store->has_callable( 'clear_cached_data' ) ) {
			$data_store->clear_cached_data( [ $subscription_id ] ); // @phpstan-ignore-line HPOS 才有這個方法
		}
	}

	/**
	 * 網站是否仍歸這筆訂閱管
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return bool
	 */
	public static function is_managed_by( \WC_Subscription $subscription, string $site_id ): bool {
		$linked_site_ids = ShopSubscription::get_linked_site_ids( $subscription->get_id() );
		return $linked_site_ids
		? in_array( $site_id, $linked_site_ids, true )
		// 沒有綁定紀錄的舊訂閱，網站 id 來自原始開站紀錄
		: ! $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY );
	}

	/**
	 * 送出的停用是否可能還在執行
	 *
	 * 舊架構做完才回應，逾時或中斷後雲端可能還在做，這時查到「開著」不算數。
	 *
	 * @param string $site_id 網站 id
	 * @param State  $state   進度
	 * @return bool
	 */
	public static function is_running( string $site_id, array $state ): bool {
		$is_recent = $state['sent_at'] && time() - $state['sent_at'] < self::MAX_RUNNING_TIME;
		return $is_recent && LinkedSites::WPCD_HOST_TYPE === LinkedSites::get_host_type( $site_id );
	}

	/**
	 * 備註裡網站 id 的寫法
	 *
	 * @param string $site_id 網站 id
	 * @return string
	 */
	public static function label( string $site_id ): string {
		return ( LinkedSites::WPCD_HOST_TYPE === LinkedSites::get_host_type( $site_id ) ? '網站ID' : 'websiteId' ) . ": {$site_id}";
	}

	/**
	 * 寫訂單備註與 log
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $note         內容
	 * @param string           $level        log 等級
	 * @return void
	 */
	public static function note( \WC_Subscription $subscription, string $note, string $level = 'info' ): void {
		$subscription->add_order_note( $note );
		Plugin::logger( $note, $level, [ 'subscription_id' => $subscription->get_id() ] );
	}

	/**
	 * 取消等待中的排程
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return void
	 */
	private static function unschedule( \WC_Subscription $subscription, string $site_id ): void {
		\as_unschedule_all_actions( self::RETRY_HOOK, self::retry_args( $subscription, $site_id ) );
	}

	/**
	 * 排程的參數；取消時要完全相同才找得到
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return array{0: array{subscription_id: int, site_id: string}}
	 */
	private static function retry_args( \WC_Subscription $subscription, string $site_id ): array {
		return [
			[
				'subscription_id' => $subscription->get_id(),
				'site_id'         => $site_id,
			],
		];
	}
}
