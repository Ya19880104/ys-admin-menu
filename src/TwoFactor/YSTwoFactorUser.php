<?php
/**
 * 每個人的兩步驟資料（v1.13.0），存在 WordPress 內建的使用者資料裡。
 *
 * 「這個人有沒有設定」只看這裡的摘要，不看自己的資料表：資料表不見時要變成「需要用備援碼或重新確認身分」，
 * 不可以變成「沒設定、直接放行」。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorUser {

	/** 摘要：[ methods => [ 方式 => 啟用時間 ], since => 第一次啟用的時間 ]。 */
	public const META = '_ys_admin_menu_2fa';

	/** 驗證器 App 的秘鑰（加密）與最後用過的時間格。 */
	public const META_TOTP = '_ys_admin_menu_2fa_totp';

	/** 備援碼的雜湊。 */
	public const META_BACKUP = '_ys_admin_menu_2fa_backup';

	/** 個別緩衝：[ until => 到什麼時候, by => 誰給的, at => 什麼時候給的 ]。 */
	public const META_GRACE = '_ys_admin_menu_2fa_grace';

	/** 這個人從什麼時候開始被要求（變成「必須」的角色那一刻）。 */
	public const META_SINCE = '_ys_admin_menu_2fa_since';

	/** 輸錯次數與暫停。 */
	public const META_LOCK = '_ys_admin_menu_2fa_lock';

	/** 一次放行：到什麼時候為止。 */
	public const META_ALLOW = '_ys_admin_menu_2fa_allow';

	/** 還沒完成的設定（已登入的人在後台或會員中心設定時用）。 */
	public const META_SETUP = '_ys_admin_menu_2fa_setup';

	/** 通行密鑰用的隨機識別碼（不是使用者編號，免得裝置上看得出是誰）。 */
	public const META_HANDLE = '_ys_admin_menu_2fa_handle';

	/** 提醒信寄過的紀錄，同一個期限只寄一次。 */
	public const META_REMINDED = '_ys_admin_menu_2fa_reminded';

	/** 最後一次通過第二步的時間（登入狀態過期、登出之後還看得到）。 */
	public const META_LAST = '_ys_admin_menu_2fa_last';

	/** 解除安裝時全部要刪的鍵。 */
	public const ALL_META = [
		self::META,
		self::META_TOTP,
		self::META_BACKUP,
		self::META_GRACE,
		self::META_SINCE,
		self::META_LOCK,
		self::META_ALLOW,
		self::META_SETUP,
		self::META_HANDLE,
		self::META_REMINDED,
		self::META_LAST,
	];

	/**
	 * 登入檢查問「這個人有沒有設定」之前，先確定他的資料真的讀到了。
	 *
	 * 讀使用者資料的查詢失敗時，WordPress 不丟例外，只把空的記進快取：這個人會變成沒有角色、什麼都沒設定，看起來就不需要
	 * 第二步。所以看起來是空的時候重讀一次，還是空的就數資料庫裡到底有幾筆；真的沒有才算數。平常讀得到，不會多查。
	 *
	 * @throws \RuntimeException 讀不到。
	 */
	public static function ensure_loaded( \WP_User $user ): void {
		global $wpdb;
		$user_id = (int) $user->ID;
		if ( empty( get_user_meta( $user_id ) ) ) {
			wp_cache_delete( $user_id, 'user_meta' );
			if ( empty( get_user_meta( $user_id ) ) ) {
				$rows = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 核心的表名；就是要避開快取
				if ( null === $rows || (int) $rows > 0 ) {
					wp_cache_delete( $user_id, 'user_meta' ); // 有的站快取會留到下一個請求，不要讓空的留在裡面
					throw new \RuntimeException( '讀不到使用者資料' );
				}
			}
		}
		// 角色是登入時建立 $user 那一刻讀的。那時讀失敗的話，現在讀得到，它也還是空的。連這個人都查不到時，也不算數。
		if ( empty( $user->caps ) ) {
			$now = get_userdata( $user_id );
			if ( ! $now instanceof \WP_User || ! empty( $now->caps ) ) {
				throw new \RuntimeException( '使用者的角色沒有讀到' );
			}
		}
	}

	/**
	 * @return array{methods:array<string,int>,since:int}
	 */
	public static function get( int $user_id ): array {
		$raw = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : [];
		$raw = is_array( $raw ) ? $raw : [];
		$out = [ 'methods' => [], 'since' => max( 0, (int) ( $raw['since'] ?? 0 ) ) ];
		foreach ( YSTwoFactorSettings::METHODS as $method ) {
			$at = (int) ( $raw['methods'][ $method ] ?? 0 );
			if ( $at > 0 ) {
				$out['methods'][ $method ] = $at;
			}
		}
		return $out;
	}

	/** 設定過哪些方式（照 METHODS 的順序，不管現在能不能用）。 @return string[] */
	public static function methods( int $user_id ): array {
		return array_keys( self::get( $user_id )['methods'] );
	}

	/** 有沒有設定任何一種。 */
	public static function is_configured( int $user_id ): bool {
		return [] !== self::get( $user_id )['methods'];
	}

	/** 記下某一種方式已經啟用或拿掉。 */
	public static function set_method( int $user_id, string $method, bool $on ): void {
		if ( $user_id < 1 || ! in_array( $method, YSTwoFactorSettings::METHODS, true ) ) {
			return;
		}
		$data = self::get( $user_id );
		if ( $on ) {
			$data['methods'][ $method ] = $data['methods'][ $method ] ?? time();
			$data['since']              = $data['since'] > 0 ? $data['since'] : time();
		} else {
			unset( $data['methods'][ $method ] );
		}
		if ( [] === $data['methods'] ) {
			delete_user_meta( $user_id, self::META );
			return;
		}
		update_user_meta( $user_id, self::META, $data );
	}

	/** 個別緩衝到什麼時候（UTC 秒）；沒有就是 0。 */
	public static function extension( int $user_id ): int {
		$grace = get_user_meta( $user_id, self::META_GRACE, true );
		return is_array( $grace ) ? max( 0, (int) ( $grace['until'] ?? 0 ) ) : 0;
	}

	/** 給這個人多幾天緩衝，從現在起算。 @return int 新的期限（UTC 秒）。 */
	public static function extend( int $user_id, int $days, int $by ): int {
		$until = time() + max( 1, min( 90, $days ) ) * DAY_IN_SECONDS;
		update_user_meta( $user_id, self::META_GRACE, [ 'until' => $until, 'by' => $by, 'at' => time() ] );
		delete_user_meta( $user_id, self::META_REMINDED );
		return $until;
	}

	public static function cancel_extension( int $user_id ): void {
		delete_user_meta( $user_id, self::META_GRACE );
	}

	/** 這個人從什麼時候開始被要求；沒記過就是 0。 */
	public static function since( int $user_id ): int {
		return max( 0, (int) get_user_meta( $user_id, self::META_SINCE, true ) );
	}

	public static function mark_since( int $user_id, int $when ): void {
		update_user_meta( $user_id, self::META_SINCE, $when );
	}

	/** 這個人的下一次登入放行，$minutes 分鐘內有效。 @return int 到什麼時候。 */
	public static function allow_once( int $user_id, int $minutes = 15 ): int {
		$until = time() + max( 1, min( 60, $minutes ) ) * MINUTE_IN_SECONDS;
		update_user_meta( $user_id, self::META_ALLOW, $until );
		return $until;
	}

	/** 用掉一次放行。同時兩個請求只有一個拿得到。 */
	public static function take_allow_once( int $user_id ): bool {
		$until = (int) get_user_meta( $user_id, self::META_ALLOW, true );
		if ( $until < 1 ) {
			return false;
		}
		// 帶著原值刪除：另一個請求已經用掉時刪不到東西，回 false。
		return delete_user_meta( $user_id, self::META_ALLOW, $until ) && $until >= time();
	}

	/** 清掉這個人全部的兩步驟資料（資料表裡的通行密鑰與裝置由 YSTwoFactor::reset_user() 一起清）。 */
	public static function forget( int $user_id ): void {
		foreach ( self::ALL_META as $key ) {
			delete_user_meta( $user_id, $key );
		}
	}
}
