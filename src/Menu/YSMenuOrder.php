<?php
/**
 * v1.12.6：主選單分頁存過的頂層順序，不讓其他外掛在 WordPress 最後一步改掉。
 *
 * WordPress 在 admin_menu 跑完、把 $menu 的鍵排好之後，還會問外掛要不要再改一次順序（filter custom_menu_order、menu_order，
 * wp-admin/includes/menu.php）。YSMenuRouter 在 admin_menu 9999 照設定排好的順序，到這裡還可能被改掉：例如 WooCommerce 固定把「商品」
 * 放到「WooCommerce」下面，在設定頁把「商品」排到最前面、存檔成功，左側選單卻不動。
 *
 * 規則：店家存過順序的照存下的順序；指定了位置的（複製、移到主選單的項目）緊接在指定的選單後面；從沒存過的（例如存過順序之後才裝的
 * 外掛加的），其他外掛有搬動它才照那個外掛排的位置。設定頁的表格照最後的左側選單列。
 *
 * 主選單分頁沒存過順序的站，其他外掛怎麼排就怎麼排。v1.13.0：只有指定了位置的項目跟著它接的選單走（follow()）；沒有這種項目的站
 * 完全不介入。v1.14.0：沒存過、但正在用建議排序的（YSSuggestedOrder），跟存過順序的一樣照排好的放回去。
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   1.12.6
 */

namespace YangSheep\AdminMenu\Menu;

defined( 'ABSPATH' ) || exit;

final class YSMenuOrder {

	/**
	 * 其他外掛改順序之前的頂層順序（代稱）；null＝這次不介入。
	 *
	 * @var array<int,string>|null
	 */
	private static ?array $own = null;

	/** 第一個記、最後一個放回去。沒有外掛用 custom_menu_order 的站，WordPress 不會跑 menu_order，這裡也不會跑。 */
	public static function register(): void {
		add_filter( 'menu_order', [ self::class, 'remember' ], PHP_INT_MIN );
		add_filter( 'menu_order', [ self::class, 'restore' ], PHP_INT_MAX );
	}

	/**
	 * 記下照設定排好的順序。這次沒有要顧的不記（沒有設定；主選單分頁沒存過順序、沒在用建議排序、也沒有指定位置的項目）。
	 *
	 * @param mixed $order
	 * @return mixed
	 */
	public static function remember( $order ) {
		$used      = null !== YSMenuRouter::saved_top_slugs() || [] !== YSMenuRouter::anchored_tops();
		self::$own = ( $used && is_array( $order ) ) ? array_map( 'strval', array_values( $order ) ) : null;
		return $order;
	}

