<?php

declare(strict_types=1);

namespace J7\PowerPartner\Domains\Site\Services;

use J7\PowerPartner\Domains\Billing\Core\DailyBillingCron;
use J7\PowerPartner\Domains\Subscription\Utils\Base;
use J7\PowerPartner\Domains\Subscription\Utils\LiveBinding;
use J7\PowerPartner\Plugin;

/**
 * 補排遺失的確認與重試（issue #62）
 *
 * 外掛停用、更新或退版期間到期的排程找不到 callback，會被 ActionScheduler 標為失敗，之後沒有人再處理。
 * 每日、外掛啟用、版本變更時檢查一次「進度還沒完成、卻沒有排程」的網站，重新排進去。
 *
 * 這裡只讀本站資料與排程，不連主機端；要不要停用或打開，仍由原本的 callback 重新確認後決定。
 * 先補訂閱仍有效的，那是付費中的客戶：等待打開的，以及停用還沒做完、外掛停用期間訂閱就恢復的。
 * 後者照原本的進度補排，callback 看到訂閱已有效會交給 SiteStarter，只打開確定因訂閱結束而停的。
 *
 * @phpstan-import-type State from SiteState
 */
abstract class SiteRecovery {

	/** @var string 檢查的 hook，參數 {is_stopping, after_id} */
	const HOOK = 'power_partner/3.7.0/site/recover_retries';

	/** @var int 每批最多檢查幾筆進度 */
	const BATCH_SIZE = 50;

	/** @var int 補排的項目彼此間隔幾秒，避免同時對主機端送出大量請求 */
	const SPACING = 30;

	/** @var string 停用還沒做完、訂閱就恢復的補排原因 */
	const RESTORED = '停用途中訂閱已恢復';

	/**
	 * 註冊檢查的 callback，並掛在既有的每日排程上
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( self::HOOK, [ static::class, 'run' ], 10, 2 );
		// 優先於計費推送：只排一個檢查，推送失敗不影響這裡
		\add_action( DailyBillingCron::CRON_HOOK, [ static::class, 'schedule' ], 5, 0 );
	}

	/**
	 * 排一次檢查；已經排了就不重複
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( \function_exists( 'as_has_scheduled_action' ) && ! \as_has_scheduled_action( self::HOOK ) ) {
			\as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK, [ false, 0 ] );
		}
	}

	/**
	 * 檢查一批；訂閱仍有效的全部看完，才看已結束的
	 *
	 * @param bool $is_stopping 是否已經在看已結束的（等待停用）
	 * @param int  $after_id    上一批最後一筆 meta 的 id
	 * @return void
	 */
	public static function run( $is_stopping = false, $after_id = 0 ): void {
		$is_stopping = (bool) $is_stopping;
		$rows        = self::find( $is_stopping, (int) $after_id );
		$delay       = MINUTE_IN_SECONDS;
		foreach ( $rows as $row ) {
			if ( self::recover( (int) $row->subscription_id, substr( $row->meta_key, strlen( SiteState::META_PREFIX ) ), $is_stopping, $delay ) ) {
				$delay += self::SPACING;
			}
		}

		if ( count( $rows ) >= self::BATCH_SIZE ) {
			// 每批都從上一批的最後一筆往後找，一定會結束
			\as_schedule_single_action( time() + $delay, self::HOOK, [ $is_stopping, (int) end( $rows )->id ] );
		} elseif ( ! $is_stopping ) {
			\as_schedule_single_action( time() + $delay, self::HOOK, [ true, 0 ] );
		}
	}

	/**
	 * 補排一個網站
	 *
	 * @param int    $subscription_id 訂閱 id
	 * @param string $site_id         網站 id
	 * @param bool   $is_stopping     這一批是訂閱已結束、等待停用的，還是訂閱仍有效的
	 * @param int    $delay           最快幾秒後執行
	 * @return bool 是否補排了
	 */
	private static function recover( int $subscription_id, string $site_id, bool $is_stopping, int $delay ): bool {
		$subscription = SiteState::reload( $subscription_id );
		$state        = $subscription ? SiteState::get( $subscription, $site_id ) : null;
		if ( ! $subscription || ! $state || ! $state['next_at'] || ! in_array( $state['step'], self::get_steps( $is_stopping ), true ) ) {
			return false;
		}
		// 訂閱狀態在查詢後可能又變了；已改綁的都不補
		if ( LiveBinding::is_ended( $subscription ) !== $is_stopping || ! SiteState::is_managed_by( $subscription, $site_id ) ) {
			return false;
		}
		if ( SiteState::has_schedule( $subscription, $site_id ) ) {
			return false;
		}
		$is_restored = ! $is_stopping && SiteState::STEP_STARTING !== $state['step'];
		// 恢復之前取消的是停用，不代表不要打開；補排之後又被取消才是
		if ( ( ! $is_restored || self::RESTORED === $state['reason'] ) && SiteState::is_schedule_canceled( $subscription, $site_id, $state ) ) {
			self::respect_cancellation( $subscription, $site_id, $state, $is_stopping );
			return false;
		}
		if ( $is_restored ) {
			$state = [
				...$state,
				'failures' => 0,
				'reason'   => self::RESTORED,
				// 不必等到原定的停用重試時間
				'next_at'  => 0,
			];
		}

		$next_at = SiteState::schedule( $subscription, $site_id, $state, max( $delay, $state['next_at'] - time() ) );
		Plugin::logger(
			'補排遺失的網站' . ( $is_stopping ? '停用' : '啟用' ) . '確認',
			'warning',
			[
				'subscription_id' => $subscription_id,
				'site_id'         => $site_id,
				'next_at'         => $next_at,
			]
		);
		return true;
	}

