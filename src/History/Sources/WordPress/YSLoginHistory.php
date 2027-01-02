<?php
/**
 * 登入、登出、登入失敗、重設密碼、應用程式密碼（v1.13.0）。
 *
 * 登入失敗是量最大的一種：一個站被機器人猜整晚就有上萬次。所以寫入時就合併——每個後台帳號一列、一般會員合一列、
 * 站上沒有的帳號合一列，各一小時一列，寫次數與最近幾個 IP。逐次的明細在「登入安全」紀錄裡。
 * 對方打的帳號文字一律不存：常有人把密碼打在帳號欄。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;
use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\Login\YSTurnstile;
use YangSheep\AdminMenu\Security\YSLoginGuard;
use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskeyLogin;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorGate;

defined( 'ABSPATH' ) || exit;

final class YSLoginHistory {

	/** 一小時內的算同一列。 */
	private const WINDOW = 3600;

	/** 這個請求發了登入狀態的人：登入狀態的代碼；false＝被擋下來。 @var array<int,string|false> */
	private static array $sent = [];

	/** 這個請求已經記過登入的人。 @var array<int,bool> */
	private static array $told = [];

	/** 這個請求改過密碼的人：WordPress 會重發登入狀態，不是登入。 @var array<int,bool> */
	private static array $renewed = [];

	/** 有人按了「忘記密碼」（不是新增使用者時順便產生連結）。 */
	private static bool $asked = false;

	/* ---------- 登入與登出 ---------- */

	/** @param mixed $cookie @param mixed $expire @param mixed $expiration @param mixed $id @param mixed $scheme @param mixed $token */
	public static function cookie_made( #[\SensitiveParameter] $cookie, $expire, $expiration, $id, $scheme = '', #[\SensitiveParameter] $token = '' ): void {
		$id = (int) $id;
		if ( $id < 1 || isset( self::$sent[ $id ] ) || isset( self::$told[ $id ] ) ) {
			return;
		}
		// 本來就登入著的人重發登入狀態（改自己的密碼、延長期限），不是登入。
		$old = isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) && is_string( $_COOKIE[ LOGGED_IN_COOKIE ] ) ? wp_validate_auth_cookie( $_COOKIE[ LOGGED_IN_COOKIE ], 'logged_in' ) : false;
		if ( $id !== (int) $old ) {
			self::$sent[ $id ] = (string) $token;
			YSDeferred::once( 'logins', [ self::class, 'settle' ] );
		}
	}

	/** 最後有沒有送出去（filter，只看）：第二步還沒過時，登入狀態會在這裡被擋下。 @param mixed $send @param mixed $expire @param mixed $expiration @param mixed $id */
	public static function cookie_sent( $send, $expire = 0, $expiration = 0, $id = 0 ): void {
		if ( isset( self::$sent[ (int) $id ] ) && ! $send ) {
			self::$sent[ (int) $id ] = false;
		}
	}

	/** @param mixed $login @param mixed $user */
	public static function logged_in( $login, $user = null ): void {
		$user = $user instanceof \WP_User ? $user : get_user_by( 'login', (string) $login );
		if ( $user instanceof \WP_User && self::is_in( $user->ID ) ) {
			self::login( $user );
		}
	}

	/** 有些社群登入直接發登入狀態，不通知 wp_login。 @return array<int,array<string,mixed>> */
	public static function settle(): array {
		foreach ( array_keys( self::$sent ) as $id ) {
			$user = ! isset( self::$renewed[ $id ] ) && self::is_in( $id ) ? get_userdata( $id ) : false;
			if ( $user instanceof \WP_User ) {
				self::login( $user );
			}
		}
		self::$sent = [];
		return [];
	}

	/** 是不是真的登入了。第二步還沒過的、一登入就被別的外掛登出的、YS MCP 操作後台時自己建的短命登入狀態，都不算。 */
	private static function is_in( int $id ): bool {
		if ( is_callable( [ YSTwoFactorGate::class, 'owes' ] ) && YSTwoFactorGate::owes( $id ) ) {
			return false;
		}
		$token = self::$sent[ $id ] ?? '';
		if ( '' === $token || false === $token ) {
			return '' === $token; // 有的登入方式只通知 wp_login，不發登入狀態。
		}
		$session = \WP_Session_Tokens::get_instance( $id )->get( $token );
		return is_array( $session ) && ! self::is_mcp( $session );
	}

	/** YS MCP 代替人操作後台時建的登入狀態：最長 300 秒，用完就銷毀。 @param mixed $session */
	private static function is_mcp( $session ): bool {
		return is_array( $session ) && ! empty( $session['ys_mcp_loopback'] );
	}

	private static function login( \WP_User $user ): void {
		if ( isset( self::$told[ $user->ID ] ) ) {
			return;
		}
		self::$told[ $user->ID ] = true;
		if ( ! self::watches( $user ) ) {
			return;
		}
		$how    = YSTwoFactorGate::granted( $user->ID );
		$direct = 'passkey' === $how && YSPasskeyLogin::was_used_by( $user->ID ); // 直接用通行密鑰登入，沒有第二步。
		YSHistory::record(
			self::person( $user, 'login' ) + [
				'actor' => $user, // 目前使用者還沒換過來。
				'args'  => '' === $how ? [] : [ 'method' => $how ] + ( $direct ? [ 'direct' => true ] : [] ),
				'merge' => 'login|' . $user->ID . '|' . ( $direct ? 'direct-' : '' ) . $how . '|' . YSHistoryContext::ip(),
			]
		);
	}

	/**
	 * 剛註冊就順便登入：註冊那一筆就夠，不另外記登入。使用者的來源關著時沒有那一筆，登入照記。
	 * WordPress 6.9 起新增使用者也會先通知 wp_set_password，更早的不會；那不是改密碼，一起抵銷。
	 *
	 * @param mixed $id
	 */
	public static function registered( $id ): void {
		unset( self::$renewed[ (int) $id ] );
		if ( YSHistorySettings::source_enabled( 'wordpress' ) ) {
			self::$told[ (int) $id ] = true;
		}
	}

	/** @param mixed $password @param mixed $id */
	public static function password_set( #[\SensitiveParameter] $password, $id ): void {
		if ( ! doing_filter( 'authenticate' ) ) {
			self::$renewed[ (int) $id ] = true;
		}
	}

	/** WordPress 6.8 以前，在個人資料改密碼（wp_update_user）不通知 wp_set_password。 @param mixed $id @param mixed $old */
	public static function profile_saved( $id, $old = null ): void {
		$now = get_userdata( (int) $id );
		if ( $now instanceof \WP_User && $old instanceof \WP_User && $now->user_pass !== $old->user_pass ) {
			self::password_set( '', $id );
		}
	}

	/** @param mixed $id */
	public static function logged_out( $id = 0 ): void {
		$user = get_userdata( (int) $id );
		if ( $user instanceof \WP_User && self::watches( $user ) ) {
			YSHistory::record( self::person( $user, 'logout' ) + [ 'actor' => $user ] );
		}
	}

	/** 後台帳號一律記；一般會員要在設定裡打開才記。 */
	private static function watches( \WP_User $user ): bool {
		return YSHistoryContext::is_staff( $user, true ) || YSHistorySettings::member_logins();
	}

	/* ---------- 登入失敗與鎖定 ---------- */

	/** @param mixed $username @param mixed $error */
	public static function failed( $username, $error = null ): void {
		$code = $error instanceof \WP_Error ? (string) $error->get_error_code() : '';
		// 鎖定期間的嘗試、沒完成驗證、欄位空白，都不是「猜錯密碼」；第二步還沒做完不算失敗，第二步輸錯另外記。
		$not_a_guess = [ YSLoginGuard::ERROR_LOCKED, YSLoginGuard::ERROR_CROSS_SITE, YSTurnstile::ERROR_CODE, YSTwoFactorGate::REQUIRED, 'second_step_unavailable', 'ys_2fa_wrong', 'empty_username', 'empty_password' ];
		if ( ! in_array( $code, $not_a_guess, true ) ) {
			self::count_failure( is_string( $username ) ? $username : '', $code );
		}
	}

	/** 用應用程式密碼連進來失敗（REST）。XML-RPC 走一般登入，上面已經算了。 @param mixed $error */
	public static function app_password_failed( $error ): void {
		$code = $error instanceof \WP_Error ? (string) $error->get_error_code() : '';
		if ( ! doing_filter( 'authenticate' ) && in_array( $code, [ 'invalid_username', 'invalid_email', 'incorrect_password' ], true ) ) {
			$name = $_SERVER['PHP_AUTH_USER'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 只用來找是哪個帳號，不存
			self::count_failure( is_string( $name ) ? wp_unslash( $name ) : '', $code, true );
		}
	}

	private static function count_failure( string $username, string $code, bool $app = false ): void {
		// WordPress 已經說沒有這個帳號了，不用再查一次資料庫。
		$user  = in_array( $code, [ 'invalid_username', 'invalid_email', 'invalidcombo' ], true ) ? false : self::find( $username );
		$event = [
			'source'       => 'security',
			'event'        => 'login_failed',
			'actor'        => 'guest',
			'people'       => 'staff',
			'merge_window' => self::WINDOW,
			'merge_list'   => [ 'ips' => YSHistoryContext::ip() ],
		];
		if ( $user instanceof \WP_User && YSHistoryContext::is_staff( $user ) ) {
			$event = self::person( $user, 'login_failed' ) + $event + [ 'level' => 'notice', 'merge' => 'fail|user|' . $user->ID, 'args' => [ 'who' => 'staff' ] + ( $app ? [ 'app' => true ] : [] ) ];
		} elseif ( $user instanceof \WP_User ) {
			$event += [ 'merge' => 'fail|members', 'args' => [ 'who' => 'members' ] ];
		} else {
			$event += [ 'merge' => 'fail|unknown', 'args' => [ 'who' => 'unknown' ] ];
		}
		YSHistory::record( $event );
	}

	/** @return \WP_User|false */
	private static function find( string $name ) {
		$name = sanitize_user( $name );
		if ( '' === $name ) {
			return false;
		}
		$user = get_user_by( 'login', $name );
		return ! $user && is_email( $name ) ? get_user_by( 'email', $name ) : $user;
	}

	/** 太多次失敗被鎖住。鎖多久不一樣的分開記，才看得到每一種。 @param mixed $info */
	public static function locked( $info ): void {
		$info    = is_array( $info ) ? $info : [];
		$minutes = max( 1, (int) ceil( ( (int) ( $info['until'] ?? 0 ) - time() ) / 60 ) );
		YSHistory::record(
			[
				'source'       => 'security',
				'event'        => 'login_locked',
				'level'        => 'warning',
				'actor'        => 'guest',
				'people'       => 'staff',
				'args'         => [ 'minutes' => $minutes ],
				'merge'        => 'locked|' . $minutes,
				'merge_window' => self::WINDOW,
				'merge_list'   => [ 'ips' => (string) ( $info['ip'] ?? '' ) ],
			]
		);
	}

	/** 管理員解除鎖定。 @param mixed $key 哪一個位址；空字串＝全部。 @param mixed $rows 解除了幾個。 */
	public static function unlocked( $key, $rows = 1 ): void {
		if ( is_string( $key ) ) {
			YSHistory::record( [ 'source' => 'security', 'event' => 'login_unlocked', 'level' => 'notice', 'people' => 'staff', 'args' => [ 'target' => $key, 'rows' => (int) $rows ] ] ); // 欄位不可以叫 key：會被當成金鑰遮掉。
		}
	}

	/** 管理員清空登入防護的紀錄。 @param mixed $rows 清掉了幾筆。 */
	public static function records_cleared( $rows ): void {
		YSHistory::record( [ 'source' => 'security', 'event' => 'login_log_cleared', 'level' => 'notice', 'people' => 'staff', 'args' => [ 'rows' => (int) $rows ] ] );
	}

	/* ---------- 重設密碼、登出其他裝置 ---------- */

	public static function reset_asked(): void {
		self::$asked = true;
	}

	/** 寄出重設密碼的連結。連結本身不存。 @param mixed $login */
	public static function reset_link_made( $login ): void {
		$user = self::$asked ? get_user_by( 'login', (string) $login ) : false;
		if ( ! $user instanceof \WP_User || ! self::watches_password_of( $user ) ) {
			return;
		}
		YSHistory::record(
			self::person( $user, 'password_reset_requested' ) + [
				'merge'        => 'reset|' . $user->ID . '|' . get_current_user_id(),
				'merge_window' => self::WINDOW,
				'merge_list'   => [ 'ips' => YSHistoryContext::ip() ],
			]
		);
	}

	/** 用信裡的連結改了密碼。 @param mixed $user */
	public static function password_reset( $user ): void {
		if ( $user instanceof \WP_User && self::watches_password_of( $user ) ) {
			YSHistory::record( self::person( $user, 'password_reset' ) + [ 'level' => YSHistoryContext::is_staff( $user, true ) ? 'notice' : 'info' ] );
		}
	}

	/** 後台帳號的，或是別人（管理員）替會員做的。 */
	private static function watches_password_of( \WP_User $user ): bool {
		$by = get_current_user_id();
		return self::watches( $user ) || ( $by > 0 && $by !== $user->ID );
	}

	/** 個人資料頁的「登出其他裝置」。WordPress 沒有通知，所以做完之後看登入狀態有沒有變少。 */
	public static function sessions_ending(): void {
		$id    = isset( $_POST['user_id'] ) && is_scalar( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0;
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_key( $_POST['nonce'] ) : '';
		$user  = $id > 0 && wp_verify_nonce( $nonce, 'update-user_' . $id ) && current_user_can( 'edit_user', $id ) ? get_userdata( $id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$before = self::devices( $id );
		YSDeferred::once(
			'sessions|' . $id,
			static function () use ( $user, $before ): array {
				$after = self::devices( $user->ID );
				return $after < $before ? [ self::person( $user, 'sessions_destroyed' ) + [ 'level' => 'notice', 'args' => [ 'closed' => $before - $after ] ] ] : [];
			}
		);
	}

	/** 登入著的裝置有幾台。 */
	private static function devices( int $id ): int {
		return count( array_filter( \WP_Session_Tokens::get_instance( $id )->get_all(), static fn( $session ) => ! self::is_mcp( $session ) ) );
	}

	/* ---------- 應用程式密碼 ---------- */

	/** @param mixed $id @param mixed $item */
	public static function app_password_created( $id, $item ): void {
		self::app_password( 'app_password_created', (int) $id, $item, 'warning' );
	}

	/** @param mixed $id @param mixed $item */
	public static function app_password_changed( $id, $item ): void {
		self::app_password( 'app_password_updated', (int) $id, $item, 'notice' );
	}

	/** 「全部撤銷」會一個一個通知，合成一筆。 @param mixed $id @param mixed $item */
	public static function app_password_deleted( $id, $item ): void {
		self::app_password( 'app_password_deleted', (int) $id, $item, 'warning' );
	}

	/** 只記取的名稱，密碼不存。不管從哪裡建的都記。 @param mixed $item */
	private static function app_password( string $event, int $id, $item, string $level ): void {
		$user = get_userdata( $id );
		if ( $user instanceof \WP_User ) {
			YSHistory::record(
				self::person( $user, $event ) + [
					'level'        => $level,
					'via'          => true,
					'merge'        => $event . '|' . $id . '|' . get_current_user_id(),
					'merge_window' => 60,
					'merge_list'   => [ 'apps' => is_array( $item ) && is_string( $item['name'] ?? null ) ? YSHistoryContext::cut( wp_strip_all_tags( $item['name'] ), 60 ) : '' ],
				]
			);
		}
	}

	/** @return array<string,mixed> */
	private static function person( \WP_User $user, string $event ): array {
		$staff = YSHistoryContext::is_staff( $user );
		/* translators: %d: user ID */
		$label = did_action( 'after_setup_theme' ) ? __( '會員 #%d', 'ys-admin-menu' ) : '會員 #%d'; // 一鍵登入外掛在 plugins_loaded 就登入，那時還不能翻譯。
		return [
			'source'       => 'security',
			'event'        => $event,
			'object_type'  => 'user',
			'object_id'    => $user->ID,
			'object_label' => $staff ? (string) $user->user_login : sprintf( $label, $user->ID ),
			'people'       => $staff ? 'staff' : 'customer',
		];
	}
}
