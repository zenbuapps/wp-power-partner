<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;
use J7\PowerPartner\Product\DataTabs\LinkedSites;

/**
 * 訂閱恢復後，重新打開因訂閱結束而停用的網站，失敗時有限次重試（issue #62）
 *
 * 只打開確定是本站因這次訂閱結束而停用的網站。經銷商手動停用、點數不足、試用到期而停用的，
 * 或分不清楚的都不自動打開，只在訂單備註與網站列表提示。
 *
 * 停用可能還在主機端進行：這時舊架構的啟用會先回成功、之後才停下來，新架構則回 409。
 * 所以每次都先查網站狀態，確定停著才送出啟用，還不確定就稍後再查。
 *
 * @phpstan-import-type State from SiteState
 */
abstract class SiteStarter {

	/** @var array<int, int> 第 n 次沒有確定打開後隔幾秒再處理（5 分、5 分、10 分、30 分、2 小時、8 小時、1 天），用完就停止 */
	const RETRY_DELAYS = [ 300, 300, 600, 1800, 7200, 28800, 86400 ];

	/**
	 * 訂閱恢復時，處理這筆訂閱的一個網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return void
	 */
	public static function restart( \WC_Subscription $subscription, string $site_id ): void {
		$subscription = SiteState::reload( $subscription->get_id() );
		if ( ! $subscription ) {
			return;
		}
		if ( null === LinkedSites::get_host_type( $site_id ) ) {
			SiteState::note( $subscription, "未重新啟用網站：{$site_id}（網站編號的格式不正確，無法判斷在哪個主機），請手動處理", 'error' );
			return;
		}
		$state = SiteState::get( $subscription, $site_id ) ?? SiteState::NEW_STATE;
		self::resume(
			$subscription,
			$site_id,
			[
				...$state,
				'failures' => 0,
			]
		);
	}

