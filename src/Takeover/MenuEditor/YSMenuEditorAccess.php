<?php
/**
 * v1.15.0：Admin Menu Editor 一個項目的「誰可以、誰看得到」→ 我們的規則（列上的 access）。純計算。
 *
 * - 一律 super_admin＝apply：單站的管理員在我們這邊都算超級管理員，寫 exempt 等於沒擋。
 * - 只把明確可以的角色放進允許名單；沒設定的角色裡有人本來就看得到時，才寫成「除了這些角色」。
 * - 它是「有設定的角色任何一個可以就放行」，我們是「任何一個被擋就擋」：站上真的有的多角色帳號，結果不同的把編號寫進名單。
 *
 * 用到的 item 是轉換程式整理過的（多了 cap：現在的選單需要的能力）。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Menu\YSMenuRouter;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorAccess {

	/** 「外觀」「更新」要的能力 WordPress 依人決定，自己取的名稱：有其中一個就看得到。 */
	public const APPEARANCE = 'ys:appearance';
	public const UPDATES    = 'ys:updates';

	/** WordPress 會換算的能力 => 有其中一個就算有。自己不在裡面的，光有那個名稱沒有用。 */
	private const NEEDS = [
		self::APPEARANCE              => [ 'switch_themes', 'edit_theme_options' ],
		self::UPDATES                 => [ 'update_core', 'update_plugins', 'update_themes', 'install_languages', 'install_plugins', 'install_themes' ],
		'customize'                   => [ 'edit_theme_options' ],
		'delete_site'                 => [ 'manage_options' ],
		'manage_post_tags'            => [ 'manage_categories' ],
		'edit_categories'             => [ 'manage_categories' ],
		'edit_post_tags'              => [ 'manage_categories' ],
		'delete_categories'           => [ 'manage_categories' ],
		'delete_post_tags'            => [ 'manage_categories' ],
		'assign_categories'           => [ 'edit_posts' ],
		'assign_post_tags'            => [ 'edit_posts' ],
		'export_others_personal_data' => [ 'manage_options' ],
		'erase_others_personal_data'  => [ 'manage_options' ],
		'manage_privacy_options'      => [ 'manage_options' ],
		'view_site_health_checks'     => [ 'view_site_health_checks', 'install_plugins' ],
		'resume_plugins'              => [ 'resume_plugins', 'activate_plugins' ],
		'resume_themes'               => [ 'resume_themes', 'switch_themes' ],
		'install_languages'           => [ 'install_languages', 'update_core', 'install_plugins', 'install_themes' ],
		'update_languages'            => [ 'install_languages', 'update_core', 'install_plugins', 'install_themes' ],
		'update_php'                  => [ 'update_core' ],
		'add_users'                   => [ 'promote_users' ],
		'edit_css'                    => [ 'unfiltered_html' ],
	];

	/** 「外觀」「更新」：WordPress 依序問這幾個，問到有的就用它當選單要的能力。 */
	private const ASKED = [ self::APPEARANCE => [ 'switch_themes' ], self::UPDATES => [ 'update_core', 'update_plugins', 'update_themes' ] ];

	private bool $pro;

	/** @var array<string,array<string,bool>> 角色 => 原始能力（含角色自己的名稱）。 */
	private array $roles = [];

	/** @var array<int,array{login:string,label:string,roles:string[],caps:array<string,bool>}> 站上真的帳號。 */
	private array $accounts = [];

	/** @var array<string,int> 登入名 => 編號。 */
	private array $logins;

	/** @var string[] 站上的角色，加上設定裡提過的。 */
	private array $known;

	/** @var array<string,true> 站上有人有過的能力。 */
	private array $ever = [];

	/** @var array<string,array<string,true>> 它借出去的：actor => 能力。 */
	private array $lent = [];

	/** @var array<string,true> 站上查不到的登入名。 */
	private array $missing = [];

	/** @var array<string,true> 算不出誰有的能力。 */
	private array $unknown = [];

	/**
	 * @param string[]            $actors source.actors。
	 * @param array<string,mixed> $site   YSTakeoverPeople::site()，可以另外帶 accounts（{id,login,roles,caps}[]：多角色、有個人能力的帳號）。
	 */
	public function __construct( bool $pro, array $actors, array $site ) {
		$this->pro    = $pro;
		$this->logins = array_map( 'intval', (array) ( $site['logins'] ?? [] ) );
		foreach ( (array) ( $site['roles'] ?? [] ) as $role => $info ) {
			$this->roles[ (string) $role ] = array_filter( array_map( 'boolval', (array) ( $info['caps'] ?? [] ) ) ) + [ (string) $role => true ];
			$this->ever                   += array_fill_keys( array_map( 'strval', array_keys( (array) ( $info['caps'] ?? [] ) ) ), true ) + [ (string) $role => true ];
		}
		foreach ( (array) ( $site['people'] ?? [] ) as $person ) {
			$this->ever += array_fill_keys( array_map( 'strval', array_keys( (array) $person['caps'] ) ), true );
			if ( '' !== $person['login'] && ( ! empty( $person['named'] ) || $person['count'] <= 1 ) ) { // 好幾個人合成一筆的不知道是誰。
				$this->accounts[ (int) $person['user_id'] ] = $this->account( $person );
			}
		}
		foreach ( (array) ( $site['accounts'] ?? [] ) as $person ) {
			$this->accounts[ (int) $person['id'] ] ??= $this->account( $person );
		}
		$named       = array_map( static fn( string $actor ): string => 0 === strpos( $actor, 'role:' ) ? substr( $actor, 5 ) : '', $actors );
		$this->known = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $this->roles ) ), array_filter( $named ) ) ) );
	}

	/** @param array<string,mixed> $person @return array{login:string,label:string,roles:string[],caps:array<string,bool>} */
	private function account( array $person ): array {
		$own   = array_map( 'boolval', (array) ( $person['caps'] ?? [] ) );
		$roles = array_map( 'strval', array_values( (array) ( $person['roles'] ?? [] ) ) );
		$caps  = [];
		foreach ( $roles as $role ) {
			$caps += ( $this->roles[ $role ] ?? [] ) + [ $role => true ];
		}
		return [ 'login' => (string) ( $person['login'] ?? '' ), 'label' => (string) ( $person['label'] ?? $person['login'] ?? '' ), 'roles' => $roles, 'caps' => array_filter( array_replace( $caps, $own ) ) ];
	}

	/** 它借出去的能力（可以看的項目，需要的能力會借給那個角色或帳號）。 */
	public function lend( string $actor, string $cap ): void {
		$this->lent[ $actor ][ $cap ] = true;
	}

	/** @return string[] */
	public function known_roles(): array {
		return $this->known;
	}

	/** 站上查不到的登入名。 @return string[] */
	public function missing(): array {
		return array_map( 'strval', array_keys( $this->missing ) );
	}

	/** 算不出誰有的能力。 @return string[] */
	public function unknown(): array {
		return array_map( 'strval', array_keys( $this->unknown ) );
	}

	/** @return array{login:string,label:string,roles:string[],caps:array<string,bool>}|null */
	public function person( int $id ): ?array {
		return $this->accounts[ $id ] ?? null;
	}

	/** 有這個能力的帳號編號。 @return int[] */
	public function people_with( string $cap ): array {
		return array_keys( array_filter( $this->accounts, fn( array $who ): bool => true === $this->has( $who['caps'], $cap ) ) );
	}

	/** 這個角色本來有沒有這個能力；null＝不知道。 */
	public function role_can( string $role, string $cap ): ?bool {
		return isset( $this->roles[ $role ] ) ? $this->has( $this->roles[ $role ], $cap ) : null;
	}

	/** 站上的多角色帳號：沒有 $roles 裡的角色、但兩種能力都有的。 @param string[] $roles @return int[] */
	public function both( array $roles, string $one, string $two ): array {
		$out = array_keys( array_filter( $this->accounts, fn( array $who ): bool => [] === array_intersect( $who['roles'], $roles ) && true === $this->has( $who['caps'], $one ) && true === $this->has( $who['caps'], $two ) ) );
		return count( $out ) > YSMenuRouter::ACCESS_MAX_ENTRIES ? [] : $out;
	}

	/**
	 * 有沒有人過得了那一頁自己查的能力、卻沒有選單要的能力。它另外設過可不可以的不算。
	 *
	 * @param array<string,mixed> $item
	 * @param string[]            $own  YSTakeoverMenu::own_caps()，要全部都有。
	 */
	public function slips( array $item, array $own ): bool {
		foreach ( $this->roles as $role => $caps ) {
			if ( $this->through( $item, $own, $caps, 'role:' . $role ) ) {
				return true;
			}
		}
		foreach ( $this->accounts as $who ) {
			if ( $this->through( $item, $own, $who['caps'], 'user:' . $who['login'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * slips() 的人裡，選單要的能力它剛好借給他的：擋掉他們。一個都沒有是 null。
	 *
	 * @param array<string,mixed> $item
	 * @param string[]            $own
	 * @return array<string,mixed>|null
	 */
	public function lent_only( array $item, array $own ): ?array {
		$lent = fn( array $actors ): bool => true === $this->has( array_merge( [], ...array_map( fn( string $actor ): array => $this->lent[ $actor ] ?? [], $actors ) ), $item['cap'] );
		$no   = array_filter( array_keys( $this->roles ), fn( $role ): bool => $lent( [ 'role:' . $role ] ) && $this->through( $item, $own, $this->roles[ $role ], 'role:' . $role ) );
		$rule = $this->settle(
			self::rule( [], [], array_map( 'strval', $no ), [], 'inherit', 'block' ),
			function ( array $who ) use ( $item, $own, $lent ): ?bool {
				$ok = $this->allowed( $item, $who, true );
				return $ok || ( $lent( [ 'user:' . $who['login'], ...array_map( static fn( string $role ): string => 'role:' . $role, $who['roles'] ) ] ) && $this->through( $item, $own, $who['caps'], 'user:' . $who['login'] ) ) ? $ok : null;
			}
		);
		return [] === $no && [] === $rule['deny']['users'] ? null : $rule;
	}

	/** 過得了那一頁自己查的能力、沒有選單要的能力，它也沒有另外設可不可以。 @param array<string,mixed> $item @param string[] $own @param array<string,bool> $caps */
	private function through( array $item, array $own, array $caps, string $actor ): bool {
		return ! isset( $item['grant_access'][ $actor ] ) && true !== $this->has( $caps, $item['cap'] ) && [] === array_filter( $own, fn( string $cap ): bool => false === $this->has( $caps, $cap ) );
	}

	/**
	 * 誰可以進：grant_access 與另外要有的能力 → 擋網址的規則。沒有擋任何人是 null。
	 *
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>|null
	 */
	public function block( array $item ): ?array {
		[ $yes, $no, $yes_ids, $no_ids ] = $this->split( $item['grant_access'] );
		if ( '' !== $item['extra_capability'] ) { // 本來需要的能力 WordPress 自己會擋，這裡只看另外要有的：一種角色有一個、合起來兩個都有的人才進得去。
			return $this->with_extra( $item, array_diff( $this->known, $no ), $no, $no_ids, false );
		}
		if ( [] === $no && [] === $no_ids ) {
			return null;
		}
		$rest = array_filter( $this->known, fn( string $role ): bool => ! in_array( $role, $yes, true ) && ! in_array( $role, $no, true ) && false !== $this->role_can( $role, $item['cap'] ) );
		$rule = [] !== $no && [] === $rest
			? self::rule( $yes, $yes_ids, [], $no_ids, 'deny', 'block' )
			: self::rule( [] !== $no ? $yes : [], $yes_ids, $no, $no_ids, 'inherit', 'block' );
		return $this->settle( $rule, fn( array $who ): ?bool => $this->allowed( $item, $who, false ) );
	}

	/**
	 * 完整的「只有這些人」：上層看不到、子選單也擋的時候用。本來就沒有上層那個能力的人也算看不到。
	 *
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>
	 */
	public function strict( array $item, string $scope = 'block' ): array {
		[ $yes, $no, $yes_ids, $no_ids ] = $this->split( $item['grant_access'] );
		$able = array_filter( $this->known, fn( string $role ): bool => in_array( $role, $yes, true ) || ( ! in_array( $role, $no, true ) && true === $this->role_can( $role, $item['cap'] ) ) );
		$fooled = array_diff( array_filter( $this->known, fn( string $role ): bool => $this->fooled( $item['cap'], $this->roles[ $role ] ?? [], $this->lent[ 'role:' . $role ] ?? [] ) ), $yes );
		$able   = array_diff( $able, $fooled );
		foreach ( array_diff( $able, $yes ) as $role ) { // 有人是靠後面那個能力進去的：同時有這兩種角色的人也會進不去。
			if ( [] !== $fooled && empty( $this->roles[ $role ][ self::ASKED[ $item['cap'] ][0] ] ) ) {
				$no = array_values( array_unique( array_merge( $no, $fooled ) ) );
			}
		}
		if ( self::needs_own( $item ) ) {
			$able    = array_filter( $able, fn( string $role ): bool => true === $this->role_can( $role, $item['cap'] ) );
			$yes_ids = array_intersect( $yes_ids, $this->people_with( $item['cap'] ) );
		}
		$rule = '' !== $item['extra_capability']
			? $this->with_extra( $item, $able, $no, $no_ids, true )
			: $this->settle( self::rule( $able, $yes_ids, $no, $no_ids, 'deny', 'block' ), fn( array $who ): ?bool => $this->allowed( $item, $who, true ) );
		return array_replace( $rule, [ 'scope' => $scope ] );
	}

	/** 自訂連結要的能力它不會借給勾了可以看的人：本來就要有才看得到。 @param array<string,mixed> $item */
	private static function needs_own( array $item ): bool {
		return '' === $item['template'] && 'read' !== $item['cap'];
	}

	/**
	 * 「外觀」「更新」：它借了前面那個能力給他、他自己沒有。WordPress 會改用那個能力當選單要的能力，它又不算借來的，結果反而進不去。
	 *
	 * @param array<string,bool> $caps
	 * @param array<string,true> $lent
	 */
	private function fooled( string $cap, array $caps, array $lent ): bool {
		foreach ( self::ASKED[ $cap ] ?? [] as $one ) {
			if ( ! empty( $caps[ $one ] ) || isset( $lent[ $one ] ) ) {
				return empty( $caps[ $one ] );
			}
		}
		return false;
	}

	/**
	 * hidden、hidden_from_actor → 只藏側欄的規則。沒有藏任何人是 null。
	 *
	 * @param array<string,mixed> $item
	 * @param bool                $leaf 底下沒有東西的子選單：本來就沒有能力的帳號不寫成可以看，以後換了角色才不會多看到。
	 * @return array<string,mixed>|null
	 */
	public function hide( array $item, bool $leaf = false ): ?array {
		if ( $item['hidden'] ) {
			return self::rule( [], [], [], [], 'deny', 'menu_only' );
		}
		[ $hidden, , $hide_ids, $show_ids ] = $this->split( $item['hidden_from_actor'] );
		if ( [] === $hidden && [] === $hide_ids ) {
			return null;
		}
		// 一個人的每一個角色都設了藏，它才藏。
		$able = array_values( array_filter( $this->known, fn( string $role ): bool => ! in_array( $role, $hidden, true ) && false !== $this->role_can( $role, $item['cap'] ) ) );
		$rule = [] !== $hidden && [] === array_diff( $able, [ 'administrator' ] )
			? self::rule( $able, $show_ids, [], $hide_ids, 'deny', 'menu_only' )
			: self::rule( [], $show_ids, $hidden, $hide_ids, 'inherit', 'menu_only' );
		return $this->settle(
			$rule,
			function ( array $who ) use ( $item, $hidden, $leaf ): ?bool {
				if ( isset( $item['hidden_from_actor'][ 'user:' . $who['login'] ] ) ) {
					return ! $item['hidden_from_actor'][ 'user:' . $who['login'] ];
				}
				$shown = [] === $who['roles'] || [] !== array_diff( $who['roles'], $hidden );
				return $shown && $leaf && false === $this->has( $who['caps'], $item['cap'] ) ? null : $shown;
			}
		);
	}

	/**
	 * 只有這個能力的人（之後新出現的選單「只給能用它的人」）。
	 *
	 * @return array<string,mixed>
	 */
	public function only_with( string $cap ): array {
		$able = array_filter( $this->known, fn( string $role ): bool => true === $this->role_can( $role, $cap ) );
		return $this->settle( self::rule( $able, [], [], [], 'deny', 'block' ), fn( array $who ): bool => true === $this->has( $who['caps'], $cap ) );
	}

	/**
	 * @param array<int|string,string> $yes_roles
	 * @param int[]                    $yes_ids
	 * @param array<int|string,string> $no_roles
	 * @param int[]                    $no_ids
	 * @return array{v:int,allow:array,deny:array,others:string,super_admin:string,scope:string}
	 */
	public static function rule( array $yes_roles, array $yes_ids, array $no_roles, array $no_ids, string $others, string $scope ): array {
		return [
			'v'           => YSMenuRouter::ACCESS_FORMAT_VERSION,
			'allow'       => [ 'roles' => array_values( $yes_roles ), 'users' => array_values( $yes_ids ) ],
			'deny'        => [ 'roles' => array_values( $no_roles ), 'users' => array_values( $no_ids ) ],
			'others'      => $others,
			'super_admin' => 'apply',
			'scope'       => $scope,
		];
	}

	/**
	 * 另外要有的能力：換成現在過得了的角色。
	 *
	 * @param array<string,mixed>      $item
	 * @param array<int|string,string> $able   原本就可以的角色。
	 * @param string[]                 $no
	 * @param int[]                    $no_ids
	 * @return array<string,mixed>
	 */
	private function with_extra( array $item, array $able, array $no, array $no_ids, bool $full ): array {
		$need = $item['extra_capability'];
		$pass = fn( string $role ): bool => $this->passes( $need, $this->roles[ $role ] ?? [ $role => true ], $this->lent[ 'role:' . $role ] ?? [] );
		if ( $this->pro && false !== strpos( $need, 'not:' ) ) { // 「不可以有這個能力」：有的那個角色要明寫不行，不然一人兩種角色會放行。
			$no = array_values( array_unique( array_merge( $no, array_filter( $this->known, static fn( string $role ): bool => ! $pass( $role ) ) ) ) );
		}
		return $this->settle( self::rule( array_filter( $able, $pass ), [], $no, $no_ids, 'deny', 'block' ), fn( array $who ): ?bool => $this->allowed( $item, $who, $full ) );
	}

	/**
	 * 它讓不讓這個帳號進；null＝它沒有擋，是本來就沒有能力（$full 時算不行）。
	 *
	 * @param array<string,mixed> $item
	 * @param array<string,mixed> $who
	 */
	private function allowed( array $item, array $who, bool $full ): ?bool {
		$list = $item['grant_access'];
		$own  = array_intersect_key( $list, array_flip( array_map( static fn( string $role ): string => 'role:' . $role, $who['roles'] ) ) );
		$can  = $this->has( $who['caps'], $item['cap'] );
		$lent = $this->lent[ 'user:' . $who['login'] ] ?? [];
		foreach ( $who['roles'] as $role ) {
			$lent += $this->lent[ 'role:' . $role ] ?? [];
		}
		if ( true !== $can && self::needs_own( $item ) ) {
			return $full ? false : null;
		}
		if ( isset( $list[ 'user:' . $who['login'] ] ) ) {
			$ok = $list[ 'user:' . $who['login'] ];
		} elseif ( [] !== $own ) {
			$ok = in_array( true, $own, true );
		} elseif ( true === $can ) {
			$ok = ! $this->fooled( $item['cap'], $who['caps'], $lent );
		} else {
			return $full ? false : null;
		}
		if ( $ok && '' !== $item['extra_capability'] ) {
			$ok = $this->passes( $item['extra_capability'], $who['caps'], $lent );
		}
		return $ok && ! $full && false === $can ? null : $ok;
	}

	/**
	 * 站上真的有的帳號逐個對：它放行而我們會擋的寫進允許名單，它擋而我們會放的寫進不可以的名單。
	 * 要加的人太多就不加（只會變嚴，由試算列出來）；要擋的放不下就不能搬。
	 *
	 * @param array<string,mixed>                         $rule
	 * @param callable(array<string,mixed>,int):(bool|null) $ask
	 * @return array<string,mixed>
	 */
	private function settle( array $rule, callable $ask ): array {
		$add = [ 'allow' => [], 'deny' => [] ];
		foreach ( $this->accounts as $id => $who ) {
			if ( in_array( $id, $rule['allow']['users'], true ) || in_array( $id, $rule['deny']['users'], true ) ) {
				continue;
			}
			$want = $ask( $who, $id );
			if ( null !== $want && YSMenuRouter::access_allows( $rule, $id, $who['roles'], true ) !== $want ) {
				$add[ $want ? 'allow' : 'deny' ][] = $id;
			}
		}
		if ( count( $rule['allow']['users'] ) + count( $add['allow'] ) <= YSMenuRouter::ACCESS_MAX_ENTRIES ) {
			array_push( $rule['allow']['users'], ...$add['allow'] );
		}
		array_push( $rule['deny']['users'], ...$add['deny'] );
		return $rule;
	}

	/**
	 * [角色或帳號 => 是或否] 分四堆。站上查不到的帳號記下來。
	 *
	 * @param array<string,bool> $list
	 * @return array{0:string[],1:string[],2:int[],3:int[]} 是的角色、否的角色、是的帳號、否的帳號。
	 */
	private function split( array $list ): array {
		$out = [ [], [], [], [] ];
		foreach ( $list as $actor => $yes ) {
			[ $kind, $name ] = array_pad( explode( ':', (string) $actor, 2 ), 2, '' );
			if ( 'role' === $kind ) {
				$out[ $yes ? 0 : 1 ][] = $name;
			} elseif ( 'user' === $kind && isset( $this->logins[ $name ] ) ) {
				$out[ $yes ? 2 : 3 ][] = $this->logins[ $name ];
			} elseif ( 'user' === $kind ) {
				$this->missing[ $name ] = true;
			}
		}
		return $out;
	}

	/**
	 * 這些能力過不過「另外要有的能力」。逗號是或、加號是且、not: 是不可以有；免費版不懂這些，整串當一個能力。
	 * 只用本來就有的能力算；「不可以有」連它借的也算有。
	 *
	 * @param array<string,bool> $caps
	 * @param array<string,true> $lent
	 */
	private function passes( string $need, array $caps, array $lent ): bool {
		if ( ! $this->pro ) {
			return 1 !== preg_match( '/[,+:]/', $need ) && $this->known_cap( $need ) && true === $this->has( $caps, $need );
		}
		$any = false;
		foreach ( explode( ',', $need ) as $all ) { // 每一段都走完：算不出來的能力要全部記下來。
			$ok = true;
			foreach ( array_map( 'trim', explode( '+', $all ) ) as $one ) {
				$not = 0 === strpos( $one, 'not:' );
				$cap = $not ? trim( substr( $one, 4 ) ) : $one;
				if ( '' === $cap ) {
					$ok = $ok && ! $not;
				} elseif ( ! $this->known_cap( $cap ) ) {
					$ok = false;
				} else {
					$has = true === $this->has( $caps, $cap );
					$ok  = $ok && ( $not ? ! $has && true !== $this->has( $lent, $cap ) : $has );
				}
			}
			$any = $any || $ok;
		}
		return $any;
	}

	/** 知不知道誰有這個能力；不知道的記下來，整項不搬。 */
	private function known_cap( string $cap ): bool {
		if ( 0 !== strpos( $cap, 'user:' ) && null !== $this->has( [], $cap ) ) {
			return true;
		}
		$this->unknown[ 0 === strpos( $cap, 'user:' ) ? 'user:' : $cap ] = true;
		return false;
	}

	/** 這些能力裡有沒有這一個；null＝站上沒有人有過，也不是 WordPress 會換算的，不知道。 @param array<string,bool> $caps */
	public function has( array $caps, string $cap ): ?bool {
		if ( 'exist' === $cap ) {
			return true;
		}
		if ( '' === $cap || 'do_not_allow' === $cap ) {
			return false;
		}
		$cap  = ctype_digit( $cap ) ? 'level_' . $cap : $cap;
		foreach ( self::NEEDS[ $cap ] ?? [ $cap ] as $one ) {
			if ( ! empty( $caps[ $one ] ) ) {
				return true;
			}
		}
		if ( isset( self::NEEDS[ $cap ] ) || isset( $this->ever[ $cap ] ) ) {
			return false;
		}
		return empty( $caps['administrator'] ) ? null : true; // 外掛自己判斷的能力，管理員多半有。
	}
}
