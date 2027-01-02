<?php
/**
 * 「兩步驟登入 › 使用者」的名單與動作（v1.13.0）。
 *
 * 名單：狀態、角色、搜尋都在資料庫篩好、只取一頁，會員一萬人的站也不會把全部的人讀進記憶體。
 * 篩選用的條件跟 YSTwoFactorPolicy 是同一套規則的資料庫版本；畫面上每個人的狀態一律由 YSTwoFactorPolicy::status() 算，
 * 兩邊萬一對不上，看到的還是登入時真正會發生的那個。
 *
 * 動作：每個動作、每個對象各自的 nonce；要能使用本外掛、能編輯那個帳號，動管理員的要自己也能管理整個網站。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskey;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactor;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorDevices;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorLock;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMail;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethods;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorUsers {

	public const PER_PAGE = 50;

	/** 可以延長的天數。 */
	public const EXTEND_DAYS = [ 1, 3, 7, 14 ];

	/** 可以篩選的狀態（照要處理的先後）。 */
	public const STATES = [ 'grace', 'expired', 'locked', 'configured', 'optional', 'none' ];

	/** 對別人的動作。 */
	private const ACTIONS = [ 'extend', 'unextend', 'unlock', 'reset', 'logout', 'remind' ];

	/** @var null|array<string,array{name:string,staff:bool,admin:bool,unsure:bool}> */
	private static ?array $roles = null;

	/* ─────────────────────────── 角色 ─────────────────────────── */

	/**
	 * 站上的角色，能管理整個網站的在前、其他後台角色次之、一般會員最後。是不是後台角色用 YSStaff 判斷（看權限，不看名稱）。
	 * 問不出來（別的外掛出錯）時照後台角色算：規則比較嚴。
	 *
	 * @return array<string,array{name:string,staff:bool,admin:bool,unsure:bool}> unsure：是不是後台角色問不出來。
	 */
	public static function roles(): array {
		if ( null !== self::$roles ) {
			return self::$roles;
		}
		$out = [];
		foreach ( wp_roles()->roles as $slug => $role ) {
			$sample       = new \WP_User();
			$sample->ID   = PHP_INT_MAX; // 只拿來問「這個角色算不算後台人員」，不是真的帳號
			$sample->caps = [ (string) $slug => true ];
			$sample->get_role_caps();
			$staff                 = YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::is( $sample ) );
			$out[ (string) $slug ] = [
				'name'   => translate_user_role( (string) ( $role['name'] ?? $slug ) ),
				'staff'  => $staff ?? true,
				'admin'  => YSStaff::is_admin( $sample ),
				'unsure' => null === $staff,
			];
		}
		$rank = static fn( array $role ): int => $role['admin'] ? 0 : ( $role['staff'] ? 1 : 2 );
		uasort( $out, static fn( array $a, array $b ): int => $rank( $a ) <=> $rank( $b ) );
		self::$roles = $out;
		return $out;
	}

	/** 每個角色幾個人。一句查詢。 @return array<string,int> */
	public static function role_counts(): array {
		$counts = count_users();
		return array_map( 'intval', (array) ( $counts['avail_roles'] ?? [] ) );
	}

	/* ─────────────────────────── 名單 ─────────────────────────── */

	/**
	 * 清理網址上的篩選條件。
	 *
	 * @param array<string,mixed> $raw wp_unslash() 過的。
	 * @return array{state:string,role:string,s:string,paged:int}
	 */
	public static function filters( array $raw ): array {
		$text  = static fn( string $key ): string => isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
		$state = $text( 'state' );
		$role  = $text( 'role' );
		return [
			'state' => in_array( $state, self::STATES, true ) ? $state : '',
			'role'  => isset( self::roles()[ $role ] ) ? $role : '',
			's'     => substr( sanitize_text_field( $text( 's' ) ), 0, 200 ),
			'paged' => max( 1, min( 100000, (int) $text( 'paged' ) ) ),
		];
	}

	/** 網址要帶的篩選條件（空的不帶）。 @param array<string,mixed> $filters @return array<string,string> */
	public static function filter_args( array $filters ): array {
		$out = [];
		foreach ( [ 'state', 'role', 's' ] as $key ) {
			if ( '' !== (string) ( $filters[ $key ] ?? '' ) ) {
				$out[ $key ] = (string) $filters[ $key ];
			}
		}
		if ( (int) ( $filters['paged'] ?? 1 ) > 1 ) {
			$out['paged'] = (string) (int) $filters['paged'];
		}
		return $out;
	}

	/**
	 * 一頁名單。後台帳號排前面。
	 *
	 * @param array{state:string,role:string,s:string,paged:int} $filters filters() 的結果。
	 * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int}
	 */
	public static function page( array $filters, int $now ): array {
		global $wpdb;
		self::$flags = [];
		$where       = [ '1=1' ];
		if ( '' !== $filters['state'] ) {
			$where[] = self::state_sql( $filters['state'], $now );
		}
		if ( '' !== $filters['role'] ) {
			$where[] = self::has_role_sql( [ $filters['role'] ] );
		}
		if ( '' !== $filters['s'] ) {
			$like    = '%' . $wpdb->esc_like( $filters['s'] ) . '%';
			$where[] = $wpdb->prepare( '( u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s )', $like, $like, $like );
		}
		$sql   = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::from_sql() . " WHERE {$sql}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 每一段都已經 prepare 過
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $pages, $filters['paged'] );
		$ids   = [];
		if ( $total > 0 ) {
			$staff = self::staff_sql();
			$ids   = $wpdb->get_col( 'SELECT u.ID FROM ' . self::from_sql() . " WHERE {$sql} ORDER BY {$staff} DESC, u.user_login ASC " . $wpdb->prepare( 'LIMIT %d OFFSET %d', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 同上
		}
		return [
			'rows'  => self::rows( array_map( 'intval', (array) $ids ), $now ),
			'total' => $total,
			'page'  => $page,
			'pages' => $pages,
		];
	}

	/**
	 * 這幾個人的內容。帳號與使用者資料各一句查好，之後不再逐人查。
	 *
	 * @param int[] $ids
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( array $ids, int $now ): array {
		if ( [] === $ids ) {
			return [];
		}
		cache_users( $ids );
		if ( is_callable( [ YSPasskey::class, 'prime' ] ) ) {
			YSPasskey::prime( $ids );
		}
		$out = [];
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			if ( $user instanceof \WP_User ) {
				$out[] = self::row( $user, $now );
			}
		}
		return $out;
	}

	/**
	 * 一個人。
	 *
	 * @return array{user:\WP_User,roles:string[],state:string,rule:string,weak:bool,days_left:int,deadline:int,minutes:int,
	 *     methods:string[],extension:int,last_pass:int,app_passwords:int,self:bool,can:bool}
	 *   state：YSTwoFactorPolicy 的狀態，第二步輸錯太多次被暫停時是 locked，問不出來（別的外掛出錯）時是 unknown。minutes：還要停幾分鐘。
	 *   extension：另外給他的期限（已經過去的不算）。can：目前操作的人可不可以動他。
	 */
	public static function row( \WP_User $user, int $now ): array {
		$id        = (int) $user->ID;
		$status    = YSTwoFactorTrouble::attempt(
			static fn(): array => YSTwoFactorPolicy::status( $user ),
			[ 'state' => 'unknown', 'rule' => '', 'methods' => [], 'weak' => false, 'deadline' => 0, 'days_left' => 0 ]
		);
		$locked    = get_user_meta( $id, YSTwoFactorUser::META_LOCK, true ); // 只是顯示，用整批載入的就好；YSTwoFactorLock 每次都重讀
		$lock      = YSTwoFactorPolicy::NONE === $status['state'] || ! is_array( $locked ) ? 0 : max( 0, (int) ( $locked['until'] ?? 0 ) - $now );
		$extension = YSTwoFactorUser::extension( $id );
		$passwords = get_user_meta( $id, '_application_passwords', true );
		$roles     = [];
		foreach ( (array) $user->roles as $role ) {
			$roles[] = self::roles()[ $role ]['name'] ?? (string) $role;
		}
		return [
			'user'          => $user,
			'roles'         => $roles,
			'state'         => $lock > 0 ? 'locked' : $status['state'],
			'rule'          => $status['rule'],
			'weak'          => $status['weak'],
			'days_left'     => $status['days_left'],
			'deadline'      => $status['deadline'],
			'minutes'       => (int) ceil( $lock / 60 ),
			'methods'       => array_map( [ YSTwoFactorMethods::class, 'label' ], YSTwoFactorUser::methods( $id ) ),
			'extension'     => $extension > $now ? $extension : 0,
			'last_pass'     => YSTwoFactorProfile::last_pass( $id ),
			'app_passwords' => is_array( $passwords ) ? count( $passwords ) : 0,
			'self'          => get_current_user_id() === $id,
			'can'           => self::can_act_on( $user ),
		];
	}

	/**
	 * 期限在 $before 之前、還沒設定完成的人（提醒信用）。照編號往下拿，一次一批。
	 *
	 * @return int[]
	 */
	public static function due( int $now, int $before, int $after_id, int $limit ): array {
		global $wpdb;
		self::$flags = [];
		$sql         = self::state_sql( 'grace', $now ) . ' AND NOT ' . self::deadline_after_sql( $before ) . $wpdb->prepare( ' AND u.ID > %d ORDER BY u.ID ASC LIMIT %d', $after_id, $limit );
		return array_map( 'intval', (array) $wpdb->get_col( 'SELECT u.ID FROM ' . self::from_sql() . " WHERE {$sql}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 每一段都已經 prepare 過
	}

	/* ─────────────────────────── 狀態的資料庫條件（跟 YSTwoFactorPolicy 同一套規則） ─────────────────────────── */

	/**
	 * 要從角色資料看的判斷：SQL 條件 => 欄名。角色資料是一大段文字，每多比對一次就要整張掃一遍，所以集中起來一次掃完。
	 *
	 * @var array<string,string>
	 */
	private static array $flags = [];

	/** 使用者表 u，接上角色判斷的結果 c。要在所有條件都組好之後才呼叫。 */
	private static function from_sql(): string {
		global $wpdb;
		if ( [] === self::$flags ) {
			return "{$wpdb->users} u";
		}
		$columns = '';
		foreach ( self::$flags as $condition => $name ) {
			$columns .= ", MAX( {$condition} ) AS {$name}";
		}
		$key = $wpdb->prepare( 'meta_key = %s', $wpdb->get_blog_prefix() . 'capabilities' );
		return "{$wpdb->users} u LEFT JOIN ( SELECT user_id{$columns} FROM {$wpdb->usermeta} WHERE {$key} GROUP BY user_id ) c ON c.user_id = u.ID";
	}

	/** 某一種狀態的條件。u 是使用者表。 */
	private static function state_sql( string $state, int $now ): string {
		$required = self::rule_sql( 'required' );
		$optional = self::rule_sql( 'optional' );
		if ( 'none' === $state ) {
			return "NOT {$required} AND NOT {$optional}";
		}
		if ( 'locked' === $state ) {
			return "( {$required} OR {$optional} ) AND " . self::until_after_sql( YSTwoFactorUser::META_LOCK, $now );
		}
		$set_up = self::meta_sql( YSTwoFactorUser::META );
		$weak   = self::weak_sql();
		$unset  = "( NOT {$set_up} OR {$weak} )";
		switch ( $state ) {
			case 'configured':
				return "{$set_up} AND ( {$optional} OR ( {$required} AND NOT {$weak} ) )";
			case 'optional':
				return "{$optional} AND NOT {$set_up}";
			case 'grace':
				return "{$required} AND {$unset} AND " . self::deadline_after_sql( $now );
			default:
				return "{$required} AND {$unset} AND NOT " . self::deadline_after_sql( $now );
		}
	}

	/** 適用「必須」或「可選」的人。YS MCP 給工具用的帳號不算。 */
	private static function rule_sql( string $rule ): string {
		$settings = YSTwoFactorSettings::get();
		$rules    = YSTwoFactorSettings::rules_of( $settings );
		$caps     = [ 'off' => [], 'optional' => [], 'required' => [] ];
		$admin    = (string) ( $rules['administrator'] ?? 'off' );
		// 個別給過「管理整個網站」權限的帳號，至少照管理員。
		$caps[ $admin ][] = 'manage_options';
		$by_rule          = [ 'off' => [], 'optional' => [], 'required' => [] ];
		$rank             = [ 'off' => 0, 'optional' => 1, 'required' => 2 ];
		foreach ( self::roles() as $slug => $role ) {
			$own = (string) ( $rules[ $slug ] ?? 'off' );
			if ( $role['admin'] && $rank[ $admin ] > $rank[ $own ] ) {
				$own = $admin;
			}
			$by_rule[ $own ][] = $slug;
		}
		$people   = 'NOT ' . self::id_in_sql( self::assistant_ids() );
		$required = self::has_role_sql( $by_rule['required'], $caps['required'] );
		if ( 'required' === $rule ) {
			return "( {$people} AND {$required} )";
		}
		$optional = self::has_role_sql( $by_rule['optional'], $caps['optional'] );
		if ( $settings['woocommerce'] || $settings['yscart'] ) {
			// 開放會員設定時，不是後台人員的都可以自己設定。
			$optional = "( {$optional} OR NOT " . self::staff_sql() . ' )';
		}
		return "( {$people} AND NOT {$required} AND {$optional} )";
	}

	/** 只設了 Email、而這個人不可以只用 Email（後台帳號）。 */
	private static function weak_sql(): string {
		global $wpdb;
		if ( YSTwoFactorSettings::get()['email_only_admin'] ) {
			return '( 1=0 )';
		}
		$only = $wpdb->prepare(
			"u.ID IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s AND meta_value NOT LIKE %s AND meta_value NOT LIKE %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 核心的表名
			YSTwoFactorUser::META,
			'%"email"%',
			'%"totp"%',
			'%"passkey"%'
		);
		return '( ' . self::staff_sql() . " AND {$only} )";
	}

	/**
	 * 期限在某個時間之後（只對「必須」的人有意義）。開始要求、帳號建立、變成該角色，取最晚的起算；另外給過期限的看那個。
	 * 有好幾個「必須」的角色時，開始要求的時間取最早的，所以只要有一個夠早就不算。
	 */
	private static function deadline_after_sql( int $when ): string {
		global $wpdb;
		$settings = YSTwoFactorSettings::get();
		$cutoff   = $when - $settings['grace_days'] * DAY_IN_SECONDS;
		$rules    = YSTwoFactorSettings::rules_of( $settings );
		$early    = [];
		$caps     = [];
		foreach ( $rules as $slug => $rule ) {
			if ( 'required' !== $rule || (int) ( $settings['required_since'][ $slug ] ?? 0 ) > $cutoff ) {
				continue;
			}
			$early[] = (string) $slug;
			if ( 'administrator' === $slug ) {
				$early  = array_merge( $early, self::roles_where( static fn( array $role ): bool => $role['admin'] ) );
				$caps[] = 'manage_options';
			}
		}
		$parts = [ 'NOT ' . self::has_role_sql( array_values( array_unique( $early ) ), $caps ) ];
		// 帳號建立時間在資料庫裡是 UTC 的文字，直接比文字，不受資料庫時區影響。
		$parts[] = $wpdb->prepare( 'u.user_registered > %s', gmdate( 'Y-m-d H:i:s', max( 0, $cutoff ) ) );
		$parts[] = $wpdb->prepare( "u.ID IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value + 0 > %d )", YSTwoFactorUser::META_SINCE, $cutoff ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 核心的表名
		$parts[] = self::until_after_sql( YSTwoFactorUser::META_GRACE, $when );
		return '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/** 個別期限、暫停到什麼時候：存成序列化的陣列，until 是整數。 */
	private static function until_after_sql( string $key, int $when ): string {
		global $wpdb;
		return $wpdb->prepare( "u.ID IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s AND SUBSTRING_INDEX( SUBSTRING_INDEX( meta_value, %s, -1 ), ';', 1 ) + 0 > %d )", $key, '%' . $wpdb->esc_like( '"until";i:' ) . '%', '"until";i:', $when ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 核心的表名
	}

	/** 能進後台的人。 */
	private static function staff_sql(): string {
		return self::has_role_sql( self::roles_where( static fn( array $role ): bool => $role['staff'] ), [ 'manage_options' ] );
	}

	/**
	 * 有其中一個角色（或直接給在帳號上的權限）。跟 WP_User_Query 一樣比對角色資料裡有沒有這個名稱。
	 *
	 * @param string[] $roles
	 * @param string[] $caps
	 */
	private static function has_role_sql( array $roles, array $caps = [] ): string {
		global $wpdb;
		if ( [] === $roles && [] === $caps ) {
			return '( 1=0 )';
		}
		$likes = [];
		foreach ( array_merge( $roles, $caps ) as $name ) {
			$likes[] = $wpdb->prepare( 'meta_value LIKE %s', '%' . $wpdb->esc_like( '"' . $name . '"' ) . '%' );
		}
		$condition                 = implode( ' OR ', $likes );
		self::$flags[ $condition ] = self::$flags[ $condition ] ?? 'r' . count( self::$flags );
		// 完全沒有角色資料的帳號接不到，當成沒有。
		return '( COALESCE( c.' . self::$flags[ $condition ] . ', 0 ) = 1 )';
	}

	private static function meta_sql( string $key ): string {
		global $wpdb;
		return $wpdb->prepare( "( u.ID IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s ) )", $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 核心的表名
	}

	/** @param int[] $ids */
	private static function id_in_sql( array $ids ): string {
		return [] === $ids ? '( 1=0 )' : '( u.ID IN ( ' . implode( ', ', array_map( 'intval', $ids ) ) . ' ) )';
	}

	/** @return string[] */
	private static function roles_where( callable $test ): array {
		return array_map( 'strval', array_keys( array_filter( self::roles(), $test ) ) );
	}

	/** YS MCP 給工具用的帳號。 @return int[] */
	private static function assistant_ids(): array {
		global $wpdb;
		static $ids = null;
		if ( null === $ids ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = '1' LIMIT 1000", '_ys_mcp_assistant' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 核心的表名
		}
		return $ids;
	}

	/* ─────────────────────────── 動作 ─────────────────────────── */

	/** 目前操作的人可不可以動這個帳號。can_manage() 一定要有 manage_options，所以店長誰都不能動，管理員更不行。 */
	public static function can_act_on( \WP_User $target ): bool {
		return $target->ID > 0
			&& YSAccess::can_manage()
			&& current_user_can( 'edit_user', $target->ID );
	}

	public static function is_action( string $do ): bool {
		return in_array( $do, self::ACTIONS, true );
	}

	/** 每個動作、每個對象各自的 nonce 名稱。 */
	public static function nonce_action( string $do, int $user_id ): string {
		return 'ys_admin_menu_2fa_' . $do . '_' . $user_id;
	}

	/**
	 * 這一列現在可以做的動作。
	 *
	 * @param array<string,mixed> $row row() 的結果。
	 * @return string[]
	 */
	public static function available( array $row ): array {
		if ( ! $row['can'] ) {
			return [];
		}
		if ( $row['self'] ) {
			return [ 'logout' ];
		}
		$out     = [];
		$waiting = 'required' === $row['rule'] && $row['deadline'] > 0;
		if ( $waiting ) {
			$out[] = 'extend';
		}
		if ( $row['extension'] > 0 ) {
			$out[] = 'unextend';
		}
		if ( $waiting ) {
			$out[] = 'remind';
		}
		if ( 'locked' === $row['state'] ) {
			$out[] = 'unlock';
		}
		$out[] = 'logout';
		if ( [] !== $row['methods'] ) {
			$out[] = 'reset';
		}
		return $out;
	}

	/**
	 * 做一個動作。權限與 nonce 由呼叫的人先驗過；這裡再看一次權限。
	 *
	 * @param array<string,mixed> $post
	 * @return array{ok:bool,code:string}
	 */
	public static function act( string $do, \WP_User $target, array $post ): array {
		$id = (int) $target->ID;
		if ( ! self::can_act_on( $target ) || ! self::is_action( $do ) ) {
			return [ 'ok' => false, 'code' => 'not_allowed' ];
		}
		$self = get_current_user_id() === $id;
		if ( $self && 'logout' !== $do ) {
			// 重設自己會當場登出、又要重新設定：自己的改去自己的頁面做。
			return [ 'ok' => false, 'code' => 'own_page' ];
		}
		switch ( $do ) {
			case 'extend':
				$days = isset( $post['days'] ) && is_scalar( $post['days'] ) ? (int) $post['days'] : 0;
				if ( ! in_array( $days, self::EXTEND_DAYS, true ) ) {
					return [ 'ok' => false, 'code' => 'bad_days' ];
				}
				$until = YSTwoFactorUser::extend( $id, $days, get_current_user_id() );
				YSTwoFactor::log( '2fa_extended', $target, [ 'args' => [ 'until' => $until ] ] );
				return [ 'ok' => true, 'code' => 'extended' ];
			case 'unextend':
				YSTwoFactorUser::cancel_extension( $id );
				YSTwoFactor::log( '2fa_extension_cancelled', $target );
				return [ 'ok' => true, 'code' => 'unextended' ];
			case 'unlock':
				YSTwoFactorLock::clear( $id );
				YSTwoFactor::log( '2fa_unlocked', $target );
				return [ 'ok' => true, 'code' => 'unlocked' ];
			case 'reset':
				YSTwoFactor::reset_user( $id );
				YSTwoFactor::log( '2fa_reset', $target, [ 'level' => 'notice' ] );
				YSTwoFactorMail::was_reset( $target );
				return [ 'ok' => true, 'code' => 'reset' ];
			case 'logout':
				self::sign_out( $id, $self );
				YSTwoFactor::log( '2fa_logged_out', $target );
				return [ 'ok' => true, 'code' => $self ? 'logged_out_others' : 'logged_out' ];
			default:
				$status = YSTwoFactorPolicy::status( $target );
				if ( $status['deadline'] < 1 ) {
					return [ 'ok' => false, 'code' => 'no_reminder' ];
				}
				$sent = YSTwoFactorProfile::send_reminder( $target, $status );
				return [ 'ok' => $sent, 'code' => $sent ? 'reminded' : 'mail_failed' ];
		}
	}

	/** 登出所有裝置，信任的裝置也不再信任（不然馬上又能不經第二步登入）。自己的話留下目前這一台。 */
	private static function sign_out( int $user_id, bool $keep_current ): void {
		$sessions = \WP_Session_Tokens::get_instance( $user_id );
		if ( $keep_current ) {
			$sessions->destroy_others( wp_get_session_token() );
		} else {
			$sessions->destroy_all();
		}
		YSTwoFactorDevices::revoke_all( $user_id );
		/** 這個人在其他地方的長期登入（例如權杖）也要一併作廢。見 YSTwoFactor::reset_user()。 */
		do_action( 'ys_admin_menu_2fa_sessions_revoked', $user_id );
	}
}
