<?php
/**
 * 使用者與角色（v1.13.0）。
 *
 * 一個人一次操作只記一筆：WordPress 改一個使用者會先寫角色、再寫資料、最後才通知，外掛也可能在途中補寫，
 * 所以都等請求結束再跟原本的比。
 *
 * 權限不看是從哪個函式改的，看實際存著的權限欄位：改角色、加個別權限、直接寫那個欄位，最後都在同一個地方。
 *
 * 一般會員只寫「會員 #編號」；改了哪些欄位只給名稱。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;

defined( 'ABSPATH' ) || exit;

final class YSUserHistory {

	/** 個人資料裡看得懂、可以寫出前後值的欄位（一般會員的仍然只給名稱）。 */
	private const SHOWN_META = [ 'first_name', 'last_name', 'nickname', 'description', 'locale' ];

	/** 程式自己寫的、或另外有來源在記的。結尾是 * 的比開頭。 */
	private const META_SKIP = [
		'session_tokens',
		'_application_passwords',
		'_new_email',
		'default_password_nag',
		'dismissed_wp_pointers',
		'community-events-location',
		'*user_level',
		'*user-settings*',
		'*persisted_preferences',
		'*dashboard_quick_press_last_post_id',
		'*media_library_mode',
		'meta-box-order_*',
		'closedpostboxes_*',
		'metaboxhidden_*',
		'screen_layout_*',
		'manage*columnshidden',
		'*_per_page',
		'show_welcome_panel',
		'billing_*',
		'shipping_*',
		'wc_last_active',
		'last_update',
		'paying_customer',
		'_woocommerce_*',
		'_ys_*',
	];

	/**
	 * 這個請求動到的人。
	 *
	 * @var array<int,array{created:bool,self:bool,saved:bool,password:bool,caps:?array<string,bool>,old:array<string,string>}>
	 */
	private static array $people = [];

	/** 正在走重設密碼流程的（登入與安全那邊會記）。 @var array<int,bool> */
	private static array $resetting = [];

	/** 刪除之前先記下是誰。 @var array<int,array{label:string,role:string,staff:bool}> */
	private static array $leaving = [];

	/** 角色定義的原值。 @var null|array<string,mixed> */
	private static ?array $roles = null;

	/** 存著權限的使用者欄位。 */
	private static function caps_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . 'capabilities';
	}

	/** 正要寫入個人資料欄位（filter，只看）。 @param mixed $meta @param mixed $user @param mixed $update */
	public static function saving( $meta, $user, $update ): void {
		if ( $user instanceof \WP_User && $update ) {
			self::touch( $user->ID );
			self::$people[ $user->ID ]['saved'] = true;
		}
	}

	/** @param mixed $id */
	public static function created( $id ): void {
		$id = (int) $id;
		self::touch( $id );
		$by                             = YSHistoryContext::actor();
		self::$people[ $id ]['created'] = true;
		self::$people[ $id ]['self']    = null === $by || 'guest' === $by['type'];
	}

	/** @param mixed $id @param mixed $old */
	public static function updated( $id, $old ): void {
		$id = (int) $id;
		self::touch( $id );
		self::$people[ $id ]['saved'] = true;
		if ( [] === self::$people[ $id ]['old'] && $old instanceof \WP_User ) {
			self::$people[ $id ]['old'] = self::account( $old );
		}
	}

	/** @param mixed $password @param mixed $id */
	public static function password_set( #[\SensitiveParameter] $password, $id ): void {
		$id = (int) $id;
		// 登入成功時 WordPress 會把舊格式的密碼重新加密，密碼本身沒有變。重設密碼由登入與安全那邊記。
		if ( $id < 1 || doing_filter( 'authenticate' ) || isset( self::$resetting[ $id ] ) ) {
			return;
		}
		self::touch( $id );
		self::$people[ $id ]['password'] = true;
	}

	/** @param mixed $user */
	public static function password_resetting( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::$resetting[ $user->ID ] = true;
		}
	}

	/** @param mixed $id @param mixed $key */
	public static function meta_added( $id, $key ): void {
		self::meta_changed( 0, $id, $key );
	}

	/** 寫入之前。 @param mixed $ignored @param mixed $id @param mixed $key */
	public static function meta_changed( $ignored, $id, $key ): void {
		$id  = (int) $id;
		$key = (string) $key;
		if ( $id < 1 || isset( self::$leaving[ $id ] ) ) {
			return;
		}
		if ( self::caps_key() === $key ) {
			self::touch( $id );
			if ( null === self::$people[ $id ]['caps'] ) {
				$caps                        = get_user_meta( $id, $key, true );
				self::$people[ $id ]['caps'] = is_array( $caps ) ? $caps : [];
			}
			return;
		}
		if ( ( YSHooks::is_editing() || ! empty( self::$people[ $id ]['saved'] ) ) && ! self::skips_meta( $key ) ) {
			YSMetaWatch::note( 'user', $id, $key );
		}
	}

	private static function skips_meta( string $key ): bool {
		foreach ( self::META_SKIP as $skip ) {
			if ( $key === $skip || ( str_contains( $skip, '*' ) && fnmatch( $skip, $key ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function touch( int $id ): void {
		if ( ! isset( self::$people[ $id ] ) ) {
			self::$people[ $id ] = [ 'created' => false, 'self' => false, 'saved' => false, 'password' => false, 'caps' => null, 'old' => [] ];
		}
		YSDeferred::once(
			'user|' . $id,
			static function () use ( $id ): array {
				return self::settle( $id );
			},
			true
		);
	}

	/** @return array<int,array<string,mixed>> */
	private static function settle( int $id ): array {
		$was = self::$people[ $id ] ?? null;
		unset( self::$people[ $id ] );
		$meta = YSMetaWatch::take( 'user', $id );
		$user = get_userdata( $id );
		if ( null === $was || ! $user instanceof \WP_User ) {
			return [];
		}
		$old_caps = $was['caps'];
		$now_caps = array_filter( (array) $user->caps );
		$is_admin = ! empty( $user->allcaps['manage_options'] );
		$staff    = YSHistoryContext::is_staff( $user ) || ( ! $was['created'] && null !== $old_caps && self::reaches( $old_caps, [ 'manage_options', 'edit_posts', 'list_users', 'manage_woocommerce' ] ) );
		$base     = [
			'source'       => 'wordpress',
			'object_type'  => 'user',
			'object_id'    => $id,
			'object_label' => self::label( $user, $staff ),
			'people'       => $staff ? 'staff' : 'customer',
		];

		if ( $was['created'] ) {
			// 分不出來時照內建的權限清單：自己註冊成管理員或編輯的，不可以混進會員的人數裡。名字還是只寫編號。
			$powerful = $staff || YSHistoryContext::is_staff( $user, true );
			if ( $was['self'] && ! $powerful ) {
				// 訪客自己註冊：使用者列表就看得到是誰，這裡每小時合成一筆寫人數。
				return [ [ 'object_type' => '', 'object_id' => '', 'object_label' => '', 'event' => 'user_registered', 'merge' => 'registered', 'merge_window' => 3600 ] + $base ];
			}
			return [
				$base + [
					'event'   => 'user_created',
					'level'   => $is_admin ? 'warning' : ( $powerful ? 'notice' : 'info' ),
					'changes' => [ 'role' => [ null, YSReadable::roles( array_values( $user->roles ) ) ] ],
				],
			];
		}

		$changes = [];
		$fields  = [];
		if ( $was['saved'] ) {
			$now = self::account( $user );
			foreach ( $was['old'] as $field => $value ) {
				if ( 'user_pass' === $field ) {
					$was['password'] = $was['password'] || ( $value !== $now[ $field ] && ! isset( self::$resetting[ $id ] ) );
				} elseif ( $value !== $now[ $field ] ) {
					$changes[ $field ] = [ $value, $now[ $field ] ];
				}
			}
			foreach ( $meta as $key => $pair ) {
				if ( in_array( $key, self::SHOWN_META, true ) ) {
					$changes[ $key ] = [ implode( ' ', $pair[0] ), implode( ' ', $pair[1] ) ];
				} else {
					$fields[] = (string) $key;
				}
			}
		}
		if ( $was['password'] ) {
			$fields[] = 'user_pass';
		}
		if ( ! $staff ) {
			$fields  = array_merge( array_map( 'strval', array_keys( $changes ) ), $fields );
			$changes = [];
			if ( defined( 'WOOCOMMERCE_CHECKOUT' ) && ! $was['password'] ) {
				$fields = []; // 結帳時商店把收件人姓名補進會員資料，不是會員在改資料。
			}
		}

		$level = $staff && ( $was['password'] || isset( $changes['user_email'] ) ) ? 'notice' : 'info';
		$event = 'user_updated';
		if ( null !== $old_caps ) {
			$power = self::power_changes( $old_caps, $now_caps );
			if ( [] !== $power ) {
				$event   = 'user_role_changed';
				$changes = $power + $changes;
				$level   = $is_admin && ! self::reaches( $old_caps, [ 'manage_options' ] ) ? 'warning' : ( $staff ? 'notice' : $level );
			}
		}
		return [ $base + [ 'event' => $event, 'level' => $level, 'changes' => $changes, 'fields' => $fields ] ];
	}

	/**
	 * 角色與個別權限的差異。
	 *
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function power_changes( array $old, array $new ): array {
		$out   = [];
		$split = static function ( array $caps ): array {
			$caps  = array_map( 'strval', array_keys( array_filter( $caps ) ) );
			$roles = array_values( array_filter( $caps, [ wp_roles(), 'is_role' ] ) );
			$alone = array_values( array_diff( $caps, $roles ) );
			sort( $roles );
			sort( $alone );
			return [ $roles, $alone ];
		};
		[ $old_roles, $old_alone ] = $split( $old );
		[ $new_roles, $new_alone ] = $split( $new );
		if ( $old_roles !== $new_roles ) {
			$out['role'] = [ YSReadable::roles( $old_roles ), YSReadable::roles( $new_roles ) ];
		}
		if ( $old_alone !== $new_alone ) {
			$out['extra_caps'] = [ implode( '、', $old_alone ), implode( '、', $new_alone ) ];
		}
		return $out;
	}

	/** 這組權限有沒有到其中一個（角色帶的也算）。 @param array<string,mixed> $caps @param string[] $wanted */
	private static function reaches( array $caps, array $wanted ): bool {
		foreach ( array_keys( array_filter( $caps ) ) as $name ) {
			$role = get_role( (string) $name );
			foreach ( $wanted as $cap ) {
				if ( $cap === $name || ( null !== $role && ! empty( $role->capabilities[ $cap ] ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return array<string,string> */
	private static function account( \WP_User $user ): array {
		$out = [];
		foreach ( [ 'user_email', 'display_name', 'user_url', 'user_nicename', 'user_login', 'user_pass' ] as $field ) {
			$out[ $field ] = (string) ( $user->data->$field ?? '' );
		}
		return $out;
	}

	private static function label( \WP_User $user, bool $staff ): string {
		// 有外掛在 plugins_loaded 就改會員資料，那時還不能翻譯。
		/* translators: %d: user ID */
		return $staff ? (string) $user->user_login : sprintf( did_action( 'after_setup_theme' ) ? __( '會員 #%d', 'ys-admin-menu' ) : '會員 #%d', $user->ID );
	}

	/* ---------- 刪除、多站 ---------- */

	/** @param mixed $id */
	public static function delete_begin( $id ): void {
		$user = get_userdata( (int) $id );
		if ( $user instanceof \WP_User ) {
			$staff                      = YSHistoryContext::is_staff( $user );
			self::$leaving[ $user->ID ] = [ 'label' => self::label( $user, $staff ), 'role' => YSReadable::roles( array_values( $user->roles ) ), 'staff' => $staff ];
		}
	}

	/** @param mixed $id @param mixed $reassign */
	public static function deleted( $id, $reassign = null ): void {
		self::left( (int) $id, 'user_deleted', (int) $reassign );
	}

	/** 多站：把人從這一站移除（帳號還在）。 @param mixed $id @param mixed $blog */
	public static function removed_from_site( $id, $blog ): void {
		if ( (int) $blog === get_current_blog_id() ) {
			self::delete_begin( $id );
			self::left( (int) $id, 'user_removed', 0 );
			self::$leaving[ (int) $id ] = [ 'label' => '', 'role' => '', 'staff' => false ]; // 接下來清掉權限欄位，不另外記一筆改角色。
		}
	}

	private static function left( int $id, string $event, int $reassign ): void {
		$who = self::$leaving[ $id ] ?? null;
		if ( null === $who ) {
			return;
		}
		$args = [ 'role' => $who['role'] ];
		$heir = $reassign > 0 ? get_userdata( $reassign ) : false;
		if ( $heir instanceof \WP_User ) {
			$args['reassign'] = (string) $heir->user_login;
		}
		YSHistory::record(
			[
				'source'       => 'wordpress',
				'event'        => $event,
				'level'        => 'notice',
				'object_type'  => 'user',
				'object_id'    => $id,
				'object_label' => $who['label'],
				'args'         => $args,
				'people'       => 'staff',
			]
		);
	}

	/** @param mixed $id */
	public static function super_admin_granted( $id ): void {
		self::super_admin( (int) $id, true );
	}

	/** @param mixed $id */
	public static function super_admin_revoked( $id ): void {
		self::super_admin( (int) $id, false );
	}

	private static function super_admin( int $id, bool $on ): void {
		$user = get_userdata( $id );
		if ( $user instanceof \WP_User ) {
			YSHistory::record(
				[
					'source'       => 'wordpress',
					'event'        => 'user_role_changed',
					'level'        => $on ? 'warning' : 'notice',
					'object_type'  => 'user',
					'object_id'    => $id,
					'object_label' => (string) $user->user_login,
					'changes'      => [ 'super_admin' => [ YSReadable::yes_no( ! $on ), YSReadable::yes_no( $on ) ] ],
					'people'       => 'staff',
					'via'          => true,
				]
			);
		}
	}

	/* ---------- 角色定義 ---------- */

	/** 角色本身的權限被改（由 YSOptionHistory 轉過來；一次會寫很多次，結束時算一次）。 @param mixed $old */
	public static function roles_changing( $old ): void {
		if ( null === self::$roles ) {
			self::$roles = is_array( $old ) ? $old : [];
			YSDeferred::once( 'roles', [ self::class, 'settle_roles' ], true );
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle_roles(): array {
		$old         = self::$roles ?? [];
		self::$roles = null;
		$new         = get_option( wp_roles()->role_key, [] );
		if ( [] === $old || ! is_array( $new ) ) {
			return []; // 第一次建立（安裝網站時）。
		}
		$changes = [];
		$high    = false;
		$danger  = [ 'manage_options', 'promote_users', 'edit_users', 'install_plugins', 'edit_plugins', 'unfiltered_html' ];
		foreach ( array_keys( $old + $new ) as $role ) {
			$before = array_keys( array_filter( (array) ( $old[ $role ]['capabilities'] ?? [] ) ) );
			$after  = array_keys( array_filter( (array) ( $new[ $role ]['capabilities'] ?? [] ) ) );
			$gained = array_values( array_diff( $after, $before ) );
			$lost   = array_values( array_diff( $before, $after ) );
			if ( [] === $gained && [] === $lost && isset( $old[ $role ] ) === isset( $new[ $role ] ) ) {
				continue;
			}
			$high                       = $high || [] !== array_intersect( $gained, $danger );
			$changes[ 'role:' . $role ] = [ self::list_caps( $lost, isset( $old[ $role ] ) ), self::list_caps( $gained, isset( $new[ $role ] ) ) ];
		}
		return [
			[
				'source'      => 'wordpress',
				'event'       => 'roles_changed',
				'level'       => $high ? 'warning' : 'notice',
				'object_type' => 'role',
				'changes'     => $changes,
				'people'      => 'none',
			],
		];
	}

	/** @param array<int,int|string> $caps */
	private static function list_caps( array $caps, bool $exists ): string {
		if ( ! $exists ) {
			return __( '沒有這個角色', 'ys-admin-menu' );
		}
		return implode( '、', array_map( 'strval', $caps ) );
	}
}
