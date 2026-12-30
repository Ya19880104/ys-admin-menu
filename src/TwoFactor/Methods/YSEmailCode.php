<?php
/**
 * Email 驗證碼（v1.13.0）：6 碼、10 分鐘有效、60 秒才能重寄、每人每小時最多 5 封。
 *
 * prepare()／check() 不看這個人有沒有「設定」Email：緩衝到期、原本的方式全部失效時，也靠它確認是本人。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Methods
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Methods;

use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMail;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethod;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMutex;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;

defined( 'ABSPATH' ) || exit;

final class YSEmailCode implements YSTwoFactorMethod {

	/** 一組碼有效多久（秒）。 */
	public const TTL = 600;

	/** 隔多久才能重寄（秒）。 */
	public const RESEND_AFTER = 60;

	/** 每人每小時最多寄幾封。 */
	public const PER_HOUR = 5;

	/** 每個人最近一小時寄了哪幾封（時間）。用會自己過期的暫存就夠：丟了只是重新算。 */
	private const SENT_KEY = 'ys_admin_menu_2fa_mail_';

	public static function id(): string {
		return 'email';
	}

	public static function label(): string {
		return __( 'Email 驗證碼', 'ys-admin-menu' );
	}

	public static function available(): bool {
		return true;
	}

	public static function unavailable_reason(): string {
		return '';
	}

	public static function usable( int $user_id ): bool {
		if ( ! isset( YSTwoFactorUser::get( $user_id )['methods'][ self::id() ] ) ) {
			return false;
		}
		$user = get_userdata( $user_id );
		return $user instanceof \WP_User && self::has_address( $user );
	}

	public static function prepare( \WP_User $user, array $state ) {
		if ( ! self::has_address( $user ) ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '這個帳號沒有填 Email，請換一種方式。', 'ys-admin-menu' ) );
		}
		$now = time();
		// 剛寄過：用同一組碼，不再寄。按上一頁、換來換去、連按兩下都不會一直寄信。
		if ( $now < (int) ( $state['sent'] ?? 0 ) + self::RESEND_AFTER && self::is_live( $state, $user, $now ) ) {
			return [ 'state' => $state, 'client' => self::client( $user, $state ) ];
		}
		$slot = self::take_slot( (int) $user->ID, $now );
		if ( $slot < 0 ) {
			return new \WP_Error( 'ys_2fa_too_many', __( '上一封還在寄，請等幾秒再按一次。', 'ys-admin-menu' ) );
		}
		if ( $slot > 0 ) {
			return new \WP_Error(
				'ys_2fa_too_many',
				sprintf( /* translators: %d: minutes */ __( '這個小時已經寄了 5 封，請 %d 分鐘後再試，或換一種方式。', 'ys-admin-menu' ), max( 1, (int) ceil( ( $slot - $now ) / 60 ) ) )
			);
		}
		$code  = str_pad( (string) random_int( 0, 10 ** YSCodeInput::DIGITS - 1 ), YSCodeInput::DIGITS, '0', STR_PAD_LEFT );
		$state = [
			'salt' => bin2hex( random_bytes( 16 ) ),
			'to'   => self::address_hash( $user ),
			'sent' => $now,
			'exp'  => $now + self::TTL,
		];
		$state['h'] = self::hash( (int) $user->ID, $code, $state['salt'] );
		if ( ! self::send( $user, $code, $now ) ) {
			self::give_back_slot( (int) $user->ID, $now );
			return new \WP_Error( 'ys_2fa_mail_failed', __( '驗證碼寄不出去：網站的寄信功能沒有成功。請換一種方式，或請網站管理員檢查寄信設定。', 'ys-admin-menu' ) );
		}
		return [ 'state' => $state, 'client' => self::client( $user, $state ) ];
	}

	public static function check( \WP_User $user, array $state, array $input ) {
		$code = YSCodeInput::digits( $input['code'] ?? '' );
		if ( '' === $code ) {
			return YSCodeInput::empty_error();
		}
		if ( ! self::is_live( $state, $user, time() ) ) {
			return new \WP_Error( 'ys_2fa_expired', __( '這組驗證碼已經過期，請重寄一次。', 'ys-admin-menu' ) );
		}
		if ( ! hash_equals( (string) $state['h'], self::hash( (int) $user->ID, $code, (string) $state['salt'] ) ) ) {
			return new \WP_Error( 'ys_2fa_wrong', __( '驗證碼不對。請輸入最新那封信裡的 6 位數字。', 'ys-admin-menu' ) );
		}
		return true;
	}

	/** 設定時一樣要收到信、輸入成功才算，確認這個網站真的寄得出去。 */
	public static function enroll( \WP_User $user, array $state ) {
		return self::prepare( $user, $state );
	}

	public static function enroll_check( \WP_User $user, array $state, array $input ) {
		$result = self::check( $user, $state, $input );
		if ( true === $result ) {
			YSTwoFactorUser::set_method( (int) $user->ID, self::id(), true );
		}
		return $result;
	}

	public static function remove( int $user_id ): void {
		YSTwoFactorUser::set_method( $user_id, self::id(), false );
	}

	/** 遮過的 Email，例如 a***n@example.com。 */
	public static function masked( \WP_User $user ): string {
		$email = (string) $user->user_email;
		$at    = strrpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return '';
		}
		$name = substr( $email, 0, $at );
		return substr( $name, 0, 1 ) . '***' . ( strlen( $name ) > 3 ? substr( $name, -1 ) : '' ) . substr( $email, $at );
	}

	/* ─────────────────────────── 內部 ─────────────────────────── */

	/** 時間給絕對的（UTC 秒），重新整理畫面時倒數才不會從頭開始；wait 是現在還差幾秒，給不換頁的畫面用，不受訪客電腦時間影響。 */
	private static function client( \WP_User $user, array $state ): array {
		return [
			'to'         => self::masked( $user ),
			'sent_at'    => (int) $state['sent'],
			'resend_at'  => (int) $state['sent'] + self::RESEND_AFTER,
			'expires_at' => (int) $state['exp'],
			'wait'       => max( 0, (int) $state['sent'] + self::RESEND_AFTER - time() ),
		];
	}

	/** 這組碼還能不能用。寄出之後換過 Email 的就不算：那封信在舊信箱。 */
	private static function is_live( array $state, \WP_User $user, int $now ): bool {
		return is_string( $state['h'] ?? null ) && is_string( $state['salt'] ?? null ) && is_string( $state['to'] ?? null )
			&& $now < (int) ( $state['exp'] ?? 0 ) && hash_equals( self::address_hash( $user ), $state['to'] );
	}

	/** 6 位數只有一百萬種，光有鹽擋不住逐一試；加上不在資料庫裡的網站金鑰，只拿到資料庫的人反推不出來。 */
	private static function hash( int $user_id, #[\SensitiveParameter] string $code, string $salt ): string {
		return hash_hmac( 'sha256', $user_id . '|' . $salt . '|' . $code, wp_salt( 'auth' ) . '|ys-2fa-email' );
	}

	private static function address_hash( \WP_User $user ): string {
		return hash_hmac( 'sha256', strtolower( (string) $user->user_email ), wp_salt( 'auth' ) . '|ys-2fa-address' );
	}

	private static function has_address( \WP_User $user ): bool {
		return false !== is_email( (string) $user->user_email );
	}

	/**
	 * 先佔一封的額度再寄，免得同時好幾個請求都以為還沒滿。
	 *
	 * @return int 0＝可以寄；大於 0＝到什麼時候才有額度（UTC 秒）；-1＝同一個人的另一個請求還沒做完。
	 */
	private static function take_slot( int $user_id, int $now ): int {
		return YSTwoFactorMutex::run(
			$user_id,
			static function () use ( $user_id, $now ): int {
				$sent = self::sent( $user_id, $now );
				if ( count( $sent ) >= self::PER_HOUR ) {
					return min( $sent ) + HOUR_IN_SECONDS;
				}
				$sent[] = $now;
				set_transient( self::SENT_KEY . $user_id, $sent, HOUR_IN_SECONDS );
				return 0;
			},
			-1
		);
	}

	/** 沒寄成功的不算。 */
	private static function give_back_slot( int $user_id, int $when ): void {
		YSTwoFactorMutex::run(
			$user_id,
			static function () use ( $user_id, $when ): int {
				$sent = self::sent( $user_id, $when );
				$at   = array_search( $when, $sent, true );
				if ( false !== $at ) {
					unset( $sent[ $at ] );
					set_transient( self::SENT_KEY . $user_id, array_values( $sent ), HOUR_IN_SECONDS );
				}
				return 0;
			},
			-1
		);
	}

	/** @return int[] 最近一小時寄出的時間。 */
	private static function sent( int $user_id, int $now ): array {
		$sent = YSTwoFactorMutex::read_transient( self::SENT_KEY . $user_id );
		return array_values( array_filter( array_map( 'intval', is_array( $sent ) ? $sent : [] ), static fn( int $at ): bool => $at > $now - HOUR_IN_SECONDS && $at <= $now ) );
	}

	/** 碼只放在內文：放主旨的話，手機鎖著也看得到。 */
	private static function send( \WP_User $user, #[\SensitiveParameter] string $code, int $now ): bool {
		$lines = [
			sprintf( /* translators: %s: six digits */ __( '你的驗證碼是：%s', 'ys-admin-menu' ), $code ),
			'',
			__( '10 分鐘內有效，只能用一次。不要把它告訴任何人。', 'ys-admin-menu' ),
			'',
			...YSTwoFactorMail::when_and_where( $now ),
			'',
			__( '不是你本人嗎？代表有人知道你的密碼，請馬上改密碼。', 'ys-admin-menu' ),
			home_url( '/' ),
		];
		return YSTwoFactorMail::send( $user, __( '登入驗證碼', 'ys-admin-menu' ), $lines );
	}
}
