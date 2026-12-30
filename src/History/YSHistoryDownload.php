<?php
/**
 * 後台的「匯出」送到瀏覽器（v1.13.0）。
 *
 * 先寫進暫存檔，全部寫完才送：中途出錯時可以回到畫面上說明，不會下載到半份檔案。
 * 幾十萬筆要寫一兩分鐘，主機的閘道這麼久等不到東西會中斷（常見是 60 秒），所以寫超過 WAIT 秒就改成邊寫邊送；
 * 這之後才出錯的，檔案最後一列會寫明沒有匯完；對方中途按取消就不再讀下去。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryDownload {

	private const WAIT = 10.0;

	/**
	 * @param array<string,mixed> $filters 見 YSHistoryStore::query()。
	 * @param string              $name    檔名。
	 * @param null|callable       $note    見 noter()。
	 * @return bool false＝失敗，而且什麼都還沒送出去，可以回到畫面上說明。true＝送完了，呼叫的人接著結束請求。
	 */
	public static function send( array $filters, string $name, ?callable $note = null ): bool {
		$file = tmpfile();
		if ( false === $file ) {
			return false;
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true ); // 對方取消時 PHP 會直接結束，來不及記下傳了幾筆：改成自己看對方還在不在
		}
		$note    = $note ?? self::noter();
		$start   = microtime( true );
		$sending = false;
		$here    = true;
		$rows    = 0;
		$done    = YSHistoryExport::write(
			$file,
			$filters,
			static function ( int $count ) use ( $file, $name, $note, $start, &$sending, &$here, &$rows ): bool {
				$rows = $count;
				if ( ! $sending && microtime( true ) - $start < self::WAIT ) {
					return true;
				}
				if ( ! $sending ) {
					$note( $count, false ); // 先記：主機等太久會直接中斷這個請求，之後就沒有機會了
					self::headers( $name, 0 );
					$sending = true;
				}
				$here = self::pass( $file );
				return $here;
			}
		);
		if ( $done < 0 && ! $sending ) {
			fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		if ( ! $sending ) {
			$note( $done, true );
			self::headers( $name, (int) ( fstat( $file )['size'] ?? 0 ) );
			self::pass( $file );
		} else {
			$here = $here && self::pass( $file );
			if ( $here && $done < 0 ) {
				echo '"' . str_replace( '"', '""', __( '沒有匯完：讀到一半出錯了。請縮小日期範圍，再匯出一次。', 'ys-admin-menu' ) ) . "\"\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV
			}
			$note( $done < 0 ? $rows : $done, $here && $done >= 0 );
		}
		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return true;
	}

	/**
	 * 記下是誰匯出的、匯出幾筆。要傳很久的會叫兩次：開始傳時（還沒傳完）與結束時，後一次改前一次那一筆。
	 *
	 * @return callable( int $rows, bool $whole ): void $whole＝整份都傳完了。
	 */
	public static function noter(): callable {
		$id    = uniqid( '', true );
		$again = false;
		return static function ( int $rows, bool $whole ) use ( $id, &$again ): void {
			YSHistory::record(
				[
					'source'       => 'security',
					'event'        => 'history_exported',
					'level'        => 'notice',
					'people'       => 'none',
					'text'         => __( '匯出操作歷史', 'ys-admin-menu' ),
					'args'         => [ 'rows' => $rows, 'part' => ! $whole ],
					'merge'        => 'export|' . $id,
					'merge_window' => YSHistory::MERGE_MAX,
					'chain'        => $id,
					'follow'       => $again,
					'force'        => true,
				]
			);
			YSHistory::flush();
			$again = true;
		};
	}

	/** @param int $size 0＝還不知道。 */
	private static function headers( string $name, int $size ): void {
		while ( ob_get_level() > 0 && @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, Generic.CodeAnalysis.EmptyStatement -- 有些外掛開著輸出緩衝，大檔案會先整份進記憶體
			continue;
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		if ( $size > 0 && ! ini_get( 'zlib.output_compression' ) ) {
			header( 'Content-Length: ' . $size );
		}
	}

	/** 把寫好的送出去，暫存檔清空接著寫。 @param resource $file @return bool 對方還在。 */
	private static function pass( $file ): bool {
		rewind( $file );
		fpassthru( $file );
		ftruncate( $file, 0 );
		rewind( $file );
		flush();
		return 0 === connection_aborted();
	}
}
