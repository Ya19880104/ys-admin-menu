<?php
/**
 * 保留天數與清理（v1.13.0）。
 *
 * 每天一次：先刪超過保留天數的，再看總筆數有沒有超過上限。每批 2,000 列、最多 20 秒，沒清完 5 分鐘後接著做，不會一次鎖住整張表。
 * 開了遠端備份、還沒備份成功的那幾天先不刪；但超過 90 天的一律刪，備份一直失敗也不會無限累積。
 * 操作歷史關掉之後，留下來的紀錄照樣依保留天數清掉。
 * 主機的時間不能相信時（YSRemoteClock）不照日期清，只看總筆數：時間快一年的那一次，會把全部的紀錄當成過期。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

use YangSheep\AdminMenu\Remote\YSRemoteBackup;
use YangSheep\AdminMenu\Remote\YSRemoteClock;

defined( 'ABSPATH' ) || exit;

final class YSHistoryRetention {

	/** 每天清理的排程。 */
	public const CRON_HOOK = 'ys_admin_menu_history_cleanup';

	private const BATCH   = 2000;
	private const SECONDS = 20.0;

	/** 沒清完，多久之後再接著做（秒）。 */
	private const AGAIN = 300;

	/** 掛排程。 */
	public static function register(): void {
		add_action( self::CRON_HOOK, [ self::class, 'cron' ] );
		if ( is_admin() ) {
			add_action( 'admin_init', [ self::class, 'schedule' ] );
		}
	}

	/**
	 * 還沒排就排：網站時區的凌晨三點到五點，各站依網址錯開，同一台主機上的站不會一起清。
	 * 排到兩天以後的是主機時間跑掉時排的，拿掉重排。
	 * 操作歷史關著、但資料表還在的也要排：停用外掛時排程會拿掉，重新啟用之後留著的紀錄還是要照天數清。
	 */
	public static function schedule(): void {
		$next = (int) wp_next_scheduled( self::CRON_HOOK );
		if ( ( $next > 0 && $next <= time() + 2 * DAY_IN_SECONDS ) || ( ! YSHistorySettings::enabled() && ! YSHistorySchema::is_ready() ) ) {
			return;
		}
		if ( $next > 0 ) {
			self::unschedule();
		}
		$first = ( new \DateTimeImmutable( 'tomorrow 03:00', wp_timezone() ) )->getTimestamp() + abs( crc32( home_url() ) ) % ( 2 * HOUR_IN_SECONDS );
		wp_schedule_event( $first, 'daily', self::CRON_HOOK );
	}

	/** 停用外掛時拿掉排程。 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/** 排程進來的：記下今天的日期，再清。 */
	public static function cron(): void {
		$health = get_option( YSHistorySettings::OPTION_HEALTH, [] );
		$health = is_array( $health ) ? $health : [];
		$clock  = YSRemoteClock::tick( $health['clock'] ?? null, time() );
		if ( ( $health['clock'] ?? null ) !== $clock ) {
			update_option( YSHistorySettings::OPTION_HEALTH, [ 'clock' => $clock ] + $health, false );
		}
		self::clean( self::SECONDS, 0 === YSRemoteClock::wait( $clock ) );
	}

	/**
	 * 有人要現在就清（改短保留天數、命令列）：現在的時間能不能相信，看每天的清理記下的日期接不接得上，自己不記。
	 * 接不上就只看總筆數，過期的交給每天的清理。
	 *
	 * @param float $seconds 最多做幾秒。
	 * @return array{deleted:int,done:bool,later?:true} done＝false：還沒清完，已經排好 5 分鐘後接著做；later：有過期的，但是先不清。
	 */
	public static function run( float $seconds = self::SECONDS ): array {
		$health = get_option( YSHistorySettings::OPTION_HEALTH, [] );
		return self::clean( $seconds, 0 === YSRemoteClock::wait( YSRemoteClock::tick( is_array( $health ) ? $health['clock'] ?? null : null, time() ) ) );
	}

	/**
	 * @param bool $by_date 可不可以照日期清。
	 * @return array{deleted:int,done:bool,later?:true}
	 */
	private static function clean( float $seconds, bool $by_date ): array {
		if ( ! YSHistorySchema::is_ready() ) {
			return [ 'deleted' => 0, 'done' => true ];
		}
		YSHistorySettings::recheck();
		$limit = (int) ini_get( 'max_execution_time' );
		$stop  = microtime( true ) + ( $limit > 0 ? min( $seconds, $limit / 2 ) : $seconds );
		$now   = time();
		$hard  = $now - YSHistorySettings::RANGES['days'][2] * DAY_IN_SECONDS;
		$keep  = $now - YSHistorySettings::days() * DAY_IN_SECONDS;
		$guard = self::pending_since();
		$guard = null === $guard ? $now + 1 : max( $hard, $guard ); // 這個時間之後的還沒備份，先不刪

		[ $deleted, $done ] = $by_date ? self::delete( min( $keep, $guard ), PHP_INT_MAX, $stop ) : [ 0, true ];
		$later              = false;
		if ( $done ) {
			$total = YSHistoryStore::totals();
			$later = ! $by_date && $total['oldest'] > 0 && $total['oldest'] < min( $keep, $guard );
			$over  = $total['rows'] - YSHistorySettings::max_rows();
			if ( $over > 0 ) {
				[ $more, $done ] = self::delete( $guard, $over, $stop );
				$deleted        += $more;
			}
		}
		if ( ! $done ) {
			wp_schedule_single_event( time() + self::AGAIN, self::CRON_HOOK );
		}
		return [ 'deleted' => $deleted, 'done' => $done ] + ( $later ? [ 'later' => true ] : [] );
	}

	/** @return array{0:int,1:bool} 刪了幾列、是不是刪完了。 */
	private static function delete( int $before, int $limit, float $stop ): array {
		$deleted = 0;
		while ( $deleted < $limit ) {
			$batch = min( self::BATCH, $limit - $deleted );
			$gone  = YSHistoryStore::delete_before( $before, $batch );
			if ( $gone < 0 ) {
				return [ $deleted, false ];
			}
			$deleted += $gone;
			if ( $gone < $batch ) {
				break;
			}
			if ( microtime( true ) >= $stop ) {
				return [ $deleted, $deleted >= $limit ];
			}
		}
		return [ $deleted, true ];
	}

	/** 遠端備份那邊出錯時當成沒有要等的：清理不可以因為它停下來。 */
	private static function pending_since(): ?int {
		try {
			return YSRemoteBackup::pending_since();
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
