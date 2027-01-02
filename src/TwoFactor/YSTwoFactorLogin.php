<?php
/**
 * 第二步的流程（v1.13.0）：開始、準備（寄碼）、核對、完成登入。第二步頁與各種整合都走這裡。
 *
 * 第二步頁有兩種外殼，內容相同：
 * - login：wp-login.php 上的動作，只給從 wp-login.php 進來的人（後台登入）。
 * - front：前台網址，會員與前台的登入表單用。不可以把後台登入網址帶給前台，否則會洩漏自訂的登入網址。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSClientIp;
use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\Methods\YSEmailCode;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorLogin {

	/** wp-login.php 的動作名稱。 */
	public const LOGIN_ACTION = 'ys_two_step';

	/** 前台網址的參數名稱（/?ys-two-step=1）。 */
	public const FRONT_QUERY = 'ys-two-step';

	/** 每天清掉過期的挑戰與裝置。 */
	public const CRON_HOOK = 'ys_admin_menu_2fa_cleanup';

	/** 挑戰失效，要從密碼重來。 */
	public const RESTART = 'login_restart_required';

	/** 已經補開過一次挑戰的記號：瀏覽器不收我們的 cookie 時，不會一直轉。 */
	private const AGAIN = 'again';

	/** 掛兩種第二步頁、每天的清理、改密碼就解除暫停。 */
	public static function register(): void {
		add_action( 'login_form_' . self::LOGIN_ACTION, [ self::class, 'login_page' ] );
		add_action( 'template_redirect', [ self::class, 'front_page' ], 0 );
		add_action( 'init', [ self::class, 'schedule' ] );
		add_action( self::CRON_HOOK, [ self::class, 'cleanup' ] );

		add_action( 'wp_set_password', [ YSTwoFactorLock::class, 'on_password_set' ], 10, 2 );
		add_action( 'after_password_reset', [ YSTwoFactorLock::class, 'on_password_reset' ] );
		add_action( 'profile_update', [ YSTwoFactorLock::class, 'on_profile_update' ], 10, 2 );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function cleanup(): void {
		YSTwoFactorChallenge::cleanup();
		YSTwoFactorDevices::cleanup();
	}

	/* ─────────────────────────── 網址 ─────────────────────────── */

	/** 第二步頁的網址。 */
	public static function url( string $shell ): string {
		// 不用 wp_login_url()：有些外掛把它換成前台的登入頁，那裡沒有第二步。
		return 'login' === $shell
			? add_query_arg( 'action', self::LOGIN_ACTION, site_url( 'wp-login.php', 'login' ) )
			: add_query_arg( self::FRONT_QUERY, '1', home_url( '/' ) );
	}

	/** 這個請求是不是前台的第二步頁。 */
	public static function on_front_shell(): bool {
		return isset( $_GET[ self::FRONT_QUERY ] ) && ! is_admin() && ! YSTwoFactorRequest::on_login_page(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有
	}

	/** 這個請求是不是 wp-login.php 上的第二步頁。 */
	public static function on_login_shell(): bool {
		return YSTwoFactorRequest::on_login_page() && self::LOGIN_ACTION === ( $_REQUEST['action'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只跟固定的字比
	}

	/* ─────────────────────────── 給別的程式用 ─────────────────────────── */

	/**
	 * 開始一次第二步（先用 YSTwoFactorGate::ask() 問過確定需要）。
	 *
	 * @param array<string,mixed> $args 見 YSTwoFactorChallenge::start()。
	 * @return null|array{challenge:string,methods:string[],expires_in:int,message:string,redirect_to:string}
	 *         methods 可能是空的：要先設定，只能去 redirect_to。null＝存不進去，呼叫的人要擋下登入。
	 */
	public static function begin( \WP_User $user, array $args ): ?array {
		$challenge = YSTwoFactorChallenge::start( $user, $args );
		if ( null === $challenge ) {
			return null;
		}
		$setup   = 'setup' === $challenge->purpose();
		$message = '';
		if ( did_action( 'after_setup_theme' ) ) { // 更早的時候（一鍵登入外掛在 plugins_loaded 就登入）還不能翻譯，那時也只會轉址，沒有人看這句。
			$message = $setup ? __( '這個帳號要先設定兩步驟登入，才能繼續登入。', 'ys-admin-menu' ) : __( '密碼正確，還差一步：請完成兩步驟驗證。', 'ys-admin-menu' );
		}
		return [
			'challenge'   => $challenge->public_id(),
			'methods'     => $setup ? [] : self::methods( $challenge, $user ),
			'expires_in'  => $challenge->expires_in(),
			'message'     => $message,
			'redirect_to' => self::url( (string) $challenge->get( 'shell', 'front' ) ),
		];
	}

	/**
	 * 準備某一種方式：寄出驗證碼、取通行密鑰選項。
	 *
	 * @return array{method:string,client:array<string,mixed>}|\WP_Error
	 */
	public static function prepare( string $challenge, string $method ) {
		$found = YSTwoFactorChallenge::from_public( $challenge );
		$user  = null === $found ? null : $found->user();
		if ( null === $user || 'setup' === $found->purpose() ) {
			return self::restart_error();
		}
		return self::ready( $found, $user, $method );
	}

	/**
	 * 核對。通過就用掉這次挑戰，並交回開始時收到的資料；不在這裡發登入狀態。
	 *
	 * @param array{method?:string,code?:string,passkey?:string,remember?:bool} $input
	 * @return array{user_id:int,method:string,purpose:string,channel:string,context:array<string,mixed>,redirect_to:string,remember:bool,shell:string,transport:string,cancel_to:string,interim:bool,challenge:string}|\WP_Error
	 */
	public static function verify( string $challenge, array $input ) {
		$found = YSTwoFactorChallenge::from_public( $challenge );
		$user  = null === $found ? null : $found->user();
		// 要先設定的人不能從這裡換到登入，只能在第二步頁做完設定。
		if ( null === $user || 'setup' === $found->purpose() ) {
			return self::restart_error();
		}
		return self::attempt( $found, $user, $input );
	}

	/** 「從密碼重來」的錯誤。 */
	public static function restart_error( string $message = '' ): \WP_Error {
		return new \WP_Error( self::RESTART, '' !== $message ? $message : __( '這次登入已經失效（放太久，或在別的地方登入過），請重新登入。', 'ys-admin-menu' ) );
	}

	/* ─────────────────────────── 準備與核對 ─────────────────────────── */

	/** 這一次可以用哪些方式。確認身分（setup）時 Email 一律可以用：他可能什麼都還沒設定。 @return string[] */
	private static function methods( YSTwoFactorChallenge $challenge, \WP_User $user ): array {
		$methods = YSTwoFactorPolicy::usable_methods( $user, true );
		if ( 'setup' === $challenge->purpose() && ! in_array( 'email', $methods, true ) && YSEmailCode::available() && is_email( (string) $user->user_email ) ) {
			$methods[] = 'email';
		}
		if ( YSBackupCodes::left( (int) $user->ID ) > 0 ) {
			$methods[] = 'backup';
		}
		return $methods;
	}

	/** 準備一種方式，並記住現在用哪一種。 @return array{method:string,client:array<string,mixed>}|\WP_Error */
	private static function ready( YSTwoFactorChallenge $challenge, \WP_User $user, string $method ) {
		return YSTwoFactorMutex::run(
			(int) $user->ID,
			static function () use ( $challenge, $user, $method ) {
				$challenge = $challenge->fresh();
				if ( null === $challenge ) {
					return self::restart_error();
				}
				if ( $challenge->get( 'identity' ) ) {
					return new \WP_Error( 'ys_2fa_next', '' ); // 另一個請求剛確認完身分：顯示設定的步驟就好。
				}
				if ( ! in_array( $method, self::methods( $challenge, $user ), true ) ) {
					return new \WP_Error( 'ys_2fa_unavailable', __( '這種方式現在不能用，請換一種。', 'ys-admin-menu' ) );
				}
				$now = [ 'method' => $method, 'tried' => array_values( array_unique( array_merge( (array) $challenge->get( 'tried', [] ), [ $method ] ) ) ) ];
				if ( 'backup' === $method ) {
					$challenge->set( $now );
					return [ 'method' => $method, 'client' => [] ];
				}
				$locked = self::locked( $user, $method );
				if ( null !== $locked ) {
					$challenge->set( $now ); // 暫停中不寄驗證碼：寄了也不能用。
					return $locked;
				}
				$states = (array) $challenge->get( 'states', [] );
				$class  = YSTwoFactorMethods::get( $method );
				$ready  = $class::prepare( $user, (array) ( $states[ $method ] ?? [] ) );
				if ( is_wp_error( $ready ) ) {
					$challenge->set( $now ); // 原本寄過的那一封可能還能用，狀態留著。
					return $ready;
				}
				$challenge->set(
					$now + [
						'states'  => array_merge( $states, [ $method => $ready['state'] ] ),
						'clients' => array_merge( (array) $challenge->get( 'clients', [] ), [ $method => $ready['client'] ] ),
					]
				);
				return [ 'method' => $method, 'client' => $ready['client'] ];
			},
			self::busy()
		);
	}

	/**
	 * 核對一次。通過就用掉挑戰（setup 是記下「已經確認過身分」），並回傳開始時收到的資料。
	 *
	 * @param array<string,mixed> $input method、code、passkey、remember。
	 * @return array<string,mixed>|\WP_Error 見 verify()。
	 */
	private static function attempt( YSTwoFactorChallenge $challenge, \WP_User $user, array $input ) {
		return YSTwoFactorMutex::run(
			(int) $user->ID,
			static function () use ( $challenge, $user, $input ) {
				// 等鎖的時候，前一個請求可能剛好用掉這次挑戰、或把次數用完。
				$challenge = $challenge->fresh();
				if ( null === $challenge ) {
					return self::restart_error();
				}
				return $challenge->get( 'identity' ) ? new \WP_Error( 'ys_2fa_next', '' ) : self::check( $challenge, $user, $input );
			},
			self::busy()
		);
	}

	/** 已經拿到鎖、挑戰還有效。 @param array<string,mixed> $input @return array<string,mixed>|\WP_Error */
	private static function check( YSTwoFactorChallenge $challenge, \WP_User $user, array $input ) {
		$user_id = (int) $user->ID;
		$method  = is_string( $input['method'] ?? null ) && '' !== $input['method'] ? $input['method'] : (string) $challenge->get( 'method', '' );
		if ( ! in_array( $method, self::methods( $challenge, $user ), true ) ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '這種方式現在不能用，請換一種。', 'ys-admin-menu' ) );
		}
		$locked = self::locked( $user, $method );
		if ( null !== $locked ) {
			return $locked;
		}
		$code = is_string( $input['code'] ?? null ) ? $input['code'] : '';
		if ( 'backup' === $method ) {
			if ( ! YSBackupCodes::looks_like( $code ) ) {
				return new \WP_Error( 'ys_2fa_empty', __( '備援碼是 10 個英文字母和數字，請照存下來的樣子輸入。', 'ys-admin-menu' ) );
			}
			$result = YSBackupCodes::check( $user_id, $code ) ? true : new \WP_Error( 'ys_2fa_wrong', __( '備援碼不對，或已經用過了。', 'ys-admin-menu' ) );
		} else {
			$states = (array) $challenge->get( 'states', [] );
			$class  = YSTwoFactorMethods::get( $method );
			$result = $class::check( $user, (array) ( $states[ $method ] ?? [] ), [ 'code' => $code, 'passkey' => is_string( $input['passkey'] ?? null ) ? $input['passkey'] : '' ] );
		}
		if ( is_wp_error( $result ) ) {
			// 沒打、過期、環境不能用都不算輸錯。
			return 'ys_2fa_wrong' === $result->get_error_code() ? self::wrong( $challenge, $user, $method, $result ) : $result;
		}
		if ( true !== $result ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '這種方式現在不能用，請換一種。', 'ys-admin-menu' ) );
		}

		$data = self::data( $challenge, $user, $method );
		if ( 'setup' === $challenge->purpose() ) {
			// 換一批內容：確認身分用的驗證碼狀態不用再留著。
			$challenge->set( [ 'identity' => $method, 'states' => [], 'clients' => [], 'wizard' => YSTwoFactorWizard::start( $user, [ 'forced' => true ] ) ] );
			$challenge->extend( YSTwoFactorChallenge::SETUP_TTL );
		} elseif ( ! $challenge->consume() ) {
			return self::restart_error(); // 同時送兩次，另一個先用掉了。
		}
		YSTwoFactorLock::clear( $user_id );
		if ( 'backup' === $method ) {
			YSTwoFactor::log( '2fa_backup_used', $user, [ 'level' => 'notice', 'actor' => $user, 'args' => [ 'left' => YSBackupCodes::left( $user_id ) ], 'merge' => false ] );
		}
		if ( in_array( $challenge->purpose(), [ 'login', 'session' ], true ) ) {
			if ( ! empty( $input['remember'] ) && 'cookie' === $challenge->transport() ) {
				YSTwoFactorTrouble::attempt( static fn() => YSTwoFactorDevices::remember( $user ) ); // 驗證碼已經對了，這台沒記住只是下次再問。
			}
			YSTwoFactorGate::grant( $user_id, $method );
		}
		return $data;
	}

	/** 輸錯：這次挑戰記一次、這個帳號記一次、登入次數限制也算進這個 IP。 */
	private static function wrong( YSTwoFactorChallenge $challenge, \WP_User $user, string $method, \WP_Error $error ): \WP_Error {
		$left   = $challenge->fail();
		$locked = YSTwoFactorLock::fail( $user );
		YSTwoFactor::log(
			'2fa_failed',
			$user,
			[
				'level'        => 'notice',
				'args'         => [ 'method' => $method ],
				'merge'        => '2fa_failed|' . (int) $user->ID . '|' . $method,
				'merge_window' => HOUR_IN_SECONDS,
				'merge_list'   => [ 'ips' => (string) ( YSClientIp::resolve()['ip'] ?? '' ) ],
			]
		);
		// 有的外掛會把帳號原樣記下來，所以給帳號、不給他輸入的碼。
		do_action( 'wp_login_failed', (string) $user->user_login, new \WP_Error( 'ys_2fa_wrong', $error->get_error_message() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 核心的 hook
		if ( $left < 1 ) {
			return self::restart_error( __( '錯太多次了，這次登入已經取消。請重新登入再試。', 'ys-admin-menu' ) );
		}
		$locked = $locked > 0 ? self::locked( $user, $method ) : null;
		return $locked ?? new \WP_Error(
			'ys_2fa_wrong',
			/* translators: 1: why it failed, 2: attempts left */
			sprintf( __( '%1$s（還可以試 %2$d 次）', 'ys-admin-menu' ), $error->get_error_message(), $left ),
			[ 'left' => $left ]
		);
	}

	/** 這個帳號暫停中：通行密鑰與備援碼不受影響（猜不到）。 */
	private static function locked( \WP_User $user, string $method ): ?\WP_Error {
		$seconds = in_array( $method, [ 'passkey', 'backup' ], true ) ? 0 : YSTwoFactorLock::seconds_left( (int) $user->ID );
		if ( $seconds < 1 ) {
			return null;
		}
		$minutes = (int) ceil( $seconds / MINUTE_IN_SECONDS );
		return new \WP_Error(
			'ys_2fa_locked',
			$minutes > 60
				/* translators: %d: hours */
				? sprintf( __( '這個帳號輸錯太多次，約 %d 小時後才能再輸入驗證碼。急著登入時，請用備援碼或通行密鑰，或請網站管理員解除。', 'ys-admin-menu' ), (int) ceil( $minutes / 60 ) )
				/* translators: %d: minutes */
				: sprintf( __( '這個帳號輸錯太多次，%d 分鐘後才能再輸入驗證碼。急著登入時，請用備援碼或通行密鑰，或請網站管理員解除。', 'ys-admin-menu' ), $minutes ),
			[ 'seconds' => $seconds ]
		);
	}

	private static function busy(): \WP_Error {
		return new \WP_Error( 'ys_2fa_busy', __( '上一次還在處理，請等幾秒再按一次。', 'ys-admin-menu' ) );
	}

	/** 開始時收到的資料，加上用什麼方式通過。 @return array<string,mixed> */
	private static function data( YSTwoFactorChallenge $challenge, \WP_User $user, string $method ): array {
		return [
			'user_id'     => (int) $user->ID,
			'method'      => $method,
			'purpose'     => $challenge->purpose(),
			'channel'     => (string) $challenge->get( 'channel', 'password' ),
			'context'     => (array) $challenge->get( 'context', [] ),
			'redirect_to' => (string) $challenge->get( 'redirect_to', '' ),
			'remember'    => (bool) $challenge->get( 'remember', false ),
			'shell'       => (string) $challenge->get( 'shell', 'front' ),
			'transport'   => $challenge->transport(),
			'cancel_to'   => (string) $challenge->get( 'cancel_to', '' ),
			'interim'     => (bool) $challenge->get( 'interim', false ),
			'challenge'   => $challenge->public_id(),
		];
	}

	/* ─────────────────────────── 第二步頁 ─────────────────────────── */

	public static function login_page(): void {
		self::page( 'login' );
	}

	public static function front_page(): void {
		if ( self::on_front_shell() ) {
			self::page( 'front' );
		}
	}

	/** 兩種外殼共用。每一條路都在這裡結束請求。 */
	private static function page( string $shell ): void {
		self::headers( $shell );
		$challenge = YSTwoFactorChallenge::from_cookie();
		$user      = null === $challenge ? null : $challenge->user();
		if ( null === $user ) {
			self::missing( $shell );
		}
		if ( self::is_session( $challenge ) ) {
			$here = YSTwoFactorGate::session_user();
			if ( null === $here || (int) $here->ID !== (int) $user->ID ) {
				$challenge->consume(); // 登出了、或換了別人。
				self::missing( $shell );
			}
			wp_set_current_user( (int) $user->ID ); // 補驗期間當成沒登入（YSTwoFactorGate::check_session()），這一頁要知道是誰。
		}

		$error = '';
		if ( YSTwoFactorRequest::is_post() ) {
			$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 還沒登入，用綁這次挑戰的防偽代碼
			$input = YSTwoFactorScreen::input( $post );
			if ( ! hash_equals( $challenge->public_id(), $input['challenge'] ) || ! $challenge->csrf_ok( $input['csrf'] ) ) {
				$error = __( '這一頁已經更新過，請再輸入一次。', 'ys-admin-menu' );
			} elseif ( 'cancel' === $input['do'] ) {
				self::cancel( $challenge, $user, $shell );
			} else {
				$error = self::submit( $challenge, $user, $shell, $input, $post );
			}
		}
		self::show( $shell, $error );
		exit;
	}

	/** 處理送出的表單。 @param array<string,mixed> $input @param array<string,mixed> $post @return string 要顯示的錯誤；沒有就是空字串。 */
	private static function submit( YSTwoFactorChallenge $challenge, \WP_User $user, string $shell, array $input, array $post ): string {
		if ( $challenge->get( 'identity' ) ) {
			return self::wizard( $challenge, $user, $shell, $post );
		}
		if ( isset( $post[ YSTwoFactorWizard::FIELD ] ) ) {
			return ''; // 還沒確認身分，不收設定的步驟。
		}
		if ( 'switch' === $input['do'] || 'send' === $input['do'] ) {
			$ready = self::ready( $challenge, $user, 'switch' === $input['do'] ? $input['to'] : (string) $challenge->get( 'method', '' ) );
			return is_wp_error( $ready ) ? $ready->get_error_message() : '';
		}

		$passed = self::attempt( $challenge, $user, $input );
		if ( is_wp_error( $passed ) ) {
			if ( self::RESTART === $passed->get_error_code() && null === YSTwoFactorChallenge::from_cookie() ) {
				self::ended( $shell, $passed->get_error_message(), (bool) $challenge->get( 'interim', false ), self::data( $challenge, $user, '' ) );
			}
			if ( 'passkey' === $input['method'] ) {
				self::ready( $challenge, $user, 'passkey' ); // 同一個通行密鑰的挑戰不給第二次。
			}
			return $passed->get_error_message();
		}
		if ( 'setup' !== $passed['purpose'] ) {
			self::complete( $user, $passed, $shell, $challenge );
		}
		return '';
	}

	/** 設定精靈的一步。 @param array<string,mixed> $post */
	private static function wizard( YSTwoFactorChallenge $challenge, \WP_User $user, string $shell, array $post ): string {
		$result = YSTwoFactorMutex::run(
			(int) $user->ID,
			static function () use ( $challenge, $user, $post ) {
				$challenge = $challenge->fresh();
				if ( null === $challenge ) {
					return self::restart_error();
				}
				if ( ! isset( $post[ YSTwoFactorWizard::FIELD ] ) ) {
					return ''; // 重新整理了前一頁（確認身分那一頁）：照目前的步驟顯示。
				}
				$step = YSTwoFactorWizard::handle( $user, (array) $challenge->get( 'wizard', [] ), $post );
				if ( ! $step['done'] ) {
					$challenge->set( [ 'wizard' => $step['state'] ] );
					$challenge->extend( YSTwoFactorChallenge::SETUP_TTL );
					return '';
				}
				$data = self::data( $challenge, $user, $step['method'] );
				if ( ! $challenge->consume() ) {
					return self::restart_error();
				}
				YSTwoFactorGate::grant( (int) $user->ID, $step['method'] );
				return $data;
			},
			self::busy()
		);
		if ( is_wp_error( $result ) ) {
			if ( null === YSTwoFactorChallenge::from_cookie() ) {
				self::ended( $shell, $result->get_error_message(), (bool) $challenge->get( 'interim', false ), self::data( $challenge, $user, '' ) );
			}
			return $result->get_error_message();
		}
		if ( is_array( $result ) ) {
			self::complete( $user, $result, $shell, $challenge );
		}
		return '';
	}

	/** 畫出目前這一步。 */
	private static function show( string $shell, string $error ): void {
		$challenge = YSTwoFactorChallenge::from_cookie();
		$user      = null === $challenge ? null : $challenge->user();
		if ( null === $user ) {
			self::ended( $shell, '' !== $error ? $error : self::restart_error()->get_error_message(), false );
		}
		$interim = (bool) $challenge->get( 'interim', false );
		if ( $challenge->get( 'identity' ) ) {
			$form = [ 'action' => self::url( $shell ), 'hidden' => [ YSTwoFactorScreen::FIELD_CHALLENGE => $challenge->public_id(), YSTwoFactorScreen::FIELD_CSRF => $challenge->csrf() ] ];
			$state = (array) $challenge->get( 'wizard', [] );
			if ( '' !== $error ) {
				$state['error'] = $error;
			}
			YSTwoFactorScreen::page( $shell, YSTwoFactorWizard::render( $user, $state, $form, $shell ), [ 'title' => YSTwoFactorScreen::title_for( 'wizard' ), 'interim' => $interim ] );
			return;
		}

		$methods = self::methods( $challenge, $user );
		$method  = (string) $challenge->get( 'method', '' );
		$method  = in_array( $method, $methods, true ) ? $method : (string) ( $methods[0] ?? '' );
		if ( '' !== $method && ! in_array( $method, (array) $challenge->get( 'tried', [] ), true ) ) {
			// 第一次看到這種方式才準備（寄信、取通行密鑰選項）；重新整理用存著的，不會再寄一封。
			$ready     = self::ready( $challenge, $user, $method );
			$error     = '' === $error && is_wp_error( $ready ) ? $ready->get_error_message() : $error;
			$challenge = YSTwoFactorChallenge::from_cookie() ?? $challenge;
		}
		if ( '' === $error && '' !== $method ) {
			$locked = self::locked( $user, $method );
			$error  = null === $locked ? '' : $locked->get_error_message();
		}
		$clients = (array) $challenge->get( 'clients', [] );
		$view    = [
			'action'        => self::url( $shell ),
			'challenge'     => $challenge->public_id(),
			'csrf'          => $challenge->csrf(),
			'purpose'       => $challenge->purpose(),
			'methods'       => $methods,
			'method'        => $method,
			'client'        => (array) ( $clients[ $method ] ?? [] ),
			'error'         => $error,
			'remember_days' => YSTwoFactorTrouble::attempt( static fn(): int => YSTwoFactorPolicy::remember_days( $user ), 0 ),
			'account'       => self::mask( (string) $user->user_login ),
			'interim'       => $interim,
			'cancel_to'     => (string) $challenge->get( 'cancel_to', '' ),
		];
		YSTwoFactorScreen::page( $shell, YSTwoFactorScreen::render( $view, $shell ), [ 'title' => YSTwoFactorScreen::title_for( $challenge->purpose() ), 'interim' => $interim ] );
	}

	/* ─────────────────────────── 完成、取消、失效 ─────────────────────────── */

	/** 通過了。 @param array<string,mixed> $data */
	private static function complete( \WP_User $user, array $data, string $shell, YSTwoFactorChallenge $challenge ): void {
		$customize = (bool) $challenge->get( 'customize', false );
		if ( self::is_session( $challenge ) ) {
			YSTwoFactorGate::session_passed( (int) $user->ID, (string) $data['method'], (string) $challenge->get( 'of', '' ) );
			if ( $data['interim'] ) {
				self::interim_success( $customize );
			}
			self::go( (string) $data['redirect_to'], self::home_of( $user ) );
		}
		/**
		 * 第二步通過了，由誰來完成登入。
		 *
		 * @param null|array{redirect:string}|\WP_Error $result null＝由這裡發登入狀態；[ 'redirect' => 網址 ]＝已經完成；WP_Error＝沒辦法完成。
		 * @param \WP_User                              $user
		 * @param string                                $method 用什麼方式通過。
		 * @param array<string,mixed>                   $data   見 verify()。
		 */
		$result = apply_filters( 'ys_admin_menu_2fa_finish', null, $user, (string) $data['method'], $data );
		if ( is_wp_error( $result ) ) {
			self::ended( $shell, $result->get_error_message(), (bool) $data['interim'], $data );
		}
		if ( is_array( $result ) ) {
			self::go( (string) ( $result['redirect'] ?? '' ), self::home_of( $user ) );
		}
		self::sign_in( $user, (bool) $data['remember'] );
		if ( $data['interim'] ) {
			self::interim_success( $customize );
		}
		/**
		 * 登入完成之後要去哪裡。
		 *
		 * @param string              $url
		 * @param \WP_User            $user
		 * @param array<string,mixed> $data 見 verify()。
		 */
		$to = apply_filters( 'ys_admin_menu_2fa_redirect', self::after_login( $user, $data ), $user, $data );
		self::go( is_string( $to ) ? $to : '', self::home_of( $user ) );
	}

	/** 發登入狀態，照 wp_signon() 密碼正確之後做的事。 */
	private static function sign_in( \WP_User $user, bool $remember ): void {
		global $auth_secure_cookie, $wpdb;
		$user_id = (int) $user->ID;
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- 核心的 hook 與變數
		$secure             = (bool) apply_filters( 'secure_signon_cookie', is_ssl() || (bool) get_user_option( 'use_ssl', $user_id ), [ 'user_login' => $user->user_login, 'user_password' => '', 'remember' => $remember ] );
		$auth_secure_cookie = $secure;
		wp_set_auth_cookie( $user_id, $remember, $secure );
		if ( '' !== (string) $user->user_activation_key ) {
			$wpdb->update( $wpdb->users, [ 'user_activation_key' => '' ], [ 'ID' => $user_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_user_cache( $user );
			$user->user_activation_key = '';
		}
		do_action( 'wp_login', $user->user_login, $user );
		// phpcs:enable
	}

	/** 照 wp-login.php 登入之後的規則決定去哪裡；前台不套後台的規則。 @param array<string,mixed> $data */
	private static function after_login( \WP_User $user, array $data ): string {
		$wanted = (string) $data['redirect_to'];
		if ( 'login' !== $data['shell'] ) {
			return '' !== $wanted ? $wanted : self::home_of( $user );
		}
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 核心的 hook
		$to = apply_filters( 'login_redirect', '' !== $wanted ? $wanted : admin_url(), $wanted, $user );
		$to = is_string( $to ) ? $to : '';
		if ( user_can( $user, 'manage_options' ) ) {
			$interval = (int) apply_filters( 'admin_email_check_interval', 6 * MONTH_IN_SECONDS );
			if ( $interval > 0 && time() > (int) get_option( 'admin_email_lifespan' ) ) {
				return add_query_arg( [ 'action' => 'confirm_admin_email', 'wp_lang' => get_user_locale( $user ) ], wp_login_url( $to ) );
			}
		}
		// phpcs:enable
		if ( in_array( $to, [ '', 'wp-admin/', admin_url() ], true ) && ! user_can( $user, 'edit_posts' ) ) {
			return user_can( $user, 'read' ) ? admin_url( 'profile.php' ) : home_url();
		}
		return '' !== $to ? $to : admin_url();
	}

	/** 登入逾時的小視窗：印出核心看得懂的成功頁，它會自己關掉視窗。 */
	private static function interim_success( bool $customize ): void {
		$GLOBALS['interim_login'] = 'success'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-login.php 自己也是這樣做
		if ( ! function_exists( 'login_header' ) ) {
			self::go( '', home_url( '/' ) );
		}
		if ( $customize ) {
			wp_enqueue_script( 'customize-base' );
		}
		login_header( '', '<p class="message">' . esc_html__( 'You have logged in successfully.', 'default' ) . '</p>' );
		echo '</div>';
		do_action( 'login_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 核心的 hook
		if ( $customize ) {
			wp_print_inline_script_tag( 'setTimeout( function(){ new wp.customize.Messenger({ url: ' . wp_json_encode( wp_customize_url() ) . ', channel: "login" }).send("login") }, 1000 );' );
		}
		echo '</body></html>';
		exit;
	}

	/** 取消。登入到一半的回登入頁；已經登入、要補驗的登出。 */
	private static function cancel( YSTwoFactorChallenge $challenge, \WP_User $user, string $shell ): void {
		$to      = (string) $challenge->get( 'cancel_to', '' );
		$wanted  = (string) $challenge->get( 'redirect_to', '' );
		$interim = (bool) $challenge->get( 'interim', false );
		$session = self::is_session( $challenge );
		$confirm = 'confirm' === $challenge->purpose();
		$challenge->consume();
		if ( $confirm ) {
			self::go( $wanted, self::home_of( $user ) );
		}
		if ( $session ) {
			wp_logout();
		}
		self::go( $to, self::restart_url( $shell, $interim, $session ? '' : $wanted ) );
	}

	/**
	 * 沒有進行中的挑戰：過期、次數用完、換了瀏覽器、已經在另一個分頁做完。
	 * 每一條路最多轉一次，最後停在一個有按鈕的頁面。檢查出錯、問不出他還欠不欠第二步時也一樣。
	 */
	private static function missing( string $shell ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- 只看有沒有
		$again   = isset( $_GET[ self::AGAIN ] );
		$user    = null;
		$owes    = false;
		$started = null;
		$failed  = false;
		try {
			$user    = YSTwoFactorGate::session_user();
			$owes    = null !== $user && YSTwoFactorGate::session_owes( $user );
			$started = $owes && ! $again ? YSTwoFactorGate::start_session( $user, $shell ) : null;
		} catch ( \Throwable $e ) {
			YSTwoFactorTrouble::note( $e );
			$failed = true;
		}
		if ( $failed ) {
			self::ended( $shell, YSTwoFactorTrouble::message(), isset( $_REQUEST['interim-login'] ) );
		}
		if ( null !== $user && ! $owes ) {
			self::go( '', self::home_of( $user ) ); // 另一個分頁已經做完了。
		}
		if ( null !== $user && ! $again ) {
			if ( null === $started ) {
				self::ended( $shell, YSTwoFactorGate::unavailable_message(), false );
			}
			self::go( add_query_arg( self::AGAIN, '1', $started['redirect_to'] ), self::url( $shell ) );
		}
		$interim = isset( $_REQUEST['interim-login'] );
		// 連按兩下時，前一次可能已經登入成功：用新的登入狀態再看一次。
		if ( null === $user && YSTwoFactorRequest::is_post() ) {
			self::go( $interim ? add_query_arg( 'interim-login', '1', self::url( $shell ) ) : self::url( $shell ), home_url( '/' ) );
		}
		// phpcs:enable
		self::ended( $shell, self::restart_error()->get_error_message(), $interim );
	}

	/** 這次登入沒辦法繼續：說明原因，給一顆重新登入的按鈕。不自動轉頁，不會繞圈。 @param array<string,mixed> $login 見 restart_url()。 */
	private static function ended( string $shell, string $message, bool $interim, array $login = [] ): void {
		$url  = self::restart_url( $shell, $interim, '', $login );
		$body = '<div class="ys2fa ys2fa--' . esc_attr( $shell ) . ' ys2fa--ended"><p class="ys2fa-lead" role="alert">' . esc_html( $message ) . '</p>'
			. '<p class="ys2fa-submit"><a class="' . ( 'login' === $shell ? 'button button-primary button-large' : 'ys2fa-btn ys2fa-btn--primary' ) . '" href="' . esc_url( $url ) . '">' . esc_html__( '重新登入', 'ys-admin-menu' ) . '</a></p></div>';
		YSTwoFactorScreen::page( $shell, $body, [ 'title' => YSTwoFactorScreen::title_for( 'login' ), 'interim' => $interim ] );
		exit;
	}

	/** 重新登入要去哪裡。前台不可以給後台登入網址。 @param array<string,mixed> $login 這次登入開始時的資料（data()）；不知道是哪一次就是空的。 */
	private static function restart_url( string $shell, bool $interim, string $wanted, array $login = [] ): string {
		if ( 'login' === $shell ) {
			$url = site_url( 'wp-login.php', 'login' );
			$url = '' !== $wanted ? add_query_arg( 'redirect_to', rawurlencode( $wanted ), $url ) : $url;
			return $interim ? add_query_arg( 'interim-login', '1', $url ) : $url;
		}
		/**
		 * 前台的「重新登入」要去哪裡。不可以是後台登入網址。
		 *
		 * @param string $url   預設首頁。
		 * @param string $shell 一律是 front。
		 * @param array  $login v1.14.0：這次登入開始時的資料（redirect_to、context 等，見 verify()）；不知道是哪一次就是空陣列。
		 */
		$url = apply_filters( 'ys_admin_menu_2fa_restart_url', home_url( '/' ), $shell, $login );
		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}

	/* ─────────────────────────── 小工具 ─────────────────────────── */

	/** 這次是不是「已經登入的人」在補驗或再確認（通過後補標記，不發新的登入狀態）。 */
	private static function is_session( YSTwoFactorChallenge $challenge ): bool {
		return in_array( $challenge->purpose(), [ 'session', 'confirm' ], true ) || 'session' === $challenge->get( 'next' );
	}

	/** 沒有別的地方可以去時回哪裡；分不出來就回首頁。 */
	private static function home_of( \WP_User $user ): string {
		return YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::is( $user ), false ) ? admin_url() : home_url( '/' );
	}

	/** 遮過的帳號名稱：確認「是哪一個帳號」就好，旁邊的人看不到全名。 */
	private static function mask( string $login ): string {
		$at   = strpos( $login, '@' );
		$name = false === $at ? $login : substr( $login, 0, $at );
		$tail = false === $at ? '' : substr( $login, $at );
		$cut  = static fn( int $from, int $length ): string => function_exists( 'mb_substr' ) ? mb_substr( $name, $from, $length ) : substr( $name, $from, $length );
		$long = ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) > 4;
		return $cut( 0, $long ? 2 : 1 ) . '***' . ( $long ? $cut( -1, 1 ) : '' ) . $tail;
	}

	private static function headers( string $shell ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- 快取外掛共用的常數
		}
		nocache_headers();
		if ( headers_sent() ) {
			return;
		}
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: SAMEORIGIN' ); // 登入逾時的小視窗是同站的框架。
		// 不用 no-referrer：送出表單時瀏覽器會把來源寫成 null，登入次數限制會把舊瀏覽器當成別的網站送來的。
		header( 'Referrer-Policy: same-origin' );
		if ( 'front' === $shell ) {
			status_header( 200 );
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		}
	}

	/** 轉頁並結束。不是同站網址時用 $fallback（自己組的網址）。 */
	private static function go( string $url, string $fallback ): void {
		$safe = YSTwoFactorRequest::safe_url( $url, PHP_INT_MAX );
		wp_redirect( '' !== $safe ? $safe : $fallback, 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- 上一行驗過；wp_safe_redirect() 不認得跟首頁不同主機的後台
		exit;
	}
}
