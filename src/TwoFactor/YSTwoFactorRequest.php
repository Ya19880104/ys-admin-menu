<?php
/**
 * 目前這個請求是什麼樣子（v1.13.0）：三道檢查與第二步頁共用的判斷，以及自己的 cookie 怎麼送。
 *
 * 「是不是瀏覽器換頁」決定要轉到第二步頁、還是回一個錯誤給程式：判斷錯會讓背景請求拿到一整頁 HTML，
 * 或讓換頁的人停在一頁看不懂的 JSON。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorRequest {

	/** 收進來的網址最長幾個字。授權頁那種參數裡還有網址的，好幾千個字是正常的；丟掉的話，做完第二步會跑到後台首頁。 */
	private const MAX_URL = 8192;

	/** 主機上的指令列：能下指令的人本來就管得到整個網站，三道檢查都不管。 */
	public static function is_cli(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/** WP-CLI、排程：不是人在操作，沒有第二步頁可以去。排程網址誰都能打開，所以那裡仍然不發登入 cookie。 */
	public static function is_background(): bool {
		return self::is_cli() || wp_doing_cron();
	}

	public static function is_xmlrpc(): bool {
		return defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
	}

	/** REST 請求。REST_REQUEST 要到解析網址之後才有，更早的時候看網址；後台與登入頁的網址加上 rest_route 不會變成 REST。 */
	public static function is_rest(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		if ( is_admin() || self::on_login_page() ) {
			return false;
		}
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有
			return true;
		}
		$path = (string) wp_parse_url( self::server( 'REQUEST_URI' ), PHP_URL_PATH );
		$base = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$base = trailingslashit( '' === $base ? '/' : $base );
		foreach ( [ $base, $base . 'index.php/' ] as $root ) {
			$rest = $root . trim( rest_get_url_prefix(), '/' );
			if ( $path === $rest || str_starts_with( $path, $rest . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/** wp-login.php（含自訂登入網址：它會把 $pagenow 設成 wp-login.php）。 */
	public static function on_login_page(): bool {
		return 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' );
	}

	/** Blocksy 頁首的登入彈窗：用 admin-ajax 送帳號密碼，收到網址就整頁換過去。 */
	public static function is_blocksy_popup(): bool {
		return wp_doing_ajax() && ! headers_sent() && 'blc_implement_user_login' === ( $_REQUEST['action'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看是哪一個動作
	}

	public static function is_post(): bool {
		return 'POST' === strtoupper( self::server( 'REQUEST_METHOD' ) );
	}

	/**
	 * 是不是瀏覽器整頁載入（網址列、連結、表單送出、框架）。
	 *
	 * 瀏覽器會自己標明 Sec-Fetch-Mode，程式碼改不了它；有就只看它。沒有這個標頭的舊瀏覽器才用猜的：
	 * 送出表單時要像表單（不是背景請求、不是 JSON），開網頁時只排除明顯的背景請求，
	 * 因為社群登入回來的那一頁可能掛在 REST 網址上。
	 */
	public static function is_navigation(): bool {
		if ( self::is_background() || self::is_xmlrpc() ) {
			return false;
		}
		$mode = strtolower( self::server( 'HTTP_SEC_FETCH_MODE' ) );
		if ( '' !== $mode ) {
			return 'navigate' === $mode;
		}
		$accept = strtolower( self::server( 'HTTP_ACCEPT' ) );
		$html   = str_contains( $accept, 'text/html' );
		if ( '' !== self::server( 'HTTP_X_REQUESTED_WITH' ) || wp_doing_ajax() || ( ! $html && str_contains( $accept, 'application/json' ) ) ) {
			return false;
		}
		if ( ! self::is_post() ) {
			return true;
		}
		if ( str_contains( strtolower( self::server( 'CONTENT_TYPE' ) ), 'json' ) || self::is_rest() ) {
			return false;
		}
		return $html || self::on_login_page();
	}

	/** 目前網址（給「通過之後回到這裡」用）。送出表單時回來源頁，免得回來時變成重開一個只收表單的網址。 */
	public static function here(): string {
		if ( self::is_post() ) {
			return self::safe_url( wp_get_raw_referer() );
		}
		$uri = self::server( 'REQUEST_URI' );
		return '' === $uri ? '' : self::safe_url( set_url_scheme( 'http://' . self::server( 'HTTP_HOST' ) . $uri ) );
	}

	/**
	 * 只收同站網址；不是同站、太長、不是文字都回空字串。
	 *
	 * @param mixed $url
	 * @param int   $max 自己組的網址不限長度：把收過的網址再編碼一次放進參數裡，會比原本長。
	 */
	public static function safe_url( $url, int $max = self::MAX_URL ): string {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > $max ) {
			return '';
		}
		// 網站首頁與 WordPress 用不同主機（有沒有 www）的站：核心只認首頁的，後台網址會被當成別的網站。
		$host = (string) wp_parse_url( site_url(), PHP_URL_HOST ); // 設定裡有大寫時，WordPress 自己組的網址也是大寫的。
		$both = static fn( $hosts ): array => array_merge( (array) $hosts, [ $host, strtolower( $host ) ] );
		add_filter( 'allowed_redirect_hosts', $both );
		$safe = (string) wp_validate_redirect( wp_sanitize_redirect( $url ), '' );
		remove_filter( 'allowed_redirect_hosts', $both );
		return $safe;
	}

	/** 讀自己的 cookie。 */
	public static function cookie( string $name ): string {
		$value = $_COOKIE[ $name ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 呼叫的地方用固定格式比對
		return is_string( $value ) ? $value : '';
	}

	/**
	 * 送自己的 cookie：HttpOnly、SameSite=Lax、HTTPS 時加 Secure。
	 * 網站首頁與 WordPress 放在不同夾時兩邊各送一份（同核心登入 cookie 的做法），wp-login.php 與前台都讀得到。
	 */
	public static function set_cookie( string $name, #[\SensitiveParameter] string $value, int $expires ): bool {
		if ( headers_sent() ) {
			return false;
		}
		$paths = array_unique( [ defined( 'COOKIEPATH' ) ? COOKIEPATH : '/', defined( 'SITECOOKIEPATH' ) ? SITECOOKIEPATH : '/' ] );
		foreach ( $paths as $path ) {
			setcookie(
				$name,
				$value,
				[
					'expires'  => $expires,
					'path'     => '' === (string) $path ? '/' : (string) $path,
					'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				]
			);
		}
		// 同一個請求接下來也要讀得到新的值。
		if ( $expires > time() ) {
			$_COOKIE[ $name ] = $value;
		} else {
			unset( $_COOKIE[ $name ] );
		}
		return true;
	}

	public static function clear_cookie( string $name ): void {
		if ( isset( $_COOKIE[ $name ] ) ) {
			self::set_cookie( $name, ' ', time() - YEAR_IN_SECONDS );
		}
	}

	/** cookie 名稱：帶網站雜湊，同一個網域下的兩個站不會互相蓋掉。 */
	public static function cookie_name( string $what ): string {
		return 'ys_am_2fa_' . $what . '_' . ( defined( 'COOKIEHASH' ) ? COOKIEHASH : md5( (string) get_option( 'siteurl', '' ) ) );
	}

	public static function server( string $key ): string {
		$value = $_SERVER[ $key ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 只拿來比對，輸出時各自跳脫
		return is_string( $value ) ? $value : '';
	}
}
