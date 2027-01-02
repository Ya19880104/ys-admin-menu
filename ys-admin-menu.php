<?php
/**
 * Plugin Name: YS Admin Menu
 * Plugin URI:  https://yangsheep.com.tw
 * Description: 後台選單管理工具 — wp-admin 原生選單的拖拉排序、隱藏、重新命名、改色、角色權限、個別使用者覆寫、直接網址防護，外加原生選單樣式美化與白牌、關閉留言、隱藏控制台小工具、限定可使用本外掛的帳號。從 YS CART 抽離的獨立工具。
 * Version:     1.14.0
 * Author:      YANGSHEEP DESIGN
 * Author URI:  https://yangsheep.com.tw
 * License:     GPL-2.0-or-later
 * Text Domain: ys-admin-menu
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * @package YangSheep\AdminMenu
 */

defined( 'ABSPATH' ) || exit;

/* ──────────────────────────────────────────────
 * 常數定義
 * ────────────────────────────────────────────── */
define( 'YS_ADMIN_MENU_VERSION', '1.14.0' );
define( 'YS_ADMIN_MENU_PLUGIN_FILE', __FILE__ );
define( 'YS_ADMIN_MENU_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_ADMIN_MENU_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_ADMIN_MENU_BASENAME', plugin_basename( __FILE__ ) );
define( 'YS_ADMIN_MENU_OWNS_MENU_ROUTING', true );
// 給 YS CART 看：這一版的「原生選單樣式」頁會跟它同步（YSThemeConfigBridge），它可以收起自己那一頁。
define( 'YS_ADMIN_MENU_OWNS_MENU_LOOK', true );

/* ──────────────────────────────────────────────
 * Hub Client（內嵌子外掛，自帶 PSR-4 autoloader 與初始化）
 * ────────────────────────────────────────────── */
$ys_admin_menu_hub = YS_ADMIN_MENU_PLUGIN_DIR . 'vendor/yangsheep/ys-plugin-hub-client/ys-plugin-hub-client.php';
if ( file_exists( $ys_admin_menu_hub ) ) {
	require_once $ys_admin_menu_hub;
}
unset( $ys_admin_menu_hub );

/* ──────────────────────────────────────────────
 * Fallback PSR-4 Autoloader（本外掛 src/）
 * ────────────────────────────────────────────── */
spl_autoload_register( function ( $class ) {
	$prefix   = 'YangSheep\\AdminMenu\\';
	$base_dir = YS_ADMIN_MENU_PLUGIN_DIR . 'src/';
	$len      = strlen( $prefix );

	if ( 0 !== strncmp( $prefix, $class, $len ) ) {
		return;
	}

	$relative = substr( $class, $len );
	$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

	if ( file_exists( $file ) ) {
		require_once $file;
	}
} );

register_activation_hook(
	__FILE__,
	[ \YangSheep\AdminMenu\Menu\YSMenuConfigBridge::class, 'activate' ]
);
register_deactivation_hook(
	__FILE__,
	[ \YangSheep\AdminMenu\Menu\YSMenuConfigBridge::class, 'deactivate' ]
);
// 原生選單樣式：啟用時站上已經有 YS CART，就把它現在的樣子帶進來。停用時不用另外寫：兩邊一直是同步的。
register_activation_hook( __FILE__, [ \YangSheep\AdminMenu\Theme\YSThemeConfigBridge::class, 'activate' ] );

/* ──────────────────────────────────────────────
 * v1.6.0 登入入口的兩個獨立開關（關閉 XML-RPC 登入、停用應用程式密碼）
 * 主檔載入時就掛，不等 plugins_loaded：有外掛在 plugins_loaded 就呼叫 wp_get_current_user()。
 * 設定等 filter 真的被呼叫時才讀；跟登入次數限制的總開關無關。
 * ────────────────────────────────────────────── */
\YangSheep\AdminMenu\Security\YSLoginEntrances::register();

/* ──────────────────────────────────────────────
 * v1.6.0 登入次數限制：主檔載入時重設請求內的狀態（閘門、只算一次的旗標、IP 結果、REST 標記），
 * 總開關打開、停用常數沒定義才掛 hook。在 WP::init() 與 determine_current_user 之前，不等 plugins_loaded。
 * ────────────────────────────────────────────── */
\YangSheep\AdminMenu\Security\YSLoginGuard::bootstrap();
register_activation_hook( __FILE__, [ \YangSheep\AdminMenu\Security\YSLoginGuard::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \YangSheep\AdminMenu\Security\YSLoginGuard::class, 'deactivate' ] );

