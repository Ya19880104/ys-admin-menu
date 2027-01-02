<?php
/**
 * YS CART 會員的兩步驟（v1.13.0）：會員中心、彈窗登入、換權杖。
 *
 * YS CART 的登入有三種版本（YSCartLogin::contract()），接法不同：
 * - 0：沒有共用的登入函式。我們在登入檢查攔下來，再把它的回應換成看得懂的訊息（YSCartLegacyLogin）。
 * - 1：社群登入走共用函式。第二步在我們的頁面做完，把當初那份資料原樣交回去，由 YS CART 收尾。
 * - 2：全部登入都走共用函式，由 YS CART 來問要不要第二步（YSCartSecondStep），通過後一樣由它收尾。
 *
 * 由 YS CART 收尾是因為它要在同一個動作裡發登入狀態、合併購物車、接著補填資料；我們自己發的話，那些事都不會做。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

use YangSheep\AdminMenu\TwoFactor\YSTwoFactorAssets;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorGate;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPanel;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;
use YangSheep\AdminMenu\YSErrorLog;

defined( 'ABSPATH' ) || exit;

final class YSCartTwoFactor {

	/** 會員中心的分頁代號。 */
	public const TAB = 'two-factor';

	private const PROVIDER_INTERFACE = '\YangSheep\Ecommerce\Contracts\Auth\YSLoginSecondStepProviderInterface';
	private const TOKENS             = '\YangSheep\Ecommerce\Security\YSApiToken';
	private const PAGES              = '\YangSheep\Ecommerce\Services\Setup\YSPageResolver';

	/** plugins_loaded 之後呼叫；對應的外掛沒啟用時什麼都不掛。 */
	public static function register(): void {
		if ( ! YSCartLogin::active() ) {
			return;
		}
		add_filter( 'ys_admin_menu_2fa_finish', [ self::class, 'finish' ], 10, 4 );
		add_filter( 'ys_admin_menu_2fa_restart_url', [ self::class, 'restart_url' ], 10, 3 );
		add_action( 'ys_admin_menu_2fa_sessions_revoked', [ self::class, 'revoke_tokens' ] );

		if ( YSCartLogin::contract() < 2 ) {
			YSCartLegacyLogin::register();
			return;
		}
		add_filter( 'ys_ec_login_second_step_provider', [ self::class, 'provider' ] );
		if ( YSTwoFactorSettings::get()['yscart'] ) {
			add_filter( 'ys_ec_dashboard_tabs', [ self::class, 'tabs' ], 10, 3 );
			add_action( 'ys_ec_dashboard_tab_content', [ self::class, 'render_tab' ] );
			add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue' ] );
		}
	}

	/**
	 * 第二步的提供者。介面不在就不載入那個類別（載入會是致命錯誤）；已經有別人提供就不搶。
	 *
	 * @param mixed $provider
	 * @return mixed
	 */
	public static function provider( $provider ) {
		return null === $provider && interface_exists( self::PROVIDER_INTERFACE ) ? YSCartSecondStep::instance() : $provider;
	}

	/* ──────────────────────────────────────────────
	 * 第二步在我們的頁面做完之後
	 * ────────────────────────────────────────────── */

	/**
	 * 這次登入是 YS CART 開始的，就交回去收尾；不是就不管（回原值）。
	 *
	 * @param mixed $result 前面的人已經處理過就不是 null。
	 * @param mixed $user
	 * @param mixed $method
	 * @param mixed $data   見 YSTwoFactorLogin::verify()。
	 * @return mixed null 由登入檢查自己完成；[ 'redirect' => 網址 ] 或 WP_Error。
	 */
	public static function finish( $result, $user = null, $method = '', $data = [] ) {
		if ( null !== $result || ! $user instanceof \WP_User || ! is_array( $data ) ) {
			return $result;
		}
		$context = is_array( $data['context'] ?? null ) ? $data['context'] : [];
		if ( ! is_string( $context['mark'] ?? null ) || '' === $context['mark'] ) {
			YSCartLegacyLogin::restore_cart_scope( $context );
			return null;
		}

		$class = YSCartLogin::completion_class();
		$done  = null;
		try {
			if ( YSCartLogin::contract() > 1 && is_callable( [ $class, 'resume' ] ) ) {
				$handle = YSCartSecondStep::instance()->pass( $user, (string) $method, $data );
				$done   = call_user_func( [ $class, 'resume' ], $handle, [ 'method' => (string) $method ] );
			} elseif ( 1 === YSCartLogin::contract() && is_callable( [ $class, 'complete' ] ) ) {
				// YS CART 收尾時會再跑一次登入檢查，先記下這個人這個請求已經通過。
				YSTwoFactorGate::grant( (int) $user->ID, (string) $method );
				$done = call_user_func( [ $class, 'complete' ], $user, (string) ( $data['channel'] ?? '' ), $context );
			}
		} catch ( \Throwable $e ) {
			YSErrorLog::write( sprintf( '[YS Admin Menu] YS CART 收尾登入時出錯：%1$s（%2$s:%3$d）', get_class( $e ), $e->getFile(), $e->getLine() ) ); // 顧客只看得到通用訊息，原因要留給站長查。
		}
		if ( ! is_array( $done ) ) {
			// 每一種失敗都沒有發登入狀態，能做的只有重新登入；原因不告訴瀏覽器。
			// 走到這裡的設定流程一定已經存好。YS CART 只等 15 分鐘，第一次設定常常超過，要讓他知道不用再設一次。
			$message = 'setup' === ( $data['purpose'] ?? '' )
				? __( '兩步驟已經設定好，請重新登入。', 'ys-admin-menu' )
				: __( '這次登入已經失效，請重新登入。', 'ys-admin-menu' );
			return new \WP_Error( is_wp_error( $done ) ? (string) $done->get_error_code() : 'login_restart_required', $message );
		}
		// 網址可能帶著補填資料用的憑證，不可以留在快取裡、也不可以帶給下一個網站。
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store' );
			header( 'Referrer-Policy: no-referrer' );
		}
		$to = is_string( $done['redirect'] ?? null ) ? $done['redirect'] : '';
		return [ 'redirect' => wp_validate_redirect( $to, self::page( 'dashboard_url' ) ) ];
	}

	/** 挑戰已經不在時，「重新登入」去 YS CART 的登入頁；本來就從登入頁或會員中心登入的回那一頁，網址上的情境（例如從結帳來的、哪一個分頁）留著。 @param mixed $url @param mixed $shell @param mixed $login @return mixed */
	public static function restart_url( $url, $shell = 'front', $login = [] ) {
		if ( 'front' !== $shell ) {
			return $url;
		}
		$from = is_array( $login ) ? $login['redirect_to'] ?? '' : '';
		return self::has_login_form( $from ) ? $from : self::page( 'login_url' );
	}

	/** 這次登入是不是從 YS CART 開始的。 @param array<string,mixed> $login */
	public static function is_from_cart( array $login ): bool {
		return YSCartLogin::active() && ( ! empty( $login['context']['mark'] ) || self::has_login_form( $login['redirect_to'] ?? '' ) );
	}

	/** YS CART 有登入表單的那兩頁：登入頁、會員中心（還沒登入時表單就在頁內）。網址可以多帶參數。 @param mixed $url */
	private static function has_login_form( $url ): bool {
		foreach ( is_string( $url ) ? [ 'login_url', 'dashboard_url' ] : [] as $name ) {
			$page = self::page( $name );
			if ( $url === $page || str_starts_with( $url, $page . ( str_contains( $page, '?' ) ? '&' : '?' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 第一次啟用或被重設：用權杖登入的裝置也要重新登入。沒有這個功能的版本在續期時擋（YSCartLegacyLogin）。
	 *
	 * @param mixed $user_id
	 */
	public static function revoke_tokens( $user_id ): void {
		if ( ! method_exists( self::TOKENS, 'revoke_all_for_user' ) || ! is_callable( [ self::TOKENS, 'get_instance' ] ) ) {
			return;
		}
		if ( false === call_user_func( [ self::TOKENS, 'get_instance' ] )->revoke_all_for_user( (int) $user_id ) ) {
			YSErrorLog::write( sprintf( '[YS Admin Menu] 使用者 %d 的 YS CART 權杖沒有作廢成功，請再重設一次。', (int) $user_id ) );
		}
	}

	/* ──────────────────────────────────────────────
	 * 會員中心
	 * ────────────────────────────────────────────── */

	/**
	 * 問不出這個人能不能設定時（別的外掛出錯）不放：會員中心每一頁都有這些分頁，不可以整頁壞掉。
	 *
	 * @param mixed $tabs
	 * @param mixed $customer
	 * @param mixed $user
	 * @return mixed
	 */
	public static function tabs( $tabs, $customer = null, $user = null ) {
		$user = $user instanceof \WP_User ? $user : wp_get_current_user();
		if ( is_array( $tabs ) && YSTwoFactorTrouble::attempt( static fn(): bool => 'off' !== YSTwoFactorPolicy::rule( $user ), false ) ) {
			$tabs[ self::TAB ] = [ 'label' => __( '兩步驟驗證', 'ys-admin-menu' ), 'icon' => 'dashicons-shield' ];
		}
		return $tabs;
	}

	/** @param mixed $tab */
	public static function render_tab( $tab ): void {
		if ( self::TAB === $tab && is_user_logged_in() ) {
			$html = YSTwoFactorTrouble::attempt( static fn(): string => YSTwoFactorPanel::render( wp_get_current_user(), 'front' ) );
			echo $html ?? '<p>' . esc_html( YSTwoFactorTrouble::message() ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 畫面自己跳脫過。
		}
	}

	/** 只在那個分頁載入。 */
	public static function enqueue(): void {
		$tab = $_GET['tab'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 只拿來比對固定的字。
		if ( self::TAB === $tab && is_user_logged_in() && is_singular() ) {
			YSTwoFactorAssets::enqueue( 'front' );
		}
	}

	/* ──────────────────────────────────────────────
	 * 共用
	 * ────────────────────────────────────────────── */

	/** YS CART 設定的頁面網址；問不到就回首頁。 @param string $name YSPageResolver 的方法名稱。 @param mixed ...$args */
	public static function page( string $name, ...$args ): string {
		$url = is_callable( [ self::PAGES, $name ] ) ? call_user_func( [ self::PAGES, $name ], ...$args ) : '';
		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}
}
