<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Api\Fetch;
use J7\PowerPartner\Api\FetchPowerCloud;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * 停用訂閱已結束的網站，失敗時自動重試（issue #62）
 *
 * 絕不能停掉有效客戶的網站：第一次與每次重試前都以 LiveBinding::is_ended() 與
 * SiteOwnership::get_keep_reason() 重新確認。
 *
 * 只重試「這次停用失敗」：停用成功過一次就結束，之後網站又被打開也不再自動停用。
 * 無法排除「其實停用成功過、後來又被打開」時一律不再重試，只留下標示。
 *
 * 只處理停用排程執行過的網站，外掛更新不會回頭停用以前漏停的站。
 *
 * @phpstan-type State array{step: string, failures: int, reason: string, next_at: int, host_type: string, request_id: string, seen_at: int, error: string}
 */
abstract class SiteDisabler {

	/** @var string 重試排程的 hook，參數 {subscription_id, site_id} */
	const RETRY_HOOK = 'power_partner/3.7.0/site/disable_retry';

	/** @var string 訂閱 meta 前綴，後面接網站 id。一站一筆，多個網站同時重試時不會互相覆蓋 */
	const STATE_META_PREFIX = '_pp_disable_site_state_';

	/** @var array<int, int> 第 n 次失敗後隔幾秒重試（30 分、2 小時、8 小時、1 天、3 天），用完就停止 */
	const RETRY_DELAYS = [ 1800, 7200, 28800, 86400, 259200 ];

	/** @var int 不知道停用成功了沒有時，隔幾秒回頭確認。間隔短，才分得出「沒停成」與「停用後又被打開」 */
	const VERIFY_DELAY = 300;

	/** @var int 距離上次確定還沒停用超過幾秒，就分不出「沒停成」與「停用後又被打開」，不再重試 */
	const CONFIRM_WINDOW = 1800;

	/** 已送出停用，等著確認主機端的結果 */
	const STEP_VERIFYING = 'verifying';

	/** 停用失敗，等著重試 */
	const STEP_RETRYING = 'retrying';

	/** 不再自動重試，需要手動處理 */
	const STEP_FAILED = 'failed';

	/** 已停用過；留著紀錄，這次訂閱結束後不再自動停用同一個網站 */
	const STEP_DONE = 'done';

	/** @var State 新的一輪 */
	private const NEW_STATE = [
		'step'       => self::STEP_RETRYING,
		'failures'   => 0,
		'reason'     => '',
		'next_at'    => 0,
		'host_type'  => '',
		// 主機端的停用工作編號，用來確認進行中的操作是不是這次停用
		'request_id' => '',
		// 上次確定網站還沒停用的時間；0 代表結果是明確失敗，不必看時間
		'seen_at'    => 0,
		// 上次失敗時主機端記錄的錯誤，任何操作開始都會清掉它，不同就代表有人動過網站
		'error'      => '',
	];

	/**
	 * 註冊重試排程的 callback
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( self::RETRY_HOOK, [ static::class, 'retry_callback' ] );
	}

	/**
	 * 停用排程執行時，停用一個網站；呼叫前必須先以 LiveBinding::is_ended() 確認訂閱已結束
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param string           $host_type    LinkedSites::resolve_host_type() 的結果
	 * @return void
	 */
	public static function disable( \WC_Subscription $subscription, string $site_id, string $host_type ): void {
		$state = self::get_state( $subscription, $site_id );
		if ( null !== $state ) {
			$text = self::STEP_DONE === $state['step'] ? '這次訂閱結束後已停用過，不再自動停用' : '已在處理';
			self::note( $subscription, "未停用網站：{$site_id}（{$text}）", 'info' );
			return;
		}
		self::send(
			$subscription,
			$site_id,
			[
				...self::NEW_STATE,
				'host_type' => $host_type,
			]
			);
	}

