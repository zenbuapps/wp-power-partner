<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\DataTabs\LinkedSites;
use J7\PowerPartner\Product\SiteSync;
use J7\PowerPartner\ShopSubscription;

/**
 * 停用訂閱已結束的網站，失敗時自動重試（issue #62）
 *
 * 絕不能停掉有效客戶的網站：每個網站每次送出前都略過快取重新讀取訂閱，確認它仍已結束、
 * 網站仍歸它管、而且沒有其他有效訂閱在用；停用完成後再確認一次，已恢復就交給 SiteStarter 打開。
 *
 * 只重試「這次停用失敗」：停用成功過一次就結束，之後網站又被打開也不再自動停用。
 * 無法排除「其實停用成功過、後來又被打開」時一律不再重試，只留下標示。
 *
 * 同一個網站可能同時歸好幾筆已結束的訂閱管（綁在多筆、或混合結帳的舊資料），只由其中一筆送出與重試，
 * 其他的等它的結果；那一筆沒有處理完就離開時，等著的會自己接手，不會漏停。
 *
 * 只處理停用排程執行過的網站，外掛更新不會回頭停用以前漏停的站。
 *
 * @phpstan-import-type State from SiteState
 * @phpstan-import-type Site from SiteHost
 */
abstract class SiteDisabler {

	/** @var array<int, int> 第 n 次失敗後隔幾秒重試（30 分、2 小時、8 小時、1 天、3 天），用完就停止 */
	const RETRY_DELAYS = [ 1800, 7200, 28800, 86400, 259200 ];

	/** @var int 距離上次確定還沒停用超過幾秒，就分不出「沒停成」與「停用後又被打開」，不再重試 */
	const CONFIRM_WINDOW = 1800;

	/** @var int 送出停用之前，網站還在處理中或查不到狀態時，最多先等幾次 */
	const MAX_WAITS = 6;

	/** @var string 等候其他訂閱停用同一個網站時的原因 */
	const WAITING = '等候其他訂閱停用同一個網站';

	/** @var string 有人手動啟用或停用，停用到此為止 */
	const MANUAL = '已手動啟用或停用';

	/**
	 * 註冊確認結果與重試的 callback
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( SiteState::RETRY_HOOK, [ static::class, 'retry_callback' ] );
	}

	/**
	 * 停用排程執行時，停用訂閱的網站
	 *
	 * @param \WC_Subscription   $subscription 訂閱
	 * @param array<int, string> $site_ids     網站 id
	 * @return void
	 */
	public static function disable_all( \WC_Subscription $subscription, array $site_ids ): void {
		$subscription_id = $subscription->get_id();

		// 先替每個網站排好接手的時間：停到一半程序中斷時，後面的網站才不會漏掉
		$delay = 0;
		foreach ( $site_ids as $site_id ) {
			if ( null === LinkedSites::get_host_type( $site_id ) ) {
				continue;
			}
			$delay += SiteHost::get_timeout( $site_id ) + SiteState::VERIFY_DELAY;
			$state  = SiteState::get( $subscription, $site_id ) ?? SiteState::NEW_STATE;
			if ( SiteState::STEP_PENDING === $state['step'] ) {
				SiteState::schedule( $subscription, $site_id, $state, $delay );
			}
		}

		foreach ( $site_ids as $site_id ) {
			self::disable( $subscription_id, $site_id );
		}
	}

	/**
	 * 確認結果與重試的 callback
	 *
	 * @param array{subscription_id: int, site_id: string} $args 排程的參數
	 * @return void
	 */
	public static function retry_callback( $args ): void {
		$site_id      = (string) $args['site_id'];
		$subscription = SiteState::reload( (int) $args['subscription_id'] );
		if ( ! $subscription ) {
			Plugin::logger( "重試停用網站：訂閱 #{$args['subscription_id']} 不存在", 'error', $args );
			return;
		}

		$state = SiteState::get( $subscription, $site_id );
		switch ( $state['step'] ?? '' ) {
			case SiteState::STEP_PENDING:
				self::disable( $subscription->get_id(), $site_id );
				return;
			case SiteState::STEP_STARTING:
				SiteStarter::resume( $subscription, $site_id, $state );
				return;
			case SiteState::STEP_VERIFYING:
			case SiteState::STEP_RETRYING:
				break;
			default:
				return;
		}

		$blocked_reason = self::get_blocked_reason( $subscription, $site_id );
		if ( null !== $blocked_reason ) {
			self::release( $subscription, $site_id, $state, $blocked_reason );
			return;
		}

		if ( SiteState::STEP_VERIFYING === $state['step'] ) {
			self::verify( $subscription, $site_id, $state );
			return;
		}
		$state = self::check_before_retry( $subscription, $site_id, $state );
		if ( $state ) {
			self::send( $subscription, $site_id, $state );
		}
	}

