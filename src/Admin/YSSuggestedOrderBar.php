<?php
/**
 * v1.14.0：「選單與權限」表格工具列上方的一行：左側選單現在用哪一份順序，旁邊一個按鈕可以換。
 *
 * 主選單、全部選單兩個分頁共用。按鈕由 ys-admin-menu-permission.js 送出（YSSuggestedOrderController），做完重新載入。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSuggestedOrderChoice;

defined( 'ABSPATH' ) || exit;

final class YSSuggestedOrderBar {

	/** 每一種狀態：說明、按鈕的動作、按鈕的字。 */
	private const LINES = [
		YSSuggestedOrderChoice::SUGGESTED => [ '目前使用內建的建議排序。調整後按「儲存設定」，就會固定成這個網站自己的順序。', 'off', '改用原本的順序' ],
		YSSuggestedOrderChoice::ORIGINAL  => [ '目前使用原本的順序。', 'on', '套用建議排序' ],
		YSSuggestedOrderChoice::SAVED     => [ '目前使用這個網站自己的順序。', 'restore', '還原成建議排序' ],
	];

	/** 建議排序另外給了選單名稱的站（YSSuggestedOrder::names()），說明寫這一句。 */
	private const NAMED = '目前使用內建的建議排序與選單名稱。調整後按「儲存設定」，就會固定成這個網站自己的順序。';

	/**
	 * 還沒存過順序的站另外帶著藏起來的「這個網站自己的順序」那一行：在這一頁存了順序之後換成它。
	 *
	 * @param array<string, mixed> $config 真正存下的選單設定。
	 */
	public static function render( array $config ): void {
		if ( YSTakeoverBar::render() ) {
			return; // v1.15.0：側欄或登入頁還由別的外掛控制，先說那個，不疊兩條。
		}
		$now     = YSSuggestedOrderChoice::source( $config );
		$blocked = YSSuggestedOrderChoice::blocked_reason();
		echo '<div id="ys-ec-order-source">';
		foreach ( array_unique( [ $now, YSSuggestedOrderChoice::SAVED ] ) as $source ) {
			[ $text, $action, $button ] = self::LINES[ $source ];
			// 更新外掛後的一兩秒，YSMenuRouter 可能還是舊的（YSPermissionAdmin::suggested_rows()）。
			if ( YSSuggestedOrderChoice::SUGGESTED === $source && method_exists( YSMenuRouter::class, 'has_suggested_names' ) && YSMenuRouter::has_suggested_names() ) {
				$text = self::NAMED;
			}
			echo '<div class="ys-admin-actions" data-order-source="' . esc_attr( $source ) . '"' . ( $source === $now ? '' : ' hidden' ) . '>'
				. '<span>' . esc_html( $text . $blocked . ( $source === $now ? YSSuggestedOrderChoice::left_reason( $config ) : '' ) ) . '</span>';
			if ( '' === $blocked ) {
				echo '<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" data-order-action="' . esc_attr( $action ) . '">' . esc_html( $button ) . '</button>';
			}
			echo '</div>';
		}
		echo '<span id="ys-ec-order-status" aria-live="polite"></span></div>';
	}
}
