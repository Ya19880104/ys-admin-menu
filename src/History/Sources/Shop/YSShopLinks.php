<?php
/**
 * 紀錄裡的對象還在不在、點過去是哪一頁（v1.13.0）。
 *
 * 一頁有幾十列，不可以每一列各查一次資料庫：畫面先把整頁交給 prime()，一種對象查一次。
 * 沒有先查過的（例如只看單獨一列）不給網址，畫面就只寫名稱。
 *
 * @package YangSheep\AdminMenu\History\Sources\Shop
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Shop;

defined( 'ABSPATH' ) || exit;

final class YSShopLinks {

	/** 種類 => [ 編號 => 這個對象的資料 ]。 @var array<string,array<int,array<string,string>>> */
	private static array $found = [];

	/**
	 * 一次查完某一種對象。
	 *
	 * @param string   $kind   種類（只當索引用）。
	 * @param int[]    $ids    要查的編號。
	 * @param string   $table  資料表（含前綴，由來源寫死，不接受外面傳進來的值）。
	 * @param string   $key    編號欄。
	 * @param string[] $fields 要一起帶回來的欄。
	 */
	public static function load( string $kind, array $ids, string $table, string $key, array $fields = [] ): void {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		self::$found[ $kind ] = self::$found[ $kind ] ?? [];
		$ids                  = array_values( array_diff( $ids, array_keys( self::$found[ $kind ] ) ) );
		if ( [] === $ids || ! is_object( $wpdb ) ) {
			return;
		}
		$columns = implode( ', ', array_merge( [ $key ], $fields ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$quiet = $wpdb->suppress_errors( true ); // 對應的外掛停用、資料表不在時，就當作沒有這個對象。
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名與欄名由來源寫死，編號全部是 %d
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM {$table} WHERE {$key} IN ( {$marks} )", $chunk ), ARRAY_A );
			$wpdb->suppress_errors( $quiet );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				self::$found[ $kind ][ (int) $row[ $key ] ] = array_map( 'strval', $row );
			}
		}
	}

	/** @return null|array<string,string> 還在就回那一列，不在或沒查過回 null。 */
	public static function get( string $kind, int $id ): ?array {
		return self::$found[ $kind ][ $id ] ?? null;
	}

	/** 清掉（測試用）。 */
	public static function reset(): void {
		self::$found = [];
	}

	/**
	 * 把一頁的列照對象種類分好。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<string,int[]>
	 */
	public static function ids( array $rows, string $source ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ( $row['source'] ?? '' ) === $source && (int) ( $row['object_id'] ?? 0 ) > 0 ) {
				$out[ (string) ( $row['object_type'] ?? '' ) ][] = (int) $row['object_id'];
			}
		}
		return $out;
	}
}