	/**
	 * 重試排程的 callback
	 *
	 * @param array{subscription_id: int, site_id: string} $args 排程的參數
	 * @return void
	 */
	public static function retry_callback( $args ): void {
		$site_id      = (string) $args['site_id'];
		$subscription = \wcs_get_subscription( $args['subscription_id'] );
		if ( ! $subscription instanceof \WC_Subscription ) {
			Plugin::logger( "重試停用網站：訂閱 #{$args['subscription_id']} 不存在", 'error', $args );
			return;
		}

		$state = self::get_state( $subscription, $site_id );
		if ( ! $state || ! in_array( $state['step'], [ self::STEP_VERIFYING, self::STEP_RETRYING ], true ) ) {
			return;
		}

		if ( ! LiveBinding::is_ended( $subscription ) ) {
			$status = \wcs_get_subscription_status_name( $subscription->get_status() );
			self::clear( $subscription, $site_id );
			self::note( $subscription, "取消停用網站的重試：{$site_id}（訂閱目前是{$status}）", 'info' );
			return;
		}

		if ( ! self::is_managed_by( $subscription, $site_id ) ) {
			self::clear( $subscription, $site_id );
			self::note( $subscription, "取消停用網站的重試：{$site_id}（網站已不綁在此訂閱）", 'info' );
			return;
		}

		if ( self::STEP_VERIFYING === $state['step'] ) {
			self::verify( $subscription, $site_id, $state );
			return;
		}

		$state = self::check_before_retry( $subscription, $site_id, $state );
		if ( $state ) {
			self::send( $subscription, $site_id, $state );
		}
	}

	/**
	 * 訂閱恢復或開始新的寬限期時，清除這筆訂閱所有網站的紀錄與重試
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return void
	 */
	public static function cancel( \WC_Subscription $subscription ): void {
		$site_ids = [];
		foreach ( $subscription->get_meta_data() as $meta ) {
			$key = (string) $meta->get_data()['key'];
			if ( str_starts_with( $key, self::STATE_META_PREFIX ) ) {
				$site_ids[] = substr( $key, strlen( self::STATE_META_PREFIX ) );
			}
		}
		foreach ( $site_ids as $site_id ) {
			self::clear( $subscription, $site_id );
		}
	}

	/**
	 * 有人從本站手動啟用或停用網站：以人的決定為準，未完成的重試到此為止
	 *
	 * @param string $site_id 網站 id
	 * @return void
	 */
	public static function on_manual_toggle( string $site_id ): void {
		foreach ( LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [] as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			$state        = $subscription instanceof \WC_Subscription ? self::get_state( $subscription, $site_id ) : null;
			if ( $state && self::STEP_DONE !== $state['step'] ) {
				self::mark_done( $subscription, $site_id );
				self::note( $subscription, "網站已手動啟用或停用，不再自動停用：{$site_id}", 'info' );
			}
		}
	}

	/**
	 * 網站的停用紀錄
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return State|null 這次訂閱結束後還沒處理過時為 null
	 */
	public static function get_state( \WC_Subscription $subscription, string $site_id ): ?array {
		$state = $subscription->get_meta( self::STATE_META_PREFIX . $site_id );
		if ( ! is_array( $state ) || ! isset( $state['step'] ) ) {
			return null;
		}
		return [
			'step'       => (string) $state['step'],
			'failures'   => (int) ( $state['failures'] ?? 0 ),
			'reason'     => (string) ( $state['reason'] ?? '' ),
			'next_at'    => (int) ( $state['next_at'] ?? 0 ),
			'host_type'  => (string) ( $state['host_type'] ?? '' ),
			'request_id' => (string) ( $state['request_id'] ?? '' ),
			'seen_at'    => (int) ( $state['seen_at'] ?? 0 ),
			'error'      => (string) ( $state['error'] ?? '' ),
		];
	}

