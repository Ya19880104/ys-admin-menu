<?php
/**
 * v1.15.0：Admin Menu Editor 的設定（YSMenuEditorReader 的 source）→ 我們的設定。純計算，不讀也不寫資料庫。
 *
 * 限制只可以一樣或變嚴。不能照搬的寫進 stop，整項就不搬。
 * 那一份用來檢查結果的 AME 規則不可以拿來用：兩邊要各自寫。
 *
 * 這一支走設定樹、決定每一項放哪裡。誰可以看在 YSMenuEditorAccess，選單以外的設定在 YSMenuEditorSettings，
 * 併到現在的設定與清理在 YSMenuEditorMerge。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorConverter {

	/** 從它搬過來的規則，在 access_also 裡的來源。 */
	public const RULE_SOURCE = 'admin-menu-editor';

	/** 它自己的頁：停用後就沒有了，不用搬。 */
	private const EDITOR_PAGES = [ 'menu_editor', 'ame-easy-hide', 'ame-admin-customizer' ];

	private const TOOLBOX = 'ys-toolbox';

	/** 主選單要的能力 WordPress 依人決定的：代稱 => [ 選單上寫的, 換成 ]。 */
	private const EITHER = [ 'themes.php' => [ 'switch_themes', YSMenuEditorAccess::APPEARANCE ], 'update-core.php' => [ 'update_core', YSMenuEditorAccess::UPDATES ] ];

	private YSMenuEditorAccess $who;

	/** @var array{menu:array,submenu:array} 站上現在的選單（含晚加的）。 */
	private array $list;

	/** @var array<string,string> WordPress 換過代稱的上層：舊 => 新。 */
	private array $swaps;

	/** @var array<string,string[]> 擷取的人沒有權限、先被拿掉的核心子選單。 */
	private array $dropped;

	/** @var string[] 真的有內容的外掛頁。 */
	private array $hooks;

	/** @var array<string,true> 底下有沒登記的子選單的主選單，見 only_able()。 */
	private array $pushed;

	/** @var array<string,true> 我們這邊已經改過名稱的選單；'*'＝主選單都用建議排序的名稱。 */
	private array $renamed;

	/** @var array{top:array<string,array>,sub:array<string,array<string,array>>} 站上現在的選單，用代稱找。 */
	private array $now = [ 'top' => [], 'sub' => [] ];

	/** @var array<string,float> 子選單現在排在哪裡：「上層>代稱」=> 位置。它排過的照它的。 */
	private array $spots = [];

	/** 店家設了「設定裡沒有的選單排在最下面」。 */
	private bool $bottom;

	/** @var array<int,array<string,mixed>> 更新過的設定樹。 */
	private array $tops;

	/** @var array<int,array{0:array<string,mixed>,1:?array<string,mixed>}> 每一項（含第三層）與它的上層。 */
	private array $flat = [];

	/** @var array<string,true> 設定樹用到的 template。 */
	private array $used = [];

	/** @var array<string,array{0:array<string,mixed>,1:bool}>|null 代稱 => [ 那一項, 是不是子選單 ]。 */
	private ?array $by_file = null;

	/** 列：我們的欄位，加上 _rules（{access,cascade,url_match}[]）與 _name（給人看的名稱）。 @var array<int,array<string,mixed>> */
	private array $native = [];

	/** @var array<int,array<string,mixed>> */
	private array $subs = [];

	/** @var array<int,array{slug:string,parent_slug:string}> */
	private array $copies = [];

	/** @var array<int,array{url:string,title:string}> */
	private array $links = [];

	/** @var array<string,mixed> */
	private array $defaults = [];

	/** @var array<string,array<int,array{access:array,url_match:bool,name:string}>> 另外要掛在某一頁上的規則：代稱 => 規則。 */
	private array $pages = [];

	/** @var array<string,array<int,string>> 代碼 => 名稱。 */
	private array $said = [];

	/** @var array<int,array{from:string,to:string,set:string[],why:string}> */
	private array $trace = [];

	private int $order = 0;
	private int $count = 0;

	/** @var array<string,array{page:string,rest:array<string,mixed>,hash:string,plugin:bool,url:string}> */
	private static array $guards = [];

	/**
	 * @param array<string,mixed> $source YSMenuEditorReader 的結果。
	 * @param array<string,mixed> $raw    YSTakeoverMenu::raw()；看 late 那一份（含晚加的），沒有才看 early。
	 * @param array<string,mixed> $site   YSTakeoverPeople::site()，可以另外帶 accounts。
	 * @param array<string,mixed> $base   我們現在的設定：{ config、access、dashboard_widgets、theme }，沒有的是 []。
	 * @return array{
	 *     ours:array{config:?array,access:?array,dashboard_widgets:?array,theme:?array},
	 *     moves:array<int,array>,look:array<int,array>,narrow:array<int,array>,lost:array<int,array>,stop:array<int,array>,
	 *     trace:array<int,array{from:string,to:string,set:string[],why:string}>,
	 *     hash:string
	 * }
	 *   ours：各選項要寫的完整內容；null＝不動。access_also 的 at 先放 0，寫入前才換成時間。
	 *   trace：每一項從哪來、寫到哪；to 是空字串＝沒搬，why 寫代碼。hash：ours 的 sha256（鍵先排序）。
	 */
	public static function convert( array $source, array $raw, array $site, array $base ): array {
		self::$guards = [];
		$work         = new self( $source, $raw, $site, (array) ( $base['config'] ?? [] ) );
		if ( $source['has_menu'] ) {
			$work->run( $source );
		} else {
			$work->say( 'ame_no_menu', '' );
		}
		$other = YSMenuEditorSettings::convert( $source, $site, $base, $work->who, isset( $work->said['moved_heading'] ) );
		return YSMenuEditorMerge::result(
			$source['has_menu'] || [] !== $work->defaults ? [ 'native' => $work->native, 'subs' => $work->subs, 'copies' => $work->copies, 'links' => $work->links, 'defaults' => $work->defaults ] : null,
			$other,
			$base,
			$work->said,
			$work->trace,
			$work->who
		);
	}

	private function __construct( array $source, array $raw, array $site, array $config ) {
		$this->list    = ( $raw['late'] ?? null ) ?: ( $raw['early'] ?? [] );
		$this->list   += [ 'menu' => [], 'submenu' => [] ];
		$this->swaps   = array_map( 'strval', (array) ( $raw['swaps'] ?? [] ) );
		$this->dropped = (array) ( $raw['dropped'] ?? [] );
		$this->hooks   = array_map( 'strval', (array) ( $raw['hooked'] ?? $raw['hooks'] ?? [] ) );
		$this->pushed  = isset( $raw['hooks'] ) ? YSTakeoverMenu::pushed( $raw ) : [];
		$this->who     = new YSMenuEditorAccess( 'free' !== $source['edition'], $source['actors'], $site );
		$this->renamed = '' === YSSuggestedOrder::fixed_set( $config ) ? [] : [ '*' => true ];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $row ) {
				if ( is_array( $row ) && is_string( $row['slug'] ?? null ) && ! empty( $row['title_override'] ) ) {
					$this->renamed[ self::key( $row['slug'] ) ] = true;
				}
			}
		}
		uksort( $this->list['menu'], 'strnatcasecmp' ); // WordPress 自己排側欄的順序。
		foreach ( $this->list['menu'] as $row ) {
			if ( ! self::is_line( (array) $row ) ) {
				$this->now['top'][ self::key( (string) $row[2] ) ] ??= $row;
			}
		}
		foreach ( $this->list['submenu'] as $parent => $rows ) {
			foreach ( (array) $rows as $spot => $row ) {
				$this->now['sub'][ self::key( (string) $parent ) ][ self::key( (string) $row[2] ) ] ??= $row;
				$this->spots[ self::key( (string) $parent ) . '>' . self::key( (string) $row[2] ) ]   = (float) $spot; // 同一組有兩列是同一頁時，它用後面那一列。
			}
		}
		$this->bottom = 'relative' !== $source['settings']['unused_position'];
		$this->tops   = $this->fresh( $source['tree'], null );
	}

	// ───────── 設定樹

	/**
	 * 每一項換成站上現在的樣子，多幾格：n（編號）、parent（原本的上層）、slug（現在的代稱）、cap（現在要的能力）、
	 * title（給人看的名稱）、name（店家改的名稱，沒改是 null）、here（站上還在不在）。
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @param array<string,mixed>|null       $above
	 * @return array<int,array<string,mixed>>
	 */
	private function fresh( array $items, ?array $above ): array {
		$out = [];
		foreach ( $items as $item ) {
			[ $parent ] = explode( '>', $item['template'] . '>', 2 );
			$row        = '' !== $item['template'] && 'item' === $item['type'] ? $this->find( $parent, $item ) : null;
			$cap        = (string) ( $row[1] ?? $item['set']['access_level'] ?? $item['defaults']['access_level'] ?? '' );
			$was        = self::plain( $row[0] ?? $item['defaults']['menu_title'] ?? '' );
			$name       = self::plain( $item['set']['menu_title'] ?? '' );
			$same       = $name === $was && ! isset( $this->renamed['*'] ) && ! isset( $this->renamed[ self::key( $item['file'] ) ] ); // 跟原名一樣，我們這邊也沒改過：不用存。
			$either     = self::EITHER[ $item['file'] ] ?? [ '', '' ];
			$item       = [
				'n'      => ++$this->count,
				'parent' => $parent,
				'slug'   => null !== $row && '' === $parent ? (string) $row[2] : $item['file'],
				'cap'    => $either[0] === $cap && '' !== $cap ? $either[1] : $cap,
				'title'  => '' !== $name ? $name : ( '' !== $was ? $was : $item['file'] ),
				'name'   => '' === $name || $same ? null : $name,
				'here'   => null !== $row,
			] + $item;
			if ( '' !== $item['template'] ) {
				$this->used[ $item['template'] ] = true;
				foreach ( array_keys( array_filter( $item['grant_access'] ) ) as $actor ) {
					$this->who->lend( (string) $actor, $cap );
				}
			}
			if ( '' !== $parent ) {
				$item['spot'] = (float) ( $item['set']['position'] ?? $this->spot_of( $item ) ?? $item['defaults']['position'] ?? 0 );
				foreach ( array_unique( [ $parent, $this->swaps[ $parent ] ?? $parent ] ) as $up ) {
					$this->spots[ self::key( $up ) . '>' . self::key( $item['file'] ) ] = $item['spot'];
				}
			}
			$at                 = count( $this->flat );
			$this->flat[ $at ]  = [ $item, $above ];
			$item['items']      = $this->fresh( $item['items'], $item );
			$this->flat[ $at ]  = [ $item, $above ];
			$out[]              = $item;
		}
		return $out;
	}

	/** 子選單現在排在哪裡；站上沒有是 null。 @param array<string,mixed> $item */
	private function spot_of( array $item ): ?float {
		foreach ( [ $item['parent'], $this->swaps[ $item['parent'] ] ?? '', $item['origin'] ] as $up ) {
			if ( isset( $this->spots[ self::key( $up ) . '>' . self::key( $item['file'] ) ] ) ) {
				return $this->spots[ self::key( $up ) . '>' . self::key( $item['file'] ) ];
			}
		}
		return null;
	}

	/** 站上現在的那一列。 @param array<string,mixed> $item @return array<int,mixed>|null */
	private function find( string $parent, array $item ): ?array {
		$file = self::key( $item['file'] );
		if ( '' === $parent ) {
			return $this->now['top'][ $file ] ?? $this->now['top'][ self::key( $this->swaps[ $item['file'] ] ?? '' ) ] ?? null;
		}
		foreach ( [ $parent, $this->swaps[ $parent ] ?? '', $item['origin'] ] as $up ) {
			if ( isset( $this->now['sub'][ self::key( $up ) ][ $file ] ) ) {
				return $this->now['sub'][ self::key( $up ) ][ $file ];
			}
		}
		return null;
	}

	/**
	 * 主選單照它的順序排好，並補上「設定裡沒有、但要由我們寫一列」的：
	 * 沒有權限的人也會看到的（YS 工具箱，與底下有沒登記的子選單的；它開著時剛好蓋掉）、
	 * 店家設了「新出現的只給能用它的人」或「排在最下面」時的每一個新選單。位置照它的算法：接在原本前一項的後面。
	 *
	 * @param array<string,mixed> $source
	 * @return array<int,array<string,mixed>>
	 */
	private function sequence( array $source ): array {
		$only   = 'match_plugin_access' === $source['settings']['new_items'];
		$bottom = $this->bottom;
		$list   = [];
		$at     = [];
		$lines  = []; // 主選單 => 它後面那條分隔線的位置。
		$before = '';
		foreach ( $this->tops as $top ) {
			$where  = (float) ( $top['set']['position'] ?? $top['defaults']['position'] ?? 0 );
			$list[] = [ $where, $top ];
			if ( 'separator' === $top['type'] && '' !== $before ) {
				$lines[ $before ] = $where;
			}
			$before = 'item' === $top['type'] && '' !== $top['template'] ? '>' . $top['slug'] : '';
			if ( '' !== $before ) {
				$at[ $before ] = $where;
			}
		}
		$last  = [] === $at ? 100.0 : max( $at );
		$prev  = '';
		$split = false;
		$old   = array_flip( $this->swaps );
		foreach ( array_values( $this->list['menu'] ) as $i => $row ) {
			if ( self::is_line( (array) $row ) ) {
				$split = true;
				continue;
			}
			$slug = (string) $row[2];
			$id   = '>' . $slug;
			if ( ! isset( $this->used[ $id ] ) && ! isset( $this->used[ '>' . ( $old[ $slug ] ?? $slug ) ] ) ) {
				if ( $bottom ) {
					$where = ++$last;
				} elseif ( isset( $at[ $prev ] ) ) {
					$where = ( $split && isset( $lines[ $prev ] ) ? $lines[ $prev ] : $at[ $prev ] ) + 0.01;
					if ( ! $split && isset( $lines[ $prev ] ) ) {
						$lines[ $id ] = $lines[ $prev ];
						unset( $lines[ $prev ] );
					}
				} else {
					$where = '' === $prev ? -1.0 : (float) $i;
				}
				$at[ $id ] = $where;
				if ( self::TOOLBOX === $slug || isset( $this->pushed[ $slug ] ) || ( ( $only || $bottom ) && ! in_array( $slug, self::EDITOR_PAGES, true ) ) ) {
					$list[] = [ $where, $this->added( $row, $only ? $this->only_owner( $source, $slug ) : null ) ];
				}
			}
			$prev  = $id;
			$split = false;
		}
		usort( $list, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		return array_column( $list, 1 );
	}

	/**
	 * 一個主選單底下的子選單，照它的先後排，再補上「設定裡沒有、它會插在中間」的：接在原本前一項的後面。我們沒有列的會排到最後，所以要寫一列。
	 * 本來就會排最後的不補；跟上層同一頁的那一項，我們固定放第一個。
	 *
	 * @param array<string,mixed> $top
	 * @return array<int,array<string,mixed>>
	 */
	private function with_new_subs( array $top ): array {
		$list = [];
		$last = 0.0;
		foreach ( $top['items'] as $sub ) {
			$last   = (float) ( $sub['spot'] ?? $sub['set']['position'] ?? $sub['defaults']['position'] ?? $last );
			$list[] = [ $last, $sub ];
		}
		$rows = $this->bottom ? [] : (array) ( $this->list['submenu'][ $top['slug'] ] ?? [] );
		ksort( $rows, SORT_NUMERIC );
		$up    = self::key( $top['slug'] );
		$where = -1.01; // 第一項就沒存過的，它放在最前面。
		foreach ( $rows as $row ) {
			$slug = (string) $row[2];
			$id   = $up . '>' . self::key( $slug );
			if ( ! $this->in_tree( $top['slug'], $slug ) ) {
				$this->spots[ $id ] = $where + 0.01;
				if ( self::key( $slug ) !== $up && ! in_array( $slug, self::EDITOR_PAGES, true ) ) {
					$list[] = [ $where + 0.01, $this->added( $row, null, $top['slug'] ) ];
				}
			}
			$where = $this->spots[ $id ];
		}
		usort( $list, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		while ( [] !== $list && ! empty( end( $list )[1]['added'] ) ) {
			array_pop( $list );
		}
		return array_column( $list, 1 );
	}

	/** 站上有、設定樹沒有的選單，做成跟設定樹一樣的一項。 @param array<int,mixed> $row @param array<string,mixed>|null $rule @return array<string,mixed> */
	private function added( array $row, ?array $rule, string $parent = '' ): array {
		$slug = (string) $row[2];
		return [
			'n' => ++$this->count, 'parent' => $parent, 'slug' => $slug, 'cap' => (string) $row[1], 'title' => self::plain( $row[0] ), 'name' => null, 'here' => true, 'added' => true, 'more' => $rule,
			'type' => 'item', 'template' => $parent . '>' . $slug, 'special' => '', 'origin' => '', 'file' => $slug, 'set' => [], 'defaults' => [], 'grant_access' => [],
			'hidden' => false, 'hidden_from_actor' => [], 'extra_capability' => '', 'restrict' => false, 'items' => [],
		];
	}

	/** 「新出現的只給能用它的人」的規則；個人資料與我們自己的頁除外。 @param array<string,mixed> $source @return array<string,mixed>|null */
	private function only_owner( array $source, string $slug ): ?array {
		if ( 'profile.php' === $slug || YSMenuRouter::is_own_page( self::key( $slug ) ) ) {
			return null;
		}
		$limits = $source['limits'];
		if ( 'specific_user' === $limits['mode'] ) {
			return YSMenuEditorAccess::rule( [], [ $limits['user_id'] ], [], [], 'deny', 'block' );
		}
		return $this->who->only_with( YSMenuEditorSettings::owner_cap( $limits ) );
	}

	// ───────── 主流程

	/** @param array<string,mixed> $source */
	private function run( array $source ): void {
		foreach ( $this->sequence( $source ) as $top ) {
			if ( 'separator' === $top['type'] ) {
				$this->said( 'lost_line', '', 'separator' );
			} elseif ( 'heading' === $top['type'] || 'unclickable' === $top['special'] ) {
				$this->heading( $top );
			} elseif ( ! in_array( $top['file'], self::EDITOR_PAGES, true ) ) {
				$this->top( $top );
			}
		}
		$this->shop_line();
		$this->gates();
		if ( 'match_plugin_access' === $source['settings']['new_items'] ) {
			$this->new_pages( $source );
		}
		$this->settle_pages();
		$this->new_forms();
		$this->settle_pages();
		$this->dead_links();
		$this->settle_pages();
	}

	/** WooCommerce 在自己上面放的分隔線：它的設定裡沒有那一條時側欄不顯示，停用後會出現。 */
	private function shop_line(): void {
		$rows = array_column( $this->list['menu'], null, 2 );
		$kept = array_filter( $this->tops, static fn( array $top ): bool => 'separator' === $top['type'] && str_contains( (string) ( $top['set']['css_class'] ?? $top['defaults']['css_class'] ?? '' ), ' woocommerce' ) );
		if ( [] === $kept && isset( $rows['separator-woocommerce'], $rows['woocommerce'] ) ) {
			$name = array_column( $this->native, 'title_override', 'slug' )['woocommerce'] ?? null;
			$this->say( 'look_line', $name ?? self::plain( $rows['woocommerce'][0] ) );
		}
	}

	/** 分組標題。 @param array<string,mixed> $top */
	private function heading( array $top ): void {
		$from = 'heading:' . $top['title'];
		$this->left_behind( $top, [] );
		if ( $top['hidden'] ) {
			$this->trace[] = [ 'from' => $from, 'to' => '', 'set' => [], 'why' => 'hidden' ];
			return;
		}
		$title = self::plain( $top['set']['menu_title'] ?? $top['defaults']['menu_title'] ?? '' );
		if ( '' === $title ) {
			$this->said( 'lost_line', '', $from );
			return;
		}
		if ( [] !== $top['grant_access'] || in_array( true, $top['hidden_from_actor'], true ) || ! in_array( $top['extra_capability'], [ '', 'read' ], true ) ) {
			$this->say( 'look_heading', $title ); // 我們的標題底下沒有選單時自動不見，不能另外設給誰看。
		}
		$this->native[] = [ 'separator' => true, 'title' => $title, 'order' => $this->order += 10 ];
		$this->say( 'moved_heading', $title );
		$this->trace[] = [ 'from' => $from, 'to' => 'wp_native:separator', 'set' => [ 'title', 'order' ], 'why' => '' ];
	}

	/** 一個主選單與底下的子選單。 @param array<string,mixed> $top */
	private function top( array $top ): void {
		$restrict = $top['restrict'] && [] !== $top['items'];
		$own      = [ $restrict ? $this->who->strict( $top ) : $this->who->block( $top ), $this->who->hide( $top ) ];
		$row      = self::native_row( $top );
		if ( ! $this->place( $top, $row, $own, $restrict ) ) {
			$this->left_behind( $top, [] );
			return;
		}
		$row['order'] = $this->order += 10;
		if ( 'users.php' === $top['file'] && null !== $own[1] ) {
			$this->profile( $own[1] );
		}
		$this->look_of( $top, $row, true );
		$this->native[] = $row;
		if ( empty( $top['added'] ) ) {
			$this->say( 'moved_order', '' );
			$this->note( $top, 'wp_native:' . $row['slug'], $row, $own );
		}
		if ( [] !== $top['items'] ) {
			$this->children( $row['slug'] === $top['slug'] ? [ 'items' => $this->with_new_subs( $top ) ] + $top : $top, $row['slug'], $own );
		}
	}

	/**
	 * 主選單這一列在我們這邊怎麼放。放不了回 false。
	 *
	 * @param array<string,mixed>                 $top
	 * @param array<string,mixed>                 $row
	 * @param array<int,array<string,mixed>|null> $own [ 擋網址, 藏側欄 ]
	 */
	private function place( array $top, array &$row, array &$own, bool $restrict ): bool {
		if ( 'embedded' === $top['special'] ) {
			$this->said( 'lost_page', $top['title'], $top['template'] );
			return false;
		}
		if ( '' === $top['template'] ) {
			return $this->place_link( $top, $row, $own );
		}
		if ( '' === $top['parent'] ) {
			$this->attach( $row, $own, $top['slug'], $top, $restrict );
			$this->attach( $row, [ $top['more'] ?? null, $this->toolbox( $top ) ?? $this->only_able( $top ) ], $top['slug'], $top );
			return true;
		}
		// 子選單拿到主選單：原本那一項還在就是複製，不在就是移動。外部網址不能移，只能複製。
		$slug     = $top['file'];
		$external = YSMenuRouter::is_external_url( $slug );
		if ( $this->is_old_orders( $top ) ) {
			$this->said( 'lost_orders', $top['title'], $top['template'] );
			if ( null !== $own[0] ) {
				$this->also( $slug, $own[0], $top['title'] );
			}
			return false;
		}
		$kept     = [] !== array_filter( $this->flat, static fn( array $pair ): bool => null !== $pair[1] && $pair[0]['template'] === $top['template'] );
		if ( $kept || $external ) {
			$row['slug'] = YSMenuRouter::copy_menu_key( $slug, $top['parent'] );
			if ( '' === $row['slug'] ) {
				$this->said( 'row_dropped', $top['title'], $top['template'] );
				return false;
			}
			$this->copies[] = [ 'slug' => $slug, 'parent_slug' => $top['parent'] ];
			$this->say( 'moved_copy', $top['title'] );
			if ( null !== $own[0] && ( $kept || ! $external ) ) { // 複製項自己的列不擋網址，擋的要掛到原本那一項：同一個網址有一項被擋，它兩項都拿掉。
				$this->also( $slug, $own[0], $top['title'] );
			}
			if ( $external && ! $kept && [] !== array_filter( $own ) ) { // 外部連結的原項還留在原本的上層，兩種規則都要掛。
				$left = self::sub_row( $top, $top['parent'] );
				$this->attach( $left, $own, $slug, $top );
				$this->subs[] = $left;
			}
			$this->attach( $row, array_merge( $own, $this->same_page( $slug, $top, true ) ), $slug, $top );
		} else {
			$row['slug']  = YSMenuRouter::promoted_menu_url( $slug, $top['parent'] );
			$this->subs[] = [ 'promote_to_top' => true, 'title_override' => $row['title_override'] ] + self::sub_row( $top, $top['parent'] );
			$this->say( 'moved_parent', $top['title'] );
			$this->attach( $row, $own, $slug, $top );
		}
		self::default_icon( $top, $row );
		return true;
	}

	/** 店家沒設圖示時，我們會沿用原本上層的（連結是鏈結），它用齒輪，所以明寫。 @param array<string,mixed> $top @param array<string,mixed> $row */
	private static function default_icon( array $top, array &$row ): void {
		if ( empty( $top['set']['icon_url'] ) ) {
			$icon        = YSMenuRouter::sanitize_menu_icon( (string) ( $top['defaults']['icon_url'] ?? '' ) );
			$row['icon'] = '' !== $icon ? $icon : 'dashicons-admin-generic';
		}
	}

	/**
	 * 自訂連結。我們的連結不看能力，所以換成「只有這些人」；有另外設定的，連到的那一頁也要一起擋。
	 *
	 * @param array<string,mixed>                 $top
	 * @param array<string,mixed>                 $row
	 * @param array<int,array<string,mixed>|null> $own
	 */
	private function place_link( array $top, array &$row, array &$own ): bool {
		$url = YSMenuRouter::sanitize_custom_url( $top['file'] );
		if ( '' === $url ) {
			$this->said( 'lost_link', $top['title'], 'custom:' . $top['file'] );
			$this->guard_link( $top, [] );
			return false;
		}
		$rule = $this->who->strict( $top, 'menu_only' );
		if ( [] === array_diff( $this->who->known_roles(), $rule['allow']['roles'] ) && [] === $rule['deny']['roles'] && [] === $rule['deny']['users'] ) {
			$rule = null; // 每個人都看得到。
		}
		$this->guard_link( $top, [] );
		$own                   = [ $rule, $own[1] ];
		$row['slug']           = YSMenuRouter::custom_menu_key( $url );
		$row['title_override'] = null;
		$this->links[]         = [ 'url' => $url, 'title' => $top['title'] ];
		self::default_icon( $top, $row );
		$this->say( isset( $this->now['top'][ self::key( $url ) ] ) ? 'lost_twin' : 'moved_link', $top['title'] ); // 主選單已經有同一個網址時，我們的側欄不會再放一個。
		$this->attach( $row, array_merge( $own, $this->same_page( $url, $top, false ) ), $url, $top );
		return true;
	}

	/** 連結自己設過誰可以的：它連到的那一頁也照樣擋。 @param array<string,mixed> $item @param array<int,array<string,mixed>> $more */
	private function guard_link( array $item, array $more ): void {
		if ( [] === $item['grant_access'] && '' === $item['extra_capability'] ) {
			return;
		}
		$at = self::guard( $item['file'] );
		foreach ( '' === $at['page'] ? [] : array_merge( [ $this->who->strict( $item ) ], $more ) as $rule ) {
			$rule = $this->cover( $rule, $item['file'], $item );
			if ( 'block' === $rule['scope'] && [] === $at['rest'] ) {
				$this->also( $at['page'], $rule, $item['title'] );
			}
			foreach ( $this->flat as [ $twin, $up ] ) { // 選單上指到同一個網址的，它也一起拿掉。
				if ( '' !== $twin['template'] && self::is_page( $twin ) && self::same( self::guard( $twin['file'] ), $at ) ) {
					$this->also( $twin['file'], $rule, $item['title'] );
				}
			}
		}
	}

	/**
	 * 一個上層底下的子選單。
	 *
	 * @param array<string,mixed>                 $top
	 * @param string|null                         $at     上層那一列的代稱；null＝上層沒有地方放，底下留在原本的上層。
	 * @param array<int,array<string,mixed>|null> $rules  上層的規則：第一條是擋網址的，後面都是藏側欄的（含再上面幾層的）。
	 */
	private function children( array $top, ?string $at, array $rules ): void {
		$place    = 0;
		$restrict = $top['restrict'];
		$hides    = array_slice( $rules, 1 );
		$above    = array_merge( $hides, $restrict ? [ $rules[0] ] : [] );
		foreach ( $top['items'] as $sub ) {
			if ( 'item' !== $sub['type'] || 'unclickable' === $sub['special'] ) {
				$this->left_behind( $sub, $above );
				$this->subhead( $sub, $at, $top['slug'], $place );
				continue;
			}
			if ( in_array( $sub['file'], self::EDITOR_PAGES, true ) ) {
				continue;
			}
			if ( ! empty( $sub['added'] ) ) { // 設定裡沒有的：只佔位置。
				$this->subs[] = [ 'order' => $place += 10 ] + self::sub_row( $sub, $top['slug'] );
				continue;
			}
			if ( '' === $sub['template'] || 'embedded' === $sub['special'] ) {
				$this->said( 'embedded' === $sub['special'] ? 'lost_page' : 'lost_link', $sub['title'], '' === $sub['template'] ? 'custom:' . $sub['file'] : $sub['template'] );
				$this->guard_link( $sub, array_filter( $restrict ? [ $rules[0] ] : [] ) );
				$this->left_behind( $sub, $above );
				continue;
			}
			$place += 10;
			$own    = [ $this->who->block( $sub ), $this->who->hide( $sub, '' !== $sub['parent'] && [] === $sub['items'] ) ];
			$row    = self::sub_row( $sub, '' === $sub['parent'] ? null : $sub['parent'] );
			$more   = [];
			if ( null === $at ) {
				$more = $hides;
				if ( 0 === strpos( $sub['file'], 'post-new.php?' ) && [] !== array_filter( $hides ) ) {
					// 上面那一層對他藏起來時，它找不到「新增」這一項，改用列表頁的規則判斷。
					foreach ( $this->flat as [ $item ] ) {
						if ( self::is_page( $item ) && $item['file'] === 'edit.php' . substr( $sub['file'], 12 ) ) {
							$more[] = $this->who->block( $item );
						}
					}
				}
			} else {
				$row['order'] = $place;
				$moved        = '' === $sub['parent'] || ! $this->same_parent( $sub, $top );
				if ( $moved && $this->is_old_orders( $sub ) ) {
					$this->said( 'lost_orders', $sub['title'], $sub['template'] );
					$moved = false;
					$more  = $hides;
				}
				if ( '' === $sub['parent'] ) {
					$row  = [ 'level' => 'top', 'parent_slug' => null ] + $row;
					$more = [ $this->toolbox( $sub ) ?? $this->only_able( $sub ) ];
				}
				if ( $moved ) {
					$more = array_merge( $more, $hides ); // 上層藏起來的人，它底下整組不見；我們會讓這一項留在原本的上層。
					if ( $at !== $top['slug'] ) {
						$this->say( 'lost_deep', $sub['title'] ); // 自訂連結或複製項底下，我們放不了。
					} else {
						$row['display_parent'] = $top['slug'];
						$this->say( 'moved_parent', $sub['title'] );
						$this->say( 'look_last', $sub['title'] );
					}
				}
			}
			if ( $restrict ) {
				$more[] = $rules[0]; // 子選單有自己的規則時，我們不看上層的串聯，所以每一項都明寫。
			}
			$all = array_merge( $own, $more );
			if ( $at === $top['slug'] && self::key( $sub['file'] ) === self::key( $top['slug'] ) ) {
				$all = $this->drop_twins( $all, $rules, $sub );
			}
			$this->attach( $row, $all, $sub['file'], $sub );
			$this->look_of( $sub, $row, false );
			$this->subs[] = $row;
			$this->note( $sub, 'ys_cart:' . $row['slug'], $row, $own );
			$this->left_behind( $sub, $above );
		}
	}

	/** 子選單裡的分隔線或標題。 @param array<string,mixed> $sub */
	private function subhead( array $sub, ?string $at, string $parent, int &$place ): void {
		$title = self::plain( $sub['set']['menu_title'] ?? $sub['defaults']['menu_title'] ?? '' );
		$from  = '' === $title ? 'separator' : 'heading:' . $title;
		if ( '' === $title ) {
			$this->said( 'lost_line', '', $from );
			return;
		}
		if ( $at !== $parent || $sub['hidden'] ) {
			$this->said( 'lost_deep', $title, $from );
			return;
		}
		$this->subs[] = [ 'separator' => true, 'title' => $title, 'order' => $place += 10, 'subhead' => true, 'parent_slug' => $parent ];
		$this->say( 'moved_heading', $title );
		$this->trace[] = [ 'from' => $from, 'to' => 'ys_cart:separator', 'set' => [ 'title', 'order' ], 'why' => '' ];
	}

	/**
	 * 主選單與第一個子選單是同一頁：同一條規則只留主選單那一列。它只藏第一個子選單的，我們同一頁共用規則，照搬會整組不見，
	 * 所以留著那個字（點主選單本來就到同一頁）。擋網址的一定要搬。
	 *
	 * @param array<int,array<string,mixed>|null> $all
	 * @param array<int,array<string,mixed>|null> $above
	 * @param array<string,mixed>                 $sub
	 * @return array<int,array<string,mixed>>
	 */
	private function drop_twins( array $all, array $above, array $sub ): array {
		$has = array_map( [ YSMenuRouter::class, 'access_rule_key' ], array_filter( $above ) );
		$all = array_filter( $all, static fn( ?array $rule ): bool => null !== $rule && ! in_array( YSMenuRouter::access_rule_key( $rule ), $has, true ) );
		$out = array_filter( $all, static fn( array $rule ): bool => 'menu_only' !== $rule['scope'] );
		if ( count( $out ) !== count( $all ) ) {
			$this->say( 'look_same_page', $sub['title'] );
		}
		return $out;
	}

	/**
	 * 我們沒有地方放的（第三層、標題底下、放不了的主選單底下）：留在原本的上層，但「誰看不到、誰進不去」照樣要搬，
	 * 只丟掉的話，藏起來的頁會重新出現。
	 *
	 * @param array<string,mixed>                 $holder
	 * @param array<int,array<string,mixed>|null> $above 再上面幾層的規則：上面藏了，底下整組不見。
	 */
	private function left_behind( array $holder, array $above ): void {
		if ( [] === $holder['items'] ) {
			return;
		}
		foreach ( $holder['items'] as $item ) {
			if ( 'item' === $item['type'] ) {
				$this->say( 'lost_deep', $item['title'] );
			}
		}
		$this->children( $holder, null, array_merge( [ $holder['restrict'] ? $this->who->strict( $holder ) : null, $this->who->hide( $holder ) ], $above ) );
	}

	/**
	 * 它藏了「帳號」又借 list_users 給別人：停用後那些人沒有這個能力，WordPress 會改顯示「個人資料」主選單，要一起藏。
	 *
	 * @param array<string,mixed> $hide
	 */
	private function profile( array $hide ): void {
		$roles = [];
		$ids   = [];
		foreach ( $this->flat as [ $item ] ) { // 任何一項「可以」都會把那一項要的能力借出去，不只主選單自己。
			if ( 'list_users' === $item['cap'] ) {
				$rule  = $this->who->strict( [ 'extra_capability' => '' ] + $item );
				$roles = array_merge( $roles, array_filter( $rule['allow']['roles'], fn( string $role ): bool => true !== $this->who->role_can( $role, 'list_users' ) ) );
				$ids   = array_merge( $ids, array_diff( $rule['allow']['users'], $this->who->people_with( 'list_users' ) ) );
			}
		}
		$roles = array_filter( array_unique( $roles ), static fn( string $role ): bool => in_array( $role, $hide['deny']['roles'], true ) || ( 'deny' === $hide['others'] && ! in_array( $role, $hide['allow']['roles'], true ) ) );
		$ids   = array_diff( array_unique( $ids ), $hide['allow']['users'] );
		if ( [] !== $roles || [] !== $ids ) {
			$this->also( 'profile.php', YSMenuEditorAccess::rule( [], [], $roles, $ids, 'inherit', 'menu_only' ), 'profile.php' );
		}
	}

	/** YS 工具箱只給本來就有那個能力的人看到（見 sequence()）。元件自己修好後，這一條不會改變任何人看到的。 @param array<string,mixed> $item @return array<string,mixed>|null */
	private function toolbox( array $item ): ?array {
		return self::TOOLBOX === $item['slug'] ? $this->who->strict( $item, 'menu_only' ) : null;
	}

	/**
	 * 別的外掛把子選單直接寫進 $submenu 時，WordPress 會把主選單留給每一個人；它開著時照能力拿掉了。
	 * 補一條：開得了這一組任何一項的人才看得到。只藏側欄，網址照 WordPress 原本的。
	 *
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>|null
	 */
	private function only_able( array $item ): ?array {
		if ( ! isset( $this->pushed[ $item['slug'] ] ) ) {
			return null;
		}
		$who = [ $this->who->strict( $item )['allow'] ];
		foreach ( array_filter( $item['items'], [ self::class, 'is_page' ] ) as $sub ) {
			$who[] = $this->who->strict( $sub )['allow'];
		}
		foreach ( (array) ( $this->list['submenu'][ $item['slug'] ] ?? [] ) as $row ) {
			$who[] = $this->who->only_with( (string) $row[1] )['allow'];
		}
		$roles = array_unique( array_merge( ...array_column( $who, 'roles' ) ) );
		if ( [] === array_diff( $this->who->known_roles(), $roles ) ) {
			return null;
		}
		$this->say( 'look_role_list', $item['title'] );
		return YSMenuEditorAccess::rule( array_intersect( $this->who->known_roles(), $roles ), array_unique( array_merge( ...array_column( $who, 'users' ) ) ), [], [], 'deny', 'menu_only' );
	}

	// ───────── 規則掛在哪裡

	/**
	 * 把規則掛到列上。
	 *
	 * @param array<string,mixed>                 $row
	 * @param array<int,array<string,mixed>|null> $rules
	 * @param array<string,mixed>                 $item
	 * @param bool                                $cascade 第一條要不要一起管底下的子選單。
	 */
	private function attach( array &$row, array $rules, string $slug, array $item, bool $cascade = false ): void {
		foreach ( array_values( $rules ) as $i => $rule ) {
			if ( null !== $rule ) {
				$rule = 'block' === $rule['scope'] ? $this->cover( $rule, $slug, $item ) : $rule;
				self::put( $row, $rule, $cascade && 0 === $i && 'block' === $rule['scope'] );
			}
		}
	}

	/** 列上加一條規則，相同的不重複加。 @param array<string,mixed> $row @param array<string,mixed> $rule */
	private static function put( array &$row, array $rule, bool $cascade = false, bool $match = false, bool $core = false ): void {
		$key = YSMenuRouter::access_rule_key( $rule, false, $match );
		if ( ! isset( $row['_rules'][ $key ] ) ) {
			$row['_rules'][ $key ] = [ 'access' => $rule, 'cascade' => $cascade, 'url_match' => $match, 'core' => $core ];
		} elseif ( ! $core ) {
			$row['_rules'][ $key ]['core'] = false;
		}
	}

	/** 另外掛在某一頁上的規則。$core：不是它的規則，是 WordPress 自己本來會擋的。 @param array<string,mixed> $rule */
	private function also( string $page, array $rule, string $name, bool $match = false, bool $core = false ): void {
		$this->pages[ self::key( $page ) ][] = [ 'access' => $rule, 'url_match' => $match, 'name' => $name, 'core' => $core ];
	}

	/**
	 * 擋網址的規則：我們擋網址看的是頁面，跟列的代稱不一樣時要另外補一條；補不了的不能搬。
	 *
	 * @param array<string,mixed> $rule
	 * @param array<string,mixed> $item
	 * @return array<string,mixed> 這一列要掛的規則。
	 */
	private function cover( array $rule, string $slug, array $item ): array {
		$at = self::guard( $slug );
		if ( '' === $at['page'] ) {
			return $rule; // 站外網址，本來就不擋。
		}
		if ( '' !== $at['hash'] ) {
			$whole = $this->hit( [ 'hash' => '' ] + $at );
			foreach ( $this->flat as [ $twin ] ) {
				if ( self::is_page( $twin ) && self::same( self::guard( $twin['file'] ), $at, true ) ) { // 還有不帶 # 的同一頁：伺服器看不到 # 後面，只能藏選單。
					if ( null !== $whole && $whole['file'] === $slug ) { // 它開那一頁時剛好用這一項判斷：整頁都擋。
						$this->also( $at['page'], $rule, $item['title'] );
					}
					return array_replace( $rule, [ 'scope' => 'menu_only' ] );
				}
			}
		}
		if ( [] === $at['rest'] ) {
			if ( $at['page'] !== self::key( $slug ) ) {
				$this->also( $at['page'], $rule, $item['title'] );
			}
			return $rule;
		}
		if ( $at['plugin'] && null !== YSMenuRouter::subset_rule_parts( $at['url'] ) ) {
			$this->also( $at['url'], $rule, $item['title'], true );
			return $rule;
		}
		$this->say( 'param_url', $item['title'] );
		return $rule;
	}

	/**
	 * 直接開這一頁時，它用哪一項判斷：同一頁有子選單就用子選單，否則主選單（連第三層一起找，# 後面不算）。
	 *
	 * @param array{page:string,rest:array<string,mixed>} $at
	 * @return array<string,mixed>|null
	 */
	private function hit( array $at ): ?array {
		if ( null === $this->by_file ) {
			$this->by_file = [];
			foreach ( $this->flat as [ $item, $up ] ) {
				if ( self::is_page( $item ) && ( null !== $up || ! isset( $this->by_file[ $item['file'] ] ) ) ) {
					$this->by_file[ $item['file'] ] = [ $item, null !== $up ];
				}
			}
		}
		$best = null;
		foreach ( $this->by_file as $file => [ $item, $is_sub ] ) {
			if ( ( null === $best || ( $is_sub && ! $best[1] ) ) && self::same( self::guard( (string) $file ), $at ) ) {
				$best = [ $item, $is_sub ];
			}
		}
		return $best[0] ?? null;
	}

	/**
	 * 自訂連結、複製項：它同一個網址只要有一項被擋，指到那裡的每一項都不見；我們這兩種列只看自己的規則，所以把同一頁
	 * 其他項目的規則也加上去。複製項的來源不用加：來源被拿掉時我們就不顯示複製項。
	 *
	 * @param array<string,mixed> $own
	 * @return array<int,array<string,mixed>|null>
	 */
	private function same_page( string $slug, array $own, bool $copy ): array {
		$at  = self::guard( $slug );
		$out = [];
		foreach ( '' === $at['page'] ? [] : $this->flat as [ $item, $up ] ) {
			if ( $item['n'] === $own['n'] || ! self::is_page( $item ) || ! self::same( self::guard( $item['file'] ), $at ) ) {
				continue;
			}
			if ( $copy ) {
				$rule  = $item['template'] === $own['template'] ? null : $this->who->block( $item );
				$out[] = null === $rule ? null : array_replace( $rule, [ 'scope' => 'menu_only' ] );
				continue;
			}
			$out[] = $this->who->strict( $item, 'menu_only' ); // 含本來就沒有那一頁能力的人：它也不顯示連結。
			if ( null !== $up && $up['restrict'] ) {
				$out[] = $this->who->strict( $up, 'menu_only' );
			}
		}
		return $out;
	}

	/**
	 * WordPress 自己會擋、但我們一藏選單就不擋了的頁，與它用「同一頁的另一項」判斷的頁：明寫成擋網址。
	 *
	 * 一、同一頁有兩個項目、能力不同：它只看其中一個，WordPress 看另一個。站上真的有「有這一項、沒有另一項」的角色才補，
	 *     不然那一頁是主選單時，整組會對沒有能力的人不見。
	 * 二、文章列表、新增、分類頁，選單要的能力比那一頁自己查的嚴，見 loose_pages()。
	 * 三、核心的子選單要的能力跟上層不同：WordPress 開那一頁時會看上層的能力。我們把那一組的列拿掉後它找不到上層，就變成放行。
	 *     要放在最後算：前兩段補的規則也會讓列不見。
	 */
	private function gates(): void {
		[ $tops, $subs ] = $this->groups();
		foreach ( $this->flat as [ $item ] ) {
			if ( '' === $item['template'] || ! self::is_page( $item ) ) {
				continue;
			}
			$file = $item['file'];
			if ( '' === $item['parent'] && isset( $subs[ $file ][ self::key( $file ) ] ) ) {
				continue; // 有同名的子選單時，WordPress 看的是子選單的能力。
			}
			$at  = self::guard( $file );
			$hit = '' === $at['page'] || [] !== $at['rest'] || '' !== $at['hash'] ? null : $this->hit( $at );
			if ( null === $hit || $hit['n'] === $item['n'] || '' === $hit['template'] || $hit['cap'] === $item['cap'] || [] === $this->lacking( $item['cap'], $hit['cap'] ) ) {
				continue;
			}
			$this->also( $at['page'], $this->who->strict( $hit ), $item['title'] );
			$this->say( 'look_role_list', $item['title'] );
		}
		$this->loose_pages( $tops, $subs );

		$ruled = array_fill_keys( array_map( 'strval', array_keys( $this->pages ) ), true );
		foreach ( array_merge( $this->subs, $this->native ) as $row ) {
			if ( isset( $row['slug'] ) && ( ! empty( $row['_rules'] ) || isset( $row['display_parent'] ) ) ) {
				$ruled[ self::key( $row['slug'] ) ] = true;
			}
		}
		$places = [];
		foreach ( array_intersect_key( $subs, $tops ) as $parent => $rows ) { // 同一個網址掛在好幾個上層底下時，WordPress 認登記順序第一個。
			foreach ( $rows as $key => $row ) {
				$places[ $key ][] = [ (string) $parent, $row ];
			}
		}
		foreach ( $places as $file => $spots ) {
			if ( 1 === preg_match( '/^[\w\-]+\.php(\?post_type=[^&]+)?$/', (string) $file ) ) {
				$this->parent_gate( (string) $file, $spots, $tops, $subs, $ruled );
			}
		}
	}

	/**
	 * gates() 的第二段。外掛把文章列表掛成只有管理員看得到的主選單，但那一頁自己只查能不能寫文章：它照選單的能力擋，
	 * WordPress 照那一頁自己的放行。站上真的有過得了那一頁、過不了選單的人才補。
	 * 子選單不同：WordPress 不替沒有能力的人登記，它看不到那一項，本來就沒擋；只有跟它借到能力的人要擋（直接寫進 $submenu 的照主選單）。
	 *
	 * @param array<string,array{slug:string,cap:string,title:string}>               $tops
	 * @param array<string,array<string,array{slug:string,cap:string,title:string}>> $subs
	 */
	private function loose_pages( array $tops, array $subs ): void {
		$done = [];
		$all  = static fn( array $groups ): array => array_merge( [], ...array_map( 'array_values', array_values( $groups ) ) );
		$open = array_merge( array_values( $tops ), $all( array_intersect_key( $subs, $this->pushed ) ) ); // 沒有能力的人它也看得到的。
		foreach ( array_merge( $open, $all( $subs ) ) as $i => $row ) {
			$at  = self::guard( $row['slug'] );
			$own = '' === $at['page'] || [] !== $at['rest'] || isset( $done[ $at['page'] ] ) ? [] : YSTakeoverMenu::own_caps( $at['url'] );
			if ( [] === $own ) {
				continue;
			}
			$done[ $at['page'] ] = true;
			$hit                 = $this->hit( $at );
			if ( null === $hit || ! $hit['here'] ) { // 它還沒存過的選單，照選單上寫的能力。
				$hit = [ 'template' => '>' . $row['slug'], 'cap' => $row['cap'], 'grant_access' => [], 'extra_capability' => '' ] + ( $hit ?? [] );
			}
			if ( '' === $hit['template'] ) {
				continue;
			}
			if ( $i >= count( $open ) ) {
				$rule = $this->who->lent_only( $hit, $own );
				if ( null !== $rule ) {
					$this->also( $at['page'], $rule, $row['title'] );
				}
			} elseif ( $this->who->slips( $hit, $own ) ) {
				$this->also( $at['page'], $this->who->strict( $hit ), $row['title'] );
				$this->say( 'look_role_list', $row['title'] );
			}
		}
	}

	/** 選單上沒有「新增」的文章類型，它開新增頁時照列表那一項判斷：列表擋網址的規則也掛到新增頁。 */
	private function new_forms(): void {
		$listed = $this->now['top'] + array_merge( [], ...array_values( $this->now['sub'] ) );
		foreach ( array_merge( $this->native, $this->subs ) as $row ) {
			if ( 1 !== preg_match( '/^edit\.php(\?post_type=[^&]+)?$/', self::key( $row['slug'] ?? '' ), $type ) ) {
				continue;
			}
			$form = 'post-new.php' . ( $type[1] ?? '' );
			if ( isset( $listed[ $form ] ) || in_array( 'do_not_allow', YSTakeoverMenu::own_caps( $form ), true ) ) {
				continue;
			}
			foreach ( $row['_rules'] as $rule ) {
				if ( 'block' === $rule['access']['scope'] && ! $rule['url_match'] && ! $rule['core'] ) {
					$this->also( $form, $rule['access'], $row['_name'] );
				}
			}
		}
	}

	/**
	 * 同一頁帶著參數的另一項（例如設定頁的某個分頁另外掛成主選單）：它分開判斷，我們擋一頁是連分頁一起擋。
	 * 進不去的人側欄也不要留著那一項，不然點了打不開。
	 */
	private function dead_links(): void {
		$tabs = [];
		foreach ( array_merge( [ $this->now['top'] ], $this->now['sub'] ) as $rows ) {
			foreach ( $rows as $row ) {
				$at = self::guard( (string) $row[2] );
				if ( '' !== $at['page'] && [] !== $at['rest'] ) {
					$tabs[ self::key( $at['page'] ) ][ (string) $row[2] ] = self::plain( $row[0] );
				}
			}
		}
		foreach ( array_merge( $this->native, $this->subs ) as $row ) {
			foreach ( $tabs[ self::key( $row['slug'] ?? '' ) ] ?? [] as $slug => $title ) {
				foreach ( $row['_rules'] as $rule ) {
					if ( 'block' === $rule['access']['scope'] && ! $rule['url_match'] ) {
						$this->also( (string) $slug, array_replace( $rule['access'], [ 'scope' => 'menu_only' ] ), $title );
					}
				}
			}
		}
	}

	/**
	 * gates() 的第三段，一頁。
	 *
	 * @param array<int,array{0:string,1:array{slug:string,cap:string,title:string}}> $spots 掛在哪些上層底下。
	 * @param array<string,array{slug:string,cap:string,title:string}>               $tops
	 * @param array<string,array<string,array{slug:string,cap:string,title:string}>> $subs
	 * @param array<string,true>                                                     $ruled 我們會動到的列。
	 */
	private function parent_gate( string $file, array $spots, array $tops, array $subs, array $ruled ): void {
		$touched = false;
		$differs = null;
		foreach ( $spots as [ $parent, $row ] ) {
			if ( $file === self::key( $parent ) || $this->is_plugin_page( $row['slug'] ) ) {
				return;
			}
			$touched   = $touched || isset( $ruled[ self::key( $parent ) ] ) || [] !== array_intersect_key( $subs[ $parent ], $ruled );
			$differs ??= $row['cap'] !== $tops[ $parent ]['cap'] ? [ $parent, $row ] : null;
		}
		if ( ! $touched || null === $differs ) {
			return;
		}
		$typed = false !== strpos( $file, '?' );
		$able  = [];
		$shut  = false;
		foreach ( $this->who->known_roles() as $role ) {
			foreach ( $spots as [ $parent, $row ] ) {
				if ( false === $this->who->role_can( $role, $row['cap'] ) ) {
					continue;
				}
				$closed = true !== $this->who->role_can( $role, $tops[ $parent ]['cap'] );
				if ( $closed && ! $typed ) { // 沒帶文章類型的核心頁：這個角色在這一組只剩這一項時，WordPress 才會去看上層的能力。
					foreach ( $subs[ $parent ] as $key => $other ) {
						$closed = $closed && ( (string) $key === $file || false === $this->who->role_can( $role, $other['cap'] ) );
					}
				}
				if ( $closed ) {
					$shut = true;
				} else {
					$able[] = $role;
				}
				break;
			}
		}
		if ( ! $typed && ! $shut ) {
			return; // 有這種角色才補，不然之後新增的角色全都進不去。
		}
		$this->also( $file, YSMenuEditorAccess::rule( $able, $this->who->both( $able, $differs[1]['cap'], $tops[ $differs[0] ]['cap'] ), [], [], 'deny', 'block' ), $differs[1]['title'], false, true );
		$this->say( 'look_role_list', $differs[1]['title'] );
	}

	/** 站上現在的選單，換回 WordPress 登記時的上層代稱。 @return array{0:array<string,array>,1:array<string,array<string,array>>} */
	private function groups(): array {
		$old  = array_flip( $this->swaps );
		$tops = [];
		$subs = [];
		$line = static fn( string $slug, string $cap, $title ): array => [ 'slug' => $slug, 'cap' => ( self::EITHER[ $slug ][0] ?? null ) === $cap ? self::EITHER[ $slug ][1] : $cap, 'title' => self::plain( $title ) ];
		foreach ( $this->now['top'] as $row ) {
			$slug          = (string) ( $old[ $row[2] ] ?? $row[2] );
			$tops[ $slug ] = $line( $slug, (string) $row[1], $row[0] );
		}
		if ( isset( $tops['users.php'] ) ) {
			$tops['users.php']['cap'] = 'read'; // 不能列出使用者的人，這一組是「個人資料」，WordPress 只看讀取。
		}
		foreach ( $this->list['submenu'] as $parent => $rows ) {
			$parent = (string) ( $old[ $parent ] ?? $parent );
			foreach ( (array) $rows as $row ) {
				$subs[ $parent ][ self::key( (string) $row[2] ) ] ??= $line( (string) $row[2], (string) $row[1], $row[0] );
			}
		}
		foreach ( $this->flat as [ $item ] ) { // 擷取的人沒有權限、先被拿掉的，能力照設定樹存的。
			if ( in_array( $item['file'], (array) ( $this->dropped[ $item['parent'] ] ?? [] ), true ) ) {
				$subs[ $item['parent'] ][ self::key( $item['file'] ) ] ??= $line( $item['file'], $item['cap'], $item['title'] );
			}
		}
		return [ $tops, $subs ];
	}

	/** 有 $needs、但不一定有 $also 的角色。 @return string[] */
	private function lacking( string $needs, string $also ): array {
		return array_filter( $this->who->known_roles(), fn( string $role ): bool => false !== $this->who->role_can( $role, $needs ) && true !== $this->who->role_can( $role, $also ) );
	}

	/** 設定樹沒有的每一頁：只給能用它的人，網址也擋。 @param array<string,mixed> $source */
	private function new_pages( array $source ): void {
		$this->defaults['new_items_visibility'] = 'managers_only';
		$old = array_flip( $this->swaps );
		foreach ( $this->list['submenu'] as $parent => $rows ) {
			foreach ( (array) $rows as $row ) {
				$slug = (string) $row[2];
				if ( isset( $this->used[ $parent . '>' . $slug ] ) || isset( $this->used[ ( $old[ $parent ] ?? $parent ) . '>' . $slug ] ) || in_array( $slug, self::EDITOR_PAGES, true ) || $this->in_tree( (string) $parent, $slug ) ) {
					continue;
				}
				$rule = $this->only_owner( $source, $slug );
				if ( null !== $rule ) {
					$this->also( $slug, $rule, self::plain( $row[0] ) );
				}
			}
		}
	}

	/** 設定樹有沒有這個子選單（代稱每次請求會變的用鍵比）。 */
	private function in_tree( string $parent, string $slug ): bool {
		foreach ( $this->flat as [ $item ] ) {
			if ( '' !== $item['parent'] && self::key( $item['file'] ) === self::key( $slug ) && in_array( $parent, [ $item['parent'], $this->swaps[ $item['parent'] ] ?? '', $item['origin'] ], true ) ) {
				return true;
			}
		}
		return false;
	}

	/** 另外要掛在某一頁上的規則：那一頁已經有列就加進去，沒有就補一列（只有規則，不帶順序）。 */
	private function settle_pages(): void {
		$at = [];
		foreach ( [ 'subs', 'native' ] as $tab ) {
			foreach ( $this->$tab as $i => $row ) {
				if ( isset( $row['slug'] ) && 0 !== strpos( $row['slug'], './' ) ) {
					$at[ self::key( $row['slug'] ) ] ??= [ $tab, $i ];
				}
			}
		}
		foreach ( $this->pages as $page => $rules ) {
			$page = (string) $page;
			if ( ! isset( $at[ $page ] ) ) {
				$this->subs[] = [ 'slug' => $page, '_name' => $rules[0]['name'] ] + self::sub_row( [ 'file' => $page, 'title' => $page, 'name' => null ], null );
				$at[ $page ]  = [ 'subs', count( $this->subs ) - 1 ];
			}
			[ $tab, $i ] = $at[ $page ];
			foreach ( $rules as $rule ) {
				self::put( $this->$tab[ $i ], $rule['access'], false, $rule['url_match'], $rule['core'] );
			}
		}
		$this->pages = [];
	}

	// ───────── 名稱、圖示與紀錄

	/** 圖示、顏色、開新分頁；搬不過來的記下來。 @param array<string,mixed> $item @param array<string,mixed> $row */
	private function look_of( array $item, array &$row, bool $top ): void {
		$set  = $item['set'];
		$lost = [];
		if ( 'new_window' === ( $set['open_in'] ?? $item['defaults']['open_in'] ?? '' ) ) {
			$row['target'] = '_blank';
		} elseif ( 'framed' === $item['special'] ) {
			$this->say( 'lost_frame', $item['title'] );
		}
		if ( ! empty( $set['icon_url'] ) ) {
			$icon = $top ? YSMenuRouter::sanitize_menu_icon( (string) $set['icon_url'] ) : '';
			if ( '' !== $icon ) {
				$row['icon'] = $icon;
				$this->say( 'moved_icon', $item['title'] );
			} else {
				$lost[] = 'icon';
			}
		}
		$colors = is_array( $set['colors'] ?? null ) ? array_filter( $set['colors'] ) : [];
		if ( [] !== $colors ) {
			$text = $colors['text'] ?? $colors['icon'] ?? '';
			if ( $top && is_string( $text ) && '' !== $text ) {
				$row['color'] = $text;
			}
			$lost[] = 'colors';
		}
		if ( ! empty( $set['page_title'] ) || ! empty( $set['page_heading'] ) || ! empty( $set['is_always_open'] ) || 1 === preg_match( '/[^\s]/', (string) preg_replace( '/(?<!\S)(?:menu-top|ame-menu-heading-item)(?!\S)/', '', (string) ( $set['css_class'] ?? '' ) ) ) ) {
			$lost[] = 'more';
		}
		if ( [] !== $lost ) {
			$this->say( 'lost_style', $item['title'] );
		}
	}

	/**
	 * 記下這一項搬了什麼。
	 *
	 * @param array<string,mixed>                 $item
	 * @param array<string,mixed>                 $row
	 * @param array<int,array<string,mixed>|null> $own
	 */
	private function note( array $item, string $to, array $row, array $own ): void {
		$set = isset( $row['order'] ) ? [ 'order' ] : [];
		if ( null !== $row['title_override'] ) {
			$this->say( 'moved_title', $item['title'] );
			$set[] = 'title';
		}
		if ( isset( $row['icon'] ) ) {
			$set[] = 'icon';
		}
		if ( isset( $row['display_parent'] ) ) {
			$set[] = 'parent';
		}
		if ( ! empty( $row['_rules'] ) ) {
			$set[] = 'access';
		}
		if ( null !== $own[1] ) {
			$this->say( 'moved_hide', $item['title'] );
		}
		if ( null !== $own[0] && ( [] !== $item['grant_access'] || '' !== $item['extra_capability'] || $item['restrict'] ) ) {
			$this->say( 'moved_block', $item['title'] );
			if ( '' !== $item['extra_capability'] || $item['restrict'] ) {
				$this->say( 'look_role_list', $item['title'] );
			}
		}
		$this->trace[] = [ 'from' => '' === $item['template'] ? 'custom:' . $item['file'] : $item['template'], 'to' => $to, 'set' => $set, 'why' => '' ];
	}

	private function say( string $code, string $name ): void {
		$this->said[ $code ][] = $name;
	}

	/** 沒搬的：清單與 trace 都記。 */
	private function said( string $code, string $name, string $from ): void {
		$this->say( $code, $name );
		$this->trace[] = [ 'from' => $from, 'to' => '', 'set' => [], 'why' => $code ];
	}

	// ───────── 小工具

	/** @param array<string,mixed> $item @return array<string,mixed> */
	private static function native_row( array $item ): array {
		return [ 'slug' => $item['slug'], 'title_override' => $item['name'], 'color' => null, 'roles' => [], 'hide' => false, 'self_only_uid' => 0, '_rules' => [], '_name' => $item['title'] ];
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	private static function sub_row( array $item, ?string $parent ): array {
		return [ 'slug' => $item['file'], 'roles' => [], 'level' => 'sub', 'parent_slug' => $parent, 'hide' => false, 'self_only_uid' => 0, 'promote_to_top' => false, 'title_override' => $item['name'], '_rules' => [], '_name' => $item['title'] ];
	}

	/** 還在原本的上層底下（WordPress 換過上層的代稱也算）。 @param array<string,mixed> $sub @param array<string,mixed> $top */
	private function same_parent( array $sub, array $top ): bool {
		return in_array( self::key( $top['slug'] ), array_map( [ self::class, 'key' ], [ $sub['parent'], $sub['origin'], $this->swaps[ $sub['parent'] ] ?? $sub['parent'] ] ), true );
	}

	/** 訂單的舊網址，而且網站上已經有新的訂單頁：它開著時也不顯示這一項。 @param array<string,mixed> $item */
	private function is_old_orders( array $item ): bool {
		$new = [ 'woocommerce>edit.php?post_type=shop_order' => 'wc-orders', 'woocommerce>edit.php?post_type=shop_subscription' => 'wc-orders--shop_subscription' ][ $item['template'] ] ?? '';
		return isset( $this->now['sub']['woocommerce'][ $new ] );
	}

	/** 這一項是一頁（不是分隔線、標題）。 @param array<string,mixed> $item */
	private static function is_page( array $item ): bool {
		return 'item' === $item['type'] && 'unclickable' !== $item['special'] && '' !== $item['file'];
	}

	/** 是不是外掛自己的頁。外掛把「某種文章的列表」掛到自己的選單底下也會登記，但那是核心的頁。 */
	private function is_plugin_page( string $slug ): bool {
		if ( false !== strpos( $slug, '?' ) ) {
			return false;
		}
		$end = '_page_' . str_replace( '.php', '', $slug );
		foreach ( $this->hooks as $hook ) {
			if ( substr( $hook, -strlen( $end ) ) === $end ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<int,mixed> $row */
	private static function is_line( array $row ): bool {
		return '' === (string) ( $row[2] ?? '' ) || false !== strpos( (string) ( $row[4] ?? '' ), 'wp-menu-separator' );
	}

	private static function key( string $slug ): string {
		return YSMenuRouter::slug_key( $slug );
	}

	/**
	 * 直接開這個選單的網址時：我們擋網址看的頁面、頁面以外的參數、# 後面。站外網址的 page 是空字串。
	 *
	 * @return array{page:string,rest:array<string,mixed>,hash:string,plugin:bool,url:string}
	 */
	private static function guard( string $slug ): array {
		if ( isset( self::$guards[ $slug ] ) ) {
			return self::$guards[ $slug ];
		}
		$at              = YSTakeoverMenu::target( $slug );
		[ $url, $hash ]  = array_pad( explode( '#', $at['url'], 2 ), 2, '' );
		[ $file, $text ] = array_pad( explode( '?', $url, 2 ), 2, '' );
		$args            = [];
		wp_parse_str( $text, $args );
		$plugin = isset( $args['page'] );
		$used   = $plugin ? [ 'page' => 1 ] : [];
		if ( 'edit-tags.php' === $file && ! $plugin ) {
			$used = [ 'taxonomy' => 1, 'post_type' => 1 ];
		} elseif ( 'edit.php' === $file || ( 'post-new.php' === $file && ! $plugin ) ) {
			$used['post_type'] = 1;
		}
		$rest = array_diff_key( $args, $used );
		ksort( $rest );
		return self::$guards[ $slug ] = $at['external'] ? [ 'page' => '', 'rest' => [], 'hash' => '', 'plugin' => false, 'url' => $at['url'] ] : [ 'page' => $at['page'], 'rest' => $rest, 'hash' => $hash, 'plugin' => $plugin, 'url' => $url ];
	}

	/** 兩個網址是不是同一頁。 @param array<string,mixed> $a @param array<string,mixed> $b @param bool $plain a 不可以帶 #。 */
	private static function same( array $a, array $b, bool $plain = false ): bool {
		return '' !== $a['page'] && $a['page'] === $b['page'] && $a['rest'] === $b['rest'] && ( ! $plain || '' === $a['hash'] );
	}

	/** 名稱去掉 HTML、數字泡泡與它自己的短碼。 @param mixed $title */
	private static function plain( $title ): string {
		$text = YSMenuRouter::plain_title( is_scalar( $title ) ? (string) $title : '' );
		$text = html_entity_decode( (string) preg_replace( '/\[(?:ame-count-bubble|wp-[a-z\-]+)\]/', '', $text ), ENT_QUOTES, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}
}
