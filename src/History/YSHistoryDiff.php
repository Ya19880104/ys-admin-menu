<?php
/**
 * 前後差異（v1.13.0）：各來源共用，算出「哪些欄位變了、從什麼變成什麼」。只算，不遮蔽、不寫入。
 *
 * 比的是「看起來一不一樣」：WordPress 存檔常把數字變成文字、把空的變成 null，那些不算有變。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryDiff {

	/** 往下比幾層。再深的整個當成一個值。 */
	private const DEPTH = 3;

	/** 一次最多列幾個欄位。 */
	private const LIMIT = 200;

	/** 算指紋時最多往下幾層：物件會互相參照，不設上限就停不下來。 */
	private const MARK_DEPTH = 12;

	/** 算指紋時超過這麼長的一段先換成 md5：同一個物件從好幾個地方連過來時，文字才不會越來越長。 */
	private const MARK_TEXT = 200;

	/** 算指紋時走過的物件：在第幾層遇到、結果是什麼（null＝還在往下走）。 @var array<int,array{0:int,1:null|string}> */
	private static array $walked = [];

	/** 物件互相參照時，往下找是哪一欄變了，每一欄都要把整個再看一次：估計要看超過這麼多項，就不往下找，整個算一項。 */
	private const STEPS_MAX = 200000;

	/** 算指紋看過幾項；有沒有遇到互相參照的物件。 */
	private static int $steps   = 0;
	private static bool $linked = false;

	/** 長文字的變動處前面留幾個字，看得出是哪一段。 */
	private const LEAD = 40;

	/**
	 * 兩份設定的差異：欄位（用 . 連接各層）=> [ 舊, 新 ]。沒有這個欄位時那一邊是 null。
	 * 只有型別不同、看起來一樣的（'1' 與 1、'' 與 null）不算有變：WordPress 存檔常把數字變成文字。
	 *
	 * @param mixed $old
	 * @param mixed $new
	 * @return array<string,array{0:mixed,1:mixed}>
	 */
	public static function fields( $old, $new, string $name = 'value' ): array {
		$out = [];
		self::walk( $old, $new, $name, 0, $out );
		return $out;
	}

	/**
	 * 長文字：只留有變動的那一段（前後各多留一點），不存全文。
	 *
	 * @return array{0:string,1:string} 兩邊一樣時都是空字串。
	 */
	public static function text( string $old, string $new, int $max = YSHistoryMask::LONG_MAX ): array {
		$old = str_replace( "\r\n", "\n", $old );
		$new = str_replace( "\r\n", "\n", $new );
		if ( $old === $new ) {
			return [ '', '' ];
		}
		$a    = explode( "\n", $old );
		$b    = explode( "\n", $new );
		$min  = min( count( $a ), count( $b ) );
		$head = 0;
		while ( $head < $min && $a[ $head ] === $b[ $head ] ) {
			++$head;
		}
		$tail = 0;
		while ( $tail < $min - $head && $a[ count( $a ) - 1 - $tail ] === $b[ count( $b ) - 1 - $tail ] ) {
			++$tail;
		}
		$part = static function ( array $lines ) use ( $head, $tail ): string {
			return trim( implode( "\n", array_slice( $lines, $head, count( $lines ) - $head - $tail ) ) );
		};
		$a    = $part( $a );
		$b    = $part( $b );
		$skip = 0;
		if ( max( mb_strlen( $a, 'UTF-8' ), mb_strlen( $b, 'UTF-8' ) ) > $max ) {
			// 一整段只有一行時（很多編輯器這樣存），從真的不一樣的地方附近開始留，不然兩邊截完看起來一樣。
			$skip = max( 0, self::common_prefix( $a, $b ) - self::LEAD );
		}
		$room = max( 1, $max - 2 ); // 前後的刪節號也算在上限裡
		$cut  = static function ( string $text ) use ( $head, $tail, $skip, $room ): string {
			$text = $skip > 0 ? mb_substr( $text, $skip, null, 'UTF-8' ) : $text;
			$kept = YSHistoryContext::cut( $text, $room );
			if ( '' === $kept ) {
				return '';
			}
			return ( $head > 0 || $skip > 0 ? '…' : '' ) . $kept . ( $kept !== $text || $tail > 0 ? '…' : '' );
		};
		return [ $cut( $a ), $cut( $b ) ];
	}

	/** 兩個值看起來是不是一樣。 @param mixed $a @param mixed $b */
	public static function same( $a, $b ): bool {
		return ( is_scalar( $a ) && $a === $b ) || self::canonical( $a ) === self::canonical( $b );
	}

	/** 一個值的指紋：看起來一樣的值，指紋一樣。遮蔽之後看不出原值，合併同一個請求裡的兩次修改時靠它判斷有沒有改回來。 @param mixed $value */
	public static function mark( $value ): string {
		return md5( self::canonical( $value ) );
	}

	/**
	 * 換成一段可以直接比對的文字。
	 * 是非：true＝'1'，false、null、空陣列＝''；數字去掉尾巴的 0（100.00＝100），開頭是 0 的編號與 1e3 這種寫法照原文；
	 * 陣列比內容不比順序，值是空的欄位等於沒有這個欄位。
	 *
	 * @param mixed $value
	 */
	private static function canonical( $value, int $depth = 0 ): string {
		if ( 0 === $depth ) {
			self::$walked = [];
		}
		++self::$steps;
		if ( null === $value || is_bool( $value ) ) {
			return true === $value ? '1' : '';
		}
		if ( is_float( $value ) ) {
			$value = is_finite( $value ) ? sprintf( '%.9F', $value ) : (string) $value;
		}
		if ( is_scalar( $value ) ) {
			$text = (string) $value;
			if ( 1 === preg_match( '/^-?(0|[1-9]\d*)(\.\d+)?$/D', $text ) ) {
				$text = str_contains( $text, '.' ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;
				return '-0' === $text ? '0' : $text;
			}
			return $text;
		}
		if ( $value instanceof \DateTimeInterface ) {
			return '@' . $value->getTimestamp();
		}
		if ( is_object( $value ) ) {
			// 物件會互相參照：再遇到同一個就用上次的結果；遇到的是上層自己，就寫隔幾層。上次在比較深的地方遇到的話，內容可能被截掉，要重看一次。
			$id             = spl_object_id( $value );
			[ $at, $text ] = self::$walked[ $id ] ?? [ PHP_INT_MAX, '' ];
			self::$linked  = self::$linked || isset( self::$walked[ $id ] );
			if ( null === $text ) {
				return '&' . ( $depth - $at );
			}
			if ( $depth >= $at ) {
				return $text;
			}
			self::$walked[ $id ] = [ $depth, null ];
			$text                = self::canonical_list( get_object_vars( $value ), $depth );
			self::$walked[ $id ] = [ $depth, $text ];
			return $text;
		}
		return is_array( $value ) ? self::canonical_list( $value, $depth ) : '';
	}

	/** @param array<mixed> $value */
	private static function canonical_list( array $value, int $depth ): string {
		if ( $depth >= self::MARK_DEPTH ) {
			return '…';
		}
		$parts = [];
		foreach ( $value as $key => $item ) {
			$text = self::canonical( $item, $depth + 1 );
			if ( '' !== $text ) {
				$parts[ $key ] = $text;
			}
		}
		if ( [] === $parts ) {
			return '';
		}
		ksort( $parts );
		$text = serialize( $parts ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只在記憶體裡比對，不存也不還原
		return strlen( $text ) > self::MARK_TEXT ? md5( $text ) : $text;
	}

	/** 兩段文字開頭有幾個字一樣。 */
	private static function common_prefix( string $a, string $b ): int {
		// 位元組逐一比較，再退到完整的字：比逐字切開快很多。
		$same = strspn( $a ^ $b, "\0" );
		while ( $same > 0 && $same < strlen( $a ) && 0x80 === ( ord( $a[ $same ] ) & 0xC0 ) ) {
			--$same;
		}
		return mb_strlen( substr( $a, 0, $same ), 'UTF-8' );
	}

	/**
	 * @param mixed                                $old
	 * @param mixed                                $new
	 * @param array<string,array{0:mixed,1:mixed}> $out
	 */
	private static function walk( $old, $new, string $path, int $depth, array &$out ): void {
		self::$steps  = 0;
		self::$linked = false;
		if ( count( $out ) >= self::LIMIT || self::same( $old, $new ) ) {
			return;
		}
		$cost = self::$linked ? self::$steps : 0;
		$old = $old instanceof \stdClass ? (array) $old : $old;
		$new = $new instanceof \stdClass ? (array) $new : $new;
		$both = ( is_array( $old ) || null === $old || '' === $old || false === $old ) && ( is_array( $new ) || null === $new || '' === $new || false === $new )
			&& ( is_array( $old ) || is_array( $new ) );
		$a = is_array( $old ) ? $old : [];
		$b = is_array( $new ) ? $new : [];
		if ( $both && $depth < self::DEPTH && $cost * count( $a + $b ) < self::STEPS_MAX && ! self::is_plain_list( $old, $new ) ) {
			foreach ( array_keys( $a + $b ) as $key ) {
				self::walk( $a[ $key ] ?? null, $b[ $key ] ?? null, 0 === $depth && 'value' === $path ? (string) $key : $path . '.' . $key, $depth + 1, $out );
			}
			return;
		}
		$out[ $path ] = [ $old, $new ];
	}

	/** 單純的清單（例如勾選了哪幾項）整個一起看，不拆成第幾項。 @param mixed $old @param mixed $new */
	private static function is_plain_list( $old, $new ): bool {
		foreach ( [ $old, $new ] as $list ) {
			if ( ! is_array( $list ) ) {
				continue;
			}
			if ( [] !== $list && array_keys( $list ) !== range( 0, count( $list ) - 1 ) ) {
				return false;
			}
			foreach ( $list as $item ) {
				if ( is_array( $item ) || is_object( $item ) ) {
					return false;
				}
			}
		}
		return true;
	}
}
