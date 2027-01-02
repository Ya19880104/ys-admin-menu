<?php
/**
 * v1.15.0：搬之前要替哪些人各算一次：站上真的有的每一種角色組合、被點名的帳號、沒有人用的角色。
 *
 * 能力一律看原始的角色資料。別的外掛即時借出去的能力，停用後就沒有了，不可以拿來判斷。
 *
 * person：key:string（u:12＝被點名的帳號、r:editor＝只有這個角色、c:1a2b3c4d＝其他組合）、user_id:int（沒有人的角色用假編號）、login:string、label:string、roles:string[]、
 *   caps:array<string,bool>、count:int、named:bool。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverPeople {

	/** 超過這個數就不搬。 */
	public const MAX_PEOPLE = 300;

	/** 站上沒有的人從這個編號開始。 */
	public const FAKE_ID = 2147480000;

	/** 會影響「有沒有這個能力」的過濾。 */
	private const CAP_FILTERS = [ 'user_has_cap', 'map_meta_cap', 'role_has_cap' ];

	/**
	 * @param string[] $actors 設定裡出現過的角色與帳號（role:…、user:…）。
	 * @param int[]    $ids    另外要算的帳號編號。
	 * @return array{roles:array<string,array{name:string,caps:array<string,bool>}>,logins:array<string,int>,people:array<int,array<string,mixed>>,runner:int,problems:array<int,array>}
	 *   logins：登入名 => 帳號編號；查不到的不放。runner：現在操作的帳號，指令是 0。
	 */
	public static function site( array $actors, array $ids = [] ): array {
		$roles  = self::roles();
		$runner = defined( 'WP_CLI' ) && WP_CLI ? 0 : get_current_user_id();
		$logins = [];
		foreach ( $actors as $actor ) {
			$login = str_starts_with( (string) $actor, 'user:' ) ? substr( (string) $actor, 5 ) : '';
			$user  = '' === $login ? false : get_user_by( 'login', $login );
			if ( $user && $user->user_login === $login ) { // 資料庫不分大小寫，它分。
				$logins[ $login ] = (int) $user->ID;
			}
		}
		$named  = array_values( array_unique( array_filter( array_map( 'intval', array_merge( array_values( $logins ), $ids, [ $runner ] ) ), static fn( int $id ): bool => $id > 0 ) ) );
		$people = [];
		foreach ( array_slice( $named, 0, self::MAX_PEOPLE + 1 ) as $id ) {
			$user = get_userdata( $id );
			if ( $user ) {
				$people[] = self::person( 'u:' . $id, $id, $user->user_login, (string) $user->display_name, self::stored_caps( $id ), 1, true, $roles );
			}
		}
		$kinds = [];
		foreach ( self::groups( $named ) as $group ) {
			$person = self::person( '', (int) $group->id, (string) $group->login, '', self::caps_of( (string) $group->caps ), (int) $group->people, false, $roles );
			$kind   = self::kind( $person, $roles );
			if ( isset( $kinds[ $kind ] ) ) { // 資料庫裡寫法不同、算出來一樣的。
				$kinds[ $kind ]['count'] += $person['count'];
			} else {
				$kinds[ $kind ] = [ 'key' => $kind ] + $person;
				if ( 1 === count( $person['roles'] ) && 'r:' . $person['roles'][0] !== $kind ) {
					$kinds[ $kind ]['label'] .= __( '（有個人權限）', 'ys-admin-menu' ); // 不然跟只有這個角色的人寫得一樣。
				}
			}
		}
		$people = array_merge( $people, array_values( $kinds ) );
		$fake   = self::FAKE_ID;
		foreach ( array_keys( $roles ) as $role ) { // 只有被點名的帳號在用的角色也算：之後別人用這個角色時，沒有點名的規則。
			if ( ! isset( $kinds[ 'r:' . $role ] ) ) {
				$people[] = self::person( 'r:' . $role, $fake++, '', '', [ $role => true ], 0, false, $roles );
			}
		}
		return [
			'roles'    => $roles,
			'logins'   => $logins,
			'people'   => $people,
			'runner'   => $runner,
			'problems' => count( $people ) > self::MAX_PEOPLE ? [ YSTakeoverText::line( 'too_many_people' ) ] : [],
		];
	}

	/**
	 * 這個人屬於哪一種：只有一種角色、沒有個人能力的是 r:角色，其他是 c:加上內容的雜湊。每次算都一樣，搬完核對才對得起來。
	 *
	 * @param array<string,mixed>                                      $person
	 * @param array<string,array{name:string,caps:array<string,bool>}> $roles
	 */
	public static function kind( array $person, array $roles ): string {
		$caps = array_filter( $person['caps'] );
		ksort( $caps );
		foreach ( 1 === count( $person['roles'] ) ? $person['roles'] : [] as $role ) {
			$plain = array_filter( self::all_caps( [ $role => true ], $roles ) );
			ksort( $plain );
			if ( $plain === $caps ) {
				return 'r:' . $role;
			}
		}
		return 'c:' . substr( hash( 'sha256', (string) wp_json_encode( [ $person['roles'], array_keys( $caps ) ] ) ), 0, 8 );
	}

	/**
	 * 做一個帳號物件，不寫資料庫。
	 *
	 * @param array<string,mixed> $person
	 * @param array<string,bool>  $lent   另外借到（true）或被拿掉（false）的能力。
	 */
	public static function as_user( array $person, array $lent = [] ): \WP_User {
		$user             = new \WP_User();
		$user->data       = (object) [ 'ID' => (int) $person['user_id'], 'user_login' => (string) $person['login'], 'display_name' => (string) $person['label'] ];
		$user->ID         = (int) $person['user_id'];
		$user->roles      = array_values( $person['roles'] );
		$user->caps       = array_fill_keys( $user->roles, true );
		$user->allcaps    = array_merge( $person['caps'], $lent );
		$user->cap_key    = $GLOBALS['wpdb']->get_blog_prefix() . 'capabilities';
		return $user;
	}

	/**
	 * 暫時拿掉這些資料夾裡的程式掛在 user_has_cap、map_meta_cap、role_has_cap 的過濾，做完（出錯也是）放回。
	 *
	 * @param string[] $dirs
	 * @return mixed $work 的結果。
	 */
	public static function without_filters( array $dirs, callable $work ) {
		global $wp_filter;
		$kept = [];
		foreach ( self::CAP_FILTERS as $tag ) {
			if ( isset( $wp_filter[ $tag ] ) ) {
				$kept[ $tag ]      = $wp_filter[ $tag ];
				$wp_filter[ $tag ] = clone $wp_filter[ $tag ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 在複本上拿掉，做完放回原本那一份。
				self::drop( $tag, static fn( string $file ): bool => self::is_in( $file, $dirs ) );
			}
		}
		try {
			return $work();
		} finally {
			foreach ( self::CAP_FILTERS as $tag ) {
				if ( isset( $kept[ $tag ] ) ) {
					$wp_filter[ $tag ] = $kept[ $tag ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 同上。
				} else {
					unset( $wp_filter[ $tag ] );
				}
			}
		}
	}

	/** 這個帳號的原始角色資料有沒有這個能力。 */
	public static function raw_can( int $user_id, string $cap ): bool {
		return $user_id > 0 && ! empty( self::all_caps( self::stored_caps( $user_id ), self::roles() )[ $cap ] );
	}

	/**
	 * 拿掉某個掛勾上，程式檔符合條件的步驟。
	 *
	 * @param callable $is fn( string $file, mixed $callback ): bool
	 */
	public static function drop( string $tag, callable $is ): void {
		$hook = $GLOBALS['wp_filter'][ $tag ] ?? null;
		foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : [] as $priority => $entries ) {
			foreach ( $entries as $entry ) {
				if ( $is( self::file_of( $entry['function'] ), $entry['function'] ) ) {
					remove_filter( $tag, $entry['function'], $priority );
				}
			}
		}
	}

	/** @param string[] $dirs */
	public static function is_in( string $file, array $dirs ): bool {
		foreach ( $dirs as $dir ) {
			if ( '' !== $file && '' !== $dir && str_starts_with( $file, rtrim( wp_normalize_path( $dir ), '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/** 這一步寫在哪個檔案；看不出來是空字串。 @param mixed $callback */
	private static function file_of( $callback ): string {
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) ) {
				$from = new \ReflectionMethod( $callback[0], $callback[1] );
			} else {
				$from = is_object( $callback ) && ! $callback instanceof \Closure ? new \ReflectionMethod( $callback, '__invoke' ) : new \ReflectionFunction( $callback );
			}
			return wp_normalize_path( (string) $from->getFileName() );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** @return array<string,array{name:string,caps:array<string,bool>}> */
	private static function roles(): array {
		$out = [];
		foreach ( wp_roles()->roles as $role => $about ) {
			$out[ (string) $role ] = [
				'name' => translate_user_role( (string) ( $about['name'] ?? $role ) ),
				'caps' => array_map( 'boolval', (array) ( $about['capabilities'] ?? [] ) ),
			];
		}
		return $out;
	}

	/**
	 * 站上真的有的每一種角色與個人能力，一種一筆，不含被點名的帳號。人多的排前面。
	 *
	 * @param int[] $without
	 * @return object[] 每筆：id（編號最小的那個帳號）、login、people、caps（資料庫原字串）。
	 */
	private static function groups( array $without ): array {
		global $wpdb;
		$skip = implode( ',', array_map( 'intval', [] === $without ? [ 0 ] : $without ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $skip 只有整數；一次請求只查一次。
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT MIN( m.user_id ) AS id, COUNT( DISTINCT m.user_id ) AS people, MIN( m.meta_value ) AS caps, '' AS login
				FROM {$wpdb->usermeta} m INNER JOIN {$wpdb->users} u ON u.ID = m.user_id
				WHERE m.meta_key = %s AND m.user_id NOT IN ( $skip )
				GROUP BY MD5( m.meta_value ) ORDER BY people DESC, id ASC LIMIT %d",
				$wpdb->get_blog_prefix() . 'capabilities',
				self::MAX_PEOPLE + 1
			)
		);
		// phpcs:enable
		$rows = is_array( $rows ) ? $rows : [];
		foreach ( $rows as $row ) {
			$user       = get_userdata( (int) $row->id );
			$row->login = $user ? $user->user_login : '';
		}
		return $rows;
	}

	/** @return array<string,bool> 這個帳號自己的那一格：角色與個人能力。 */
	private static function stored_caps( int $user_id ): array {
		global $wpdb;
		$caps = get_user_meta( $user_id, $wpdb->get_blog_prefix() . 'capabilities', true );
		return is_array( $caps ) ? array_map( 'boolval', $caps ) : [];
	}

	/** @return array<string,bool> */
	private static function caps_of( string $stored ): array {
		$caps = is_serialized( $stored ) ? @unserialize( $stored, [ 'allowed_classes' => false ] ) : []; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- 帳號的角色欄；壞掉時當成沒有角色。
		return is_array( $caps ) ? array_map( 'boolval', $caps ) : [];
	}

	/**
	 * 角色的能力加上個人能力，跟 WordPress 自己的算法一樣（後面的蓋前面的）。
	 *
	 * @param array<string,bool>                                       $own
	 * @param array<string,array{name:string,caps:array<string,bool>}> $roles
	 * @return array<string,bool>
	 */
	private static function all_caps( array $own, array $roles ): array {
		$caps = [];
		foreach ( array_keys( array_intersect_key( $own, $roles ) ) as $role ) {
			$caps = array_merge( $caps, $roles[ $role ]['caps'] );
		}
		return array_merge( $caps, $own );
	}

	/**
	 * @param array<string,bool>                                       $own
	 * @param array<string,array{name:string,caps:array<string,bool>}> $roles
	 * @return array<string,mixed>
	 */
	private static function person( string $key, int $id, string $login, string $label, array $own, int $count, bool $named, array $roles ): array {
		$mine = array_map( 'strval', array_keys( array_intersect_key( $own, $roles ) ) );
		if ( '' === $label ) {
			$label = [] === $mine ? __( '沒有角色的帳號', 'ys-admin-menu' ) : implode( '＋', array_map( static fn( string $role ): string => $roles[ $role ]['name'], $mine ) );
		}
		return [
			'key'     => $key,
			'user_id' => $id,
			'login'   => $login,
			'label'   => $label,
			'roles'   => $mine,
			'caps'    => self::all_caps( $own, $roles ),
			'count'   => $count,
			'named'   => $named,
		];
	}
}
