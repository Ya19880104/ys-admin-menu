<?php
/**
 * 「遠端備份」分頁（YSRemoteAdmin::render_tab()）。頁首與分頁列由「操作歷史」頁印。
 *
 * 選了哪個目的地、哪一種服務才顯示哪些欄位，都用 CSS 的 :has() 判斷：沒有 JavaScript 也照樣切換。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

use YangSheep\AdminMenu\Admin\YSAdminUi;
use YangSheep\AdminMenu\Admin\YSRemoteAdmin;
use YangSheep\AdminMenu\Remote\YSRemoteBackup;
use YangSheep\AdminMenu\Remote\YSRemoteSettings;

defined( 'ABSPATH' ) || exit;

/** @var array{enabled:bool,target:string,keep:int,ftp:array<string,mixed>,s3:array<string,string>} $settings */
/** @var array<string,string> $parts 已經跳脫的 HTML。 */
/** @var array{ok:bool,message:string,error:string} $flash */

$ys_am_ftp    = $settings['ftp'];
$ys_am_s3     = $settings['s3'];
$ys_am_custom = ! in_array( $settings['keep'], YSRemoteSettings::KEEP_CHOICES, true );
?>
<div class="ys-admin-stack ys-am-remote" id="ys-am-remote"
	data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
	data-toast="<?php echo esc_attr( $flash['message'] ); ?>"
	data-toast-type="<?php echo $flash['ok'] ? 'success' : 'danger'; ?>">

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ysca-card ys-am-remote__form" id="ys-am-remote-form" autocomplete="off">
		<input type="hidden" name="action" value="<?php echo esc_attr( YSRemoteAdmin::ACTION ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSRemoteAdmin::ACTION ) ); ?>">
		<?php // 在輸入框按 Enter 等於按第一個送出按鈕：放一個看不到的「儲存」在最前面，才不會變成連線 Google。 ?>
		<button type="submit" name="do" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e( '儲存', 'ys-admin-menu' ); ?></button>

		<?php echo YSAdminUi::card_switch( __( '遠端備份', 'ys-admin-menu' ), [ 'name' => 'enabled', 'on' => (bool) $settings['enabled'] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card_switch 內已逐欄 escape ?>

		<div class="ysca-card__body">
			<fieldset class="ys-am-remote__targets">
				<legend class="ysca-field__label"><?php esc_html_e( '存到哪裡', 'ys-admin-menu' ); ?></legend>
				<?php foreach ( YSRemoteSettings::TARGETS as $ys_am_id ) : ?>
					<?php $ys_am_target = YSRemoteBackup::target( $ys_am_id ); ?>
					<label class="ys-am-remote__target">
						<input type="radio" name="target" value="<?php echo esc_attr( $ys_am_id ); ?>" <?php checked( $ys_am_id, $settings['target'] ); ?> <?php disabled( '' !== $ys_am_target::unavailable_reason() && $ys_am_id !== $settings['target'] ); ?>>
						<span><?php echo esc_html( $ys_am_target::label() ); ?></span>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<?php foreach ( YSRemoteSettings::TARGETS as $ys_am_id ) : ?>
				<?php if ( '' !== YSRemoteBackup::target( $ys_am_id )::unavailable_reason() ) : ?>
					<p class="ysca-field__hint"><?php echo esc_html( YSRemoteBackup::target( $ys_am_id )::label() . '：' . YSRemoteBackup::target( $ys_am_id )::unavailable_reason() ); ?></p>
				<?php endif; ?>
			<?php endforeach; ?>

			<div class="ys-am-remote__panel" data-target="ftp">
				<div class="ys-admin-grid-2">
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-ftp-protocol"><?php esc_html_e( '連線方式', 'ys-admin-menu' ); ?></label>
						<select class="ysca-select" id="ys-am-ftp-protocol" name="ftp[protocol]">
							<?php foreach ( YSRemoteSettings::protocol_names() as $ys_am_id => $ys_am_label ) : ?>
								<?php $ys_am_note = YSRemoteAdmin::protocol_note( $ys_am_id ); ?>
								<option value="<?php echo esc_attr( $ys_am_id ); ?>" <?php selected( $ys_am_id, $ys_am_ftp['protocol'] ); ?> <?php disabled( '' !== $ys_am_note && $ys_am_id !== $ys_am_ftp['protocol'] ); ?>><?php echo esc_html( $ys_am_label . ( '' !== $ys_am_note ? '：' . $ys_am_note : '' ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="ysca-field__hint ys-am-remote__plain"><?php esc_html_e( '密碼與檔案在路上不會加密。主機支援的話，請選 FTPS。', 'ys-admin-menu' ); ?></p>
						<p class="ysca-field__hint ys-am-remote__ftps"><?php esc_html_e( 'FTPS 連線有加密，但不會檢查主機的憑證。', 'ys-admin-menu' ); ?></p>
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-ftp-host"><?php esc_html_e( '主機', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-ftp-host" name="ftp[host]" value="<?php echo esc_attr( $ys_am_ftp['host'] ); ?>" placeholder="ftp.example.com" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-ftp-user"><?php esc_html_e( '帳號', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-ftp-user" name="ftp[user]" value="<?php echo esc_attr( $ys_am_ftp['user'] ); ?>" autocomplete="off" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-ftp-password"><?php esc_html_e( '密碼', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="password" id="ys-am-ftp-password" name="ftp_password" value="" placeholder="<?php echo esc_attr( YSRemoteAdmin::secret_hint( 'ftp_password' ) ); ?>" autocomplete="new-password">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-ftp-folder"><?php esc_html_e( '資料夾', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-ftp-folder" name="ftp[folder]" value="<?php echo esc_attr( $ys_am_ftp['folder'] ); ?>" placeholder="backup/history" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-ftp-port"><?php esc_html_e( '連接埠', 'ys-admin-menu' ); ?></label>
						<?php // 範圍由 JavaScript 加上，原因同下面的自訂天數。 ?>
						<input class="ysca-input ys-admin-w-sm" type="number" id="ys-am-ftp-port" name="ftp[port]" data-max="65535" value="<?php echo $ys_am_ftp['port'] > 0 ? (int) $ys_am_ftp['port'] : ''; ?>" placeholder="<?php esc_attr_e( '自動', 'ys-admin-menu' ); ?>">
					</div>
				</div>
			</div>

			<div class="ys-am-remote__panel" data-target="s3">
				<div class="ys-admin-grid-2">
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-s3-service"><?php esc_html_e( '服務', 'ys-admin-menu' ); ?></label>
						<select class="ysca-select" id="ys-am-s3-service" name="s3[service]">
							<?php foreach ( YSRemoteSettings::service_names() as $ys_am_id => $ys_am_label ) : ?>
								<option value="<?php echo esc_attr( $ys_am_id ); ?>" <?php selected( $ys_am_id, $ys_am_s3['service'] ); ?>><?php echo esc_html( $ys_am_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="ysca-field" data-service="r2 custom">
						<label class="ysca-field__label" for="ys-am-s3-endpoint"><?php esc_html_e( '服務網址', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-s3-endpoint" name="s3[endpoint]" value="<?php echo esc_attr( $ys_am_s3['endpoint'] ); ?>" placeholder="https://" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field" data-service="aws wasabi custom">
						<label class="ysca-field__label" for="ys-am-s3-region"><?php esc_html_e( '區域', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-s3-region" name="s3[region]" value="<?php echo esc_attr( $ys_am_s3['region'] ); ?>" placeholder="ap-northeast-1" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-s3-bucket"><?php esc_html_e( '儲存桶', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-s3-bucket" name="s3[bucket]" value="<?php echo esc_attr( $ys_am_s3['bucket'] ); ?>" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-s3-folder"><?php esc_html_e( '資料夾', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-s3-folder" name="s3[folder]" value="<?php echo esc_attr( $ys_am_s3['folder'] ); ?>" placeholder="backup/history" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-s3-key"><?php esc_html_e( '存取金鑰 ID', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="text" id="ys-am-s3-key" name="s3[key]" value="<?php echo esc_attr( $ys_am_s3['key'] ); ?>" autocomplete="off" spellcheck="false" autocapitalize="off">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-am-s3-secret"><?php esc_html_e( '私密金鑰', 'ys-admin-menu' ); ?></label>
						<input class="ysca-input" type="password" id="ys-am-s3-secret" name="s3_secret" value="" placeholder="<?php echo esc_attr( YSRemoteAdmin::secret_hint( 's3_secret' ) ); ?>" autocomplete="new-password">
						<p class="ysca-field__hint"><?php esc_html_e( '只要開這個資料夾的寫入、讀取、列出、刪除權限。', 'ys-admin-menu' ); ?></p>
					</div>
					<div class="ysca-field" data-service="custom">
						<label class="ysca-field__label" for="ys-am-s3-style"><?php esc_html_e( '網址格式', 'ys-admin-menu' ); ?></label>
						<select class="ysca-select" id="ys-am-s3-style" name="s3[style]">
							<?php foreach ( YSRemoteSettings::style_names() as $ys_am_id => $ys_am_label ) : ?>
								<option value="<?php echo esc_attr( $ys_am_id ); ?>" <?php selected( $ys_am_id, $ys_am_s3['style'] ); ?>><?php echo esc_html( $ys_am_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
			</div>

			<div class="ys-am-remote__panel" data-target="google" data-part="google"><?php echo $parts['google']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 樣板裡已逐欄跳脫 ?></div>

			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-am-remote-keep"><?php esc_html_e( '遠端保留', 'ys-admin-menu' ); ?></label>
				<div class="ys-am-remote__keep">
					<select class="ysca-select" id="ys-am-remote-keep" name="keep">
						<?php foreach ( YSRemoteSettings::KEEP_CHOICES as $ys_am_days ) : ?>
							<option value="<?php echo (int) $ys_am_days; ?>" <?php selected( ! $ys_am_custom && $ys_am_days === $settings['keep'] ); ?>><?php echo esc_html( YSRemoteAdmin::keep_name( $ys_am_days ) ); ?></option>
						<?php endforeach; ?>
						<option value="custom" <?php selected( $ys_am_custom ); ?>><?php esc_html_e( '自訂天數', 'ys-admin-menu' ); ?></option>
					</select>
					<span class="ys-am-remote__days">
						<?php // 範圍由 JavaScript 加上：寫在這裡的話，沒有 JavaScript 時藏起來的欄位會擋住儲存，店家看不出原因。 ?>
						<input class="ysca-input" type="number" name="keep_days" data-max="<?php echo (int) YSRemoteSettings::KEEP_MAX; ?>" value="<?php echo $settings['keep'] > 0 ? (int) $settings['keep'] : 365; ?>" aria-label="<?php esc_attr_e( '自訂天數', 'ys-admin-menu' ); ?>" aria-describedby="ys-am-remote-days-error"> <?php esc_html_e( '天', 'ys-admin-menu' ); ?>
					</span>
				</div>
				<p class="ys-am-error" id="ys-am-remote-days-error" role="alert" hidden><?php
					/* translators: %d: largest number of days */
					echo esc_html( sprintf( __( '請填 1～%d。', 'ys-admin-menu' ), YSRemoteSettings::KEEP_MAX ) );
				?></p>
			</div>

			<?php if ( '' !== $flash['message'] ) : ?>
				<noscript><p class="ysca-field__hint"><?php echo esc_html( $flash['message'] ); ?></p></noscript>
			<?php endif; ?>
			<div data-part="result" class="ys-am-remote__result" aria-live="polite"><?php echo $parts['result']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 樣板裡已逐欄跳脫 ?></div>

			<div class="ys-admin-actions ys-am-remote__actions">
				<button type="submit" name="do" value="save" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存', 'ys-admin-menu' ); ?></button>
				<button type="submit" name="do" value="test" class="ysca-btn"><?php esc_html_e( '測試連線', 'ys-admin-menu' ); ?></button>
			</div>
		</div>
	</form>

	<section class="ysca-card" data-part="log" aria-label="<?php esc_attr_e( '備份紀錄', 'ys-admin-menu' ); ?>"><?php echo $parts['log']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 樣板裡已逐欄跳脫 ?></section>
</div>
