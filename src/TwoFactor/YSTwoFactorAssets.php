<?php
/**
 * 兩步驟畫面的樣式與程式（v1.13.0）。只有真的顯示這些畫面的頁面才載入。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorAssets {

	public const HANDLE = 'ys-admin-menu-2fa';

	private const FILES = [
		'css' => 'assets/css/ys-2fa.css',
		'js'  => 'assets/js/ys-2fa.js',
		'qr'  => 'assets/vendor/qrcode-generator/qrcode.js',
	];

	/** 檔案網址，帶版本號。 @param string $file css／js／qr（產生 QR code 的程式，用到時才載入）。 */
	public static function url( string $file ): string {
		return isset( self::FILES[ $file ] ) ? YS_ADMIN_MENU_PLUGIN_URL . self::FILES[ $file ] . '?ver=' . rawurlencode( YS_ADMIN_MENU_VERSION ) : '';
	}

	/** 一般頁面：用 wp_enqueue_*。 @param string $skin admin／front／login。 */
	public static function enqueue( string $skin ): void {
		$deps = 'admin' === $skin && wp_style_is( 'ys-admin-ui', 'registered' ) ? [ 'ys-admin-ui' ] : ( 'login' === $skin ? [ 'login' ] : [] );
		wp_enqueue_style( self::HANDLE, YS_ADMIN_MENU_PLUGIN_URL . self::FILES['css'], $deps, YS_ADMIN_MENU_VERSION );
		wp_enqueue_script( self::HANDLE, YS_ADMIN_MENU_PLUGIN_URL . self::FILES['js'], [], YS_ADMIN_MENU_VERSION, true );
	}

	/** 獨立頁面（沒有 wp_head）：直接給標籤。 */
	public static function tags( string $skin ): string {
		return '<link rel="stylesheet" href="' . esc_url( self::url( 'css' ) ) . '">' . "\n" // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- 這一頁沒有 wp_head
			. '<script src="' . esc_url( self::url( 'js' ) ) . '" defer></script>' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- 同上
	}
}
