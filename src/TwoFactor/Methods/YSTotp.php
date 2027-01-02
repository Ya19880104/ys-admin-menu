<?php
/**
 * 驗證器 App（Google Authenticator、Microsoft Authenticator 等；v1.13.0）。
 *
 * RFC 6238：SHA-1、6 碼、30 秒，前後各容許一格。這三個值是各家 App 都支援的組合，改了會有 App 掃得到卻算不對。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Methods
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Methods;

use YangSheep\AdminMenu\Security\YSSecretBox;
use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethod;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;

defined( 'ABSPATH' ) || exit;

final class YSTotp implements YSTwoFactorMethod {

	/** 一格幾秒。 */
	public const PERIOD = 30;

	/** 前後各容許幾格。 */
	private const WINDOW = 1;

	/** 設定時往前往後找幾格（10 分鐘），用來判斷手機時間差多少。 */
	private const DRIFT = 20;

	private const SECRET_BYTES = 20;

	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	public static function id(): string {
		return 'totp';
	}

	public static function label(): string {
		return __( '驗證器 App', 'ys-admin-menu' );
	}

	public static function available(): bool {
		return YSSecretBox::available();
	}

	public static function unavailable_reason(): string {
		return self::available() ? '' : __( '主機的 PHP 缺少加密功能（sodium），沒辦法安全地存放秘鑰。', 'ys-admin-menu' );
	}

	public static function usable( int $user_id ): bool {
		if ( ! isset( YSTwoFactorUser::get( $user_id )['methods'][ self::id() ] ) ) {
			return false;
		}
		$record = get_user_meta( $user_id, YSTwoFactorUser::META_TOTP, true );
		return is_array( $record ) && null !== self::open( $record['s'] ?? null, $user_id );
	}

	/** 不用先準備什麼。 */
	public static function prepare( \WP_User $user, array $state ) {
		return [ 'state' => [], 'client' => [] ];
	}

	public static function check( \WP_User $user, array $state, array $input ) {
		$code = YSCodeInput::digits( $input['code'] ?? '' );
		if ( '' === $code ) {
			return YSCodeInput::empty_error();
		}
		$user_id = (int) $user->ID;
		$row     = self::row( $user_id );
		$record  = null === $row ? [] : maybe_unserialize( $row->meta_value );
		$secret  = is_array( $record ) ? self::open( $record['s'] ?? null, $user_id ) : null;
		if ( null === $row || null === $secret ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '這個帳號的驗證器 App 設定已經不能用了，請換一種方式。', 'ys-admin-menu' ) );
		}
		$step = self::find_step( $secret, $code, time() );
		if ( null === $step || $step <= (int) ( $record['step'] ?? 0 ) || ! self::use_step( $user_id, $row, $record, $step ) ) {
			// 不分「不對」和「用過」：說出用過，等於告訴旁邊偷看的人剛才那組是真的。
			return new \WP_Error( 'ys_2fa_wrong', __( '驗證碼不對，或這一組已經用過。請等 App 換下一組再試。', 'ys-admin-menu' ) );
		}
		return true;
	}

	/** 產生秘鑰。同一次設定重新整理畫面時沿用同一把，已經掃過的不會失效。 */
	public static function enroll( \WP_User $user, array $state ) {
		$user_id = (int) $user->ID;
		$secret  = self::open( $state['s'] ?? null, $user_id );
		if ( null === $secret ) {
			if ( ! self::available() ) {
				return new \WP_Error( 'ys_2fa_unavailable', self::unavailable_reason() );
			}
			$secret = random_bytes( self::SECRET_BYTES );
			$state  = [ 's' => YSSecretBox::seal( $secret, self::purpose( $user_id ) ) ];
		}
		$text = self::base32( $secret );
		return [
			'state'  => $state,
			'client' => [
				'secret' => implode( ' ', str_split( $text, 4 ) ),
				'uri'    => self::uri( $text, self::account( $user ), YSTwoFactorSettings::issuer() ),
			],
		];
	}

	public static function enroll_check( \WP_User $user, array $state, array $input ) {
		$user_id = (int) $user->ID;
		$secret  = self::open( $state['s'] ?? null, $user_id );
		if ( null === $secret ) {
			return new \WP_Error( 'ys_2fa_expired', __( '這次設定已經過期，請重新掃一次 QR code。', 'ys-admin-menu' ) );
		}
		$code = YSCodeInput::digits( $input['code'] ?? '' );
		if ( '' === $code ) {
			return YSCodeInput::empty_error();
		}
		$now  = time();
		$step = self::find_step( $secret, $code, $now );
		if ( null === $step ) {
			return new \WP_Error( 'ys_2fa_wrong', self::enroll_hint( $secret, $code, $now ) );
		}
		update_user_meta( $user_id, YSTwoFactorUser::META_TOTP, [ 's' => $state['s'], 'step' => $step ] );
		YSTwoFactorUser::set_method( $user_id, self::id(), true );
		return true;
	}

	public static function remove( int $user_id ): void {
		delete_user_meta( $user_id, YSTwoFactorUser::META_TOTP );
		YSTwoFactorUser::set_method( $user_id, self::id(), false );
	}

	/* ─────────────────────────── 演算法 ─────────────────────────── */

	/** RFC 4226 的一組碼。 @param int $counter 第幾格。 */
	public static function code_at( #[\SensitiveParameter] string $secret, int $counter, int $digits = YSCodeInput::DIGITS ): string {
		$hash   = hash_hmac( 'sha1', pack( 'J', $counter ), $secret, true );
		$offset = ord( $hash[19] ) & 0x0f;
		$number = unpack( 'N', substr( $hash, $offset, 4 ) )[1] & 0x7fffffff;
		return str_pad( (string) ( $number % ( 10 ** $digits ) ), $digits, '0', STR_PAD_LEFT );
	}

	public static function base32( string $binary ): string {
		$bits = '';
		foreach ( str_split( $binary ) as $char ) {
			$bits .= str_pad( decbin( ord( $char ) ), 8, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$out .= self::ALPHABET[ bindec( str_pad( $chunk, 5, '0' ) ) ];
		}
		return $out;
	}

	/** 對得上哪一格；都對不上是 null。每一格都算完才回答，花的時間不會透露是哪一格。 */
	private static function find_step( #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $now, int $window = self::WINDOW ): ?int {
		$current = intdiv( $now, self::PERIOD );
		$found   = null;
		for ( $i = -$window; $i <= $window; $i++ ) {
			if ( hash_equals( self::code_at( $secret, $current + $i ), $code ) && ( null === $found || abs( $i ) < abs( $found - $current ) ) ) {
				$found = $current + $i;
			}
		}
		return $found;
	}

	/** 設定時驗不過：手機時間差太多的話直接說差多少。登入時不可以說，等於告訴對方哪個時間的碼有效。 */
	private static function enroll_hint( #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $now ): string {
		$step = self::find_step( $secret, $code, $now, self::DRIFT );
		if ( null === $step ) {
			return __( '驗證碼不對。請確認 App 裡選的是剛剛掃的這一個，再輸入目前顯示的 6 位數字。', 'ys-admin-menu' );
		}
		$diff    = $step - intdiv( $now, self::PERIOD );
		$minutes = max( 1, (int) round( abs( $diff ) * self::PERIOD / 60 ) );
		return $diff > 0
			? sprintf( /* translators: %d: minutes */ __( '手機的時間快了約 %d 分鐘，所以驗證碼對不起來。請到手機設定把時間改成自動，再輸入新的驗證碼。', 'ys-admin-menu' ), $minutes )
			: sprintf( /* translators: %d: minutes */ __( '手機的時間慢了約 %d 分鐘，所以驗證碼對不起來。請到手機設定把時間改成自動，再輸入新的驗證碼。', 'ys-admin-menu' ), $minutes );
	}

	/* ─────────────────────────── 存取 ─────────────────────────── */

	/** 直接讀資料庫，不用物件快取裡的：快取是舊的時候，用過的那一格會看起來還沒用過。 */
	private static function row( int $user_id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id LIMIT 1", $user_id, YSTwoFactorUser::META_TOTP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_object( $row ) ? $row : null;
	}

	/**
	 * 記下用到哪一格。條件帶著原值，同一組碼同時送兩次只有一次改得到。
	 *
	 * 不用 update_user_meta() 的「原值」參數：那一列剛好被刪掉時，它會改成新增一列。
	 */
	private static function use_step( int $user_id, object $row, array $record, int $step ): bool {
		global $wpdb;
		$record['step'] = $step;
		$updated        = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE umeta_id = %d AND meta_value = %s", maybe_serialize( $record ), (int) $row->umeta_id, (string) $row->meta_value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $user_id, 'user_meta' );
		return 1 === $updated;
	}

	/** @param mixed $sealed */
	private static function open( $sealed, int $user_id ): ?string {
		$secret = YSSecretBox::open( $sealed, self::purpose( $user_id ) );
		return null !== $secret && self::SECRET_BYTES === strlen( $secret ) ? $secret : null;
	}

	private static function purpose( int $user_id ): string {
		return 'totp:' . $user_id;
	}

	/** App 裡顯示的帳號。會員的登入名稱多半是自動產生的，放 Email 才認得出來；分不出是不是會員就放登入名稱。 */
	private static function account( \WP_User $user ): string {
		$name = '' === (string) $user->user_email || YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::is( $user ), true ) ? (string) $user->user_login : (string) $user->user_email;
		return trim( str_replace( ':', ' ', $name ) );
	}

	private static function uri( #[\SensitiveParameter] string $secret, string $account, string $issuer ): string {
		return 'otpauth://totp/' . rawurlencode( $issuer ) . ':' . rawurlencode( $account )
			. '?secret=' . $secret . '&issuer=' . rawurlencode( $issuer ) . '&algorithm=SHA1&digits=' . YSCodeInput::DIGITS . '&period=' . self::PERIOD;
	}
}
