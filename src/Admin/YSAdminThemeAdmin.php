<?php
/**
 * Native WordPress admin menu theme settings page.
 *
 * @package YangSheep\AdminMenu\Admin
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Theme\YSAdminThemeRenderer;
use YangSheep\AdminMenu\Theme\YSThemeConfigBridge;

defined( 'ABSPATH' ) || exit;

class YSAdminThemeAdmin {

	public const PAGE_SLUG = 'ys-admin-menu-theme';
	public const NONCE_ACTION = 'ys_admin_menu_save_theme';
	public const NONCE_FIELD = 'ys_admin_menu_theme_nonce';

	private const LEGACY_NATIVE_MENU_WIDTH_OPTION = 'ys_ec_native_menu_width';

	/** v1.11.0：YS CART「原生選單樣式」頁的頁面代稱（YS CART 2.69 起都是 ys-cart-admin-theme；讀不到就不放連結）。 */
	private const YS_CART_THEME_PAGE_CONST = 'YangSheep\\Ecommerce\\Admin\\YSAdminThemeAdmin::PAGE_SLUG';

	/** 這次送出的結果，畫頁面時說明；null＝還沒處理。 @var null|array{0:string,1:string,2:string} */
	private static ?array $said = null;

	/** v1.13.0：頁首印出之前就存好，當下這一頁的選單才會照新的設定畫（以前改「套用範圍」要重新開頁才看得到）。 */
	public static function handle(): void {
		if ( self::PAGE_SLUG === ( $GLOBALS['plugin_page'] ?? '' ) && YSAccess::can_manage() ) {
			self::$said = self::process();
		}
	}

	/** @return array{0:string,1:string,2:string} 存好了、重設了、沒有成功各要說什麼。 */
	private static function process(): array {
		$saved_notice = '';
		$reset_notice = '';
		// 沒有真的套用就不說「已儲存」：由 YS CART 畫、它讀的那一份沒寫成時，下次打開後台會照它那一份換回去。
		$failed_notice = '';

		if ( isset( $_POST[ self::NONCE_FIELD ] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );
			if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
				$failed_notice = '安全驗證失敗，請重新整理頁面後再試一次。';
			} elseif ( isset( $_POST['ys_ec_admin_theme_reset'] ) ) {
				self::reset();
				if ( YSThemeConfigBridge::is_applied() ) {
					$reset_notice = '原生選單樣式已重設為預設值。';
				} else {
					$failed_notice = '沒有重設成功，後台還是原本的樣子。請再按一次「重設」。';
				}
			} elseif ( isset( $_POST['ys_am_theme_swap'] ) ) {
				if ( YSThemeConfigBridge::swap_with_backup() ) {
					$saved_notice = '選單樣式已換回。';
				} else {
					$failed_notice = '沒有換成功，後台還是原本的樣子。請再按一次。';
				}
			} elseif ( self::save() && YSThemeConfigBridge::is_applied() ) {
				$saved_notice = '原生選單樣式已儲存。';
			} else {
				$failed_notice = '沒有存成功，後台還是原本的樣子。請再按一次「儲存設定」。';
			}
		}
		return [ $saved_notice, $reset_notice, $failed_notice ];
	}

	public static function render(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足', 'ys-admin-menu' ) );
		}
		[ $saved_notice, $reset_notice, $failed_notice ] = self::$said ?? self::process();
		self::$said                                      = null;

		$cfg = YSAdminThemeRenderer::effective_config();

		// v1.13.0：後台背景色只在這一頁設。以前白牌設定也有一個，兩個都設時畫面用的是那一個，所以有設過就顯示它。
		$bg_everywhere = YSWhiteLabelAdmin::get_admin_bg_color();
		if ( '' !== $bg_everywhere ) {
			$cfg['admin_main_bg'] = $bg_everywhere;
		}

		// v1.13.0：第一次跟 YS CART 一起使用時換掉的那一份（'own'／'previous'／''）。
		$restorable = YSThemeConfigBridge::restorable();

		// v1.11.0：站上有 YS CART 時，本頁的皮膚設定不會套用（YSAdminThemeRenderer 讓位）；頁首下方提示，表單照樣能存。
		$ys_cart_notice = self::ys_cart_notice();
		// 站上的 YS CART 收起了自己的「原生選單樣式」頁：這裡的設定由它畫，多「套用範圍」，說明照它畫的樣子寫。
		$ys_cart_paints = YSAdminThemeRenderer::sets_look_for_ys_cart();

		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_enqueue_script(
			'ys-admin-menu-theme',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-theme.js',
			[ 'wp-color-picker', 'jquery' ],
			YS_ADMIN_MENU_VERSION,
			true
		);

		wp_localize_script( 'ys-admin-menu-theme', 'ysEcAdminTheme', [
			'defaults' => YSAdminThemeRenderer::default_config(),
			// 由誰畫：'self'＝本外掛；'ys_cart'＝YS CART，這一頁有套用；'none'＝YS CART，這一頁沒套用（範圍只含 YS CART 頁面、或關著），不預覽。
			'painter'  => $ys_cart_paints ? ( self::ys_cart_applies_here() ? 'ys_cart' : 'none' ) : 'self',
		] );

		$template = YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/admin-theme.php';
		if ( file_exists( $template ) ) {
			include $template;
			return;
		}

		echo '<div class="wrap"><div class="notice notice-error"><p>原生選單樣式模板不存在。</p></div></div>';
	}

	/**
	 * v1.11.0：站上有 YS CART（YSAdminThemeRenderer::yields_to_ys_cart()）時，本頁的提示：
	 * [ 'url' => YS CART「原生選單樣式」頁的網址（讀不到它的頁面代稱時是空字串） ]；沒有 YS CART 回 null。
	 * YS CART 收起了自己那一頁時（sets_look_for_ys_cart()）這裡的設定會套用，也回 null。
	 * 只讀 YS CART 的常數，不載入、不呼叫它的任何方法。
	 *
	 * @return array{url:string}|null
	 */
	public static function ys_cart_notice(): ?array {
		if ( ! YSAdminThemeRenderer::yields_to_ys_cart() || YSAdminThemeRenderer::sets_look_for_ys_cart() ) {
			return null;
		}
		$slug = defined( self::YS_CART_THEME_PAGE_CONST ) ? constant( self::YS_CART_THEME_PAGE_CONST ) : '';
		$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';
		return [ 'url' => '' !== $slug ? admin_url( 'admin.php?page=' . $slug ) : '' ];
	}

	/** YS CART 的選單樣式在這一頁有沒有套用（決定這一頁要不要即時預覽）。 */
	private static function ys_cart_applies_here(): bool {
		$check = [ 'YangSheep\\Ecommerce\\Frontend\\YSAdminThemeRenderer', 'applies_for_request' ];
		return is_callable( $check ) && true === call_user_func( $check );
	}

	/**
	 * 「重設」：回到沒存過設定的樣子。由 YS CART 畫、而且現在是關的時候留著「關」：
	 * 啟用開關跟 YS CART「進階介面」的後台選單模式是同一個，重設顏色不該把選單樣式打開。
	 */
	private static function reset(): void {
		if ( YSAdminThemeRenderer::sets_look_for_ys_cart() && empty( YSAdminThemeRenderer::effective_config()['enabled'] ) ) {
			update_option( YSAdminThemeRenderer::OPTION_KEY, [ 'enabled' => false ], true );
		} else {
			delete_option( YSAdminThemeRenderer::OPTION_KEY );
		}
		delete_option( self::LEGACY_NATIVE_MENU_WIDTH_OPTION );
		self::store_bg_everywhere( '' );
	}

	/** v1.13.0：「沒有套用選單樣式的後台頁也用這個顏色」（YSWhiteLabelAdmin::print_admin_bg_style() 畫）。沒變就不寫，沒用過的站不會多一筆空設定。 */
	private static function store_bg_everywhere( string $color ): bool {
		if ( YSWhiteLabelAdmin::get_admin_bg_color() !== $color ) {
			update_option( YSWhiteLabelAdmin::OPTION_ADMIN_BG_COLOR, $color, true );
		}
		return YSWhiteLabelAdmin::get_admin_bg_color() === $color;
	}

	/** @return bool 有沒有寫成（跟原本存的一樣、不用寫，也算）。 */
	private static function save(): bool {
		$defaults = YSAdminThemeRenderer::default_config();
		$stored   = (array) get_option( YSAdminThemeRenderer::OPTION_KEY, [] );
		$cfg      = $defaults;

		$cfg['enabled'] = isset( $_POST['enabled'] );

		// 套用範圍只有由 YS CART 畫的時候才有這一欄；沒有送出時留著原本的（停用 YS CART 期間存檔，不能把範圍洗掉）。
		$scope = is_string( $_POST['scope'] ?? null ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : ( $stored['scope'] ?? null );
		if ( in_array( $scope, YSAdminThemeRenderer::SCOPES, true ) ) {
			$cfg['scope'] = $scope;
		}

		$color_keys = [
			'admin_main_bg',
			'menu_bg',
			'menu_text_color',
			'menu_icon_color',
			'admin_bar_bg',
			'admin_bar_text_color',
			'submenu_bg',
			'submenu_text_color',
			'menu_hover_bg',
			'menu_hover_text_color',
		];

		foreach ( $color_keys as $key ) {
			$raw   = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
			$clean = sanitize_hex_color( $raw );
			if ( $clean ) {
				$cfg[ $key ] = $clean;
			}
		}

		$cfg['menu_font_size']      = self::post_float( 'menu_font_size', (float) $defaults['menu_font_size'], 10.0, 20.0 );
		$cfg['submenu_font_size']   = self::post_float( 'submenu_font_size', (float) $defaults['submenu_font_size'], 10.0, 18.0 );
		$cfg['menu_line_height']    = self::post_float( 'menu_line_height', (float) $defaults['menu_line_height'], 1.0, 2.5 );
		$cfg['submenu_line_height'] = self::post_float( 'submenu_line_height', (float) $defaults['submenu_line_height'], 1.0, 2.5 );
		$cfg['submenu_font_weight'] = (int) self::post_float( 'submenu_font_weight', 500.0, 100.0, 900.0 );
		$cfg['submenu_indent']      = (int) self::post_float( 'submenu_indent', 42.0, 0.0, 80.0 );

		// 分組標籤樣式（顏色允許清空＝繼承／透明）。表單沒有這一區時（由 YS CART 畫、所有後台頁都套用，見樣板）最後放回原本的。
		$slc = isset( $_POST['section_label_color'] ) ? sanitize_hex_color( sanitize_text_field( wp_unslash( (string) $_POST['section_label_color'] ) ) ) : '';
		$slb = isset( $_POST['section_label_bg'] ) ? sanitize_hex_color( sanitize_text_field( wp_unslash( (string) $_POST['section_label_bg'] ) ) ) : '';
		$cfg['section_label_color']       = is_string( $slc ) ? $slc : '';
		$cfg['section_label_bg']          = is_string( $slb ) ? $slb : '';
		$cfg['section_label_font_size']   = (int) self::post_float( 'section_label_font_size', 11.0, 8.0, 24.0 );
		$cfg['section_label_font_weight'] = (int) self::post_float( 'section_label_font_weight', 700.0, 100.0, 900.0 );
		$cfg['section_label_padding_top']    = (int) self::post_float( 'section_label_padding_top', 7.0, 0.0, 40.0 );
		$cfg['section_label_padding_right']  = (int) self::post_float( 'section_label_padding_right', 12.0, 0.0, 60.0 );
		$cfg['section_label_padding_bottom'] = (int) self::post_float( 'section_label_padding_bottom', 7.0, 0.0, 40.0 );
		$cfg['section_label_padding_left']   = (int) self::post_float( 'section_label_padding_left', 12.0, 0.0, 60.0 );
		$cfg['section_label_margin_top']    = (int) self::post_float( 'section_label_margin_top', 10.0, 0.0, 80.0 );
		$cfg['section_label_margin_right']  = (int) self::post_float( 'section_label_margin_right', 0.0, 0.0, 60.0 );
		$cfg['section_label_margin_bottom'] = (int) self::post_float( 'section_label_margin_bottom', 4.0, 0.0, 80.0 );
		$cfg['section_label_margin_left']   = (int) self::post_float( 'section_label_margin_left', 0.0, 0.0, 60.0 );
		if ( ! isset( $_POST['section_label_font_size'] ) ) {
			$cfg = array_merge( $cfg, array_filter( $stored, static fn( $key ): bool => 0 === strpos( (string) $key, 'section_label_' ), ARRAY_FILTER_USE_KEY ) );
		}
		$cfg['menu_item_padding_top']    = (int) self::post_float( 'menu_item_padding_top', 0.0, 0.0, 40.0 );
		$cfg['menu_item_padding_right']  = (int) self::post_float( 'menu_item_padding_right', 10.0, 0.0, 60.0 );
		$cfg['menu_item_padding_bottom'] = (int) self::post_float( 'menu_item_padding_bottom', 0.0, 0.0, 40.0 );
		$cfg['menu_item_padding_left']   = (int) self::post_float( 'menu_item_padding_left', 10.0, 0.0, 60.0 );
		$cfg['submenu_item_padding_top']    = (int) self::post_float( 'submenu_item_padding_top', (float) $defaults['submenu_item_padding_top'], 0.0, 40.0 );
		$cfg['submenu_item_padding_right']  = (int) self::post_float( 'submenu_item_padding_right', (float) $defaults['submenu_item_padding_right'], 0.0, 60.0 );
		$cfg['submenu_item_padding_bottom'] = (int) self::post_float( 'submenu_item_padding_bottom', (float) $defaults['submenu_item_padding_bottom'], 0.0, 40.0 );
		$cfg['submenu_item_padding_left']   = (int) self::post_float( 'submenu_item_padding_left', (float) $defaults['submenu_item_padding_left'], 0.0, 60.0 );
		$slh = isset( $_POST['submenu_hover_bg'] ) ? sanitize_hex_color( sanitize_text_field( wp_unslash( (string) $_POST['submenu_hover_bg'] ) ) ) : '';
		$cfg['submenu_hover_bg'] = is_string( $slh ) ? $slh : '';
		$osb = isset( $_POST['opensub_bg'] ) ? sanitize_hex_color( sanitize_text_field( wp_unslash( (string) $_POST['opensub_bg'] ) ) ) : '';
		$cfg['opensub_bg'] = is_string( $osb ) ? $osb : '';
		$curb = isset( $_POST['current_bg'] ) ? sanitize_hex_color( sanitize_text_field( wp_unslash( (string) $_POST['current_bg'] ) ) ) : '';
		$cfg['current_bg'] = is_string( $curb ) ? $curb : '';

		$written = update_option( YSAdminThemeRenderer::OPTION_KEY, $cfg, true );

		// Remove stale layout option. Native menu width is intentionally no
		// longer configurable because it affects submenu geometry site-wide.
		delete_option( self::LEGACY_NATIVE_MENU_WIDTH_OPTION );

		return self::store_bg_everywhere( isset( $_POST['admin_bg_everywhere'] ) ? (string) $cfg['admin_main_bg'] : '' )
			&& ( $written || $cfg == $stored ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 14 與 14.0 要當成一樣。
	}

	private static function post_float( string $key, float $fallback, float $min, float $max ): float {
		$value = isset( $_POST[ $key ] ) ? (float) $_POST[ $key ] : $fallback;
		if ( is_nan( $value ) ) {
			$value = $fallback;
		}

		return max( $min, min( $max, $value ) );
	}
}
