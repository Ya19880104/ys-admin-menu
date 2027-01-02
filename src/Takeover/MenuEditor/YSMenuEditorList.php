<?php
/**
 * v1.15.0：試算的結果（YSTakeoverPreview）→ 清單上的句子。純計算。
 *
 * 同樣那幾頁的人寫在同一行。側欄少掉的、側欄還在但打不開的、本來就不在側欄的分開寫：混在一起，店家會以為側欄少了一大堆。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Takeover\YSTakeoverPlugins;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorList {

	/** 側欄少掉的原因 => 清單上的代碼，照這個先後。 */
	private const NARROWER = [ 'lent_cap' => 'lent_cap', 'many_roles' => 'many_roles', 'same_page' => 'same_page', 'other' => 'narrower_other', 'manage' => 'narrower_manage' ];

	/** 側欄不同的地方：試算的鍵 => 清單上的代碼，照這個先後。 */
	private const LOOK = [ 'kept' => 'look_same_page_who', 'doubled' => 'look_double', 'headings' => 'look_no_heading', 'appears' => 'row_appears' ];

	/** 它已經停用、只剩設定時，原因不一樣的。 */
	private const LOOK_OFF = [ 'headings' => 'look_heading_off', 'appears' => 'row_added' ] + self::LOOK;

	/**
	 * @param array<string,mixed> $made    YSMenuEditorConverter::convert() 的結果。
	 * @param array<string,mixed> $seen    YSTakeoverPreview::run() 的結果。
	 * @param string[]            $leaving 這一輪會一起停用的其他工作：它們自己的頁本來就會不見，不列。
	 * @param bool                $runs    Admin Menu Editor 現在有沒有在跑。
	 * @return array{look:array<int,array>,narrower:array<int,array>,wider:array<int,array>}
	 */
	public static function from( array $made, array $seen, array $leaving = [], bool $runs = true ): array {
		$real = static fn( string $list ): array => array_values( array_filter( $seen[ $list ], static fn( array $diff ): bool => $diff['count'] > 0 && ! YSTakeoverPlugins::has_page( $leaving, $diff['id'] ) ) ); // 沒有人用的角色只看會不會變寬。
		$look = array_values( array_filter( $made['look'], static fn( array $line ): bool => 'look_same_page' !== $line['code'] ) ); // 試算知道是誰，用它的。
		foreach ( array_keys( self::LOOK ) as $list ) {
			$look = array_merge( $look, self::by_who( ( $runs ? self::LOOK : self::LOOK_OFF )[ $list ], $real( $list ) ) );
		}
		$look = array_merge( $look, self::folded( $real( 'folded' ) ) );
		if ( [] !== $seen['order_changed'] ) {
			$look[] = YSTakeoverText::line( 'look_order', [ 'who' => implode( '、', $seen['order_changed'] ) ], [], $seen['order_changed'] );
		}
		return [
			'look'     => array_merge( $look, self::by_who( 'look_sub_order', $real( 'subs_changed' ) ) ),
			'narrower' => array_merge( self::narrower( $real( 'narrower' ) ), $made['narrow'] ),
			'wider'    => self::by_who( 'would_widen', $seen['wider'] ),
		];
	}

	/** 變窄的。 @param array<int,array<string,mixed>> $diffs @return array<int,array> */
	private static function narrower( array $diffs ): array {
		$gone = [];
		$shut = [];
		$away = [];
		foreach ( $diffs as $diff ) {
			if ( 'url' !== $diff['what'] ) {
				$gone[ $diff['person'] . ' ' . $diff['id'] ] = $diff;
			}
		}
		foreach ( $diffs as $diff ) {
			if ( ! empty( $diff['still'] ) ) {
				$shut[] = $diff;
			} elseif ( ! isset( $gone[ $diff['person'] . ' ' . $diff['id'] ] ) ) {
				$away[] = $diff;
			}
		}
		$out = [];
		foreach ( self::NARROWER as $why => $code ) {
			$some = array_filter( $gone, static fn( array $diff ): bool => $why === $diff['why'] );
			if ( 'same_page' === $why ) { // 這一句寫的是哪一頁，一頁一行。
				foreach ( array_column( $some, 'title', 'id' ) as $id => $title ) {
					$who   = self::labels( array_filter( $some, static fn( array $diff ): bool => (string) $id === $diff['id'] ) );
					$out[] = YSTakeoverText::line( $code, [ 'title' => $title, 'who' => implode( '、', $who ) ], [], $who );
				}
				continue;
			}
			$out = array_merge( $out, self::by_who( $code, $some ) );
			if ( 'lent_cap' === $why && [] !== $some ) {
				$out[] = YSTakeoverText::line( 'lent_ways' );
			}
		}
		return array_merge( $out, self::by_who( 'narrower_shut', $shut ), self::by_who( 'narrower_url', $away ) );
	}

	/** 別的外掛自己收起來的：一個主選單一行。 @param array<int,array<string,mixed>> $diffs @return array<int,array> */
	private static function folded( array $diffs ): array {
		$out = [];
		foreach ( array_unique( array_column( $diffs, 'under' ) ) as $under ) {
			$some  = array_filter( $diffs, static fn( array $diff ): bool => $under === $diff['under'] );
			$pages = array_column( $some, 'title', 'id' );
			$out[] = YSTakeoverText::line( 'look_folded', [ 'title' => $under, 'n' => count( $pages ) ], array_values( array_unique( $pages ) ), self::labels( $some ) );
		}
		return $out;
	}

	/**
	 * 一行一組：同樣那幾頁的人放在一起。{who}＝人，{n}＝幾頁，細目是頁的名稱。
	 *
	 * @param array<int|string,array<string,mixed>> $diffs
	 * @return array<int,array>
	 */
	private static function by_who( string $code, array $diffs ): array {
		$pages = [];
		$names = [];
		foreach ( $diffs as $diff ) {
			$pages[ $diff['person'] ][ $diff['id'] ] = $diff['title'];
			$names[ $diff['person'] ]                = $diff['label'];
		}
		$groups = [];
		foreach ( $pages as $person => $list ) {
			ksort( $list );
			$groups[ implode( "\n", array_keys( $list ) ) ][] = $person;
		}
		$out = [];
		foreach ( $groups as $people ) {
			$list  = $pages[ $people[0] ];
			$who   = array_values( array_unique( array_map( static fn( $person ): string => $names[ $person ], $people ) ) );
			$out[] = YSTakeoverText::line( $code, [ 'who' => implode( '、', $who ), 'n' => count( $list ) ], 'narrower_manage' === $code ? [] : array_values( array_unique( $list ) ), $who );
		}
		return $out;
	}

	/** @param array<int|string,array<string,mixed>> $diffs @return string[] */
	private static function labels( array $diffs ): array {
		return array_values( array_unique( array_column( $diffs, 'label' ) ) );
	}
}
