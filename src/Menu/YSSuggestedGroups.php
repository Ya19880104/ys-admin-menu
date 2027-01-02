<?php
/**
 * v1.14.0：建議排序的兩張表：有 YS CART 的站、沒有 YS CART 的站（主要是 WooCommerce 站）。只有內容，怎麼用見 YSSuggestedOrder。
 *
 * 每一組：
 *   title  分組標籤（空字串＝不出標籤）。
 *   items  選單代稱，由上到下。* 開頭的不是代稱，是「其他這一類的選單放在這裡」：
 *          *guide 操作教學（ys-…-guide、ys-…-manual）、*ys-ec 其他 ys-ec- 開頭的、*shop 其他商店類的（文章類型是 product、shop_ 開頭，
 *          或權限是商店專用的）、*post-types 網站自己的文章類型、*hidden-types 不公開的文章類型、*ys 其他 ys- 開頭的、*other 都不認得的。
 *   names  選單的名稱（代稱 => 名稱），可以不給。
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Menu;

defined( 'ABSPATH' ) || exit;

final class YSSuggestedGroups {

	/**
	 * @return array<int, array{title:string,items:array<int,string>}>
	 */
	public static function ys_cart(): array {
		return [
			[
				'title' => '',
				'items' => [ '*guide', 'ys-mcp-connect', 'ys-mcp-console', 'index.php' ],
			],
			[
				'title' => '商城',
				'items' => [
					'ys-cart',
					'ys-ec-orders',
					'ys-ec-products',
					'ys-ec-members',
					'ys-ec-discounts',
					'ys-aff-overview',
					'ys-ec-reports',
					'ys-ec-providers',
					'ys-ec-invoices',
					'ys-ec-settings',
					'ys-aff-landings',
					'*ys-ec',
					'woocommerce',
					'edit.php?post_type=product',
					'admin.php?page=wc-settings&tab=checkout&from=PAYMENTS_MENU_ITEM',
					'wc-admin&path=/analytics/overview',
					'wc-reports',
					'fluent-cart',
					'power-discount',
					'wc_stripe',
					'yangsheep_checkout_optimization',
					'ys_shopline_payment',
					'ys-payuni-agent-list',
					'ys-enhance-hosting',
					'ys-enhance-course',
					'*shop',
					'ys-toolbox',
				],
			],
			[
				'title' => '網站內容',
				'items' => [ 'edit.php?post_type=page', 'edit.php', '*post-types', 'ys-content-api-site', 'upload.php', 'wpcf7-dashboard', 'wpforms-overview', 'fluent_forms', 'ys-lead-gateway', 'edit-comments.php', 'link-manager.php' ],
			],
			[
				'title' => '行銷相關',
				'items' => [ 'rank-math', 'wpseo_dashboard', 'aioseo', 'seopress-option', 'pixelyoursite', 'mailpoet-homepage', 'fluentcrm-admin', 'googlesitekit-dashboard', 'monsterinsights_reports', 'monsterinsights_settings', 'woocommerce-marketing', 'ys-chat-widgets' ],
			],
			[
				'title' => '網站設定',
				'items' => [
					'*ys',
					'ys-tp-addons',
					'ys-cache',
					'litespeed',
					'w3tc_dashboard',
					'themes.php',
					'site-editor.php',
					'ct-dashboard',
					'greenshift_dashboard',
					'edit.php?post_type=wp_block',
					'elementor',
					'edit.php?post_type=elementor_library',
					'edit.php?post_type=acf-field-group',
					'cptui_main_menu',
					'mlang',
					'loco',
					'snippets',
					'wpcode',
					'hfcm-list',
					'*hidden-types',
					'*other',
				],
			],
			[
				'title' => '系統',
				'items' => [
					'plugins.php',
					'users.php',
					'profile.php',
					'wps_overview_page',
					'tools.php',
					'options-general.php',
					'Wordfence',
					'itsec-dashboard',
					'itsec',
					'really-simple-security',
					'ai1wm_export',
					'options-general.php?page=updraftplus',
					'wp-mail-smtp',
					'simple_history_admin_menu_page',
					'ys-mcp',
					'ys-plugin-hub',
					'ys-cart-platform',
					'ys-admin-menu',
				],
			],
		];
	}

	/**
	 * 沒有 YS CART 的站。名稱只在網站語言是繁體中文時給。
	 *
	 * @return array<int, array{title:string,items:array<int,string>,names?:array<string,string>}>
	 */
	public static function woocommerce(): array {
		$groups = [
			[
				'title' => '',
				'items' => [ '*guide', 'ys-mcp-connect', 'ys-mcp-console', 'index.php' ],
			],
			[
				'title' => '商店管理',
				'items' => [
					'edit.php?post_type=shop_order',
					'wc-orders',
					'edit.php?post_type=product',
					'woocommerce',
					'admin.php?page=wc-settings&tab=checkout&from=PAYMENTS_MENU_ITEM',
					'edit.php?post_type=wcp_confirm_payment',
					'wc-admin&path=/analytics/overview',
					'wc-reports',
					'woocommerce-marketing',
					'wt-smart-coupon-for-woo',
					'wf_woocommerce_packing_list',
					'getwooplugins',
					'yith_plugin_panel',
					'edit.php?post_type=wcsts_ticket',
					'ry-options',
					'fluent-cart',
					'power-discount',
					'wc_stripe',
					'yangsheep_checkout_optimization',
					'ys_shopline_payment',
					'ys-payuni-agent-list',
					'ys-enhance-hosting',
					'ys-enhance-course',
					'*ys-ec',
					'*shop',
				],
				'names' => [
					'edit.php?post_type=shop_order' => '訂單',
					'wc-orders'                     => '訂單',
					'edit.php?post_type=product'    => '商品管理',
					'woocommerce'                   => '商店設定',
					'admin.php?page=wc-settings&tab=checkout&from=PAYMENTS_MENU_ITEM' => '付款',
					'edit.php?post_type=wcp_confirm_payment' => '匯款通知',
					'wc-admin&path=/analytics/overview' => '銷售分析',
					'woocommerce-marketing'         => '商店行銷',
					'wt-smart-coupon-for-woo'       => '折扣券',
					'wf_woocommerce_packing_list'   => '收據與運輸',
					'getwooplugins'                 => '商店外掛',
					'yith_plugin_panel'             => '商店模組',
				],
			],
			[
				'title' => '內容管理',
				'items' => [
					'edit.php?post_type=page',
					'edit.php',
					'*post-types',
					'ys-content-api-site',
					'upload.php',
					'edit-comments.php',
					'wpforms-overview',
					'wpcf7-dashboard',
					'wpcf7',
					'fluent_forms',
					'ys-lead-gateway',
					'wpforms-entries',
					'link-manager.php',
				],
				'names' => [
					'edit.php?post_type=page' => '網頁管理',
					'edit.php'                => '文章管理',
					'upload.php'              => '檔案媒體',
					'edit-comments.php'       => '留言管理',
					'wpforms-overview'        => '表單管理',
					'wpcf7-dashboard'         => '表單管理',
					'wpcf7'                   => '表單管理',
					'fluent_forms'            => '表單管理',
					'wpforms-entries'         => '表單信箱',
				],
			],
			[
				'title' => 'SEO相關管理',
				'items' => [
					'rank-math',
					'wpseo_dashboard',
					'aioseo',
					'seopress-option',
					'hfcm-list',
					'pixelyoursite',
					'googlesitekit-dashboard',
					'monsterinsights_reports',
					'monsterinsights_settings',
					'wps_overview_page',
					'mailpoet-homepage',
					'fluentcrm-admin',
				],
				'names' => [
					'rank-math'       => 'SEO設定',
					'wpseo_dashboard' => 'SEO設定',
					'aioseo'          => 'SEO設定',
					'seopress-option' => 'SEO設定',
					'hfcm-list'       => '埋碼專用',
					'pixelyoursite'   => '追蹤設定',
				],
			],
			[
				'title' => '快取管理',
				'items' => [ 'wprocket', 'flying-press', 'litespeed', 'w3tc_dashboard', 'wpfastestcacheoptions', 'sg-cachepress', 'ys-cache' ],
			],
			[
				'title' => '網站設定',
				'items' => [
					'simple_history_admin_menu_page',
					'wsal-auditlog',
					'users.php',
					'profile.php',
					'one-user-avatar',
					'options-general.php',
					'options-general.php?page=updraftplus',
					'wpvivid-dashboard',
					'ai1wm_export',
					'postman',
					'wp-mail-smtp',
					'Wordfence',
					'itsec-dashboard',
					'itsec',
					'really-simple-security',
					'siteguard',
					'loginizer',
					'aiowpsec',
					'wp-defender',
					'plugins.php',
					'tools.php',
					'themes.php',
					'site-editor.php',
					'ct-dashboard',
					'xts_dashboard',
					'xts_theme_settings',
					'nav-menus.php',
					'elementor',
					'jet-dashboard',
					'edit.php?post_type=elementor_library',
					'edit.php?post_type=cms_block',
					'edit.php?post_type=woodmart_sidebar',
					'edit.php?post_type=woodmart_layout',
					'loco',
					'mlang',
					'advanced_db_cleaner',
					'ys-tp-addons',
					'*ys',
				],
				'names' => [
					'simple_history_admin_menu_page' => '操作紀錄',
					'wsal-auditlog'                  => '操作紀錄',
					'users.php'                      => '帳號管理',
					'options-general.php'            => '全站設定',
					'options-general.php?page=updraftplus' => '備份管理',
					'wpvivid-dashboard'              => '備份管理',
					'ai1wm_export'                   => '備份管理',
					'postman'                        => '信箱設定',
					'wp-mail-smtp'                   => '信箱設定',
					'plugins.php'                    => '模組管理',
					'tools.php'                      => '網站工具',
					'themes.php'                     => '佈景主題',
					'ct-dashboard'                   => '主題設定',
					'xts_theme_settings'             => '主題設定',
					'elementor'                      => '編輯器設定',
					'jet-dashboard'                  => '編輯器外掛',
					'edit.php?post_type=elementor_library' => '版型製作',
					'loco'                           => '模組翻譯',
				],
			],
			[
				'title' => '其他',
				'items' => [
					'elementor-home',
					'greenshift_dashboard',
					'edit.php?post_type=wp_block',
					'edit.php?post_type=acf-field-group',
					'cptui_main_menu',
					'snippets',
					'wpcode',
					'insert-php-code-snippet-manage',
					'edit.php?post_type=wd_popup',
					'edit.php?post_type=wd_floating_block',
					'ast_customizer',
					'*hidden-types',
					'*other',
					'ys-toolbox',
					'ys-mcp',
					'ys-plugin-hub',
					'ys-cart-platform',
					'ys-admin-menu',
				],
			],
		];
		if ( ! self::is_chinese_site() ) {
			foreach ( array_keys( $groups ) as $i ) {
				unset( $groups[ $i ]['names'] );
			}
		}
		return $groups;
	}

	/**
	 * 網站語言是不是繁體中文。給名稱、沒有 YS CART 的站自動換成建議排序（YSSuggestedOrder::left_to()）都看這個。
	 *
	 * 看網站語言，不看登入的人自己選的後台語言：分組標籤只有中文一種，而且同一個網站的人講到「商品管理」時，看到的要是同一個字。
	 */
	public static function is_chinese_site(): bool {
		return in_array( get_locale(), [ 'zh_TW', 'zh_HK' ], true );
	}
}
