<?php
/**
 * 「操作歷史」頁的外框（YSHistoryAdmin::render()）：頁首、分頁列、右下角的提示；內容依分頁載入。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

use YangSheep\AdminMenu\Admin\YSAdminUi;
use YangSheep\AdminMenu\Admin\YSHistoryAdmin;
use YangSheep\AdminMenu\Admin\YSMenuPage;
use YangSheep\AdminMenu\Admin\YSRemoteAdmin;

defined( 'ABSPATH' ) || exit;

/** @var string $tab */
/** @var null|array{text:string,ok:bool,at:string} $done */
/** @var array<string,mixed> $view */

$ys_am_tabs = [
	'log'      => __( '紀錄', 'ys-admin-menu' ),
	'settings' => __( '設定', 'ys-admin-menu' ),
	'remote'   => __( '遠端備份', 'ys-admin-menu' ),
];

echo YSMenuPage::page_open( __( '操作歷史', 'ys-admin-menu' ), __( '誰在什麼時候改了什麼。', 'ys-admin-menu' ), 'ys-am-history' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page_open 內已逐欄 escape
?>
	<nav class="ysca-tabs ysca-tabs--navigation" aria-label="<?php esc_attr_e( '操作歷史的分頁', 'ys-admin-menu' ); ?>">
		<?php foreach ( $ys_am_tabs as $ys_am_key => $ys_am_label ) : ?>
			<a class="ysca-tab<?php echo $ys_am_key === $tab ? ' is-active' : ''; ?>" href="<?php echo esc_url( YSHistoryAdmin::url( 'log' === $ys_am_key ? [] : [ 'tab' => $ys_am_key ] ) ); ?>"<?php echo $ys_am_key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $ys_am_label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php
	if ( 'remote' === $tab ) {
		YSRemoteAdmin::render_tab();
	} else {
		include YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/history-' . ( 'settings' === $tab ? 'settings' : 'log' ) . '.php';
	}
	if ( null !== $done ) {
		echo YSAdminUi::toast( $done['text'], $done['ok'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- toast 內已 escape
	}
	echo YSMenuPage::page_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定的 HTML