	/**
	 * 有人在「已排程動作」取消了：以人的決定為準，結束自動處理，之後也不再補排
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $site_id      網站 id
	 * @param State            $state        目前進度
	 * @param bool             $is_stopping  訂閱已結束、等待停用的
	 * @return void
	 */
	private static function respect_cancellation( \WC_Subscription $subscription, string $site_id, array $state, bool $is_stopping ): void {
		$reason = '排程已被手動取消';
		if ( $is_stopping ) {
			SiteDisabler::give_up( $subscription, $site_id, $state, $reason );
			return;
		}
		SiteState::save(
			$subscription,
			$site_id,
			[
				...$state,
				'step'    => SiteState::STEP_START_FAILED,
				'reason'  => $reason,
				'next_at' => 0,
			]
		);
		SiteState::note( $subscription, '重新啟用網站失敗，' . SiteState::label( $site_id ) . "（{$reason}），不再自動重試，請手動啟用", 'error' );
	}

	/**
	 * 還沒完成的進度，依 meta id 由小到大
	 *
	 * 只掃本功能的 meta，meta_key 有索引；已完成、已放棄、不需要排程的不會列出。
	 *
	 * @param bool $is_stopping 訂閱已結束、等待停用的，還是訂閱仍有效的
	 * @param int  $after_id    從哪一筆 meta 之後開始
	 * @return array<int, object{id: string, subscription_id: string, meta_key: string}>
	 */
	private static function find( bool $is_stopping, int $after_id ): array {
		global $wpdb;

		[ $from, $id, $owner_id, $status ] = Base::is_hpos()
		? [ "{$wpdb->prefix}wc_orders_meta m INNER JOIN {$wpdb->prefix}wc_orders s ON s.id = m.order_id", 'm.id', 'm.order_id', 's.status' ]
		: [ "{$wpdb->postmeta} m INNER JOIN {$wpdb->posts} s ON s.ID = m.post_id", 'm.meta_id', 'm.post_id', 's.post_status' ];

		$patterns = array_map(
			static fn( string $step ): string => '%' . $wpdb->esc_like( '"step";' . serialize( $step ) ) . '%', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			self::get_steps( $is_stopping )
		);
		$operator = $is_stopping ? 'IN' : 'NOT IN';
		$sql      = "SELECT {$id} AS id, {$owner_id} AS subscription_id, meta_key FROM {$from}
			WHERE meta_key LIKE %s AND {$id} > %d AND {$status} {$operator} ( 'wc-cancelled', 'wc-expired', 'trash' ) AND meta_value NOT LIKE %s
			AND (" . implode( ' OR ', array_fill( 0, count( $patterns ), 'meta_value LIKE %s' ) ) . ")
			ORDER BY {$id} ASC LIMIT %d";
		/** @var array<int, object{id: string, subscription_id: string, meta_key: string}>|null $rows */
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare( $sql, $wpdb->esc_like( SiteState::META_PREFIX ) . '%', $after_id, '%' . $wpdb->esc_like( '"next_at";i:0;' ) . '%', ...[ ...$patterns, self::BATCH_SIZE ] ) // phpcs:ignore WordPress.DB
		);
		return $rows ?? [];
	}

	/**
	 * 需要有排程接手的進度
	 *
	 * @param bool $is_stopping 訂閱已結束、等待停用的，還是訂閱仍有效的
	 * @return array<int, string>
	 */
	private static function get_steps( bool $is_stopping ): array {
		$steps = [ SiteState::STEP_PENDING, SiteState::STEP_VERIFYING, SiteState::STEP_RETRYING ];
		return $is_stopping ? $steps : [ SiteState::STEP_STARTING, ...$steps ];
	}
}
