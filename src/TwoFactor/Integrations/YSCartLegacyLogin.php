<?php
/**
 * YS CART 登入介面的版本是 0 或 1 時的銜接（v1.13.0）。
 *
 * 這些版本不知道有第二步：登入被攔下來時，它一律回「帳號或密碼錯誤」；換權杖只比對密碼，不經過登入檢查。
 * 這裡做三件事：
 * - 密碼真的對了、只差第二步時，把回應換成看得懂的訊息。密碼錯、沒開兩步驟的人，回應一個位元組都不動，
 *   不然就能用回應的差別試出誰開了兩步驟、猜的密碼對不對。
 * - 換權杖：在密碼比對的結果上擋；續期：發出來的那一組馬上作廢。
 * - 社群登入：告訴登入檢查這次是社群登入，以及登入後要回哪一頁、購物車是哪一台。
 *
 * 只在那幾個網址的請求裡才掛監聽，其他請求什麼都不做。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

use YangSheep\AdminMenu\TwoFactor\YSTwoFactorGate;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;

defined( 'ABSPATH' ) || exit;

final class YSCartLegacyLogin {

	private const BASE = '/ys-ecommerce-headless/v1/auth/';

	/** 網址 => 哪一種。 */
	private const ROUTES = [
		'login'         => 'login',
		'token'         => 'token',
		'token/refresh' => 'refresh',
	];

	/** 真正處理的程式 => 哪一種。 */
	private const HANDLERS = [
		'yangsheep\ecommerce\api\storefront\ysauthcontroller::login'                 => 'login',
		'yangsheep\ecommerce\api\storefront\ysheadlessauthcontroller::issue_token'   => 'token',
		'yangsheep\ecommerce\api\storefront\ysheadlessauthcontroller::refresh_token' => 'refresh',
	];

	/** 挑戰資料裡的記號：這次登入的購物車是哪一台（同一個站可以有好幾台）。 */
	private const CONTEXT_SCOPE = 'ys_cart_scope';

	private const TOKENS       = '\YangSheep\Ecommerce\Security\YSApiToken';
	private const SOCIAL       = 'YangSheep\Ecommerce\Services\Storefront\YSSocialAuthService';
	private const LOGIN_FORM   = 'YangSheep\Ecommerce\Frontend\YSLoginShortcode';
	private const PASSWORD     = 'YangSheep\Ecommerce\Security\YSNativePasswordLogin';
	private const LIMITER      = '\YangSheep\Ecommerce\Security\YSRateLimiter';
	private const SOCIAL_STATE = 'ys_ec_oauth_state_';

	/**
	 * 正在處理的請求。內部轉呼叫會一層包一層，所以是堆疊。
	 *
	 * @var array<int,array{request:\WP_REST_Request,kind:string,matched:array<int,true>,refused:array<int,true>,redirect:string,social:array<string,string>}>
	 */
	private static array $stack = [];

	/** 換頁的登入（登入頁、社群登入）這個請求退過次數了。 */
	private static bool $refunded = false;

	public static function register(): void {
		add_filter( 'rest_request_before_callbacks', [ self::class, 'before' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'after' ], PHP_INT_MAX, 3 );
		add_filter( 'ys_admin_menu_2fa_start_args', [ self::class, 'start_args' ] );
		add_filter( 'ys_admin_menu_2fa_channel', [ self::class, 'channel' ] );
	}

	/* ──────────────────────────────────────────────
	 * 哪些請求要看
	 * ────────────────────────────────────────────── */

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed 原樣交回。
	 */
	public static function before( $response, $handler = null, $request = null ) {
		$kind = $request instanceof \WP_REST_Request ? self::kind( $request, $handler ) : '';
		if ( '' === $kind ) {
			return $response;
		}
		if ( [] === self::$stack ) {
			add_filter( 'check_password', [ self::class, 'on_password' ], PHP_INT_MAX, 4 );
			add_action( 'wp_login_failed', [ self::class, 'on_login_failed' ], 10, 2 );
		}
		self::$stack[] = [
			'request'  => $request,
			'kind'     => $kind,
			'matched'  => [],
			'refused'  => [],
			'redirect' => '',
			'social'   => 'social' === $kind ? self::social_state( $request ) : [],
		];
		return $response;
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public static function after( $response, $handler = null, $request = null ) {
		$now = end( self::$stack );
		if ( false === $now || $now['request'] !== $request ) {
			return $response;
		}
		array_pop( self::$stack );
		if ( [] === self::$stack ) {
			remove_filter( 'check_password', [ self::class, 'on_password' ], PHP_INT_MAX );
			remove_action( 'wp_login_failed', [ self::class, 'on_login_failed' ], 10 );
		}
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		if ( 'login' === $now['kind'] && '' !== $now['redirect'] ) {
			return self::required( $response, $now['redirect'], 'login' );
		}
		if ( 'token' === $now['kind'] && [] !== $now['refused'] ) {
			// 呼叫的多半是別的程式，沒有瀏覽器可以轉頁：給登入頁，本人用瀏覽器登入。
			return self::required( $response, YSCartTwoFactor::page( 'login_url' ), 'token_auth' );
		}
		return 'refresh' === $now['kind'] ? self::after_refresh( $response ) : $response;
	}

	/**
	 * 先看 WordPress 對到哪一支程式：同一支程式可以用不同寫法的網址叫到，只比網址會漏。
	 * 認不出程式時（別的外掛把它包起來）才比網址，比法跟 WordPress 一樣寬：不分大小寫、尾端可以多一個換行。
	 *
	 * @param mixed $handler
	 */
	private static function kind( \WP_REST_Request $request, $handler ): string {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			$kind  = self::HANDLERS[ strtolower( ltrim( $class, '\\' ) . '::' . $callback[1] ) ] ?? '';
			if ( '' !== $kind ) {
				return $kind;
			}
		}
		$route = $request->get_route();
		$route = is_string( $route ) ? strtolower( trim( $route ) ) : '';
		if ( 0 !== strpos( $route, self::BASE ) ) {
			return '';
		}
		$path = untrailingslashit( substr( $route, strlen( self::BASE ) ) );
		if ( 'POST' === $request->get_method() ) {
			return self::ROUTES[ $path ] ?? '';
		}
		// 登入介面有版本之後，社群登入自己帶著這些資料（YSCartLogin::current()），不用去翻它存的東西。
		return 0 === YSCartLogin::contract() && 1 === preg_match( '#^social/[a-z0-9_-]+/callback$#D', $path ) ? 'social' : '';
	}

	/* ──────────────────────────────────────────────
	 * 密碼對不對
	 * ────────────────────────────────────────────── */

	/**
	 * 排在最後，看到的是最後的比對結果。登入只記下來；換權杖在這裡擋，因為它只看這個結果就發權杖。
	 *
	 * @param mixed $matches
	 * @param mixed $password
	 * @param mixed $hash
	 * @param mixed $user_id
	 * @return mixed
	 */
	public static function on_password( $matches, #[\SensitiveParameter] $password = '', $hash = '', $user_id = 0 ) {
		$at = array_key_last( self::$stack );
		$id = is_numeric( $user_id ) ? (int) $user_id : 0;
		if ( ! $matches || null === $at || $id < 1 ) { // WordPress 只看是不是假的值
			return $matches;
		}
		self::$stack[ $at ]['matched'][ $id ] = true;
		if ( 'token' !== self::$stack[ $at ]['kind'] ) {
			return $matches;
		}
		$user = get_userdata( $id );
		if ( isset( self::$stack[ $at ]['refused'][ $id ] ) || ( $user instanceof \WP_User && '' !== YSTwoFactorGate::ask( $user, 'token' ) ) ) {
			self::$stack[ $at ]['refused'][ $id ] = true;
			return false;
		}
		return $matches;
	}

	/**
	 * YS CART 會把原因丟掉，只有這裡看得到登入檢查回的是什麼。
	 *
	 * @param mixed $username
	 * @param mixed $error
	 */
	public static function on_login_failed( $username, $error = null ): void {
		$at = array_key_last( self::$stack );
		if ( null === $at || 'login' !== self::$stack[ $at ]['kind'] || ! is_wp_error( $error ) || YSTwoFactorGate::REQUIRED !== $error->get_error_code() ) {
			return;
		}
		// 別的外掛也可以不靠密碼就認出一個人；要這個人的密碼在這個請求裡真的對過，才可以說「只差第二步」。
		$asked = array_filter( array_keys( self::$stack[ $at ]['matched'] ), [ YSTwoFactorGate::class, 'was_asked' ] );
		if ( [] === $asked ) {
			return;
		}
		$data = $error->get_error_data();
		$to   = is_array( $data ) && is_string( $data['redirect_to'] ?? null ) ? $data['redirect_to'] : '';

		self::$stack[ $at ]['redirect'] = '' !== $to ? $to : YSCartTwoFactor::page( 'login_url' );
	}

	/** 狀態碼（401）、標頭、時間戳都留著原本的，只換代碼、訊息與資料。 @param string $counted YS CART 把這次算在哪一種次數。 */
	private static function required( \WP_REST_Response $response, string $redirect_to, string $counted ): \WP_REST_Response {
		$body = $response->get_data();
		if ( ! is_array( $body ) || ! empty( $body['success'] ) ) {
			return $response;
		}
		$body['code']    = YSTwoFactorGate::REQUIRED;
		$body['message'] = __( '這個帳號開了兩步驟登入，請從網站的登入頁登入。', 'ys-admin-menu' );
		$body['data']    = [ 'redirect_to' => $redirect_to ];
		$response->set_data( $body );
		self::refund( $counted );
		return $response;
	}

	/**
	 * YS CART 一收到登入就先算一次次數，成功才退回。只差第二步的登入走不到退回那一行，開了兩步驟的人正常登入幾次
	 * 就會被擋。照它自己的做法只退這一次，之前輸錯的次數不動；店家關掉次數限制時它沒有算，也就不退。
	 */
	private static function refund( string $counted ): void {
		if ( ! is_callable( [ self::LIMITER, 'refund_attempt' ] ) ) {
			return;
		}
		try {
			if ( call_user_func( [ self::LIMITER, 'is_enabled' ] ) ) {
				call_user_func( [ self::LIMITER, 'refund_attempt' ], $counted, [ 'allowed' => true, 'attempts' => 1, 'ip' => call_user_func( [ self::LIMITER, 'get_client_ip' ] ) ] );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // 退不回去只是多算一次，不可以讓登入壞掉。
		}
	}

	/** 換頁的登入開始第二步時就會結束請求，等不到後面，要在這時候退；登入檢查跑了幾次都只退一次。 */
	private static function refund_page( string $counted ): void {
		if ( ! self::$refunded ) {
			self::$refunded = true;
			self::refund( $counted );
		}
	}

	/**
	 * 續期不經過任何檢查：開兩步驟之前換到的權杖可以一直續下去。發出來了才知道是誰的，所以發完馬上作廢，
	 * 回應跟權杖過期時一樣，用權杖的程式會照原本的流程請他重新登入。
	 */
	private static function after_refresh( \WP_REST_Response $response ): \WP_REST_Response {
		$body   = $response->get_data();
		$tokens = is_array( $body ) && ! empty( $body['success'] ) && is_array( $body['data'] ?? null ) ? $body['data'] : [];
		$access = is_string( $tokens['access_token'] ?? null ) ? $tokens['access_token'] : '';
		if ( '' === $access || ! is_callable( [ self::TOKENS, 'get_instance' ] ) ) {
			return $response;
		}
		$store = call_user_func( [ self::TOKENS, 'get_instance' ] );
		$user  = get_userdata( (int) $store->validate( $access ) );
		if ( ! $user instanceof \WP_User || '' === YSTwoFactorPolicy::demand( $user ) ) {
			return $response;
		}
		$store->revoke( $access );
		if ( is_string( $tokens['refresh_token'] ?? null ) ) {
			$store->revoke( $tokens['refresh_token'] );
		}
		$body['success'] = false;
		$body['code']    = 'invalid_refresh_token';
		$body['message'] = 'Refresh token 無效或已過期';
		$body['data']    = null;
		$response->set_data( $body );
		$response->set_status( 401 );
		return $response;
	}

	/* ──────────────────────────────────────────────
	 * 登入後要回哪裡、購物車是哪一台
	 * ────────────────────────────────────────────── */

	/** @param mixed $channel @return mixed */
	public static function channel( $channel ) {
		return YSSocialLogins::inside( self::SOCIAL, 'login_user' ) ? 'social' : $channel;
	}

	/**
	 * @param mixed $args
	 * @return mixed
	 */
	public static function start_args( $args ) {
		// 新版的社群登入有自己的資料（YSCartLogin::current()），登入檢查會照那一份，這裡不插手。
		if ( ! is_array( $args ) || null !== YSCartLogin::current() ) {
			return $args;
		}
		$now    = end( self::$stack );
		$social = YSSocialLogins::inside( self::SOCIAL, 'login_user' );
		if ( $social ) {
			self::refund_page( 'social_login' );
		}
		if ( false !== $now && 'social' === $now['kind'] && [] !== $now['social'] ) {
			return self::with( $args, $now['social']['return_to'], $now['social']['return_to'], true, $now['social']['cart_scope'] );
		}
		if ( $social ) {
			return self::with( $args, YSCartTwoFactor::page( 'dashboard_url' ), YSCartTwoFactor::page( 'login_url' ), true );
		}
		if ( false !== $now && 'login' === $now['kind'] ) {
			// 彈窗登入：回到他按登入的那一頁。
			$from = wp_validate_redirect( (string) wp_get_raw_referer(), YSCartTwoFactor::page( 'dashboard_url' ) );
			return self::with( $args, $from, $from, ! empty( $now['request']->get_param( 'remember' ) ) );
		}
		$form = YSSocialLogins::inside( self::LOGIN_FORM, 'handle_login' );
		if ( $form ) {
			self::refund_page( 'login' );
		}
		if ( $form || YSSocialLogins::inside( self::PASSWORD, 'sign_on' ) ) {
			// 登入頁：登入後再打開同一頁，YS CART 會照網址上的情境帶去原本要去的地方，那些規則不在這裡再寫一份。
			$here     = self::current_url();
			$checkout = is_callable( [ '\YangSheep\Ecommerce\Services\Setup\YSPageResolver', 'checkout_return_url' ] )
				? (string) call_user_func( [ '\YangSheep\Ecommerce\Services\Setup\YSPageResolver', 'checkout_return_url' ], $_GET ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- YS CART 自己驗證這些參數。
				: '';
			return self::with( $args, $here, '' !== $checkout ? $checkout : $here, ! empty( $_POST['remember'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 走到這裡 YS CART 已經驗過。
		}
		return $args;
	}

	/** YS CART 用 wp_login 合併購物車，合併哪一台看這個過濾器；要跟開始登入時同一台。 @param array<string,mixed> $context */
	public static function restore_cart_scope( array $context ): void {
		$scope = $context[ self::CONTEXT_SCOPE ] ?? 'default';
		if ( ! self::is_scope( $scope ) || 'default' === $scope ) {
			return;
		}
		add_filter( 'ys_ec_cart_key_scope', static fn( $current ) => 'default' === $current ? $scope : $current, 1 );
	}

	/** @param array<string,mixed> $args @return array<string,mixed> */
	private static function with( array $args, string $to, string $cancel, bool $remember, string $scope = '' ): array {
		$scope   = '' !== $scope ? $scope : apply_filters( 'ys_ec_cart_key_scope', 'default' );
		$context = (array) ( $args['context'] ?? [] );
		if ( self::is_scope( $scope ) && 'default' !== $scope ) {
			$context[ self::CONTEXT_SCOPE ] = $scope;
		}
		return array_merge( $args, [ 'shell' => 'front', 'redirect_to' => $to, 'cancel_to' => $cancel, 'remember' => $remember, 'context' => $context ] );
	}

	/** @param mixed $scope */
	private static function is_scope( $scope ): bool {
		return is_string( $scope ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/D', $scope );
	}

	/**
	 * 社群網站帶回來的 state 對應到開始登入時記下的資料。YS CART 用過就刪，要在它動手之前先看。
	 * 這幾個版本已經固定，讀法不會再變；讀不到就回會員中心。
	 *
	 * @return array<string,string>
	 */
	private static function social_state( \WP_REST_Request $request ): array {
		$state = $request->get_param( 'state' );
		$saved = is_string( $state ) && '' !== trim( $state ) ? get_transient( self::SOCIAL_STATE . hash( 'sha256', trim( $state ) ) ) : false;
		if ( ! is_array( $saved ) || 'login' !== ( $saved['mode'] ?? '' ) ) {
			return [];
		}
		$to = is_string( $saved['return_to'] ?? null ) ? $saved['return_to'] : '';
		return [
			'return_to'  => wp_validate_redirect( $to, YSCartTwoFactor::page( 'dashboard_url' ) ),
			'cart_scope' => self::is_scope( $saved['cart_scope'] ?? '' ) ? $saved['cart_scope'] : 'default',
		];
	}

	private static function current_url(): string {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		return wp_validate_redirect( ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $path, YSCartTwoFactor::page( 'login_url' ) );
	}
}