	/**
	 * 訂閱進入新的一輪結束時，清除這筆訂閱的紀錄與重試
	 *
	 * 上一輪停用的網站還沒成功打開時，留著「是本站停的」這件事，下次恢復才能打開。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return void
	 */
	public static function cancel( \WC_Subscription $subscription ): void {
		$subscription = SiteState::reload( $subscription->get_id() ) ?? $subscription;
		foreach ( SiteState::get_site_ids( $subscription ) as $site_id ) {
			if ( empty( SiteState::get( $subscription, $site_id )['is_ours'] ) ) {
				SiteState::clear( $subscription, $site_id );
				continue;
			}
			SiteState::save(
				$subscription,
				$site_id,
				[
					...SiteState::NEW_STATE,
					'is_ours' => true,
				]
			);
		}
	}

	/**
	 * 有人從本站手動啟用或停用網站：以人的決定為準，不再自動停用，恢復時也不自動打開
	 *
	 * @param string $site_id 網站 id
	 * @return array<int, State|null> 被改動的訂閱 id => 原本的進度，啟用失敗時交給 on_manual_start_failed() 還原
	 */
	public static function on_manual_toggle( string $site_id ): array {
		$previous = self::forget_stop( $site_id );
		foreach ( $previous as $subscription_id => $state ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( $subscription && $state && SiteState::STEP_DONE !== $state['step'] && LiveBinding::is_ended( $subscription ) ) {
				SiteState::note( $subscription, "網站已手動啟用或停用，不再自動停用：{$site_id}" );
			}
		}
		return $previous;
	}

	/**
	 * 手動啟用失敗：留下備註，並恢復手動操作之前的自動處理
	 *
	 * 訂閱已結束、而且沒有收到明確回應時不恢復：網站可能已經打開，重試會把它停掉。
	 *
	 * @param string                 $site_id     網站 id
	 * @param array<int, State|null> $previous    on_manual_toggle() 回傳的原進度
	 * @param string                 $reason      失敗原因
	 * @param bool                   $is_rejected 主機端明確拒絕，網站沒有被啟用
	 * @return void
	 */
	public static function on_manual_start_failed( string $site_id, array $previous, string $reason, bool $is_rejected ): void {
		$bound_ids = LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [];
		foreach ( array_unique( [ ...$bound_ids, ...array_keys( $previous ) ] ) as $subscription_id ) {
			$subscription = SiteState::reload( $subscription_id );
			if ( ! $subscription ) {
				continue;
			}

			$note     = '手動啟用網站失敗，' . SiteState::label( $site_id ) . '（' . ( $reason ?: '沒有收到明確回應' ) . '）';
			$is_ended = LiveBinding::is_ended( $subscription );
			$current  = SiteState::get( $subscription, $site_id );
			// 手動操作之後又有新的進度，就以新的為準
			$is_untouched = $is_ended ? $current && SiteState::STEP_DONE === $current['step'] && ! $current['is_ours'] : ! $current;
			if ( array_key_exists( $subscription_id, $previous ) && $is_untouched && ( $is_rejected || ! $is_ended ) ) {
				$state = $previous[ $subscription_id ];
				if ( ! $state ) {
					SiteState::clear( $subscription, $site_id );
				} elseif ( $state['next_at'] ) {
					SiteState::schedule( $subscription, $site_id, $state, max( 60, $state['next_at'] - time() ) );
					$note .= '，已恢復自動重試';
				} else {
					SiteState::save( $subscription, $site_id, $state );
				}
			}
			SiteState::note( $subscription, $note, 'error' );
		}
	}

