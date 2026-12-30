<?php
/**
 * 把一列紀錄寫成一句話時共用的小工具（v1.13.0）。只用這一列上已經有的資料，不查資料庫：一頁有 50 列。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

defined( 'ABSPATH' ) || exit;

final class YSSentence {

	/** 對象名稱加上「」；沒有名稱時寫編號，都沒有就空的。 @param array<string,mixed> $row */
	public static function object( array $row ): string {
		$name = trim( (string) ( $row['object_label'] ?? '' ) );
		if ( '' === $name ) {
			$id   = (string) ( $row['object_id'] ?? '' );
			$name = '' !== $id && ctype_digit( $id ) ? '#' . $id : '';
		}
		return '' === $name ? '' : '「' . $name . '」';
	}

	/** @param array<string,mixed> $row @return mixed */
	public static function arg( array $row, string $name, $default = '' ) {
		return $row['data']['args'][ $name ] ?? $default;
	}

	/** 這一列動到的欄位代碼。 @param array<string,mixed> $row @return string[] */
	public static function keys( array $row ): array {
		$data = (array) ( $row['data'] ?? [] );
		return array_map( 'strval', array_merge( array_keys( (array) ( $data['changes'] ?? [] ) ), array_values( array_filter( (array) ( $data['fields'] ?? [] ), 'is_scalar' ) ) ) );
	}

	/**
	 * 動到的欄位名稱，太多就寫前幾項加總數。
	 *
	 * @param array<string,mixed>  $row
	 * @param array<string,string> $labels 欄位代碼 => 名稱。
	 */
	private static function fields( array $row, array $labels, int $max = 3 ): string {
		$names = [];
		foreach ( self::keys( $row ) as $key ) {
			$names[] = $labels[ $key ] ?? $key;
		}
		$names = array_values( array_unique( $names ) );
		$total = count( $names ) + (int) ( $row['data']['more'] ?? 0 );
		$text  = implode( '、', array_slice( $names, 0, $max ) );
		/* translators: 1: field names, 2: number of fields */
		return $total > $max ? sprintf( __( '%1$s 等 %2$d 項', 'ys-admin-menu' ), $text, $total ) : $text;
	}

	/** 內容是長文字的欄位：一句話裡只寫名稱。 */
	private const LONG = [ 'post_content', 'post_excerpt', 'comment_content', 'description' ];

	/**
	 * 「修改某某：標題、內文」。只動到一個欄位、前後值又短的，直接寫「標題 從 A 改成 B」。
	 *
	 * @param array<string,mixed>  $row
	 * @param array<string,string> $labels 欄位代碼 => 名稱。
	 */
	public static function edited( string $what, array $row, array $labels ): string {
		$tail = self::one_change( $row, $labels );
		$tail = '' !== $tail ? $tail : self::fields( $row, $labels );
		return __( '修改', 'ys-admin-menu' ) . $what . ( '' === $tail ? '' : '：' . $tail );
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function one_change( array $row, array $labels ): string {
		$changes = (array) ( $row['data']['changes'] ?? [] );
		$key     = (string) array_key_first( $changes );
		if ( 1 !== count( $changes ) || [] !== (array) ( $row['data']['fields'] ?? [] ) || in_array( $key, self::LONG, true ) ) {
			return '';
		}
		$pair = $changes[ $key ];
		$old  = is_array( $pair ) && is_scalar( $pair[0] ?? null ) ? trim( (string) $pair[0] ) : '';
		$new  = is_array( $pair ) && is_scalar( $pair[1] ?? null ) ? trim( (string) $pair[1] ) : '';
		if ( max( strlen( $old ), strlen( $new ) ) > 90 || str_contains( $old . $new, "\n" ) || ( '' === $old && '' === $new ) ) {
			return '';
		}
		$name = $labels[ $key ] ?? $key;
		if ( in_array( $key, [ 'items_added', 'items_removed' ], true ) ) {
			return $name . ' ' . $old . $new; // 「加入項目 關於我們」。
		}
		if ( '' === $old ) {
			/* translators: 1: field, 2: new value */
			return sprintf( __( '%1$s 設成 %2$s', 'ys-admin-menu' ), $name, $new );
		}
		if ( '' === $new ) {
			/* translators: 1: field, 2: old value */
			return sprintf( __( '清空 %1$s（原本是 %2$s）', 'ys-admin-menu' ), $name, $old );
		}
		/* translators: 1: field, 2: old value, 3: new value */
		return sprintf( __( '%1$s 從 %2$s 改成 %3$s', 'ys-admin-menu' ), $name, $old, $new );
	}

	/** 只留這一列用得到的欄位名稱。 @param array<string,mixed> $row @param array<string,string> $labels @return array<string,string> */
	public static function used( array $row, array $labels ): array {
		return array_intersect_key( $labels, array_flip( self::keys( $row ) ) );
	}
}
