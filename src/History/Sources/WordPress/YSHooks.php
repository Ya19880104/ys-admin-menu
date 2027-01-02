<?php
/**
 * 掛 hook 的統一入口（v1.13.0）：WordPress 與登入安全兩個來源都用這裡掛。
 *
 * - 類別用到時才載入：前台訪客瀏覽時只登記，不讀那十幾個檔案。
 * - 每一個都包起來：記錄途中出任何錯，都不可以讓使用者正在做的事失敗，只寫一行錯誤紀錄。
 * - 掛在 filter 上時一律把原本的值傳回去，只看不改。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSHooks {

	/**
	 * @param class-string $class
	 * @param array<int,array{0:string,1:string,2:int,3?:int}> $hooks [ hook 名稱, 方法, 收幾個參數, 優先順序（不給＝10） ]。
	 */
	public static function add( string $class, array $hooks ): void {
		foreach ( $hooks as $hook ) {
			$method = $hook[1];
			add_filter(
				$hook[0],
				static function ( ...$args ) use ( $class, $method ) {
					try {
						$class::$method( ...$args );
					} catch ( \Throwable $e ) {
						YSHistory::note_trouble( $e );
					}
					return $args[0] ?? null;
				},
				$hook[3] ?? 10,
				$hook[2]
			);
		}
	}

	/**
	 * 是不是只是打開頁面（沒有送出任何東西）。這時候發生的修改是程式自己做的，不是打開頁面的人做的。
	 */
	public static function is_just_viewing(): bool {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : '';
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return false;
		}
		if ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
			return false; // REST 會照這個標頭當成 PUT、POST 處理。
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 只看有沒有帶，不拿來做事。
		foreach ( [ 'action', 'adminhash', 'newuseremail', '_method' ] as $name ) {
			if ( isset( $_GET[ $name ] ) ) {
				return false;
			}
		}
		foreach ( array_keys( $_GET ) as $name ) {
			if ( false !== stripos( (string) $name, 'nonce' ) ) {
				return false; // 各外掛的驗證碼名稱不一樣：_wpnonce、_feature_nonce、wc-helper-nonce。
			}
		}
		// phpcs:enable
		return true;
	}

	/** 是不是在編輯資料的地方（後台、REST、命令列、XML-RPC）。前台訪客瀏覽時外掛自己寫的東西（瀏覽次數）不看。 */
	public static function is_editing(): bool {
		return is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}

	/** 目前這個 admin-ajax 請求的動作代號。 */
	public static function ajax_action(): string {
		if ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) {
			return '';
		}
		$action = $_REQUEST['action'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷是哪個動作
		return is_string( $action ) ? $action : '';
	}
}
