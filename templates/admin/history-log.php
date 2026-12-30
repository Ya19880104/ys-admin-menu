<?php
/**
 * 「操作歷史」的「紀錄」分頁：篩選列、清單、展開的前後對照。由 history.php 載入。
 *
 * 沒有 JS 時「更多」與每一列的細節直接攤開，照樣能用。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

use YangSheep\AdminMenu\Admin\YSHistoryAdmin;
use YangSheep\AdminMenu\History\YSHistoryText;

defined( 'ABSPATH' ) || exit;

/** @var array<string,mixed> $view YSHistoryAdmin::log_view() */
/** @var null|array{text:string,ok:bool,at:string} $done */

$ys_am_f       = $view['f'];
$ys_am_more    = $view['more'] || 'custom' === $ys_am_f['when'];
$ys_am_periods = [
	''       => __( '全部時間', 'ys-admin-menu' ),
	'today'  => __( '今天', 'ys-admin-menu' ),
	'7'      => __( '最近 7 天', 'ys-admin-menu' ),
	'30'     => __( '最近 30 天', 'ys-admin-menu' ),
	'custom' => __( '自訂日期', 'ys-admin-menu' ),
];
$ys_am_levels  = [
	''        => __( '全部', 'ys-admin-menu' ),
	'notice'  => __( '重要的', 'ys-admin-menu' ),
	'warning' => __( '只看要注意的', 'ys-admin-menu' ),
];
$ys_am_options = static function ( array $items, string $now ): void {
	foreach ( $items as $value => $label ) {
		echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $now, false ) . '>' . esc_html( (string) $label ) . '</option>';
	}
};
$ys_am_filtering = [] !== array_diff_key( $view['args'], [ 'object' => 1 ] );
$ys_am_clear     = YSHistoryAdmin::url( '' !== $ys_am_f['object'] ? [ 'object' => rawurlencode( $ys_am_f['object'] ) ] : [] );
?>
<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="ysca-filter-bar ys-am-hf" role="search" data-ys-am-filter>
	<input type="hidden" name="page" value="<?php echo esc_attr( YSHistoryAdmin::PAGE_SLUG ); ?>">
	<?php if ( '' !== $ys_am_f['object'] ) : ?>
		<input type="hidden" name="object" value="<?php echo esc_attr( $ys_am_f['object'] ); ?>">
	<?php endif; ?>
	<input type="search" class="ysca-input ys-am-hf__search" name="s" value="<?php echo esc_attr( $ys_am_f['s'] ); ?>" placeholder="<?php esc_attr_e( '搜尋名稱、帳號或 IP', 'ys-admin-menu' ); ?>" aria-label="<?php esc_attr_e( '搜尋名稱、帳號或 IP', 'ys-admin-menu' ); ?>">
	<select class="ysca-select" name="when" aria-label="<?php esc_attr_e( '日期', 'ys-admin-menu' ); ?>" data-ys-am-when><?php $ys_am_options( $ys_am_periods, $ys_am_f['when'] ); ?></select>
	<select class="ysca-select" name="source" aria-label="<?php esc_attr_e( '來源', 'ys-admin-menu' ); ?>"><?php $ys_am_options( [ '' => __( '全部來源', 'ys-admin-menu' ) ] + $view['sources'], $ys_am_f['source'] ); ?></select>
	<select class="ysca-select" name="who" aria-label="<?php esc_attr_e( '操作者', 'ys-admin-menu' ); ?>"><?php $ys_am_options( [ '' => __( '全部操作者', 'ys-admin-menu' ) ] + $view['actors'], $ys_am_f['who'] ); ?></select>
	<select class="ysca-select" name="act" aria-label="<?php esc_attr_e( '動作', 'ys-admin-menu' ); ?>">
		<option value=""><?php esc_html_e( '全部動作', 'ys-admin-menu' ); ?></option>
		<?php foreach ( $view['actions'] as $ys_am_group ) : ?>
			<optgroup label="<?php echo esc_attr( $ys_am_group['label'] ); ?>"><?php $ys_am_options( $ys_am_group['items'], $ys_am_f['act'] ); ?></optgroup>
		<?php endforeach; ?>
	</select>
	<div class="ys-am-hf__buttons">
		<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '篩選', 'ys-admin-menu' ); ?></button>
		<button type="button" class="ysca-btn hide-if-no-js" aria-expanded="<?php echo $ys_am_more ? 'true' : 'false'; ?>" aria-controls="ys-am-hf-more" data-ys-am-more><?php esc_html_e( '更多', 'ys-admin-menu' ); ?></button>
	</div>
	<div class="ys-am-hf__more<?php echo $ys_am_more ? ' is-open' : ''; ?>" id="ys-am-hf-more">
		<label><span><?php esc_html_e( '從這天', 'ys-admin-menu' ); ?></span><input type="date" class="ysca-input" name="from" value="<?php echo esc_attr( $ys_am_f['from'] ); ?>" data-ys-am-date></label>
		<label><span><?php esc_html_e( '到這天', 'ys-admin-menu' ); ?></span><input type="date" class="ysca-input" name="to" value="<?php echo esc_attr( $ys_am_f['to'] ); ?>" data-ys-am-date></label>
		<label><span><?php esc_html_e( '從哪裡', 'ys-admin-menu' ); ?></span><select class="ysca-select" name="origin"><?php $ys_am_options( [ '' => __( '全部', 'ys-admin-menu' ) ] + YSHistoryText::origins(), $ys_am_f['origin'] ); ?></select></label>
		<label><span><?php esc_html_e( '重要程度', 'ys-admin-menu' ); ?></span><select class="ysca-select" name="level"><?php $ys_am_options( $ys_am_levels, $ys_am_f['level'] ); ?></select></label>
	</div>
