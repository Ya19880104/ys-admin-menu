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
 * 登入檢查自己出錯時也一樣：密碼真的對過才說「檢查暫時有問題」；換權杖不發，續期發出來的不交出去。
 *
 * 只在那幾個網址、還有送出 YS CART 登入頁的請求裡才掛監聽，其他請求什麼都不做。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

use YangSheep\AdminMenu\TwoFactor\YSTwoFactorGate;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;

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

	/** YS CART 登入頁的短碼，還有它不管什麼原因都印的那一句。 */
	private const PAGE_TAG   = 'ys_ec_login';
	private const PAGE_WRONG = '帳號或密碼錯誤，請重新輸入。';

	/**
	 * 正在處理的請求。內部轉呼叫會一層包一層，所以是堆疊。登入頁（換頁送出）不是 REST 請求，request 是 null。
	 *
	 * refused 是換權杖不給的人、code 是登入為什麼沒過：都是登入檢查的代碼（REQUIRED、UNAVAILABLE）。
	 *
	 * @var array<int,array{request:null|\WP_REST_Request,kind:string,matched:array<int,true>,refused:array<int,string>,code:string,redirect:string,social:array<string,string>}>
	 */
	private static array $stack = [];

	/** 換頁的登入（登入頁、社群登入）這個請求退過次數了。 */
	private static bool $refunded = false;

	public static function register(): void {
		add_filter( 'rest_request_before_callbacks', [ self::class, 'before' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'after' ], PHP_INT_MAX, 3 );
		add_filter( 'ys_admin_menu_2fa_start_args', [ self::class, 'start_args' ] );
		add_filter( 'ys_admin_menu_2fa_channel', [ self::class, 'channel' ] );
		// 這兩個欄位是 YS CART 分辨登入表單與註冊表單用的；這裡只看有沒有，不用裡面的內容。
		if ( isset( $_POST['ys_ec_login_nonce'] ) && ! isset( $_POST['ys_ec_register_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			self::push( null, 'page' );
		}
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
		if ( '' !== $kind ) {
			// 當初記下的資料讀不到時就當成沒有：登入後回會員中心。
			self::push( $request, $kind, 'social' === $kind ? YSTwoFactorTrouble::attempt( static fn(): array => self::social_state( $request ), [] ) : [] );
		}
		return $response;
	}

	/** @param array<string,string> $social */
	private static function push( ?\WP_REST_Request $request, string $kind, array $social = [] ): void {
		if ( [] === self::$stack ) {
			add_filter( 'check_password', [ self::class, 'on_password' ], PHP_INT_MAX, 4 );
			add_action( 'wp_login_failed', [ self::class, 'on_login_failed' ], 10, 2 );
		}
		self::$stack[] = [
			'request'  => $request,
			'kind'     => $kind,
			'matched'  => [],
			'refused'  => [],
			'code'     => '',
			'redirect' => '',
			'social'   => $social,
		];
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public static function after( $response, $handler = null, $request = null ) {
		$now = end( self::$stack );
		if ( false === $now || null === $now['request'] || $now['request'] !== $request ) {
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
		if ( 'login' === $now['kind'] ) {
			return self::after_login( $response, $now['code'], $now['redirect'] );
		}
		if ( 'token' === $now['kind'] && [] !== $now['refused'] ) {
			// 呼叫的多半是別的程式，沒有瀏覽器可以轉頁：給登入頁，本人用瀏覽器登入。
			return in_array( YSTwoFactorGate::UNAVAILABLE, $now['refused'], true )
				? self::refuse( $response, YSTwoFactorGate::UNAVAILABLE, '', 'token_auth' )
				: self::refuse( $response, YSTwoFactorGate::REQUIRED, self::login_page(), 'token_auth' );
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
		// 版本問不出來就當成不是：這裡只用來記得登入後回哪一頁，要不要擋由登入檢查決定。
		return 1 === preg_match( '#^social/[a-z0-9_-]+/callback$#D', $path ) && 0 === YSTwoFactorTrouble::attempt( static fn(): int => YSCartLogin::contract() ) ? 'social' : '';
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
		$why = self::$stack[ $at ]['refused'][ $id ] ?? self::refusal( $id );
		if ( '' === $why ) {
			return $matches;
		}
		self::$stack[ $at ]['refused'][ $id ] = $why;
		return false;
	}

	/** 密碼對了，這個人為什麼還不能換權杖；可以換就是空字串。查不到這個人、問不出來就不給。 */
	private static function refusal( int $user_id ): string {
		return YSTwoFactorTrouble::attempt(
			static function () use ( $user_id ): string {
				$user = get_userdata( $user_id );
				if ( ! $user instanceof \WP_User ) {
					// 密碼才剛對過，一定有這個人。查不到就是出錯了（多半是資料庫），不可以當成「不需要第二步」。
					throw new \UnexpectedValueException( '查不到要換權杖的人' );
				}
				return '' !== YSTwoFactorGate::ask( $user, 'token' ) ? YSTwoFactorGate::REQUIRED : '';
			},
			YSTwoFactorGate::UNAVAILABLE
		);
	}

	/**
	 * YS CART 會把原因丟掉，只有這裡看得到登入檢查回的是什麼。
	 *
	 * @param mixed $username
	 * @param mixed $error
	 */
	public static function on_login_failed( $username, $error = null ): void {
		$at   = array_key_last( self::$stack );
		$code = is_wp_error( $error ) ? $error->get_error_code() : '';
		if ( null === $at || ! in_array( self::$stack[ $at ]['kind'], [ 'login', 'page' ], true ) || ! in_array( $code, [ YSTwoFactorGate::REQUIRED, YSTwoFactorGate::UNAVAILABLE ], true ) ) {
			return;
		}
		// 別的外掛也可以不靠密碼就認出一個人；要這個人的密碼在這個請求裡真的對過，才可以說是第二步的事。
		$his = array_filter(
			array_keys( self::$stack[ $at ]['matched'] ),
			static fn( int $id ): bool => YSTwoFactorGate::was_asked( $id ) || YSTwoFactorGate::failed( $id )
		);
		if ( [] === $his ) {
			return;
		}
		if ( 'page' === self::$stack[ $at ]['kind'] ) {
			// 只差第二步的已經換頁去第二步了。登入頁那個欄位誰都可以多帶、送到別的網址；真的是 YS CART 在處理，才有算過這一次。
			if ( YSTwoFactorGate::UNAVAILABLE === $code && YSSocialLogins::inside( self::LOGIN_FORM, 'handle_login' ) ) {
				self::refund_page( 'login' );
				add_filter( 'do_shortcode_tag', [ self::class, 'page_says' ], 10, 2 );
			}
			return;
		}
		$data = $error->get_error_data();
		$to   = is_array( $data ) && is_string( $data['redirect_to'] ?? null ) ? $data['redirect_to'] : '';

		self::$stack[ $at ]['code']     = $code;
		self::$stack[ $at ]['redirect'] = '' === $to && YSTwoFactorGate::REQUIRED === $code ? self::login_page() : $to;
	}

	/** YS CART 的登入頁對每一種失敗都印「帳號或密碼錯誤」；密碼其實是對的，換成真正的原因。 @param mixed $html @param mixed $tag @return mixed */
	public static function page_says( $html, $tag = '' ) {
		return self::PAGE_TAG === $tag && is_string( $html ) ? str_replace( esc_html( self::PAGE_WRONG ), esc_html( YSTwoFactorTrouble::message() ), $html ) : $html;
	}

	/** YS CART 的登入頁；問不到就給首頁。 */
	private static function login_page(): string {
		return YSTwoFactorTrouble::attempt( static fn(): string => YSCartTwoFactor::page( 'login_url' ) ) ?? home_url( '/' );
	}

	/** @param string $code 登入檢查為什麼沒讓他過；空字串＝不是登入檢查擋的，或密碼沒對過。 */
	private static function after_login( \WP_REST_Response $response, string $code, string $redirect ): \WP_REST_Response {
		$body = $response->get_data();
		if ( is_array( $body ) && ! empty( $body['success'] ) ) {
			// 密碼那一關過了、發登入狀態時檢查才出錯：cookie 沒有送出去，YS CART 不知道，還是回登入成功。
			$user_id = is_array( $body['data'] ?? null ) ? ( $body['data']['user_id'] ?? 0 ) : 0;
			if ( ! is_numeric( $user_id ) || ! YSTwoFactorGate::failed( (int) $user_id ) ) {
				return $response;
			}
			$response->set_data( [ 'success' => false ] + $body );
			$response->set_status( 401 );
			return self::refuse( $response, YSTwoFactorGate::UNAVAILABLE, '', '' ); // 次數 YS CART 自己退過了
		}
		return '' === $code ? $response : self::refuse( $response, $code, $redirect, 'login' );
	}

	/**
	 * 失敗的回應換成真正的原因。狀態碼（401）、標頭、時間戳都留著原本的，只換代碼、訊息與資料。
	 *
	 * @param string $counted YS CART 把這次算在哪一種次數；空字串＝不用退。
	 */
	private static function refuse( \WP_REST_Response $response, string $code, string $redirect_to, string $counted ): \WP_REST_Response {
		$body = $response->get_data();
		if ( ! is_array( $body ) || ! empty( $body['success'] ) ) {
			return $response;
		}
		$text = YSTwoFactorGate::REQUIRED === $code ? YSTwoFactorTrouble::attempt( static fn(): string => YSTwoFactorGate::message() ) : null;

		$body['code']    = null === $text ? YSTwoFactorGate::UNAVAILABLE : $code;
		$body['message'] = $text ?? YSTwoFactorTrouble::message();
		$body['data']    = null === $text ? null : [ 'redirect_to' => $redirect_to ];
		$response->set_data( $body );
		if ( '' !== $counted ) {
			self::refund( $counted );
		}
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
		$store = static fn() => call_user_func( [ self::TOKENS, 'get_instance' ] );
		$owes  = YSTwoFactorTrouble::attempt(
			static function () use ( $store, $access ): bool {
				$owner = $store()->validate( $access );
				$user  = is_numeric( $owner ) ? get_userdata( (int) $owner ) : false;
				if ( ! $user instanceof \WP_User ) {
					// 剛發出來的權杖一定有主人。查不到就是出錯了（多半是資料庫），不可以當成「不需要第二步」。
					throw new \UnexpectedValueException( '查不出新權杖是誰的' );
				}
				return '' !== YSTwoFactorPolicy::demand( $user );
			},
			true // 問不出是誰的、要不要第二步：不給
		);
		if ( ! $owes ) {
			return $response;
		}
		// 作廢不了的也不交出去：沒有人拿到，就沒有人能用。
		foreach ( [ $access, $tokens['refresh_token'] ?? null ] as $token ) {
			if ( is_string( $token ) ) {
				YSTwoFactorTrouble::attempt( static fn() => $store()->revoke( $token ) );
			}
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
