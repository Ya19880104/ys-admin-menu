<?php
/**
 * v1.13.0：「兩步驟登入 › 設定」（YSTwoFactorAdmin::render()）。
 *
 * @package YangSheep\AdminMenu
 */

use YangSheep\AdminMenu\Admin\YSAdminUi;
use YangSheep\AdminMenu\Admin\YSTwoFactorAdmin;
use YangSheep\AdminMenu\Admin\YSTwoFactorProfile;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethods;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;

defined( 'ABSPATH' ) || exit;

/** @var string $blocked 整個功能在這個站不能用的原因。 */
/** @var bool $pending 正在等按的人先設定好自己。 */
/** @var bool $ready 等著的那個人已經設定好了。 */
/** @var string $wizard 設定精靈的內容；空字串＝畫不出來。 */
/** @var array<string,mixed> $view YSTwoFactorAdmin::settings_view()。 */

if ( '' !== $blocked ) :
	?>
	<section class="ysca-card"><div class="ysca-card__body"><p class="ysca-field__hint"><?php echo esc_html( $blocked ); ?></p></div></section>
	<?php
	return;
endif;

/** 這個動作自己的表單開頭：action 與 nonce（不印重複的 id）。 */
$ys_am_form = static function ( string $action, string $attrs = '' ): void {
	printf(
		'<form method="post" action="%1$s"%2$s><input type="hidden" name="action" value="%3$s"><input type="hidden" name="_wpnonce" value="%4$s">',
		esc_url( admin_url( 'admin-post.php' ) ),
		$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 下面寫死的屬性
		esc_attr( $action ),
		esc_attr( wp_create_nonce( $action ) )
	);
};

if ( $pending ) :
	?>
	<section class="ysca-card">
		<div class="ysca-card__head"><div>
			<h2 class="ysca-card__title"><?php esc_html_e( '先設定好你自己的', 'ys-admin-menu' ); ?></h2>
			<p class="ysca-card__sub"><?php esc_html_e( '做完就會把管理員存成必須，這樣至少你一定進得來。其他設定已經存好了。', 'ys-admin-menu' ); ?></p>
		</div></div>
		<div class="ysca-card__body">
			<?php if ( '' !== $wizard ) : ?>
				<div data-ys-am-2fa-setup><?php echo $wizard; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 精靈自己逐欄跳脫 ?></div>
			<?php elseif ( ! $ready ) : ?>
				<div class="ys-admin-actions"><a class="ysca-btn ysca-btn--primary" href="<?php echo esc_url( YSTwoFactorProfile::url() ); ?>"><?php esc_html_e( '去設定', 'ys-admin-menu' ); ?></a></div>
			<?php endif; ?>
			<?php $ys_am_form( YSTwoFactorAdmin::ACTION_APPLY, ' data-ys-am-2fa-apply' . ( $ready ? '' : ' hidden' ) ); ?>
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '把管理員存成必須', 'ys-admin-menu' ); ?></button>
			</form>
			<?php $ys_am_form( YSTwoFactorAdmin::ACTION_CANCEL ); ?>
				<button type="submit" class="ysca-btn"><?php esc_html_e( '先不要，管理員維持可選', 'ys-admin-menu' ); ?></button>
			</form>
		</div>
	</section>
	<?php
	return;
endif;

$ys_am_v      = $view['values'];
$ys_am_errors = $view['errors'];

/** 欄位旁邊的錯誤。 */
$ys_am_error = static function ( string $field ) use ( $ys_am_errors ): void {
	if ( '' !== (string) ( $ys_am_errors[ $field ] ?? '' ) ) {
		echo '<p class="ysca-field__error" role="alert">' . esc_html( (string) $ys_am_errors[ $field ] ) . '</p>';
	}
};