/* ──────────────────────────────────────────────
 * v1.9.0 自訂登入網址：主檔載入時決定（在 load_default_textdomain() 與 WP::init() 之前，新網址的 $pagenow 才來得及改成
 * wp-login.php）。沒設定時只看一眼已經載入的 alloptions，一個 hook 都不掛。
 * ────────────────────────────────────────────── */
\YangSheep\AdminMenu\Login\YSLoginUrl::bootstrap();

/* ──────────────────────────────────────────────
 * v1.13.0 兩步驟登入：主檔載入時決定要不要掛登入檢查（跟登入次數限制一樣，不等 plugins_loaded）。預設關，關著時一個 hook 都不掛。
 * ────────────────────────────────────────────── */
\YangSheep\AdminMenu\TwoFactor\YSTwoFactor::bootstrap();
register_activation_hook( __FILE__, [ \YangSheep\AdminMenu\TwoFactor\YSTwoFactor::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \YangSheep\AdminMenu\TwoFactor\YSTwoFactor::class, 'deactivate' ] );

/* ──────────────────────────────────────────────
 * v1.13.0 操作歷史與遠端備份：停用本外掛時拿掉它們的排程（紀錄與設定都留著）。
 * ────────────────────────────────────────────── */
register_activation_hook( __FILE__, [ \YangSheep\AdminMenu\History\YSHistory::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \YangSheep\AdminMenu\History\YSHistory::class, 'deactivate' ] );
// 一鍵登入這類外掛在 plugins_loaded 就登入並結束請求，等不到下面的初始化：有人登入時先開始記錄。
// 都要：有的只發登入 cookie、不通知 wp_login，有的反過來；先知道剛改過密碼，才分得出重發的登入狀態不是登入；
// 重設密碼要從頭聽，才不會記成一般的改密碼；剛註冊的人，註冊那一筆就夠，不另外記登入。
foreach ( [ 'wp_set_password', 'profile_update', 'password_reset', 'user_register' ] as $ys_admin_menu_hook ) {
	add_action( $ys_admin_menu_hook, [ \YangSheep\AdminMenu\History\YSHistory::class, 'register' ], -1, 0 );
}
unset( $ys_admin_menu_hook );
add_action( 'set_logged_in_cookie', [ \YangSheep\AdminMenu\History\YSHistory::class, 'register' ], -1, 0 );
add_action( 'wp_login', [ \YangSheep\AdminMenu\History\YSHistory::class, 'register' ], 0, 0 );

/* ──────────────────────────────────────────────
 * v1.10.0 關閉 WordPress 7.2 的隨機文章網址（/random/、?random；預設關閉）：主檔載入時就掛 filter，比任何人讀它都早；
 * 設定等真的被問到時才讀。停用本外掛時讓網址規則照核心的預設重建。
 * ────────────────────────────────────────────── */
\YangSheep\AdminMenu\Content\YSRandomContent::register();
register_deactivation_hook( __FILE__, [ \YangSheep\AdminMenu\Content\YSRandomContent::class, 'deactivate' ] );

/* ──────────────────────────────────────────────
 * Hub Client 註冊（priority 5，比主外掛早）
 * ────────────────────────────────────────────── */
add_action( 'plugins_loaded', function () {
	if ( class_exists( '\YangSheep\PluginHubClient\YSPluginHubClient' ) ) {
		\YangSheep\PluginHubClient\YSPluginHubClient::register( array(
			'slug'        => 'ys-admin-menu',
			'version'     => YS_ADMIN_MENU_VERSION,
			'plugin_file' => __FILE__,
			'name'        => 'YS Admin Menu',
		) );
	}
}, 5 );

/* ──────────────────────────────────────────────
 * 主外掛初始化（priority 11，在 Hub Client 之後）
 * ────────────────────────────────────────────── */
add_action( 'plugins_loaded', function () {
	\YangSheep\AdminMenu\YSAdminMenuPlugin::instance();
}, 11 );

/* ──────────────────────────────────────────────
 * 外掛動作連結（設定頁快捷）
 * ────────────────────────────────────────────── */
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( array $links ): array {
	// v1.7.0：不能使用本外掛的管理員（外掛使用權限選了只有指定帳號）不顯示「設定」連結。
	if ( ! \YangSheep\AdminMenu\Access\YSAccess::can_manage() ) {
		return $links;
	}
	$url = admin_url( 'admin.php?page=' . \YangSheep\AdminMenu\Admin\YSMenuPage::PARENT_SLUG );
	array_unshift(
		$links,
		'<a href="' . esc_url( $url ) . '">' . esc_html__( '設定', 'ys-admin-menu' ) . '</a>'
	);
	return $links;
} );