	/**
	 * 網站已經打開，或改由人決定：清除「是本站停的」紀錄，之後不再因為這次停用而自動打開或停用
	 *
	 * 已結束的訂閱要留下「處理過」，否則更新前的停用備註會讓它恢復時又打開一次。
	 *
	 * @param string   $site_id   網站 id
	 * @param int|null $opened_by 因哪一筆訂閱恢復而打開；null 代表有人手動操作
	 * @return array<int, State|null> 被改動的訂閱 id => 原本的進度
	 */
	public static function forget_stop( string $site_id, ?int $opened_by = null ): array {
		$previous = [];
		foreach ( self::find_related_ids( $site_id, $opened_by ) as $subscription_id ) {
			$subscription = $subscription_id === $opened_by ? null : SiteState::reload( $subscription_id );
			if ( ! $subscription ) {
				continue;
			}

			$state = SiteState::get( $subscription, $site_id );
			if ( null !== $opened_by && SiteState::STEP_VERIFYING === ( $state['step'] ?? '' ) ) {
				// 這筆的停用還沒有結果，網站可能等一下才停下來：留給它確認結果後再打開
				continue;
			}
			if ( ! LiveBinding::is_ended( $subscription ) ) {
				if ( $state ) {
					SiteState::clear( $subscription, $site_id );
					$previous[ $subscription_id ] = $state;
				}
				continue;
			}
			$is_stopped = $state
			? SiteState::STEP_DONE !== $state['step'] || $state['is_ours']
			: SiteStarter::was_stopped_by_old_version( $subscription, $site_id );
			if ( $is_stopped ) {
				self::mark_done( $subscription, $site_id, false, null === $opened_by ? self::MANUAL : '' );
				$previous[ $subscription_id ] = $state;
			}
		}
		return $previous;
	}

	/**
	 * 停用一個網站
	 *
	 * @param int    $subscription_id 訂閱 id
	 * @param string $site_id         網站 id
	 * @return void
	 */
	private static function disable( int $subscription_id, string $site_id ): void {
		$subscription = SiteState::reload( $subscription_id );
		if ( ! $subscription ) {
			Plugin::logger( "停用網站：讀不到訂閱 #{$subscription_id}", 'error', [ 'site_id' => $site_id ] );
			return;
		}
		if ( null === LinkedSites::get_host_type( $site_id ) ) {
			SiteState::note( $subscription, "未停用網站：{$site_id}（網站編號的格式不正確，無法判斷在哪個主機），請手動處理", 'error' );
			return;
		}

		$state = SiteState::get( $subscription, $site_id ) ?? SiteState::NEW_STATE;
		if ( SiteState::STEP_PENDING !== $state['step'] ) {
			$text = SiteState::STEP_DONE === $state['step'] ? '這次訂閱結束後已停用過，不再自動停用' : '已在處理';
			SiteState::note( $subscription, "未停用網站：{$site_id}（{$text}）" );
			return;
		}

		$blocked_reason = self::get_blocked_reason( $subscription, $site_id );
		if ( null !== $blocked_reason ) {
			self::release( $subscription, $site_id, $state, $blocked_reason );
			return;
		}
		if ( self::wait_for_others( $subscription, $site_id, $state ) ) {
			return;
		}

		// 送出前先看網站是不是開著：本來就停著的不是這次停的，恢復時不可自動打開
		$site = SiteHost::find( $subscription, $site_id );
		if ( 'stopped' === ( $site['status'] ?? '' ) ) {
			self::finish( $subscription, $site_id, "網站已是停用狀態，{$site_id}", $state['is_ours'] );
			return;
		}

		// 上一輪停用的網站還沒確定打開：只有看到它開著，才能說不是本站停的
		$is_settled = $site && '' === $site['action'] && in_array( $site['status'], [ 'running', 'error' ], true );
		if ( $state['is_ours'] && ! $is_settled && $state['failures'] < self::MAX_WAITS ) {
			SiteState::schedule(
				$subscription,
				$site_id,
				[
					...$state,
					'failures' => $state['failures'] + 1,
				],
				SiteState::VERIFY_DELAY
			);
			return;
		}
		$is_running = $is_settled && 'running' === $site['status'];
		self::send(
			$subscription,
			$site_id,
			[
				...$state,
				'failures' => 0,
				'was_open' => 'running' === ( $site['status'] ?? '' ),
				'is_ours'  => $state['is_ours'] && ! $is_running,
			]
		);
	}

