<?php
/**
 * v1.13.0：每個後台帳號自己的兩步驟頁（YSTwoFactorProfile::render()），掛在「個人資料」底下。
 *
 * 頁首不用 YSMenuPage::page_open()：那個麵包屑是「YS 選單管理」，一般後台帳號沒有那個選單。
 *
 * @package YangSheep\AdminMenu
 */

defined( 'ABSPATH' ) || exit;

/** @var string $text 標題底下的一句話：還有幾天、不需要，或現在問不出來；空字串＝不用說。 */
/** @var string $panel YSTwoFactorPanel 的內容；空字串＝沒有。 */
?>
<div class="wrap ysca-native-wrap ys-admin-page ys-am-2fa ys-am-2fa-own">
	<div class="ysca-page-head ysca-page-head--native"><div>
		<p class="ysca-page-head__breadcrumb ysca-page-head__breadcrumb--native"><?php esc_html_e( '個人資料', 'ys-admin-menu' ); ?></p>
		<h1 class="ysca-page-head__title ysca-page-head__title--native"><?php esc_html_e( '兩步驟登入', 'ys-admin-menu' ); ?></h1>
		<?php if ( '' !== $text ) : ?>
			<p class="ys-admin-page-desc"><?php echo esc_html( $text ); ?></p>
		<?php endif; ?>
	</div></div>
	<hr class="wp-header-end">
	<div class="ysca-page-root ysca-page-root--flush">
		<?php echo $panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- YSTwoFactorPanel 自己逐欄跳脫 ?>
	</div>
</div>
