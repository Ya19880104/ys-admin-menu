<?php
/**
 * v1.15.0：誰看得到、按得了「搬過來」。
 *
 * Admin Menu Editor 限定只有某些人能用時，其他管理員不可以靠這裡解除自己的限制，所以連說明都不顯示。
 * WP-CLI 在主機上執行，不看這裡。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Takeover\MenuEditor\YSMenuEditorReader;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverGate {

	/** 表單的 nonce。 */
	public const NONCE = 'ys_admin_menu_takeover';

	/** 目前的帳號可不可以：空字串＝可以；否則 multisite、not_allowed、runner_not_admin、no_people（帳號資料讀不出來）。不看 nonce，不丟例外。 */
	public static function problem(): string {
		if ( is_multisite() ) {
			return 'multisite';
		}
		if ( ! YSAccess::can_manage() || ! current_user_can( 'activate_plugins' ) || ! self::may_use_editor() ) {
			return 'not_allowed';
		}
		// 最後才說「你的權限是借的」：這句話提到 Admin Menu Editor，被它限制的人不可以看到。
		try {
			return YSTakeoverPeople::raw_can( get_current_user_id(), 'manage_options' ) ? '' : 'runner_not_admin';
		} catch ( \Throwable $e ) { // 設定頁每次打開都會問，不可以讓整頁壞掉。
			return 'no_people';
		}
	}

	/** 照 Admin Menu Editor 自己的規則，這個人能不能用它。沒裝過是 true；它沒在跑、留下的設定有內容但讀不懂時是 false。 */
	private static function may_use_editor(): bool {
		if ( class_exists( 'WPMenuEditor', false ) ) {
			$editor = $GLOBALS['wp_menu_editor'] ?? null;
			return is_object( $editor ) && method_exists( $editor, 'current_user_can_edit_menu' ) && (bool) $editor->current_user_can_edit_menu();
		}
		foreach ( [ 'ws_menu_editor_pro', 'ws_menu_editor' ] as $name ) {
			$saved = YSMenuEditorReader::unpack( get_option( $name, '' ) ); // 它可以存成壓縮的或 JSON。
			if ( ! is_array( $saved ) && ! is_null( $saved ) && ( ! is_scalar( $saved ) || strlen( trim( (string) $saved ) ) > 1 ) ) {
				return false;
			}
			if ( ! is_array( $saved ) || [] === $saved ) {
				continue;
			}
			$who = (string) ( $saved['plugin_access'] ?? 'manage_options' );
			if ( 'specific_user' === $who ) {
				return get_current_user_id() === (int) ( $saved['allowed_user_id'] ?? 0 );
			}
			return 'super_admin' === $who ? is_super_admin() : current_user_can( $who );
		}
		return true;
	}
}
