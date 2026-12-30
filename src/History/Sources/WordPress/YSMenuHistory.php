<?php
/**
 * 前台選單與佈景外觀（v1.13.0）。
 *
 * 存一次選單，WordPress 會把每個項目各存一次。這裡在第一次動到某個選單之前記下它的樣子，
 * 請求結束時再比：加了什麼、拿掉什麼、改名、順序，合成一筆。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistoryDiff;

defined( 'ABSPATH' ) || exit;

final class YSMenuHistory {

	/** @var array<int,array{name:string,items:array<int,array{title:string,url:string,place:string}>}> */
	private static array $before = [];

	/** @var array<int,bool> */
	private static array $created = [];

	/** @var array<int,string> */
	private static array $deleted = [];

	/** 佈景外觀設定的原值。 @var array<string,array<string,mixed>> */
	private static array $mods = [];

	/** 佈景外觀設定裡不看的：選單位置另外處理，其他是 WordPress 自己寫的。 */
	private const MODS_SKIP = [ 'nav_menu_locations', 'sidebars_widgets', 'custom_css_post_id', '0' ];

	/** @param mixed $id @param mixed $taxonomy */
	public static function term_changing( $id, $taxonomy ): void {
		if ( 'nav_menu' === $taxonomy ) {
			self::remember( (int) $id );
		}
	}

	/** @param mixed $menu */
	public static function item_adding( $menu ): void {
		self::remember( (int) $menu );
	}

	/** @param mixed $id */
	public static function item_changing( $id ): void {
		if ( 'nav_menu_item' === get_post_type( (int) $id ) ) {
			self::remember_menu_of( (int) $id );
		}
	}

	/** @param mixed $ignored @param mixed $id @param mixed $key */
	public static function item_meta_changing( $ignored, $id, $key ): void {
		if ( str_starts_with( (string) $key, '_menu_item_' ) ) {
			self::remember_menu_of( (int) $id );
		}
	}

	private static function remember_menu_of( int $item ): void {
		$menus = wp_get_object_terms( $item, 'nav_menu', [ 'fields' => 'ids' ] );
		foreach ( is_array( $menus ) ? $menus : [] as $menu ) {
			self::remember( (int) $menu );
		}
	}

	/** @param mixed $id */
	public static function created( $id ): void {
		$id                   = (int) $id;
		self::$created[ $id ] = true;
		self::$before[ $id ]  = [ 'name' => '', 'items' => [] ];
		YSDeferred::once( 'menus', [ self::class, 'settle' ] );
	}

	/** @param mixed $id @param mixed $taxonomy */
	public static function menu_deleting( $id, $taxonomy ): void {
		$menu = 'nav_menu' === $taxonomy ? wp_get_nav_menu_object( (int) $id ) : false;
		if ( $menu instanceof \WP_Term ) {
			self::$deleted[ $menu->term_id ] = $menu->name;
			YSDeferred::once( 'menus', [ self::class, 'settle' ] );
		}
	}

	private static function remember( int $id ): void {
		if ( $id > 0 && ! isset( self::$before[ $id ] ) ) {
			$look = self::look( $id );
			if ( null !== $look ) {
				self::$before[ $id ] = $look;
				YSDeferred::once( 'menus', [ self::class, 'settle' ] );
			}
		}
	}

	/** @return null|array{name:string,items:array<int,array{title:string,url:string,place:string}>} */
	private static function look( int $id ): ?array {
		$menu = wp_get_nav_menu_object( $id );
		if ( ! $menu instanceof \WP_Term ) {
			return null;
		}
		$items = [];
		$list  = wp_get_nav_menu_items( $id, [ 'post_status' => 'publish,draft', 'update_post_term_cache' => false ] );
		foreach ( is_array( $list ) ? $list : [] as $item ) {
			$items[ (int) $item->ID ] = [
				'title' => wp_strip_all_tags( (string) $item->title ),
				'url'   => 'custom' === $item->type ? (string) $item->url : $item->type . ':' . $item->object_id,
				'place' => (string) (int) $item->menu_item_parent,
			];
		}
		return [ 'name' => (string) $menu->name, 'items' => $items ];
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle(): array {
		$out     = [];
		$before  = self::$before;
		$created = self::$created;
		$deleted = self::$deleted;
		$mods    = self::$mods;

		self::$before  = [];
		self::$created = [];
		self::$deleted = [];
		self::$mods    = [];

		foreach ( $deleted as $id => $name ) {
			unset( $before[ $id ] );
			$out[] = self::row( 'menu_deleted', $id, $name ) + [ 'level' => 'notice' ];
		}
		$rows = [];
		foreach ( $before as $id => $was ) {
			$now = self::look( $id );
			if ( null === $now ) {
				continue;
			}
			$changes = isset( $created[ $id ] ) ? [ 'menu_name' => [ null, $now['name'] ] ] + self::compare( [ 'name' => $now['name'] ] + $was, $now ) : self::compare( $was, $now );
			$rows[]  = self::row( isset( $created[ $id ] ) ? 'menu_created' : 'menu_updated', $id, $now['name'] ) + [ 'changes' => $changes ];
		}
		$places = [] === $deleted ? self::locations( $mods ) : [];
		if ( [] !== $places && 1 === count( $rows ) ) {
			$rows[0]['changes'] += $places; // 在選單頁勾「顯示位置」，跟存選單是同一次儲存。
		} elseif ( [] !== $places ) {
			$rows[] = [ 'object_id' => '', 'object_label' => '' ] + self::row( 'menu_locations_updated', 0, '' ) + [ 'changes' => $places ];
		}
		return array_merge( $out, $rows, self::appearance( $mods ) );
	}

	/**
	 * @param array{name:string,items:array<int,array{title:string,url:string,place:string}>} $was
	 * @param array{name:string,items:array<int,array{title:string,url:string,place:string}>} $now
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function compare( array $was, array $now ): array {
		$titles  = static fn( array $items ): string => implode( '、', array_column( $items, 'title' ) );
		$added   = array_diff_key( $now['items'], $was['items'] );
		$removed = array_diff_key( $was['items'], $now['items'] );
		$changes = [ 'menu_name' => [ $was['name'], $now['name'] ] ];
		if ( [] !== $added ) {
			$changes['items_added'] = [ '', $titles( $added ) ];
		}
		if ( [] !== $removed ) {
			$changes['items_removed'] = [ $titles( $removed ), '' ];
		}
		$renamed = [ [], [] ];
		$moved   = [ [], [] ];
		foreach ( array_intersect_key( $now['items'], $was['items'] ) as $id => $item ) {
			$old = $was['items'][ $id ];
			if ( $old['title'] !== $item['title'] ) {
				$renamed[0][] = $old['title'];
				$renamed[1][] = $item['title'];
			}
			if ( $old['url'] !== $item['url'] ) {
				$moved[0][] = $old['title'] . ' ' . $old['url'];
				$moved[1][] = $item['title'] . ' ' . $item['url'];
			}
		}
		if ( [] !== $renamed[0] ) {
			$changes['items_renamed'] = [ implode( '、', $renamed[0] ), implode( '、', $renamed[1] ) ];
		}
		if ( [] !== $moved[0] ) {
			$changes['items_url'] = [ implode( '、', $moved[0] ), implode( '、', $moved[1] ) ];
		}
		$order = static function ( array $items, array $only ): array {
			$out = [];
			foreach ( array_intersect_key( $items, $only ) as $id => $item ) {
				$out[] = $id . '<' . ( isset( $only[ (int) $item['place'] ] ) ? $item['place'] : '0' );
			}
			return $out;
		};
		if ( $order( $was['items'], $now['items'] ) !== $order( $now['items'], $was['items'] ) ) {
			$changes['items_order'] = [ $titles( array_intersect_key( $was['items'], $now['items'] ) ), $titles( array_intersect_key( $now['items'], $was['items'] ) ) . __( '（順序或上下層改變）', 'ys-admin-menu' ) ];
		}
		return $changes;
	}

	/* ---------- 佈景外觀設定、選單位置 ---------- */

	/** 由 YSOptionHistory 轉過來。 @param mixed $old @param mixed $new */
	public static function theme_mods_changing( string $stylesheet, $old, $new ): void {
		if ( ! isset( self::$mods[ $stylesheet ] ) && ( null === $new || is_array( $new ) ) ) {
			self::$mods[ $stylesheet ] = is_array( $old ) ? $old : [];
			YSDeferred::once( 'menus', [ self::class, 'settle' ] );
		}
	}

	/** @param array<string,array<string,mixed>> $mods @return array<string,array{0:string,1:string}> */
	private static function locations( array $mods ): array {
		$out   = [];
		$theme = get_stylesheet();
		if ( ! isset( $mods[ $theme ] ) || self::is_switching() ) {
			return [];
		}
		$old = (array) ( $mods[ $theme ]['nav_menu_locations'] ?? [] );
		$new = (array) get_theme_mod( 'nav_menu_locations', [] );
		foreach ( array_keys( $old + $new ) as $place ) {
			$from = (int) ( $old[ $place ] ?? 0 );
			$to   = (int) ( $new[ $place ] ?? 0 );
			if ( $from !== $to ) {
				$out[ 'location:' . $place ] = [ self::menu_name( $from ), self::menu_name( $to ) ];
			}
		}
		return $out;
	}

	private static function menu_name( int $id ): string {
		$menu = $id > 0 ? wp_get_nav_menu_object( $id ) : false;
		return $menu instanceof \WP_Term ? $menu->name : '';
	}

	/** @param array<string,array<string,mixed>> $mods @return array<int,array<string,mixed>> */
	private static function appearance( array $mods ): array {
		$out = [];
		if ( self::is_switching() || YSHooks::is_just_viewing() ) {
			return $out;
		}
		foreach ( $mods as $stylesheet => $old ) {
			$new     = get_option( 'theme_mods_' . $stylesheet, [] );
			$skip    = array_flip( self::MODS_SKIP );
			$changes = YSHistoryDiff::fields( array_diff_key( $old, $skip ), array_diff_key( is_array( $new ) ? $new : [], $skip ) );
			if ( [] !== $changes ) {
				$theme = YSReadable::theme( (string) $stylesheet );
				$out[] = [
					'source'       => 'wordpress',
					'event'        => 'theme_mods_updated',
					'object_type'  => 'theme',
					'object_id'    => (string) $stylesheet,
					'object_label' => $theme['name'],
					'changes'      => $changes,
					'people'       => 'none',
				];
			}
		}
		return $out;
	}

	/** 換佈景時，WordPress 自己會搬選單位置與小工具。 */
	private static function is_switching(): bool {
		return YSPackageHistory::has_switched_theme() || did_action( 'after_switch_theme' ) > 0;
	}

	/** @return array<string,mixed> */
	private static function row( string $event, int $id, string $name ): array {
		return [
			'source'       => 'wordpress',
			'event'        => $event,
			'object_type'  => 'nav_menu',
			'object_id'    => $id,
			'object_label' => $name,
			'people'       => 'none',
		];
	}
}
