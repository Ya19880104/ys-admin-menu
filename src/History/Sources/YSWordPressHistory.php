<?php
/**
 * 操作歷史的來源：WordPress 的內容、使用者、外掛、設定（v1.13.0）。
 *
 * 這裡只登記要聽哪些 hook，怎麼記在 WordPress/ 裡，每一類一個檔案，用到才載入。
 *
 * @package YangSheep\AdminMenu\History\Sources
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources;

use YangSheep\AdminMenu\History\Sources\WordPress\YSHooks;
use YangSheep\AdminMenu\History\Sources\WordPress\YSWordPressText;
use YangSheep\AdminMenu\History\YSHistorySource;

defined( 'ABSPATH' ) || exit;

final class YSWordPressHistory implements YSHistorySource {

	public static function id(): string {
		return 'wordpress';
	}

	public static function label(): string {
		return 'WordPress';
	}

	public static function available(): bool {
		return true;
	}

	public static function register(): void {
		foreach ( self::hooks() as $class => $hooks ) {
			YSHooks::add( __NAMESPACE__ . '\\WordPress\\' . $class, $hooks );
		}
	}

	public static function groups(): array {
		return YSWordPressText::groups();
	}

	public static function describe( array $row ): ?array {
		return YSWordPressText::describe( $row );
	}

	/** 列出一頁之前先把對象一次載入，逐列說明時就不用各查一次資料庫。 @param array<int,array<string,mixed>> $rows */
	public static function prime( array $rows ): void {
		YSWordPressText::prime( $rows );
	}

	/**
	 * 要聽的 hook 全部列在這裡，不分散在各檔：前台訪客的請求只登記這張表，不用載入各類的檔案。
	 *
	 * @return array<string,array<int,array{0:string,1:string,2:int,3?:int}>> 類別 => [ hook, 方法, 收幾個參數, 優先順序 ]。
	 */
	private static function hooks(): array {
		return [
			'YSPostHistory' => [
				[ 'pre_post_update', 'before_update', 1, PHP_INT_MIN ],
				[ 'transition_post_status', 'inserted', 3, PHP_INT_MIN ],
				[ 'wp_after_insert_post', 'saved', 4, PHP_INT_MAX ],
				[ 'add_post_meta', 'meta_added', 2, 0 ],
				[ 'update_post_meta', 'meta_changed', 3, 0 ],
				[ 'delete_post_meta', 'meta_changed', 3, 0 ],
				[ 'added_term_relationship', 'term_added', 3 ],
				[ 'deleted_term_relationships', 'terms_removed', 3 ],
				[ 'pre_delete_term', 'term_delete_begin', 0 ],
				[ 'delete_term', 'term_delete_end', 0, PHP_INT_MAX ],
				[ 'post_stuck', 'stuck', 1 ],
				[ 'post_unstuck', 'unstuck', 1 ],
				[ 'untrash_post', 'restore_begin', 1, 0 ],
				[ 'before_delete_post', 'delete_begin', 2, 0 ],
				[ 'deleted_post', 'deleted', 2, PHP_INT_MAX ],
				[ 'wp_restore_post_revision', 'revision_restored', 2, PHP_INT_MAX ],
			],
			'YSMediaHistory' => [
				[ 'add_attachment', 'added', 1, PHP_INT_MAX ],
				[ 'attachment_updated', 'updated', 3 ],
				[ 'add_post_meta', 'meta_added', 3, 0 ],
				[ 'update_post_meta', 'meta_updated', 4, 0 ],
				[ 'delete_post_meta', 'meta_deleted', 3, 0 ],
				[ 'wp_media_attach_action', 'attached', 3 ],
				[ 'delete_attachment', 'delete_begin', 1, 0 ],
			],
			'YSTermHistory' => [
				[ 'created_term', 'created', 3, PHP_INT_MAX ],
				[ 'edit_terms', 'before_update', 2, 0 ],
				[ 'edited_term', 'updated', 3, PHP_INT_MAX ],
				[ 'delete_term', 'deleted', 4 ],
				[ 'add_term_meta', 'meta_added', 2, 0 ],
				[ 'update_term_meta', 'meta_changed', 3, 0 ],
				[ 'delete_term_meta', 'meta_changed', 3, 0 ],
			],
			'YSCommentHistory' => [
				[ 'transition_comment_status', 'status_changed', 3 ],
				[ 'wp_update_comment_data', 'before_update', 2, PHP_INT_MAX ],
				[ 'edit_comment', 'updated', 1, PHP_INT_MAX ],
				[ 'deleted_comment', 'deleted', 2 ],
				[ 'wp_insert_comment', 'replied', 2 ],
			],
			'YSUserHistory' => [
				[ 'insert_user_meta', 'saving', 3, 0 ],
				[ 'user_register', 'created', 1, 0 ],
				[ 'profile_update', 'updated', 2, 0 ],
				[ 'wp_set_password', 'password_set', 2, 0 ],
				[ 'password_reset', 'password_resetting', 1, 0 ],
				[ 'add_user_meta', 'meta_added', 2, 0 ],
				[ 'update_user_meta', 'meta_changed', 3, 0 ],
				[ 'delete_user_meta', 'meta_changed', 3, 0 ],
				[ 'delete_user', 'delete_begin', 1, 0 ],
				[ 'wpmu_delete_user', 'delete_begin', 1, 0 ],
				[ 'deleted_user', 'deleted', 2 ],
				[ 'remove_user_from_blog', 'removed_from_site', 2, 0 ],
				[ 'granted_super_admin', 'super_admin_granted', 1 ],
				[ 'revoked_super_admin', 'super_admin_revoked', 1 ],
			],
			'YSPackageHistory' => [
				[ 'activated_plugin', 'activated', 2 ],
				[ 'deactivated_plugin', 'deactivated', 2 ],
				[ 'delete_plugin', 'plugin_delete_begin', 1, 0 ],
				[ 'deleted_plugin', 'plugin_deleted', 2 ],
				[ 'switch_theme', 'theme_switched', 3, 0 ],
				[ 'delete_theme', 'theme_delete_begin', 1, 0 ],
				[ 'deleted_theme', 'theme_deleted', 2 ],
				[ 'upgrader_package_options', 'started', 1, PHP_INT_MAX ],
				[ 'upgrader_source_selection', 'unpacked', 4, PHP_INT_MAX ],
				[ 'upgrader_install_package_result', 'finished', 2, PHP_INT_MAX ],
				[ '_core_updated_successfully', 'core_updated', 1 ],
				[ 'automatic_updates_complete', 'auto_updated', 1 ],
			],
			'YSFileEditorHistory' => [
				[ 'wp_ajax_edit-theme-plugin-file', 'begin', 0, 0 ],
				[ 'load-plugin-editor.php', 'begin', 0, 0 ],
				[ 'load-theme-editor.php', 'begin', 0, 0 ],
			],
			'YSOptionHistory' => [
				[ 'updated_option', 'updated', 3 ],
				[ 'added_option', 'added', 2 ],
				[ 'delete_option', 'deleting', 1, 0 ],
			],
			'YSMenuHistory' => [
				[ 'edit_terms', 'term_changing', 2, 0 ],
				[ 'wp_add_nav_menu_item', 'item_adding', 1, 0 ],
				[ 'pre_post_update', 'item_changing', 1, 0 ],
				[ 'before_delete_post', 'item_changing', 1, 0 ],
				[ 'update_post_meta', 'item_meta_changing', 3, 0 ],
				[ 'wp_create_nav_menu', 'created', 1, 0 ],
				[ 'pre_delete_term', 'menu_deleting', 2, 0 ],
			],
			'YSToolsHistory' => [
				[ 'export_wp', 'exported', 1 ],
				[ 'import_start', 'import_begin', 0, 0 ],
				[ 'import_end', 'import_end', 0, PHP_INT_MAX ],
				[ 'wp_insert_post', 'count_imported', 3 ],
				[ 'transition_post_status', 'request_changed', 3 ],
				[ 'wp_privacy_personal_data_export_file_created', 'personal_data_exported', 4 ],
				[ 'wp_privacy_personal_data_erased', 'personal_data_erased', 1 ],
			],
		];
	}
}