</form>

<?php if ( ! $view['enabled'] && [] !== $view['rows'] ) : ?>
	<p class="ysca-field__hint"><?php esc_html_e( '操作歷史現在是關閉的，下面是之前的紀錄。', 'ys-admin-menu' ); ?> <a href="<?php echo esc_url( YSHistoryAdmin::url( [ 'tab' => 'settings' ] ) ); ?>"><?php esc_html_e( '去設定打開', 'ys-admin-menu' ); ?></a></p>
<?php endif; ?>

<section class="ysca-card ysca-table-card ys-am-hl" aria-label="<?php esc_attr_e( '紀錄', 'ys-admin-menu' ); ?>">
	<?php if ( [] !== $view['rows'] || '' !== $ys_am_f['object'] ) : ?>
		<div class="ysca-card__head">
			<div>
				<?php if ( '' !== $view['object'] ) : ?>
					<h2 class="ysca-card__title"><?php echo esc_html( $view['object'] ); ?></h2>
				<?php endif; ?>
				<?php if ( [] !== $view['rows'] ) : ?>
					<p class="ysca-card__sub"><?php echo esc_html( $view['count'] ); ?></p>
				<?php endif; ?>
			</div>
			<div class="ys-am-hl__actions">
				<?php if ( $ys_am_filtering ) : ?>
					<a class="ysca-btn" href="<?php echo esc_url( $ys_am_clear ); ?>"><?php esc_html_e( '清除篩選', 'ys-admin-menu' ); ?></a>
				<?php elseif ( '' !== $ys_am_f['object'] ) : ?>
					<a class="ysca-btn" href="<?php echo esc_url( YSHistoryAdmin::url() ); ?>"><?php esc_html_e( '看全部紀錄', 'ys-admin-menu' ); ?></a>
				<?php endif; ?>
				<?php if ( [] !== $view['rows'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( YSHistoryAdmin::ACTION_EXPORT ); ?>">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( YSHistoryAdmin::ACTION_EXPORT ) ); ?>">
						<?php foreach ( $view['args'] as $ys_am_key => $ys_am_value ) : ?>
							<input type="hidden" name="<?php echo esc_attr( $ys_am_key ); ?>" value="<?php echo esc_attr( $ys_am_value ); ?>">
						<?php endforeach; ?>
						<button type="submit" class="ysca-btn"><?php esc_html_e( '匯出', 'ys-admin-menu' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php
			if ( null !== $done && 'export' === $done['at'] ) {
				echo YSHistoryAdmin::error_line( $done['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- error_line 內已 escape
			}
			?>
		</div>
	<?php endif; ?>

	<?php if ( [] === $view['rows'] ) : ?>
		<div class="ysca-state">
			<?php if ( $ys_am_filtering ) : ?>
				<p class="ysca-state__title"><?php esc_html_e( '沒有符合的紀錄', 'ys-admin-menu' ); ?></p>
				<?php if ( '' === $ys_am_f['object'] ) : ?>
					<a class="ysca-btn" href="<?php echo esc_url( $ys_am_clear ); ?>"><?php esc_html_e( '清除篩選', 'ys-admin-menu' ); ?></a>
				<?php endif; ?>
			<?php elseif ( ! $view['enabled'] ) : ?>
				<p class="ysca-state__title"><?php esc_html_e( '操作歷史還沒打開', 'ys-admin-menu' ); ?></p>
				<a class="ysca-btn ysca-btn--primary" href="<?php echo esc_url( YSHistoryAdmin::url( [ 'tab' => 'settings' ] ) ); ?>"><?php esc_html_e( '去設定打開', 'ys-admin-menu' ); ?></a>
			<?php elseif ( ! $view['ready'] ) : ?>
				<p class="ysca-state__title"><?php esc_html_e( '資料表還沒建好，現在不會記錄', 'ys-admin-menu' ); ?></p>
				<p class="ysca-state__hint"><?php esc_html_e( '到「設定」按一次「儲存」會再建一次。', 'ys-admin-menu' ); ?></p>
			<?php else : ?>
				<p class="ysca-state__title"><?php esc_html_e( '還沒有紀錄', 'ys-admin-menu' ); ?></p>
				<p class="ysca-state__hint"><?php esc_html_e( '有人登入或改了內容，就會出現在這裡。', 'ys-admin-menu' ); ?></p>
			<?php endif; ?>
		</div>
	<?php else : ?>
		<div class="ysca-table-wrap">
			<table class="ysca-table ys-admin-table--compact ys-am-hl__table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( '時間', 'ys-admin-menu' ); ?></th>
						<th scope="col"><?php esc_html_e( '操作者', 'ys-admin-menu' ); ?></th>
						<th scope="col"><?php esc_html_e( '做了什麼', 'ys-admin-menu' ); ?></th>
						<th scope="col"><?php esc_html_e( '從哪裡', 'ys-admin-menu' ); ?></th>
						<th scope="col" class="hide-if-no-js"><span class="screen-reader-text"><?php esc_html_e( '展開', 'ys-admin-menu' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $view['rows'] as $ys_am_row ) : ?>
						<tr class="ys-am-hl__row" data-ys-am-row>
							<td class="ys-am-hl__time"><time datetime="<?php echo esc_attr( $ys_am_row['iso'] ); ?>" title="<?php echo esc_attr( $ys_am_row['exact'] ); ?>"><?php echo esc_html( $ys_am_row['time'] ); ?></time></td>
							<td class="ys-am-hl__actor"><?php echo esc_html( $ys_am_row['actor'] ); ?></td>
							<td class="ys-am-hl__text">
								<?php
								[ $ys_am_before, $ys_am_name, $ys_am_after ] = $ys_am_row['text'];
								echo esc_html( $ys_am_before );
								if ( '' !== $ys_am_name ) {
									echo '<a href="' . esc_url( $ys_am_row['link'] ) . '" title="' . esc_attr__( '看它的全部紀錄', 'ys-admin-menu' ) . '">' . esc_html( $ys_am_name ) . '</a>';
								}
								echo esc_html( $ys_am_after );
								?>
								<?php if ( '' !== $ys_am_row['times'] ) : ?>
									<span class="ys-am-hl__times"><?php echo esc_html( $ys_am_row['times'] ); ?></span>
								<?php endif; ?>
								<?php if ( $ys_am_row['warning'] ) : ?>
									<span class="ysca-badge ysca-badge--warning"><?php esc_html_e( '注意', 'ys-admin-menu' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="ys-am-hl__origin"><?php echo esc_html( $ys_am_row['origin'] ); ?></td>
							<td class="ys-am-hl__toggle hide-if-no-js"><button type="button" class="ys-am-hl__open" aria-expanded="false" aria-controls="ys-am-h-<?php echo (int) $ys_am_row['id']; ?>" data-ys-am-open><span class="screen-reader-text"><?php esc_html_e( '細節', 'ys-admin-menu' ); ?></span><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button></td>
						</tr>
						<tr class="ys-am-hl__detail" id="ys-am-h-<?php echo (int) $ys_am_row['id']; ?>">
							<td colspan="5">
								<div class="ys-am-hd">
									<?php if ( [] !== $ys_am_row['changes'] ) : ?>
										<div class="ys-am-hd__changes">
											<div class="ys-am-hd__change ys-am-hd__change--head" aria-hidden="true"><span></span><span><?php esc_html_e( '改之前', 'ys-admin-menu' ); ?></span><span><?php esc_html_e( '改之後', 'ys-admin-menu' ); ?></span></div>
											<?php foreach ( $ys_am_row['changes'] as $ys_am_change ) : ?>
												<div class="ys-am-hd__change">
													<span class="ys-am-hd__label"><?php echo esc_html( $ys_am_change['label'] ); ?></span>
													<span class="ys-am-hd__old"><span class="ys-am-hd__side"><?php esc_html_e( '改之前', 'ys-admin-menu' ); ?></span><?php echo esc_html( $ys_am_change['old'] ); ?></span>
													<span class="ys-am-hd__new"><span class="ys-am-hd__side"><?php esc_html_e( '改之後', 'ys-admin-menu' ); ?></span><?php echo esc_html( $ys_am_change['new'] ); ?></span>
												</div>
											<?php endforeach; ?>
										</div>
									<?php endif; ?>
									<dl class="ys-am-hd__info">
										<?php if ( [] !== $ys_am_row['names'] ) : ?>
											<div><dt><?php echo esc_html( [] !== $ys_am_row['changes'] ? __( '也改了', 'ys-admin-menu' ) : __( '改了', 'ys-admin-menu' ) ); ?></dt><dd><?php echo esc_html( implode( '、', $ys_am_row['names'] ) ); ?></dd></div>
										<?php endif; ?>
										<?php foreach ( $ys_am_row['info'] as $ys_am_label => $ys_am_value ) : ?>
											<div><dt><?php echo esc_html( (string) $ys_am_label ); ?></dt><dd><?php echo esc_html( $ys_am_value ); ?></dd></div>
										<?php endforeach; ?>
									</dl>
									<?php if ( '' !== $ys_am_row['url'] ) : ?>
										<a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( $ys_am_row['url'] ); ?>"><?php esc_html_e( '打開這個對象', 'ys-admin-menu' ); ?></a>
									<?php endif; ?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
</section>
<?php
if ( $view['pages'] > 1 ) {
	$ys_am_links = paginate_links(
		[
			'base'      => add_query_arg( 'paged', '%#%', YSHistoryAdmin::url( array_map( 'rawurlencode', $view['args'] ) ) ),
			'format'    => '',
			'current'   => min( $view['page'], $view['pages'] ),
			'total'     => $view['pages'],
			'mid_size'  => 1,
			'end_size'  => 1,
			'prev_text' => __( '上一頁', 'ys-admin-menu' ),
			'next_text' => __( '下一頁', 'ys-admin-menu' ),
		]
	);
	echo '<nav class="ys-ec-pagination ys-am-pages" aria-label="' . esc_attr__( '換頁', 'ys-admin-menu' ) . '">' . wp_kses_post( (string) $ys_am_links ) . '</nav>';
}
