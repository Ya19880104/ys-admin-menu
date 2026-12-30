<?php
/**
 * v1.13.0：緩衝中，後台角落的設定精靈（YSTwoFactorProfile::print_dialog()）。
 *
 * 不是蓋住整頁的視窗：沒有遮罩、不搶焦點，頁面照樣能用。沒有 JavaScript 時「稍後再設」是一般的表單送出。
 *
 * @package YangSheep\AdminMenu
 */

use YangSheep\AdminMenu\Admin\YSTwoFactorProfile;

defined( 'ABSPATH' ) || exit;

/** @var string $text 還有幾天。 */
/** @var string $wizard 設定精靈的內容；空字串＝畫不出來，改放連結。 */
?>
<div class="ys-am-2fa-dialog" role="dialog" aria-modal="false" aria-labelledby="ys-am-2fa-dialog-title" aria-describedby="ys-am-2fa-dialog-text" data-ys-am-2fa-dialog>
	<div class="ys-am-2fa-dialog__head">
		<div>
			<h2 id="ys-am-2fa-dialog-title"><?php esc_html_e( '設定兩步驟登入', 'ys-admin-menu' ); ?></h2>
			<p id="ys-am-2fa-dialog-text"><?php echo esc_html( $text ); ?></p>
		</div>
		<div class="ys-am-2fa-dialog__buttons">
			<?php if ( '' !== $wizard ) : ?>
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--primary" data-ys-am-2fa-open hidden><?php esc_html_e( '現在設定', 'ys-admin-menu' ); ?></button>
			<?php else : ?>
				<a class="ysca-btn ysca-btn--sm ysca-btn--primary" href="<?php echo esc_url( YSTwoFactorProfile::url() ); ?>"><?php esc_html_e( '現在設定', 'ys-admin-menu' ); ?></a>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ys-am-2fa-later data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( YSTwoFactorProfile::ACTION_LATER ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSTwoFactorProfile::ACTION_LATER ) ); ?>">
				<button type="submit" class="ysca-btn ysca-btn--sm"><?php esc_html_e( '稍後再設', 'ys-admin-menu' ); ?></button>
			</form>
		</div>
	</div>
	<?php if ( '' !== $wizard ) : ?>
		<div class="ys-am-2fa-dialog__body" data-ys-am-2fa-body><?php echo $wizard; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 精靈自己逐欄跳脫 ?></div>
	<?php endif; ?>
</div>