	/**
	 * 不可停用的原因
	 *
	 * @param \WC_Subscription $subscription 剛讀取的訂閱
	 * @param string           $site_id      網站 id
	 * @return string|null 可以停用時為 null
	 */
	private static function get_blocked_reason( \WC_Subscription $subscription, string $site_id ): ?string {
		if ( ! LiveBinding::is_ended( $subscription ) ) {
			return '訂閱目前是' . \wcs_get_subscription_status_name( $subscription->get_status() );
		}
		if ( ! SiteState::is_managed_by( $subscription, $site_id ) ) {
			return '網站已不綁在此訂閱';
		}
		$other_ids = [
			...LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [],
			...LiveBinding::find_sibling_ids( $subscription ) ?? [],
		];
		foreach ( array_diff( $other_ids, [ $subscription->get_id() ] ) as $other_id ) {
			SiteState::clear_cache( $other_id );
		}
		return SiteOwnership::get_keep_reason( $subscription, $site_id );
	}

	/**
	 * 不停用了：之前可能已經停下來的交給 SiteStarter 打開，其餘清除紀錄
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        這一次送出之前的進度
	 * @param string           $reason       原因
	 * @return void
	 */
	private static function release( \WC_Subscription $subscription, string $site_id, array $state, string $reason ): void {
		SiteState::clear( $subscription, $site_id );
		$text = SiteState::STEP_PENDING === $state['step'] ? '保留網站，未停用' : '取消停用網站的重試';
		SiteState::note( $subscription, "{$text}：{$site_id}（{$reason}）" );
		if ( $state['is_ours'] || SiteState::STEP_VERIFYING === $state['step'] ) {
			self::hand_over( $subscription, $site_id, $state );
		}
	}

