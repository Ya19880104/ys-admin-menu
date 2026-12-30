<?php
/**
 * 儲存、測試連線之後留在原位的結果：錯誤一行紅字，測試連線列出每一步。
 *
 * @package YangSheep\AdminMenu
 * @since   1.13.0
 */

defined( 'ABSPATH' ) || exit;

/** @var array{result:array{ok:bool,message:string,error:string,note?:string,test?:array{ok:bool,steps:array<int,array{label:string,ok:?bool,text:string}>}}} $data */
$ys_am_result = $data['result'];
?>
<?php if ( '' !== $ys_am_result['error'] ) : ?>
	<p class="ys-am-error" role="alert"><?php echo esc_html( $ys_am_result['error'] ); ?></p>
<?php endif; ?>
<?php if ( isset( $ys_am_result['test'] ) ) : ?>
	<ul class="ys-am-steps">
		<?php foreach ( $ys_am_result['test']['steps'] as $ys_am_step ) : ?>
			<li class="ys-am-step <?php echo null === $ys_am_step['ok'] ? 'is-skipped' : ( $ys_am_step['ok'] ? 'is-ok' : 'is-failed' ); ?>">
				<span class="ys-am-step__label"><?php echo esc_html( $ys_am_step['label'] ); ?></span>
				<span class="ys-am-step__state"><?php echo esc_html( null === $ys_am_step['ok'] ? __( '沒有執行', 'ys-admin-menu' ) : ( $ys_am_step['ok'] ? __( '成功', 'ys-admin-menu' ) : __( '失敗', 'ys-admin-menu' ) ) ); ?></span>
				<?php if ( '' !== $ys_am_step['text'] ) : ?>
					<span class="ys-am-error" role="alert"><?php echo esc_html( $ys_am_step['text'] ); ?></span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>
<?php if ( isset( $ys_am_result['note'] ) ) : ?>
	<p class="ysca-field__hint"><?php echo esc_html( $ys_am_result['note'] ); ?></p>
<?php endif; ?>
