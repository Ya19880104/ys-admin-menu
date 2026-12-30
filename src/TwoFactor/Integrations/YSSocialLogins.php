<?php
/**
 * 其他社群登入外掛（v1.13.0）：讓登入檢查知道這次是社群登入。
 *
 * 一般會員用社群帳號登入時可以照設定不問第二步，後台帳號一律要問，所以要分得出這次是不是社群登入。
 * 判斷看「現在是不是真的在那個外掛的登入函式裡」，不看網址或表單帶了什麼，不能靠多帶一個參數變成社群登入。
 *
 * 目前認得 Nextend Social Login。它直接發登入狀態，只有開了「登入限制」才會先經過 authenticate。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

defined( 'ABSPATH' ) || exit;

final class YSSocialLogins {

	/** 挑戰資料裡的記號：這次是從 Nextend 開始的。 */
	private const CONTEXT = 'ys_nextend';

	/** plugins_loaded 之後呼叫；對應的外掛沒啟用時什麼都不掛。 */
	public static function register(): void {
		if ( ! class_exists( 'NextendSocialLogin', false ) ) {
			return;
		}
		add_filter( 'ys_admin_menu_2fa_channel', [ self::class, 'channel' ] );
		add_filter( 'ys_admin_menu_2fa_start_args', [ self::class, 'start_args' ] );
		add_filter( 'ys_admin_menu_2fa_redirect', [ self::class, 'redirect' ], 10, 3 );
	}

	/**
	 * 現在是不是在某個類別的某個方法裡面執行。
	 */
	public static function inside( string $class, string $method ): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- 只有要第二步的登入才會問到這裡。
			if ( $method === $frame['function'] && isset( $frame['class'] ) && 0 === strcasecmp( $class, $frame['class'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $channel @return mixed */
	public static function channel( $channel ) {
		return self::in_nextend() ? 'social' : $channel;
	}

	/**
	 * 通過第二步之後去哪裡：照 Nextend 自己的順序（固定網址 → 開始登入的那一頁 → 預設網址）。
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function start_args( $args ) {
		if ( ! is_array( $args ) || ! self::in_nextend() ) {
			return $args;
		}
		$interim = self::interim_url();
		$to      = wp_validate_redirect( '' !== $interim ? $interim : self::destination(), '' );
		$admin   = '' !== $interim || 0 === strpos( $to, admin_url() );
		if ( '' !== $to ) {
			$args['redirect_to'] = $to;
		}
		if ( '' !== $to && ! $admin ) {
			$args['cancel_to'] = $to;
		}
		$args['shell']    = $admin ? 'login' : 'front';
		$args['remember'] = true;
		$args['context']  = array_merge( (array) ( $args['context'] ?? [] ), [ self::CONTEXT => true ] );
		return $args;
	}

	/**
	 * Nextend 登入成功後會套 login_redirect，這裡補上，別的外掛設定的目的地才一樣有效。
	 *
	 * @param mixed $redirect
	 * @param mixed $user
	 * @param mixed $data
	 * @return mixed
	 */
	public static function redirect( $redirect, $user = null, $data = [] ) {
		if ( ! is_array( $data ) || empty( $data['context'][ self::CONTEXT ] ) || 'login' === ( $data['shell'] ?? '' ) || ! $user instanceof \WP_User ) {
			return $redirect;
		}
		$wanted = apply_filters( 'login_redirect', (string) $redirect, (string) $redirect, $user );
		return is_string( $wanted ) ? wp_validate_redirect( wp_sanitize_redirect( $wanted ), (string) $redirect ) : $redirect;
	}

	private static function in_nextend(): bool {
		return self::inside( 'NextendSocialUser', 'login' );
	}

	/** 設定讀不到（別的版本改過寫法）就回空字串，由登入檢查決定去哪裡。 */
	private static function destination(): string {
		$setting = static function ( string $key ): string {
			$settings = \NextendSocialLogin::$settings ?? null;
			$value    = is_object( $settings ) && is_callable( [ $settings, 'get' ] ) ? $settings->get( $key ) : '';
			return is_string( $value ) ? $value : '';
		};
		$fixed = $setting( 'redirect' );
		if ( '' !== $fixed ) {
			return $fixed;
		}
		$asked = self::remembered( 'redirect' );
		return is_string( $asked ) && '' !== $asked ? $asked : $setting( 'default_redirect' );
	}

	/** 後台「登入已過期」的彈窗也能用社群帳號登入；完成後要去 Nextend 自己的那一頁，彈窗才會關掉。不是彈窗就是空字串。 */
	private static function interim_url(): string {
		foreach ( array_keys( (array) ( \NextendSocialLogin::$enabledProviders ?? [] ) ) as $id ) {
			if ( 1 === (int) self::remembered( $id . '_interim_login' ) && is_callable( [ 'NextendSocialLogin', 'getLoginUrl' ] ) ) {
				return add_query_arg( 'interim_login', 'nsl', (string) \NextendSocialLogin::getLoginUrl() );
			}
		}
		return '';
	}

	/** Nextend 在使用者去社群網站之前記下的東西。 @return mixed */
	private static function remembered( string $key ) {
		$store = [ '\NSL\Persistent\Persistent', 'get' ];
		return is_callable( $store ) ? call_user_func( $store, $key ) : '';
	}
}
