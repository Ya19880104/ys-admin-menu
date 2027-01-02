<?php
/**
 * WP-CLI：左側選單用哪一份順序（v1.14.0）。跟設定頁的按鈕同一套；只作用在目前這個站，多站網路用 --url 選站。
 *
 *   wp ys-admin-menu suggested-order status [--format=table|json]
 *   wp ys-admin-menu suggested-order on
 *   wp ys-admin-menu suggested-order off
 *   wp ys-admin-menu suggested-order restore [--yes]
 *
 * @package YangSheep\AdminMenu\Cli
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Cli;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSettingsInUse;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;
use YangSheep\AdminMenu\Menu\YSSuggestedOrderChoice;

defined( 'ABSPATH' ) || exit;

/**
 * 查看或更換左側選單的順序：內建的建議排序，或原本的順序。
 */
final class YSSuggestedOrderCommand {

	private const SOURCES = [
		YSSuggestedOrderChoice::SAVED     => '這個網站自己的順序',
		YSSuggestedOrderChoice::SUGGESTED => '內建的建議排序',
		YSSuggestedOrderChoice::ORIGINAL  => '原本的順序',
	];

	private const SETS = [
		YSSuggestedOrder::YS_CART     => '有 YS CART 的網站用的',
		YSSuggestedOrder::WOOCOMMERCE => '沒有 YS CART 的網站用的（WooCommerce）',
	];

	private const CHOICES = [
		'auto' => '沒選過（有 YS CART 的網站，和語言是繁體中文的 WooCommerce 網站，會自動用建議排序）',
		'on'   => '用建議排序',
		'off'  => '不用建議排序',
	];

	/**
	 * 左側選單現在用哪一份順序。
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table（預設）或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu suggested-order status
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function status( $args, $assoc_args ): void {
		$config = YSSettingsInUse::stored_config();
		$now    = [
			'source'  => YSSuggestedOrderChoice::source( $config ), // saved、suggested、original
			'choice'  => YSSuggestedOrderChoice::choice(), // auto、on、off
			'set'     => YSSuggestedOrder::set(), // 這個站用哪一套建議排序：ys_cart、woocommerce
			'blocked' => YSSuggestedOrder::blocked_by(), // old_cart、other_editor，可以用時是空字串
			'left_to' => YSSuggestedOrderChoice::left_to( $config ), // 沒有自動用的原因：admin-site-enhancements、site-language
		];
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $now ) );
			return;
		}
		\WP_CLI::line( '左側選單：' . self::SOURCES[ $now['source'] ] );
		\WP_CLI::line( '選擇：' . self::CHOICES[ $now['choice'] ] );
		\WP_CLI::line( '建議排序：' . self::SETS[ $now['set'] ] );
		if ( '' !== $now['blocked'] ) {
			\WP_CLI::line( '不能套用：' . self::with_hint( YSSuggestedOrderChoice::blocked_reason() ) );
		}
		if ( '' !== $now['left_to'] ) {
			\WP_CLI::line( '沒有自動套用：' . YSSuggestedOrderChoice::left_reason( $config ) );
		}
	}

	/**
	 * 套用內建的建議排序。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu suggested-order on
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function on( $args, $assoc_args ): void {
		self::run( 'on' );
	}

	/**
	 * 改用原本的順序。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu suggested-order off
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function off( $args, $assoc_args ): void {
		self::run( 'off' );
	}

	/**
	 * 清掉這個網站自己的順序與分組標題，還原成建議排序。改名、權限、隱藏不變。
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : 不詢問，直接還原。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu suggested-order restore --yes
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function restore( $args, $assoc_args ): void {
		$blocked = YSSuggestedOrderChoice::blocked_reason();
		if ( '' !== $blocked ) {
			\WP_CLI::error( self::with_hint( $blocked ) );
		}
		\WP_CLI::confirm( '會清掉目前的順序與分組標題；改名、權限、隱藏不變。確定要還原成建議排序嗎？', $assoc_args );
		self::run( 'restore' );
	}

	/** v1.15.0：由 Admin Menu Editor 控制的站，告訴他怎麼搬過來。 */
	private static function with_hint( string $reason ): string {
		return $reason . ( 'other_editor' === YSSuggestedOrder::blocked_by() ? '執行 wp ys-admin-menu takeover plan 看會搬什麼。' : '' );
	}

	private static function run( string $action ): void {
		$did = YSSuggestedOrderChoice::run( $action );
		if ( 'done' !== $did['result'] ) {
			\WP_CLI::error( 'refused' === $did['result'] ? self::with_hint( $did['error'] ) : $did['error'] );
		}
		\WP_CLI::success( '左側選單現在用：' . self::SOURCES[ YSSuggestedOrderChoice::source( YSSettingsInUse::stored_config() ) ] . '。' );
	}
}
