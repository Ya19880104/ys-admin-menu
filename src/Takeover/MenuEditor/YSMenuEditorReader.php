<?php
/**
 * v1.15.0：讀 Admin Menu Editor 的設定，換成固定的形狀。免費版與 Pro、壓縮與否、舊格式都在這裡處理完。不寫資料庫，不碰授權資料。
 *
 * source：
 *   v:1、edition:free|pro（正在作用的那一支）、version:string、active:bool、option_name:string、raw_hash:string、
 *   format:string（沒有自訂選單是空字串）、has_menu:bool、tree:item[]（照位置排好）、
 *   limits:{ mode:manage_options|super_admin|specific_user|capability、capability:string、user_id:int、hides_plugin_row:bool }、
 *   settings:{ new_items:unchanged|match_plugin_access、unused_position:string、scope:string }、
 *   granted:array<actor,array<能力,bool>>（直接給或拿掉的能力）、look:{ headings:array、hides:array<string,array<actor,bool>>、styles?:true（有側欄配色） }、
 *   modules:{ id:string、kind:exposes|tidy、count:int、items:string[]、data:array }[]（只列真的有設定的）、
 *   actors:string[]、lent_saved:{ all、direct }|null（存檔時算好的借出能力）、suspected:string[]、problems:line[]（不是空的就不能搬）。
 * item：
 *   type:item|separator|heading、template:string（上層>自己；自訂連結是空字串）、special:''|unclickable|embedded|framed、
 *   origin:string（原本的上層）、file:string、set:array（店家改過的欄位）、defaults:array（原本的值）、
 *   grant_access:array<actor,bool>、hidden:bool、hidden_from_actor:array<actor,bool>、extra_capability:string、
 *   restrict:bool（上層看不到，子選單也擋）、items:item[]；主選單另有 key:string（設定樹裡的鍵）。
 *   had_grants:true（只有免費版、而且設定裡留著以前用 Pro 設的角色權限時才有）。
 * actor：role:<角色>、user:<登入名>、special:super_admin。
 *
 * 免費版不理角色規則：grant_access、hidden_from_actor、granted、look.hides 一律是空的。同一個網址有好幾項時，
 * 它還是拿「有沒有設過角色權限」排先後，所以另外記 had_grants。
 * extra_capability 免費版會看，只是不懂逗號、加號與 not:，整串當成一個能力，所以留著。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Takeover\YSTakeoverBackup;
use YangSheep\AdminMenu\Takeover\YSTakeoverPlugins;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorReader {

	/** 我們認得的最新格式；比這個新就不搬。 */
	public const NEWEST_FORMAT = '8.0';

	/** 版本別 => 主選項。 */
	public const OPTIONS = [ 'pro' => 'ws_menu_editor_pro', 'free' => 'ws_menu_editor' ];

	private const FORMAT_NAME = 'Admin Menu Editor menu';

	/** set、defaults 只留這些欄位。 */
	private const FIELDS = [ 'menu_title', 'page_title', 'page_heading', 'access_level', 'position', 'icon_url', 'css_class', 'open_in', 'colors', 'is_always_open', 'is_plugin_page', 'url' ];

	/** 它自己的項目沒寫的欄位當成這些值（includes/menu-item.php 的 basic_defaults）。 */
	private const BASIC = [ 'page_title' => '', 'menu_title' => '', 'access_level' => 'read', 'extra_capability' => '', 'file' => '', 'page_heading' => '', 'position' => 0, 'parent' => null, 'css_class' => '', 'hookname' => '', 'icon_url' => 'dashicons-admin-generic', 'separator' => false, 'colors' => false, 'is_always_open' => false, 'open_in' => 'same_window', 'iframe_height' => 0, 'is_iframe_scroll_disabled' => false, 'template_id' => '', 'is_plugin_page' => false, 'custom' => false, 'url' => '', 'embedded_page_id' => 0, 'embedded_page_blog_id' => 1, 'local_id' => '' ];

	/** 自訂連結的預設值（custom_item_defaults）。 */
	private const CUSTOM = [ 'menu_title' => 'Custom Menu', 'access_level' => 'read', 'extra_capability' => '', 'page_title' => '', 'css_class' => '', 'hookname' => '', 'icon_url' => 'dashicons-admin-generic', 'open_in' => 'same_window', 'iframe_height' => 0, 'is_iframe_scroll_disabled' => false, 'is_plugin_page' => false, 'page_heading' => '', 'colors' => false, 'embedded_page_id' => 0, 'embedded_page_blog_id' => 1, 'is_always_open' => false ];

	/** 名稱含這些字的鍵不往後傳。 */
	private const SECRET_WORDS = [ 'license', 'token', 'secret' ];

	/**
	 * 從站上讀。
	 *
	 * @return array<string,mixed>|null source；站上沒有它的設定時是 null。
	 */
	public static function read(): ?array {
		$about = self::about();
		$names = array_merge( array_values( self::OPTIONS ), YSMenuEditorModules::options( $about['edition'] ) );
		$raw   = array_filter( YSTakeoverBackup::stored( $names ), static fn( array $row ): bool => $row['exists'] );
		$found = self::pick( $raw, $about['edition'] );
		if ( null === $found && ! $about['active'] ) {
			return null;
		}
		$name    = $found['name'] ?? self::OPTIONS[ $about['edition'] ];
		$modules = [];
		foreach ( array_diff_key( $raw, array_flip( self::OPTIONS ) ) as $option => $row ) {
			$modules[ $option ] = self::unpack( $row['raw'] );
		}
		$used = array_intersect_key( $raw, $modules + [ $name => true ] );
		ksort( $used );
		return self::parse(
			$found['value'] ?? [],
			$modules + YSMenuEditorModules::counts(),
			[
				'option_name' => $name,
				'raw_hash'    => hash( 'sha256', implode( '', array_column( $used, 'raw' ) ) ),
				'broken'      => $found['broken'] ?? false,
			] + $about
		);
	}

	/** 哪一支正在作用；都沒啟用時看哪一份有設定，Pro 優先。 @return array{edition:string,version:string,active:bool} */
	public static function about(): array {
		$active = class_exists( 'WPMenuEditor', false );
		$files  = YSTakeoverPlugins::find( 'menu-editor' )['files'];
		$loaded = array_values( array_filter( $files, static fn( array $file ): bool => $file['loaded'] ) )[0] ?? null;
		if ( $active ) {
			$editor  = $GLOBALS['wp_menu_editor'] ?? null;
			$option  = is_object( $editor ) ? (string) ( $editor->option_name ?? '' ) : '';
			$edition = (string) ( array_search( $option, self::OPTIONS, true ) ?: ( $loaded['edition'] ?? 'pro' ) );
		} else {
			$has     = YSTakeoverBackup::stored( array_values( self::OPTIONS ) );
			$edition = ! $has[ self::OPTIONS['pro'] ]['exists'] && $has[ self::OPTIONS['free'] ]['exists'] ? 'free' : 'pro';
		}
		$same = array_values( array_filter( $files, static fn( array $file ): bool => $file['edition'] === $edition ) )[0] ?? null;
		return [ 'edition' => $edition, 'version' => (string) ( ( $loaded ?? $same )['version'] ?? '' ), 'active' => $active ];
	}

	/**
	 * 純計算：主選項與各模組的選項 → source。
	 *
	 * @param array<string,mixed>                                                     $option  主選項解開後的內容。
	 * @param array<string,mixed>                                                     $modules 選項名 => 解開後的內容；內容權限與前台選單放「有幾筆」的整數。
	 * @param array{edition:string,version:string,active:bool,option_name:string,raw_hash:string,broken?:bool} $about broken＝主選項有內容但讀不懂。
	 * @return array<string,mixed>
	 */
	public static function parse( array $option, array $modules, array $about ): array {
		foreach ( array_keys( $option ) as $key ) {
			foreach ( self::SECRET_WORDS as $word ) {
				if ( false !== stripos( (string) $key, $word ) ) {
					unset( $option[ $key ] );
				}
			}
		}
		$pro    = 'free' !== $about['edition'];
		$menu   = self::menu( $option['custom_menu'] ?? null );
		$broken = $menu['problem'];
		if ( ! empty( $about['broken'] ) ) {
			$broken = 'ame_unreadable';
		}
		$tree = [];
		if ( '' === $broken ) {
			foreach ( $menu['tree'] as $key => $item ) {
				$tree[] = self::item( (array) $item, $pro, $menu['ready'] ) + [ 'key' => (string) $key ];
			}
			$tree = self::by_position( $tree );
		}
		$rest  = $menu['rest'];
		$list  = YSMenuEditorModules::found( $option, $modules, $pro );
		$hides = $pro ? self::hides( $rest['component_visibility'] ?? null, $option ) : [];
		$out   = [
			'v'           => 1,
			'edition'     => $pro ? 'pro' : 'free',
			'version'     => (string) $about['version'],
			'active'      => (bool) $about['active'],
			'option_name' => (string) $about['option_name'],
			'raw_hash'    => (string) $about['raw_hash'],
			'format'      => $menu['format'],
			'has_menu'    => $menu['has'],
			'tree'        => $tree,
			'limits'      => self::limits( $option ),
			'settings'    => [
				'new_items'       => 'match_plugin_access' === ( $option['unused_item_permissions'] ?? '' ) ? 'match_plugin_access' : 'unchanged',
				'unused_position' => (string) ( $option['unused_item_position'] ?? 'relative' ),
				'scope'           => (string) ( $option['menu_config_scope'] ?? 'global' ),
			],
			'granted'     => $pro ? self::granted( $rest['granted_capabilities'] ?? null ) : [],
			'look'        => [ 'headings' => self::headings( $rest['menu_headings'] ?? null ), 'hides' => $hides ],
			'modules'     => $list['modules'],
			'actors'      => [],
			'lent_saved'  => $pro ? self::lent_saved( $rest['prebuilt_virtual_caps'] ?? null ) : null,
			'suspected'   => array_values( array_unique( array_filter( (array) ( $rest['suspected_meta_caps'] ?? [] ), 'is_string' ) ) ),
			'problems'    => $list['problems'],
		];
		if ( '' !== $broken ) {
			array_unshift( $out['problems'], YSTakeoverText::line( $broken ) );
		}
		if ( self::has_styles( $rest ) ) {
			$out['look']['styles'] = true;
		}
		$out['actors'] = self::actors( $out );
		return $out;
	}

	/**
	 * 選項的內容解開成陣列：WordPress 的序列化、它自己的 gzcompress:、控制台小工具的 WH…D、JSON。
	 *
	 * @param mixed $value
	 * @return mixed 讀不懂的字串原樣傳回。
	 */
	public static function unpack( $value ) {
		for ( $i = 0; $i < 4 && is_string( $value ); $i++ ) {
			$text = trim( $value );
			if ( 0 === strpos( $text, 'gzcompress:' ) ) {
				$bin  = base64_decode( substr( $text, 11 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 它的存法。
				$body = is_string( $bin ) && function_exists( 'gzuncompress' ) ? @gzuncompress( $bin ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- 壞掉的當成讀不懂。
				$next = is_string( $body ) ? @unserialize( $body, [ 'allowed_classes' => false ] ) : false; // phpcs:ignore WordPress.PHP -- 同上，不還原物件。
			} elseif ( 1 === preg_match( '/^WH([a-z0-9]{0,4})D/', $text, $m ) ) {
				$next = substr( $text, strlen( $m[0] ) );
				$next = false !== strpos( $m[1], '64' ) ? base64_decode( $next, true ) : $next; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 它的存法。
				$next = is_string( $next ) && false !== strpos( $m[1], 'gz' ) ? ( function_exists( 'gzuncompress' ) ? @gzuncompress( $next ) : false ) : $next; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- 同上。
			} elseif ( is_serialized( $text ) ) {
				$next = @unserialize( $text, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP -- 同上。
			} else {
				$next = '' === $text ? null : json_decode( $text, true );
				return is_array( $next ) ? $next : $value;
			}
			if ( false === $next ) {
				return $value;
			}
			$value = $next;
		}
		return $value;
	}

	/**
	 * 讀到的主選項裡用哪一份：正在作用的那一支自己的，沒有再看另一版的（它自己也會抄另一版的來用）。
	 *
	 * @param array<string,array{raw:string}> $raw
	 * @return array{name:string,value:array<string,mixed>,broken:bool}|null
	 */
	private static function pick( array $raw, string $edition ): ?array {
		foreach ( array_unique( [ self::OPTIONS[ $edition ], self::OPTIONS['pro'], self::OPTIONS['free'] ] ) as $name ) {
			$text  = trim( (string) ( $raw[ $name ]['raw'] ?? '' ) );
			$value = self::unpack( $text );
			if ( is_array( $value ) && [] !== $value ) {
				return [ 'name' => $name, 'value' => $value, 'broken' => false ];
			}
			if ( is_string( $value ) && strlen( $value ) > 1 ) {
				return [ 'name' => $name, 'value' => [], 'broken' => true ];
			}
		}
		return null;
	}

	/**
	 * custom_menu → 還沒整理的設定樹。照 includes/menu.php 的 load_array()。
	 *
	 * @param mixed $menu
	 * @return array{has:bool,format:string,ready:bool,tree:array<int|string,mixed>,rest:array<string,mixed>,problem:string} ready＝它存檔時已經整理過欄位。
	 */
	private static function menu( $menu ): array {
		$out = [ 'has' => false, 'format' => '', 'ready' => false, 'tree' => [], 'rest' => [], 'problem' => '' ];
		if ( null === $menu || false === $menu || '' === $menu || [] === $menu ) {
			return $out;
		}
		$out['has'] = true;
		$menu       = is_string( $menu ) ? self::unpack( $menu ) : $menu;
		$format     = is_array( $menu ) ? ( $menu['format'] ?? null ) : null;
		if ( ! is_array( $menu ) || ( null !== $format && ( ! is_array( $format ) || self::FORMAT_NAME !== ( $format['name'] ?? self::FORMAT_NAME ) ) ) ) {
			$out['problem'] = 'ame_unreadable';
			return $out;
		}
		if ( isset( $format['name'] ) ) {
			$out['format'] = (string) ( $format['version'] ?? '' );
			$out['ready']  = ! empty( $format['is_normalized'] );
			if ( version_compare( $out['format'], self::NEWEST_FORMAT ) > 0 ) {
				$out['problem'] = 'ame_too_new';
				return $out;
			}
		} elseif ( [] === array_filter( array_slice( $menu, 0, 10 ), static fn( $item ): bool => ! is_array( $item ) || ! array_key_exists( 'file', $item ) ) ) {
			$out['format'] = '4.0'; // 最早的格式：整份就是設定樹。
			$menu          = [ 'tree' => $menu ];
		} elseif ( array_key_exists( 'tree', $menu ) ) {
			$out['problem'] = 'ame_unreadable';
			return $out;
		}
		$tree = $menu['tree'] ?? [];
		if ( is_array( $tree ) && [] !== $tree && ! empty( $format['compressed'] ) ) {
			$common = is_array( $format['common'] ?? null ) ? $format['common'] : [];
			$tree   = is_array( $common['properties'] ?? null ) && is_array( $common['basic_defaults'] ?? null ) && is_array( $common['custom_item_defaults'] ?? null ) ? self::expand( $tree, $common, null ) : null;
		}
		if ( ! is_array( $tree ) || ! self::all_items( $tree ) ) {
			$out['problem'] = 'ame_unreadable';
			return $out;
		}
		$out['tree'] = $tree;
		$out['rest'] = array_diff_key( $menu, [ 'tree' => 1, 'format' => 1 ] );
		return $out;
	}

	/** 每一項與每一層子選單都是陣列。 @param array<int|string,mixed> $items */
	private static function all_items( array $items ): bool {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_array( $item['items'] ?? [] ) || ! is_array( $item['defaults'] ?? [] ) || ! self::all_items( $item['items'] ?? [] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 還原壓縮（includes/menu.php 的 decompress_list()）。
	 *
	 * @param array<int|string,mixed>            $items
	 * @param array<string,array<string,mixed>>  $common
	 * @param int|string|null                    $parent
	 * @return array<int|string,mixed>
	 */
	private static function expand( array $items, array $common, $parent ): array {
		$out = [];
		$at  = 0;
		foreach ( $items as $key => $item ) {
			$item = array_merge( $common['properties'], (array) $item );
			$base = array_merge( $common[ empty( $item['custom'] ) ? 'basic_defaults' : 'custom_item_defaults' ], (array) ( $item['defaults'] ?? [] ) );
			foreach ( str_split( (string) ( $item['f'] ?? '' ) ) as $flag ) {
				if ( 'i' === $flag ) {
					$item['position'] = $at;
				} elseif ( 'u' === $flag && isset( $base['file'] ) ) {
					$base['url'] = $base['file'];
				} elseif ( 't' === $flag && isset( $base['menu_title'] ) ) {
					$base['page_title'] = $base['menu_title'];
				} elseif ( 'p' === $flag && is_string( $parent ) ) {
					$base['parent'] = $parent;
				}
			}
			$item['defaults'] = $base;
			$item['items']    = self::expand( (array) ( $item['items'] ?? [] ), $common, $key );
			$out[ $key ]      = $item;
			$at++;
		}
		return $out;
	}

	/**
	 * 一項整理成固定的形狀（includes/menu-item.php 的 normalize()）。
	 *
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>
	 */
	private static function item( array $item, bool $pro, bool $ready ): array {
		$custom = ! empty( $item['custom'] );
		$base   = array_merge( $custom ? self::CUSTOM : self::BASIC, (array) ( $item['defaults'] ?? [] ) );
		$get    = static fn( string $field ) => $item[ $field ] ?? $base[ $field ] ?? null;

		$template = $custom ? '' : (string) $get( 'template_id' );
		if ( ! $custom && '' === $template ) {
			$file     = (string) ( $base['file'] ?? $item['file'] ?? '' );
			$file     = 0 === strpos( $file, 'customize.php?' ) ? remove_query_arg( 'return', $file ) : $file; // 每一頁的 return 都不同，它不算。
			$template = (string) ( $base['parent'] ?? $item['parent'] ?? '' ) . '>' . ( '' === $file ? '[ame-no-slug]' : $file );
		}
		if ( '' !== $template && isset( $item['file'] ) && (string) $item['file'] !== (string) ( $base['file'] ?? '' ) ) {
			$template = ''; // 店家改過網址：變成自訂連結。
		}
		if ( '' === $template ) {
			$plain = self::CUSTOM;
			foreach ( $base as $field => $value ) { // 跟自訂連結的預設值不同的，寫成這一項自己的值。
				if ( 'separator' !== $field && ! isset( $item[ $field ] ) && ( ! array_key_exists( $field, $plain ) || $value != $plain[ $field ] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- 它也是這樣比。
					$item[ $field ] = $value;
				}
			}
			$base = $plain;
		}
		$extra = (string) ( is_scalar( $item['extra_capability'] ?? null ) ? $item['extra_capability'] : '' );
		$extra = '0' === $extra ? '' : $extra;
		if ( ! $ready || '' !== $template ) {
			if ( '' === $extra ) { // 舊格式把「另外要有的能力」存在 access_level。整理過的自訂連結，它就照 access_level 當成需要的能力。
				$extra = isset( $item['access_level'] ) && is_scalar( $item['access_level'] ) ? (string) $item['access_level'] : (string) ( $base['extra_capability'] ?? '' );
			}
			unset( $item['access_level'] );
		}
		$grants = self::flags( $item['grant_access'] ?? null );
		foreach ( self::flags( $item['role_access'] ?? null ) as $role => $can ) {
			$grants[ 'role:' . $role ] = $can;
		}
		$fields = array_flip( self::FIELDS );
		$some   = static fn( array $from ): array => array_filter( array_replace( array_intersect_key( $fields, $from ), array_intersect_key( $from, $fields ) ), static fn( $value ): bool => null !== $value );
		$type   = empty( $item['separator'] ) ? ( 'heading' === ( $item['sub_type'] ?? '' ) ? 'heading' : 'item' ) : 'separator';
		$own    = '' !== $template;
		return [
			'type'              => $type,
			'template'          => $template,
			'special'           => self::special( $template, $item, $base ),
			'origin'            => $own ? (string) ( $base['parent'] ?? strstr( $template, '>', true ) ) : '',
			'file'              => (string) ( $own ? ( $base['file'] ?? '' ) : ( $item['file'] ?? '' ) ),
			'set'               => $some( $item ),
			'defaults'          => $some( $base ),
			'grant_access'      => $pro ? $grants : [],
			'hidden'            => ! empty( $item['hidden'] ),
			'hidden_from_actor' => $pro ? self::flags( $item['hidden_from_actor'] ?? null ) : [],
			'extra_capability'  => trim( $extra ),
			'restrict'          => ! empty( $item['restrict_access_to_items'] ),
			'items'             => self::by_position( array_map( static fn( $sub ): array => self::item( (array) $sub, $pro, $ready ), array_values( (array) ( $item['items'] ?? [] ) ) ) ),
		] + ( $pro || [] === $grants ? [] : [ 'had_grants' => true ] );
	}

	/** @param array<string,mixed> $item @param array<string,mixed> $base */
	private static function special( string $template, array $item, array $base ): string {
		if ( '>special:none' === $template ) {
			return 'unclickable';
		}
		if ( 0 === strpos( $template, '>special:' ) || ! empty( $item['embedded_page_id'] ) || ! empty( $base['embedded_page_id'] ) ) {
			return 'embedded';
		}
		return 'iframe' === ( $item['open_in'] ?? $base['open_in'] ?? '' ) ? 'framed' : '';
	}

	/** @param array<int,array<string,mixed>> $items @return array<int,array<string,mixed>> */
	private static function by_position( array $items ): array {
		$at = static fn( array $item ): float => (float) ( $item['set']['position'] ?? $item['defaults']['position'] ?? 0 );
		usort( $items, static fn( array $a, array $b ): int => $at( $a ) <=> $at( $b ) );
		return $items;
	}

	/** @param mixed $list @return array<string,bool> */
	private static function flags( $list ): array {
		return array_map( 'boolval', array_filter( is_array( $list ) ? $list : [], static fn( $value ): bool => is_scalar( $value ) ) );
	}

	/** @param array<string,mixed> $option @return array{mode:string,capability:string,user_id:int,hides_plugin_row:bool} */
	private static function limits( array $option ): array {
		$who  = (string) ( is_scalar( $option['plugin_access'] ?? null ) ? $option['plugin_access'] : '' );
		$who  = '' === $who ? 'manage_options' : $who;
		$mode = in_array( $who, [ 'manage_options', 'super_admin', 'specific_user' ], true ) ? $who : 'capability';
		return [
			'mode'             => $mode,
			'capability'       => 'capability' === $mode ? $who : '',
			'user_id'          => 'specific_user' === $mode ? (int) ( $option['allowed_user_id'] ?? 0 ) : 0,
			'hides_plugin_row' => ! empty( $option['plugins_page_allowed_user_id'] ),
		];
	}

	/** 值可能是 [ true, … ]，取第一格。 @param mixed $list @return array<string,array<string,bool>> */
	private static function granted( $list ): array {
		$out = [];
		foreach ( is_array( $list ) ? $list : [] as $actor => $caps ) {
			foreach ( is_array( $caps ) ? $caps : [] as $cap => $can ) {
				$out[ (string) $actor ][ (string) $cap ] = (bool) ( is_array( $can ) ? reset( $can ) : $can );
			}
		}
		return $out;
	}

	/** 存檔時算好的借出能力：第 2 格只有直接給的，第 3 格是全部。 @param mixed $list @return array{all:array,direct:array}|null */
	private static function lent_saved( $list ): ?array {
		return is_array( $list ) ? [ 'all' => self::granted( $list[3] ?? null ), 'direct' => self::granted( $list[2] ?? null ) ] : null;
	}

	/**
	 * 對誰藏整個側欄或工具列（false＝藏）。關掉的模組不算。
	 *
	 * @param mixed               $list
	 * @param array<string,mixed> $option
	 * @return array<string,array<string,bool>>
	 */
	private static function hides( $list, array $option ): array {
		$out = [];
		foreach ( [ 'adminMenu' => 'hide-admin-menu', 'toolbar' => 'hide-admin-bar', 'toolbarDashboard' => 'hide-admin-bar', 'toolbarFrontend' => 'hide-admin-bar' ] as $part => $module ) {
			$who = self::flags( is_array( $list ) ? ( $list[ $part ] ?? null ) : null );
			if ( [] !== $who && YSMenuEditorModules::is_on( $option, $module ) ) {
				$out[ $part ] = $who;
			}
		}
		return $out;
	}

	/** 側欄配色、選單樣式有沒有設過。 @param array<string,mixed> $rest */
	private static function has_styles( array $rest ): bool {
		return ! empty( $rest['color_presets'] ) || ! empty( $rest['menu_styles'] ) || ! empty( $rest['separators'] );
	}

	/**
	 * 分組標題的樣式：新格式換成舊的平面欄位。
	 *
	 * @param mixed $look
	 * @return array<string,mixed>
	 */
	private static function headings( $look ): array {
		if ( ! is_array( $look ) || ! array_key_exists( 'titles', $look ) ) {
			return is_array( $look ) ? $look : [];
		}
		$get = static function ( string $path ) use ( $look ) {
			$at = $look;
			foreach ( explode( '.', $path ) as $key ) {
				$at = is_array( $at ) ? ( $at[ $key ] ?? null ) : null;
			}
			return $at;
		};
		$text = $get( 'titles.colors.textBase' );
		$back = $get( 'containers.colors.backgroundBase' );
		$out  = [
			'fontSizeValue'       => $get( 'titles.font.size' ),
			'fontSizeUnit'        => $get( 'titles.font.sizeUnit' ),
			'fontWeight'          => $get( 'titles.font.weight' ),
			'textColorType'       => $text ? 'custom' : 'default',
			'textColor'           => $text,
			'backgroundColorType' => $back ? 'custom' : 'default',
			'backgroundColor'     => $back,
			'paddingType'         => $get( 'containers.paddingType' ),
			'collapsible'         => $get( 'collapsibleSections.enabled' ),
		];
		foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
			$out[ 'padding' . ucfirst( $side ) ] = $get( 'containers.padding.' . $side );
		}
		return $out;
	}

	/** 設定裡出現過的角色與帳號。 @param array<string,mixed> $source @return string[] */
	private static function actors( array $source ): array {
		$seen = [];
		$walk = static function ( array $items ) use ( &$walk, &$seen ): void {
			foreach ( $items as $item ) {
				$seen += $item['grant_access'] + $item['hidden_from_actor'];
				$walk( $item['items'] );
			}
		};
		$walk( $source['tree'] );
		$seen += $source['granted'] + ( $source['lent_saved']['all'] ?? [] ) + ( $source['lent_saved']['direct'] ?? [] );
		foreach ( $source['look']['hides'] as $who ) {
			$seen += $who;
		}
		foreach ( $source['modules'] as $module ) {
			foreach ( $module['data']['widgets'] ?? [] as $widget ) {
				$seen += $widget['grant'];
			}
			$seen += $module['data']['welcome'] ?? [];
		}
		$out = array_values( array_filter( array_map( 'strval', array_keys( $seen ) ), static fn( string $actor ): bool => 1 === preg_match( '/^(?:role|user|special):./', $actor ) ) );
		sort( $out );
		return $out;
	}
}