	/**
	 * 查網站目前狀態，停著而且是本站停的才打開
	 *
	 * @param \WC_Subscription $subscription 剛讀取的訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	public static function resume( \WC_Subscription $subscription, string $site_id, array $state ): void {
		if ( ! self::is_startable( $subscription, $site_id ) ) {
			self::hold( $subscription, $site_id, $state );
			return;
		}

		$site  = SiteHost::find( $subscription, $site_id );
		$label = SiteState::label( $site_id );
		// 本站停的、或停用已送出還沒有結果時，才需要繼續追蹤
		$is_tracked = $state['is_ours'] || in_array( $state['step'], [ SiteState::STEP_VERIFYING, SiteState::STEP_STARTING ], true );

		if ( null === $site ) {
			$is_tracked
			? self::retry( $subscription, $site_id, $state, '查不到網站目前狀態' )
			: self::leave( $subscription, $site_id, "{$label}，查不到網站目前狀態" );
			return;
		}

		if ( $is_tracked && ( '' !== $site['action'] || 'updating' === $site['status'] ) ) {
			// 看到自己送出的停用正在執行，就確定是本站停的
			$is_our_stop = 'STOP' === $site['action'] && ( $state['was_open'] || ( '' !== $state['request_id'] && $state['request_id'] === $site['request_id'] ) );
			self::retry(
				$subscription,
				$site_id,
				[
					...$state,
					'is_ours' => $state['is_ours'] || $is_our_stop,
				],
				'主機端正在處理其他操作'
			);
			return;
		}

		if ( ! in_array( $site['status'], [ 'stopped', 'error' ], true ) ) {
			if ( SiteState::is_running( $site_id, $state ) ) {
				self::retry( $subscription, $site_id, $state, '停用可能還在進行' );
				return;
			}
			SiteState::clear( $subscription, $site_id );
			if ( SiteState::STEP_STARTING === $state['step'] && $state['is_ours'] ) {
				SiteState::note( $subscription, "已重新啟用網站，{$label}" );
			}
			return;
		}

		$is_ours = $state['is_ours'] || ( $state['was_open'] && $state['sent_at'] && time() - $state['sent_at'] <= SiteDisabler::CONFIRM_WINDOW );
		if ( ! $is_ours || $site['suspended'] ) {
			$reason = $site['suspended'] ? '主機端因試用到期未付款而停用' : '不是因這次訂閱結束而停用，或無法確認停用的原因';
			self::leave( $subscription, $site_id, 'stopped' === $site['status'] ? "{$label}，{$reason}" : "{$label}，網站狀態異常，無法確認是否開著" );
			return;
		}

		self::send(
			$subscription,
			$site_id,
			[
				...$state,
				'is_ours' => true,
			]
		);
	}

	/**
	 * 更新前的版本停用網站時沒有留下進度，改看訂單備註：最近一次排程停用之後，是否停用過這個網站
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @return bool
	 */
	public static function was_stopped_by_old_version( \WC_Subscription $subscription, string $site_id ): bool {
		$notes = array_column( \wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ), 'content', 'id' );
		krsort( $notes );
		foreach ( $notes as $content ) {
			if ( str_starts_with( $content, '已排程停用網站' ) || str_starts_with( $content, '已重新啟用網站' ) || str_starts_with( $content, '網站已手動' ) ) {
				return false;
			}
			if ( preg_match( '/^已停用網站，.*(網站ID|websiteId): ' . preg_quote( $site_id, '/' ) . '$/D', trim( $content ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 訂閱離開已取消或已過期時，替更新前就停用的網站補上紀錄，恢復後才會打開
	 *
	 * WCS 的恢復路徑可能是 cancelled → pending-cancel → active，等到 active 才看備註會分不出是哪一輪。
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @return void
	 */
	public static function adopt_old_stops( \WC_Subscription $subscription ): void {
		foreach ( DisableSiteScheduler::get_sites( $subscription ) as $site_id ) {
			if ( ! SiteState::get( $subscription, $site_id ) && self::was_stopped_by_old_version( $subscription, $site_id ) ) {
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
	}

	/**
	 * 送出啟用；先存進度並排好結果確認，再重新確認訂閱，最後才送出
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function send( \WC_Subscription $subscription, string $site_id, array $state ): void {
		$subscription_id = $subscription->get_id();
		$state           = [
			...$state,
			'step'       => SiteState::STEP_STARTING,
			'reason'     => '',
			'request_id' => '',
			'sent_at'    => 0,
		];
		SiteState::schedule( $subscription, $site_id, $state, SiteHost::get_timeout( $site_id ) + SiteState::VERIFY_DELAY );

		$subscription = SiteState::reload( $subscription_id );
		if ( ! $subscription || ! self::is_startable( $subscription, $site_id ) ) {
			if ( $subscription ) {
				self::hold( $subscription, $site_id, $state );
			}
			return;
		}

		$result       = SiteHost::start( $subscription, $site_id );
		$subscription = SiteState::reload( $subscription_id );
		if ( ! $subscription || SiteState::STEP_STARTING !== ( SiteState::get( $subscription, $site_id )['step'] ?? '' ) ) {
			// 啟用期間有人手動操作，或訂閱又結束了：以後來的為準
			return;
		}

		$label = SiteState::label( $site_id );
		switch ( $result['outcome'] ) {
			case SiteHost::DONE:
			case SiteHost::ALREADY:
				SiteState::clear( $subscription, $site_id );
				SiteState::note( $subscription, "已重新啟用網站，{$label}" );
				return;
			case SiteHost::ACCEPTED:
				self::retry(
					$subscription,
					$site_id,
					[
						...$state,
						'request_id' => $result['request_id'],
					],
					'已送出啟用，等待主機端完成'
				);
				return;
		}
		self::retry( $subscription, $site_id, $state, $result['reason'], "重新啟用網站失敗，{$label}，" . SiteHost::get_hint( $site_id ) . "（{$result['reason']}）" );
	}

	/**
	 * 稍後再確認一次；次數用完就留下提示給人處理
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @param string           $reason       原因，會顯示在網站列表
	 * @param string|null      $note         訂單備註，只在請求失敗時留
	 * @return void
	 */
	private static function retry( \WC_Subscription $subscription, string $site_id, array $state, string $reason, ?string $note = null ): void {
		$delay = self::RETRY_DELAYS[ $state['failures'] ] ?? null;
		$state = [
			...$state,
			'step'     => SiteState::STEP_STARTING,
			'failures' => $state['failures'] + 1,
			'reason'   => $reason,
			'next_at'  => 0,
		];

		if ( null === $delay ) {
			$state['step'] = SiteState::STEP_START_FAILED;
			SiteState::save( $subscription, $site_id, $state );
			SiteState::note( $subscription, ( $note ?? '重新啟用網站失敗，' . SiteState::label( $site_id ) . "（{$reason}）" ) . '，不再自動重試，請手動啟用', 'error' );
			return;
		}

		$next_at = SiteState::schedule( $subscription, $site_id, $state, $delay );
		if ( $note ) {
			SiteState::note( $subscription, $note . '，將於 ' . \wp_date( 'Y-m-d H:i', $next_at ) . ' 再次確認並重試', 'error' );
		}
	}

	/**
	 * 分不清是不是本站停的：不自動打開，只留提示
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param string           $text         網站與原因
	 * @return void
	 */
	private static function leave( \WC_Subscription $subscription, string $site_id, string $text ): void {
		SiteState::clear( $subscription, $site_id );
		SiteState::note( $subscription, "未自動重新啟用網站，{$text}。如果網站沒有打開，請手動啟用" );
	}

	/**
	 * 訂閱又結束了，或網站已不歸它管：不打開；仍歸它管的，留著「是本站停的」供下次恢復使用
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @return void
	 */
	private static function hold( \WC_Subscription $subscription, string $site_id, array $state ): void {
		if ( $state['is_ours'] && SiteState::is_managed_by( $subscription, $site_id ) ) {
			SiteState::save(
				$subscription,
				$site_id,
				[
					...SiteState::NEW_STATE,
					'is_ours' => true,
				]
			);
		} else {
			SiteState::clear( $subscription, $site_id );
		}
		Plugin::logger( '未重新啟用網站：訂閱已結束，或網站已不綁在此訂閱', 'info', [ 'site' => "#{$subscription->get_id()} {$site_id}" ] );
	}

	/**
	 * 訂閱仍有效，而且網站仍歸它管
	 *
	 * @param \WC_Subscription $subscription 剛讀取的訂閱
	 * @param string           $site_id      網站 id
	 * @return bool
	 */
	private static function is_startable( \WC_Subscription $subscription, string $site_id ): bool {
		return ! LiveBinding::is_ended( $subscription ) && SiteState::is_managed_by( $subscription, $site_id );
	}
}
