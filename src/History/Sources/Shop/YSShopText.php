<?php
/**
 * 把一列紀錄換成看得懂的一句話（v1.13.0）：WooCommerce 與 YS CART 共用的部分。
 *
 * 只在畫面、匯出時用；記錄當下只存代碼與內容。
 *
 * @package YangSheep\AdminMenu\History\Sources\Shop
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Shop;

use YangSheep\AdminMenu\History\YSHistoryContext;

defined( 'ABSPATH' ) || exit;

final class YSShopText {

	/** 一句話裡最多列幾個欄位名稱。 */
	private const NAMES = 5;

	/** 前後值超過這個長度就不寫進句子，展開才看。 */
	private const INLINE = 40;

	/** @param array<string,mixed> $row @return array<string,array{0:mixed,1:mixed}> */
	public static function changes( array $row ): array {
		return is_array( $row['data']['changes'] ?? null ) ? $row['data']['changes'] : [];
	}

	/** @param array<string,mixed> $row @return string[] 只記了名稱的欄位。 */
	public static function hidden( array $row ): array {
		return array_values( array_filter( (array) ( $row['data']['fields'] ?? [] ), 'is_string' ) );
	}

	/** @param array<string,mixed> $row @return mixed */
	public static function arg( array $row, string $name, $fallback = '' ) {
		return $row['data']['args'][ $name ] ?? $fallback;
	}

	/**
	 * 改了哪些欄位的一句話，加上畫前後對照要的名稱與內容。
	 *
	 * @param array<string,mixed>            $row
	 * @param callable(string):string        $name  欄位代碼 → 欄位名稱。
	 * @param callable(string,mixed):string  $value 欄位代碼與存下來的值 → 看得懂的值。
	 * @param string                         $empty 沒有任何欄位時的句子。
	 * @return array{text:string,fields:array<string,string>,changes:array<string,array{0:string,1:string}>}
	 */
	public static function edited( array $row, callable $name, callable $value, string $empty = '修改內容' ): array {
		$names   = [];
		$changes = [];
		foreach ( self::changes( $row ) as $field => $pair ) {
			$field             = (string) $field;
			$names[ $field ]   = $name( $field );
			$changes[ $field ] = [ $value( $field, $pair[0] ?? null ), $value( $field, $pair[1] ?? null ) ];
		}
		$shown = $names;
		foreach ( self::hidden( $row ) as $field ) {
			$names[ $field ] = $name( $field );
		}
		$labels = array_values( array_unique( array_filter( $names ) ) );

		if ( [] === $labels ) {
			$text = $empty;
		} elseif ( 1 === count( $names ) && 1 === count( $shown ) ) {
			$field = (string) array_key_first( $shown );
			$text  = self::sentence( $shown[ $field ], $changes[ $field ][0], $changes[ $field ][1] );
		} else {
			$text = '改了 ' . implode( '、', array_slice( $labels, 0, self::NAMES ) );
			if ( count( $labels ) > self::NAMES ) {
				$text .= ' 等 ' . count( $labels ) . ' 項';
			}
		}
		return [
			'text'    => $text,
			'fields'  => $names,
			'changes' => $changes,
		];
	}

	/** 一個欄位的前後。 */
	public static function sentence( string $label, string $old, string $new ): string {
		if ( self::is_long( $old ) || self::is_long( $new ) ) {
			return '改了 ' . $label;
		}
		if ( '' === $old && '' === $new ) {
			return '改了 ' . $label;
		}
		if ( '' === $old ) {
			return '把 ' . $label . ' 設成 ' . $new;
		}
		if ( '' === $new ) {
			return '清掉 ' . $label . '（原本是 ' . $old . '）';
		}
		return '把 ' . $label . ' 從 ' . $old . ' 改成 ' . $new;
	}

	/** 存下來的值換成文字，沒有特別規則時用。 @param mixed $value */
	public static function plain( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '是' : '否';
		}
		return is_scalar( $value ) ? trim( (string) $value ) : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** 開關：yes／1／on 是開啟。 @param mixed $value */
	public static function on_off( $value ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		return in_array( $value, [ true, 1, '1', 'yes', 'on', 'true' ], true ) ? '開啟' : '關閉';
	}

	/** 把多個名稱接成一行，太多時寫總數。 @param array<int|string,mixed> $items */
	public static function listing( array $items, int $max = 10 ): string {
		$items = array_values( array_filter( array_map( [ self::class, 'plain' ], $items ), static fn( string $item ): bool => '' !== $item ) );
		$text  = implode( '、', array_slice( $items, 0, $max ) );
		return count( $items ) > $max ? $text . ' 等 ' . count( $items ) . ' 個' : $text;
	}

	/** 網站時區的日期時間。 @param mixed $value */
	public static function moment( $value ): string {
		if ( $value instanceof \DateTimeInterface ) {
			return (string) wp_date( 'Y-m-d H:i', $value->getTimestamp() );
		}
		if ( is_int( $value ) && $value > 0 ) {
			return (string) wp_date( 'Y-m-d H:i', $value );
		}
		return is_string( $value ) ? $value : '';
	}

	/** 給人看的對象名稱：沒有名稱時用編號。 */
	public static function titled( string $title, string $kind, int $id ): string {
		$title = trim( wp_strip_all_tags( $title ) );
		return '' !== $title ? YSHistoryContext::cut( $title, 150 ) : $kind . ' #' . $id;
	}

	/** 句子裡的對象：「商品 上衣」；沒有名稱、已經用編號代替的是「商品 #5」，不再寫一次「商品」。 */
	public static function of( string $kind, string $label ): string {
		return str_starts_with( $label, $kind . ' #' ) ? $label : rtrim( $kind . ' ' . $label );
	}

	private static function is_long( string $text ): bool {
		return ( function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text ) ) > self::INLINE || str_contains( $text, "\n" );
	}
}
