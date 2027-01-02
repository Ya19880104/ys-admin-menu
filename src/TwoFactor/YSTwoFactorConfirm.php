<?php
/**
 * 改自己的兩步驟設定之前，再確認一次是本人（v1.13.0）。
 *
 * 只靠「已經登入」不夠：電腦沒鎖、登入狀態被偷的時候，對方可以直接把兩步驟改成他的手機。
 *
 * - 15 分鐘內剛驗過的不問。只算真的驗過的（App、通行密鑰、Email、備援碼）；信任的裝置、一次放行不算。
 * - 已經設定兩步驟的人：過一次第二步。還沒設定的人：剛登入 15 分鐘內不問，之後輸入密碼或 Email 驗證碼。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\TwoFactor\Methods\YSEmailCode;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorConfirm {

	public const FIELD_PASSWORD = 'ys2fa_password';

	/** 驗過之後多久內不再問（秒）。 */
	public const FRESH = 900;

	/** 密碼或 Email 驗證碼最多錯幾次。 */
	private const MAX_TRIES = 5;

	/** 登入狀態上的紀錄：剛確認過的時間。跟第二步的標記分開，不會讓沒過第二步的人變成通過。 */
	private const SESSION_OK = 'ys2fa_ok';

	/** 登入狀態上的紀錄：密碼錯了幾次、從什麼時候開始。 */
	private const SESSION_TRIES = 'ys2fa_tries';

	/** 核對失敗、但這一次的驗證還能繼續的代碼；其他的都要重新開始。 */
	private const RETRY = [ 'ys_2fa_wrong', 'ys_2fa_empty', 'ys_2fa_expired', 'ys_2fa_unavailable', 'ys_2fa_too_many', 'ys_2fa_mail_failed', 'ys_2fa_locked', 'ys_2fa_busy' ];

	/** 最近確認過，可以直接改。 */
	public static function fresh( \WP_User $user ): bool {
		$since   = time() - self::FRESH;
		$session = self::session( $user );
		if ( (int) ( $session[ self::SESSION_OK ] ?? 0 ) > $since ) {
			return true;
		}
		$mark = YSTwoFactor::session_mark( (int) $user->ID, wp_get_session_token() );
		if ( null !== $mark && $mark['t'] > $since && in_array( $mark['m'], [ 'totp', 'passkey', 'email', 'backup' ], true ) ) {
			return true;
		}
		return ! YSTwoFactorUser::is_configured( (int) $user->ID ) && (int) ( $session['login'] ?? 0 ) > $since;
	}

	/**
	 * 開始一次確認。
	 *
	 * @return array<string,mixed> 狀態，存在 YSTwoFactorDraft 裡。
	 */
	public static function begin( \WP_User $user ): array {
		if ( [] === YSTwoFactorPolicy::usable_methods( $user, true ) ) {
			return [ 'kind' => 'password', 'error' => '' ];
		}
		$started = YSTwoFactorLogin::begin( $user, [ 'purpose' => 'confirm' ] );
		$methods = is_array( $started ) ? array_values( (array) $started['methods'] ) : [];
		if ( [] === $methods ) {
			return [ 'kind' => 'none', 'error' => __( '現在沒辦法確認是你本人，請稍後再試。', 'ys-admin-menu' ) ];
		}
		return self::prepare( [ 'kind' => 'second', 'challenge' => (string) $started['challenge'], 'methods' => $methods, 'error' => '' ], (string) $methods[0] );
	}

	/**
	 * 處理送出的確認。
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $post wp_unslash() 過的表單。
	 * @return array{state:array<string,mixed>,ok:bool} state 是空的＝這一次作廢，要重新按。
	 */
	public static function handle( \WP_User $user, array $state, array $post ): array {
		$input          = YSTwoFactorScreen::input( $post );
		$state['error'] = '';
		if ( 'cancel' === $input['do'] ) {
			return [ 'state' => [], 'ok' => false ];
		}
		if ( 'second' === ( $state['kind'] ?? '' ) ) {
			$state = self::second( $state, $input );
		} else {
			// 一次一個：同時送很多個密碼時，每一個都會看到「還沒超過次數」。
			$busy  = [ 'error' => __( '上一次還在處理，請等幾秒再按一次。', 'ys-admin-menu' ) ] + $state;
			$state = YSTwoFactorMutex::run( (int) $user->ID, static fn(): array => self::identity( $user, $state, $input, $post ), $busy );
		}
		if ( true === ( $state['ok'] ?? false ) ) {
			self::remember( $user );
			return [ 'state' => [], 'ok' => true ];
		}
		return [ 'state' => $state, 'ok' => false ];
	}

	/** @param array<string,mixed> $state @param array{action:string,hidden:array<string,string>} $form */
	public static function render( \WP_User $user, array $state, array $form, string $skin ): string {
		$view = [ 'purpose' => 'confirm', 'challenge' => '', 'csrf' => '', 'error' => (string) ( $state['error'] ?? '' ) ] + $form;
		if ( 'password' !== ( $state['kind'] ?? '' ) ) {
			return YSTwoFactorScreen::render( $view + [ 'methods' => (array) ( $state['methods'] ?? [] ), 'method' => (string) ( $state['method'] ?? '' ), 'client' => (array) ( $state['client'] ?? [] ) ], $skin );
		}
		if ( 'email' === ( $state['method'] ?? '' ) ) {
			return YSTwoFactorScreen::render( $view + [ 'methods' => [ 'email' ], 'method' => 'email', 'client' => (array) ( $state['client'] ?? [] ) ], $skin );
		}
		$skin = YSTwoFactorParts::skin( $skin );
		$do   = YSTwoFactorScreen::FIELD_DO;
		return '<form class="ys2fa ys2fa--' . esc_attr( $skin ) . '" method="post" action="' . esc_url( $form['action'] ) . '" data-ys2fa-form>' . YSTwoFactorParts::hidden( $form['hidden'] )
			. '<p class="ys2fa-lead">' . esc_html__( '改兩步驟的設定之前，請再輸入一次密碼。', 'ys-admin-menu' ) . '</p>'
			. YSTwoFactorParts::error( $view['error'] )
			. '<div class="ys2fa-field"><label class="' . esc_attr( YSTwoFactorParts::css( $skin, 'label' ) ) . '" for="ys2fa-password">' . esc_html__( '密碼', 'ys-admin-menu' ) . '</label><input'
			. YSTwoFactorParts::attrs( [ 'type' => 'password', 'id' => 'ys2fa-password', 'name' => self::FIELD_PASSWORD, 'class' => YSTwoFactorParts::css( $skin, 'input' ), 'autocomplete' => 'current-password', 'required' => true, 'aria-describedby' => 'ys2fa-error' ] ) . '></div>'
			. '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', __( '繼續', 'ys-admin-menu' ), [ 'name' => $do, 'value' => 'verify' ] ) . '</p>'
			. '<ul class="ys2fa-others"><li>' . YSTwoFactorParts::button( $skin, 'link', __( '改用 Email 驗證碼', 'ys-admin-menu' ), [ 'name' => $do, 'value' => 'switch:email', 'formnovalidate' => true ] ) . '</li></ul>'
			. '<p class="ys2fa-cancel">' . YSTwoFactorParts::button( $skin, 'link', __( '取消', 'ys-admin-menu' ), [ 'name' => $do, 'value' => 'cancel', 'formnovalidate' => true ] ) . '</p></form>';
	}

	/* ─────────────────────────── 已經設定兩步驟的人 ─────────────────────────── */

	/** @return array<string,mixed> 多一個 ok＝通過。 */
	private static function second( array $state, array $input ): array {
		if ( 'switch' === $input['do'] || 'send' === $input['do'] ) {
			$to = 'switch' === $input['do'] ? $input['to'] : (string) ( $state['method'] ?? '' );
			return in_array( $to, (array) $state['methods'], true ) ? self::prepare( $state, $to ) : $state;
		}
		$method = (string) ( $state['method'] ?? '' );
		$result = YSTwoFactorLogin::verify( (string) $state['challenge'], [ 'method' => $method, 'code' => $input['code'], 'passkey' => $input['passkey'], 'remember' => false ] );
		if ( ! is_wp_error( $result ) ) {
			return [ 'ok' => true ];
		}
		if ( ! in_array( $result->get_error_code(), self::RETRY, true ) ) {
			return [ 'kind' => 'none', 'error' => $result->get_error_message() ];
		}
		if ( 'passkey' === $method ) {
			$state = self::prepare( $state, $method ); // 同一個挑戰不給第二次
		}
		$state['error'] = $result->get_error_message();
		return $state;
	}

	private static function prepare( array $state, string $method ): array {
		$ready = 'backup' === $method ? [ 'client' => [] ] : YSTwoFactorLogin::prepare( (string) $state['challenge'], $method );
		if ( is_wp_error( $ready ) ) {
			if ( ! in_array( $ready->get_error_code(), self::RETRY, true ) ) {
				return [ 'kind' => 'none', 'error' => $ready->get_error_message() ];
			}
			return [ 'method' => $method, 'client' => $method === ( $state['method'] ?? '' ) ? (array) ( $state['client'] ?? [] ) : [], 'error' => $ready->get_error_message() ] + $state;
		}
		return [ 'method' => $method, 'client' => (array) $ready['client'] ] + $state;
	}

	/* ─────────────────────────── 還沒設定的人：密碼或 Email ─────────────────────────── */

	private static function identity( \WP_User $user, array $state, array $input, array $post ): array {
		if ( 'switch' === $input['do'] || 'send' === $input['do'] ) {
			$ready = YSEmailCode::prepare( $user, (array) ( $state['m'] ?? [] ) );
			if ( is_wp_error( $ready ) ) {
				return [ 'method' => 'email', 'error' => $ready->get_error_message() ] + $state;
			}
			return [ 'method' => 'email', 'm' => $ready['state'], 'client' => $ready['client'] ] + $state;
		}
		if ( self::tries( $user ) >= self::MAX_TRIES ) {
			return [ 'error' => __( '錯太多次了，請 15 分鐘後再試。', 'ys-admin-menu' ) ] + $state;
		}
		if ( 'email' === ( $state['method'] ?? '' ) ) {
			$result = YSEmailCode::check( $user, (array) ( $state['m'] ?? [] ), [ 'code' => $input['code'] ] );
			$wrong  = is_wp_error( $result ) && 'ys_2fa_wrong' === $result->get_error_code();
			$text   = is_wp_error( $result ) ? $result->get_error_message() : '';
		} else {
			$password = $post[ self::FIELD_PASSWORD ] ?? '';
			$empty    = ! is_string( $password ) || '' === $password;
			$wrong    = ! $empty && ! wp_check_password( $password, $user->user_pass, $user->ID );
			$text     = $empty ? __( '請輸入密碼。', 'ys-admin-menu' ) : ( $wrong ? __( '密碼不對，請再試一次。', 'ys-admin-menu' ) : '' );
		}
		if ( '' === $text ) {
			return [ 'ok' => true ];
		}
		if ( $wrong ) {
			self::add_try( $user );
		}
		return [ 'error' => $text ] + $state;
	}

	/* ─────────────────────────── 記在登入狀態上 ─────────────────────────── */

	private static function session( \WP_User $user ): array {
		$token   = get_current_user_id() === (int) $user->ID ? wp_get_session_token() : '';
		$session = '' === $token ? null : \WP_Session_Tokens::get_instance( (int) $user->ID )->get( $token );
		return is_array( $session ) ? $session : [];
	}

	/** @param array<string,mixed> $values */
	private static function update_session( \WP_User $user, array $values ): void {
		$session = self::session( $user );
		if ( [] !== $session ) {
			\WP_Session_Tokens::get_instance( (int) $user->ID )->update( wp_get_session_token(), array_merge( $session, $values ) );
		}
	}

	private static function remember( \WP_User $user ): void {
		self::update_session( $user, [ self::SESSION_OK => time(), self::SESSION_TRIES => [] ] );
	}

	/** 偷到登入狀態的人不能在這裡慢慢試密碼。 */
	private static function tries( \WP_User $user ): int {
		$tries = self::session( $user )[ self::SESSION_TRIES ] ?? [];
		return is_array( $tries ) && (int) ( $tries['at'] ?? 0 ) > time() - self::FRESH ? (int) ( $tries['n'] ?? 0 ) : 0;
	}

	private static function add_try( \WP_User $user ): void {
		self::update_session( $user, [ self::SESSION_TRIES => [ 'n' => self::tries( $user ) + 1, 'at' => time() ] ] );
	}
}
