<?php
/**
 * v1.15.0：搬之前先算一遍：站上每一種帳號，搬之前與搬完後各看得到、開得了什麼。有人會多看到就不搬。
 *
 * 搬之前＝我們現在的設定加上 Admin Menu Editor 的規則（含它借出去的能力）；它已經停用、只剩設定時，只有我們現在的設定。
 * 搬完後＝新的設定，用帳號原本的能力。
 * 我們這一邊用 YSMenuRouter 本身算（YSTakeoverMenu::view()），不另外寫一份。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;
use YangSheep\AdminMenu\Takeover\YSTakeoverPeople;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverPreview {

	/** 畫面上最多算幾秒；WP-CLI 不限。 */
	public const SCREEN_SECONDS = 25;

	/** 本外掛的設定頁。它自己的 6 頁只看「能不能用設定頁」。 */
	private const OWN = '?page=ys-admin-menu';

	/** 本外掛的子選單分組標題：Admin Menu Editor 會把它當成一般的項目。 */
	private const OWN_HEADING = '?page=ys-am-subhead-';

	/** 本外掛主選單之間的分組標題與分隔線，同上。 */
	private const OWN_TITLE = '?page=ys-ec-sep-';

	/** Admin Menu Editor 自己的頁：停用後本來就會不見。 */
	private const EDITOR_PAGES = [ '?page=menu_editor', '?page=ame-easy-hide', '?page=ame-admin-customizer' ];

	/** 多站才有的能力，它從來不借。 */
	private const NEVER_LENT = [ 'create_sites', 'delete_sites', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options', 'upgrade_network', 'setup_network', 'update_php', 'update_https' ];

	/** @var array<string,mixed> */
	private array $source;

	/** Admin Menu Editor 現在有沒有在跑。 */
	private bool $runs;

	/** @var array<string,mixed> */
	private array $raw;

	/** @var array<int,array<string,mixed>> */
	private array $people;

	/** @var array<string,array<string,mixed>> 要試的頁：target.id => target。 */
	private array $targets = [];

	/** @var array<string,string> 頁 => 原始選單上的名稱。 */
	private array $titles = [];

	/** @var array<string,true> 原始選單上，主選單自己的頁。 */
	private array $tops = [];

	/** @var array<string,string[]> 頁 => 原始選單上寫的能力。 */
	private array $caps = [];

	/** @var array<string,array<int,array<string,mixed>>> 頁 => 它的設定裡指到這一頁的項目。 */
	private array $listed = [];

	/** @var array<string,true> 它換過上層的頁。 */
	private array $moved = [];

	/** @var array<string,string[]> 分不出會載入哪一頁的（YSTakeoverMenu::view() 的 unsure）。 */
	private array $unsure = [];

	/** 到這個時間就停；0＝不限。 */
	private float $until;

	/**
	 * @param array<string,mixed> $source
	 * @param array<string,mixed> $raw
	 * @param array<string,mixed> $site
	 */
	private function __construct( array $source, array $raw, array $site, float $until ) {
		$this->source = $source;
		$this->runs   = ! empty( $source['active'] );
		$this->raw    = $raw;
		$this->people = array_values( (array) ( $site['people'] ?? [] ) );
		$this->until  = $until;
		foreach ( $raw['early']['menu'] as $row ) {
			if ( 'ys-admin-menu' === ( $row[2] ?? '' ) ) {
				$this->titles[ self::OWN ] = YSMenuRouter::plain_title( $row[0] ); // 整組的名稱，不用第一個子選單的。
			}
		}
		foreach ( [ 'early', 'late', 'core' ] as $when ) {
			$list = $raw[ $when ];
			if ( 'core' === $when ) { // WordPress 沒有給這個站用的核心頁（例如舊的連結管理員）不必試。
				foreach ( (array) ( $raw['dropped'] ?? [] ) as $parent => $slugs ) {
					$left                       = static fn( $row ): bool => ! in_array( $row[2] ?? '', $slugs, true );
					$list['submenu'][ $parent ] = array_filter( $list['submenu'][ $parent ] ?? [], $left );
					$list['menu']               = array_filter( $list['menu'], $left );
				}
			}
			$this->targets += YSTakeoverMenu::pages( $list );
			$this->read_titles( $raw[ $when ] );
		}
		$this->read_listed( (array) ( $source['tree'] ?? [] ) );
		foreach ( array_keys( $this->targets ) as $id ) { // 選單上沒有「新增」的文章類型，它照列表那一項判斷：也要試。
			if ( 1 === preg_match( '/^edit\.php(\?post_type=[^&]+)?$/', (string) $id, $type ) ) {
				$form = YSTakeoverMenu::target( 'post-new.php' . ( $type[1] ?? '' ) );
				$this->aim_at( $form );
				$this->titles[ $form['id'] ] ??= ( $this->titles[ $id ] ?? '' ) . '（新增）';
			}
		}
	}

	/**
	 * @param array<string,mixed>                $source   YSMenuEditorReader 的結果。
	 * @param array<string,mixed>                $raw      YSTakeoverMenu::raw()。
	 * @param array<string,mixed>                $site     YSTakeoverPeople::site()。
	 * @param array{config:array,access:array}   $ours_now 我們現在的設定。
	 * @param array{config:array,access:array}   $ours_new 搬完後的設定（完整內容）。
	 * @param int                                $seconds  0＝不限。
	 * @return array{
	 *     ok:bool,people:int,pages:int,ms:int,
	 *     wider:array<int,array{person:string,label:string,count:int,id:string,title:string,what:string}>,
	 *     narrower:array<int,array{person:string,label:string,count:int,id:string,title:string,what:string,why:string,still?:bool}>,
	 *     appears:array<int,array{person:string,label:string,count:int,id:string,title:string}>,
	 *     order_changed:string[],
	 *     subs_changed:array<int,array{person:string,label:string,count:int,id:string,title:string}>,
	 *     doubled:array<int,array{person:string,label:string,count:int,id:string,title:string}>,
	 *     kept:array<int,array{person:string,label:string,count:int,id:string,title:string}>,
	 *     headings:array<int,array{person:string,label:string,count:int,id:string,title:string}>,
	 *     folded:array<int,array{person:string,label:string,count:int,id:string,title:string,under:string}>,
	 *     before_seen:array<string,array{rows:string[],opens:string[]}>,
	 *     problems:array<int,array>
	 * }
	 *   ok：沒有人變寬，而且沒有 problems。what：menu（側欄）、url（直接開網址）、manage（用設定頁）。why：lent_cap、many_roles、same_page、manage、other。
	 *   still：網址打不開了，但側欄還看得到那一列。title 一定有字：誰的側欄上都沒有名稱的頁寫「沒有名稱的頁」。
	 *   appears：Admin Menu Editor 開著時讀不到、原始選單上也沒有、側欄會多出來、但這個人本來就開得了的頁；只告知，不算變寬。
	 *   它的設定裡有這一頁時（以前讀得到），還要照它的設定本來就給這個人看。它沒在跑時：它的設定加的連結，或別的外掛自己收起來的頁又出現。
	 *   order_changed：主選單先後會變的人。subs_changed：哪一組（id、title 是主選單）的子選單先後會變；換了上層的那幾項不算，轉換的清單已經寫了。
	 *   doubled：同一組裡有兩列是同一頁，它只留一列、搬完兩列都在的（title 是多出來的那一列）。
	 *   kept：跟主選單同一頁的子選單，搬之前看不到、搬完看得到的。headings：搬完後不見的分組標題。
	 *   folded：側欄少掉、但那是別的外掛自己收起來的（under 是主選單的名稱），網址照樣開得了；不放進 narrower。
	 *   before_seen：person.key => 搬之前看得到、開得了的頁（id 的 sha256 前 8 碼）；appears 的頁也放進 rows，搬完核對才不會誤判。沒算完時是空的。
	 */
	public static function run( array $source, array $raw, array $site, array $ours_now, array $ours_new, int $seconds ): array {
		$from = microtime( true );
		$out  = [ 'ok' => false, 'people' => 0, 'pages' => 0, 'wider' => [], 'narrower' => [], 'appears' => [], 'order_changed' => [], 'subs_changed' => [], 'doubled' => [], 'kept' => [], 'headings' => [], 'folded' => [], 'before_seen' => [], 'problems' => array_values( (array) ( $site['problems'] ?? [] ) ), 'ms' => 0 ];
		if ( [] === $out['problems'] ) {
			$out = YSTakeoverPeople::without_filters(
				YSTakeoverMenu::editor_dirs(),
				static fn(): array => ( new self( $source, $raw, $site, $seconds > 0 ? $from + $seconds : 0.0 ) )->compare( $ours_now, $ours_new, $out )
			);
		}
		$out['ms'] = (int) round( 1000 * ( microtime( true ) - $from ) );
		return $out;
	}

	/**
	 * 停用之後再算一次：有沒有人看到、開得了 before_seen 裡沒有的頁。
	 *
	 * @param array<string,mixed> $raw
	 * @param array<string,mixed> $site
	 * @param array{config:array,access:array}                       $ours
	 * @param array<string,array{rows:string[],opens:string[]}>      $before_seen
	 * @return array<int,array<string,mixed>> 同 wider；空的＝沒有。
	 * @throws \RuntimeException 沒辦法比：too_many_people、too_slow，或 no_seen（before_seen 裡一個人都對不到）。不可以當成沒有人變寬。
	 */
	public static function recheck( array $raw, array $site, array $ours, array $before_seen, int $seconds ): array {
		if ( ! empty( $site['problems'] ) ) {
			throw new \RuntimeException( 'too_many_people' );
		}
		$until = $seconds > 0 ? microtime( true ) + $seconds : 0.0;
		return YSTakeoverPeople::without_filters(
			YSTakeoverMenu::editor_dirs(),
			static fn(): array => ( new self( [], $raw, $site, $until ) )->compare_seen( $ours, $before_seen, (array) ( $site['roles'] ?? [] ) )
		);
	}

	// ───────── 比較

	/** @param array{config:array,access:array} $now @param array{config:array,access:array} $new @param array<string,mixed> $out @return array<string,mixed> */
	private function compare( array $now, array $new, array $out ): array {
		$this->aim( $now, $new );
		$both = $this->each(
			fn( array $person, array $targets ): array => [ 'before' => $this->before( $person, $now, $targets ), 'after' => $this->after( $person, $new, $targets ) ]
		);
		$out['pages'] = count( array_filter( $this->targets, static fn( array $target ): bool => ! $target['external'] ) );
		$this->learn_titles( $both );
		foreach ( $this->people as $n => $person ) {
			if ( ! isset( $both[ $n ] ) ) {
				continue;
			}
			++$out['people'];
			[ 'before' => $before, 'after' => $after ] = $both[ $n ];
			$had  = self::rows_by_id( $before['rows'] );
			$gets = self::rows_by_id( $after['rows'] );
			$add  = function ( string $list, string $id, string $title, array $more = [] ) use ( &$out, $person ): void {
				$title          = '' !== $title ? $title : ( $this->titles[ $id ] ?? '' );
				$out[ $list ][] = [ 'person' => $person['key'], 'label' => $person['label'], 'count' => $person['count'], 'id' => $id, 'title' => '' !== $title ? $title : YSTakeoverText::say( 'page_unnamed', [ 'slug' => str_starts_with( $id, '?page=' ) ? substr( $id, 6 ) : $id ] ) ] + $more;
			};
			if ( $before['manage'] !== $after['manage'] ) {
				$add( $after['manage'] ? 'wider' : 'narrower', self::OWN, $this->titles[ self::OWN ] ?? self::OWN, [ 'what' => 'manage' ] + ( $after['manage'] ? [] : [ 'why' => 'manage' ] ) );
			}
			$seen = $had;
			foreach ( $gets as $id => $row ) {
				if ( isset( $had[ $id ] ) || self::is_own( $id ) ) {
					continue;
				}
				$unseen = ! isset( $before['known'][ $id ] ) && ! isset( $this->caps[ $id ] ) && ( ! $this->runs || ! isset( $this->listed[ $id ] ) || isset( $before['late'][ $id ] ) );
				$unseen = $unseen || ( ! $this->runs && isset( $before['folded'][ $id ] ) );
				if ( $unseen && ( ! isset( $this->targets[ $id ] ) || $this->targets[ $id ]['external'] || ! empty( $before['opens'][ $id ] ) ) ) {
					$add( 'appears', $id, $row['title'] );
					$seen[ $id ] = $row;
				} else {
					$add( 'wider', $id, $this->full_title( $id, $row ), [ 'what' => 'menu' ] );
				}
			}
			foreach ( array_diff_key( $had, $gets ) as $id => $row ) {
				if ( isset( $after['folded'][ $id ] ) && ! empty( $after['opens'][ $id ] ) ) {
					$add( 'folded', $id, $row['title'], [ 'under' => $after['folded'][ $id ] ] );
				} elseif ( ! self::is_own( $id ) ) {
					$add( 'narrower', $id, $row['title'], [ 'what' => 'menu', 'why' => $this->why( $id, $person, $before['lent'] ) ] );
				}
			}
			foreach ( $after['opens'] as $id => $open ) {
				if ( $open === $before['opens'][ $id ] || self::is_own( $id ) ) {
					continue;
				}
				$row = $had[ $id ] ?? $gets[ $id ] ?? null;
				if ( $open ) {
					$add( 'wider', $id, $this->full_title( $id, $row ), [ 'what' => 'url' ] );
				} else {
					$add( 'narrower', $id, $row['title'] ?? '', [ 'what' => 'url', 'why' => $this->why( $id, $person, $before['lent'] ) ] + ( isset( $gets[ $id ] ) ? [ 'still' => true ] : [] ) );
				}
			}
			if ( self::order_of( $before['rows'], $gets ) !== self::order_of( $after['rows'], $had ) && ! in_array( $person['label'], $out['order_changed'], true ) ) {
				$out['order_changed'][] = $person['label'];
			}
			$was = self::groups_of( $before['rows'] );
			$is  = self::groups_of( $after['rows'] );
			foreach ( array_intersect_key( $is, $was ) as $id => $group ) {
				$same = fn( array $one, array $other ): array => array_keys( array_diff_key( array_intersect_key( $one['subs'], $other['subs'] ), $this->moved ) );
				if ( $same( $was[ $id ], $group ) !== $same( $group, $was[ $id ] ) ) {
					$add( 'subs_changed', (string) $id, $group['title'] );
				}
				if ( isset( $group['subs'][ $id ] ) && ! isset( $was[ $id ]['subs'][ $id ] ) && $this->hides_twin( (string) $id ) ) {
					$add( 'kept', (string) $id, $group['subs'][ $id ][0] );
				}
				foreach ( $group['subs'] as $page => $titles ) {
					$more = array_values( array_diff( $titles, $was[ $id ]['subs'][ $page ] ?? $titles ) );
					if ( count( $titles ) > count( $was[ $id ]['subs'][ $page ] ?? $titles ) ) {
						$add( 'doubled', $id . '>' . $page, $more[0] ?? end( $titles ) );
					}
				}
			}
			foreach ( array_diff( self::headings_of( $before['rows'] ), self::headings_of( $after['rows'] ) ) as $title ) {
				$add( 'headings', $title, $title );
			}
			$out['before_seen'][ $person['key'] ] = [ 'rows' => self::marks( array_keys( $seen ) ), 'opens' => self::marks( array_keys( array_filter( $before['opens'] ) ) ) ];
		}
		foreach ( array_intersect( (array) ( $this->raw['late_only'] ?? [] ), array_column( $out['wider'], 'id' ) ) as $id ) {
			if ( isset( $this->listed[ $id ] ) ) { // 它管得到、我們管不到的，才是「太晚加」造成的。
				$out['problems'][] = YSTakeoverText::line( 'late_menu', [ 'title' => $this->titles[ $id ] ?? $id ] );
			}
		}
		ksort( $this->unsure );
		foreach ( $this->unsure as $slugs ) {
			$names              = array_map( fn( string $slug ): string => '「' . ( $this->titles[ YSTakeoverMenu::target( $slug )['id'] ] ?? $slug ) . '」', $slugs );
			$out['problems'][] = YSTakeoverText::line( 'same_name_page', [ 'titles' => implode( '、', $names ) ] );
		}
		if ( count( $both ) < count( $this->people ) ) {
			$out['problems'][]  = YSTakeoverText::line( 'too_slow' );
			$out['before_seen'] = [];
		}
		$out['ok'] = [] === $out['wider'] && [] === $out['problems'];
		return $out;
	}

	/**
	 * @param array{config:array,access:array}                                    $ours
	 * @param array<string,array{rows:string[],opens:string[]}>                   $before_seen
	 * @param array<string,array{name:string,caps:array<string,bool>}>            $roles
	 * @return array<int,array<string,mixed>>
	 */
	private function compare_seen( array $ours, array $before_seen, array $roles ): array {
		$this->aim( $ours, $ours );
		$seen = [];
		foreach ( $this->people as $n => $person ) { // 這中間才換人操作的帳號沒有自己的一份：照跟他一樣的那一種比。
			$seen[ $n ] = $before_seen[ $person['key'] ] ?? $before_seen[ YSTakeoverPeople::kind( $person, $roles ) ] ?? null;
		}
		$this->people = array_values( array_intersect_key( $this->people, array_filter( $seen ) ) ); // 這中間才出現的新組合沒有東西可以比。
		$seen         = array_values( array_filter( $seen ) );
		if ( [] === $seen ) {
			throw new \RuntimeException( 'no_seen' );
		}
		$views = $this->each( fn( array $person, array $targets ): array => [ 'after' => $this->after( $person, $ours, $targets ) ] );
		if ( count( $views ) < count( $this->people ) ) {
			throw new \RuntimeException( 'too_slow' );
		}
		$out = [];
		foreach ( $this->people as $n => $person ) {
			$after = $views[ $n ]['after'];
			$rows  = array_flip( $seen[ $n ]['rows'] );
			$opens = array_flip( $seen[ $n ]['opens'] );
			$add   = static function ( string $id, string $title, string $what ) use ( &$out, $person ): void {
				$out[] = [ 'person' => $person['key'], 'label' => $person['label'], 'count' => $person['count'], 'id' => $id, 'title' => '' === $title ? $id : $title, 'what' => $what ];
			};
			if ( $after['manage'] && ! isset( $opens[ self::mark( self::OWN ) ] ) ) {
				$add( self::OWN, $this->titles[ self::OWN ] ?? self::OWN, 'manage' );
			}
			$gets = self::rows_by_id( $after['rows'] );
			foreach ( $gets as $id => $row ) {
				if ( ! self::is_own( $id ) && ! isset( $rows[ self::mark( $id ) ] ) ) {
					$add( $id, $row['title'], 'menu' );
				}
			}
			foreach ( array_filter( $after['opens'] ) as $id => $open ) {
				if ( ! self::is_own( $id ) && ! isset( $opens[ self::mark( $id ) ] ) ) {
					$add( $id, $gets[ $id ]['title'] ?? $this->titles[ $id ] ?? $id, 'url' );
				}
			}
		}
		return $out;
	}

	// ───────── 一個一個算

	/**
	 * 每個人算一次。側欄上才出現的頁（套用設定時才加的）也要試：先拿能力最多的人看一次有哪些，漏掉的最後補。
	 *
	 * @param callable $look fn( array $person, array $targets ): array<string,array>；每一份都有 rows、opens。
	 * @return array<int,array<string,array>> 沒算完時少幾個人。
	 */
	private function each( callable $look ): array {
		if ( [] === $this->people ) {
			return [];
		}
		$sizes = array_map( static fn( array $person ): int => count( array_filter( $person['caps'] ) ), $this->people );
		$this->aim_rows( $look( $this->people[ array_search( max( $sizes ), $sizes, true ) ], [] ) );
		$out  = [];
		$todo = $this->targets;
		while ( [] !== $todo ) {
			$had = $this->targets;
			foreach ( $this->people as $n => $person ) {
				if ( $this->until > 0 && microtime( true ) >= $this->until ) {
					return $todo === $had ? $out : []; // 補試的那一輪沒做完，每個人都少試幾頁。
				}
				foreach ( $look( $person, $todo ) as $side => $view ) {
					$out[ $n ][ $side ]          = $out[ $n ][ $side ] ?? $view;
					$out[ $n ][ $side ]['opens'] = $view['opens'] + $out[ $n ][ $side ]['opens'];
					$this->unsure               += $view['unsure'];
				}
				$this->aim_rows( $out[ $n ] );
			}
			$todo = array_diff_key( $this->targets, $had );
		}
		return $out;
	}

	/** 搬之前：我們現在的設定，再加上它的規則；它沒在跑，規則與借出去的能力現在都沒有作用。 @param array<string,mixed> $person @param array{config:array,access:array} $ours @param array<string,array> $targets @return array<string,mixed> */
	private function before( array $person, array $ours, array $targets ): array {
		if ( ! $this->runs ) {
			$view = $this->after( $person, $ours, $targets );
			return [ 'known' => YSTakeoverMenu::pages( $view['at_editor'] ), 'lent' => [] ] + $view;
		}
		$lent = YSMenuEditorRules::lent( $this->source, $person );
		$gave = YSMenuEditorRules::lent( $this->source, $person, true );
		$user = YSTakeoverPeople::as_user( $person, $lent );
		$own  = YSTakeoverMenu::target( 'ys-admin-menu' );
		return $this->lending(
			$user->ID,
			$lent,
			function ( callable $ask ) use ( $person, $ours, $targets, $lent, $gave, $user, $own ): array {
				$view = YSTakeoverMenu::view( $this->raw, $user, $ours, $targets, ! empty( $this->source['has_menu'] ) );
				$out  = [ 'rows' => $view['rows'], 'opens' => $view['opens'], 'unsure' => $view['unsure'], 'manage' => $view['manage'], 'known' => YSTakeoverMenu::pages( $view['at_editor'] ), 'lent' => $lent ];
				if ( empty( $this->source['has_menu'] ) ) {
					return $out;
				}
				$bare = YSTakeoverPeople::as_user( $person, $gave );
				$can  = static fn( string $cap, bool $direct = false ): bool => $direct ? $ask( $bare, $cap, $gave ) : $ask( $user, $cap, $lent );
				$out['rows'] = YSMenuEditorRules::rows( $this->source, $view['at_editor'], $person, $can );
				$late        = isset( $view['at_editor']['late'] ) ? YSTakeoverMenu::pages( [ 'menu' => [], 'submenu' => $view['at_editor']['late'] ] ) : [];
				if ( [] !== array_intersect_key( $this->listed, array_diff_key( $late, $out['known'] ) ) ) {
					$out['late'] = self::rows_by_id( YSMenuEditorRules::rows_with_late( $this->source, $view['at_editor'], $person, $can ) );
				}
				foreach ( $targets as $id => $target ) {
					if ( ! empty( $out['opens'][ $id ] ) ) {
						$out['opens'][ $id ] = YSMenuEditorRules::opens( $this->source, $view['at_editor'], $person, $can, $target );
					}
				}
				$out['manage'] = $out['manage'] && YSMenuEditorRules::opens( $this->source, $view['at_editor'], $person, $can, $own );
				return $out;
			}
		);
	}

	/** 搬完後：新的設定，用原本的能力。 @param array<string,mixed> $person @param array{config:array,access:array} $ours @param array<string,array> $targets @return array<string,mixed> */
	private function after( array $person, array $ours, array $targets ): array {
		return YSTakeoverMenu::view( $this->raw, YSTakeoverPeople::as_user( $person ), $ours, $targets, false );
	}

	/**
	 * 它借能力時做的兩件事：把借的能力在別的過濾之後再放一次；店家設定裡記過「不是角色能力」的，問的時候不換成別的能力。
	 *
	 * @param array<string,bool> $lent
	 * @param callable           $work fn( callable $ask )；$ask = fn( WP_User $user, string $cap, array $lent ): bool，問這個人有沒有這個能力。
	 * @return mixed
	 */
	private function lending( int $user_id, array $lent, callable $work ) {
		$now  = $lent;
		$meta = array_diff_key( array_fill_keys( array_map( 'strval', (array) ( $this->source['suspected'] ?? [] ) ), true ), array_fill_keys( self::NEVER_LENT, true ) );
		$same = static function ( $needs, $cap = '', $id = 0 ) use ( &$now, $meta, $user_id ) {
			return (int) $id === $user_id && isset( $now[ $cap ], $meta[ $cap ] ) && ! in_array( 'do_not_allow', (array) $needs, true ) ? [ $cap ] : $needs;
		};
		$give = static function ( $caps, $needs = [], $args = [] ) use ( &$now, $user_id ) {
			return is_array( $caps ) && (int) ( $args[1] ?? 0 ) === $user_id ? array_merge( $caps, $now ) : $caps;
		};
		$ask  = static function ( \WP_User $user, string $cap, array $lent ) use ( &$now ): bool {
			$was                     = [ $now, $GLOBALS['current_user'] ?? null ];
			$now                     = $lent;
			$GLOBALS['current_user'] = $user; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 別的外掛的過濾會看目前帳號；問完換回。
			try {
				return $user->has_cap( $cap );
			} finally {
				[ $now, $GLOBALS['current_user'] ] = $was; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 同上。
			}
		};
		add_filter( 'map_meta_cap', $same, 200, 3 );
		add_filter( 'user_has_cap', $give, 200, 3 );
		try {
			return $work( $ask );
		} finally {
			remove_filter( 'map_meta_cap', $same, 200 );
			remove_filter( 'user_has_cap', $give, 200 );
		}
	}

	// ───────── 要試哪些頁

	/** @param array{config:array,access:array} ...$ours */
	private function aim( array ...$ours ): void {
		foreach ( $ours as [ 'config' => $config ] ) {
			foreach ( (array) ( $config['top_copies']['items'] ?? [] ) as $copy ) {
				$this->aim_at( YSTakeoverMenu::target( (string) ( $copy['slug'] ?? '' ), (string) ( $copy['parent_slug'] ?? '' ) ) );
			}
			foreach ( (array) ( $config['custom_items']['items'] ?? [] ) as $link ) {
				$this->aim_at( YSTakeoverMenu::target( (string) ( $link['url'] ?? '' ) ) );
			}
		}
	}

	/** @param array<string,array<string,mixed>> $views */
	private function aim_rows( array $views ): void {
		foreach ( $views as $view ) {
			foreach ( array_keys( self::rows_by_id( $view['rows'] ) ) as $id ) {
				if ( ! isset( $this->targets[ $id ] ) ) {
					$this->aim_at( YSTakeoverMenu::target( str_starts_with( $id, '?' ) ? 'admin.php' . $id : $id ) );
				}
			}
		}
	}

	/** @param array<string,mixed> $target */
	private function aim_at( array $target ): void {
		if ( ! in_array( $target['id'], self::EDITOR_PAGES, true ) ) {
			$this->targets[ $target['id'] ] ??= $target;
		}
	}

	/** @param array{menu:array,submenu:array} $list */
	private function read_titles( array $list ): void {
		foreach ( [ ...array_map( null, array_keys( $list['submenu'] ), array_values( $list['submenu'] ) ), [ '', $list['menu'] ] ] as [ $parent, $rows ] ) {
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && '' !== (string) ( $row[2] ?? '' ) ) {
					$id                    = YSTakeoverMenu::target( (string) $row[2], (string) $parent )['id'];
					$this->tops           += '' === $parent ? [ $id => true ] : [];
					$this->titles[ $id ] ??= YSMenuRouter::plain_title( $row[0] ?? '' );
					$this->caps[ $id ][]   = (string) ( $row[1] ?? '' );
				}
			}
		}
	}

	/** @param array<int,array<string,mixed>> $items @param string $under 放在哪個主選單底下。 */
	private function read_listed( array $items, string $under = '' ): void {
		foreach ( $items as $item ) {
			if ( 'item' === $item['type'] && ! in_array( $item['special'] ?? '', [ 'unclickable', 'embedded' ], true ) && '' !== (string) $item['file'] ) {
				$target = YSTakeoverMenu::target( (string) $item['file'], (string) ( $item['origin'] ?? '' ) );
				$this->aim_at( $target );
				$this->listed[ $target['id'] ][] = $item;
				if ( $under !== (string) ( $item['origin'] ?? '' ) ) {
					$this->moved[ $target['id'] ] = true;
				}
				$name = YSMenuRouter::plain_title( $item['set']['menu_title'] ?? $item['defaults']['menu_title'] ?? '' );
				if ( '' !== $name ) { // 原始選單上沒有的頁，用它設定裡的名稱。
					$this->titles[ $target['id'] ] ??= $name;
				}
			}
			$this->read_listed( (array) ( $item['items'] ?? [] ), (string) $item['file'] );
		}
	}

	/** 它的設定有沒有把「跟主選單同一頁」的那個子選單藏起來。 */
	private function hides_twin( string $id ): bool {
		return [] !== array_filter( $this->listed[ $id ] ?? [], static fn( array $item ): bool => '' !== ( $item['origin'] ?? '' ) && ( $item['hidden'] || in_array( true, $item['hidden_from_actor'], true ) ) );
	}

	/** 原始選單與它的設定裡都沒有名稱的頁：別人的側欄上有就用。 @param array<int,array<string,array<string,mixed>>> $both */
	private function learn_titles( array $both ): void {
		foreach ( $both as $views ) {
			foreach ( $views as $view ) {
				foreach ( $view['rows'] as $row ) {
					if ( '' !== $row['title'] && '' === ( $this->titles[ $row['id'] ] ?? '' ) ) {
						$this->titles[ $row['id'] ] = $row['title'];
					}
				}
			}
		}
	}

	// ───────── 小工具

	/**
	 * 會多看到的頁叫什麼。沒有主選單那一頁的權限時，WordPress 把主選單連到底下第一個進得去的頁：只寫主選單的名稱看不出是哪一頁，兩個都寫。
	 *
	 * @param array<string,mixed>|null $row 側欄上的那一列；沒有是 null。
	 */
	private function full_title( string $id, ?array $row ): string {
		$own = $this->titles[ $id ] ?? '';
		if ( null === $row || '' === $row['title'] ) {
			return $own;
		}
		return '' !== $row['parent'] || isset( $this->tops[ $id ] ) || '' === $own || $own === $row['title'] ? $row['title'] : $row['title'] . ' > ' . $own;
	}

	/**
	 * 少看到這一頁的原因。
	 *
	 * @param array<string,mixed> $person
	 * @param array<string,bool>  $lent
	 */
	private function why( string $id, array $person, array $lent ): string {
		if ( ! $this->runs ) { // 下面的原因說的都是它在跑的時候。
			return 'other';
		}
		foreach ( $this->caps[ $id ] ?? [] as $cap ) {
			if ( ! empty( $lent[ $cap ] ) && empty( $person['caps'][ $cap ] ) ) {
				return 'lent_cap';
			}
		}
		$items = $this->listed[ $id ] ?? [];
		$rules = array_map( static fn( array $item ): array => [ $item['grant_access'], $item['hidden'], $item['hidden_from_actor'], $item['extra_capability'] ], $items );
		foreach ( count( $person['roles'] ) > 1 ? $items : [] as $item ) {
			$says = [];
			foreach ( $person['roles'] as $role ) {
				$says[] = [ $item['grant_access'][ 'role:' . $role ] ?? null, ! empty( $item['hidden_from_actor'][ 'role:' . $role ] ) ];
			}
			if ( count( array_unique( $says, SORT_REGULAR ) ) > 1 ) {
				return 'many_roles';
			}
		}
		return count( array_unique( $rules, SORT_REGULAR ) ) > 1 ? 'same_page' : 'other'; // 同一頁的幾項設得不一樣。
	}

	/** @param array<int,array<string,mixed>> $rows @return array<string,array<string,mixed>> 分組標題、分隔線、點了不會去哪裡的項目、它自己的頁、外掛自己會從側欄拿掉的頁不算。 */
	private static function rows_by_id( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( 'item' === $row['kind'] && '' !== $row['id'] && ! str_starts_with( $row['id'], '#' ) && ! str_starts_with( $row['id'], self::OWN_HEADING ) && ! str_starts_with( $row['id'], self::OWN_TITLE ) && ! in_array( $row['id'], self::EDITOR_PAGES, true ) && ! YSMenuEditorRules::ignores( $row['id'] ) ) {
				$out[ $row['id'] ] ??= $row;
			}
		}
		return $out;
	}

	/** 主選單的先後，只看 $also 裡也有的。 @param array<int,array<string,mixed>> $rows @param array<string,mixed> $also @return string[] */
	private static function order_of( array $rows, array $also ): array {
		$tops = array_filter( $rows, static fn( array $row ): bool => '' === $row['parent'] && empty( $row['deep'] ) );
		return array_keys( array_intersect_key( self::rows_by_id( $tops ), $also ) );
	}

	/** 每個主選單底下的子選單，由上到下：主選單的頁 => { title、subs：頁 => 名稱（同一頁有兩列就有兩個） }。 @param array<int,array<string,mixed>> $rows @return array<string,array{title:string,subs:array<string,string[]>}> */
	private static function groups_of( array $rows ): array {
		$known = self::rows_by_id( $rows );
		$out   = [];
		foreach ( $rows as $row ) {
			if ( '' === $row['parent'] ) {
				$out[ $row['id'] ] ??= [ 'title' => $row['title'], 'subs' => [] ];
			} elseif ( isset( $known[ $row['id'] ], $out[ $row['parent'] ] ) ) {
				$out[ $row['parent'] ]['subs'][ $row['id'] ][] = $row['title'];
			}
		}
		return array_intersect_key( $out, $known );
	}

	/** 主選單之間的分組標題（它那邊「點了不會去哪裡」的項目、它當成一般項目的我們的標題也算）。 @param array<int,array<string,mixed>> $rows @return string[] */
	private static function headings_of( array $rows ): array {
		$all = array_filter( $rows, static fn( array $row ): bool => '' === $row['parent'] && '' !== $row['title'] && ( 'heading' === $row['kind'] || str_starts_with( $row['id'], '#' ) || str_starts_with( $row['id'], self::OWN_TITLE ) ) );
		return array_values( array_unique( array_column( $all, 'title' ) ) );
	}

	private static function is_own( string $id ): bool {
		return str_starts_with( $id, '?page=' ) && in_array( substr( $id, 6 ), YSAccess::OWN_PAGES, true );
	}

	private static function mark( string $id ): string {
		return substr( hash( 'sha256', $id ), 0, 8 );
	}

	/** @param array<int,int|string> $ids @return string[] */
	private static function marks( array $ids ): array {
		return array_values( array_unique( array_map( static fn( $id ): string => self::mark( (string) $id ), $ids ) ) );
	}
}
