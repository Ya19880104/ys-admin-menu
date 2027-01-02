<?php
/**
 * 寫一行到網站的錯誤紀錄（v1.14.0）。全部的地方都經過這裡，不直接叫 error_log()。
 *
 * 有的主機停用 error_log()，叫了會丟例外；紀錄寫不進去就算了，不可以把登入、存檔或整頁弄壞。
 *
 * @package YangSheep\AdminMenu
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu;

defined( 'ABSPATH' ) || exit;

final class YSErrorLog {

	public static function write( string $line ): void {
		try {
			error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 出錯的原因要留給站長查。
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
