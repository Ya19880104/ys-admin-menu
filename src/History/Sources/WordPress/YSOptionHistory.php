<?php
/**
 * WordPress 內建的設定（v1.13.0）。
 *
 * - 「設定」裡的每一頁按一次儲存只記一筆，寫出改了哪幾項。
 * - 高風險的（開放註冊、預設角色、網址、管理員 Email……）不管從哪裡改都記，外掛改的寫得出是哪個外掛。
 * - 其他外掛的設定不收：分不出是人改的，還是程式自己存的暫存。
 * - updated_option 很常被呼叫，所以先查表，不在表上的立刻結束。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSOptionHistory {

	/** 選項 => [ 哪一頁, 怎麼顯示 ]。 */
	private const OPTIONS = [
		'blogname'                      => [ 'general', '' ],
		'blogdescription'               => [ 'general', '' ],
		'site_icon'                     => [ 'general', 'post' ],
		'siteurl'                       => [ 'general', '' ],
		'home'                          => [ 'general', '' ],
		'admin_email'                   => [ 'general', '' ],
		'new_admin_email'               => [ 'general', '' ],
		'users_can_register'            => [ 'general', 'bool' ],
		'default_role'                  => [ 'general', 'role' ],
		'WPLANG'                        => [ 'general', '' ],
		'timezone_string'               => [ 'general', '' ],
		'gmt_offset'                    => [ 'general', '' ],
		'date_format'                   => [ 'general', '' ],
		'time_format'                   => [ 'general', '' ],
		'start_of_week'                 => [ 'general', 'weekday' ],
		'default_category'              => [ 'writing', 'term' ],
		'default_post_format'           => [ 'writing', '' ],
		'default_email_category'        => [ 'writing', 'term' ],
		'default_link_category'         => [ 'writing', 'term' ],
		'mailserver_url'                => [ 'writing', '' ],
		'mailserver_port'               => [ 'writing', '' ],
		'mailserver_login'              => [ 'writing', '' ],
		'mailserver_pass'               => [ 'writing', '' ],
		'ping_sites'                    => [ 'writing', '' ],
		'use_smilies'                   => [ 'writing', 'bool' ],
		'use_balanceTags'               => [ 'writing', 'bool' ],
		'show_on_front'                 => [ 'reading', 'choice' ],
		'page_on_front'                 => [ 'reading', 'post' ],
		'page_for_posts'                => [ 'reading', 'post' ],
		'posts_per_page'                => [ 'reading', '' ],
		'posts_per_rss'                 => [ 'reading', '' ],
		'rss_use_excerpt'               => [ 'reading', 'choice' ],
		'blog_public'                   => [ 'reading', 'bool' ],
		'blog_charset'                  => [ 'reading', '' ],
		'default_pingback_flag'         => [ 'discussion', 'bool' ],
		'default_ping_status'           => [ 'discussion', 'open' ],
		'default_comment_status'        => [ 'discussion', 'open' ],
		'require_name_email'            => [ 'discussion', 'bool' ],
		'comment_registration'          => [ 'discussion', 'bool' ],
		'close_comments_for_old_posts'  => [ 'discussion', 'bool' ],
		'close_comments_days_old'       => [ 'discussion', '' ],
		'show_comments_cookies_opt_in'  => [ 'discussion', 'bool', 'show_comments_opt_in' ],
		'thread_comments'               => [ 'discussion', 'bool' ],
		'thread_comments_depth'         => [ 'discussion', '' ],
		'page_comments'                 => [ 'discussion', 'bool' ],
		'comments_per_page'             => [ 'discussion', '' ],
		'default_comments_page'         => [ 'discussion', 'choice' ],
		'comment_order'                 => [ 'discussion', 'choice' ],
		'comments_notify'               => [ 'discussion', 'bool' ],
		'moderation_notify'             => [ 'discussion', 'bool' ],
		'wp_notes_notify'               => [ 'discussion', 'bool' ],
		'comment_moderation'            => [ 'discussion', 'bool' ],
		'comment_previously_approved'   => [ 'discussion', 'bool' ],
		'comment_max_links'             => [ 'discussion', '' ],
		'moderation_keys'               => [ 'discussion', '' ],
		'disallowed_keys'               => [ 'discussion', '' ],
		'show_avatars'                  => [ 'discussion', 'bool' ],
		'avatar_rating'                 => [ 'discussion', '' ],
		'avatar_default'                => [ 'discussion', '' ],
		'thumbnail_size_w'              => [ 'media', '' ],
		'thumbnail_size_h'              => [ 'media', '' ],
		'thumbnail_crop'                => [ 'media', 'bool' ],
		'medium_size_w'                 => [ 'media', '' ],
		'medium_size_h'                 => [ 'media', '' ],
		'large_size_w'                  => [ 'media', '' ],
		'large_size_h'                  => [ 'media', '' ],
		'image_default_size'            => [ 'media', '' ],
		'image_default_align'           => [ 'media', '' ],
		'image_default_link_type'       => [ 'media', '' ],
		'uploads_use_yearmonth_folders' => [ 'media', 'bool' ],
		'upload_path'                   => [ 'media', '' ],
		'upload_url_path'               => [ 'media', '' ],
		'permalink_structure'           => [ 'permalink', '' ],
		'category_base'                 => [ 'permalink', '' ],
		'tag_base'                      => [ 'permalink', '' ],
		'wp_page_for_privacy_policy'    => [ 'privacy', 'post' ],
	];

	/** 要馬上注意的。 */
	private const WARNING = [ 'siteurl', 'home', 'admin_email', 'template', 'stylesheet' ];

	/** 值得留意的。 */
	private const NOTICE = [ 'default_role', 'users_can_register', 'new_admin_email', 'blog_public', 'permalink_structure' ];

	/** 沒存過時 WordPress 當成開著的。 */
	private const ON_WHEN_MISSING = [ 'wp_notes_notify' ];

	/** 沒經過「啟用佈景」直接改的佈景設定。 @var array<string,string> */
	private static array $theme = [];

	/** 哪一頁有哪些選項（顯示用）。 @return array<string,string> 欄位代碼 => 頁代號。 */
	public static function pages(): array {
		$out = [];
		foreach ( self::OPTIONS as $option => $info ) {
			$out[ $info[2] ?? $option ] = $info[0];
		}
		return $out;
	}

	/** @param mixed $option @param mixed $value */
	public static function added( $option, $value ): void {
		self::updated( $option, null, $value );
	}

	/** 刪掉選項＝回到沒有設定（最後一個自動更新關掉時，有的工具會整個刪掉）。 @param mixed $option */
	public static function deleting( $option ): void {
		$option = (string) $option;
		if ( isset( self::OPTIONS[ $option ] ) || in_array( $option, [ 'active_plugins', 'auto_update_plugins', 'auto_update_themes', 'sidebars_widgets' ], true )
			|| str_starts_with( $option, 'theme_mods_' ) || str_ends_with( $option, 'user_roles' ) ) {
			self::changed( $option, get_option( $option, null ), null, true );
		}
	}

	/** @param mixed $option @param mixed $old @param mixed $new */
	public static function updated( $option, $old, $new ): void {
		self::changed( (string) $option, $old, $new, false );
	}

	/** @param mixed $old @param mixed $new */
	private static function changed( string $option, $old, $new, bool $deleted ): void {
		if ( wp_installing() ) {
			return;
		}
		if ( isset( self::OPTIONS[ $option ] ) ) {
			self::setting( $option, $old, $new, $deleted );
			return;
		}
		switch ( $option ) {
			case 'active_plugins':
				YSPackageHistory::active_changing( $old );
				return;
			case 'auto_update_plugins':
				YSPackageHistory::auto_changing( 'plugin', $old );
				return;
			case 'auto_update_themes':
				YSPackageHistory::auto_changing( 'theme', $old );
				return;
			case 'template':
			case 'stylesheet':
				self::$theme += [ $option => (string) $old ];
				YSDeferred::once( 'theme_option', [ self::class, 'settle_theme' ], true );
				return;
			case 'sidebars_widgets':
				YSWidgetHistory::sidebars_changing( $old );
				return;
		}
		if ( str_starts_with( $option, 'widget_' ) ) {
			YSWidgetHistory::widget_changing( substr( $option, 7 ), $old );
		} elseif ( str_starts_with( $option, 'theme_mods_' ) ) {
			YSMenuHistory::theme_mods_changing( substr( $option, 11 ), $old, $new );
		} elseif ( str_ends_with( $option, 'user_roles' ) && wp_roles()->role_key === $option ) {
			YSUserHistory::roles_changing( $old );
		}
	}

	/** @param mixed $old @param mixed $new */
	private static function setting( string $option, $old, $new, bool $deleted ): void {
		if ( 'new_admin_email' === $option && (string) ( $deleted ? $old : $new ) === (string) get_option( 'admin_email' ) ) {
			return; // 每次存一般設定都會寫這一項，跟現在的一樣就是沒有要改；確認完會刪掉，已經記成改了管理員 Email。
		}
		[ $page, $kind ] = self::OPTIONS[ $option ];
		// 設定頁會把同一組的選項全部寫一次，畫面上沒有的欄位（預設連結分類、圖片預設連結）被寫成空的，不是使用者改的。
		// 沒勾的勾選框也不會送出，那是真的關掉。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 只看畫面上有沒有這個欄位
		if ( empty( $new ) && ! $deleted && 'options.php' === ( $GLOBALS['pagenow'] ?? '' ) && isset( $_POST['option_page'] ) && ! isset( $_POST[ $option ] ) && ! in_array( $kind, [ 'bool', 'open' ], true ) ) {
			return;
		}
		if ( in_array( $option, self::ON_WHEN_MISSING, true ) ) {
			$old = $old ?? 1;
			$new = $deleted ? 1 : $new;
		}
		$level = in_array( $option, self::WARNING, true ) ? 'warning' : ( in_array( $option, self::NOTICE, true ) ? 'notice' : 'info' );
		if ( ( 'users_can_register' === $option && $new ) || ( 'default_role' === $option && self::can_enter_admin( $new ) ) ) {
			$level = 'warning'; // 任何人都能註冊、或一註冊就有後台權限。
		}
		$event = [
			'source'      => 'wordpress',
			'event'       => 'settings_updated',
			'level'       => $level,
			'object_type' => 'settings',
			'object_id'   => $page,
			'changes'     => [ self::OPTIONS[ $option ][2] ?? $option => [ self::readable( $option, $kind, $old ), self::readable( $option, $kind, $new ) ] ],
			'people'      => 'staff',
			'via'         => true,
		];
		if ( YSHooks::is_just_viewing() ) {
			$event['actor'] = 'system';
		}
		YSHistory::record( $event );
	}

	/** 這個角色能不能改網站的東西。 @param mixed $role */
	private static function can_enter_admin( $role ): bool {
		$role = is_string( $role ) ? get_role( $role ) : null;
		return $role && ( $role->has_cap( 'edit_posts' ) || $role->has_cap( 'manage_options' ) || $role->has_cap( 'manage_woocommerce' ) || $role->has_cap( 'edit_users' ) );
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle_theme(): array {
		$old         = self::$theme;
		self::$theme = [];
		if ( YSPackageHistory::has_switched_theme() ) {
			return []; // 正常換佈景，已經記了。
		}
		$changes = [];
		foreach ( $old as $option => $value ) {
			$changes[ $option ] = [ $value, (string) get_option( $option ) ];
		}
		return [
			[
				'source'      => 'wordpress',
				'event'       => 'settings_updated',
				'level'       => 'warning',
				'object_type' => 'settings',
				'object_id'   => 'theme',
				'changes'     => $changes,
				'people'      => 'none',
			],
		];
	}

	/** @param mixed $value @return mixed */
	private static function readable( string $option, string $kind, $value ) {
		switch ( $kind ) {
			case 'bool':
				return YSReadable::on_off( (bool) $value );
			case 'open':
				return YSReadable::on_off( 'open' === $value );
			case 'role':
				return is_string( $value ) && '' !== $value ? YSReadable::role( $value ) : '';
			case 'post':
				return YSReadable::post_title( (int) $value );
			case 'term':
				$term = (int) $value > 0 ? get_term( (int) $value ) : null;
				return $term instanceof \WP_Term ? $term->name : ( (int) $value > 0 ? '#' . (int) $value : '' );
			case 'weekday':
				$days = [ __( '星期日', 'ys-admin-menu' ), __( '星期一', 'ys-admin-menu' ), __( '星期二', 'ys-admin-menu' ), __( '星期三', 'ys-admin-menu' ), __( '星期四', 'ys-admin-menu' ), __( '星期五', 'ys-admin-menu' ), __( '星期六', 'ys-admin-menu' ) ];
				return is_numeric( $value ) ? $days[ (int) $value ] ?? $value : $value;
			case 'choice':
				$names = [
					'show_on_front'         => [ 'posts' => __( '最新文章', 'ys-admin-menu' ), 'page' => __( '指定的頁面', 'ys-admin-menu' ) ],
					'rss_use_excerpt'       => [ '0' => __( '全文', 'ys-admin-menu' ), '1' => __( '摘要', 'ys-admin-menu' ) ],
					'default_comments_page' => [ 'newest' => __( '最後一頁', 'ys-admin-menu' ), 'oldest' => __( '第一頁', 'ys-admin-menu' ) ],
					'comment_order'         => [ 'asc' => __( '舊的在前', 'ys-admin-menu' ), 'desc' => __( '新的在前', 'ys-admin-menu' ) ],
				];
				return is_scalar( $value ) ? $names[ $option ][ (string) $value ] ?? $value : $value;
		}
		return $value;
	}
}
