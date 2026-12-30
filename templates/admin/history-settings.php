<?php
/**
 * 「操作歷史」的「設定」分頁。由 history.php 載入。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

use YangSheep\AdminMenu\Admin\YSAdminUi;
use YangSheep\AdminMenu\Admin\YSHistoryAdmin;
use YangSheep\AdminMenu\History\YSHistorySettings;

defined( 'ABSPATH' ) || exit;

/** @var array<string,mixed> $view YSHistoryAdmin::settings_view() */
/** @var null|array{text:string,ok:bool,at:string} $done */

$ys_am_set   = $view['settings'];
$ys_am_error = static function ( string $at ) use ( $done ): string {
	return null !== $done && $at === $done['at'] ? $done['text'] : '';
};
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ys-admin-stack">
	<input type="hidden" name="action" value="<?php echo esc_attr( YSHistoryAdmin::ACTION_SAVE ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSHistoryAdmin::ACTION_SAVE ) ); ?>">

	<section class="ysca-card ys-am-hs">
		<?php echo YSAdminUi::card_switch( __( '記錄操作歷史', 'ys-admin-menu' ), [ 'name' => 'enabled', 'on' => (bool) $ys_am_set['enabled'] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card_switch 內已逐欄 escape ?>

		<fieldset class="ys-am-hs__part">
			<legend><?php esc_html_e( '要記哪些', 'ys-admin-menu' ); ?></legend>
			<div class="ys-am-hs__sources">
				<?php
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff 內已逐欄 escape
				foreach ( $view['sources'] as $ys_am_source ) {
					echo YSAdminUi::onoff( [
						'name'   => 'sources[]',
						'value'  => $ys_am_source['id'],
						'label'  => $ys_am_source['label'],
						'on'     => $ys_am_source['on'] && $ys_am_source['available'],
						'reason' => $ys_am_source['available'] ? '' : __( '沒有安裝', 'ys-admin-menu' ),
					] );
				}
				echo YSAdminUi::onoff( [ 'name' => 'member_logins', 'label' => __( '會員登入', 'ys-admin-menu' ), 'on' => (bool) $ys_am_set['member_logins'] ] );
				// phpcs:enable
				?>
			</div>
		</fieldset>

		<div class="ys-am-hs__part">
			<label class="ys-am-hs__legend" for="ys-am-h-days"><?php esc_html_e( '保留幾天', 'ys-admin-menu' ); ?></label>
			<div class="ys-am-hs__days">
				<input type="number" class="ysca-input" id="ys-am-h-days" name="days" min="<?php echo (int) YSHistorySettings::RANGES['days'][1]; ?>" max="<?php echo (int) YSHistorySettings::RANGES['days'][2]; ?>" step="1" inputmode="numeric" required value="<?php echo (int) $ys_am_set['days']; ?>" aria-describedby="ys-am-h-days-hint">
				<span><?php esc_html_e( '天', 'ys-admin-menu' ); ?></span>
			</div>
			<p class="ysca-field__hint" id="ys-am-h-days-hint">
				<?php
				/* translators: %s: number of rows */
				echo esc_html( sprintf( __( '1 到 90 天，每天半夜清掉過期的。最多留 %s 筆，超過會先清最舊的。', 'ys-admin-menu' ), $view['max_rows'] ) );
				if ( $view['pending'] ) {
					echo esc_html__( '還沒送到遠端備份的會先留著，最久 90 天。', 'ys-admin-menu' );
				}
				?>
			</p>
		</div>
		<div class="ys-am-hs__save">
			<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存', 'ys-admin-menu' ); ?></button>
			<?php
			if ( '' !== $ys_am_error( 'save' ) ) {
				echo YSHistoryAdmin::error_line( $ys_am_error( 'save' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- error_line 內已 escape
			}
			?>
		</div>
	</section>
</form>

<section class="ysca-card ys-am-hs" id="ys-am-h-clear">
	<h2 class="ysca-card__title"><?php esc_html_e( '目前的紀錄', 'ys-admin-menu' ); ?></h2>
	<dl class="ys-am-hs__facts">
		<div><dt><?php esc_html_e( '筆數', 'ys-admin-menu' ); ?></dt><dd><?php echo esc_html( $view['rows'] ); ?></dd></div>
		<div><dt><?php esc_html_e( '最舊一筆', 'ys-admin-menu' ); ?></dt><dd><?php echo esc_html( '' !== $view['oldest'] ? $view['oldest'] : '—' ); ?></dd></div>
		<div>
			<dt><?php esc_html_e( '沒寫成功', 'ys-admin-menu' ); ?></dt>
			<dd>
				<?php
				/* translators: %s: number of rows */
				echo esc_html( sprintf( __( '%s 筆', 'ys-admin-menu' ), number_format_i18n( $view['lost'] ) ) );
				if ( '' !== $view['lost_at'] ) {
					/* translators: %s: date and time */
					echo ' <small>' . esc_html( sprintf( __( '最近一次 %s', 'ys-admin-menu' ), $view['lost_at'] ) ) . '</small>';
				}
				?>
			</dd>
		</div>
	</dl>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ys-am-hs__part">
		<input type="hidden" name="action" value="<?php echo esc_attr( YSHistoryAdmin::ACTION_CLEAR ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSHistoryAdmin::ACTION_CLEAR ) ); ?>">
		<label class="ys-am-hs__legend" for="ys-am-h-password"><?php esc_html_e( '清空紀錄', 'ys-admin-menu' ); ?></label>
		<div class="ys-am-hs__clear">
			<input type="password" class="ysca-input" id="ys-am-h-password" name="password" required autocomplete="current-password" placeholder="<?php esc_attr_e( '你的登入密碼', 'ys-admin-menu' ); ?>" aria-describedby="ys-am-h-clear-hint ys-am-h-clear-error"<?php echo '' !== $ys_am_error( 'clear' ) ? ' aria-invalid="true"' : ''; ?>>
			<button type="submit" class="ysca-btn ysca-btn--danger"><?php esc_html_e( '清空', 'ys-admin-menu' ); ?></button>
		</div>
		<?php
		if ( '' !== $ys_am_error( 'clear' ) ) {
			echo YSHistoryAdmin::error_line( $ys_am_error( 'clear' ), 'ys-am-h-clear-error' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- error_line 內已 escape
		}
		?>
		<p class="ysca-field__hint" id="ys-am-h-clear-hint"><?php esc_html_e( '清空之後救不回來，而且會留下一筆是誰清空的。', 'ys-admin-menu' ); ?></p>
	</form>
</section>
