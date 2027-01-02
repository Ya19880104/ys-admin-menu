<?php
/**
 * 這個帳號是不是「能進後台做事的人」（v1.13.0）。
 *
 * 操作歷史（顧客的個人資料不存、後台帳號的要存）與兩步驟登入（後台帳號比一般會員嚴）共用同一個判斷，
 * 不各寫一份，免得兩邊對同一個人的看法不同。看的是權限，不是角色名稱：自訂角色也判斷得對。
 *
 * @package YangSheep\AdminMenu\Security
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Security;

defined( 'ABSPATH' ) || exit;

final class YSStaff {

	/** 有其中任何一個權限就算。 */
	private const CAPS = [
		'manage_options',
		'edit_posts',
		'edit_pages',
		'list_users',
		'manage_woocommerce',
		'edit_shop_orders',
		'manage_ys_ecommerce',
	];

	public static function is( \WP_User $user ): bool {
		if ( $user->ID < 1 ) {
			return false;
		}
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return true;
		}
		/**
		 * 算是後台人員的權限清單。網站有自己的後台權限時可以加進來。
		 *
		 * @param string[] $caps 有其中任何一個就算。
		 */
		$caps = apply_filters( 'ys_admin_menu_staff_caps', self::CAPS );
		return self::has_any( $user, is_array( $caps ) ? $caps : self::CAPS );
	}

	/** 只看內建的權限清單，不問別的外掛：is() 出錯時，用這個看得出大部分的後台帳號。 */
	public static function has_default_caps( \WP_User $user ): bool {
		return $user->ID > 0 && ( self::has_any( $user, self::CAPS ) || ( is_multisite() && is_super_admin( $user->ID ) ) );
	}

	/** 有沒有管理整個網站的權限（兩步驟的規則至少照管理員）。 */
	public static function is_admin( \WP_User $user ): bool {
		return $user->ID > 0 && ( user_can( $user, 'manage_options' ) || ( is_multisite() && is_super_admin( $user->ID ) ) );
	}

	/** @param mixed[] $caps */
	private static function has_any( \WP_User $user, array $caps ): bool {
		foreach ( $caps as $cap ) {
			if ( is_string( $cap ) && '' !== $cap && user_can( $user, $cap ) ) {
				return true;
			}
		}
		return false;
	}
}