	/**
	 * 確認可以停用後送出請求
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function send( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$keep_reason = SiteOwnership::get_keep_reason( $subscription, $site_id );
		if ( null !== $keep_reason ) {
			self::clear( $subscription, $site_id );
			self::note( $subscription, "保留網站，未停用：{$site_id}（{$keep_reason}）", 'info' );
			return;
		}

		$is_wpcd = LinkedSites::WPCD_HOST_TYPE === $state['host_type'];
		$label   = "訂閱ID: {$subscription->get_id()}，上層訂單號碼: {$subscription->get_parent_id()}，" . ( $is_wpcd ? '網站ID' : 'websiteId' ) . ": {$site_id}";
		$result  = $is_wpcd
		? Fetch::request_disable_site( $site_id, "停用網站，{$label}" )
		: FetchPowerCloud::patch_website( self::api_user_id( $subscription ), $site_id, 'stop' );

		// 主機端只是排進佇列；已經停止的網站不會有 request_id
		$request_id = $result['request_id'] ?? '';
		if ( $result['ok'] && '' === $request_id ) {
			self::finish( $subscription, $site_id, "已停用網站，{$label}" );
			return;
		}

		// 請求可能已送達。新架構的 5xx 也一樣：主機端派工後才失去回應時會回 502
		$is_unknown = ! empty( $result['unknown'] ) || ( ! $is_wpcd && $result['status'] >= 500 );
		if ( $result['ok'] || ( $is_unknown && ! $is_wpcd ) ) {
			$state = [
				...$state,
				'step'       => self::STEP_VERIFYING,
				'reason'     => '',
				'request_id' => $request_id,
				'seen_at'    => time(),
			];
			self::schedule( $subscription, $site_id, $state, self::VERIFY_DELAY );
			$result['ok']
			? self::note( $subscription, "已送出停用網站，稍後確認結果，{$label}", 'info' )
			: self::note( $subscription, "停用網站失敗，{$label}，請檢查 PowerCloud API（沒有收到明確回應，稍後確認是否已停用）", 'error' );
			return;
		}

		$hint   = $is_wpcd ? '請檢查 WPCD API 與 partner_id 設定' : '請檢查 PowerCloud API';
		$reason = $result['message'] ?: ( $is_unknown ? '沒有收到回應，無法確認是否已停用' : ( 0 === $result['status'] ? '無法連線' : "HTTP {$result['status']}" ) );
		// 舊架構查不到結果，但重送是安全的（已停用的網站會直接回成功），所以盡快重送
		$state = [
			...$state,
			'seen_at' => $is_unknown ? time() : 0,
		];
		self::fail( $subscription, $site_id, $state, $reason, "停用網站失敗，{$label}，{$hint}（{$reason}）", $is_unknown ? self::VERIFY_DELAY : null );
	}

	/**
	 * 送出停用之後，向主機端確認結果（只有新架構）
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function verify( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$site     = FetchPowerCloud::fetch_website_state( self::api_user_id( $subscription ), $site_id );
		$is_fresh = self::is_fresh( $state );

		if ( null === $site ) {
			$is_fresh
			? self::schedule(
				$subscription,
				$site_id,
				[
					...$state,
					'reason' => '查不到網站目前狀態',
				],
				self::VERIFY_DELAY
				)
			: self::give_up( $subscription, $site_id, $state, '查不到網站目前狀態，無法確認是否已停用' );
			return;
		}

		if ( '' !== $site['action'] ) {
			// 沒收到回應的那一次沒有編號，剛送出就看到停用中即視為同一次
			$is_ours = '' !== $state['request_id'] ? $state['request_id'] === $site['request_id'] : $is_fresh && 'STOP' === $site['action'];
			if ( $is_ours ) {
				$state = [
					...$state,
					'reason'     => '主機端仍在處理',
					'request_id' => $site['request_id'],
					'seen_at'    => time(),
				];
				self::schedule( $subscription, $site_id, $state, self::VERIFY_DELAY );
				return;
			}
			self::give_up( $subscription, $site_id, $state, '主機端正在執行其他操作，無法確認是否停用過' );
			return;
		}

		if ( 'stopped' === $site['status'] ) {
			self::finish( $subscription, $site_id, "已停用網站，主機端已確認，websiteId: {$site_id}" );
			return;
		}

		if ( '' === $site['error'] && '' !== $state['request_id'] ) {
			// 主機端收下的停用沒有留下錯誤，代表成功過，之後又被啟動
			self::finish( $subscription, $site_id, "網站停用後又被啟動，不再自動停用，websiteId: {$site_id}" );
			return;
		}

		if ( ! $is_fresh ) {
			self::give_up( $subscription, $site_id, $state, '太久沒有確認結果，無法判斷是否停用過' );
			return;
		}

		$reason = $site['error'] ?: '主機端沒有收到停用請求';
		$state  = [
			...$state,
			'request_id' => '',
			'seen_at'    => 0,
			'error'      => $site['error'],
		];
		self::fail( $subscription, $site_id, $state, $reason, "停用網站失敗，websiteId: {$site_id}（{$reason}）" );
	}

	/**
	 * 重試前確認上次失敗之後沒有人動過網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return State|null 不可重送時為 null，後續已處理完
	 */
	private static function check_before_retry( \WC_Subscription $subscription, string $site_id, array $state ): ?array {
		if ( LinkedSites::WPCD_HOST_TYPE === $state['host_type'] ) {
			if ( $state['seen_at'] && ! self::is_fresh( $state ) ) {
				self::give_up( $subscription, $site_id, $state, '上次沒有收到回應，已無法判斷是否停用過' );
				return null;
			}
			return $state;
		}

		$site = FetchPowerCloud::fetch_website_state( self::api_user_id( $subscription ), $site_id );
		if ( null === $site ) {
			self::fail( $subscription, $site_id, $state, '查不到網站目前狀態', "停用網站的重試未送出：{$site_id}（查不到網站目前狀態）" );
			return null;
		}

		if ( 'stopped' === $site['status'] ) {
			self::finish( $subscription, $site_id, "網站已是停用狀態，websiteId: {$site_id}" );
			return null;
		}

		if ( in_array( $site['action'], [ 'START', 'STOP' ], true ) || ( '' !== $state['error'] && $state['error'] !== $site['error'] ) ) {
			self::give_up( $subscription, $site_id, $state, '上次失敗之後網站有其他操作，無法判斷是否停用過' );
			return null;
		}

		return [
			...$state,
			'error' => $site['error'],
		];
	}

