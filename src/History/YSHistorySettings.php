<?php
/**
 * 操作歷史的設定（v1.13.0）。預設開著；沒存過設定的站照預設值，不為了讀設定多查一次資料庫。
 *
 * 讀到不合法的值一律照預設或夾到範圍內。保留天數最多 90 天，這裡擋，不只擋畫面。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

use YangSheep\AdminMenu\Access\YSAccess;

defined( 'ABSPATH' ) || exit;

final class YSHistorySettings {

	/** 設定（一個陣列，自動載入：每個請求都要決定要不要掛 hook）。 */
	public const OPTION = 'ys_admin_menu_history';

	/** 內部：資料表版本（自動載入）。 */
	public const OPTION_DB_VERSION = 'ys_admin_menu_history_db_version';

	/** 內部：健康狀態（沒寫成功的筆數、建表失敗；不自動載入）。 */
	public const OPTION_HEALTH = 'ys_admin_menu_history_health';

	/** 數字設定：[ 預設, 最小, 最大 ]。 */
	public const RANGES = [
		'days'     => [ 30, 1, 90 ],
		'max_rows' => [ 500000, 10000, 5000000 ],
	];

	/** 這個請求讀過的設定，依網站編號（多站台會在同一個請求裡換站）。 @var array<int,array<string,mixed>> */
	private static array $cache = [];

	/** 設定不在自動載入裡、先當成沒存過的網站。 @var array<int,bool> */
	private static array $assumed = [];

	/**
	 * @return array{enabled:bool,off:string[],member_logins:bool,days:int,max_rows:int}
	 *         off：關掉的來源代碼（新的來源預設就是開的，所以存「關掉的」）。
	 */
	public static function defaults(): array {
		return [
			'enabled'       => true,
			'off'           => [],
			'member_logins' => false,
			'days'          => self::RANGES['days'][0],
			'max_rows'      => self::RANGES['max_rows'][0],
		];
	}

	/** @return array{enabled:bool,off:string[],member_logins:bool,days:int,max_rows:int} */
	public static function get(): array {
		$blog = is_multisite() ? get_current_blog_id() : 0;
		if ( ! isset( self::$cache[ $blog ] ) ) {
			self::$cache[ $blog ] = self::sanitize( self::stored() );
		}
		return self::$cache[ $blog ];
	}

	public static function enabled(): bool {
		return self::get()['enabled'];
	}

	public static function source_enabled( string $source ): bool {
		return ! in_array( $source, self::get()['off'], true );
	}

	/** 資料庫保留天數（1～90）。 */
	public static function days(): int {
		return self::get()['days'];
	}

	public static function max_rows(): int {
		return self::get()['max_rows'];
	}

	/** 一般會員的登入要不要記（預設不記）。 */
	public static function member_logins(): bool {
		return self::get()['member_logins'];
	}

	/**
	 * 清理。任何來源的值（資料庫、表單、WP-CLI）都經過這裡。
	 *
	 * @param mixed $raw
	 * @return array{enabled:bool,off:string[],member_logins:bool,days:int,max_rows:int}
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : [];
		$out = self::defaults();
		foreach ( [ 'enabled', 'member_logins' ] as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$out[ $key ] = (bool) $raw[ $key ];
			}
		}
		foreach ( self::RANGES as $key => $range ) {
			if ( isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ) {
				$out[ $key ] = max( $range[1], min( $range[2], (int) $raw[ $key ] ) );
			}
		}
		if ( isset( $raw['off'] ) && is_array( $raw['off'] ) ) {
			$off = [];
			foreach ( $raw['off'] as $source ) {
				if ( is_string( $source ) && 1 === preg_match( '/^[a-z0-9_-]{1,32}$/D', $source ) ) {
					$off[ $source ] = true;
				}
			}
			$out['off'] = array_slice( array_map( 'strval', array_keys( $off ) ), 0, 50 );
		}
		return $out;
	}

	/**
	 * 存檔（呼叫的人先驗權限與 nonce）。回傳存進去之後的值。
	 *
	 * @param array<string,mixed> $raw
	 * @return array{enabled:bool,off:string[],member_logins:bool,days:int,max_rows:int}
	 */
	public static function save( array $raw ): array {
		$clean = self::sanitize( $raw );
		update_option( self::OPTION, $clean, true );
		self::reset();
		return self::get();
	}

	/** 換站或測試時清掉這個請求記住的值。 */
	public static function reset(): void {
		self::$cache   = [];
		self::$assumed = [];
	}

	/**
	 * 要寫紀錄、要清理之前，確認前面讀到的設定是對的。
	 *
	 * 平常不為了讀設定多查資料庫（見 stored()）；但資料庫最佳化工具可能把這個設定改成不自動載入，
	 * 那樣關掉的操作歷史會自己打開。所以真的要動資料庫時才直接查一次，查到就改回自動載入。
	 *
	 * @return bool 前面讀錯了，現在換成對的。
	 */
	public static function recheck(): bool {
		$blog = is_multisite() ? get_current_blog_id() : 0;
		self::get();
		if ( empty( self::$assumed[ $blog ] ) ) {
			return false;
		}
		unset( self::$assumed[ $blog ] );
		if ( ! YSAccess::heal_autoload( self::OPTION ) ) {
			return false; // 真的沒存過。
		}
		self::$cache[ $blog ] = self::sanitize( get_option( self::OPTION, [] ) );
		return true;
	}

	/**
	 * 存著的原始值。這個鍵一律自動載入，不在自動載入裡＝沒存過，直接用預設值，不多查一次資料庫；
	 * 有持久物件快取，或有人掛了 option 的 filter 時照常 get_option()。被別的工具改成不自動載入的，recheck() 會改回來。
	 *
	 * @return mixed
	 */
	private static function stored() {
		$plain = function_exists( 'wp_load_alloptions' )
			&& ! ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() )
			&& false === has_filter( 'pre_option_' . self::OPTION )
			&& false === has_filter( 'pre_option' )
			&& false === has_filter( 'default_option_' . self::OPTION );
		if ( $plain ) {
			$all = wp_load_alloptions();
			if ( is_array( $all ) && ! array_key_exists( self::OPTION, $all ) ) {
				self::$assumed[ is_multisite() ? get_current_blog_id() : 0 ] = true;
				return [];
			}
		}
		return get_option( self::OPTION, [] );
	}
}
