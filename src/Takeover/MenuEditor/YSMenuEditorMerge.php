<?php
/**
 * v1.15.0：轉換的最後一段：併到我們現在的設定、過現有的清理、列成清單。純計算。
 *
 * 兩邊都有的選單：順序、名稱、圖示用 Admin Menu Editor 的（店家現在看到的就是它）；我們原有的限制全部留著，它的放在後面（也要過）。
 * 以前從它搬過來的規則先拿掉，重搬才不會越疊越多。清理時被丟掉的列要寫進清單，不可以不見了都沒說。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Rest\YSPermissionController;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorMerge {

	/** 清單的先後。值：n＝數量加細目，-＝只有數量，title＝名稱寫進句子，plain＝只有細目。 */
	private const LINES = [
		'moves' => [ 'moved_title' => 'n', 'moved_order' => '-', 'moved_heading' => 'n', 'moved_icon' => 'n', 'moved_copy' => 'n', 'moved_link' => 'n', 'moved_parent' => 'n', 'moved_hide' => 'n', 'moved_block' => 'n' ],
		'look'  => [ 'ame_no_menu' => 'plain', 'look_last' => 'title', 'look_line' => 'title', 'look_same_page' => 'title', 'look_role_list' => 'title', 'look_heading' => 'title' ],
		'lost'  => [ 'lost_line' => '-', 'lost_style' => 'plain', 'lost_frame' => 'plain', 'lost_deep' => 'plain', 'lost_link' => 'plain', 'lost_twin' => 'plain', 'lost_page' => 'plain', 'lost_orders' => 'plain', 'row_dropped' => 'plain' ],
		'stop'  => [ 'param_url' => 'title', 'too_many_rules' => 'title', 'rule_dropped' => 'plain' ],
	];

	/**
	 * @param array{native:array,subs:array,copies:array,links:array,defaults:array}|null $made  轉換出來的列；null＝選單設定不動。
	 * @param array<string,mixed>                                                         $other YSMenuEditorSettings::convert()。
	 * @param array<string,mixed>                                                         $base  我們現在的設定。
	 * @param array<string,array<int,string>>                                             $said  代碼 => 名稱。
	 * @param array<int,array>                                                            $trace
	 * @return array<string,mixed> YSMenuEditorConverter::convert() 的結果。
	 */
	public static function result( ?array $made, array $other, array $base, array $said, array $trace, YSMenuEditorAccess $who ): array {
		$config = null === $made ? null : self::config( $made, (array) ( $base['config'] ?? [] ), $said );
		$ours   = [ 'config' => $config, 'access' => $other['access'], 'dashboard_widgets' => $other['dashboard_widgets'], 'theme' => $other['theme'] ];
		$out    = [ 'ours' => $ours ];
		foreach ( [ 'moves', 'look', 'narrow', 'lost', 'stop' ] as $list ) {
			$out[ $list ] = array_merge( self::lines( self::LINES[ $list ] ?? [], $said ), $other[ $list ] );
		}
		if ( [] !== $who->missing() ) {
			$out['stop'][] = YSTakeoverText::line( 'actor_missing', [ 'n' => count( $who->missing() ) ], $who->missing() );
		}
		if ( [] !== $who->unknown() ) {
			$out['stop'][] = YSTakeoverText::line( 'cap_unknown', [ 'cap' => implode( '、', $who->unknown() ) ] );
		}
		return $out + [ 'trace' => $trace, 'hash' => self::hash( $ours ) ];
	}

	/** 內容的 sha256（鍵先排序）。 @param array<string,mixed> $value */
	public static function hash( array $value ): string {
		$sort = static function ( array $list ) use ( &$sort ): array {
			ksort( $list );
			return array_map( static fn( $item ) => is_array( $item ) ? $sort( $item ) : $item, $list );
		};
		return hash( 'sha256', serialize( $sort( $value ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 只拿來算雜湊。
	}

	/**
	 * @param array<string,string>            $codes
	 * @param array<string,array<int,string>> $said
	 * @return array<int,array>
	 */
	private static function lines( array $codes, array $said ): array {
		$out = [];
		foreach ( array_intersect_key( $codes, $said ) as $code => $kind ) {
			$count = count( $said[ $code ] );
			$names = array_values( array_unique( array_filter( $said[ $code ], static fn( string $name ): bool => '' !== $name ) ) );
			if ( 'title' === $kind ) { // 「A」、「B」…：名稱多的時候只寫前三個，全部放細目。
				$title = implode( '」、「', array_slice( $names, 0, 3 ) ) . ( count( $names ) > 3 ? '…' : '' );
				$out[] = YSTakeoverText::line( $code, [ 'title' => $title ], count( $names ) > 3 ? $names : [] );
			} else {
				$out[] = YSTakeoverText::line( $code, 'plain' === $kind ? [] : [ 'n' => $count ], '-' === $kind ? [] : $names );
			}
		}
		return $out;
	}

	// ───────── 併到現在的設定

	/**
	 * @param array{native:array,subs:array,copies:array,links:array,defaults:array} $made
	 * @param array<string,mixed>                                                    $base
	 * @param array<string,array<int,string>>                                        $said
	 * @return array<string,mixed>
	 */
	private static function config( array $made, array $base, array &$said ): array {
		unset( $base['schema_version'], $base['_meta'] );
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			$base[ $tab ]          = is_array( $base[ $tab ] ?? null ) ? $base[ $tab ] : [];
			$base[ $tab ]['items'] = array_map( [ self::class, 'without_ours' ], array_values( array_filter( (array) ( $base[ $tab ]['items'] ?? [] ), 'is_array' ) ) );
		}
		$names                        = array_column( array_merge( $made['native'], $made['subs'] ), '_name', 'slug' );
		$base['wp_native']['items']   = self::tops( $made['native'], $base['wp_native']['items'], $said );
		$base['ys_cart']['items']     = self::subs( $made['subs'], $base['ys_cart']['items'], $said );
		$base['user_overrides']     ??= [ 'items' => [] ];
		$copies                       = array_merge( $made['copies'], (array) ( $base['top_copies']['items'] ?? [] ) );
		$links                        = array_merge( $made['links'], (array) ( $base['custom_items']['items'] ?? [] ) );
		$clean                        = $base;
		$clean['wp_native']['items']  = YSPermissionController::sanitize_native_items( $base['wp_native']['items'] );
		$clean['ys_cart']['items']    = YSPermissionController::sanitize_ys_cart_items( $base['ys_cart']['items'] );
		if ( [] !== $copies ) {
			$clean['top_copies']['items'] = YSPermissionController::sanitize_top_copies( $copies );
		}
		if ( [] !== $links ) {
			$clean['custom_items']['items'] = YSPermissionController::sanitize_custom_items( $links );
		}
		$defaults = YSPermissionController::sanitize_defaults( $made['defaults'] + (array) ( $base['defaults'] ?? [] ) );
		if ( [] !== $defaults ) {
			$clean['defaults'] = $defaults;
		}
		$clean = YSMenuRouter::strip_invalid_url_match( YSMenuRouter::strip_invalid_cascade( $clean ) );

		// 清理時丟掉的：有限制的不能搬，其他的列出來。
		$row_id = static fn( array $row ): string => empty( $row['separator'] ) ? YSMenuRouter::slug_key( (string) ( $row['slug'] ?? '' ) ) . '|' . YSMenuRouter::slug_key( (string) ( $row['parent_slug'] ?? '' ) ) : '-' . wp_strip_all_tags( (string) ( $row['title'] ?? '' ) );
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( self::gone( $base[ $tab ]['items'], $clean[ $tab ]['items'], $row_id ) as $row ) {
				$said[ self::limits( $row ) ? 'rule_dropped' : 'row_dropped' ][] = (string) ( $names[ $row['slug'] ?? '' ] ?? $row['title'] ?? $row['slug'] ?? '' );
			}
			foreach ( self::weaker( $base[ $tab ]['items'], $clean[ $tab ]['items'], $row_id ) as $row ) {
				$said['rule_dropped'][] = (string) ( $names[ $row['slug'] ] ?? $row['slug'] );
			}
		}
		$copy_id = static fn( $row ): string => is_array( $row ) ? YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( (string) ( $row['slug'] ?? '' ), (string) ( $row['parent_slug'] ?? '' ) ) ) : '';
		foreach ( self::gone( self::unique( $copies, $copy_id ), $clean['top_copies']['items'] ?? [], $copy_id ) as $row ) {
			$said['row_dropped'][] = (string) ( $row['slug'] ?? '' );
		}
		$link_id = static fn( $row ): string => is_array( $row ) ? YSMenuRouter::slug_key( YSMenuRouter::sanitize_custom_url( (string) ( $row['url'] ?? '' ) ) ) : '';
		foreach ( self::gone( self::unique( $links, $link_id ), $clean['custom_items']['items'] ?? [], $link_id ) as $row ) {
			$said['row_dropped'][] = (string) ( $row['title'] ?? $row['url'] ?? '' );
		}
		return $clean;
	}

	/** 拿掉以前從它搬過來的規則。 @param array<string,mixed> $row @return array<string,mixed> */
	private static function without_ours( array $row ): array {
		if ( is_array( $row['access_also'] ?? null ) ) {
			$row['access_also'] = array_values( array_filter( $row['access_also'], static fn( $rule ): bool => is_array( $rule ) && YSMenuEditorConverter::RULE_SOURCE !== ( $rule['source'] ?? '' ) ) );
			if ( [] === $row['access_also'] ) {
				unset( $row['access_also'] );
			}
		}
		return $row;
	}

	/**
	 * 主選單：先後照它的；只有我們有的列（自訂連結、複製項、標題）接在原本前一項的後面。
	 *
	 * @param array<int,array<string,mixed>>  $new
	 * @param array<int,array<string,mixed>>  $old
	 * @param array<string,array<int,string>> $said
	 * @return array<int,array<string,mixed>>
	 */
	private static function tops( array $new, array $old, array &$said ): array {
		$id   = static fn( array $row ): string => empty( $row['separator'] ) ? YSMenuRouter::slug_key( (string) ( $row['slug'] ?? '' ) ) : '-' . ( $row['title'] ?? '' );
		$mine = [];
		foreach ( $old as $i => $row ) {
			$mine[ $id( $row ) ] ??= $i;
		}
		$list = [];
		$used = [];
		foreach ( $new as $row ) {
			$at = $mine[ $id( $row ) ] ?? null;
			if ( null !== $at ) {
				$used[ $at ] = true;
			}
			$list[] = empty( $row['separator'] ) ? self::row( $row, null === $at ? [] : $old[ $at ], $said ) : $row;
		}
		$rest = array_diff_key( $old, $used );
		$late = array_filter( $rest, static fn( array $row ): bool => ! array_key_exists( 'order', $row ) || array_key_exists( 'after', $row ) ); // 沒有順序值的只有規則；有 after 的照它自己的位置。
		$sort = $old;
		uasort( $sort, static fn( array $a, array $b ): int => ( $a['order'] ?? 0 ) <=> ( $b['order'] ?? 0 ) );
		$prev = null;
		foreach ( array_diff_key( $sort, $late ) as $i => $row ) {
			if ( isset( $rest[ $i ] ) ) {
				$ids = array_map( $id, $list );
				$at  = null === $prev ? 0 : (int) array_search( $prev, $ids, true ) + 1;
				array_splice( $list, $at, 0, [ $row ] );
			}
			$prev = $id( $row );
		}
		foreach ( $list as $i => $row ) {
			$list[ $i ]['order'] = 10 * ( $i + 1 );
		}
		return array_merge( $list, array_values( $late ) );
	}

	/**
	 * 子選單。
	 *
	 * @param array<int,array<string,mixed>>  $new
	 * @param array<int,array<string,mixed>>  $old
	 * @param array<string,array<int,string>> $said
	 * @return array<int,array<string,mixed>>
	 */
	private static function subs( array $new, array $old, array &$said ): array {
		$id   = static fn( array $row, bool $full ): string => empty( $row['separator'] )
			? YSMenuRouter::slug_key( (string) ( $row['slug'] ?? '' ) ) . ( $full ? '|' . ( $row['level'] ?? 'top' ) . '|' . YSMenuRouter::slug_key( (string) ( $row['parent_slug'] ?? '' ) ) : '' )
			: '-' . ( $row['title'] ?? '' ) . '|' . ( $row['parent_slug'] ?? '' );
		$mine = [];
		foreach ( $old as $i => $row ) {
			$mine[ $id( $row, true ) ]  ??= $i;
			$mine[ $id( $row, false ) ] ??= $i;
		}
		$out  = [];
		$used = [];
		foreach ( $new as $row ) {
			$at = $mine[ $id( $row, true ) ] ?? ( empty( $row['separator'] ) && null === $row['parent_slug'] && 'sub' === $row['level'] ? $mine[ $id( $row, false ) ] ?? null : null ); // 只有規則的列（沒有上層）掛在同一頁現有的列上。
			$at = null === $at || isset( $used[ $at ] ) ? null : $at;
			if ( null !== $at ) {
				$used[ $at ] = true;
			}
			$out[] = empty( $row['separator'] ) ? self::row( $row, null === $at ? [] : $old[ $at ], $said ) : $row;
		}
		return array_merge( $out, array_values( array_diff_key( $old, $used ) ) );
	}

	/**
	 * 一列：它的名稱、順序、位置，加上我們原有的限制與它的規則。
	 *
	 * @param array<string,mixed>             $new
	 * @param array<string,mixed>             $old
	 * @param array<string,array<int,string>> $said
	 * @return array<string,mixed>
	 */
	private static function row( array $new, array $old, array &$said ): array {
		$row = array_diff_key( $new, [ '_rules' => 1, '_name' => 1 ] );
		if ( [] !== $old ) {
			$keep = [ 'roles', 'hide', 'self_only_uid', 'access', 'access_cascade', 'url_match', 'access_also' ];
			if ( ! isset( $new['display_parent'] ) && empty( $new['promote_to_top'] ) ) { // 它沒有換位置的，照我們原本的。
				array_push( $keep, 'display_parent', 'promote_to_top' );
			}
			if ( 'sub' === ( $new['level'] ?? '' ) && null === $new['parent_slug'] ) {
				array_push( $keep, 'level', 'parent_slug' );
			}
			$row = array_replace( $old, array_filter( $row, static fn( $value ): bool => null !== $value ), array_intersect_key( $old, array_flip( $keep ) ) );
			if ( isset( $new['order'] ) ) {
				unset( $row['after'] );
			}
		}
		$also  = (array) ( $row['access_also'] ?? [] );
		$has   = array_map( [ YSMenuRouter::class, 'access_also_key' ], $also );
		$first = null === YSMenuRouter::sanitize_access( $row['access'] ?? null );
		if ( ! $first ) {
			$has[] = YSMenuRouter::access_rule_key( $row['access'], ! empty( $row['access_cascade'] ), 'subset' === ( $row['url_match'] ?? '' ) );
		}
		$first = $first && empty( $row['roles'] );
		foreach ( self::needed( $new['_rules'] ) as $rule ) {
			$lists = array_merge( array_values( $rule['access']['allow'] ), array_values( $rule['access']['deny'] ) );
			if ( max( array_map( 'count', $lists ) ) > YSMenuRouter::ACCESS_MAX_ENTRIES ) {
				$said['too_many_rules'][] = $new['_name'];
			}
			$key = YSMenuRouter::access_rule_key( $rule['access'], $rule['cascade'], $rule['url_match'] );
			if ( in_array( $key, $has, true ) ) {
				continue;
			}
			$has[]  = $key;
			$extras = ( $rule['url_match'] ? [ 'url_match' => 'subset' ] : [] );
			if ( $first ) {
				$row   = [ 'access' => $rule['access'] ] + ( $rule['cascade'] ? [ 'access_cascade' => true ] : [] ) + $extras + $row;
				$first = false;
			} else {
				$also[] = [ 'access' => $rule['access'], 'source' => YSMenuEditorConverter::RULE_SOURCE, 'at' => 0 ] + ( $rule['cascade'] ? [ 'cascade' => true ] : [] ) + $extras;
			}
		}
		if ( count( $also ) > YSMenuRouter::ACCESS_ALSO_MAX ) {
			$said['too_many_rules'][] = $new['_name'];
		}
		if ( [] !== $also ) {
			$row['access_also'] = $also;
		}
		return $row;
	}

	/**
	 * 已經有一條對所有人都藏（或都擋）的，同一種的其他規則不用再放。
	 *
	 * @param array<string,array{access:array,cascade:bool,url_match:bool}> $rules
	 * @return array<int,array{access:array,cascade:bool,url_match:bool}>
	 */
	private static function needed( array $rules ): array {
		$all = [];
		foreach ( $rules as $key => $rule ) {
			$access = $rule['access'];
			if ( 'deny' === $access['others'] && [] === $access['allow']['roles'] && [] === $access['allow']['users'] && ! $rule['url_match'] ) {
				$all[ $access['scope'] ] ??= $key;
			}
		}
		return array_values( array_filter( $rules, static fn( array $rule, string $key ): bool => $rule['cascade'] || $rule['url_match'] || ! isset( $all[ $rule['access']['scope'] ] ) || $all[ $rule['access']['scope'] ] === $key, ARRAY_FILTER_USE_BOTH ) );
	}

	// ───────── 清理前後比對

	/** @param array<int,mixed> $before @param array<int,mixed> $after @return array<int,mixed> 清理後不見的。 */
	private static function gone( array $before, array $after, callable $id ): array {
		$left = array_count_values( array_map( $id, $after ) );
		$out  = [];
		foreach ( $before as $row ) {
			$key = $id( $row );
			if ( ( $left[ $key ] ?? 0 ) > 0 ) {
				--$left[ $key ];
			} else {
				$out[] = $row;
			}
		}
		return $out;
	}

	/** 清理後規則變少的列。 @param array<int,array> $before @param array<int,array> $after @return array<int,array> */
	private static function weaker( array $before, array $after, callable $id ): array {
		$count = static fn( array $row ): int => ( null === YSMenuRouter::sanitize_access( $row['access'] ?? null ) ? ( empty( $row['roles'] ) ? 0 : 1 ) : 1 ) + count( (array) ( $row['access_also'] ?? [] ) );
		$left  = [];
		foreach ( $after as $row ) {
			$left[ $id( $row ) ][] = $count( $row );
		}
		return array_values( array_filter( $before, static function ( array $row ) use ( $id, $count, &$left ): bool {
			$key = $id( $row );
			if ( empty( $left[ $key ] ) ) { // 整列都不見了，gone() 會列。
				return false;
			}
			return array_shift( $left[ $key ] ) < min( $count( $row ), 1 + YSMenuRouter::ACCESS_ALSO_MAX );
		} ) );
	}

	/** @param array<int,mixed> $rows @return array<int,mixed> 同一個只留第一筆。 */
	private static function unique( array $rows, callable $id ): array {
		$seen = [];
		return array_values( array_filter( $rows, static function ( $row ) use ( $id, &$seen ): bool {
			$key          = $id( $row );
			$new          = '' === $key || ! isset( $seen[ $key ] );
			$seen[ $key ] = true;
			return $new;
		} ) );
	}

	/** 這一列有沒有限制誰。 @param array<string,mixed> $row */
	private static function limits( array $row ): bool {
		return isset( $row['access'] ) || ! empty( $row['access_also'] ) || ! empty( $row['roles'] ) || ! empty( $row['hide'] ) || ! empty( $row['self_only_uid'] );
	}
}
