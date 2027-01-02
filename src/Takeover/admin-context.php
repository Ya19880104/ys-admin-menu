<?php
/**
 * v1.15.0：給 `wp --require=這個檔` 用。在 WordPress 載入之前告訴它「這是後台頁面」，外掛才會登記選單。
 *
 * 只能這樣做，不可以用 `wp --context=admin`：它在 init 最前面就跑後台、選單還是空的，有的外掛還會把整個行程結束掉。
 * 只給 WP-CLI；直接用網址打開什麼都不做。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	return;
}
defined( 'WP_ADMIN' ) || define( 'WP_ADMIN', true );
define( 'YS_ADMIN_MENU_TAKEOVER', true );
$_SERVER['PHP_SELF']    = '/wp-admin/index.php'; // WordPress 用它算 $pagenow。
$_SERVER['REQUEST_URI'] = '/wp-admin/index.php';
$_GET                   = [];
