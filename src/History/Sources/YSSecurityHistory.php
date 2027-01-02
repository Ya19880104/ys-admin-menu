<?php
/**
 * 操作歷史的來源：登入、登入失敗、鎖定、兩步驟登入，與本外掛自己的設定（v1.13.0）。
 *
 * 兩步驟、操作歷史、遠端備份的事件由各自的功能直接寫入，這裡只負責換成看得懂的話。
 *
 * @package YangSheep\AdminMenu\History\Sources
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources;

use YangSheep\AdminMenu\History\Sources\WordPress\YSHooks;
use YangSheep\AdminMenu\History\Sources\WordPress\YSSecurityText;
use YangSheep\AdminMenu\History\Sources\WordPress\YSWordPressText;
use YangSheep\AdminMenu\History\YSHistorySource;

defined( 'ABSPATH' ) || exit;

final class YSSecurityHistory implements YSHistorySource {

	public static function id(): string {
		return 'security';
	}

	public static function label(): string {
		return __( '登入與安全', 'ys-admin-menu' );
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
		return YSSecurityText::groups();
	}

	public static function describe( array $row ): ?array {
		return YSSecurityText::describe( $row );
	}

	/** 見 YSWordPressHistory::prime()。 @param array<int,array<string,mixed>> $rows */
	public static function prime( array $rows ): void {
		YSWordPressText::prime( $rows );
	}

	/** @return array<string,array<int,array{0:string,1:string,2:int,3?:int}>> 見 YSWordPressHistory::hooks()。 */
	private static function hooks(): array {
		return [
			'YSLoginHistory' => [
				[ 'set_logged_in_cookie', 'cookie_made', 6, 0 ],
				[ 'send_auth_cookies', 'cookie_sent', 4, PHP_INT_MAX ],
				[ 'wp_login', 'logged_in', 2, PHP_INT_MAX ],
				[ 'user_register', 'registered', 1, 0 ],
				[ 'wp_set_password', 'password_set', 2, 0 ],
				[ 'profile_update', 'profile_saved', 2, 0 ],
				[ 'wp_logout', 'logged_out', 1 ],
				[ 'wp_login_failed', 'failed', 2 ],
				[ 'application_password_failed_authentication', 'app_password_failed', 1 ],
				[ 'ys_admin_menu_login_guard_locked', 'locked', 1 ],
				[ 'ys_admin_menu_login_guard_unlocked', 'unlocked', 2 ],
				[ 'ys_admin_menu_login_guard_cleared', 'records_cleared', 1 ],
				[ 'lostpassword_post', 'reset_asked', 0 ],
				[ 'retrieve_password_key', 'reset_link_made', 1 ],
				[ 'password_reset', 'password_reset', 1 ],
				[ 'wp_ajax_destroy-sessions', 'sessions_ending', 0, 0 ],
				[ 'wp_create_application_password', 'app_password_created', 2 ],
				[ 'wp_update_application_password', 'app_password_changed', 2 ],
				[ 'wp_delete_application_password', 'app_password_deleted', 2 ],
			],
			'YSOwnSettings' => [
				[ 'updated_option', 'updated', 3 ],
				[ 'added_option', 'added', 2 ],
				[ 'delete_option', 'deleting', 1, 0 ],
			],
		];
	}
}
