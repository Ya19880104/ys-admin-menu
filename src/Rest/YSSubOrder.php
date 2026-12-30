<?php
/**
 * v1.13.0：「全部選單（含子選單）」分頁動過一組子選單時，沒列在頁面上的子選單（外掛停用中、這個帳號看不到）留在原本的位置。
 *
 * 動過的那一組，頁面把看得到的重編成 10、20、30…；沒列出來的還是舊的數字，看得到全部的帳號那裡，兩邊就一個隔一個交錯在一起。
 * 這裡把那一組照「原本的先後，加上這次搬動的」合起來，數字對不上就整組重編。左側選單的子選單同一個數字時照 WordPress 登記的先後，
 * 不能像頂層選單（YSTopOrder）那樣讓沒列出來的用前一個的數字。
 * 頁面替拖過、改過數字的列送 moved：兩個對調時，沒有它分不出動的是哪一個。
 *
 * @package YangSheep\AdminMenu\Rest
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Rest;

use YangSheep\AdminMenu\Menu\YSMenuRouter;

defined( 'ABSPATH' ) || exit;

final class YSSubOrder {

	/**
	 * @param array<int, mixed>        $rows      準備存的 ys_cart.items（沒列在頁面上的已經併回來）。
	 * @param array<int, mixed>        $submitted 這一頁送來的列。
	 * @param array<int|string, mixed> $stored    已存的列。
	 * @param array<int|string, mixed> $raw       這一頁送來的列，還沒清理的（moved 只在這裡，不存）。
	 * @return array<int, mixed>
	 */
	public static function settle( array $rows, array $submitted, array $stored, array $raw ): array {
		$listed = self::groups( $submitted );
		$before = self::groups( $stored );
		$sent   = self::groups( $raw );
		foreach ( self::groups( $rows ) as $parent => $all ) {
			$now    = array_intersect_key( $all, $listed[ $parent ] ?? [] );
			$absent = array_diff_key( $all, $now );
			$was    = self::with_new_titles( $before[ $parent ] ?? [], $all );
			if ( [] === $absent || ! self::changed( $now, $rows, $was, $stored ) ) {
				continue;
			}
			$moved = array_filter( $sent[ $parent ] ?? [], static fn( $i ): bool => ! empty( $raw[ $i ]['moved'] ) );
			$list  = self::weave( array_keys( $was ), array_keys( $now ), $absent, $moved );
			$last  = -1;
			foreach ( $list as $id ) {
				$order = (int) $rows[ $all[ $id ] ]['order'];
				if ( $order <= $last ) { // 數字沒有照這個先後才重編。
					foreach ( $list as $n => $each ) {
						$rows[ $all[ $each ] ]['order'] = ( $n + 1 ) * 10;
					}
					break;
				}
				$last = $order;
			}
		}
		return $rows;
	}

	/**
	 * 每個上層底下排過的子選單與子選單標題，照左側選單的先後（同一個數字時標題在前）。移到主選單的、「顯示在」別的上層的不在那一組裡。
	 *
	 * @param array<int|string, mixed> $rows
	 * @return array<string, array<string, int|string>> 上層 => [ 子選單或標題 => 它是第幾列 ]。
	 */
	private static function groups( array $rows ): array {
		$found = [];
		foreach ( $rows as $i => $row ) {
			$parent = is_array( $row ) && isset( $row['order'] ) && is_string( $row['parent_slug'] ?? null ) ? YSMenuRouter::slug_key( $row['parent_slug'] ) : '';
			$head   = ! empty( $row['separator'] );
			if ( '' !== $parent && ( $head || ( 'sub' === ( $row['level'] ?? '' ) && empty( $row['promote_to_top'] ) && empty( $row['display_parent'] ) ) ) ) {
				$found[ $parent ][] = [ (int) $row['order'], $head ? 0 : 1, $i ];
			}
		}
		$out = [];
		foreach ( $found as $parent => $list ) {
			usort( $list, static fn( array $a, array $b ): int => [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ] );
			$same = [];
			foreach ( $list as [ , $is_sub, $i ] ) {
				$name = $rows[ $i ][ $is_sub ? 'slug' : 'title' ] ?? null;
				if ( ! is_string( $name ) ) {
					continue;
				}
				$id = $is_sub ? 'sub:' . YSMenuRouter::slug_key( $name ) : 'head:' . wp_strip_all_tags( $name );
				if ( ! $is_sub ) {
					$same[ $id ] = ( $same[ $id ] ?? 0 ) + 1;
					$id         .= '#' . $same[ $id ];
				}
				$out[ (string) $parent ][ $id ] = $i;
			}
		}
		return $out;
	}

	/** 改過文字的標題還是原本那一個：設定裡少掉的標題，依序換成這次多出來的。 */
	private static function with_new_titles( array $was, array $all ): array {
		$heads = static fn( array $a, array $b ): array => array_values( array_filter( array_keys( array_diff_key( $a, $b ) ), static fn( $id ): bool => str_starts_with( (string) $id, 'head:' ) ) );
		$new   = $heads( $all, $was );
		$ids   = array_keys( $was );
		foreach ( $heads( $was, $all ) as $n => $old ) {
			if ( isset( $new[ $n ] ) ) {
				$ids[ (int) array_search( $old, $ids, true ) ] = $new[ $n ];
			}
		}
		return array_combine( $ids, $was );
	}

	/** 這一頁有沒有重排這一組：有第一次排的，或數字跟已存的不一樣。 */
	private static function changed( array $now, array $rows, array $was, array $stored ): bool {
		foreach ( $now as $id => $i ) {
			if ( ! isset( $was[ $id ] ) || (int) $stored[ $was[ $id ] ]['order'] !== (int) $rows[ $i ]['order'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 原本的先後（$was）加上這次搬動的（$now 是畫面上的先後，$moved 是頁面標的）：沒搬動的與沒列在頁面上的（$absent）照原本的，
	 * 搬動的放到畫面上排在它前面的那一個後面。那一個後面接著沒列出來的子選單時，標題與第一次有位置的（自己拖的除外）排在它們後面：
	 * 標題不把它們收進自己那一組；從沒排過的本來就在排過的後面。
	 *
	 * @return array<int, string>
	 */
	private static function weave( array $was, array $now, array $absent, array $moved ): array {
		$still = array_flip( self::still( $was, array_values( array_diff( $now, array_keys( $moved ) ) ) ) );
		$first = array_diff_key( array_flip( $now ), array_flip( $was ) );
		$list  = array_values( array_filter( $was, static fn( $id ): bool => isset( $still[ $id ] ) || isset( $absent[ $id ] ) ) );
		$above = null;
		foreach ( $now as $id ) {
			if ( ! isset( $still[ $id ] ) ) {
				$at   = null === $above ? 0 : (int) array_search( $above, $list, true ) + 1;
				$past = str_starts_with( $id, 'head:' ) || ( isset( $first[ $id ] ) && ! isset( $moved[ $id ] ) );
				while ( $past && isset( $list[ $at ], $absent[ $list[ $at ] ] ) ) {
					++$at;
				}
				array_splice( $list, $at, 0, [ $id ] );
			}
			$above = $id;
		}
		return $list;
	}

	/** 這次沒搬動的：畫面上的先後（$now）裡，彼此跟原本（$was）一樣先後的最長一串。 */
	private static function still( array $was, array $now ): array {
		$at   = array_flip( $was );
		$runs = []; // 以這一個結尾的最長一串。
		$best = [];
		foreach ( $now as $id ) {
			if ( ! isset( $at[ $id ] ) ) {
				continue;
			}
			$run = [];
			foreach ( $runs as $end => $list ) {
				if ( $at[ $end ] < $at[ $id ] && count( $list ) > count( $run ) ) {
					$run = $list;
				}
			}
			$run[]       = $id;
			$runs[ $id ] = $run;
			$best        = count( $run ) > count( $best ) ? $run : $best;
		}
		return $best;
	}
}
