<?php
/**
 * 把存著的代碼換成看得懂的字（v1.13.0）：前後對照是給店家看的，「0 → 1」「subscriber → administrator」看不懂。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

defined( 'ABSPATH' ) || exit;

final class YSReadable {

	public static function on_off( bool $on ): string {
		return $on ? __( '開啟', 'ys-admin-menu' ) : __( '關閉', 'ys-admin-menu' );
	}

	public static function yes_no( bool $yes ): string {
		return $yes ? __( '是', 'ys-admin-menu' ) : __( '否', 'ys-admin-menu' );
	}

	/** 文章標題；沒有這一篇、或標題是顧客的資料時寫編號。 */
	public static function post_title( int $id ): string {
		if ( $id < 1 ) {
			return '';
		}
		$post = get_post( $id );
		return $post instanceof \WP_Post && '' !== $post->post_title && ! YSCustomerPost::is( $post ) ? (string) $post->post_title : '#' . $id;
	}

	/** 還不能翻譯的時候用的角色名稱（有外掛在 plugins_loaded 就新增、改使用者）。 */
	private const ROLES = [
		'administrator' => '網站管理員',
		'editor'        => '編輯',
		'author'        => '作者',
		'contributor'   => '投稿者',
		'subscriber'    => '訂閱者',
		'customer'      => '顧客',
		'shop_manager'  => '商店經理',
	];

	/** 角色名稱。前台與命令列沒有載入後台的翻譯，常用的自己寫。 */
	public static function role( string $role ): string {
		if ( ! did_action( 'after_setup_theme' ) ) {
			return self::ROLES[ $role ] ?? (string) ( wp_roles()->role_names[ $role ] ?? $role );
		}
		$known = [
			'administrator' => __( '網站管理員', 'ys-admin-menu' ),
			'editor'        => __( '編輯', 'ys-admin-menu' ),
			'author'        => __( '作者', 'ys-admin-menu' ),
			'contributor'   => __( '投稿者', 'ys-admin-menu' ),
			'subscriber'    => __( '訂閱者', 'ys-admin-menu' ),
			'customer'      => __( '顧客', 'ys-admin-menu' ),
			'shop_manager'  => __( '商店經理', 'ys-admin-menu' ),
		];
		if ( isset( $known[ $role ] ) ) {
			return $known[ $role ];
		}
		$name = wp_roles()->role_names[ $role ] ?? '';
		return is_string( $name ) && '' !== $name ? translate_user_role( $name ) : $role;
	}

	/** @param string[] $roles */
	public static function roles( array $roles ): string {
		if ( [] === $roles ) {
			return did_action( 'after_setup_theme' ) ? __( '沒有角色', 'ys-admin-menu' ) : '沒有角色';
		}
		return implode( '、', array_map( [ self::class, 'role' ], $roles ) );
	}

	/** 外掛名稱與版本，從主檔開頭讀。 @return array{name:string,version:string} */
	public static function plugin( string $file ): array {
		$path = WP_PLUGIN_DIR . '/' . $file;
		$data = 0 === validate_file( $file ) && is_file( $path ) ? get_file_data( $path, [ 'name' => 'Plugin Name', 'version' => 'Version' ] ) : [];
		$name = trim( wp_strip_all_tags( (string) ( $data['name'] ?? '' ) ) );
		return [ 'name' => '' !== $name ? $name : $file, 'version' => trim( (string) ( $data['version'] ?? '' ) ) ];
	}

	/** @return array{name:string,version:string} */
	public static function theme( string $stylesheet ): array {
		$theme = wp_get_theme( $stylesheet );
		$name  = $theme->exists() ? trim( wp_strip_all_tags( (string) $theme->get( 'Name' ) ) ) : '';
		return [ 'name' => '' !== $name ? $name : $stylesheet, 'version' => $theme->exists() ? (string) $theme->get( 'Version' ) : '' ];
	}
}
