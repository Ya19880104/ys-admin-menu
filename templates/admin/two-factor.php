<?php
/**
 * v1.13.0：「兩步驟登入」頁的外框（YSTwoFactorAdmin::render()）：頁首、分頁、存檔後的提示。內容在 two-factor-settings.php、two-factor-users.php。
 *
 * @package YangSheep\AdminMenu
 */

use YangSheep\AdminMenu\Admin\YSAdminUi;
use YangSheep\AdminMenu\Admin\YSMenuPage;
use YangSheep\AdminMenu\Admin\YSTwoFactorAdmin;

defined( 'ABSPATH' ) || exit;

/** @var string $tab settings／users。 */
/** @var array{ok:bool,text:string} $toast */
/** @var string $blocked 整個功能在這個站不能用的原因。 */

$ys_am_tabs = [
	'settings' => __( '設定', 'ys-admin-menu' ),
	'users'    => __( '使用者', 'ys-admin-menu' ),
];

echo YSMenuPage::page_open( __( '兩步驟登入', 'ys-admin-menu' ), __( '輸入密碼之後，再確認一次是本人。', 'ys-admin-menu' ), 'ys-am-2fa' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page_open 內已逐欄 escape
?>

	<nav class="ysca-tabs ysca-tabs--navigation" aria-label="<?php esc_attr_e( '兩步驟登入分頁', 'ys-admin-menu' ); ?>">
		<?php foreach ( $ys_am_tabs as $ys_am_key => $ys_am_label ) : ?>
			<a href="<?php echo esc_url( YSTwoFactorAdmin::url( 'settings' === $ys_am_key ? [] : [ 'tab' => $ys_am_key ] ) ); ?>" class="ysca-tab<?php echo $ys_am_key === $tab ? ' is-active' : ''; ?>"<?php echo $ys_am_key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $ys_am_label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<?php
	include __DIR__ . ( 'users' === $tab ? '/two-factor-users.php' : '/two-factor-settings.php' );
	if ( '' !== $toast['text'] ) {
		echo YSAdminUi::toast( $toast['text'], $toast['ok'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- toast 內已 escape
	}
	echo YSMenuPage::page_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串
