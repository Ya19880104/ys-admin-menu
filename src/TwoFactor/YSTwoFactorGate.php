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
 * 檢查自己出錯時（別的外掛掛在這裡的程式、資料庫、被換掉的登入狀態存法）一律擋住，不放行；本來就不需要第二步的人不受影響。
 * 轉頁與結束請求都放在 try 外面：有外掛用例外來結束請求，不可以被當成出錯。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Login\YSAuthGate;
use YangSheep\AdminMenu\Login\YSLoginUrl;
use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\Integrations\YSCartLogin;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorGate {

	/** 第一道與第二道攔下時的錯誤代碼。 */
	public const REQUIRED = 'second_step_required';

	/** 第二步開不起來（資料庫與暫存都寫不進去），或檢查自己出錯：擋下，不放行。 */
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
	 * mark 是 false：當時讀不到，要用的時候再讀一次。
	 *
	 * @var array<int,array{token:string,mark:null|false|array<string,mixed>}>
	 */
	private static array $origins = [];

	/** 瀏覽器帶來的 cookie 都看過了，之後不再收：有外掛會把剛發的 cookie 寫回 $_COOKIE，那不是「本來就登入著」。 */
	private static bool $looked = false;

	/** 看瀏覽器帶來的 cookie 時出過的錯：有的沒看到，不可以當成「沒帶」。 */
	private static ?\Throwable $unread = null;

	/** 這個請求進來時，WordPress 認定的是誰（用 cookie 登入的）。 */
	private static int $entered = 0;

	/** 這個請求進來時，WordPress 認定的是誰（不管用什麼登入的）。 */
	private static int $arrived = 0;

	/** WordPress 6.2 以前，send_auth_cookies 不會說是誰；由早一步的 set_logged_in_cookie 記下。 @var null|array{0:int,1:string,2:int} */
	private static ?array $issuing = null;

	/** 這個請求帶的登入狀態先當成沒登入，原因：REQUIRED 還欠第二步、UNAVAILABLE 檢查出錯；空字串＝沒有這回事。 */
	private static string $held = '';

	/** @var array<int,true> 檢查這個人時出錯而擋下。 */
	private static array $failed = [];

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
		self::$unread       = null;
		self::$entered      = 0;
		self::$arrived      = 0;
		self::$issuing      = null;
		self::$held         = '';
		self::$failed       = [];
		YSTwoFactorChallenge::reset();
		YSTwoFactorTrouble::reset();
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

	/** 這個請求裡，檢查這個人時出錯而擋下。 */
	public static function failed( int $user_id ): bool {
		return isset( self::$failed[ $user_id ] );
	}

	/**
	 * 這個請求裡，這個人需要第二步而還沒通過（含檢查出錯而擋下的）。
	 * 別的外掛可能不管 cookie 有沒有送出去就觸發 wp_login；要分辨是不是真的登入成功時看這裡。
	 */
	public static function owes( int $user_id ): bool {
		return self::failed( $user_id ) || ( '' !== ( self::$asked[ $user_id ] ?? '' ) && '' === self::granted( $user_id ) );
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
		unset( self::$failed[ $user_id ] );
		$cart = null;
		try {
			$cart  = YSCartLogin::current();
			$error = self::password_step( $user, $username, $password, $cart );
		} catch ( \Throwable $e ) {
			return self::blocks( $e, $user ) ? new \WP_Error( self::UNAVAILABLE, YSTwoFactorTrouble::message() ) : $user;
		}
		if ( null === $error ) {
			return $user;
		}
		// YS CART 正在處理的登入由它自己轉頁：它手上還有鎖要放、有自己的錯誤要記。
		$to = $error->get_error_data()['redirect_to'] ?? '';
		if ( null === $cart && '' !== $to ) {
			if ( YSTwoFactorRequest::is_navigation() && ! headers_sent() ) {
				self::go( $to );
			}
			if ( YSTwoFactorRequest::is_blocksy_popup() ) {
				nocache_headers();
				wp_send_json_success( [ 'html' => '', 'redirect_to' => $to ] ); // 彈窗照這個網址換頁
			}
		}
		return $error;
	}

	/**
	 * 密碼對了，要不要第二步；要的話就開始。這裡只判斷，不轉頁。
	 *
	 * @param mixed                    $username
	 * @param mixed                    $password
	 * @param null|array<string,mixed> $cart
	 * @return null|\WP_Error null＝放行。
	 */
	private static function password_step( \WP_User $user, $username, #[\SensitiveParameter] $password, ?array $cart ): ?\WP_Error {
		if ( null !== $cart && YSCartLogin::contract() >= 2 ) {
			return null; // 由 YS CART 來問第二步，這裡讓位。
		}

		// 本來就登入著的人（打開 wp-login.php、別的外掛請他再打一次密碼）。
		$origin = null === $cart ? self::origin( (int) $user->ID ) : null;
		if ( null !== $origin && null !== $origin['mark'] ) {
			return null;
		}
		$by_session = null !== $origin && ( ! is_string( $password ) || '' === $password );
		if ( $by_session && ! YSStaff::is( $user ) ) {
			return null; // 一般會員登入之後才設定兩步驟的，不補問。
		}

		$channel = self::channel( $user, $cart );
		$need    = self::ask( $user, $channel );
		if ( '' === $need ) {
			return null;
		}
		if ( YSTwoFactorRequest::is_xmlrpc() || self::is_basic_auth( $username ) ) {
			return new \WP_Error( self::REQUIRED, __( '這個帳號開了兩步驟登入，這裡請改用應用程式密碼（後台「個人資料」可以建立）。', 'ys-admin-menu' ) );
		}
		$started = self::start( $user, $need, $channel, $by_session ? 'session' : 'password', $cart, [] );
		return null === $started
			? new \WP_Error( self::UNAVAILABLE, self::unavailable_message() )
			: new \WP_Error( self::REQUIRED, self::message(), [ 'redirect_to' => $started['redirect_to'] ] );
	}

	/** 用應用程式密碼通過的不問第二步：它本來就是給程式用的另一組密碼。 @param mixed $user */
	public static function note_app_password( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::$app_password[ (int) $user->ID ] = true;
		}
	}

	/** XML-RPC 一律回「帳號或密碼錯誤」；密碼其實是對的，要說清楚該怎麼做。 @param mixed $error @param mixed $user @return mixed */
	public static function xmlrpc_error( $error, $user = null ) {
		$status = $user instanceof \WP_Error ? ( [ self::REQUIRED => 403, self::UNAVAILABLE => 503 ][ $user->get_error_code() ] ?? 0 ) : 0;
		if ( $status > 0 && class_exists( '\IXR_Error' ) ) {
			return new \IXR_Error( $status, $user->get_error_message() );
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
				// 每一頁認人的時候都會走到這裡，讀不到標記不可以讓整頁壞掉。
				$mark = YSTwoFactorTrouble::attempt( static fn(): ?array => self::read_mark( (int) $user->ID, $token ), false );

				self::$origins[ (int) $user->ID ] = [ 'token' => $token, 'mark' => $mark ];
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
		unset( self::$failed[ $user_id ] );
		$user = null;
		try {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				throw new \UnexpectedValueException( '查不到要登入的人' ); // 正要登入的人一定存在。查不到就是出錯了，不可以送出去。
			}
			$blocked = self::cookie_step( $user, $token, (int) $expire > 0 );
		} catch ( \Throwable $e ) {
			$blocked = self::blocks( $e, $user instanceof \WP_User ? $user : $user_id ) ? self::refuse_cookie( $user_id, $token ) : null;
		}
		if ( null === $blocked ) {
			return $send;
		}
		if ( '' !== $blocked['to'] ) {
			self::go( $blocked['to'] );
		}
		if ( '' !== $blocked['say'] ) {
			self::stop( $blocked['say'], 503 );
		}
		return false;
	}

	/**
	 * 這一把登入狀態可不可以送出去。這裡只判斷與收拾，不轉頁。
	 *
	 * @return null|array{to:string,say:string} null＝放行；其他是擋下：to 轉去哪裡、say 說一句話就結束，都是空的就讓原本的程式做完。
	 */
	private static function cookie_step( \WP_User $user, #[\SensitiveParameter] string $token, bool $remember ): ?array {
		$user_id = (int) $user->ID;
		if ( '' !== self::granted( $user_id ) ) {
			self::ensure_mark( $user_id, $token );
			return null;
		}
		if ( null !== self::read_mark( $user_id, $token ) || isset( self::$created[ $user_id ] ) ) {
			return null;
		}

		$cart   = YSCartLogin::current();
		$cart   = null !== $cart && in_array( $cart['user_id'], [ 0, $user_id ], true ) ? $cart : null;
		$origin = self::origin( $user_id );
		if ( null !== $origin && null !== $origin['mark'] ) {
			// 同一個人換一把登入狀態（改密碼、延長登入）：原本怎麼通過的照抄。
			self::carry( $user_id, $origin['mark'], $token );
			return null;
		}
		if ( null !== $cart && self::is_vouched( $user_id, $cart['channel'], $cart['new_account'] ) ) {
			return null;
		}
		if ( null !== $origin && ! YSStaff::is( $user ) ) {
			return null; // 一般會員本來就登入著、沒有標記：不補問。
		}
		$switched = null === $origin ? self::switched_mark( $user_id ) : null;
		if ( null !== $switched ) {
			self::carry( $user_id, $switched, $token );
			return null;
		}

		$channel = self::channel( $user, $cart );
		$need    = self::ask( $user, $channel );
		if ( '' === $need ) {
			self::ensure_mark( $user_id, $token );
			return null;
		}
		return self::block_cookie( $user, $need, $channel, $cart, $token, $remember );
	}

	/**
	 * YS CART 說不用問第二步的兩種：登入著的人改自己的密碼、剛註冊的新帳號。
	 * 照它說的，但看得出不是的不算：忘記密碼之後自動登入的不是改密碼，設定過兩步驟的不是新帳號。
	 */
	public static function is_vouched( int $user_id, string $channel, bool $new_account ): bool {
		return 'password_change' === $channel ? self::$arrived === $user_id : $new_account && ! YSTwoFactorUser::is_configured( $user_id );
	}

	/**
	 * 擋下：剛建的登入狀態一定要刪掉，不然只是 cookie 沒送出去，那一把還是有效的。
	 *
	 * @param null|array<string,mixed> $cart
	 * @return array{to:string,say:string} 見 cookie_step()。
	 */
	private static function block_cookie( \WP_User $user, string $need, string $channel, ?array $cart, #[\SensitiveParameter] string $token, bool $remember ): array {
		$user_id = (int) $user->ID;
		if ( '' !== $token && $token !== ( self::origin( $user_id )['token'] ?? '' ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy( $token );
		}
		if ( YSTwoFactorRequest::is_background() ) {
			return [ 'to' => '', 'say' => '' ]; // 排程：沒有人在等第二步，不開挑戰。工作本身照常做完，只是不送出 cookie。
		}
		$leave   = self::leaves( $user );
		$started = self::start( $user, $need, $channel, 'cookie', $cart, [ 'remember' => $remember, 'pending' => ! $leave ] );
		if ( $leave ) {
			return [ 'to' => $started['redirect_to'] ?? '', 'say' => null === $started ? self::unavailable_message() : '' ];
		}
		self::put_back( $user_id );
		return [ 'to' => '', 'say' => '' ];
	}

	/**
	 * 檢查到一半出錯：跟擋下時做一樣的事。前一步出錯不影響後一步；已經做過的再做一次也沒關係。
	 *
	 * @return array{to:string,say:string} 見 cookie_step()。
	 */
	private static function refuse_cookie( int $user_id, #[\SensitiveParameter] string $token ): array {
		self::look();
		if ( '' !== $token && $token !== ( self::$origins[ $user_id ]['token'] ?? '' ) ) {
			YSTwoFactorTrouble::attempt( static fn() => \WP_Session_Tokens::get_instance( $user_id )->destroy( $token ) );
		}
		if ( YSTwoFactorRequest::is_background() ) {
			return [ 'to' => '', 'say' => '' ];
		}
		self::put_back( $user_id );
		$user = YSTwoFactorTrouble::attempt( static fn() => get_userdata( $user_id ) );
		// 整頁載入時，問不出來要不要當場結束就結束：後面的程式以為登入成功了。
		$leave = YSTwoFactorRequest::is_navigation() && ! headers_sent()
			&& YSTwoFactorTrouble::attempt( static fn(): bool => self::leaves( $user instanceof \WP_User ? $user : null ), true );
		return [ 'to' => '', 'say' => $leave ? YSTwoFactorTrouble::message() : '' ];
	}

	/** 擋下時要不要當場結束這個請求：只有整頁載入、而且不是 YS CART 正在處理的登入。 */
	private static function leaves( ?\WP_User $user ): bool {
		if ( null !== YSCartLogin::current() || ! YSTwoFactorRequest::is_navigation() || headers_sent() ) {
			return false;
		}
		/**
		 * 擋下時要不要當場轉到第二步頁、結束這個請求。預設要：後面的程式以為登入成功了，會接著搬購物車、寄通知。
		 * 回 false 時讓它做完（例如 WooCommerce 重設密碼之後還要寄「密碼已變更」），下一次換頁再帶去第二步頁。
		 *
		 * @param bool     $leave
		 * @param \WP_User $user
		 */
		return null === $user || false !== apply_filters( 'ys_admin_menu_2fa_interrupt', true, $user );
	}

	/**
	 * 有外掛會在發 cookie 之前就先把目前使用者換成這個人；沒登入成功就要換回來，後面的程式才不會當他登入了。
	 * 原本登入的人自己也還欠第二步、或問不出來原本是誰時，換回「沒登入」。
	 */
	private static function put_back( int $user_id ): void {
		$is_him = static fn(): bool => YSTwoFactorTrouble::attempt( 'get_current_user_id', $user_id ) === $user_id;
		if ( ! $is_him() ) {
			return;
		}
		$before = '' !== self::$held ? null : YSTwoFactorTrouble::attempt( static fn(): ?\WP_User => self::session_user() );
		$before = null === $before ? 0 : (int) $before->ID;
		// 監聽「換了目前使用者」的程式出錯時，身分多半已經換好了；真的沒換成就當成沒登入。
		YSTwoFactorTrouble::attempt( static fn() => wp_set_current_user( $before ) );
		if ( $before !== $user_id && $is_him() ) {
			YSTwoFactorTrouble::attempt( static fn() => wp_set_current_user( 0 ) );
		}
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
			// 接不回被打斷的登入時就算了：沒登入的訪客照常看網頁、照常結帳。
			$to = YSTwoFactorTrouble::attempt( static fn(): string => self::resume_interrupted(), '' );
			if ( '' !== $to ) {
				self::go( $to );
			}
			return;
		}
		unset( self::$failed[ (int) $user->ID ] );
		try {
			self::$entered = null === self::origin( (int) $user->ID ) ? 0 : (int) $user->ID;
			if ( ! self::session_owes( $user ) ) {
				return;
			}
			$why = self::REQUIRED;
			$how = self::session_step( $user );
		} catch ( \Throwable $e ) {
			if ( ! self::blocks( $e, $user, true ) ) {
				return;
			}
			// 前台當成沒登入、後台說一句話：不轉頁（下一頁多半也會出錯，會繞圈），也不讓每一頁都壞掉。
			$why = self::UNAVAILABLE;
			$how = [ 'say' => YSTwoFactorTrouble::message(), 'status' => 503 ];
		}
		self::end_session( $user, $why, $how );
	}

	/**
	 * 還欠第二步的人在這個請求怎麼辦；要換頁去補驗的才開始。這裡只判斷，不轉頁。
	 *
	 * @return array{to?:string,say:string,status:int} to 換頁去哪裡；沒有 to 時，後台說 say 這句話，前台當成沒登入。
	 */
	private static function session_step( \WP_User $user ): array {
		if ( self::is_quiet() ) {
			return [ 'say' => '', 'status' => 403 ];
		}
		$how = [ 'say' => __( '請先完成兩步驟驗證，再繼續操作。', 'ys-admin-menu' ), 'status' => 403 ];
		if ( ( is_admin() && wp_doing_ajax() ) || ! YSTwoFactorRequest::is_navigation() || headers_sent() ) {
			return $how;
		}
		$started = self::start_session( $user );
		return null === $started ? [ 'say' => self::unavailable_message(), 'status' => 503 ] : [ 'to' => $started['redirect_to'] ] + $how;
	}

	/** 這幾種請求不轉頁、也不說話，只當成沒登入：排程、REST（原因由 check_rest() 說）、XML-RPC、登入頁與第二步頁（轉了會繞圈）。 */
	private static function is_quiet(): bool {
		return YSTwoFactorRequest::is_background() || YSTwoFactorRequest::is_rest() || YSTwoFactorRequest::is_xmlrpc()
			|| YSTwoFactorRequest::on_login_page() || YSTwoFactorLogin::on_front_shell();
	}

	/**
	 * 照 session_step() 的結果做。
	 *
	 * @param string                                  $why REQUIRED 還欠第二步、UNAVAILABLE 檢查出錯。
	 * @param array{to?:string,say:string,status:int} $how
	 */
	private static function end_session( \WP_User $user, string $why, array $how ): void {
		if ( self::is_quiet() ) {
			// 其他外掛會在每個網址處理送來的表單：補驗之前當成沒登入。
			self::hold( $why );
			if ( YSTwoFactorRequest::on_login_page() ) {
				// 登出要照常：核心真的要做登出的前一刻才把人換回來，它要用這個人核對驗證碼。
				$user_id = (int) $user->ID;
				add_action(
					'login_form_logout',
					static function () use ( $user_id ): void {
						wp_set_current_user( $user_id );
					},
					PHP_INT_MAX
				);
			}
			return;
		}
		$action = $_REQUEST['action'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 只看是哪一個動作
		if ( self::UNAVAILABLE === $why && self::is_shared_endpoint() && YSTwoFactorAjax::ACTION !== $action && ! self::seems_staff( $user ) ) {
			self::hold( $why ); // 會員在前台結帳、選門市也會送到這裡：當成訪客繼續。自己的兩步驟設定除外，那裡要說原因。
			return;
		}
		if ( is_admin() && wp_doing_ajax() ) {
			if ( 'heartbeat' === $action ) {
				self::hold( $why ); // 核心會跳出登入小視窗，在裡面補驗；寫到一半的文章不會不見。
				return;
			}
			nocache_headers();
			wp_send_json_error( [ 'code' => $why, 'message' => $how['say'] ] + ( self::REQUIRED === $why ? [ 'redirect_to' => YSTwoFactorLogin::url( 'front' ) ] : [] ), $how['status'] );
		}
		if ( isset( $how['to'] ) ) {
			self::go( $how['to'] );
		}
		if ( is_admin() ) {
			self::stop( $how['say'], $how['status'] );
		}
		self::hold( $why ); // 前台：當成沒登入，公開的內容照常。
	}

	/** 前台也會送過去的後台網址：admin-ajax.php、admin-post.php。 */
	private static function is_shared_endpoint(): bool {
		return is_admin() && ( wp_doing_ajax() || 'admin-post.php' === ( $GLOBALS['pagenow'] ?? '' ) );
	}

	/** 檢查出錯時，看不看得出這個人是後台帳號：只看內建的權限清單，不問別的外掛。連這個都問不出來就是看不出來，當成訪客。 */
	private static function seems_staff( \WP_User $user ): bool {
		return YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::has_default_caps( $user ), false );
	}

	/** 這個請求當成沒登入。 @param string $why 見 $held。 */
	private static function hold( string $why ): void {
		self::$held    = $why;
		self::$arrived = 0;
		// 監聽「換了目前使用者」的程式出錯時，身分已經換好了。
		YSTwoFactorTrouble::attempt( static fn() => wp_set_current_user( 0 ) );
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
	 * 前面雖然換成沒登入了，REST 一開始看到「沒登入」會照 cookie 再認一次人，所以這裡拿到的還是原本那個人。
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public static function check_rest( $result ) {
		if ( YSTwoFactorRequest::is_background() ) {
			return $result;
		}
		$why = '';
		if ( is_wp_error( $result ) ) {
			// 我們先當成沒登入，核心才會說驗證碼不對；要說真正的原因。
			$why = 'rest_cookie_invalid_nonce' === $result->get_error_code() ? self::$held : '';
		} else {
			$user = wp_get_current_user();
			try {
				$why = $user->ID > 0 && self::session_owes( $user ) ? self::REQUIRED : '';
			} catch ( \Throwable $e ) {
				$why = self::blocks( $e, $user, true ) ? self::UNAVAILABLE : '';
			}
		}
		if ( '' === $why ) {
			return $result;
		}
		if ( self::UNAVAILABLE === $why ) {
			if ( self::goes_on_as_guest() ) {
				return is_wp_error( $result ) ? true : $result;
			}
			return new \WP_Error( $why, YSTwoFactorTrouble::message(), [ 'status' => 503 ] );
		}
		return new \WP_Error( $why, __( '請先完成兩步驟驗證，再繼續操作。', 'ys-admin-menu' ), [ 'status' => 403, 'redirect_to' => YSTwoFactorLogin::url( 'front' ) ] );
	}

	/**
	 * REST 的檢查出錯而要擋時，可不可以當成訪客繼續：跟網頁一致，登入著的會員照樣能加入購物車、用訪客身分結帳。
	 * 訪客能做的只會更少，所以一般會員不管規則是什麼都可以。看得出是後台帳號的不可以，要讓他知道原因；
	 * 帶來的驗證碼不是訪客的也不可以（故障之前就打開的網頁）。
	 */
	private static function goes_on_as_guest(): bool {
		$user = wp_get_current_user();
		$user = $user->ID > 0 ? $user : YSTwoFactorTrouble::attempt( static fn() => self::session_user() );
		if ( null === $user || self::seems_staff( $user ) ) {
			return false;
		}
		self::hold( self::UNAVAILABLE );
		return 0 === get_current_user_id() && true === YSTwoFactorTrouble::attempt( static fn() => rest_cookie_check_errors( null ) );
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

	/** 上一個請求的登入被打斷（發 cookie 的程式不是換頁請求）：這個瀏覽器下一次換頁帶去第二步頁，只帶一次。 @return string 去哪裡；不用就是空字串。 */
	private static function resume_interrupted(): string {
		if ( ! YSTwoFactorChallenge::has_cookie() || YSTwoFactorRequest::is_post() || ! YSTwoFactorRequest::is_navigation()
			|| YSTwoFactorRequest::is_rest() || wp_doing_ajax() || headers_sent()
			|| YSTwoFactorLogin::on_front_shell() || YSTwoFactorLogin::on_login_shell() ) {
			return '';
		}
		$challenge = YSTwoFactorChallenge::from_cookie();
		if ( null === $challenge || ! $challenge->get( 'pending' ) ) {
			return '';
		}
		$challenge->set( [ 'pending' => false ] ); // 先清掉再轉頁：就算第二步頁打不開也不會一直轉。
		return YSTwoFactorLogin::url( (string) $challenge->get( 'shell', 'front' ) );
	}

	/* ─────────────────────────── 內部 ─────────────────────────── */

	/**
	 * 檢查出錯了：記一筆，回這個人要不要擋。本來就不需要第二步的人照常；連需不需要都問不出來就擋。
	 *
	 * @param \WP_User|int $user    連使用者資料都讀不到時只有編號。
	 * @param bool         $session 是不是在看已經登入的人：那一道只管後台帳號。
	 */
	private static function blocks( \Throwable $e, $user, bool $session = false ): bool {
		YSTwoFactorTrouble::note( $e );
		$user_id = $user instanceof \WP_User ? (int) $user->ID : (int) $user;
		$free    = isset( self::$created[ $user_id ] ) || (
			$user instanceof \WP_User && YSTwoFactorTrouble::attempt(
				static fn(): bool => '' === YSTwoFactorPolicy::demand( $user ) || ( $session && ! YSStaff::is( $user ) ),
				false
			)
		);
		if ( ! $free ) {
			self::$failed[ $user_id ] = true;
		}
		return ! $free;
	}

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

	/**
	 * 這個請求進來時，瀏覽器帶著這個人的哪一把登入狀態；沒有就是 null。
	 *
	 * @return null|array{token:string,mark:null|array<string,mixed>}
	 * @throws \Throwable 看不出來有沒有、或讀不到標記：不可以當成「沒有」。
	 */
	private static function origin( int $user_id ): ?array {
		if ( ! isset( self::$origins[ $user_id ] ) ) {
			self::look();
		}
		$origin = self::$origins[ $user_id ] ?? null;
		if ( null === $origin && null !== self::$unread ) {
			throw self::$unread;
		}
		if ( null !== $origin && false === $origin['mark'] ) {
			$origin['mark']            = self::read_mark( $user_id, $origin['token'] );
			self::$origins[ $user_id ] = $origin;
		}
		return $origin;
	}

	/** 把瀏覽器帶來的每一把登入 cookie 都驗一次，照 WordPress 認人的順序。比我們早載入的外掛先問過「現在是誰」時，要靠這裡補上。 */
	private static function look(): void {
		if ( self::$looked ) {
			return;
		}
		// 核心用「最後一次驗 cookie 的結果」決定要不要核對 REST 的驗證碼，多驗這幾次不可以改到它。
		$status = $GLOBALS['wp_rest_auth_cookie'] ?? null;
		foreach ( is_ssl() ? [ 'secure_auth', 'logged_in', 'auth' ] : [ 'auth', 'logged_in', 'secure_auth' ] as $scheme ) {
			try {
				if ( false !== wp_parse_auth_cookie( '', $scheme ) ) {
					wp_validate_auth_cookie( '', $scheme ); // 有效的話會觸發 auth_cookie_valid，由 note_origin() 記下。
				}
			} catch ( \Throwable $e ) {
				YSTwoFactorTrouble::note( $e );
				self::$unread = $e;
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
		foreach ( array_keys( self::$origins ) as $from ) {
			$mark = self::origin( $from )['mark'] ?? null;
			if ( null !== $mark && user_can( $from, 'edit_user', $user_id ) ) {
				return $mark;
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
		YSLoginUrl::vouch(); // 走到這裡的人密碼已經對了：第二步頁在自訂登入網址上時要到得了。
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