	/**
	 * 其他外掛改完之後，把存過的順序放回去：以照設定排好的順序為底，只搬動「從沒存過、又被其他外掛搬動」的選單。
	 *
	 * - 存過順序的選單、分組標籤：照存下的位置。
	 * - 從沒存過的選單：其他外掛沒搬動它就留在原處；搬動了就照那個外掛排的，緊接在它前面那個沒被搬動的選單後面（前面沒有就在最前面）。
	 *   其他外掛只是把存過的選單從它旁邊拉走時（例如 WooCommerce 拉走「商品」），不算搬動它。
	 * - 指定了位置的項目（YSMenuRouter::anchored_tops()）：緊接在指定的選單後面，那個選單被搬走就一起過去。
	 * - 外掛自己的分隔線（例如 WooCommerce 上面的空白）：留在它下面那個選單的上面。
	 *
	 * 主選單分頁沒存過順序的站見 follow()。
	 *
	 * @param mixed $order 其他外掛改過的順序。
	 * @return mixed
	 */
	public static function restore( $order ) {
		$own       = self::$own;
		self::$own = null;
		if ( null === $own ) {
			return $order;
		}
		// WordPress 的規則：列出來的排前面，沒列到的照原本的先後接在後面。
		$asked = array_map( 'strval', array_values( array_filter( is_array( $order ) ? $order : [], 'is_scalar' ) ) );
		$asked = array_merge( $asked, array_values( array_diff( $own, $asked ) ) );
		if ( $asked === $own ) {
			return null === YSMenuRouter::saved_top_slugs() ? $order : $own;
		}

		// 指定了位置的項目先拿開，其他的排好再放回去。接在複製項後面、那個複製項這個帳號看不到時，照複製項的位置排（多列出來的
		// 代稱 WordPress 不理會）。指定的選單已經不在側欄上的（WordPress 收尾時因為沒有權限拿掉）留在原處。
		$lines  = self::native_lines();
		$pinned = [];
		foreach ( YSMenuRouter::anchored_tops() as $slug => $after ) {
			if ( '' === $after || isset( $pinned[ $after ] ) || ( in_array( $after, $own, true ) && ! isset( $lines[ $after ] ) ) ) {
				$pinned[ $slug ] = $after;
			}
		}
		$menus  = array_values( array_diff( $own, array_map( 'strval', array_keys( $lines + $pinned ) ) ) );
		$place  = array_flip( $menus );
		$saved  = (array) YSMenuRouter::saved_top_slugs();
		$fixed  = static fn( string $slug ): bool => isset( $saved[ $slug ] ) || str_starts_with( $slug, 'ys-ec-sep-' );

		if ( null === YSMenuRouter::saved_top_slugs() ) {
			return self::follow( $order, $asked, $own, $pinned );
		}

		// 其他外掛排的順序，不含分隔線。同一個選單列了兩次時 WordPress 以後面那次為準；存過的兩次都留著，看哪一次是原本的位置。
		$final   = array_flip( $asked );
		$above   = []; // 選單 => 它上面的分隔線。
		$waiting = [];
		$list    = [];
		foreach ( $asked as $i => $slug ) {
			$is_final = $i === $final[ $slug ];
			if ( isset( $lines[ $slug ] ) ) {
				if ( $is_final ) {
					$waiting[] = $slug;
				}
				continue;
			}
			if ( ! isset( $place[ $slug ] ) || ( ! $is_final && ! $fixed( $slug ) ) ) {
				continue;
			}
			if ( $is_final && [] !== $waiting ) {
				$above[ $slug ] = $waiting;
				$waiting        = [];
			}
			$list[] = $slug;
		}

		$unmoved = self::unmoved( $list, $place, $fixed );
		$moved   = array_filter( $list, static fn( string $slug, int $i ): bool => ! isset( $unmoved[ $i ] ) && ! $fixed( $slug ), ARRAY_FILTER_USE_BOTH );
		$menus   = array_values( array_diff( $menus, $moved ) );
		$after   = null; // 前一個選單；null＝前面沒有（放最前面）。
		foreach ( $list as $i => $slug ) {
			if ( isset( $moved[ $i ] ) ) {
				array_splice( $menus, null === $after ? 0 : (int) array_search( $after, $menus, true ) + 1, 0, [ $slug ] );
			} elseif ( ! isset( $unmoved[ $i ] ) ) {
				continue; // 存過的選單，這裡不是它的位置。
			}
			$after = $slug;
		}

		$result = []; // 下面沒有選單的分隔線不用列：沒列到的 WordPress 照原本的先後放最後。
		foreach ( self::with_pinned( $menus, $pinned ) as $slug ) {
			array_push( $result, ...( $above[ $slug ] ?? [] ) );
			$result[] = $slug;
		}
		return $result;
	}