	/**
	 * 距離上次確定還沒停用的時間夠短，看到網站開著就代表沒停成
	 *
	 * @param State $state 目前進度
	 * @return bool
	 */
	private static function is_fresh( array $state ): bool {
		return time() - $state['seen_at'] <= self::CONFIRM_WINDOW;
	}

	/**
	 * 網站是否仍歸這筆訂閱管
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return bool
	 */
	private static function is_managed_by( \WC_Subscription $subscription, string $site_id ): bool {
		$linked_site_ids = ShopSubscription::get_linked_site_ids( $subscription->get_id() );
		return $linked_site_ids
		? in_array( $site_id, $linked_site_ids, true )
		// 沒有綁定紀錄的舊訂閱，網站 id 來自原始開站紀錄
		: ! $subscription->get_meta( ShopSubscription::LINKED_SITES_CLEARED_META_KEY );
	}

	/**
	 * 記錄失敗；還有次數就排下一次重試，間隔逐次拉長
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @param string           $reason       原因，會顯示在網站列表
	 * @param string           $note         訂單備註
	 * @param int|null         $delay        指定幾秒後重試
	 * @return void
	 */
	private static function fail( \WC_Subscription $subscription, string $site_id, array $state, string $reason, string $note, ?int $delay = null ): void {
		$next_delay = self::RETRY_DELAYS[ $state['failures'] ] ?? null;
		if ( null === $next_delay ) {
			self::give_up( $subscription, $site_id, $state, $reason, $note . '，已重試 ' . count( self::RETRY_DELAYS ) . ' 次' );
			return;
		}

		$state   = [
			...$state,
			'step'     => self::STEP_RETRYING,
			'failures' => $state['failures'] + 1,
			'reason'   => $reason,
		];
		$next_at = self::schedule( $subscription, $site_id, $state, $delay ?? $next_delay );
		self::note( $subscription, $note . '，將於 ' . \wp_date( 'Y-m-d H:i', $next_at ) . " 自動重試（第 {$state['failures']} 次，共 " . count( self::RETRY_DELAYS ) . ' 次）', 'error' );
	}

