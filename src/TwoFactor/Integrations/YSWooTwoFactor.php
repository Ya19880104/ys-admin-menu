<?php
/**
 * WooCommerce 會員的兩步驟（v1.13.0）：我的帳號、結帳登入、重設密碼。
 *
 * 登入表單與重設密碼的銜接，只要 WooCommerce 有啟用就要做：後台帳號也會從「我的帳號」登入。
 * 「我的帳號」裡的兩步驟驗證頁與通行密鑰按鈕，設定裡打開「WooCommerce」才有。
 *
 * 結帳途中登入：第二步是另一頁，顧客已經填好的欄位 WooCommerce 只記得一部分，
 * 所以在他送出登入表單時存在這個分頁裡，回到結帳頁再填回去；按取消回來用訪客結帳也一樣。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskeyLogin;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorAssets;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPanel;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;

defined( 'ABSPATH' ) || exit;

final class YSWooTwoFactor {

	/** 「我的帳號」的端點。 */
	public const ENDPOINT = 'two-factor';

	/** 從第二步回到結帳頁時網址帶的記號：看到它才把欄位填回去，填完就從網址拿掉。 */
	public const BACK = 'ys-two-step-back';

	/** 挑戰資料裡的記號：這次是從 WooCommerce 的登入表單開始的。 */
	private const CONTEXT = 'ys_woocommerce';

	private const SCRIPT = 'ys-admin-menu-two-factor-checkout';

	/** 正在印 WooCommerce 自己的登入表單。 */
	private static bool $in_form = false;

	/** 這個請求裡，正在用 WooCommerce 重設密碼的人。 */
	private static int $resetting = 0;

	/** plugins_loaded 之後呼叫；對應的外掛沒啟用時什麼都不掛。 */
	public static function register(): void {
		if ( ! class_exists( 'WooCommerce', false ) ) {
			return;
		}
		add_filter( 'ys_admin_menu_2fa_start_args', [ self::class, 'start_args' ], 10, 2 );
		add_filter( 'ys_admin_menu_2fa_interrupt', [ self::class, 'interrupt' ], 10, 2 );
		add_filter( 'ys_admin_menu_2fa_redirect', [ self::class, 'redirect' ], 10, 3 );
		add_filter( 'ys_admin_menu_2fa_restart_url', [ self::class, 'restart_url' ], 20, 3 );
		add_action( 'password_reset', [ self::class, 'on_password_reset' ] );
		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue' ] );

		add_action( 'update_option_' . YSTwoFactorSettings::OPTION, [ self::class, 'on_settings' ], 10, 2 );
		if ( ! YSTwoFactorSettings::get()['woocommerce'] ) {
			return;
		}
		add_filter( 'woocommerce_get_query_vars', [ self::class, 'query_vars' ] );
		add_filter( 'woocommerce_account_menu_items', [ self::class, 'menu_items' ] );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', [ self::class, 'title' ] );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', [ self::class, 'render' ] );
		add_action( 'woocommerce_login_form', [ self::class, 'note_form' ] );
		add_action( 'woocommerce_login_form_end', [ self::class, 'passkey_button' ] );
		add_filter( 'woocommerce_login_redirect', [ self::class, 'after_passkey' ], 99 );
		add_action( 'wp_loaded', [ self::class, 'ensure_rewrite' ] );
	}

	/* ──────────────────────────────────────────────
	 * 登入
	 * ────────────────────────────────────────────── */

	/**
	 * 通過之後去哪裡、取消要回哪裡。
	 *
	 * @param mixed $args
	 * @param mixed $user
	 * @return mixed
	 */
	public static function start_args( $args, $user = null ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		if ( $user instanceof \WP_User && self::$resetting === (int) $user->ID ) {
			// WooCommerce 自己重設完也是帶去這一頁，上面會寫「密碼已經重設」。
			$done = add_query_arg( 'password-reset', 'true', self::account_url() );
			return array_merge( $args, [ 'shell' => 'front', 'redirect_to' => $done, 'cancel_to' => $done, 'remember' => true ] );
		}
		if ( ! self::is_login_form() ) {
			return $args;
		}
		$to = self::destination();
		if ( self::is_checkout_url( $to ) ) {
			$to = add_query_arg( self::BACK, '1', $to );
		}
		return array_merge(
			$args,
			[
				'shell'       => 'front',
				'redirect_to' => $to,
				'cancel_to'   => $to,
				'remember'    => isset( $_POST['rememberme'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce 驗過才會走到登入。
				'context'     => array_merge( (array) ( $args['context'] ?? [] ), [ self::CONTEXT => true ] ),
			]
		);
	}

	/**
	 * 別的外掛用 woocommerce_login_redirect 決定登入後去哪裡；要等真的登入了才問，跟原本的時機一樣。
	 *
	 * @param mixed $redirect
	 * @param mixed $user
	 * @param mixed $data
	 * @return mixed
	 */
	public static function redirect( $redirect, $user = null, $data = [] ) {
		if ( ! is_array( $data ) || empty( $data['context'][ self::CONTEXT ] ) || ! $user instanceof \WP_User ) {
			return $redirect;
		}
		$wanted = apply_filters( 'woocommerce_login_redirect', (string) $redirect, $user );
		return wp_validate_redirect( is_string( $wanted ) ? $wanted : '', self::account_url() );
	}

	/**
	 * 在結帳頁用通行密鑰登入：不用第二步，不會經過 start_args()，一樣要帶記號，填好的欄位才回得來。
	 *
	 * @param mixed $to
	 * @return mixed
	 */
	public static function after_passkey( $to ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- 只決定要不要加記號；登入由通行密鑰自己驗過。
		$used = is_callable( [ YSPasskeyLogin::class, 'button' ] ) && is_string( $_POST[ YSPasskeyLogin::FIELD ] ?? null ) && '' !== $_POST[ YSPasskeyLogin::FIELD ];
		// phpcs:enable
		return $used && is_string( $to ) && self::is_login_form() && self::is_checkout_url( $to ) ? add_query_arg( self::BACK, '1', $to ) : $to;
	}

	/**
	 * 挑戰已經不在（放太久、錯太多次、換了瀏覽器）時，「重新登入」要去哪裡。從結帳頁登入的回結帳頁，網址帶著記號，填好的欄位才填得回去。
	 * YS CART 有自己的登入頁，從那裡登入的照它的；其他的，兩個都有時，開放 WooCommerce 會員設定的站才用「我的帳號」。
	 *
	 * @param mixed $url
	 * @param mixed $shell
	 * @param mixed $login 這次登入開始時的資料；不知道是哪一次就是空陣列。
	 * @return mixed
	 */
	public static function restart_url( $url, $shell = 'front', $login = [] ) {
		if ( 'front' !== $shell ) {
			return $url;
		}
		$login = is_array( $login ) ? $login : [];
		if ( ! empty( $login['context'][ self::CONTEXT ] ) ) {
			$from = $login['redirect_to'] ?? ''; // start_args() 放的，已經確認是本站的網址。
			if ( is_string( $from ) && self::is_checkout_url( $from ) ) {
				return $from;
			}
		} elseif ( YSCartTwoFactor::is_from_cart( $login ) ) {
			return $url;
		}
		return YSTwoFactorSettings::get()['woocommerce'] || ! YSCartLogin::active() ? self::account_url() : $url;
	}

	/**
	 * 重設密碼後的自動登入不當場轉頁：後面還要寄「密碼已變更」的通知，其他外掛也在等重設完成。
	 * 這次一樣不會登入，下一頁再請他做第二步。
	 *
	 * @param mixed $interrupt
	 * @param mixed $user
	 * @return mixed
	 */
	public static function interrupt( $interrupt, $user = null ) {
		return $user instanceof \WP_User && self::$resetting === (int) $user->ID ? false : $interrupt;
	}

	/** WordPress 自己的重設密碼頁也會發這個動作，但它不會自動登入；只記 WooCommerce 的。 @param mixed $user */
	public static function on_password_reset( $user ): void {
		if ( $user instanceof \WP_User && YSSocialLogins::inside( 'WC_Shortcode_My_Account', 'reset_password' ) ) {
			self::$resetting = (int) $user->ID;
		}
	}

	/** 現在是不是 WooCommerce 正在處理它的登入表單（我的帳號、結帳頁、佈景的登入彈窗送到同一個地方）。 */
	private static function is_login_form(): bool {
		return YSSocialLogins::inside( 'WC_Form_Handler', 'process_login' );
	}

	/** 照 WooCommerce 登入表單的規則：表單帶的 → 上一頁 → 我的帳號。 */
	private static function destination(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce 驗過才會走到登入。
		if ( ! empty( $_POST['redirect'] ) && is_string( $_POST['redirect'] ) ) {
			$to = esc_url_raw( wp_unslash( $_POST['redirect'] ) );
		} else {
			$to = (string) wc_get_raw_referer();
		}
		// phpcs:enable
		return wp_validate_redirect( remove_query_arg( [ 'wc_error', 'password-reset', self::BACK ], $to ), self::account_url() );
	}

	private static function account_url(): string {
		$url = (string) wc_get_page_permalink( 'myaccount' );
		return '' !== $url ? $url : home_url( '/' );
	}

	private static function is_checkout_url( string $url ): bool {
		$page = (int) wc_get_page_id( 'checkout' );
		if ( $page < 1 ) {
			return false;
		}
		$checkout = (string) get_permalink( $page );
		$bare     = static fn( string $value ): string => untrailingslashit( (string) strtok( $value, '?#' ) );
		if ( $bare( $url ) !== $bare( $checkout ) ) {
			return false;
		}
		// 沒有固定網址的站，每一頁的路徑都一樣，要看 page_id。
		parse_str( (string) wp_parse_url( $checkout, PHP_URL_QUERY ), $needs );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $has );
		return [] === array_diff_assoc( array_map( 'strval', array_filter( $needs, 'is_scalar' ) ), array_map( 'strval', array_filter( $has, 'is_scalar' ) ) );
	}

	/* ──────────────────────────────────────────────
	 * 我的帳號
	 * ────────────────────────────────────────────── */

	/** @param mixed $vars @return mixed */
	public static function query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[ self::ENDPOINT ] = self::ENDPOINT;
		}
		return $vars;
	}

	/**
	 * 選單放在「帳號詳情」後面（密碼也在那裡改）；店家把那一項拿掉時放在登出前面。
	 * 問不出這個人能不能設定時（別的外掛出錯）不放：「我的帳號」每一頁都有這個選單，不可以整頁壞掉。
	 *
	 * @param mixed $items
	 * @return mixed
	 */
	public static function menu_items( $items ) {
		if ( ! is_array( $items ) || ! YSTwoFactorTrouble::attempt( static fn(): bool => self::is_offered(), false ) ) {
			return $items;
		}
		$at  = array_search( 'edit-account', array_keys( $items ), true );
		$out = array_search( 'customer-logout', array_keys( $items ), true );
		$at  = false !== $at ? $at + 1 : ( false !== $out ? $out : count( $items ) );
		return array_slice( $items, 0, $at, true ) + [ self::ENDPOINT => self::label() ] + array_slice( $items, $at, null, true );
	}

	public static function title(): string {
		return self::label();
	}

	public static function render(): void {
		$html = YSTwoFactorTrouble::attempt(
			static fn(): string => self::is_offered()
				? YSTwoFactorPanel::render( wp_get_current_user(), 'front' )
				: '<p>' . esc_html__( '你的帳號目前不需要設定兩步驟驗證。', 'ys-admin-menu' ) . '</p>'
		);
		echo $html ?? '<p>' . esc_html( YSTwoFactorTrouble::message() ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 畫面自己跳脫過。
	}

	/** WooCommerce 自己的登入表單才有這一步；佈景頁首的登入彈窗只借用開頭與結尾的掛點，按鈕放進去不能用。 */
	public static function note_form(): void {
		self::$in_form = true;
	}

	/** 「用通行密鑰登入」，放在登入按鈕後面：設定沒開、環境不能用時是空字串。 */
	public static function passkey_button(): void {
		$real          = self::$in_form;
		self::$in_form = false;
		if ( $real && is_callable( [ YSPasskeyLogin::class, 'button' ] ) ) {
			echo YSPasskeyLogin::button( 'woocommerce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 同上。
		}
	}

	private static function label(): string {
		return __( '兩步驟驗證', 'ys-admin-menu' );
	}

	/** 目前登入的人可不可以設定。 */
	private static function is_offered(): bool {
		return is_user_logged_in() && 'off' !== YSTwoFactorPolicy::rule( wp_get_current_user() );
	}

	/** 只在用得到的那一頁載入。 */
	public static function enqueue(): void {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ENDPOINT ) && is_user_logged_in() ) {
			YSTwoFactorAssets::enqueue( 'front' );
			return;
		}
		// 已經登入、又不是剛從第二步回來的人，結帳頁不會用到。
		$back = isset( $_GET[ self::BACK ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定要不要載入檔案。
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() || ( is_user_logged_in() && ! $back ) ) {
			return;
		}
		wp_enqueue_script( self::SCRIPT, YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/' . self::SCRIPT . '.js', [ 'jquery' ], YS_ADMIN_MENU_VERSION, true );
	}

	/* ──────────────────────────────────────────────
	 * 固定網址規則
	 * ────────────────────────────────────────────── */

	/** 總開關或「WooCommerce」有變：請 WordPress 下次重建規則。 @param mixed $old @param mixed $new */
	public static function on_settings( $old, $new ): void {
		$offered = static fn( $value ): bool => is_array( $value ) && ! empty( $value['enabled'] ) && ! empty( $value['woocommerce'] );
		if ( $offered( $old ) !== $offered( $new ) ) {
			update_option( 'rewrite_rules', '' );
		}
	}

	/**
	 * 規則裡沒有這個端點就請 WordPress 重建一次。設定是用指令、匯入或另一個外掛改的時候，不會經過 on_settings()，
	 * 少了這一步顧客點進去會是找不到頁面。規則本來就跟著 alloptions 載入，這裡不多查資料庫。
	 */
	public static function ensure_rewrite(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || [] === $rules || self::has_rule( $rules ) ) {
			return;
		}
		// 端點已經登記過，這一刻重建就會有；只有真的長得出來才存，不會每個請求都重來。
		global $wp_rewrite;
		if ( $wp_rewrite instanceof \WP_Rewrite && isset( $wp_rewrite->endpoints ) && self::is_registered( (array) $wp_rewrite->endpoints ) ) {
			$wp_rewrite->flush_rules( false );
		}
	}

	private static function has_rule( array $rules ): bool {
		foreach ( $rules as $target ) {
			if ( is_string( $target ) && false !== strpos( $target, '&' . self::ENDPOINT . '=' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_registered( array $endpoints ): bool {
		foreach ( $endpoints as $endpoint ) {
			if ( self::ENDPOINT === ( $endpoint[1] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}
}