	/**
	 * v1.13.0：主選單分頁沒存過順序的站：其他外掛怎麼排就怎麼排，只把指定了位置的項目放回它接的選單後面。
	 *
	 * 這種站只記「接在哪個選單後面」。其他外掛搬走那個選單時（WooCommerce 把「商品」拉到「WooCommerce」下面），項目以前會留在原來的地方，
	 * 在設定頁把它拖到「商品」後面、存檔，又跑回去。每一個都已經在對的位置時，其他外掛交回什麼就是什麼。
	 *
	 * @param mixed                $order  其他外掛改過的順序。
	 * @param array<int,string>    $asked  $order 加上沒列到的，由上到下。
	 * @param array<int,string>    $own    其他外掛改順序之前的先後。
	 * @param array<string,string> $pinned 指定了位置的項目 => 接在哪個選單後面（''＝最前面）。
	 * @return mixed
	 */
	private static function follow( $order, array $asked, array $own, array $pinned ) {
		$last  = array_flip( $asked ); // 同一個選單列了兩次時 WordPress 以後面那次為準。
		$there = array_flip( $own );
		$final = array_values( array_filter( $asked, static fn( string $slug, int $i ): bool => $i === $last[ $slug ] && isset( $there[ $slug ] ), ARRAY_FILTER_USE_BOTH ) );
		$new   = self::with_pinned( array_values( array_diff( $final, array_map( 'strval', array_keys( $pinned ) ) ) ), $pinned );
		return array_values( array_intersect( $new, $final ) ) === $final ? $order : $new;
	}

	/**
	 * $menus 的每個選單後面，接上指定接在它後面的項目（接成一串的照順序跟著）；指定在最前面的放最前面。
	 *
	 * @param array<int,string>    $menus  由上到下，不含 $pinned 的項目。
	 * @param array<string,string> $pinned 指定了位置的項目 => 接在哪個選單後面（''＝最前面）。
	 * @return array<int,string>
	 */
	private static function with_pinned( array $menus, array $pinned ): array {
		$behind = [];
		foreach ( $pinned as $slug => $anchor ) {
			$behind[ $anchor ][] = (string) $slug;
		}
		$chain = static function ( string $slug ) use ( &$chain, $behind ): array {
			$out = '' === $slug ? [] : [ $slug ];
			foreach ( $behind[ $slug ] ?? [] as $next ) {
				array_push( $out, ...$chain( $next ) );
			}
			return $out;
		};
		return array_merge( $chain( '' ), ...array_map( $chain, $menus ) );
	}

	/**
	 * 其他外掛排的順序裡，哪些選單沒有被搬動：跟照設定排好的先後一致的最長一串（先顧存過的，再顧沒存過的）。
	 *
	 * @param array<int,string>     $list  其他外掛排的順序。
	 * @param array<int|string,int> $place 照設定排好的順序：選單 => 第幾個。
	 * @param callable              $fixed 這個選單的位置是不是存過的。
	 * @return array<int,bool> $list 的第幾個 => true。
	 */
	private static function unmoved( array $list, array $place, callable $fixed ): array {
		$score = []; // 到這一個為止，最長的一串有多長（存過的一個抵過全部沒存過的）。
		$prev  = [];
		foreach ( $list as $i => $slug ) {
			$score[ $i ] = 0;
			$prev[ $i ]  = null;
			for ( $j = 0; $j < $i; ++$j ) {
				if ( $score[ $j ] > $score[ $i ] && $place[ $list[ $j ] ] < $place[ $slug ] ) {
					$score[ $i ] = $score[ $j ];
					$prev[ $i ]  = $j;
				}
			}
			$score[ $i ] += $fixed( $slug ) ? count( $list ) : 1;
		}

		$out = [];
		for ( $i = [] === $score ? null : (int) array_search( max( $score ), $score, true ); null !== $i; $i = $prev[ $i ] ) {
			$out[ $i ] = true;
		}
		return $out;
	}

	/**
	 * WordPress 與其他外掛的分隔線（代稱 => true）。設定裡的分隔列（ys-ec-sep-）有存下的位置，不算。
	 *
	 * @return array<string,bool>
	 */
	private static function native_lines(): array {
		global $menu;
		$lines = [];
		foreach ( is_array( $menu ) ? $menu : [] as $item ) {
			$slug = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			if ( '' !== $slug && false !== strpos( (string) ( $item[4] ?? '' ), 'wp-menu-separator' ) && ! str_starts_with( $slug, 'ys-ec-sep-' ) ) {
				$lines[ $slug ] = true;
			}
		}
		return $lines;
	}
}