/** 一個開關：標題、開關、目前狀態排在一起，說明在下一行。 */
$ys_am_switch = static function ( string $name, string $label, bool $on, string $hint = '', bool $disabled = false ) use ( $ys_am_error ): void {
	?>
	<div class="ys-am-2fa-row">
		<?php echo YSAdminUi::onoff( [ 'name' => 'tf[' . $name . ']', 'label' => $label, 'on' => $on, 'disabled' => $disabled, 'class' => 'ys-admin-onoff--field' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff 內已逐欄 escape ?>
		<?php if ( '' !== $hint ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( $hint ); ?></p>
		<?php endif; ?>
		<?php $ys_am_error( $name ); ?>
	</div>
	<?php
};

/** 並排的單選。 */
$ys_am_choice = static function ( string $name, string $legend, array $options, string $value, bool $hide_legend = false ): void {
	?>
	<fieldset class="ys-am-2fa-choice">
		<legend class="<?php echo $hide_legend ? 'screen-reader-text' : 'ysca-field__label'; ?>"><?php echo esc_html( $legend ); ?></legend>
		<?php foreach ( $options as $ys_am_key => $ys_am_label ) : ?>
			<label class="ys-admin-check"><input type="radio" name="tf<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $ys_am_key ); ?>"<?php checked( (string) $ys_am_key, $value ); ?>> <?php echo esc_html( $ys_am_label ); ?></label>
		<?php endforeach; ?>
	</fieldset>
	<?php
};

/** 幾天。 */
$ys_am_days = static function ( string $name, string $label, int $value ) use ( $ys_am_error ): void {
	?>
	<div class="ysca-field">
		<label class="ysca-field__label" for="ys-am-2fa-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label>
		<span class="ys-am-2fa-days"><input type="number" class="ysca-input ys-admin-w-xs" id="ys-am-2fa-<?php echo esc_attr( $name ); ?>" name="tf[<?php echo esc_attr( $name ); ?>]" value="<?php echo esc_attr( (string) $value ); ?>" min="0" max="90" step="1" required> <?php esc_html_e( '天', 'ys-admin-menu' ); ?></span>
		<?php $ys_am_error( $name ); ?>
	</div>
	<?php
};

$ys_am_unsure = array_column( $view['roles'], 'unsure' ); // 每個角色：算不算後台帳號，是不是問不出來

$ys_am_rules = [
	'off'      => __( '不開放', 'ys-admin-menu' ),
	'optional' => __( '可選', 'ys-admin-menu' ),
	'required' => __( '必須', 'ys-admin-menu' ),
];

$ys_am_form( YSTwoFactorAdmin::ACTION_SAVE, ' class="ys-am-2fa-form"' );
?>
	<input type="hidden" name="tf[present]" value="1">

	<section class="ysca-card">
		<?php echo YSAdminUi::card_switch( __( '兩步驟登入', 'ys-admin-menu' ), [ 'name' => 'tf[enabled]', 'on' => $ys_am_v['enabled'], 'disabled' => ! $view['can_enable'] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card_switch 內已逐欄 escape ?>
		<div class="ysca-card__body">
			<?php if ( [] !== $view['conflicts'] && ! isset( $ys_am_errors['enabled'] ) ) : ?>
				<p class="ysca-field__hint"><?php echo esc_html( YSTwoFactorAdmin::text_conflict( $view['conflicts'] ) ); ?></p>
			<?php endif; ?>
			<?php $ys_am_error( 'enabled' ); ?>

			<?php
			$ys_am_choice(
				'[scope]',
				__( '誰要用', 'ys-admin-menu' ),
				[
					'admins_optional' => __( '管理員可選', 'ys-admin-menu' ),
					'admins_required' => __( '所有管理員必須', 'ys-admin-menu' ),
					'custom'          => __( '自訂角色', 'ys-admin-menu' ),
				],
				$ys_am_v['scope']
			);
			?>

			<div data-ys-am-2fa-roles<?php echo 'custom' === $ys_am_v['scope'] ? '' : ' hidden'; ?>>
				<?php if ( in_array( true, $ys_am_unsure, true ) ) : ?>
					<p class="ysca-field__hint ys-am-2fa-unsure"><?php esc_html_e( '角色算不算後台帳號，暫時問不出來：別的外掛出錯了，原因在網站的錯誤紀錄。存檔時先都當成後台帳號來檢查。', 'ys-admin-menu' ); ?></p>
				<?php endif; ?>
				<div class="ys-admin-table-frame ys-am-2fa-roles">
					<table class="ysca-table ys-admin-table--compact">
						<thead><tr>
							<th scope="col"><?php esc_html_e( '角色', 'ys-admin-menu' ); ?></th>
							<th scope="col"><?php esc_html_e( '人數', 'ys-admin-menu' ); ?></th>
							<th scope="col"><?php esc_html_e( '兩步驟登入', 'ys-admin-menu' ); ?></th>
						</tr></thead>
						<tbody>
							<?php foreach ( $view['roles'] as $ys_am_slug => $ys_am_role ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $ys_am_role['name'] ); ?></th>
									<td><?php echo esc_html( number_format_i18n( $ys_am_role['count'] ) ); ?></td>
									<td>
										<?php $ys_am_choice( '[roles][' . $ys_am_slug . ']', $ys_am_role['name'], $ys_am_rules, $ys_am_role['rule'], true ); ?>
										<?php if ( ! empty( $ys_am_role['unsure'] ) ) : ?>
											<?php if ( in_array( false, $ys_am_unsure, true ) ) : ?>
												<p class="ysca-field__hint"><?php esc_html_e( '暫時問不出來', 'ys-admin-menu' ); ?></p>
											<?php endif; ?>
										<?php elseif ( ! $ys_am_role['staff'] ) : ?>
											<p class="ysca-field__hint" data-ys-am-2fa-member-hint<?php echo 'required' === $ys_am_role['rule'] ? '' : ' hidden'; ?>><?php esc_html_e( '顧客沒設定好就不能登入，可能影響購物。', 'ys-admin-menu' ); ?></p>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>

			<?php $ys_am_days( 'grace_days', __( '必須設定的人，有幾天可以準備', 'ys-admin-menu' ), $ys_am_v['grace_days'] ); ?>

			<p class="ysca-field__hint">
				<?php
				printf(
					/* translators: 1: a line of code for wp-config.php, 2: a WP-CLI command */
					esc_html__( '進不了後台時：執行 %2$s，那個人下一次登入不用第二步；或在 wp-config.php 加 %1$s，整個停用。', 'ys-admin-menu' ),
					"<code>define( 'YS_ADMIN_MENU_2FA_DISABLED', true );</code>",
					'<code>wp ys-admin-menu two-factor allow-once ' . esc_html__( '帳號', 'ys-admin-menu' ) . '</code>'
				);
				?>
			</p>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><h2 class="ysca-card__title"><?php esc_html_e( '驗證方式', 'ys-admin-menu' ); ?></h2></div>
		<div class="ysca-card__body">
			<fieldset class="ys-am-2fa-methods">
				<legend class="screen-reader-text"><?php esc_html_e( '開放哪幾種驗證方式', 'ys-admin-menu' ); ?></legend>
				<?php foreach ( YSTwoFactorMethods::all() as $ys_am_id => $ys_am_class ) : ?>
					<div>
						<label class="ys-admin-check"><input type="checkbox" name="tf[methods][]" value="<?php echo esc_attr( $ys_am_id ); ?>"<?php checked( in_array( $ys_am_id, $ys_am_v['methods'], true ) ); ?>> <?php echo esc_html( YSTwoFactorMethods::label( $ys_am_id ) ); ?></label>
						<?php if ( ! $ys_am_class::available() && '' !== $ys_am_class::unavailable_reason() ) : ?>
							<span class="ysca-field__hint"><?php echo esc_html( $ys_am_class::unavailable_reason() ); ?></span>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
				<?php $ys_am_error( 'methods' ); ?>
			</fieldset>

			<?php $ys_am_switch( 'email_only_admin', __( '後台帳號可以只用 Email 驗證碼', 'ys-admin-menu' ), $ys_am_v['email_only_admin'], __( '信箱被別人拿到時，對方就能通過，建議關閉。', 'ys-admin-menu' ) ); ?>
			<?php $ys_am_switch( 'passkey_login', __( '用通行密鑰直接登入', 'ys-admin-menu' ), $ys_am_v['passkey_login'], __( '有通行密鑰的人不用輸入密碼。', 'ys-admin-menu' ) ); ?>

			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-am-2fa-issuer"><?php esc_html_e( '驗證器 App 上顯示的網站名稱', 'ys-admin-menu' ); ?></label>
				<input type="text" class="ysca-input ys-admin-w-md" id="ys-am-2fa-issuer" name="tf[issuer]" value="<?php echo esc_attr( $ys_am_v['issuer'] ); ?>" maxlength="60" placeholder="<?php echo esc_attr( '' === $ys_am_v['issuer'] ? YSTwoFactorSettings::issuer() : wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES ) ); ?>">
				<p class="ysca-field__hint"><?php esc_html_e( '留空就用網站標題。', 'ys-admin-menu' ); ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div>
			<h2 class="ysca-card__title"><?php esc_html_e( '記住裝置', 'ys-admin-menu' ); ?></h2>
			<p class="ysca-card__sub"><?php esc_html_e( '登入時可以勾「這台裝置不用再驗證」，記住幾天在這裡設定。填 0 就不提供。', 'ys-admin-menu' ); ?></p>
		</div></div>
		<div class="ysca-card__body">
			<div class="ys-admin-fields">
				<?php $ys_am_days( 'remember_member_days', __( '一般會員', 'ys-admin-menu' ), $ys_am_v['remember_member_days'] ); ?>
				<?php $ys_am_days( 'remember_admin_days', __( '後台帳號', 'ys-admin-menu' ), $ys_am_v['remember_admin_days'] ); ?>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div>
			<h2 class="ysca-card__title"><?php esc_html_e( '會員', 'ys-admin-menu' ); ?></h2>
			<p class="ysca-card__sub"><?php esc_html_e( '打開之後，會員可以在自己的帳號頁設定，不會被要求；「自訂角色」選「不開放」的顧客也一樣。', 'ys-admin-menu' ); ?></p>
		</div></div>
		<div class="ysca-card__body">
			<?php $ys_am_switch( 'woocommerce', __( 'WooCommerce 我的帳號', 'ys-admin-menu' ), $ys_am_v['woocommerce'], $view['woocommerce'], '' !== $view['woocommerce'] ); ?>
			<?php $ys_am_switch( 'yscart', __( 'YS CART 會員中心', 'ys-admin-menu' ), $ys_am_v['yscart'], $view['yscart'], '' !== $view['yscart'] ); ?>
			<div class="ys-am-2fa-row">
				<?php
				$ys_am_choice(
					'[social_member]',
					__( '會員設定了兩步驟，又用 Google、LINE 這類帳號登入時', 'ys-admin-menu' ),
					[
						'skip' => __( '不用再驗證', 'ys-admin-menu' ),
						'ask'  => __( '也要驗證', 'ys-admin-menu' ),
					],
					$ys_am_v['social_member']
				);
				?>
				<p class="ysca-field__hint"><?php esc_html_e( '後台帳號與必須設定的人一律要驗證。', 'ys-admin-menu' ); ?></p>
			</div>
		</div>
	</section>

	<div class="ys-admin-savebar">
		<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存', 'ys-admin-menu' ); ?></button>
	</div>
</form>
