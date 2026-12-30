<?php
/**
 * 「遠端備份」選了 Google 雲端硬碟時的內容：連線、輸入代碼、已連線、需要重新連線。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

use YangSheep\AdminMenu\Admin\YSRemoteAdmin;

defined( 'ABSPATH' ) || exit;

/** @var array{status:string,waiting:?array{code:string,url:string,expires:int,interval:int},client:string,state:array<string,mixed>,error:string} $data */
$ys_am_status  = $data['status'];
$ys_am_waiting = $data['waiting'];
$ys_am_folder  = (string) ( $data['state']['google_folder'] ?? '' );
$ys_am_since   = (int) ( $data['state']['google_since'] ?? 0 );
?>
<?php if ( null !== $ys_am_waiting ) : ?>
	<div class="ys-am-code" data-google-waiting data-interval="<?php echo (int) $ys_am_waiting['interval']; ?>">
		<ol class="ys-am-code__steps">
			<li>
				<?php esc_html_e( '打開 Google 的頁面，用你自己的 Google 帳號登入。', 'ys-admin-menu' ); ?>
				<a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( $ys_am_waiting['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) preg_replace( '#^https?://(www\.)?#', '', $ys_am_waiting['url'] ) ); ?></a>
			</li>
			<li>
				<?php esc_html_e( '輸入這組代碼，再選擇允許。', 'ys-admin-menu' ); ?>
				<span class="ys-am-code__line">
					<code class="ys-am-code__value" id="ys-am-google-code"><?php echo esc_html( $ys_am_waiting['code'] ); ?></code>
					<button type="button" class="ysca-btn ysca-btn--sm" data-copy="#ys-am-google-code" hidden><?php esc_html_e( '複製', 'ys-admin-menu' ); ?></button>
				</span>
			</li>
		</ol>
		<p class="ysca-field__hint">
			<?php
			/* translators: %d: number of minutes */
			echo esc_html( sprintf( __( '只輸入這個畫面顯示的代碼，別人傳給你的不要輸入。代碼 %d 分鐘內有效。', 'ys-admin-menu' ), max( 1, (int) ceil( ( $ys_am_waiting['expires'] - time() ) / 60 ) ) ) );
			?>
		</p>
		<div class="ys-admin-actions">
			<button type="submit" name="do" value="google_poll" formnovalidate class="ysca-btn"><?php esc_html_e( '我已經輸入好了', 'ys-admin-menu' ); ?></button>
			<button type="submit" name="do" value="google_cancel" formnovalidate class="ysca-btn"><?php esc_html_e( '取消', 'ys-admin-menu' ); ?></button>
		</div>
	</div>
<?php elseif ( 'connected' === $ys_am_status ) : ?>
	<div class="ys-am-google">
		<span class="ys-am-google__state">
			<?php
			/* translators: %s: date */
			echo esc_html( $ys_am_since > 0 ? sprintf( __( '已連線（%s 起）', 'ys-admin-menu' ), wp_date( 'Y-m-d', $ys_am_since ) ) : __( '已連線', 'ys-admin-menu' ) );
			?>
		</span>
		<?php if ( '' !== $ys_am_folder ) : ?>
			<a href="<?php echo esc_url( 'https://drive.google.com/drive/folders/' . rawurlencode( $ys_am_folder ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '打開備份資料夾', 'ys-admin-menu' ); ?></a>
		<?php endif; ?>
		<button type="submit" name="do" value="google_disconnect" formnovalidate class="ysca-btn ysca-btn--sm"><?php esc_html_e( '解除連線', 'ys-admin-menu' ); ?></button>
	</div>
	<p class="ysca-field__hint">
		<?php esc_html_e( '解除連線後，Google 那邊的授權還在，要移除請到', 'ys-admin-menu' ); ?>
		<a href="https://myaccount.google.com/connections" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google 帳號的第三方連結', 'ys-admin-menu' ); ?></a>
	</p>
<?php else : ?>
	<div class="ys-admin-grid-2 ys-am-google-client">
		<div class="ysca-field">
			<label class="ysca-field__label" for="ys-am-google-client"><?php esc_html_e( '用戶端 ID', 'ys-admin-menu' ); ?></label>
			<input class="ysca-input" type="text" id="ys-am-google-client" name="google[client]" value="<?php echo esc_attr( $data['client'] ); ?>" placeholder="….apps.googleusercontent.com" autocomplete="off" spellcheck="false" autocapitalize="off">
		</div>
		<div class="ysca-field">
			<label class="ysca-field__label" for="ys-am-google-secret"><?php esc_html_e( '用戶端密鑰', 'ys-admin-menu' ); ?></label>
			<input class="ysca-input" type="password" id="ys-am-google-secret" name="google_client_secret" value="" placeholder="<?php echo esc_attr( YSRemoteAdmin::secret_hint( 'google_client_secret' ) ); ?>" autocomplete="new-password">
		</div>
	</div>
	<details class="ys-am-google-help" <?php echo '' === $data['client'] ? 'open' : ''; ?>>
		<summary><?php esc_html_e( '怎麼申請用戶端 ID 與密鑰（免費，做一次就好）', 'ys-admin-menu' ); ?></summary>
		<ol>
			<li>
				<a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '建立一個 Google Cloud 專案', 'ys-admin-menu' ); ?></a><?php esc_html_e( '，名稱自己取。後面每一步，先看頁面上方選的是不是這個專案。', 'ys-admin-menu' ); ?>
			</li>
			<li>
				<?php esc_html_e( '到', 'ys-admin-menu' ); ?> <a href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener noreferrer">Google Drive API</a> <?php esc_html_e( '按「啟用」。', 'ys-admin-menu' ); ?>
			</li>
			<li>
				<?php esc_html_e( '到', 'ys-admin-menu' ); ?> <a href="https://console.cloud.google.com/auth/overview" target="_blank" rel="noopener noreferrer">Google Auth Platform</a> <?php esc_html_e( '按「開始使用」，填應用程式名稱與你的 Email，對象選「外部」。', 'ys-admin-menu' ); ?>
			</li>
			<li>
				<?php esc_html_e( '到', 'ys-admin-menu' ); ?> <a href="https://console.cloud.google.com/auth/audience" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '目標對象', 'ys-admin-menu' ); ?></a> <?php esc_html_e( '按「發布應用程式」。沒有做這一步，連線 7 天後就會失效。', 'ys-admin-menu' ); ?>
			</li>
			<li>
				<?php esc_html_e( '到', 'ys-admin-menu' ); ?> <a href="https://console.cloud.google.com/auth/clients" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '用戶端', 'ys-admin-menu' ); ?></a> <?php esc_html_e( '建立一個，類型選「電視和受限制的輸入裝置」，把 ID 與密鑰貼到上面。密鑰只會顯示這一次。', 'ys-admin-menu' ); ?>
			</li>
		</ol>
	</details>
	<div class="ys-am-google">
		<?php if ( 'none' !== $ys_am_status ) : ?>
			<span class="ys-am-error"><?php echo esc_html( 'google_client' === ( $data['state']['google_lost'] ?? '' ) ? __( '用戶端 ID 或密鑰不對', 'ys-admin-menu' ) : __( '授權已失效', 'ys-admin-menu' ) ); ?></span>
		<?php endif; ?>
		<button type="submit" name="do" value="google_start" formnovalidate class="ysca-btn"><?php esc_html_e( '連線 Google 雲端硬碟', 'ys-admin-menu' ); ?></button>
		<?php if ( 'none' !== $ys_am_status ) : ?>
			<button type="submit" name="do" value="google_disconnect" formnovalidate class="ysca-btn"><?php esc_html_e( '解除連線', 'ys-admin-menu' ); ?></button>
		<?php endif; ?>
	</div>
	<?php if ( '' !== $data['error'] ) : ?>
		<p class="ys-am-error" role="alert"><?php echo esc_html( $data['error'] ); ?></p>
	<?php endif; ?>
	<p class="ysca-field__hint"><?php esc_html_e( '備份檔存在你連線的那個 Google 帳號裡，用的是它的空間。這項備份只看得到它自己放上去的檔案，看不到你雲端硬碟裡的其他東西。', 'ys-admin-menu' ); ?></p>
<?php endif; ?>
