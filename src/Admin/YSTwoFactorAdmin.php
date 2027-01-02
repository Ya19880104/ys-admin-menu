<?php
/**
 * 「兩步驟登入」頁（v1.13.0）：設定、使用者兩個分頁。名單與對別人的動作在 YSTwoFactorUsers。
 *
 * 存檔的原則是不讓任何人把自己或別人鎖在外面：
 * - 打開之前檢查衝突外掛、加密函式、資料表，有一項不行就不開，欄位旁邊寫原因。
 * - 把管理員設成「必須」之前，按下去的人要先設定好自己的。其他設定照存，管理員先存成「可選」，
 *   畫面直接帶他設定，做完就存成「必須」。這樣就算中途關掉視窗，也沒有人被要求做還做不到的事。
 * - 沒有任何後台帳號能用的方式時，不能存成「必須」。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryDiff;
use YangSheep\AdminMenu\Security\YSLoginGuardNotices;
use YangSheep\AdminMenu\Security\YSLoginGuardSchema;
use YangSheep\AdminMenu\Security\YSLoginGuardStore;
use YangSheep\AdminMenu\Security\YSSecretBox;
use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\Integrations\YSCartLogin;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactor;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorAssets;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorConflicts;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethods;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSchema;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorAdmin {

	public const PAGE_SLUG = 'ys-admin-menu-two-factor';

	public const ACTION_SAVE      = 'ys_admin_menu_2fa_save';
	public const ACTION_APPLY     = 'ys_admin_menu_2fa_apply';
	public const ACTION_CANCEL    = 'ys_admin_menu_2fa_apply_cancel';
	public const ACTION_USER      = 'ys_admin_menu_2fa_user';
	public const ACTION_UNLOCK_IP = 'ys_admin_menu_2fa_unlock_ip';

	/** 等按的人設定好自己之後才存的規則（transient，後面接使用者編號）。 */
	private const PENDING = 'ys_admin_menu_2fa_pending_';

	/** 沒有存成的表單內容與原因，重新打開時還在（transient，後面接使用者編號）。只放設定，沒有秘密。 */
	private const DRAFT = 'ys_admin_menu_2fa_draft_';

	/** 一頁最多列幾個鎖定中的 IP；更多的到登入次數限制的「鎖定與紀錄」看。 */
	private const LOCKED_IPS = 50;

	/** 掛存檔與使用者動作的處理。 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION_SAVE, [ self::class, 'handle_save' ] );
		add_action( 'admin_post_' . self::ACTION_APPLY, [ self::class, 'handle_apply' ] );
		add_action( 'admin_post_' . self::ACTION_CANCEL, [ self::class, 'handle_cancel' ] );
		add_action( 'admin_post_' . self::ACTION_USER, [ self::class, 'handle_user' ] );
		add_action( 'admin_post_' . self::ACTION_UNLOCK_IP, [ self::class, 'handle_unlock_ip' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
	}

	/** @param array<string,string> $args */
	public static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::PAGE_SLUG ], $args ), admin_url( 'admin.php' ) );
	}

	public static function enqueue(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- 只看現在是哪一頁
		if ( self::PAGE_SLUG !== $page || ! YSAccess::can_manage() ) {
			return;
		}
		if ( [] !== self::pending( get_current_user_id() ) ) {
			YSTwoFactorAssets::enqueue( 'admin' );
		}
		YSTwoFactorProfile::enqueue_own();
		YSAdminUi::enqueue_toast();
	}

	/* ─────────────────────────── 畫面 ─────────────────────────── */

	public static function render(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足。', 'ys-admin-menu' ), '', [ 'response' => 403 ] );
		}
		$get     = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定顯示什麼
		$get     = is_array( $get ) ? $get : [];
		$tab     = 'users' === ( $get['tab'] ?? '' ) ? 'users' : 'settings';
		$toast   = self::message( $get );
		$blocked = self::blocked_reason();
		if ( 'users' === $tab ) {
			$filters = YSTwoFactorUsers::filters( $get );
			$active  = YSTwoFactor::is_active();
			$list    = $active ? YSTwoFactorUsers::page( $filters, time() ) : [ 'rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1 ];
			$roles   = YSTwoFactorUsers::roles();
			$locked  = self::locked_ips();
		} else {
			$user    = wp_get_current_user();
			$pending = '' === $blocked && [] !== self::pending( $user->ID );
			$ready   = $pending && self::is_ready( $user, YSTwoFactorSettings::get() );
			$wizard  = $pending && ! $ready ? YSTwoFactorProfile::wizard( $user ) : '';
			$view    = '' === $blocked && ! $pending ? self::settings_view( $user ) : [];
		}
		include YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/two-factor.php';
	}

	/** 整個功能在這個站不能用的原因；可以用就是空字串。 */
	private static function blocked_reason(): string {
		$reasons = [
			'multisite' => __( '多站網路目前不提供兩步驟登入。', 'ys-admin-menu' ),
			'constant'  => __( 'wp-config.php 裡的 YS_ADMIN_MENU_2FA_DISABLED 把兩步驟登入整個停用了。拿掉那一行就會照原本的設定恢復。', 'ys-admin-menu' ),
		];
		return $reasons[ YSTwoFactor::off_reason() ] ?? '';
	}

	/**
	 * 設定分頁要用的東西。上一次沒存成時，顯示當時填的內容與原因（只顯示一次）。
	 *
	 * @return array<string,mixed>
	 */
	private static function settings_view( \WP_User $user ): array {
		$stored = YSTwoFactorSettings::get();
		$draft  = get_transient( self::DRAFT . $user->ID );
		$errors = [];
		$values = $stored;
		if ( is_array( $draft ) && is_array( $draft['values'] ?? null ) ) {
			delete_transient( self::DRAFT . $user->ID );
			$values = YSTwoFactorSettings::sanitize( $draft['values'] );
			// 一種都沒勾時，照他送出的樣子顯示，不要替他全部勾起來。
			$values['methods'] = array_values( array_intersect( YSTwoFactorSettings::METHODS, (array) ( $draft['values']['methods'] ?? [] ) ) );
			$errors            = array_map( 'strval', (array) ( $draft['errors'] ?? [] ) );
		}
		$roles = YSTwoFactorUsers::roles();
		$count = YSTwoFactorUsers::role_counts();
		$rules = 'custom' === $values['scope'] || [] !== $values['roles'] ? $values['roles'] : YSTwoFactorSettings::rules_of( $values );
		foreach ( $roles as $slug => $role ) {
			$roles[ $slug ]['rule']  = (string) ( $rules[ $slug ] ?? 'off' );
			$roles[ $slug ]['count'] = $count[ $slug ] ?? 0;
		}
		$conflicts = YSTwoFactorConflicts::active();
		return [
			'values'      => $values,
			'errors'      => $errors,
			'roles'       => $roles,
			'conflicts'   => $conflicts,
			// 已經開著的不擋：只提醒，不替他關掉。
			'can_enable'  => $stored['enabled'] || [] === $conflicts,
			'woocommerce' => class_exists( 'WooCommerce' ) ? '' : __( '這個網站沒有啟用 WooCommerce。', 'ys-admin-menu' ),
			'yscart'      => self::yscart_reason(),
		];
	}

	/** YS CART 會員中心不能用的原因；可以用就是空字串。 */
	private static function yscart_reason(): string {
		if ( ! YSCartLogin::active() ) {
			return __( '這個網站沒有啟用 YS CART。', 'ys-admin-menu' );
		}
		return YSCartLogin::contract() < 2 ? __( '需要較新的 YS CART。', 'ys-admin-menu' ) : '';
	}

	/** 目前被登入次數限制鎖住的 IP（沒開那個功能、沒有人被鎖都是空的）。 @return array<int,array{key:string,label:string,username:string,until:int}> */
	private static function locked_ips(): array {
		if ( ! YSLoginGuardSchema::is_ready() ) {
			return [];
		}
		$out = [];
		foreach ( YSLoginGuardStore::list_rows( time(), true, '', self::LOCKED_IPS ) as $row ) {
			$out[] = [
				'key'      => (string) $row['ip_key'],
				'label'    => YSLoginGuardNotices::describe_key( (string) $row['ip_key'] ),
				'username' => YSLoginGuardStore::sanitize_username( (string) $row['last_username'] ),
				'until'    => (int) $row['locked_until'],
			];
		}
		return $out;
	}

	/**
	 * 做完的提示。網址上只有代碼，文字都在這裡。
	 *
	 * @param array<string,mixed> $get
	 * @return array{ok:bool,text:string} text 是空字串＝沒有提示。
	 */
	private static function message( array $get ): array {
		$done = [
			'saved'             => __( '已儲存', 'ys-admin-menu' ),
			'applied'           => __( '你已經設定好了，管理員也已經存成必須', 'ys-admin-menu' ),
			'extended'          => __( '已經延長', 'ys-admin-menu' ),
			'unextended'        => __( '已經取消延長', 'ys-admin-menu' ),
			'unlocked'          => __( '已經解除暫停，現在就能再輸入驗證碼', 'ys-admin-menu' ),
			'reset'             => __( '已經重設，並登出這個人的所有裝置', 'ys-admin-menu' ),
			'logged_out'        => __( '已經登出這個人的所有裝置', 'ys-admin-menu' ),
			'logged_out_others' => __( '已經登出你的其他裝置', 'ys-admin-menu' ),
			'reminded'          => __( '提醒信已經寄出', 'ys-admin-menu' ),
			'unlocked_ip'       => __( '已經解鎖這個 IP', 'ys-admin-menu' ),
		];
		$error = [
			'not_saved'   => __( '還沒存成，原因寫在欄位旁邊', 'ys-admin-menu' ),
			'not_ready'   => __( '你還沒設定完成，管理員還沒有存成必須', 'ys-admin-menu' ),
			'bad_days'    => __( '沒有延長。請用畫面上的天數按鈕再試一次', 'ys-admin-menu' ),
			'own_page'    => __( '自己的設定請到「個人資料 › 兩步驟登入」改', 'ys-admin-menu' ),
			'no_reminder' => __( '沒有寄信：這個人已經設定好，或不需要設定', 'ys-admin-menu' ),
			'mail_failed' => __( '信寄不出去。請先確認網站能寄信，再按一次', 'ys-admin-menu' ),
			'not_allowed' => __( '沒有做：你不能改這個帳號', 'ys-admin-menu' ),
			'trouble'     => __( '沒有做完，請再按一次。一直不行時，原因在網站的錯誤紀錄', 'ys-admin-menu' ),
			'unlock_ip'   => __( '沒有解鎖。請重新整理這一頁，看看它是不是已經解開了', 'ys-admin-menu' ),
		];
		if ( is_string( $get['done'] ?? null ) && isset( $done[ $get['done'] ] ) ) {
			return [ 'ok' => true, 'text' => $done[ $get['done'] ] ];
		}
		if ( is_string( $get['error'] ?? null ) && isset( $error[ $get['error'] ] ) ) {
			return [ 'ok' => false, 'text' => $error[ $get['error'] ] ];
		}
		return [ 'ok' => true, 'text' => '' ];
	}

	/* ─────────────────────────── 存設定 ─────────────────────────── */

	/** admin-post：存設定。 */
	public static function handle_save(): void {
		self::guard( self::ACTION_SAVE );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read_form() 與 YSTwoFactorSettings::sanitize() 逐欄清理
		$form = is_array( $post ) && is_array( $post['tf'] ?? null ) ? $post['tf'] : [];
		if ( '1' !== ( $form['present'] ?? '' ) ) {
			// 沒有整張表單的請求不當成「全部沒勾」。
			self::go( [] );
		}
		$user   = wp_get_current_user();
		$result = self::save( self::read_form( $form ), $user );
		if ( [] !== $result['errors'] ) {
			set_transient( self::DRAFT . $user->ID, [ 'values' => $result['values'], 'errors' => $result['errors'] ], 10 * MINUTE_IN_SECONDS );
			self::go( [ 'error' => 'not_saved' ] );
		}
		self::go( $result['pending'] ? [] : [ 'done' => 'saved' ] );
	}

	/**
	 * 表單內容整理成設定。反灰的開關瀏覽器不會送，保留原本存的。
	 *
	 * @param array<string,mixed> $form
	 * @return array<string,mixed>
	 */
	private static function read_form( array $form ): array {
		$old = YSTwoFactorSettings::get();
		$raw = [
			'scope'                => $form['scope'] ?? $old['scope'],
			'roles'                => is_array( $form['roles'] ?? null ) ? $form['roles'] : $old['roles'],
			'grace_days'           => $form['grace_days'] ?? '',
			'methods'              => is_array( $form['methods'] ?? null ) ? $form['methods'] : [],
			'remember_member_days' => $form['remember_member_days'] ?? '',
			'remember_admin_days'  => $form['remember_admin_days'] ?? '',
			'social_member'        => $form['social_member'] ?? $old['social_member'],
			'issuer'               => is_string( $form['issuer'] ?? null ) ? $form['issuer'] : '',
		];
		foreach ( [ 'enabled', 'email_only_admin', 'passkey_login', 'woocommerce', 'yscart' ] as $flag ) {
			$raw[ $flag ] = ! empty( $form[ $flag ] );
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			$raw['woocommerce'] = $old['woocommerce'];
		}
		if ( '' !== self::yscart_reason() ) {
			$raw['yscart'] = $old['yscart'];
		}
		return $raw;
	}

	/**
	 * 檢查並存檔。權限與 nonce 由呼叫的人先驗過。
	 *
	 * @param array<string,mixed> $raw read_form() 的結果。
	 * @return array{errors:array<string,string>,pending:bool,values:array<string,mixed>}
	 *   errors：欄位 => 原因，有任何一個就完全沒存。pending：管理員的「必須」要等他設定好自己才存。
	 */
	private static function save( array $raw, \WP_User $user ): array {
		$old    = YSTwoFactorSettings::get();
		$new    = YSTwoFactorSettings::sanitize( $raw );
		$errors = $new['enabled'] ? self::problems( $raw, $new, $old, $user ) : ( [] === $raw['methods'] ? [ 'methods' => self::text_no_method() ] : [] );
		if ( [] !== $errors ) {
			return [ 'errors' => $errors, 'pending' => false, 'values' => $raw ];
		}
		$pending = $new['enabled'] && self::requires( $user, $new ) && ! self::is_ready( $user, $new ) && ! ( $old['enabled'] && self::requires( $user, $old ) );
		if ( $pending ) {
			set_transient( self::PENDING . $user->ID, [ 'scope' => $new['scope'], 'roles' => $new['roles'] ], DAY_IN_SECONDS );
			$new = self::without_requirement_on( $user, $new );
		} else {
			delete_transient( self::PENDING . $user->ID );
		}
		self::store( $new, $old );
		return [ 'errors' => [], 'pending' => $pending, 'values' => $raw ];
	}

	/**
	 * 不能存的原因。
	 *
	 * @param array<string,mixed> $raw 送出的內容。
	 * @param array<string,mixed> $new 清理過的。
	 * @param array<string,mixed> $old 目前存的。
	 * @return array<string,string> 欄位 => 原因。
	 */
	private static function problems( array $raw, array $new, array $old, \WP_User $user ): array {
		$errors = [];
		$usable = [];
		foreach ( $new['methods'] as $method ) {
			$class = YSTwoFactorMethods::get( $method );
			if ( null !== $class && $class::available() ) {
				$usable[] = $method;
			}
		}
		if ( [] === array_intersect( YSTwoFactorSettings::METHODS, (array) $raw['methods'] ) ) {
			$errors['methods'] = self::text_no_method();
		} elseif ( [] === $usable ) {
			$errors['methods'] = __( '勾選的方式這個網站都還不能用，請再勾一種。', 'ys-admin-menu' );
		} elseif ( [ 'email' ] === $usable && ! $new['email_only_admin'] && self::requires_staff( $new ) ) {
			$errors['methods'] = __( '後台帳號設成必須時，不能只剩 Email 驗證碼。請再勾一種，或打開「後台帳號可以只用 Email 驗證碼」。', 'ys-admin-menu' );
		}
		if ( $old['enabled'] && self::requires( $user, $new ) && self::requires( $user, $old ) && ! self::is_ready( $user, $new ) ) {
			// 按的人已經被要求、還沒設定好：不可以把自己的期限存成馬上到期。
			if ( self::is_ready( $user, $old ) ) {
				$errors['email_only_admin'] = __( '你自己目前只設定了 Email 驗證碼。先到「個人資料 › 兩步驟登入」再加一種，才能關掉這一項。', 'ys-admin-menu' );
			} elseif ( $new['grace_days'] < $old['grace_days'] ) {
				$errors['grace_days'] = __( '你自己還沒設定兩步驟登入。先到「個人資料 › 兩步驟登入」設定好，才能縮短天數。', 'ys-admin-menu' );
			}
		}
		if ( ! $old['enabled'] ) {
			$conflicts = YSTwoFactorConflicts::active();
			if ( [] !== $conflicts ) {
				$errors['enabled'] = self::text_conflict( $conflicts );
			} elseif ( ! YSSecretBox::available() ) {
				$errors['enabled'] = __( '這台主機沒有加密功能，驗證器的秘鑰沒辦法安全存放。請主機商打開 PHP 的 sodium，再回來開啟。', 'ys-admin-menu' );
			} elseif ( [] === $errors && ! YSTwoFactorSchema::ensure( true ) ) {
				$errors['enabled'] = __( '需要的資料表建不起來，所以沒有開啟。請主機商確認資料庫帳號可以建立資料表，再按一次儲存。', 'ys-admin-menu' );
			}
		}
		return $errors;
	}

	/** @param string[] $names */
	public static function text_conflict( array $names ): string {
		/* translators: %s: plugin names */
		return sprintf( __( '這個網站已經在用 %s 的兩步驟登入。兩套一起開，登入會問兩次或互相擋住；先關掉那一套，再回來開啟。', 'ys-admin-menu' ), implode( '、', $names ) );
	}

	private static function text_no_method(): string {
		return __( '至少勾一種。', 'ys-admin-menu' );
	}

	/**
	 * 存進去、寫進操作歷史、排好或拿掉提醒信的排程。
	 *
	 * @param array<string,mixed> $new
	 * @param array<string,mixed> $old
	 */
	private static function store( array $new, array $old ): void {
		$saved = YSTwoFactorSettings::save( $new );
		YSTwoFactorProfile::sync_schedule();
		unset( $saved['required_since'], $old['required_since'] );
		YSHistory::record(
			[
				'source'       => 'security',
				'event'        => '2fa_settings',
				'level'        => $old['enabled'] && ! $saved['enabled'] ? 'warning' : 'notice',
				'object_type'  => 'option',
				'object_id'    => YSTwoFactorSettings::OPTION,
				'object_label' => __( '兩步驟登入', 'ys-admin-menu' ),
				'changes'      => YSHistoryDiff::fields( $old, $saved ),
				'people'       => 'none',
			]
		);
	}

	/* ─────────────────────────── 先設定好自己，才能要求管理員 ─────────────────────────── */

	/**
	 * 等著存的規則。
	 *
	 * @return array{}|array{scope:string,roles:array<string,string>}
	 */
	private static function pending( int $user_id ): array {
		$pending = $user_id > 0 ? get_transient( self::PENDING . $user_id ) : false;
		return is_array( $pending ) && isset( $pending['scope'], $pending['roles'] ) && YSTwoFactor::is_active() ? $pending : [];
	}

	/** admin-post：設定好自己了，把管理員存成必須。 */
	public static function handle_apply(): void {
		self::guard( self::ACTION_APPLY );
		$user    = wp_get_current_user();
		$pending = self::pending( $user->ID );
		if ( [] === $pending ) {
			self::go( [] );
		}
		$old = YSTwoFactorSettings::get();
		$new = YSTwoFactorSettings::sanitize( array_merge( $old, $pending ) );
		if ( ! self::is_ready( $user, $new ) ) {
			self::go( [ 'error' => 'not_ready' ] );
		}
		$errors = self::problems( $new, $new, $old, $user );
		if ( [] !== $errors ) {
			set_transient( self::DRAFT . $user->ID, [ 'values' => $new, 'errors' => $errors ], 10 * MINUTE_IN_SECONDS );
			delete_transient( self::PENDING . $user->ID );
			self::go( [ 'error' => 'not_saved' ] );
		}
		delete_transient( self::PENDING . $user->ID );
		self::store( $new, $old );
		self::go( [ 'done' => 'applied' ] );
	}

	/** admin-post：先不要求管理員。 */
	public static function handle_cancel(): void {
		self::guard( self::ACTION_CANCEL );
		delete_transient( self::PENDING . get_current_user_id() );
		self::go( [] );
	}

	/** 照這份設定，這個人是不是「必須」（YSTwoFactorPolicy 只看已經存的，還沒存的要在這裡算）。 @param array<string,mixed> $settings */
	private static function requires( \WP_User $user, array $settings ): bool {
		$rules = YSTwoFactorSettings::rules_of( $settings );
		foreach ( self::roles_covering( $user ) as $role ) {
			if ( 'required' === ( $rules[ $role ] ?? 'off' ) ) {
				return true;
			}
		}
		return false;
	}

	/** 這個人算在哪些角色裡；能管理整個網站的一定也算管理員。 @return string[] */
	private static function roles_covering( \WP_User $user ): array {
		$roles = array_map( 'strval', (array) $user->roles );
		if ( YSStaff::is_admin( $user ) ) {
			$roles[] = 'administrator';
		}
		return array_values( array_unique( $roles ) );
	}

	/** 照這份設定，這個人現在已經設定完成（至少一種能用；不允許只用 Email 時，不能只有 Email；算不算後台帳號問不出來時當作算）。 @param array<string,mixed> $settings */
	private static function is_ready( \WP_User $user, array $settings ): bool {
		$usable = [];
		foreach ( YSTwoFactorUser::methods( (int) $user->ID ) as $method ) {
			$class = YSTwoFactorMethods::get( $method );
			if ( null !== $class && $class::available() && $class::usable( (int) $user->ID ) ) {
				$usable[] = $method;
			}
		}
		return [] !== $usable && ( [ 'email' ] !== $usable || $settings['email_only_admin'] || ! YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::is( $user ), true ) );
	}

	/** 有沒有把任何後台角色設成必須。 @param array<string,mixed> $settings */
	private static function requires_staff( array $settings ): bool {
		$roles = YSTwoFactorUsers::roles();
		foreach ( YSTwoFactorSettings::rules_of( $settings ) as $slug => $rule ) {
			if ( 'required' === $rule && ! empty( $roles[ $slug ]['staff'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** 會要求到這個人的角色先改成「可選」，其他角色照他選的。 @param array<string,mixed> $settings @return array<string,mixed> */
	private static function without_requirement_on( \WP_User $user, array $settings ): array {
		if ( 'custom' !== $settings['scope'] ) {
			$settings['scope'] = 'admins_optional';
			return $settings;
		}
		foreach ( self::roles_covering( $user ) as $role ) {
			if ( 'required' === ( $settings['roles'][ $role ] ?? 'off' ) ) {
				$settings['roles'][ $role ] = 'optional';
			}
		}
		return $settings;
	}

	/* ─────────────────────────── 使用者分頁的動作 ─────────────────────────── */

	/** admin-post：對一個人的動作。先看權限，再驗這個動作、這個對象自己的 nonce。 */
	public static function handle_user(): void {
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 下面逐欄驗證，nonce 名稱要先知道是哪個動作
		$post   = is_array( $post ) ? $post : [];
		// 天數按鈕（1／3／7／14 天）自己就是「延長」，送出來的是 days。
		$do     = isset( $post['do'] ) && is_string( $post['do'] ) ? sanitize_key( $post['do'] ) : ( isset( $post['days'] ) ? 'extend' : '' );
		$target = isset( $post['user'] ) && is_scalar( $post['user'] ) ? get_userdata( (int) $post['user'] ) : false;
		if ( ! YSTwoFactorUsers::is_action( $do ) || ! $target instanceof \WP_User || ! YSTwoFactorUsers::can_act_on( $target ) ) {
			wp_die( esc_html__( '你不能改這個帳號。', 'ys-admin-menu' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( YSTwoFactorUsers::nonce_action( $do, (int) $target->ID ), 'nonce_' . $do );
		$result = YSTwoFactorTrouble::attempt( static fn(): array => YSTwoFactorUsers::act( $do, $target, $post ), [ 'ok' => false, 'code' => 'trouble' ] );
		$back   = YSTwoFactorUsers::filter_args( YSTwoFactorUsers::filters( is_array( $post['back'] ?? null ) ? $post['back'] : [] ) );
		self::go( array_merge( [ 'tab' => 'users' ], $back, [ $result['ok'] ? 'done' : 'error' => $result['code'] ] ) );
	}

	/** admin-post：解開登入次數限制鎖住的 IP，沿用「登入安全」原本的動作，做完回到這一頁。 */
	public static function handle_unlock_ip(): void {
		self::guard( self::ACTION_UNLOCK_IP );
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- run_action() 會驗證格式
		$result = YSLoginSecurityAdmin::run_action( YSLoginSecurityAdmin::ACTION_UNLOCK, is_array( $post ) ? $post : [], time() );
		self::go( array_merge( [ 'tab' => 'users' ], isset( $result['done'] ) ? [ 'done' => 'unlocked_ip' ] : [ 'error' => 'unlock_ip' ] ) );
	}

	/* ─────────────────────────── 共用 ─────────────────────────── */

	/** 能使用本外掛，而且帶著這個動作自己的 nonce。 */
	private static function guard( string $action ): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足。', 'ys-admin-menu' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $action );
	}

	/** @param array<string,string> $args */
	private static function go( array $args ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}
}
