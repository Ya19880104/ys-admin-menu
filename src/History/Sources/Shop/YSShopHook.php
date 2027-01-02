<?php
/**
 * 商店來源掛 hook 的方式（v1.13.0）：WooCommerce 與 YS CART 共用。
 *
 * 這些 hook 有的在結帳、付款通知、資料庫交易途中觸發，所以每一個都包一層：
 * - 我們這邊出任何錯都只寫一行錯誤紀錄，不可以讓結帳或存檔失敗。
 * - 我們為了組文字查過的資料庫，查完把 $wpdb 的狀態放回去：呼叫的人可能下一行就要讀 insert_id 或 last_error。
 *
 * @package YangSheep\AdminMenu\History\Sources\Shop
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Shop;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSShopHook {

	private const DB_STATE = [ 'insert_id', 'last_error', 'last_query', 'last_result', 'num_rows', 'rows_affected' ];

	/** 掛在事件上。 */
	public static function on( string $hook, callable $fn, int $priority = 10, int $args = 1 ): void {
		add_action(
			$hook,
			static function ( ...$given ) use ( $fn ): void {
				self::quietly( $fn, $given );
			},
			$priority,
			$args
		);
	}

	/** 掛在過濾器上，只看不改：原本的值照樣還回去。 */
	public static function watch( string $hook, callable $fn, int $priority = 10, int $args = 1 ): void {
		add_filter(
			$hook,
			static function ( ...$given ) use ( $fn ) {
				self::quietly( $fn, $given );
				return $given[0] ?? null;
			},
			$priority,
			$args
		);
	}

	/** @param array<int,mixed> $given */
	private static function quietly( callable $fn, array $given ): void {
		global $wpdb;
		$keep = [];
		if ( is_object( $wpdb ) ) {
			foreach ( self::DB_STATE as $name ) {
				$keep[ $name ] = $wpdb->$name ?? null;
			}
		}
		try {
			$fn( ...$given );
		} catch ( \Throwable $e ) {
			YSHistory::note_trouble( $e ); // 記錄失敗不可以影響正在做的事。
		} finally {
			foreach ( $keep as $name => $value ) {
				$wpdb->$name = $value;
			}
		}
	}
}
