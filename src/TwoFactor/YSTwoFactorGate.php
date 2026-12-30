<?php
/**
 * 兩步驟登入的三道檢查（v1.13.0）。
 *
 * 1. authenticate 最後一關：密碼正確之後才攔，換到第二步。
 * 2. send_auth_cookies：發登入狀態的最後一關。社群登入、WooCommerce 重設密碼、其他外掛直接發 cookie 的都在這裡攔到。
 * 3. 每次登入的標記：開啟功能之前就登入的後台帳號，進後台時補驗一次。
 *
 * 密碼不對的時候這裡什麼都不做：回應、時間、cookie 都看不出這個帳號有沒有開兩步驟。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Login\YSAuthGate;
use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\Integrations\YSCartLogin;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorGate {

	/** 第一道與第二道攔下時的錯誤代碼。 */
	public const REQUIRED = 'second_step_required';

	/** 第二步開不起來（資料庫與暫存都寫不進去）：擋下，不放行。 */
	public const UNAVAILABLE = 'second_step_unavailable';

	/** @var array<int,string> 這個請求問過誰、答案是什麼。 */
	private static array $asked = [];

	/** @var array<int,string> 這個請求裡誰用什麼方式通過。 */
	private static array $granted = [];

	/** @var array<int,array<string,mixed>> 沿用原本標記的人：原本的標記。 */
	private static array $carried = [];

	/** @var array<int,bool> 這個請求剛註冊的帳號。 */
	private static array $created = [];

	/** @var array<int,bool> 這個請求用應用程式密碼通過的帳號。 */
	private static array $app_password = [];

	/**
	 * 這個請求進來時，瀏覽器帶著誰的登入狀態（每個人一把）。
	 *
	 * 登入 cookie 有兩把：後台那一把與 logged_in 那一把，有一把有效 WordPress 就認人；瀏覽器可以只帶一把，兩把也可能是不同人的。
	 * 改密碼、切換帳號的程式會在發新 cookie 之前先把舊的登入狀態刪掉，到時候就讀不到標記了，所以在 WordPress 認出 cookie 的那一刻先記下來。
	 *
	 * @var array<int,array{token:string,mark:null|array<string,mixed>}>
	 */
	private static array $origins = [];

	/** 瀏覽器帶來的 cookie 都看過了，之後不再收：有外掛會把剛發的 cookie 寫回 $_COOKIE，那不是「本來就登入著」。 */
	private static bool $looked = false;

	/** 這個請求進來時，WordPress 認定的是誰（用 cookie 登入的）。 */
	private static int $entered = 0;

	/** 這個請求進來時，WordPress 認定的是誰（不管用什麼登入的）。 */
	private static int $arrived = 0;

	/** WordPress 6.2 以前，send_auth_cookies 不會說是誰；由早一步的 set_logged_in_cookie 記下。 @var null|array{0:int,1:string,2:int} */
	private static ?array $issuing = null;

	/** 這個請求帶的登入狀態還欠第二步，先當成沒登入。 */
	private static bool $held = false;

	/** 掛三道檢查。 */
	public static function register(): void {
		self::reset();

		add_filter( 'authenticate', [ self::class, 'move_last' ], 0 );
		add_filter( 'authenticate', [ self::class, 'check_password' ], PHP_INT_MAX, 3 );
		add_action( 'application_password_did_authenticate', [ self::class, 'note_app_password' ] );
		add_filter( 'xmlrpc_login_error', [ self::class, 'xmlrpc_error' ], 10, 2 );

		add_action( 'user_register', [ self::class, 'note_created' ], 0 );
		add_action( 'auth_cookie_valid', [ self::class, 'note_origin' ], 0, 2 );
		add_action( 'set_logged_in_cookie', [ self::class, 'note_issuing' ], PHP_INT_MAX, 6 );
		add_filter( 'attach_session_information', [ self::class, 'attach_mark' ], PHP_INT_MAX, 2 );
		add_filter( 'send_auth_cookies', [ self::class, 'check_cookie' ], PHP_INT_MAX, 6 );

		add_action( 'init', [ self::class, 'check_session' ], PHP_INT_MIN );
		add_filter( 'rest_authentication_errors', [ self::class, 'check_rest' ], PHP_INT_MAX );
	}

	/** 清掉這個請求記住的（常駐行程的下一個請求、測試用）。 */
	public static function reset(): void {
		self::$asked        = [];
		self::$granted      = [];
		self::$carried      = [];
		self::$created      = [];
		self::$app_password = [];
		self::$origins      = [];
		self::$looked       = false;
		self::$entered      = 0;
		self::$arrived      = 0;
		self::$issuing      = null;
		self::$held         = false;
		YSTwoFactorChallenge::reset();
	}

	/* ─────────────────────────── 共用的問與答 ─────────────────────────── */

	/**
	 * 這個人這次登入要不要第二步。看規則與狀態、信任的裝置、一次放行、社群登入的規則，並記下「這個請求問過這個人」。
	 *
	 * 同一個請求對同一個人只算一次：一次放行不會被用掉兩次，兩道檢查的答案也不會不同。
	 * 先只看使用者資料，不需要第二步的人不碰自己的資料表。
	 *
	 * @param string $channel password（預設）、social、passkey、token、phone。
	 * @return string '' 不用；verify 要驗證；setup 要先確認身分再設定。
	 */
	public static function ask( \WP_User $user, string $channel = 'password' ): string {
		$user_id = (int) $user->ID;
		if ( $user_id < 1 || '' !== self::granted( $user_id ) ) {
			return '';
		}
		if ( isset( self::$asked[ $user_id ] ) ) {
			return self::$asked[ $user_id ];
		}
		$need = isset( self::$created[ $user_id ] ) ? '' : YSTwoFactorPolicy::demand( $user );
		if ( 'verify' === $need && 'social' === $channel && YSTwoFactorPolicy::social_skips( $user ) ) {
			$need = '';
		} elseif ( 'verify' === $need && YSTwoFactorDevices::trusted( $user ) ) {
			self::grant( $user_id, 'device' );
			$need = '';
		} elseif ( '' !== $need && YSTwoFactorUser::take_allow_once( $user_id ) ) {
			self::grant( $user_id, 'allow' );
			$need = '';
		}
		self::$asked[ $user_id ] = $need;
		return $need;
	}

	/** 這個請求有沒有問過這個人。 */
	public static function was_asked( int $user_id ): bool {
		return isset( self::$asked[ $user_id ] );
	}

	/**
	 * 這個請求裡，這個人需要第二步而還沒通過。
	 * 別的外掛可能不管 cookie 有沒有送出去就觸發 wp_login；要分辨是不是真的登入成功時看這裡。
	 */
	public static function owes( int $user_id ): bool {
		return '' !== ( self::$asked[ $user_id ] ?? '' ) && '' === self::granted( $user_id );
	}

	/**
	 * 這個請求裡，這個人已經通過第二步：接下來發的登入狀態放行，並加上標記。
	 *
	 * @param string $method totp、passkey、email、backup、device（信任的裝置）、allow（一次放行）、carry（沿用原本的標記）。
	 */
	public static function grant( int $user_id, string $method ): void {
		if ( $user_id > 0 && '' !== $method ) {
			self::$granted[ $user_id ] = $method;
		}
	}

	/** 這個請求裡這個人用什麼方式通過；沒有就是空字串。 */
	public static function granted( int $user_id ): string {
		return self::$granted[ $user_id ] ?? '';
	}

	/** 攔下時給人看的話。三種登入入口用同一句。 */
	public static function message(): string {
		return __( '這個帳號開了兩步驟登入，請從網站的登入頁登入。', 'ys-admin-menu' );
	}

	public static function unavailable_message(): string {
		return __( '現在沒辦法進行第二步驗證（網站的資料庫寫不進去），所以先不讓你登入。請過幾分鐘再試；一直不行時，請主機商檢查資料庫。', 'ys-admin-menu' );
	}

	/* ─────────────────────────── 第一道：密碼正確之後 ─────────────────────────── */

	/**
	 * authenticate 0：把自己搬到 PHP_INT_MAX 的最後面。
	 * YS CART 也有一個掛在 PHP_INT_MAX、收到登入成功才把這次從登入次數裡退回去；排在它前面的話，每次正常登入都會被它扣一次。
	 *
	 * @param mixed $user
	 * @return mixed
	 */
	public static function move_last( $user ) {
		remove_filter( 'authenticate', [ self::class, 'check_password' ], PHP_INT_MAX );
		add_filter( 'authenticate', [ self::class, 'check_password' ], PHP_INT_MAX, 3 );
		return $user;
	}

	/**
	 * authenticate PHP_INT_MAX。
	 *
	 * @param mixed $user
	 * @param mixed $username
	 * @param mixed $password
	 * @return mixed
	 */
	public static function check_password( $user, $username = '', #[\SensitiveParameter] $password = '' ) {
		if ( ! $user instanceof \WP_User || $user->ID < 1 || YSAuthGate::is_closed() || YSTwoFactorRequest::is_background() ) {
			return $user;
		}
		$user_id = (int) $user->ID;
		if ( '' !== self::granted( $user_id ) || isset( self::$app_password[ $user_id ] ) ) {
			return $user;
		}
		$cart = YSCartLogin::current();
		if ( null !== $cart && YSCartLogin::contract() >= 2 ) {
			return $user; // 由 YS CART 來問第二步，這裡讓位。
		}

		// 本來就登入著的人（打開 wp-login.php、別的外掛請他再打一次密碼）。
		$origin = null === $cart ? self::origin( $user_id ) : null;
		if ( null !== $origin && null !== $origin['mark'] ) {
			return $user;
		}
		$by_session = null !== $origin && ( ! is_string( $password ) || '' === $password );
		if ( $by_session && ! YSStaff::is( $user ) ) {
			return $user; // 一般會員登入之後才設定兩步驟的，不補問。
		}

		$channel = self::channel( $user, $cart );
		$need    = self::ask( $user, $channel );
		if ( '' === $need ) {
			return $user;
		}
		if ( YSTwoFactorRequest::is_xmlrpc() || self::is_basic_auth( $username ) ) {
			return new \WP_Error( self::REQUIRED, __( '這個帳號開了兩步驟登入，這裡請改用應用程式密碼（後台「個人資料」可以建立）。', 'ys-admin-menu' ) );
		}

		$started = self::start( $user, $need, $channel, $by_session ? 'session' : 'password', $cart, [] );
		if ( null === $started ) {
			return new \WP_Error( self::UNAVAILABLE, self::unavailable_message() );
		}
		// YS CART 正在處理的登入由它自己轉頁：它手上還有鎖要放、有自己的錯誤要記。
		if ( null === $cart && YSTwoFactorRequest::is_navigation() && ! headers_sent() ) {
			self::go( $started['redirect_to'] );
		}
		if ( null === $cart && YSTwoFactorRequest::is_blocksy_popup() ) {
			nocache_headers();
			wp_send_json_success( [ 'html' => '', 'redirect_to' => $started['redirect_to'] ] ); // 彈窗照這個網址換頁
		}
		return new \WP_Error( self::REQUIRED, self::message(), [ 'redirect_to' => $started['redirect_to'] ] );
	}

	/** 用應用程式密碼通過的不問第二步：它本來就是給程式用的另一組密碼。 @param mixed $user */
	public static function note_app_password( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::$app_password[ (int) $user->ID ] = true;
		}
	}

	/** XML-RPC 一律回「帳號或密碼錯誤」；密碼其實是對的，要說清楚該怎麼做。 @param mixed $error @param mixed $user @return mixed */
	public static function xmlrpc_error( $error, $user = null ) {
		if ( $user instanceof \WP_Error && self::REQUIRED === $user->get_error_code() && class_exists( '\IXR_Error' ) ) {
			return new \IXR_Error( 403, $user->get_error_message() );
		}
		return $error;
	}

	/* ─────────────────────────── 第二道：發登入狀態 ─────────────────────────── */

	/** @param mixed $user_id */
	public static function note_created( $user_id ): void {
		self::$created[ (int) $user_id ] = true;
	}

	/** auth_cookie_valid：記下這個請求進來時的登入狀態。只收瀏覽器自己帶來的，別的外掛拿其他 cookie 來驗的不算。 @param mixed $cookie @param mixed $user */
	public static function note_origin( $cookie, $user = null ): void {
		if ( self::$looked || ! $user instanceof \WP_User || isset( self::$origins[ (int) $user->ID ] ) || ! is_array( $cookie ) ) {
			return;
		}
		$token = (string) ( $cookie['token'] ?? '' );
		foreach ( '' === $token ? [] : [ 'logged_in', 'secure_auth', 'auth' ] as $scheme ) {
			$carried = wp_parse_auth_cookie( '', $scheme );
			if ( is_array( $carried ) && hash_equals( (string) $carried['token'], $token ) ) {
				self::$origins[ (int) $user->ID ] = [ 'token' => $token, 'mark' => self::read_mark( (int) $user->ID, $token ) ];
				return;
			}
		}
	}

	/** @param mixed $cookie @param mixed $expire @param mixed $expiration @param mixed $user_id @param mixed $scheme @param mixed $token */
	public static function note_issuing( #[\SensitiveParameter] $cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', #[\SensitiveParameter] $token = '' ): void {
		self::$issuing = [ (int) $user_id, (string) $token, (int) $expire ];
	}

	/** 通過第二步的人，新建的登入狀態加上標記。 @param mixed $session @param mixed $user_id @return mixed */
	public static function attach_mark( $session, $user_id = 0 ) {
		self::look(); // 新的登入狀態還沒有編號，現在看到的 cookie 一定是瀏覽器帶來的。
		$mark = self::mark_for( (int) $user_id );
		if ( is_array( $session ) && null !== $mark ) {
			$session[ YSTwoFactor::SESSION_KEY ] = $mark;
		}
		return $session;
	}

	/**
	 * send_auth_cookies：回 false 就不送出 cookie。
	 *
	 * @param mixed $send
	 * @param mixed $expire
	 * @param mixed $expiration
	 * @param mixed $user_id    清除 cookie 時是 0；WordPress 6.2 以前不會給（null）。
	 * @param mixed $scheme
	 * @param mixed $token
	 * @return mixed
	 */
	public static function check_cookie( $send, $expire = 0, $expiration = 0, $user_id = null, $scheme = '', #[\SensitiveParameter] $token = '' ) {
		$issuing       = self::$issuing ?? [ 0, '', 0 ];
		self::$issuing = null;
		if ( null === $user_id ) {
			[ $user_id, $token, $expire ] = $issuing;
		}
		$user_id = (int) $user_id;
		$token   = (string) $token;
		if ( ! $send || $user_id < 1 || YSTwoFactorRequest::is_cli() ) {
			return $send;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return $send;
		}
		if ( '' !== self::granted( $user_id ) ) {
			self::ensure_mark( $user_id, $token );
			return $send;
		}
		if ( null !== self::read_mark( $user_id, $token ) || isset( self::$created[ $user_id ] ) ) {
			return $send;
		}

		$cart   = YSCartLogin::current();
		$cart   = null !== $cart && in_array( $cart['user_id'], [ 0, $user_id ], true ) ? $cart : null;
		$origin = self::origin( $user_id );
		if ( null !== $origin && null !== $origin['mark'] ) {
			// 同一個人換一把登入狀態（改密碼、延長登入）：原本怎麼通過的照抄。
			self::carry( $user_id, $origin['mark'], $token );
			return $send;
		}
		if ( null !== $cart && self::is_vouched( $user_id, $cart['channel'], $cart['new_account'] ) ) {
			return $send;
		}
		if ( null !== $origin && ! YSStaff::is( $user ) ) {
			return $send; // 一般會員本來就登入著、沒有標記：不補問。
		}
		$switched = null === $origin ? self::switched_mark( $user_id ) : null;
		if ( null !== $switched ) {
			self::carry( $user_id, $switched, $token );
			return $send;
		}

		$channel = self::channel( $user, $cart );
		$need    = self::ask( $user, $channel );
		if ( '' === $need ) {
			self::ensure_mark( $user_id, $token );
			return $send;
		}
		return self::block_cookie( $user, $need, $channel, $cart, $token, (int) $expire > 0 );
	}

	/**
	 * YS CART 說不用問第二步的兩種：登入著的人改自己的密碼、剛註冊的新帳號。
	 * 照它說的，但看得出不是的不算：忘記密碼之後自動登入的不是改密碼，設定過兩步驟的不是新帳號。
	 */
	public static function is_vouched( int $user_id, string $channel, bool $new_account ): bool {
		return 'password_change' === $channel ? self::$arrived === $user_id : $new_account && ! YSTwoFactorUser::is_configured( $user_id );
	}

	/** 擋下：剛建的登入狀態一定要刪掉，不然只是 cookie 沒送出去，那一把還是有效的。 @param null|array<string,mixed> $cart */
	private static function block_cookie( \WP_User $user, string $need, string $channel, ?array $cart, #[\SensitiveParameter] string $token, bool $remember ): bool {
		$user_id = (int) $user->ID;
		if ( '' !== $token && $token !== ( self::origin( $user_id )['token'] ?? '' ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy( $token );
		}
		if ( YSTwoFactorRequest::is_background() ) {
			return false; // 排程：沒有人在等第二步，不開挑戰。工作本身照常做完，只是不送出 cookie。
		}
		$leave = YSCartLogin::current() === null && YSTwoFactorRequest::is_navigation() && ! headers_sent();
		if ( $leave ) {
			/**
			 * 擋下時要不要當場轉到第二步頁、結束這個請求。預設要：後面的程式以為登入成功了，會接著搬購物車、寄通知。
			 * 回 false 時讓它做完（例如 WooCommerce 重設密碼之後還要寄「密碼已變更」），下一次換頁再帶去第二步頁。
			 *
			 * @param bool     $leave
			 * @param \WP_User $user
			 */
			$leave = false !== apply_filters( 'ys_admin_menu_2fa_interrupt', true, $user );
		}
		$started = self::start( $user, $need, $channel, 'cookie', $cart, [ 'remember' => $remember, 'pending' => ! $leave ] );
		if ( $leave ) {
			if ( null === $started ) {
				self::stop( self::unavailable_message(), 503 );
			}
			self::go( $started['redirect_to'] );
		}
		// 有外掛會在發 cookie 之前就先把目前使用者換成這個人；沒登入成功就要換回來，後面的程式才不會當他登入了。
		// 原本登入的人自己也還欠第二步時，換回「沒登入」。
		if ( get_current_user_id() === $user_id ) {
			$before = self::$held ? null : self::session_user();
			wp_set_current_user( null === $before ? 0 : (int) $before->ID );
		}
		return false;
	}

	/* ─────────────────────────── 第三道：已經登入的後台帳號 ─────────────────────────── */

	/**
	 * init 最早：後台帳號的登入狀態沒有標記、而規則要第二步時，先補驗。
	 *
	 * 沒有轉頁、也沒有結束的每一種情況都要當成沒登入：其他外掛在任何網址都會處理送來的表單，留著身分等於沒擋。
	 */
	public static function check_session(): void {
		if ( YSTwoFactorRequest::is_cli() || wp_installing() ) {
			return;
		}
		$user          = wp_get_current_user();
		self::$arrived = (int) $user->ID;
		if ( $user->ID < 1 ) {
			self::resume_interrupted();
			return;
		}
		self::$entered = null === self::origin( (int) $user->ID ) ? 0 : (int) $user->ID;
		if ( ! self::session_owes( $user ) ) {
			return;
		}
		if ( YSTwoFactorRequest::is_background() || YSTwoFactorRequest::is_rest() || YSTwoFactorRequest::is_xmlrpc() ) {
			self::hold(); // REST 帶了驗證碼的，由 check_rest() 說明原因。
			return;
		}
		if ( YSTwoFactorRequest::on_login_page() || YSTwoFactorLogin::on_front_shell() ) {
			// 登入頁與第二步頁不轉（會繞圈），但其他外掛會在每個網址處理送來的表單：補驗之前當成沒登入。
			self::hold();
			// 登出要照常：核心真的要做登出的前一刻才把人換回來，它要用這個人核對驗證碼。
			$user_id = (int) $user->ID;
			add_action(
				'login_form_logout',
				static function () use ( $user_id ): void {
					wp_set_current_user( $user_id );
				},
				PHP_INT_MAX
			);
			return;
		}
		$message = __( '請先完成兩步驟驗證，再繼續操作。', 'ys-admin-menu' );
		if ( is_admin() && wp_doing_ajax() ) {
			if ( 'heartbeat' === ( $_REQUEST['action'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看是哪一個動作
				self::hold(); // 核心會跳出登入小視窗，在裡面補驗；寫到一半的文章不會不見。
				return;
			}
			nocache_headers();
			wp_send_json_error( [ 'code' => self::REQUIRED, 'message' => $message, 'redirect_to' => YSTwoFactorLogin::url( 'front' ) ], 403 );
		}
		if ( ! YSTwoFactorRequest::is_navigation() || headers_sent() ) {
			if ( is_admin() ) {
				self::stop( $message, 403 );
			}
			self::hold(); // 前台的背景請求：當成沒登入，公開的內容照常。
			return;
		}
		$started = self::start_session( $user );
		if ( null === $started ) {
			self::stop( self::unavailable_message(), 503 );
		}
		self::go( $started['redirect_to'] );
	}

	/** 補驗之前，這個請求當成沒登入。 */
	private static function hold(): void {
		self::$held    = true;
		self::$arrived = 0;
		wp_set_current_user( 0 );
	}

	/**
	 * 請已登入的人補驗。已經有進行中的就沿用：同時打開好幾個後台分頁時，不會每一頁各寄一封驗證碼、互相作廢。
	 *
	 * @param string $shell 第二步頁自己補開時指定外殼；平常是空的，依目前的網址決定。
	 * @return null|array<string,mixed> 見 YSTwoFactorLogin::begin()。
	 */
	public static function start_session( \WP_User $user, string $shell = '' ): ?array {
		$need = self::ask( $user );
		$old  = YSTwoFactorChallenge::from_cookie();
		$who  = null === $old ? null : $old->user();
		if ( null !== $who && (int) $who->ID === (int) $user->ID && 'session' === $old->get( 'next' ) && ( 'setup' === $need ? 'setup' : 'session' ) === $old->purpose() ) {
			if ( '' === $shell ) {
				$old->set( [ 'redirect_to' => YSTwoFactorRequest::here(), 'of' => self::fingerprint( (int) $user->ID ) ] );
			}
			return [ 'redirect_to' => YSTwoFactorLogin::url( (string) $old->get( 'shell', 'front' ) ) ];
		}
		return self::start( $user, $need, 'password', 'session', null, '' === $shell ? [] : [ 'shell' => $shell, 'redirect_to' => '' ] );
	}

	/** 這個請求進來時用 cookie 登入的人（不管補驗了沒有）；沒有就是 null。 */
	public static function session_user(): ?\WP_User {
		if ( self::$entered < 1 ) {
			self::look();
		}
		$user_id = self::$entered > 0 ? self::$entered : (int) array_key_first( self::$origins );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * rest_authentication_errors 最後：這時候核心已經核對過 REST 的驗證碼，沒帶驗證碼的已經當成沒登入。
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public static function check_rest( $result ) {
		if ( YSTwoFactorRequest::is_background() ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			// 我們先當成沒登入，核心才會說驗證碼不對；要說真正的原因。
			$owes = self::$held && 'rest_cookie_invalid_nonce' === $result->get_error_code();
		} else {
			$user = wp_get_current_user();
			$owes = $user->ID > 0 && self::session_owes( $user );
		}
		if ( ! $owes ) {
			return $result;
		}
		return new \WP_Error( self::REQUIRED, __( '請先完成兩步驟驗證，再繼續操作。', 'ys-admin-menu' ), [ 'status' => 403, 'redirect_to' => YSTwoFactorLogin::url( 'front' ) ] );
	}

	/** 已登入的人目前這個登入狀態是不是還欠第二步（第二步頁自己也要問）。 */
	public static function session_owes( \WP_User $user ): bool {
		$user_id = (int) $user->ID;
		$origin  = self::origin( $user_id );
		// 不是用 cookie 登入的（應用程式密碼、權杖、YS MCP 與排程用程式指定的）不歸這一道管。
		if ( null === $origin || null !== $origin['mark'] || ! YSStaff::is( $user ) ) {
			return false;
		}
		if ( '' !== self::ask( $user ) ) {
			return true;
		}
		if ( '' !== self::granted( $user_id ) ) {
			self::ensure_mark( $user_id, $origin['token'] ); // 信任的裝置、一次放行：這一次登入之後不用再問。
			self::$origins[ $user_id ]['mark'] = self::mark_for( $user_id );
		}
		return false;
	}

	/**
	 * 補驗通過了：這個請求接下來就當成有標記。
	 *
	 * @param string $of 開始補驗時的那一把登入狀態（雜湊）。
	 */
	public static function session_passed( int $user_id, string $method, string $of = '' ): void {
		self::grant( $user_id, $method );
		$origin = self::origin( $user_id );
		if ( null === $origin ) {
			return;
		}
		YSTwoFactor::mark_session( $user_id, $origin['token'], $method );
		self::$origins[ $user_id ]['mark'] = self::mark_for( $user_id );
		if ( '' !== $of && ! hash_equals( $of, self::fingerprint( $user_id ) ) ) {
			// 後台用的那一把跟這一頁收到的不是同一次登入；瀏覽器不會把後台那一把送到這裡，標不到。兩把一起換新的，不然進後台又會被問。
			wp_set_auth_cookie( $user_id );
		}
	}

	/** 目前這一把登入狀態的雜湊（跟核心存在資料庫裡的一樣，不是能拿來登入的東西）。 */
	private static function fingerprint( int $user_id ): string {
		$origin = self::origin( $user_id );
		return null === $origin ? '' : hash( 'sha256', $origin['token'] );
	}

	/** 上一個請求的登入被打斷（發 cookie 的程式不是換頁請求）：這個瀏覽器下一次換頁帶去第二步頁，只帶一次。 */
	private static function resume_interrupted(): void {
		if ( ! YSTwoFactorChallenge::has_cookie() || YSTwoFactorRequest::is_post() || ! YSTwoFactorRequest::is_navigation()
			|| YSTwoFactorRequest::is_rest() || wp_doing_ajax() || headers_sent()
			|| YSTwoFactorLogin::on_front_shell() || YSTwoFactorLogin::on_login_shell() ) {
			return;
		}
		$challenge = YSTwoFactorChallenge::from_cookie();
		if ( null === $challenge || ! $challenge->get( 'pending' ) ) {
			return;
		}
		$challenge->set( [ 'pending' => false ] ); // 先清掉再轉頁：就算第二步頁打不開也不會一直轉。
		self::go( YSTwoFactorLogin::url( (string) $challenge->get( 'shell', 'front' ) ) );
	}

	/* ─────────────────────────── 內部 ─────────────────────────── */

	/**
	 * 開始一次第二步。
	 *
	 * @param string                    $where password 第一道、cookie 第二道、session 第三道。
	 * @param null|array<string,mixed>  $cart
	 * @param array<string,mixed>       $extra
	 * @return null|array<string,mixed> 見 YSTwoFactorLogin::begin()。
	 */
	private static function start( \WP_User $user, string $need, string $channel, string $where, ?array $cart, array $extra ): ?array {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- 登入表單沒有 nonce；網址經過 safe_url()，其他只看有沒有
		$on_login = YSTwoFactorRequest::on_login_page();
		$from     = $cart['context']['return_to'] ?? ''; // YS CART 正在處理的登入：他按登入的那一頁。通過後回去，按取消也回去（結帳途中可以改用訪客身分結帳）。
		$from     = is_string( $from ) ? $from : '';
		$args     = array_merge(
			[
				'purpose'     => 'setup' === $need ? 'setup' : ( 'session' === $where ? 'session' : 'login' ),
				'next'        => 'session' === $where ? 'session' : 'login',
				'of'          => 'session' === $where ? self::fingerprint( (int) $user->ID ) : '',
				'transport'   => 'cookie',
				'channel'     => $channel,
				'context'     => null !== $cart ? $cart['context'] : [],
				'redirect_to' => null !== $cart ? $from : self::wanted_page( $where ),
				'cancel_to'   => $from,
				'remember'    => ! empty( $_POST['rememberme'] ) || ! empty( $_POST['remember'] ),
				'interim'     => $on_login && isset( $_REQUEST['interim-login'] ),
				'customize'   => $on_login && isset( $_REQUEST['customize-login'] ),
				'shell'       => $on_login || ( 'session' === $where && is_admin() ) ? 'login' : 'front',
			],
			$extra
		);
		// phpcs:enable
		/**
		 * 開始第二步之前，可以改通過之後去哪裡、按取消回哪裡、用哪一種外殼。
		 *
		 * @param array<string,mixed> $args  只收回 shell、redirect_to、cancel_to、remember、context（YS CART 正在處理的登入不收 context）。
		 * @param \WP_User            $user
		 * @param string              $where password、cookie、session。
		 */
		$given = apply_filters( 'ys_admin_menu_2fa_start_args', $args, $user, $where );
		foreach ( is_array( $given ) ? $given : [] as $key => $value ) {
			if ( in_array( $key, [ 'shell', 'redirect_to', 'cancel_to', 'remember' ], true ) || ( 'context' === $key && null === $cart ) ) {
				$args[ $key ] = $value;
			}
		}
		$args['redirect_to'] = YSTwoFactorRequest::safe_url( $args['redirect_to'] );
		$args['cancel_to']   = YSTwoFactorRequest::safe_url( $args['cancel_to'] );
		return YSTwoFactorLogin::begin( $user, $args );
	}

	/** 通過之後要去哪裡：表單自己帶的優先，其次是送出表單的那一頁。 */
	private static function wanted_page( string $where ): string {
		if ( 'session' === $where && ! YSTwoFactorRequest::on_login_page() ) {
			return YSTwoFactorRequest::here();
		}
		foreach ( [ 'redirect_to', 'redirect' ] as $key ) {
			$url = $_REQUEST[ $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- safe_url() 只收同站網址
			$url = is_string( $url ) ? YSTwoFactorRequest::safe_url( wp_unslash( $url ) ) : '';
			if ( '' !== $url ) {
				return $url;
			}
		}
		return YSTwoFactorRequest::is_post() && ! YSTwoFactorRequest::on_login_page() ? YSTwoFactorRequest::here() : '';
	}

	/** 這次是哪一種登入。 @param null|array<string,mixed> $cart */
	private static function channel( \WP_User $user, ?array $cart ): string {
		if ( null !== $cart ) {
			return '' !== $cart['channel'] ? $cart['channel'] : 'password';
		}
		/**
		 * 這次是哪一種登入：password 或 social。社群登入外掛發登入狀態時不會說，由各自的整合判斷。
		 *
		 * @param string   $channel
		 * @param \WP_User $user
		 */
		$channel = apply_filters( 'ys_admin_menu_2fa_channel', 'password', $user );
		return is_string( $channel ) && '' !== $channel ? $channel : 'password';
	}

	/** 這個請求進來時，瀏覽器帶著這個人的哪一把登入狀態；沒有就是 null。 @return null|array{token:string,mark:null|array<string,mixed>} */
	private static function origin( int $user_id ): ?array {
		if ( ! isset( self::$origins[ $user_id ] ) ) {
			self::look();
		}
		return self::$origins[ $user_id ] ?? null;
	}

	/** 把瀏覽器帶來的每一把登入 cookie 都驗一次，照 WordPress 認人的順序。比我們早載入的外掛先問過「現在是誰」時，要靠這裡補上。 */
	private static function look(): void {
		if ( self::$looked ) {
			return;
		}
		// 核心用「最後一次驗 cookie 的結果」決定要不要核對 REST 的驗證碼，多驗這幾次不可以改到它。
		$status = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		foreach ( is_ssl() ? [ 'secure_auth', 'logged_in', 'auth' ] : [ 'auth', 'logged_in', 'secure_auth' ] as $scheme ) {
			if ( false !== wp_parse_auth_cookie( '', $scheme ) ) {
				wp_validate_auth_cookie( '', $scheme ); // 有效的話會觸發 auth_cookie_valid，由 note_origin() 記下。
			}
		}
		$GLOBALS['wp_rest_auth_cookie'] = $status; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- 還原核心的變數
		self::$looked                   = true;
	}

	/**
	 * 切換帳號（管理員用自己的帳號切換成顧客）：原本登入的人已經通過第二步，而且有權限編輯對方，原本的標記抄過去。
	 * 切回來時：切換外掛會沿用管理員原本那一把登入狀態，上面本來就有標記；不沿用的就再問一次第二步。
	 *
	 * @return null|array<string,mixed> 要抄給新登入狀態的標記；null＝不是這種情況。
	 */
	private static function switched_mark( int $user_id ): ?array {
		self::look();
		foreach ( self::$origins as $from => $origin ) {
			if ( null !== $origin['mark'] && user_can( $from, 'edit_user', $user_id ) ) {
				return $origin['mark'];
			}
		}
		return null;
	}

	/** @param array<string,mixed> $mark */
	private static function carry( int $user_id, array $mark, #[\SensitiveParameter] string $token ): void {
		self::$carried[ $user_id ] = $mark;
		self::grant( $user_id, 'carry' );
		self::ensure_mark( $user_id, $token );
	}

	/** @return null|array<string,mixed> */
	private static function mark_for( int $user_id ): ?array {
		$method = self::granted( $user_id );
		if ( '' === $method ) {
			return null;
		}
		return self::$carried[ $user_id ] ?? [ 'm' => $method, 't' => time() ];
	}

	/** 登入狀態已經建好才知道可以放行的，補上標記。 */
	private static function ensure_mark( int $user_id, #[\SensitiveParameter] string $token ): void {
		$mark = self::mark_for( $user_id );
		if ( null === $mark || '' === $token ) {
			return;
		}
		$manager = \WP_Session_Tokens::get_instance( $user_id );
		$session = $manager->get( $token );
		if ( is_array( $session ) && ! isset( $session[ YSTwoFactor::SESSION_KEY ] ) ) {
			$session[ YSTwoFactor::SESSION_KEY ] = $mark;
			$manager->update( $token, $session );
		}
	}

	/** @return null|array<string,mixed> */
	private static function read_mark( int $user_id, #[\SensitiveParameter] string $token ): ?array {
		$session = '' === $token ? null : \WP_Session_Tokens::get_instance( $user_id )->get( $token );
		if ( is_array( $session ) && is_array( $session[ YSTwoFactor::SESSION_KEY ] ?? null ) ) {
			return $session[ YSTwoFactor::SESSION_KEY ];
		}
		return YSTwoFactor::session_mark( $user_id, $token );
	}

	/** REST 帶著 HTTP Basic 的帳號與真的密碼（有外掛會打開這種登入）。整站另外加了一層 Basic 密碼的不算：那個帳號對不上。 @param mixed $username */
	private static function is_basic_auth( $username ): bool {
		$given = YSTwoFactorRequest::server( 'PHP_AUTH_USER' );
		return '' !== $given && is_string( $username ) && YSTwoFactorRequest::is_rest() && sanitize_user( $given ) === $username;
	}

	/** 轉到第二步頁，結束這個請求。網址是自己組的；wp_safe_redirect() 不認得跟首頁不同主機的後台，會繞圈。 @return never-return */
	private static function go( string $url ): void {
		nocache_headers();
		wp_redirect( $url, 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- 見上
		exit;
	}

	/** 顯示一句話，結束這個請求。 @return never-return */
	private static function stop( string $message, int $status ): void {
		nocache_headers();
		wp_die( esc_html( $message ), esc_html__( '兩步驟登入', 'ys-admin-menu' ), [ 'response' => $status ] );
		exit;
	}
}
