<?php
/**
 * 第二步輸錯太多次時，暫停這個帳號輸入驗證碼（v1.13.0）。
 *
 * 15 分鐘內錯 10 次停 15 分鐘；24 小時內第 3 次改停 24 小時，並寄信告訴本人：有人知道他的密碼。
 * 暫停期間通行密鑰與備援碼照樣能用。要先輸入正確的密碼才走得到第二步，路人沒辦法用這個把別人鎖在外面。
 *
 * 存在使用者資料裡：[ fails => 最近幾次輸錯的時間, until => 停到什麼時候, locks => 最近 24 小時每次暫停的時間 ]。
 * 呼叫的人先拿到這個帳號的鎖（YSTwoFactorMutex），同時輸錯好幾次才不會只算一次。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorLock {

	/** 多久之內錯幾次就暫停。 */
	public const WINDOW    = 15 * MINUTE_IN_SECONDS;
	public const MAX_FAILS = 10;

	/** 平常停多久；24 小時內第幾次開始停一整天。 */
	public const SHORT     = 15 * MINUTE_IN_SECONDS;
	public const LONG      = DAY_IN_SECONDS;
	public const LONG_FROM = 3;

	/** 還要停幾秒；0＝沒有暫停。 */
	public static function seconds_left( int $user_id ): int {
		return max( 0, self::get( $user_id )['until'] - time() );
	}

	/** 記一次輸錯。已經暫停中（用備援碼、通行密鑰試）不再累加。 @return int 這次之後要停幾秒；0＝還沒到。 */
	public static function fail( \WP_User $user ): int {
		$user_id = (int) $user->ID;
		$now     = time();
		$state   = self::get( $user_id );
		if ( $state['until'] > $now ) {
			return $state['until'] - $now;
		}
		$state['until']   = 0;
		$state['fails'][] = $now;
		if ( count( $state['fails'] ) < self::MAX_FAILS ) {
			update_user_meta( $user_id, YSTwoFactorUser::META_LOCK, $state );
			return 0;
		}
		$state['locks'][] = $now;
		$seconds          = count( $state['locks'] ) >= self::LONG_FROM ? self::LONG : self::SHORT;
		$state['fails']   = [];
		$state['until']   = $now + $seconds;
		update_user_meta( $user_id, YSTwoFactorUser::META_LOCK, $state );

		$minutes = (int) round( $seconds / MINUTE_IN_SECONDS );
		YSTwoFactor::log( '2fa_locked', $user, [ 'level' => 'warning', 'args' => [ 'minutes' => $minutes ], 'merge' => false ] );
		// 寄信可能要等寄信主機好幾秒：排到請求最後，不讓拿著鎖的時間變長。
		add_action(
			'shutdown',
			static function () use ( $user, $minutes, $now ): void {
				self::mail( $user, $minutes, $now );
			}
		);
		return $seconds;
	}

	/** 解除並清掉次數（驗證通過、改密碼、管理員按解除）。 */
	public static function clear( int $user_id ): void {
		if ( $user_id > 0 ) {
			delete_user_meta( $user_id, YSTwoFactorUser::META_LOCK );
		}
	}

	/** 改了密碼（重設密碼連結、個人資料、其他外掛）就解除。WordPress 登入時自己換新雜湊格式的不算。 @param mixed $password @param mixed $user_id */
	public static function on_password_set( #[\SensitiveParameter] $password, $user_id = 0 ): void {
		if ( ! doing_filter( 'authenticate' ) ) {
			self::clear( (int) $user_id );
		}
	}

	/** @param mixed $user */
	public static function on_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::clear( (int) $user->ID );
		}
	}

	/** profile_update：wp_update_user() 改密碼不經過 wp_set_password()，比對前後的雜湊。 @param mixed $user_id @param mixed $old */
	public static function on_profile_update( $user_id, $old = null ): void {
		$new = get_userdata( (int) $user_id );
		if ( $new instanceof \WP_User && $old instanceof \WP_User && $new->user_pass !== $old->user_pass ) {
			self::clear( (int) $user_id );
		}
	}

	/** @return array{fails:int[],until:int,locks:int[]} 過期的已經拿掉。 */
	private static function get( int $user_id ): array {
		// 另一個請求可能剛記了一次，不用這個請求稍早讀到的那份。
		wp_cache_delete( $user_id, 'user_meta' );
		$raw = $user_id > 0 ? get_user_meta( $user_id, YSTwoFactorUser::META_LOCK, true ) : [];
		$raw = is_array( $raw ) ? $raw : [];
		$now = time();
		return [
			'fails' => self::recent( $raw['fails'] ?? [], $now - self::WINDOW ),
			'until' => (int) ( $raw['until'] ?? 0 ),
			'locks' => self::recent( $raw['locks'] ?? [], $now - DAY_IN_SECONDS ),
		];
	}

	/** @param mixed $times @return int[] */
	private static function recent( $times, int $after ): array {
		$out = [];
		foreach ( is_array( $times ) ? $times : [] as $time ) {
			if ( (int) $time > $after ) {
				$out[] = (int) $time;
			}
		}
		return $out;
	}

	private static function mail( \WP_User $user, int $minutes, int $when ): void {
		$lines = [
			/* translators: 1: account name, 2: site name */
			sprintf( __( '有人用正確的密碼登入你在「%2$s」的帳號 %1$s，但是驗證碼連續輸錯很多次。', 'ys-admin-menu' ), $user->user_login, YSTwoFactorSettings::issuer() ),
			'',
			...YSTwoFactorMail::when_and_where( $when ),
			$minutes >= 1440
				? __( '這個帳號會暫停輸入驗證碼 24 小時。', 'ys-admin-menu' )
				/* translators: %d: minutes */
				: sprintf( __( '這個帳號會暫停輸入驗證碼 %d 分鐘。', 'ys-admin-menu' ), $minutes ),
			'',
			__( '如果不是你，代表有人知道你的密碼，請馬上改掉。改好密碼，暫停就會解除。', 'ys-admin-menu' ),
			__( '如果是你自己輸錯，可以改用備援碼或通行密鑰登入。', 'ys-admin-menu' ),
		];
		YSTwoFactorMail::send( $user, __( '有人知道你的密碼', 'ys-admin-menu' ), $lines );
	}
}
