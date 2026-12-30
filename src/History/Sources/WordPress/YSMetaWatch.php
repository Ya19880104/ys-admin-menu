<?php
/**
 * 自訂欄位有沒有真的變（v1.13.0）：第一次被改之前記下原值，最後再比一次。
 *
 * 很多外掛存檔時會先刪掉全部欄位再寫回一樣的值，直接照「有寫入」來記，每次存檔都會多出一堆沒變的欄位。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

defined( 'ABSPATH' ) || exit;

final class YSMetaWatch {

	/** 原值（資料庫裡的原字串）。 @var array<string,array<string,string[]>> */
	private static array $old = [];

	/** 在寫入之前呼叫。 @param string $type post、term、user。 */
	public static function note( string $type, int $id, string $key ): void {
		$slot = $type . '|' . $id;
		if ( $id > 0 && '' !== $key && ! isset( self::$old[ $slot ][ $key ] ) ) {
			self::$old[ $slot ][ $key ] = self::raw( $type, $id, $key );
		}
	}

	/**
	 * 真的變了的欄位，取走之後從頭算起。
	 *
	 * @return array<string,array{0:string[],1:string[]}> 欄位 => [ 原值, 現在的值 ]。
	 */
	public static function take( string $type, int $id ): array {
		$slot = $type . '|' . $id;
		$out  = [];
		foreach ( self::$old[ $slot ] ?? [] as $key => $old ) {
			$new = self::raw( $type, $id, (string) $key );
			if ( self::filled( $old ) !== self::filled( $new ) ) {
				$out[ (string) $key ] = [ $old, $new ];
			}
		}
		unset( self::$old[ $slot ] );
		return $out;
	}

	public static function has( string $type, int $id ): bool {
		return ! empty( self::$old[ $type . '|' . $id ] );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$old = [];
	}

	/** @return string[] */
	private static function raw( string $type, int $id, string $key ): array {
		$all = wp_cache_get( $id, $type . '_meta' );
		if ( ! is_array( $all ) ) {
			$loaded = update_meta_cache( $type, [ $id ] );
			$all    = is_array( $loaded ) ? (array) ( $loaded[ $id ] ?? [] ) : [];
		}
		return array_values( array_map( 'strval', array_filter( (array) ( $all[ $key ] ?? [] ), 'is_scalar' ) ) );
	}

	/** 沒有這個欄位、空的、頁面範本選「預設」，看起來都一樣。 @param string[] $values @return string[] */
	private static function filled( array $values ): array {
		return array_values( array_diff( $values, [ '', 'default', 'a:0:{}' ] ) );
	}
}
