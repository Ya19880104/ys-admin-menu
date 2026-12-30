<?php
/**
 * WooCommerce 的整批工作（v1.13.0）：匯入商品、匯出商品與報表、執行系統工具。
 *
 * 匯入分成很多次請求，一次幾十筆：每次先暫停逐筆記錄，結束時寫一筆總數，同一個檔案的好幾次合成一筆。
 * 匯出沒有改東西，但資料離開了網站，一定要記。
 *
 * @package YangSheep\AdminMenu\History\Sources\Woo
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Woo;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSWooJobHistory {

	/** 這次請求匯入了幾筆；null＝不是匯入。 */
	private static ?int $imported = null;

	private static bool $exported = false;

	public static function register(): void {
		YSShopHook::on( 'wp_ajax_woocommerce_do_ajax_product_import', [ self::class, 'import_begin' ], 0 );
		YSShopHook::on( 'woocommerce_product_import_inserted_product_object', [ self::class, 'import_one' ] );
		// 要排在門面寫入（shutdown 優先序 0）之前。
		YSShopHook::on( 'shutdown', [ self::class, 'import_end' ], -10 );
		YSShopHook::watch( 'woocommerce_product_export_get_filename', [ self::class, 'exported' ] );
		YSShopHook::watch( 'rest_request_after_callbacks', [ self::class, 'rest_done' ], PHP_INT_MAX, 3 );
		YSShopHook::on( 'woocommerce_system_status_tool_executed', [ self::class, 'tool_run' ] );
		YSShopHook::on( 'woocommerce_rest_insert_system_status_tool', [ self::class, 'tool_run' ] );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$imported = null;
		self::$exported = false;
	}

	public static function import_begin(): void {
		if ( null === self::$imported ) {
			self::$imported = 0;
			YSHistory::pause();
		}
	}

	public static function import_one(): void {
		if ( null !== self::$imported ) {
			++self::$imported;
		}
	}

	public static function import_end(): void {
		if ( null === self::$imported ) {
			return;
		}
		$count          = self::$imported;
		self::$imported = null;
		YSHistory::resume();
		if ( $count < 1 ) {
			return;
		}
		$file = $_POST['file'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce 驗過才會真的匯入到東西
		$file = is_string( $file ) ? wp_basename( sanitize_text_field( wp_unslash( $file ) ) ) : '';
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => 'products_imported',
				'level'        => 'notice',
				'object_type'  => 'product',
				// 新版 WooCommerce 上傳後會改成亂數檔名，寫出來看不懂。
				'object_label' => 1 === preg_match( '/^product-import-\w+\.csv/', $file ) ? '' : $file,
				'people'       => 'none',
				'count'        => $count,
				'merge'        => 'import|' . get_current_user_id() . '|' . $file,
				'merge_window' => YSHistory::MERGE_MAX,
			]
		);
	}

	/** 產生 CSV 時每一批都會問檔名；真的下載那一次才算匯出。 */
	public static function exported(): void {
		if ( self::$exported || 'download_product_csv' !== YSShopScope::request( 'action' ) ) {
			return;
		}
		self::$exported = true;
		self::record( 'products_exported', 'product', '', 'WooCommerce 商品 CSV' );
	}

	/** 後台報表的「下載」：資料量大時由伺服器產生檔案，寄連結給按的人。 @param mixed $response @param mixed $handler @param mixed $request */
	public static function rest_done( $response, $handler = null, $request = null ): void {
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || is_wp_error( $response )
			|| 1 !== preg_match( '#^/wc-analytics/reports/([a-z-]{1,40})/export$#D', strtolower( trim( (string) $request->get_route() ) ), $m ) ) {
			return;
		}
		if ( $response instanceof \WP_REST_Response && $response->get_status() < 400 ) {
			self::record( 'report_exported', 'report', $m[1], $m[1] );
		}
	}

	/** @param mixed $tool */
	public static function tool_run( $tool ): void {
		if ( ! is_array( $tool ) || ( isset( $tool['success'] ) && ! $tool['success'] ) ) {
			return;
		}
		$name = (string) ( $tool['name'] ?? '' );
		self::record( 'tool_run', 'tool', (string) ( $tool['id'] ?? '' ), '' !== $name ? $name : (string) ( $tool['id'] ?? '' ) );
	}

	private static function record( string $event, string $type, string $id, string $label ): void {
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => $event,
				'level'        => 'notice',
				'object_type'  => $type,
				'object_id'    => $id,
				'object_label' => $label,
				'people'       => 'none',
			]
		);
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		$label = (string) ( $row['object_label'] ?? '' );
		switch ( $row['event'] ) {
			case 'products_imported':
				return [ 'text' => '匯入 ' . max( 1, (int) ( $row['hits'] ?? 1 ) ) . ' 筆商品' . ( '' !== $label ? '（' . $label . '）' : '' ) ];
			case 'products_exported':
				return [ 'text' => '匯出商品' ];
			case 'report_exported':
				$names = [
					'orders'     => '訂單',
					'customers'  => '顧客',
					'products'   => '商品',
					'variations' => '規格',
					'categories' => '分類',
					'coupons'    => '優惠券',
					'taxes'      => '稅金',
					'downloads'  => '下載',
					'stock'      => '庫存',
					'revenue'    => '營收',
				];
				return [ 'text' => '匯出' . ( $names[ $label ] ?? $label ) . '報表' ];
			case 'tool_run':
				return [ 'text' => '執行系統工具 ' . $label ];
		}
		return null;
	}
}
