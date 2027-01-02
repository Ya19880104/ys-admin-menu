<?php
/**
 * 用通行密鑰登入，不用輸入帳號密碼（v1.13.0）。
 *
 * 通行密鑰本身就是兩道（有這支裝置＋本人的指紋、臉部或 PIN），通過後不用再第二步。
 *
 * 不自己發登入狀態：按鈕把結果放進原本的登入表單送出，走 wp_signon() 與 authenticate，登入次數限制、
 * 帳號狀態的檢查、登入後要去哪裡都照原本的。
 *
 * 挑戰不存資料庫，免得路人一直打開登入頁就一直寫入：內容是「亂數＋到期時間＋簽章」，簽章綁這個瀏覽器的
 * cookie（別人不能拿自己的挑戰與回應，讓受害者登入成他的帳號）。驗過之後才記下用過的，同一次回應不能送第二次。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Methods
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Methods;

use YangSheep\AdminMenu\Security\YSLoginGuard;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorAssets;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorGate;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorRequest;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSchema;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;

defined( 'ABSPATH' ) || exit;

final class YSPasskeyLogin {

	/** 取得挑戰的 admin-ajax 動作。 */
	public const ACTION = 'ys_admin_menu_2fa_passkey';

	/** 登入表單裡放結果的欄位。 */
	public const FIELD = 'ys2fa_login_passkey';

	/** 挑戰有效多久（秒）。 */
	private const TTL = 300;

	/** 這個請求裡，不用密碼、直接用通行密鑰登入的人。 @var array<int,bool> */
	private static array $signed_in = [];

	public static function enabled(): bool {
		$settings = YSTwoFactorSettings::get();
		return $settings['passkey_login'] && in_array( 'passkey', $settings['methods'], true ) && YSPasskey::available();
	}

	/** 由 YSTwoFactorAjax::register() 呼叫（功能開著時）。 */
	public static function register(): void {
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'wp_ajax_nopriv_' . self::ACTION, [ self::class, 'ajax_challenge' ] );
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'ajax_challenge' ] );
		add_filter( 'authenticate', [ self::class, 'authenticate' ], 15 );
		add_action( 'login_form', [ self::class, 'print_login_button' ] );
		add_action( 'login_enqueue_scripts', [ self::class, 'enqueue_login' ] );
	}

	/**
	 * 是不是真的 WordPress 登入頁。佈景頁首的登入彈窗（例如 Blocksy）在前台每一頁也會觸發 login_form，
	 * 照登入頁處理的話，整個前台會套上登入頁的樣式；那種表單用背景請求送出，按鈕放進去也登不進去。
	 */
	private static function on_login_page(): bool {
		return did_action( 'login_init' ) > 0 && ! wp_doing_ajax();
	}

	/** 會員外掛自己做的前台登入頁也會觸發 login_init：按鈕照放，但不套 WordPress 登入頁的樣式。 */
	private static function skin(): string {
		return YSTwoFactorRequest::on_login_page() ? 'login' : 'front';
	}

	/** 先在 head 載入樣式，按鈕才不會閃一下。 */
	public static function enqueue_login(): void {
		if ( self::on_login_page() && 'login' === ( $GLOBALS['action'] ?? '' ) ) {
			YSTwoFactorAssets::enqueue( self::skin() );
		}
	}

	/** 登入表單上的按鈕。沒有 JavaScript、或瀏覽器不支援時不顯示。 @param string $context login（wp-login.php）／front／woocommerce。 */
	public static function button( string $context ): string {
		if ( ! self::enabled() ) {
			return '';
		}
		$login = 'login' === $context;
		// 區塊佈景的按鈕樣式掛在這個 class（WordPress 6.1 起），沒有的話會是瀏覽器預設的灰底按鈕。
		$theme = $login || ! function_exists( 'wp_theme_get_element_class_name' ) ? '' : wp_theme_get_element_class_name( 'button' );
		YSTwoFactorAssets::enqueue( $login ? 'login' : 'front' );
		return '<div class="ys2fa-signin ys2fa-signin--' . esc_attr( $login ? 'login' : 'front' ) . '" data-ys2fa-signin="' . esc_url( admin_url( 'admin-ajax.php', 'relative' ) ) . '" data-action="' . esc_attr( self::ACTION ) . '" hidden>'
			. '<span class="ys2fa-signin__or">' . esc_html__( '或', 'ys-admin-menu' ) . '</span>'
			. '<button type="button" class="' . ( $login ? 'button button-large' : trim( 'button ' . $theme ) ) . ' ys2fa-signin__button">' . esc_html__( '用通行密鑰登入', 'ys-admin-menu' ) . '</button>'
			. '<span class="ys2fa-error" role="alert" hidden></span>'
			. '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="">'
			. '</div>';
	}

	public static function print_login_button(): void {
		if ( ! self::on_login_page() ) {
			return;
		}
		echo self::button( self::skin() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button() 已跳脫
	}

	/** 發一次挑戰。只給選項，不透露任何帳號有沒有通行密鑰。 */
	public static function ajax_challenge(): void {
		nocache_headers();
		$secret = self::cookie();
		if ( '' === $secret ) {
			$secret = YSPasskey::random();
		}
		YSTwoFactorRequest::set_cookie( self::cookie_name(), $secret, time() + HOUR_IN_SECONDS ); // 每次都重新送，不會在等指紋的時候剛好過期
		$body = random_bytes( 16 ) . pack( 'N', time() + self::TTL );
		wp_send_json_success( [ 'options' => YSPasskey::request_options( YSPasskey::encode( $body . self::sign( $body, $secret ) ) ) ] );
	}

	/**
	 * authenticate 15：排在核心的帳密檢查（20）前面。沒有通行密鑰的登入原封不動往下走。
	 *
	 * @param null|\WP_User|\WP_Error $user
	 * @return null|\WP_User|\WP_Error
	 */
	public static function authenticate( $user ) {
		$passkey = $_POST[ self::FIELD ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 登入表單沒有 nonce，由挑戰與 cookie 核對；內容在 YSPasskey 裡拆開驗證
		if ( $user instanceof \WP_User || ! is_string( $passkey ) || '' === $passkey ) {
			return $user;
		}
		// 登入次數限制遇到空白的密碼不檢查；這裡是真的要登入，被鎖住的位址一樣要擋。
		if ( false !== has_filter( 'authenticate', [ YSLoginGuard::class, 'check' ] ) ) {
			$user = YSLoginGuard::check( $user, 'passkey', 'passkey' );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
		}
		$result = self::login( wp_unslash( $passkey ) );
		// 檢查出錯的代碼留著：那不是猜錯，登入次數限制不可以算進去。
		return is_wp_error( $result ) && YSTwoFactorGate::UNAVAILABLE !== $result->get_error_code() ? new \WP_Error( 'ys_2fa_passkey', $result->get_error_message() ) : $result;
	}

	/** @return \WP_User|\WP_Error */
	private static function login( string $passkey ) {
		$answer    = json_decode( strlen( $passkey ) <= 65536 ? $passkey : '', true, 6 );
		$client    = json_decode( (string) YSPasskey::decode( is_array( $answer ) && is_array( $answer['response'] ?? null ) ? ( $answer['response']['clientDataJSON'] ?? null ) : null ), true, 4 );
		$challenge = is_array( $client ) && is_string( $client['challenge'] ?? null ) ? $client['challenge'] : '';
		$expires   = self::expires_at( $challenge );
		if ( $expires <= time() ) {
			return new \WP_Error( 'ys_2fa_expired', __( '等太久了，請再按一次「用通行密鑰登入」。', 'ys-admin-menu' ) );
		}
		// 只接自己的檢查；下面別的外掛的檢查點不接，照 WordPress 原本的樣子。
		$user = YSTwoFactorTrouble::attempt( static fn() => self::owner( $challenge, $passkey, $expires ) );
		if ( null === $user ) {
			return new \WP_Error( YSTwoFactorGate::UNAVAILABLE, YSTwoFactorTrouble::message() );
		}
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		/** 核心帳密登入的同一個檢查點：停用帳號、還沒審核通過的外掛都掛在這裡。 */
		$user = apply_filters( 'wp_authenticate_user', $user, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 核心的 hook
		if ( ! $user instanceof \WP_User ) {
			return is_wp_error( $user ) ? $user : new \WP_Error( 'ys_2fa_unavailable', __( '這個帳號現在不能登入。', 'ys-admin-menu' ) );
		}
		YSTwoFactorGate::grant( (int) $user->ID, 'passkey' );
		self::$signed_in[ (int) $user->ID ] = true;
		return $user;
	}

	/** 這個人這次是不是直接用通行密鑰登入（不是拿它當第二步）。 */
	public static function was_used_by( int $user_id ): bool {
		return isset( self::$signed_in[ $user_id ] );
	}

	/**
	 * 這一次的結果是誰的，他能不能用通行密鑰登入。
	 *
	 * @return \WP_User|\WP_Error
	 * @throws \Throwable 問不出來：別的外掛出錯、使用者資料或自己的資料表讀寫失敗。
	 */
	private static function owner( string $challenge, string $passkey, int $expires ) {
		// 重新整理登入頁會把同一次結果再送一次：先看有沒有用過，才不會被當成裝置的次數不對而記成警告。
		if ( self::was_used( $challenge ) ) {
			return self::used();
		}
		$user_id = YSPasskey::identify( $challenge, $passkey );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		// 先記下用過，再問他的狀態：問到一半出錯時，重新整理也一樣不會被當成次數不對。
		if ( ! self::use_once( $challenge, $user_id, $expires ) ) {
			return self::used();
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! in_array( 'passkey', YSTwoFactorPolicy::status( $user )['methods'], true ) ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '這個帳號現在不能用通行密鑰登入，請改用帳號密碼。', 'ys-admin-menu' ) );
		}
		return $user;
	}

	/** 自己發的、給這個瀏覽器的挑戰到什麼時候；不是的話回 0。 */
	private static function expires_at( string $challenge ): int {
		$raw    = YSPasskey::decode( $challenge );
		$secret = self::cookie();
		if ( null === $raw || 52 !== strlen( $raw ) || '' === $secret ) {
			return 0;
		}
		$body = substr( $raw, 0, 20 );
		return hash_equals( self::sign( $body, $secret ), substr( $raw, 20 ) ) ? (int) unpack( 'N', substr( $body, 16 ) )[1] : 0;
	}

	/**
	 * 記下用過的挑戰，同時兩個請求只有一個記得進去。過期後由每天的清理刪掉。
	 * 秘密的雜湊放一個不可能對得上的值：這一列只是記號，不可以被當成進行中的第二步。
	 *
	 * @throws \RuntimeException 寫不進去：沒有記下用過的，不可以放行。
	 */
	private static function use_once( string $challenge, int $user_id, int $expires ): bool {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$added = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . YSTwoFactorSchema::tables()['challenges'] . ' (selector, secret_hash, user_id, purpose, transport, created_at, expires_at) VALUES (%s, %s, %d, %s, %s, %d, %d)', self::used_name( $challenge ), str_repeat( '0', 64 ), $user_id, 'pk_used', 'passkey', time(), $expires ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名是固定的
		$wpdb->suppress_errors( $quiet );
		if ( false === $added ) {
			throw new \RuntimeException( '用過的挑戰寫不進去' );
		}
		return 1 === $added;
	}

	/** @throws \RuntimeException 讀不到：不知道有沒有用過，不可以當成沒用過。 */
	private static function was_used( string $challenge ): bool {
		global $wpdb;
		if ( ! YSTwoFactorSchema::is_ready() ) {
			return false; // 資料表還沒建好，不是暫時讀不到。這時候一支通行密鑰都找不到，會請他改用帳號密碼。
		}
		$quiet = $wpdb->suppress_errors( true );
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . YSTwoFactorSchema::tables()['challenges'] . ' WHERE selector = %s', self::used_name( $challenge ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名是固定的
		$wpdb->suppress_errors( $quiet );
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( '用過的挑戰讀不到' );
		}
		return null !== $found;
	}

	private static function used_name( string $challenge ): string {
		return substr( hash( 'sha256', 'pk|' . $challenge ), 0, 32 );
	}

	private static function used(): \WP_Error {
		return new \WP_Error( 'ys_2fa_expired', __( '這次的通行密鑰已經用過，請再按一次「用通行密鑰登入」。', 'ys-admin-menu' ) );
	}

	private static function sign( string $body, #[\SensitiveParameter] string $secret ): string {
		return hash_hmac( 'sha256', $body . $secret, wp_salt( 'nonce' ) . '|ys-2fa-passkey', true );
	}

	private static function cookie_name(): string {
		return YSTwoFactorRequest::cookie_name( 'passkey' );
	}

	private static function cookie(): string {
		$value = YSTwoFactorRequest::cookie( self::cookie_name() );
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $value ) ? $value : '';
	}
}