	/**
	 * 網站可能已經停下來，但它的訂閱或綁著它的其他訂閱仍有效：交給 SiteStarter 打開
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function hand_over( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$live_ids = [ $subscription->get_id() ];
		if ( LiveBinding::is_ended( $subscription ) ) {
			$live_ids = LiveBinding::find_others( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id, $subscription->get_id() );
			if ( ! $live_ids && null !== SiteOwnership::get_keep_reason( $subscription, $site_id ) ) {
				// 舊資料裡沒有綁定紀錄的另一筆，網站可能是它的
				$live_ids = LiveBinding::filter_live( array_diff( self::find_related_ids( $site_id, $subscription->get_id() ), [ $subscription->get_id() ] ) );
			}
		}
		$live = $live_ids ? SiteState::reload( reset( $live_ids ) ) : null;
		if ( $live ) {
			SiteStarter::resume( $live, $site_id, $state );
		}
	}

	/**
	 * 送出停用
	 *
	 * 先存進度並排好結果確認，再重新確認訂閱，最後才送出：
	 * 存進度之後才恢復的訂閱，恢復流程看得到這次停用；之前恢復的，這裡看得到。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function send( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$subscription_id = $subscription->get_id();
		$sending         = [
			...$state,
			'step'       => SiteState::STEP_VERIFYING,
			'reason'     => '',
			'request_id' => '',
			'sent_at'    => time(),
			'seen_at'    => time(),
		];
		SiteState::schedule( $subscription, $site_id, $sending, SiteHost::get_timeout( $site_id ) + SiteState::VERIFY_DELAY );

		$subscription = SiteState::reload( $subscription_id );
		if ( ! $subscription ) {
			Plugin::logger( "停用網站：讀不到訂閱 #{$subscription_id}，未送出", 'error', [ 'site_id' => $site_id ] );
			return;
		}
		$blocked_reason = self::get_blocked_reason( $subscription, $site_id );
		if ( null !== $blocked_reason ) {
			self::release( $subscription, $site_id, $state, $blocked_reason );
			return;
		}

		// 查狀態的期間另一筆可能也開始停用，再看一次能擋掉大部分的重複。
		// 兩個程序在同一秒開始時仍可能都送出：停用兩次沒有影響，但先後回來的結果不可互相蓋掉（見下方與 finish()）
		if ( self::wait_for_others( $subscription, $site_id, $state, $sending['sent_at'] ) ) {
			return;
		}

		$label  = "訂閱ID: {$subscription_id}，上層訂單號碼: {$subscription->get_parent_id()}，" . SiteState::label( $site_id );
		$result = SiteHost::stop( $subscription, $site_id, "停用網站，{$label}" );

		$subscription = SiteState::reload( $subscription_id );
		if ( ! $subscription ) {
			Plugin::logger( "停用網站：讀不到訂閱 #{$subscription_id}，稍後再確認結果", 'error', [ 'site_id' => $site_id ] );
			return;
		}

		$is_unknown = SiteHost::UNKNOWN === $result['outcome'];
		$sending    = [
			...$sending,
			'request_id' => $result['request_id'],
			'sent_at'    => $is_unknown ? $sending['sent_at'] : 0,
			'is_ours'    => $state['is_ours'] || in_array( $result['outcome'], [ SiteHost::DONE, SiteHost::ACCEPTED ], true ),
		];

		if ( ! LiveBinding::is_ended( $subscription ) ) {
			SiteState::note( $subscription, "停用網站期間訂閱已恢復，改為確認網站是否開著，{$label}" );
			SiteStarter::resume( $subscription, $site_id, $sending );
			return;
		}

		$current = SiteState::get( $subscription, $site_id );
		if ( SiteState::STEP_VERIFYING !== ( $current['step'] ?? '' ) ) {
			// 停用期間訂閱恢復後又再次結束，或有人手動操作：這一次的結果只用來記得是本站停的
			if ( ! $current && $sending['is_ours'] ) {
				SiteState::save(
					$subscription,
					$site_id,
					[
						...SiteState::NEW_STATE,
						'is_ours' => true,
					]
				);
			}
			// 同時停用的另一筆先看到網站停著，把這筆也記成「不是本站停的」：其實是這一次停的，要更正
			$is_stopped_here = $sending['is_ours'] || ( $is_unknown && $state['was_open'] );
			if ( $current && SiteState::STEP_DONE === $current['step'] && ! $current['is_ours'] && self::MANUAL !== $current['reason'] && $is_stopped_here ) {
				self::finish( $subscription, $site_id, "已停用網站，{$label}", true );
			}
			return;
		}

		switch ( $result['outcome'] ) {
			case SiteHost::DONE:
			case SiteHost::ALREADY:
				self::finish( $subscription, $site_id, "已停用網站，{$label}", $sending['is_ours'] );
				return;
			case SiteHost::ACCEPTED:
				SiteState::schedule( $subscription, $site_id, $sending, SiteState::VERIFY_DELAY );
				SiteState::note( $subscription, "已送出停用網站，稍後確認結果，{$label}" );
				return;
			case SiteHost::UNKNOWN:
				SiteState::schedule( $subscription, $site_id, $sending, SiteState::VERIFY_DELAY );
				SiteState::note( $subscription, "停用網站失敗，{$label}，" . SiteHost::get_hint( $site_id ) . '（沒有收到明確回應，稍後確認是否已停用）', 'error' );
				return;
		}
		$sending['seen_at'] = 0;
		self::fail( $subscription, $site_id, $sending, $result['reason'], "停用網站失敗，{$label}，" . SiteHost::get_hint( $site_id ) . "（{$result['reason']}）" );
	}

	/**
	 * 送出停用之後，向主機端確認結果
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function verify( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$site     = SiteHost::find( $subscription, $site_id );
		$is_fresh = self::is_fresh( $state );
		$label    = SiteState::label( $site_id );

		if ( null === $site ) {
			$is_fresh
			? SiteState::schedule(
				$subscription,
				$site_id,
				[
					...$state,
					'reason' => '查不到網站目前狀態',
				],
				SiteState::VERIFY_DELAY
			)
			: self::give_up( $subscription, $site_id, $state, '查不到網站目前狀態，無法確認是否已停用' );
			return;
		}

		if ( '' !== $site['action'] ) {
			// 沒收到回應的那一次沒有編號，剛送出就看到停用中即視為同一次
			$is_same = '' !== $state['request_id'] ? $state['request_id'] === $site['request_id'] : $is_fresh && 'STOP' === $site['action'];
			if ( $is_same ) {
				$state = [
					...$state,
					'reason'     => '主機端仍在處理',
					'request_id' => $site['request_id'],
					'sent_at'    => 0,
					'seen_at'    => time(),
					'is_ours'    => $state['is_ours'] || $state['was_open'],
				];
				SiteState::schedule( $subscription, $site_id, $state, SiteState::VERIFY_DELAY );
				return;
			}
			self::give_up( $subscription, $site_id, $state, '主機端正在執行其他操作，無法確認是否停用過' );
			return;
		}

		if ( 'stopped' === $site['status'] ) {
			self::finish( $subscription, $site_id, "已停用網站，主機端已確認，{$label}", $state['is_ours'] || ( $state['was_open'] && $is_fresh ) );
			return;
		}

		if ( '' === $site['error'] && '' !== $state['request_id'] ) {
			// 主機端收下的停用沒有留下錯誤，代表成功過，之後又被啟動
			self::finish( $subscription, $site_id, "網站停用後又被啟動，不再自動停用，{$label}", $state['is_ours'] && 'running' !== $site['status'], 'running' === $site['status'] );
			return;
		}

		if ( ! $is_fresh ) {
			self::give_up( $subscription, $site_id, $state, '太久沒有確認結果，無法判斷是否停用過' );
			return;
		}

		if ( SiteState::is_running( $site_id, $state ) ) {
			$state = [
				...$state,
				'reason'  => '停用可能還在進行',
				'seen_at' => time(),
			];
			SiteState::schedule( $subscription, $site_id, $state, SiteState::VERIFY_DELAY );
			return;
		}

		$reason = $site['error'] ?: '沒有停用成功';
		$state  = [
			...$state,
			'request_id' => '',
			'sent_at'    => 0,
			'seen_at'    => 0,
			'error'      => $site['error'],
			'is_ours'    => $state['is_ours'] && 'running' !== $site['status'],
		];
		self::fail( $subscription, $site_id, $state, $reason, "停用網站失敗，{$label}（{$reason}）" );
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
		$site = SiteHost::find( $subscription, $site_id );
		if ( null === $site ) {
			self::fail( $subscription, $site_id, $state, '查不到網站目前狀態', "停用網站的重試未送出：{$site_id}（查不到網站目前狀態）" );
			return null;
		}

		if ( 'stopped' === $site['status'] ) {
			// 上次明確失敗，之後才停下來：不是這次停的，只保留更早就確定的紀錄
			self::finish( $subscription, $site_id, '網站已是停用狀態，' . SiteState::label( $site_id ), $state['is_ours'] );
			return null;
		}

		if ( in_array( $site['action'], [ 'START', 'STOP' ], true ) || ( '' !== $state['error'] && $state['error'] !== $site['error'] ) ) {
			self::give_up( $subscription, $site_id, $state, '上次失敗之後網站有其他操作，無法判斷是否停用過' );
			return null;
		}

		return [
			...$state,
			'error'    => $site['error'],
			'was_open' => 'running' === $site['status'],
			'is_ours'  => $state['is_ours'] && 'running' !== $site['status'],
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
	 * 記錄失敗；還有次數就排下一次重試，間隔逐次拉長
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @param string           $reason       原因，會顯示在網站列表
	 * @param string           $note         訂單備註
	 * @return void
	 */
	private static function fail( \WC_Subscription $subscription, string $site_id, array $state, string $reason, string $note ): void {
		$delay = self::RETRY_DELAYS[ $state['failures'] ] ?? null;
		if ( null === $delay ) {
			self::give_up( $subscription, $site_id, $state, $reason, $note . '，已重試 ' . count( self::RETRY_DELAYS ) . ' 次' );
			return;
		}

		$state   = [
			...$state,
			'step'     => SiteState::STEP_RETRYING,
			'failures' => $state['failures'] + 1,
			'reason'   => $reason,
		];
		$next_at = SiteState::schedule( $subscription, $site_id, $state, $delay );
		SiteState::note( $subscription, $note . '，將於 ' . \wp_date( 'Y-m-d H:i', $next_at ) . " 自動重試（第 {$state['failures']} 次，共 " . count( self::RETRY_DELAYS ) . ' 次）', 'error' );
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
	public static function give_up( \WC_Subscription $subscription, string $site_id, array $state, string $reason, ?string $note = null ): void {
		SiteState::save(
			$subscription,
			$site_id,
			[
				...$state,
				'step'    => SiteState::STEP_FAILED,
				'reason'  => $reason,
				'next_at' => 0,
			]
		);
		SiteState::note( $subscription, ( $note ?? "停用網站：{$site_id}（{$reason}）" ) . '，不再自動重試，請手動處理', 'error' );

		// 等著這一筆的也到此為止，不再各自重來一輪
		foreach ( self::find_related_ids( $site_id, $subscription->get_id() ) as $other_id ) {
			$other       = $other_id === $subscription->get_id() ? null : SiteState::reload( $other_id );
			$other_state = $other ? SiteState::get( $other, $site_id ) : null;
			if ( $other && $other_state && self::WAITING === $other_state['reason'] && LiveBinding::is_ended( $other ) ) {
				SiteState::save(
					$other,
					$site_id,
					[
						...$other_state,
						'step'    => SiteState::STEP_FAILED,
						'reason'  => $reason,
						'next_at' => 0,
					]
				);
				SiteState::note( $other, "未停用網站：{$site_id}（訂閱 #{$subscription->get_id()} 停用失敗：{$reason}），不再自動重試，請手動處理", 'error' );
			}
		}
	}

	/**
	 * 另一筆已結束的訂閱正在停用或重試同一個網站時，這一筆先不送，等它的結果
	 *
	 * 只看進行中的進度：停用過或放棄過的可能是很久以前的另一輪，不能因此不停。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        這一次送出之前的進度
	 * @param int|null         $sent_at      這一筆已存下的送出時間，用來和同時開始的另一筆比先後；還沒存時為 null
	 * @return bool 要等候時為 true，已排好下次再看的時間
	 */
	private static function wait_for_others( \WC_Subscription $subscription, string $site_id, array $state, ?int $sent_at = null ): bool {
		$subscription_id = $subscription->get_id();
		foreach ( self::find_related_ids( $site_id, $subscription_id ) as $other_id ) {
			$other       = $other_id === $subscription_id ? null : SiteState::reload( $other_id );
			$other_state = $other ? SiteState::get( $other, $site_id ) : null;
			if ( ! $other || ! $other_state || ! LiveBinding::is_ended( $other ) || ! in_array( $other_state['step'], [ SiteState::STEP_VERIFYING, SiteState::STEP_RETRYING ], true ) ) {
				continue;
			}
			// 過了一天都沒有執行，代表它的排程不見了，不再等
			if ( $other_state['next_at'] < time() - DAY_IN_SECONDS ) {
				continue;
			}
			if ( null !== $sent_at && [ $other_state['sent_at'], $other_id ] > [ $sent_at, $subscription_id ] ) {
				continue;
			}

			SiteState::schedule(
				$subscription,
				$site_id,
				[
					...$state,
					'step'     => SiteState::STEP_PENDING,
					'failures' => 0,
					'reason'   => self::WAITING,
				],
				max( 0, $other_state['next_at'] - time() ) + SiteState::VERIFY_DELAY
			);
			if ( self::WAITING !== $state['reason'] ) {
				SiteState::note( $subscription, "訂閱 #{$other_id} 正在停用同一個網站，不重複送出，等它的結果：{$site_id}" );
			}
			return true;
		}
		return false;
	}

	/**
	 * 停用這個網站時要一起看的訂閱：綁著它的，加上同一張訂單裡沒有綁定紀錄、但開站紀錄有它的
	 *
	 * 舊版把整張訂單的網站都綁在第一筆訂閱，其他筆沒有綁定，會改從開站紀錄找到同一個網站。
	 *
	 * @param string   $site_id         網站 id
	 * @param int|null $subscription_id 從哪一筆訂閱找同一張訂單的其他筆
	 * @return array<int, int> 訂閱 id，可能包含 $subscription_id 自己
	 */
	private static function find_related_ids( string $site_id, ?int $subscription_id = null ): array {
		$related_ids = LiveBinding::find_bound( SiteSync::LINKED_SITE_IDS_META_KEY, $site_id ) ?? [];
		$sibling_ids = [];
		foreach ( array_unique( array_filter( [ ...$related_ids, $subscription_id ] ) ) as $id ) {
			$subscription = \wcs_get_subscription( $id );
			if ( $subscription instanceof \WC_Subscription ) {
				$sibling_ids = [ ...$sibling_ids, $id, ...LiveBinding::find_sibling_ids( $subscription ) ?? [] ];
			}
		}

		foreach ( array_diff( array_unique( $sibling_ids ), $related_ids ) as $id ) {
			$subscription = \wcs_get_subscription( $id );
			$parent_order = $subscription ? $subscription->get_parent() : null;
			if ( ! $subscription || ! $parent_order instanceof \WC_Order || array_filter( ShopSubscription::get_linked_site_ids( $id ) ) || ! SiteState::is_managed_by( $subscription, $site_id ) ) {
				continue;
			}
			if ( in_array( $site_id, array_map( [ SiteOwnership::class, 'get_recorded_site_id' ], SiteOwnership::get_line_items( $parent_order ) ), true ) ) {
				$related_ids[] = $id;
			}
		}
		return $related_ids;
	}

	/**
	 * 這一輪的停用到此為止；綁著同一個網站的其他訂閱也一併處理
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param string           $note         訂單備註
	 * @param bool             $is_ours      網站確定是這次停用的
	 * @param bool             $is_open      確定網站現在開著
	 * @return void
	 */
	private static function finish( \WC_Subscription $subscription, string $site_id, string $note, bool $is_ours, bool $is_open = false ): void {
		$is_ours = SiteState::with_lock( $site_id, static fn(): bool => self::record_result( $subscription, $site_id, $is_ours, $is_open ) );
		SiteState::note( $subscription, $note );

		if ( $is_ours ) {
			// 停用期間，綁著同一個網站的另一筆訂閱恢復了
			self::hand_over(
				$subscription,
				$site_id,
				[
					...SiteState::NEW_STATE,
					'is_ours' => true,
				]
			);
		}
	}

	/**
	 * 把停用結果存到這筆與同樣管著這個網站的其他已結束訂閱，輪到它們的停用排程時不會再停一次
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param bool             $is_ours      網站確定是這次停用的
	 * @param bool             $is_open      確定網站現在開著
	 * @return bool 網站確定是因為其中一筆結束而停用的
	 */
	private static function record_result( \WC_Subscription $subscription, string $site_id, bool $is_ours, bool $is_open ): bool {
		$others = [];
		foreach ( self::find_related_ids( $site_id, $subscription->get_id() ) as $other_id ) {
			$other = $other_id === $subscription->get_id() ? null : SiteState::reload( $other_id );
			if ( $other && LiveBinding::is_ended( $other ) ) {
				$others[] = [ $other, SiteState::get( $other, $site_id ) ];
			}
		}
		// 網站還停著：另一筆停用它的紀錄仍然成立，全部沿用，否則恢復時不會打開
		foreach ( $others as [ , $state ] ) {
			$is_ours = $is_ours || ( ! $is_open && ! empty( $state['is_ours'] ) );
		}

		self::mark_done( $subscription, $site_id, $is_ours );
		foreach ( $others as [ $other, $state ] ) {
			// 另一筆已送出、還沒有結果：網站可能就是它停的，留給它自己確認
			if ( $is_ours || $is_open || SiteState::STEP_VERIFYING !== ( $state['step'] ?? '' ) ) {
				self::mark_done( $other, $site_id, $is_ours );
			}
		}
		return $is_ours;
	}

	/**
	 * 記錄這次訂閱結束後不再自動停用這個網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param bool             $is_ours      網站確定是這次停用的
	 * @param string           $reason       有人手動操作時為 MANUAL
	 * @return void
	 */
	private static function mark_done( \WC_Subscription $subscription, string $site_id, bool $is_ours, string $reason = '' ): void {
		SiteState::save(
			$subscription,
			$site_id,
			[
				...SiteState::NEW_STATE,
				'step'    => SiteState::STEP_DONE,
				'reason'  => $reason,
				'is_ours' => $is_ours,
			]
		);
	}
}
