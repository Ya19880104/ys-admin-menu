<?php
/**
 * v1.13.0：「兩步驟登入 › 使用者」（YSTwoFactorAdmin::render()）：每個人的狀態與動作、目前被鎖住的 IP。
 *
 * @package YangSheep\AdminMenu
 */

use YangSheep\AdminMenu\Admin\YSLoginSecurityAdmin;
use YangSheep\AdminMenu\Admin\YSTwoFactorAdmin;
use YangSheep\AdminMenu\Admin\YSTwoFactorProfile;
use YangSheep\AdminMenu\Admin\YSTwoFactorUsers;

defined( 'ABSPATH' ) || exit;

/** @var string $blocked 整個功能在這個站不能用的原因。 */
/** @var bool $active 功能開著。 */
/** @var array{state:string,role:string,s:string,paged:int} $filters */
/** @var array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int} $list */
/** @var array<string,array{name:string,staff:bool,admin:bool,unsure:bool}> $roles */
/** @var array<int,array{key:string,label:string,username:string,until:int}> $locked */

$ys_am_state_names = [
	'grace'      => __( '緩衝中', 'ys-admin-menu' ),
	'expired'    => __( '已到期', 'ys-admin-menu' ),
	'locked'     => __( '已暫停', 'ys-admin-menu' ),
	'configured' => __( '已啟用', 'ys-admin-menu' ),
	'optional'   => __( '還沒設定', 'ys-admin-menu' ),
	'none'       => __( '不需要', 'ys-admin-menu' ),
	'recover'    => __( '需要重新設定', 'ys-admin-menu' ),
	'unknown'    => __( '暫時問不出來', 'ys-admin-menu' ),
];

/** 狀態旁邊的一句補充。 */
$ys_am_state_note = static function ( array $row ): string {
	if ( 'grace' === $row['state'] ) {
		/* translators: %d: days left */
		$left = sprintf( __( '剩 %d 天', 'ys-admin-menu' ), $row['days_left'] );
		return $row['weak'] ? $left . __( '，只有 Email 還不夠', 'ys-admin-menu' ) : $left;
	}
	if ( 'locked' === $row['state'] ) {
		/* translators: %d: minutes left */
		return sprintf( __( '再 %d 分鐘', 'ys-admin-menu' ), $row['minutes'] );
	}
	$notes = [
		'expired' => __( '下次登入要先設定', 'ys-admin-menu' ),
		'recover' => __( '原本的方式都不能用了', 'ys-admin-menu' ),
		'unknown' => __( '別的外掛出錯了，原因在網站的錯誤紀錄', 'ys-admin-menu' ),
	];
	return $notes[ $row['state'] ] ?? '';
};
$ys_am_badges = [ 'configured' => 'success', 'expired' => 'danger', 'locked' => 'danger', 'recover' => 'danger' ];
$ys_am_back   = YSTwoFactorUsers::filter_args( array_merge( $filters, [ 'paged' => $list['page'] ] ) );

if ( ! $active ) :
	?>
	<section class="ysca-card"><div class="ysca-card__body"><p class="ysca-field__hint">
		<?php if ( '' !== $blocked ) : ?>
			<?php echo esc_html( $blocked ); ?>
		<?php else : ?>
			<?php esc_html_e( '兩步驟登入還沒開啟。', 'ys-admin-menu' ); ?> <a href="<?php echo esc_url( YSTwoFactorAdmin::url() ); ?>"><?php esc_html_e( '去開啟', 'ys-admin-menu' ); ?></a>
		<?php endif; ?>
	</p></div></section>
	<?php
