<?php
/**
 * 「遠端備份」分頁的備份紀錄：現在的狀況、立即上傳、每一天的結果。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

use YangSheep\AdminMenu\Admin\YSHistoryAdmin;
use YangSheep\AdminMenu\Admin\YSRemoteAdmin;
use YangSheep\AdminMenu\Remote\YSRemoteBackup;

defined( 'ABSPATH' ) || exit;

/** @var array{enabled:bool,rows:array<int,array<string,mixed>>,page:int,pages:int,left:int,ok_at:int,next_at:int,error:string,error_at:int,warning:string,delete_error:string} $data */
$ys_am_states = [
	'done'    => __( '已上傳', 'ys-admin-menu' ),
	'doing'   => __( '上傳中', 'ys-admin-menu' ),
	'failed'  => __( '沒有成功', 'ys-admin-menu' ),
	'deleted' => __( '到期已刪除', 'ys-admin-menu' ),
	'gone'    => __( '遠端已經沒有', 'ys-admin-menu' ),
	'kept'    => __( '跟紀錄不同，沒有刪除', 'ys-admin-menu' ),
];
$ys_am_line   = [];
if ( $data['ok_at'] > 0 ) {
	/* translators: %s: date and time */
	$ys_am_line[] = sprintf( __( '上次成功 %s', 'ys-admin-menu' ), YSRemoteAdmin::time( $data['ok_at'] ) );
}
if ( $data['next_at'] > 0 ) {
	/* translators: %s: date and time */
	$ys_am_line[] = sprintf( __( '下次自動上傳 %s', 'ys-admin-menu' ), YSRemoteAdmin::time( max( $data['next_at'], time() ) ) );
}
if ( $data['left'] > 0 ) {
	/* translators: %d: number of days */
	$ys_am_line[] = sprintf( __( '還有 %d 天沒上傳', 'ys-admin-menu' ), $data['left'] );
}
?>
<div class="ysca-card__head ys-am-remote__loghead">
	<h2 class="ysca-card__title"><?php esc_html_e( '備份紀錄', 'ys-admin-menu' ); ?></h2>
	<?php if ( $data['enabled'] ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ys-am-remote__run">
			<input type="hidden" name="action" value="<?php echo esc_attr( YSRemoteAdmin::ACTION ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSRemoteAdmin::ACTION ) ); ?>">
			<input type="hidden" name="first" value="1">
			<button type="submit" name="do" value="run" class="ysca-btn ysca-btn--sm"><?php esc_html_e( '立即上傳', 'ys-admin-menu' ); ?></button>
		</form>
	<?php endif; ?>
</div>
<div class="ysca-card__body">
	<?php if ( [] !== $ys_am_line ) : ?>
		<p class="ysca-field__hint ys-am-remote__line"><?php echo esc_html( implode( '，', $ys_am_line ) ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $data['error'] ) : ?>
		<p class="ys-am-error" role="alert"><?php echo esc_html( YSRemoteAdmin::time( $data['error_at'] ) . ' ' . $data['error'] ); ?></p>
	<?php elseif ( '' !== $data['warning'] ) : ?>
		<p class="ys-am-error" role="alert"><?php echo esc_html( $data['warning'] ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $data['delete_error'] ) : ?>
		<p class="ys-am-error" role="alert"><?php echo esc_html( __( '到期的檔案沒有刪掉。', 'ys-admin-menu' ) . $data['delete_error'] ); ?></p>
	<?php endif; ?>

	<?php if ( [] === $data['rows'] && [] === $ys_am_line ) : ?>
		<p class="ysca-field__hint"><?php esc_html_e( '還沒有上傳過。', 'ys-admin-menu' ); ?></p>
	<?php elseif ( [] !== $data['rows'] ) : ?>
		<div class="ys-admin-table-frame">
			<table class="ysca-table ys-admin-table--compact ys-am-remote__table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( '日期', 'ys-admin-menu' ); ?></th>
						<th scope="col"><?php esc_html_e( '狀態', 'ys-admin-menu' ); ?></th>
						<th scope="col"><?php esc_html_e( '筆數', 'ys-admin-menu' ); ?></th>
						<th scope="col" class="ys-am-wide"><?php esc_html_e( '大小', 'ys-admin-menu' ); ?></th>
						<th scope="col" class="ys-am-wide"><?php esc_html_e( '存到哪裡', 'ys-admin-menu' ); ?></th>
						<th scope="col" class="ys-am-wide"><?php esc_html_e( '上傳時間', 'ys-admin-menu' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $data['rows'] as $ys_am_row ) : ?>
						<?php $ys_am_known = ! in_array( $ys_am_row['state'], [ 'failed', 'doing' ], true ); ?>
						<tr>
							<td><?php echo esc_html( $ys_am_row['day'] ); ?></td>
							<td><?php echo esc_html( $ys_am_states[ $ys_am_row['state'] ] ?? $ys_am_row['state'] ); ?></td>
							<td><?php echo $ys_am_known ? esc_html( number_format_i18n( $ys_am_row['total'] ) ) : ''; ?></td>
							<td class="ys-am-wide"><?php echo $ys_am_known ? esc_html( (string) size_format( $ys_am_row['bytes'] ) ) : ''; ?></td>
							<td class="ys-am-wide"><?php echo $ys_am_known ? esc_html( YSRemoteBackup::target( $ys_am_row['target'] )::label() ) : ''; ?></td>
							<td class="ys-am-wide"><?php echo $ys_am_known ? esc_html( YSRemoteAdmin::time( $ys_am_row['uploaded_at'] ) ) : ''; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php if ( $data['pages'] > 1 ) : ?>
			<nav class="ys-am-remote__pages" aria-label="<?php esc_attr_e( '備份紀錄分頁', 'ys-admin-menu' ); ?>">
				<?php if ( $data['page'] > 1 ) : ?>
					<a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( YSHistoryAdmin::url( [ 'tab' => 'remote', 'log_page' => $data['page'] - 1 ] ) ); ?>"><?php esc_html_e( '較新', 'ys-admin-menu' ); ?></a>
				<?php endif; ?>
				<?php /* translators: 1: page number, 2: number of pages */ ?>
				<span class="ysca-field__hint"><?php echo esc_html( sprintf( __( '第 %1$d 頁，共 %2$d 頁', 'ys-admin-menu' ), $data['page'], $data['pages'] ) ); ?></span>
				<?php if ( $data['page'] < $data['pages'] ) : ?>
					<a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( YSHistoryAdmin::url( [ 'tab' => 'remote', 'log_page' => $data['page'] + 1 ] ) ); ?>"><?php esc_html_e( '較舊', 'ys-admin-menu' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php endif; ?>
</div>
