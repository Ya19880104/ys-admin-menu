<?php
/**
 * 把紀錄寫成 CSV（v1.13.0）：後台的「匯出」與每天的遠端備份共用。
 *
 * - 一列一列寫出去，不把整份留在記憶體：幾十萬列也只用固定的記憶體。
 * - 內容有一部分是別人打進來的（文章標題、瀏覽器字串…）。Excel 會把 = + - @ 開頭的格子當公式執行，所以先在前面加一個單引號。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryExport {

	/** 每寫幾列清一次這個請求的物件快取：各來源把代碼換成文字時會載入文章、使用者，不清的話會一直累積。 */
	private const FLUSH_EVERY = 2000;

	/** @return string[] 欄位標題。順序跟 cells() 一致。 */
	private static function header(): array {
		return [
			__( '時間', 'ys-admin-menu' ),
			__( '最後一次', 'ys-admin-menu' ),
			__( '次數', 'ys-admin-menu' ),
			__( '來源', 'ys-admin-menu' ),
			__( '做了什麼', 'ys-admin-menu' ),
			__( '重要程度', 'ys-admin-menu' ),
			__( '操作者', 'ys-admin-menu' ),
			__( '操作者編號', 'ys-admin-menu' ),
			__( '角色', 'ys-admin-menu' ),
			__( '從哪裡', 'ys-admin-menu' ),
			__( '位置', 'ys-admin-menu' ),
			__( '對象', 'ys-admin-menu' ),
			__( '對象類型', 'ys-admin-menu' ),
			__( '對象編號', 'ys-admin-menu' ),
			__( '變更內容', 'ys-admin-menu' ),
			'IP',
			__( '瀏覽器', 'ys-admin-menu' ),
			__( '事件代碼', 'ys-admin-menu' ),
			__( '紀錄編號', 'ys-admin-menu' ),
		];
	}

	private static function level( string $code ): string {
		return [ 'info' => __( '一般', 'ys-admin-menu' ), 'notice' => __( '留意', 'ys-admin-menu' ), 'warning' => __( '注意', 'ys-admin-menu' ) ][ $code ] ?? $code;
	}

	/**
	 * 寫成 CSV（UTF-8 加 BOM，Excel 可直接開；= + - @ 開頭的內容先處理，不會被當成公式）。
	 *
	 * @param resource            $stream  已經打開、可以寫的。
	 * @param array<string,mixed> $filters 見 YSHistoryStore::query()。
	 * @param null|callable       $tick    每寫 FLUSH_EVERY 列叫一次，收目前寫了幾列。可以把 $stream 裡的先拿走、清空；回 false＝不用再讀了。
	 * @return int 寫了幾列；讀到一半出錯回 -1，那份檔案不完整，不可以用。
	 */
	public static function write( $stream, array $filters, ?callable $tick = null ): int {
		if ( ! self::put( $stream, "\xEF\xBB\xBF" . self::line( self::header() ) ) ) {
			return -1;
		}
		$zone   = wp_timezone();
		$start  = time();
		$broken = false;
		$count  = 0;
		$left   = 0;
		$read   = YSHistoryStore::each(
			$filters,
			static function ( array $row ) use ( $stream, $zone, $start, $tick, &$broken, &$count, &$left ): bool {
				if ( 'history_exported' === $row['event'] && (int) $row['last_at'] >= $start && ! empty( $row['data']['args']['part'] ) ) {
					++$left; // 正在匯出的這一次：還沒有結果，不寫進自己的檔案
					return true;
				}
				if ( ! self::put( $stream, self::line( self::cells( $row, $zone ) ) ) ) {
					$broken = true; // 硬碟滿了之類：寫到一半的檔案不可以當成完整的。
					return false;
				}
				if ( 0 === ++$count % self::FLUSH_EVERY ) {
					self::free_memory();
					if ( null !== $tick ) {
						return false !== $tick( $count );
					}
				}
				return true;
			}
		);
		return $broken || $read < 0 || $read !== $count + $left ? -1 : $count;
	}

	/** @param resource $stream */
	private static function put( $stream, string $text ): bool {
		$left = strlen( $text );
		while ( $left > 0 ) {
			$sent = fwrite( $stream, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- 呼叫的人給的串流（下載或暫存檔）
			if ( false === $sent || 0 === $sent ) {
				return false;
			}
			$left -= $sent;
			$text  = $left > 0 ? substr( $text, $sent ) : '';
		}
		return true;
	}

	/** @param array<int,string> $cells */
	private static function line( array $cells ): string {
		$out = [];
		foreach ( $cells as $cell ) {
			$out[] = '"' . str_replace( '"', '""', self::safe( $cell ) ) . '"';
		}
		return implode( ',', $out ) . "\r\n";
	}

	/**
	 * 試算表看到這些開頭會當成公式：= + - @、Tab、換行，還有中日文版會認得的全形符號。純數字（例如 -5）照原樣。
	 */
	public static function safe( string $cell ): string {
		$cell = str_replace( [ "\r\n", "\r", "\0" ], [ "\n", "\n", '' ], $cell );
		if ( '' === $cell || 1 === preg_match( '/^[+-]?\d+(\.\d+)?$/D', $cell ) ) {
			return $cell;
		}
		// 比對不了（編碼壞掉）的也當成危險的處理。
		return 0 === preg_match( '/^[\s\x{00A0}\x{200B}\x{FEFF}]*[=+\-@＝＋－＠]|^[\t\n]/u', $cell ) ? $cell : "'" . $cell;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<int,string>
	 */
	private static function cells( array $row, \DateTimeZone $zone ): array {
		$told = YSHistoryText::describe( $row ); // 跟畫面上的「做了什麼」同一句
		return [
			self::time( (int) $row['created_at'], $zone ),
			self::time( (int) $row['last_at'], $zone ),
			(string) (int) $row['hits'],
			YSHistoryText::source_label( (string) $row['source'] ),
			$told['text'],
			self::level( (string) $row['level'] ),
			YSHistoryText::actor( $row ),
			(int) $row['actor_id'] > 0 ? (string) (int) $row['actor_id'] : '',
			YSHistoryText::role( (string) $row['actor_role'] ),
			YSHistoryText::origin( (string) $row['origin'] ),
			(string) $row['origin_label'],
			(string) $row['object_label'],
			(string) $row['object_type'],
			(string) $row['object_id'],
			self::details( (array) $row['data'], $told + [ 'known' => null !== YSHistoryText::source( (string) $row['source'] ) ] ),
			(string) $row['ip'],
			(string) $row['ua'],
			$row['source'] . '/' . $row['event'],
			(string) (int) $row['id'],
		];
	}

	private static function time( int $utc, \DateTimeZone $zone ): string {
		return $utc > 0 ? ( new \DateTimeImmutable( '@' . $utc ) )->setTimezone( $zone )->format( 'Y-m-d H:i:s' ) : '';
	}

	/**
	 * 前後差異：一個欄位一行。
	 *
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $told YSHistoryText::describe() 的結果，加上 known：是不是內建的來源。
	 */
	private static function details( array $data, array $told ): string {
		$lines = [];
		$names = $told['fields'];
		foreach ( $told['changes'] as $field => $pair ) {
			$pair    = is_array( $pair ) ? array_values( $pair ) : [ null, $pair ];
			$lines[] = self::field( $field, $names ) . '：' . YSHistoryText::value( $pair[0] ?? null ) . ' → ' . YSHistoryText::value( $pair[1] ?? null );
		}
		foreach ( (array) ( $data['fields'] ?? [] ) as $field ) {
			$lines[] = self::field( $field, $names ) . '：' . __( '已變更', 'ys-admin-menu' );
		}
		if ( ! empty( $data['more'] ) ) {
			/* translators: %d: number of fields */
			$lines[] = sprintf( __( '另外還有 %d 個欄位', 'ys-admin-menu' ), (int) $data['more'] );
		}
		foreach ( (array) ( $data['args'] ?? [] ) as $name => $value ) {
			if ( 'bulk' === $name ) {
				$lines[] = __( '同一次操作的其餘筆數合成這一筆', 'ys-admin-menu' );
				continue;
			}
			if ( in_array( $name, [ 'counted', 'batch' ], true ) || ( $told['known'] && ! in_array( $name, [ 'ips', 'via' ], true ) ) ) {
				continue; // 給畫面排句子用的記號；內建來源的其他資料都已經寫進「做了什麼」，再印只會是代碼
			}
			if ( 'ips' === $name && count( array_filter( (array) $value ) ) < 2 ) {
				continue; // 只有一個的話，「IP」那一欄就是它
			}
			$lines[] = self::field( $name, $names ) . '：' . ( is_array( $value ) ? implode( '、', array_map( [ YSHistoryText::class, 'value' ], $value ) ) : YSHistoryText::value( $value ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * @param int|string           $field
	 * @param array<string,string> $names
	 */
	private static function field( $field, array $names ): string {
		$name = $names[ $field ] ?? null;
		return is_string( $name ) && '' !== $name ? $name : ( [ 'ips' => __( '最近的 IP', 'ys-admin-menu' ), 'via' => __( '經由外掛', 'ys-admin-menu' ) ][ $field ] ?? (string) $field );
	}

	/** 只清這個請求記住的東西，不動共用的快取伺服器。 */
	private static function free_memory(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