else :
	?>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="ysca-filter-bar ys-am-2fa-filter" role="search">
		<input type="hidden" name="page" value="<?php echo esc_attr( YSTwoFactorAdmin::PAGE_SLUG ); ?>">
		<input type="hidden" name="tab" value="users">
		<label class="screen-reader-text" for="ys-am-2fa-s"><?php esc_html_e( '搜尋使用者', 'ys-admin-menu' ); ?></label>
		<input type="search" class="ysca-input" id="ys-am-2fa-s" name="s" value="<?php echo esc_attr( $filters['s'] ); ?>" placeholder="<?php esc_attr_e( '帳號、名稱或 Email', 'ys-admin-menu' ); ?>">
		<label class="screen-reader-text" for="ys-am-2fa-state"><?php esc_html_e( '狀態', 'ys-admin-menu' ); ?></label>
		<select class="ysca-select" id="ys-am-2fa-state" name="state">
			<option value=""><?php esc_html_e( '全部狀態', 'ys-admin-menu' ); ?></option>
			<?php foreach ( YSTwoFactorUsers::STATES as $ys_am_state ) : ?>
				<option value="<?php echo esc_attr( $ys_am_state ); ?>"<?php selected( $ys_am_state, $filters['state'] ); ?>><?php echo esc_html( $ys_am_state_names[ $ys_am_state ] ); ?></option>
			<?php endforeach; ?>
		</select>
		<label class="screen-reader-text" for="ys-am-2fa-role"><?php esc_html_e( '角色', 'ys-admin-menu' ); ?></label>
		<select class="ysca-select" id="ys-am-2fa-role" name="role">
			<option value=""><?php esc_html_e( '全部角色', 'ys-admin-menu' ); ?></option>
			<?php foreach ( $roles as $ys_am_slug => $ys_am_role ) : ?>
				<option value="<?php echo esc_attr( $ys_am_slug ); ?>"<?php selected( $ys_am_slug, $filters['role'] ); ?>><?php echo esc_html( $ys_am_role['name'] ); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="submit" class="ysca-btn"><?php esc_html_e( '搜尋', 'ys-admin-menu' ); ?></button>
	</form>

	<div class="ys-admin-table-frame ys-am-2fa-frame">
		<table class="ysca-table ys-admin-table--compact ys-am-2fa-users">
			<thead><tr>
				<th scope="col"><?php esc_html_e( '使用者', 'ys-admin-menu' ); ?></th>
				<th scope="col"><?php esc_html_e( '角色', 'ys-admin-menu' ); ?></th>
				<th scope="col"><?php esc_html_e( '狀態', 'ys-admin-menu' ); ?></th>
				<th scope="col"><?php esc_html_e( '方式', 'ys-admin-menu' ); ?></th>
				<th scope="col"><?php esc_html_e( '最後通過', 'ys-admin-menu' ); ?></th>
				<th scope="col"><?php esc_html_e( '應用程式密碼', 'ys-admin-menu' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( '動作', 'ys-admin-menu' ); ?></span></th>
			</tr></thead>
			<tbody>
				<?php if ( [] === $list['rows'] ) : ?>
					<tr class="ysca-empty-row"><td colspan="7"><?php esc_html_e( '沒有符合的使用者。', 'ys-admin-menu' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $list['rows'] as $ys_am_row ) :
					$ys_am_user    = $ys_am_row['user'];
					$ys_am_id      = (int) $ys_am_user->ID;
					$ys_am_actions = YSTwoFactorUsers::available( $ys_am_row );
					$ys_am_note    = $ys_am_state_note( $ys_am_row );
					$ys_am_none    = 'none' === $ys_am_row['state'];
					?>
					<tr class="ys-am-2fa-user">
						<th scope="row">
							<?php echo esc_html( $ys_am_user->user_login ); ?>
							<?php if ( $ys_am_user->display_name !== $ys_am_user->user_login ) : ?>
								<span class="ys-am-2fa-sub"><?php echo esc_html( $ys_am_user->display_name ); ?></span>
							<?php endif; ?>
						</th>
						<td data-label="<?php esc_attr_e( '角色', 'ys-admin-menu' ); ?>"><?php echo esc_html( [] === $ys_am_row['roles'] ? '—' : implode( '、', $ys_am_row['roles'] ) ); ?></td>
						<td data-label="<?php esc_attr_e( '狀態', 'ys-admin-menu' ); ?>">
							<span>
								<span class="<?php echo esc_attr( isset( $ys_am_badges[ $ys_am_row['state'] ] ) ? 'ysca-badge ysca-badge--' . $ys_am_badges[ $ys_am_row['state'] ] : ( $ys_am_none ? 'ys-am-2fa-muted' : 'ys-am-2fa-state' ) ); ?>"><?php echo esc_html( $ys_am_state_names[ $ys_am_row['state'] ] ); ?></span>
								<?php if ( '' !== $ys_am_note ) : ?>
									<span class="ys-am-2fa-muted"><?php echo esc_html( $ys_am_note ); ?></span>
								<?php endif; ?>
							</span>
						</td>
						<td data-label="<?php esc_attr_e( '方式', 'ys-admin-menu' ); ?>"<?php echo $ys_am_none || [] === $ys_am_row['methods'] ? ' class="is-empty"' : ''; ?>><?php echo esc_html( $ys_am_none || [] === $ys_am_row['methods'] ? '—' : implode( '、', $ys_am_row['methods'] ) ); ?></td>
						<td data-label="<?php esc_attr_e( '最後通過', 'ys-admin-menu' ); ?>"<?php echo $ys_am_row['last_pass'] > 0 ? '' : ' class="is-empty"'; ?>><?php echo esc_html( $ys_am_row['last_pass'] > 0 ? wp_date( 'Y-m-d H:i', $ys_am_row['last_pass'] ) : '—' ); ?></td>
						<td data-label="<?php esc_attr_e( '應用程式密碼', 'ys-admin-menu' ); ?>"<?php echo $ys_am_row['app_passwords'] > 0 ? '' : ' class="is-empty"'; ?>>
							<?php
							/* translators: %d: number of application passwords */
							echo esc_html( $ys_am_row['app_passwords'] > 0 ? sprintf( __( '%d 組', 'ys-admin-menu' ), $ys_am_row['app_passwords'] ) : '—' );
							?>
						</td>
						<td class="ys-am-2fa-user__act">
							<?php if ( [] !== $ys_am_actions ) : ?>
								<button type="button" class="ysca-btn ysca-btn--sm" aria-expanded="false" aria-controls="ys-am-2fa-more-<?php echo esc_attr( (string) $ys_am_id ); ?>" data-ys-am-2fa-more><?php esc_html_e( '管理', 'ys-admin-menu' ); ?><span class="screen-reader-text"> <?php echo esc_html( $ys_am_user->user_login ); ?></span></button>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( [] !== $ys_am_actions ) : ?>
						<tr class="ys-am-2fa-more" id="ys-am-2fa-more-<?php echo esc_attr( (string) $ys_am_id ); ?>" hidden><td colspan="7">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( YSTwoFactorAdmin::ACTION_USER ); ?>">
								<input type="hidden" name="user" value="<?php echo esc_attr( (string) $ys_am_id ); ?>">
								<?php foreach ( $ys_am_back as $ys_am_key => $ys_am_value ) : ?>
									<input type="hidden" name="back[<?php echo esc_attr( $ys_am_key ); ?>]" value="<?php echo esc_attr( $ys_am_value ); ?>">
								<?php endforeach; ?>
								<?php foreach ( $ys_am_actions as $ys_am_do ) : ?>
									<input type="hidden" name="nonce_<?php echo esc_attr( $ys_am_do ); ?>" value="<?php echo esc_attr( wp_create_nonce( YSTwoFactorUsers::nonce_action( $ys_am_do, $ys_am_id ) ) ); ?>">
								<?php endforeach; ?>
								<dl class="ys-am-2fa-acts">
									<?php if ( in_array( 'extend', $ys_am_actions, true ) || in_array( 'unextend', $ys_am_actions, true ) ) : ?>
										<div>
											<dt><?php esc_html_e( '設定期限', 'ys-admin-menu' ); ?></dt>
											<dd>
												<?php if ( $ys_am_row['deadline'] > 0 ) : ?>
													<span><?php echo esc_html( wp_date( 'Y-m-d H:i', $ys_am_row['deadline'] ) ); ?></span>
												<?php endif; ?>
												<?php if ( in_array( 'extend', $ys_am_actions, true ) ) : ?>
													<span class="ys-am-2fa-muted"><?php esc_html_e( '從現在起再給', 'ys-admin-menu' ); ?></span>
													<?php foreach ( YSTwoFactorUsers::EXTEND_DAYS as $ys_am_d ) : ?>
														<button type="submit" class="ysca-btn ysca-btn--sm" name="days" value="<?php echo esc_attr( (string) $ys_am_d ); ?>">
															<?php
															/* translators: %d: days */
															echo esc_html( sprintf( __( '%d 天', 'ys-admin-menu' ), $ys_am_d ) );
															?>
														</button>
													<?php endforeach; ?>
												<?php endif; ?>
												<?php if ( in_array( 'unextend', $ys_am_actions, true ) ) : ?>
													<button type="submit" class="ysca-btn ysca-btn--sm" name="do" value="unextend"><?php esc_html_e( '取消延長', 'ys-admin-menu' ); ?></button>
												<?php endif; ?>
											</dd>
										</div>
									<?php endif; ?>
									<?php if ( in_array( 'remind', $ys_am_actions, true ) ) : ?>
										<div>
											<dt><?php esc_html_e( '提醒信', 'ys-admin-menu' ); ?></dt>
											<dd>
												<button type="submit" class="ysca-btn ysca-btn--sm" name="do" value="remind"><?php esc_html_e( '寄出', 'ys-admin-menu' ); ?></button>
												<span class="ys-am-2fa-muted"><?php echo esc_html( $ys_am_user->user_email ); ?></span>
											</dd>
										</div>
									<?php endif; ?>
									<?php if ( in_array( 'unlock', $ys_am_actions, true ) ) : ?>
										<div>
											<dt><?php esc_html_e( '輸錯太多次', 'ys-admin-menu' ); ?></dt>
											<dd><button type="submit" class="ysca-btn ysca-btn--sm" name="do" value="unlock"><?php esc_html_e( '解除暫停', 'ys-admin-menu' ); ?></button></dd>
										</div>
									<?php endif; ?>
									<div>
										<dt><?php esc_html_e( '登入中的裝置', 'ys-admin-menu' ); ?></dt>
										<dd>
											<button type="submit" class="ysca-btn ysca-btn--sm" name="do" value="logout"><?php echo esc_html( $ys_am_row['self'] ? __( '登出其他裝置', 'ys-admin-menu' ) : __( '全部登出', 'ys-admin-menu' ) ); ?></button>
											<span class="ys-am-2fa-muted"><?php esc_html_e( '兩步驟的設定不變。', 'ys-admin-menu' ); ?></span>
										</dd>
									</div>
									<?php if ( in_array( 'reset', $ys_am_actions, true ) ) : ?>
										<div>
											<dt><?php esc_html_e( '手機掉了', 'ys-admin-menu' ); ?></dt>
											<dd>
												<button type="submit" class="ysca-btn ysca-btn--sm" name="do" value="reset" data-confirm="<?php /* translators: %s: login name */ echo esc_attr( sprintf( __( '確定要重設 %s 的兩步驟登入？', 'ys-admin-menu' ), $ys_am_user->user_login ) ); ?>"><?php esc_html_e( '重設兩步驟', 'ys-admin-menu' ); ?></button>
												<span class="ys-am-2fa-muted"><?php esc_html_e( '清掉所有方式、備援碼與信任的裝置，並全部登出。', 'ys-admin-menu' ); ?></span>
											</dd>
										</div>
									<?php endif; ?>
									<?php if ( $ys_am_row['self'] ) : ?>
										<div>
											<dt><?php esc_html_e( '自己的方式', 'ys-admin-menu' ); ?></dt>
											<dd><a href="<?php echo esc_url( YSTwoFactorProfile::url() ); ?>"><?php esc_html_e( '到個人資料的兩步驟登入', 'ys-admin-menu' ); ?></a></dd>
										</div>
									<?php endif; ?>
								</dl>
							</form>
						</td></tr>
					<?php endif; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<?php if ( $list['total'] > 0 ) : ?>
		<nav class="ys-am-2fa-pages" aria-label="<?php esc_attr_e( '頁數', 'ys-admin-menu' ); ?>">
			<span>
				<?php
				/* translators: %s: number of people */
				echo esc_html( sprintf( __( '共 %s 人', 'ys-admin-menu' ), number_format_i18n( $list['total'] ) ) );
				?>
			</span>
			<?php
			if ( $list['pages'] > 1 ) :
				$ys_am_page_url = static fn( int $page ): string => YSTwoFactorAdmin::url( array_merge( [ 'tab' => 'users' ], YSTwoFactorUsers::filter_args( array_merge( $filters, [ 'paged' => $page ] ) ) ) );
				?>
				<?php if ( $list['page'] > 1 ) : ?>
					<a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( $ys_am_page_url( $list['page'] - 1 ) ); ?>"><?php esc_html_e( '上一頁', 'ys-admin-menu' ); ?></a>
				<?php endif; ?>
				<span>
					<?php
					/* translators: 1: current page, 2: number of pages */
					echo esc_html( sprintf( __( '第 %1$s／%2$s 頁', 'ys-admin-menu' ), number_format_i18n( $list['page'] ), number_format_i18n( $list['pages'] ) ) );
					?>
				</span>
				<?php if ( $list['page'] < $list['pages'] ) : ?>
					<a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( $ys_am_page_url( $list['page'] + 1 ) ); ?>"><?php esc_html_e( '下一頁', 'ys-admin-menu' ); ?></a>
				<?php endif; ?>
			<?php endif; ?>
		</nav>
	<?php endif; ?>
	<?php
endif;

if ( [] !== $locked ) :
	?>
	<section class="ysca-card">
		<div class="ysca-card__head"><h2 class="ysca-card__title"><?php esc_html_e( '輸錯太多次密碼、被鎖住的 IP', 'ys-admin-menu' ); ?></h2></div>
		<div class="ys-admin-table-frame ys-am-2fa-frame">
			<table class="ysca-table ys-admin-table--compact ys-am-2fa-users">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'IP', 'ys-admin-menu' ); ?></th>
					<th scope="col"><?php esc_html_e( '最後試的帳號', 'ys-admin-menu' ); ?></th>
					<th scope="col"><?php esc_html_e( '鎖到', 'ys-admin-menu' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( '動作', 'ys-admin-menu' ); ?></span></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $locked as $ys_am_ip ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $ys_am_ip['label'] ); ?></th>
							<td data-label="<?php esc_attr_e( '最後試的帳號', 'ys-admin-menu' ); ?>"><?php echo esc_html( '' !== $ys_am_ip['username'] ? $ys_am_ip['username'] : '—' ); ?></td>
							<td data-label="<?php esc_attr_e( '鎖到', 'ys-admin-menu' ); ?>"><?php echo esc_html( wp_date( 'Y-m-d H:i', $ys_am_ip['until'] ) ); ?></td>
							<td class="ys-am-2fa-user__act">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="<?php echo esc_attr( YSTwoFactorAdmin::ACTION_UNLOCK_IP ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSTwoFactorAdmin::ACTION_UNLOCK_IP ) ); ?>">
									<input type="hidden" name="lg_key" value="<?php echo esc_attr( $ys_am_ip['key'] ); ?>">
									<button type="submit" class="ysca-btn ysca-btn--sm"><?php esc_html_e( '解鎖', 'ys-admin-menu' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</section>
	<?php
endif;
