<?php
/**
 * 主機的時間能不能相信（v1.13.0）。遠端的到期刪除與資料庫的清理共用。
 *
 * 會刪東西的事都看「今天幾號」，主機時間快一年的那一次執行，就會把全部的備份當成過期。這裡不問外面的時間，
 * 只看自己前後幾次執行的日期接不接得上：連續三次都接得上才相信。時間錯過一次，代價只是刪除晚幾天。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSRemoteClock {

	/** 連續幾次接得上，才相信現在的時間。 */
	public const STEADY = 3;

	/** 前後兩次最多隔幾天算接得上：不是每天都有人來的網站，排程會隔好幾天才跑。 */
	private const GAP = 7;

	/** 紀錄的時間比現在晚這麼多（秒），就是時間往回調過。 */
	private const AHEAD = 3600;

	/** 2026-12-01（UTC），這個版本發布之前。主機沒電重置常會回到 1970、2000 或 2015 年。 */
	private const RELEASED = 1796083200;

	/**
	 * 記下這一次執行。
	 *
	 * @param mixed $last 上次的回傳值；沒有就是第一次。
	 * @return array{date:string,steady:int}
	 */
	public static function tick( $last, int $now ): array {
		$last   = is_array( $last ) ? $last : [];
		$date   = is_string( $last['date'] ?? null ) ? $last['date'] : '';
		$steady = max( 0, min( self::STEADY, (int) ( $last['steady'] ?? 0 ) ) );
		$today  = gmdate( 'Y-m-d', $now ); // 用 UTC：換網站時區時，日期不會跟著跳
		$gap    = 1 === preg_match( '/^\d{4}-\d\d-\d\d$/D', $date ) ? intdiv( strtotime( $today . ' UTC' ) - strtotime( $date . ' UTC' ), DAY_IN_SECONDS ) : -1;
		if ( $gap < 0 || $gap > self::GAP ) {
			$steady = 0;
		} elseif ( $gap > 0 ) {
			$steady = min( self::STEADY, $steady + 1 );
		}
		return [ 'date' => $today, 'steady' => $steady ];
	}

	/** 還要接得上幾次才相信；0＝可以相信。 @param mixed $clock tick() 的回傳值。 */
	public static function wait( $clock ): int {
		return self::STEADY - ( is_array( $clock ) ? max( 0, min( self::STEADY, (int) ( $clock['steady'] ?? 0 ) ) ) : 0 );
	}

	/** 紀錄的時間最晚到這裡算正常；比這更晚的，是時間跑掉的時候寫的。 */
	public static function soon( int $now ): int {
		return $now + self::AHEAD;
	}

	/** 比這個版本發布的日子還早，一定是錯的。 */
	public static function too_early( int $now ): bool {
		return $now < self::RELEASED;
	}

	/** 對方回應的時間（Date 標頭）跟主機差幾小時；差不到一小時、或看不懂，回 0。 */
	public static function hours_off( string $date, int $now ): int {
		$theirs = '' !== $date ? strtotime( $date ) : false;
		$off    = false !== $theirs ? abs( $now - $theirs ) : 0;
		return $off > self::AHEAD ? max( 1, (int) round( $off / HOUR_IN_SECONDS ) ) : 0;
	}
}