	/**
	 * 不再自動重試，留下原因給人處理
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @param string           $reason       原因，會顯示在網站列表
	 * @param string|null      $note         訂單備註
	 * @return void
	 */
	private static function give_up( \WC_Subscription $subscription, string $site_id, array $state, string $reason, ?string $note = null ): void {
		self::unschedule( $subscription, $site_id );
		self::save_state(
			$subscription,
			$site_id,
			[
				...$state,
				'step'    => self::STEP_FAILED,
				'reason'  => $reason,
				'next_at' => 0,
			]
		);
		self::note( $subscription, ( $note ?? "停用網站：{$site_id}（{$reason}）" ) . '，不再自動重試，請手動處理', 'error' );
	}

	/**
	 * 停用成功；綁著同一個網站的其他訂閱也一併記錄，之後輪到它們的停用排程時不會再停一次
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param string           $note         訂單備註
	 * @return void
	 */
	private static function finish( \WC_Subscription $subscription, string $site_id, string $note ): void {
		self::mark_done( $subscription, $site_id );
		self::note( $subscription, $note, 'info' );

		foreach ( LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [] as $other_id ) {
			$other = $other_id === $subscription->get_id() ? null : \wcs_get_subscription( $other_id );
			if ( $other instanceof \WC_Subscription && LiveBinding::is_ended( $other ) ) {
				self::mark_done( $other, $site_id );
			}
		}
	}

	/**
	 * 記錄這次訂閱結束後已停用過這個網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return void
	 */
	private static function mark_done( \WC_Subscription $subscription, string $site_id ): void {
		self::unschedule( $subscription, $site_id );
		self::save_state(
			$subscription,
			$site_id,
			[
				...self::NEW_STATE,
				'step' => self::STEP_DONE,
			]
			);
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
	private static function schedule( \WC_Subscription $subscription, string $site_id, array $state, int $delay ): int {
		self::unschedule( $subscription, $site_id );
		$next_at = time() + $delay;
		self::save_state(
			$subscription,
			$site_id,
			[
				...$state,
				'next_at' => $next_at,
			]
			);
		\as_schedule_single_action( $next_at, self::RETRY_HOOK, self::retry_args( $subscription, $site_id ) );
		return $next_at;
	}

	/**
	 * 存下進度
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        進度
	 * @return void
	 */
	private static function save_state( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$state['reason'] = mb_substr( $state['reason'], 0, 200 );
		$subscription->update_meta_data( self::STATE_META_PREFIX . $site_id, $state );
		$subscription->save();
	}

	/**
	 * 清除進度與等待中的重試
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return void
	 */
	private static function clear( \WC_Subscription $subscription, string $site_id ): void {
		self::unschedule( $subscription, $site_id );
		$subscription->delete_meta_data( self::STATE_META_PREFIX . $site_id );
		$subscription->save();
	}

	/**
	 * 取消等待中的重試
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return void
	 */
	private static function unschedule( \WC_Subscription $subscription, string $site_id ): void {
		\as_unschedule_all_actions( self::RETRY_HOOK, self::retry_args( $subscription, $site_id ) );
	}

	/**
	 * 重試排程的參數；取消時要完全相同才找得到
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

	/**
	 * 寫訂單備註與 log
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $note         內容
	 * @param string           $level        log 等級
	 * @return void
	 */
	private static function note( \WC_Subscription $subscription, string $note, string $level ): void {
		$subscription->add_order_note( $note );
		Plugin::logger( $note, $level, [ 'subscription_id' => $subscription->get_id() ] );
	}
}
