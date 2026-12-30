<?php
/**
 * v1.13.0：每個後台帳號自己的兩步驟頁（YSTwoFactorProfile::render()），掛在「個人資料」底下。
 *
 * 頁首不用 YSMenuPage::page_open()：那個麵包屑是「YS 選單管理」，一般後台帳號沒有那個選單。
 *
 * @package YangSheep\AdminMenu
 */

use YangSheep\AdminMenu\Admin\YSTwoFactorProfile;

defined( 'ABSPATH' ) || exit;

/** @var array<string,mixed> $status YSTwoFactorPolicy::status()。 */
/** @var string $panel YSTwoFactorPanel 的內容；空字串＝這個帳號不需要。 */

$ys_am_text = '' === $panel ? __( '你的帳號目前不需要兩步驟登入。', 'ys-admin-menu' ) : YSTwoFactorProfile::deadline_text( $status, true );
?>
<div class="wrap ysca-native-wrap ys-admin-page ys-am-2fa ys-am-2fa-own">
	<div class="ysca-page-head ysca-page-head--native"><div>
		<p class="ysca-page-head__breadcrumb ysca-page-head__breadcrumb--native"><?php esc_html_e( '個人資料', 'ys-admin-menu' ); ?></p>
		<h1 class="ysca-page-head__title ysca-page-head__title--native"><?php esc_html_e( '兩步驟登入', 'ys-admin-menu' ); ?></h1>
		<?php if ( '' !== $ys_am_text ) : ?>
			<p class="ys-admin-page-desc"><?php echo esc_html( $ys_am_text ); ?></p>
		<?php endif; ?>
	</div></div>
	<hr class="wp-header-end">
	<div class="ysca-page-root ysca-page-root--flush">
		<?php echo $panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- YSTwoFactorPanel 自己逐欄跳脫 ?>
	</div>
</div>
