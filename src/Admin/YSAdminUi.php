<?php
/**
 * YS 後台中央樣式（v1.8.0）
 *
 * 後台樣式中央化：本外掛的設定頁也一起整理。
 *
 * assets/ys-admin-ui/ 四支：設計系統三支（ysca-tokens、ysca-admin-base、ys-cart-admin-components）＋共用版面 ys-admin-ui.css。
 * 其他 YS 外掛內附同一份、用同一組代稱；同一頁只註冊一份，取版本最高的那份。
 * 本外掛的設定頁只用這裡的元件，自己的 CSS 只放獨有的元件（ys-admin-menu-settings.css、選單排序表、色彩挑選器）。
 *
 * v1.13.0：各頁共用的兩個元件由這裡印，樣子才會一樣——標題開關 onoff()、右下角的提示 toast()。
 *
 * @package YangSheep\AdminMenu\Admin
 */

namespace YangSheep\AdminMenu\Admin;

defined( 'ABSPATH' ) || exit;

final class YSAdminUi {

	/** 內附的中央樣式版本（assets/ys-admin-ui/ys-admin-ui.css 檔頭的 @version）。本外掛 1.12.0 起內附 1.1.2，1.13.0 起 1.2.0。 */
	public const VERSION = '1.2.0';

	public static function register(): void {
		add_action( 'admin_enqueue_scripts', [ self::class, 'register_styles' ], 1 );
	}

	/**
	 * 註冊四支樣式（只註冊，用到的頁面再 enqueue ys-admin-ui）。
	 * 別的外掛已經註冊、版本不低於本外掛內附的就沿用；比較舊就換成本外掛這份。
	 */
	public static function register_styles(): void {
		$have = wp_styles()->query( 'ys-admin-ui', 'registered' );
		if ( $have && version_compare( (string) $have->ver, self::VERSION, '>=' ) ) {
			return;
		}
		$url = YS_ADMIN_MENU_PLUGIN_URL . 'assets/ys-admin-ui/';
		foreach ( [ 'ys-admin-ui', 'ys-admin-ui-components', 'ys-admin-ui-base', 'ys-admin-ui-tokens' ] as $handle ) {
			wp_deregister_style( $handle );
		}
		wp_register_style( 'ys-admin-ui-tokens', $url . 'ysca-tokens.css', [], self::VERSION );
		wp_register_style( 'ys-admin-ui-base', $url . 'ysca-admin-base.css', [ 'ys-admin-ui-tokens' ], self::VERSION );
		wp_register_style( 'ys-admin-ui-components', $url . 'ys-cart-admin-components.css', [ 'ys-admin-ui-base' ], self::VERSION );
		wp_register_style( 'ys-admin-ui', $url . 'ys-admin-ui.css', [ 'ys-admin-ui-components' ], self::VERSION );
	}

	/** 右下角提示的程式。頁面上有 toast()，或自己的程式要顯示提示時載入；其他程式可以把 ys-admin-menu-toast 寫成相依。 */
	public static function enqueue_toast(): void {
		wp_enqueue_script( 'ys-admin-menu-toast', YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-toast.js', [], YS_ADMIN_MENU_VERSION, true );
	}

	/**
	 * 右下角的提示。過幾秒自己消失，出錯的不消失。
	 *
	 * @return string 已經跳脫的 HTML。
	 */
	public static function toast( string $text, bool $ok = true ): string {
		return '<div class="ysca-toast-region ys-admin-toasts">'
			. '<div class="ysca-toast ysca-toast--' . ( $ok ? 'success' : 'danger' ) . '" role="' . ( $ok ? 'status' : 'alert' ) . '">'
			. '<span class="dashicons dashicons-' . ( $ok ? 'yes-alt' : 'warning' ) . '" aria-hidden="true"></span>'
			. '<span>' . esc_html( $text ) . '</span>'
			. '<button type="button" class="ysca-toast__close" aria-label="' . esc_attr__( '關閉提示', 'ys-admin-menu' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
			. '</div></div>';
	}

	/**
	 * 開關目前的狀態，放在標題後面：開與關各一句，由 CSS 照勾選切換。舊寫法的開關列（.ys-admin-switch）放在標題的 <strong> 裡。
	 * 標題本身是「關閉…」「隱藏…」的，給看得懂的兩句（例如「已關閉」「開放中」），不要用「開啟」「關閉」。
	 *
	 * @return string 已經跳脫的 HTML。
	 */
	public static function switch_state( string $on = '', string $off = '' ): string {
		return '<span class="ys-admin-onoff__state" aria-hidden="true">'
			. '<span class="ys-admin-onoff__on">' . esc_html( '' !== $on ? $on : __( '開啟', 'ys-admin-menu' ) ) . '</span>'
			. '<span class="ys-admin-onoff__off">' . esc_html( '' !== $off ? $off : __( '關閉', 'ys-admin-menu' ) ) . '</span></span>';
	}

	/**
	 * 標題開關：標題、開關、目前狀態排在同一行。
	 *
	 * @param array{name:string,on:bool,value?:string,label?:string,labelledby?:string,class?:string,disabled?:bool,reason?:string} $args
	 *        label 是開關的標題；標題已經另外印好時改給 labelledby（那個元素的 id）。
	 *        reason 是不能用的原因（例如「沒有安裝」）：寫在「開啟／關閉」的位置，開關不能按。
	 * @return string 已經跳脫的 HTML。
	 */
	public static function onoff( array $args ): string {
		$label  = (string) ( $args['label'] ?? '' );
		$reason = (string) ( $args['reason'] ?? '' );
		$class  = (string) ( $args['class'] ?? '' );
		$state  = '' !== $reason ? '<span class="ys-admin-onoff__state">' . esc_html( $reason ) . '</span>' : self::switch_state();

		return '<label class="ys-admin-onoff' . ( '' !== $class ? ' ' . esc_attr( $class ) : '' ) . '">'
			. ( '' !== $label ? '<span class="ys-admin-onoff__name">' . esc_html( $label ) . '</span>' : '' )
			. '<span class="ysca-toggle"><input type="checkbox" role="switch" name="' . esc_attr( $args['name'] ) . '" value="' . esc_attr( (string) ( $args['value'] ?? '1' ) ) . '"'
			. ( isset( $args['labelledby'] ) ? ' aria-labelledby="' . esc_attr( $args['labelledby'] ) . '"' : '' )
			. checked( $args['on'], true, false )
			. disabled( '' !== $reason || ! empty( $args['disabled'] ), true, false )
			. '><span class="slider" aria-hidden="true"></span></span>'
			. $state
			. '</label>';
	}

	/**
	 * 整張卡片的總開關：卡片標題後面接開關與目前狀態。
	 *
	 * @param array{name:string,on:bool,value?:string,disabled?:bool,reason?:string} $args 同 onoff()。
	 * @return string 已經跳脫的 HTML。
	 */
	public static function card_switch( string $title, array $args ): string {
		$id = 'ys-admin-switch-' . trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $args['name'] ) ), '-' );
		return '<div class="ysca-card__head ys-admin-cardswitch"><h2 class="ysca-card__title" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>'
			. self::onoff( [ 'label' => '', 'labelledby' => $id ] + $args )
			. '</div>';
	}
}
