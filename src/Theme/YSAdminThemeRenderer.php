<?php
/**
 * WordPress 原生後台選單樣式渲染器（admin theme）。
 *
 * 將色彩、字級、行高與固定視覺變數注入 :root，由 runtime stylesheet 套用至
 * wp-admin 側欄與 admin bar。JavaScript 不會改動原生選單 DOM。
 *
 * @package YangSheep\AdminMenu\Theme
 */

namespace YangSheep\AdminMenu\Theme;

use YangSheep\AdminMenu\Login\YSLoginStyle;
use YangSheep\AdminMenu\Menu\YSSettingsInUse;

defined( 'ABSPATH' ) || exit;

class YSAdminThemeRenderer {

	public const OPTION_KEY = 'ys_admin_menu_theme_config';

	/** 皮膚讓位給 YS CART 的紀錄（每個版本記一次；跟 YS CART 同步樣式設定時不記，見 YSThemeConfigBridge）。 */
	public const STAND_DOWN_OPTION = 'ys_admin_menu_theme_stand_down_logged_version';

	/** 有這個常數的 YS CART 會收起自己的「原生選單樣式」頁，改由本外掛的頁面設定、它來畫。 */
	private const YS_CART_YIELDS_CONST = 'YangSheep\\Ecommerce\\Permission\\YSMenuOwnership::YIELDS_MENU_LOOK';

	/** 由 YS CART 畫的時候才有的「套用範圍」（scope）：所有後台頁，或只有 YS CART 的頁面。本外掛自己畫時一律所有後台頁。 */
	public const SCOPES = [ 'global', 'ys_only' ];

	/** 由 YS CART 畫的時候，沒設的值跟本外掛自己畫時不同的幾項：套用範圍，以及子選單項內距（它是上下 0、左右 10）。 */
	public const YS_CART_DEFAULTS = [
		'scope'                       => 'global',
		'submenu_item_padding_top'    => 0,
		'submenu_item_padding_right'  => 10,
		'submenu_item_padding_bottom' => 0,
		'submenu_item_padding_left'   => 10,
	];

	/**
	 * 註冊 hook：在所有 wp-admin 頁面套用皮膚。
	 */
	public static function register(): void {
		if ( self::should_stand_down() ) {
			if ( ! self::sets_look_for_ys_cart() ) {
				self::log_stand_down_once();
			}
			return;
		}

		add_action( 'admin_head', [ self::class, 'output' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_runtime_css' ] );
		add_filter( 'admin_body_class', [ self::class, 'add_body_class' ] );
	}

	/**
	 * YS CART owns the native-canvas runtime whenever both products are active.
	 *
	 * Menu routing, permissions, settings, and white-label modules remain
	 * active; only this duplicate theme renderer stands down.
	 */
	private static function should_stand_down(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' )
			&& class_exists( \YangSheep\Ecommerce\Frontend\YSAdminThemeRenderer::class );
	}

	/**
	 * v1.11.0：站上有 YS CART，本外掛的皮膚讓位（register() 不掛任何 hook）：側欄的配色、字級、留白由 YS CART 的
	 * 「原生選單樣式」管。設定頁用這個判斷要不要提示「這裡的設定目前不會套用」。分組標籤樣式不在皮膚裡（YSMenuRouter 輸出）；
	 * v1.12.0 起 YS CART 的選單樣式套用的頁面，分組標籤與子選單標題也改讀 YS CART 的變數（YSMenuRouter::section_label_yield_css()）。
	 */
	public static function yields_to_ys_cart(): bool {
		return self::should_stand_down();
	}

	/**
	 * 站上的 YS CART 收起了自己的「原生選單樣式」頁：在本外掛這一頁設定、由它畫，兩邊的設定由 YSThemeConfigBridge 保持一致。
	 * 舊版 YS CART 沒有那個常數，回 false（照舊由它自己那一頁設定）。只讀常數，不呼叫它的任何方法。
	 */
	public static function sets_look_for_ys_cart(): bool {
		return self::should_stand_down()
			&& defined( self::YS_CART_YIELDS_CONST )
			&& true === constant( self::YS_CART_YIELDS_CONST );
	}

	/**
	 * Record the ownership decision once per standalone version.
	 */
	private static function log_stand_down_once(): void {
		$version    = defined( 'YS_ADMIN_MENU_VERSION' ) ? (string) YS_ADMIN_MENU_VERSION : 'unknown';
		$option_key = self::STAND_DOWN_OPTION;

		if ( function_exists( 'get_option' ) && $version === (string) get_option( $option_key, '' ) ) {
			return;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( $option_key, $version, false );
		}

		\YangSheep\AdminMenu\YSErrorLog::write( '[YS Admin Menu] Theme renderer stood down because YS CART owns the admin theme runtime. Version: ' . $version );
	}

	/**
	 * Output CSS variables consumed by ys-admin-menu-theme-runtime.css.
	 */
	public static function output(): void {
		$cfg = self::get_config();

		if ( empty( $cfg['enabled'] ) ) {
			return;
		}

		$bg          = self::sanitize_color( $cfg['admin_main_bg'] ?? '', '#f5f7fb' );
		$menu_bg     = self::sanitize_color( $cfg['menu_bg'] ?? '', '#1f2937' );
		$menu_color  = self::sanitize_color( $cfg['menu_text_color'] ?? '', '#f8fafc' );
		$bar_bg      = self::sanitize_color( $cfg['admin_bar_bg'] ?? '', '#111827' );
		$hover_bg    = self::sanitize_color( $cfg['menu_hover_bg'] ?? '', '#2563eb' );
		$hover_color = self::sanitize_color( $cfg['menu_hover_text_color'] ?? '', '#ffffff' );

		$icon_color     = self::sanitize_color( $cfg['menu_icon_color'] ?? '', '#cbd5e1' );
		$submenu_bg     = self::sanitize_color( $cfg['submenu_bg'] ?? '', '#111827' );
		$submenu_color  = self::sanitize_color( $cfg['submenu_text_color'] ?? '', '#b8c4d2' );
		$bar_text_color = self::sanitize_color( $cfg['admin_bar_text_color'] ?? '', '#f8fafc' );

		$m_size = self::clamp_float( $cfg['menu_font_size'] ?? 14, 10.0, 20.0 );
		$m_lh   = self::clamp_float( $cfg['menu_line_height'] ?? 1.5, 1.0, 2.5 );
		$s_size = self::clamp_float( $cfg['submenu_font_size'] ?? 13, 10.0, 18.0 );
		$s_lh   = self::clamp_float( $cfg['submenu_line_height'] ?? 1.4, 1.0, 2.5 );
		$s_fw   = (int) self::clamp_float( $cfg['submenu_font_weight'] ?? 500, 100.0, 900.0 );
		$s_ind  = (int) self::clamp_float( $cfg['submenu_indent'] ?? 42, 0.0, 80.0 );

		$mp_t = (int) self::clamp_float( $cfg['menu_item_padding_top'] ?? 0, 0.0, 40.0 );
		$mp_r = (int) self::clamp_float( $cfg['menu_item_padding_right'] ?? 10, 0.0, 60.0 );
		$mp_b = (int) self::clamp_float( $cfg['menu_item_padding_bottom'] ?? 0, 0.0, 40.0 );
		$mp_l = (int) self::clamp_float( $cfg['menu_item_padding_left'] ?? 10, 0.0, 60.0 );
		$smp_t = (int) self::clamp_float( $cfg['submenu_item_padding_top'] ?? 6, 0.0, 40.0 );
		$smp_r = (int) self::clamp_float( $cfg['submenu_item_padding_right'] ?? 12, 0.0, 60.0 );
		$smp_b = (int) self::clamp_float( $cfg['submenu_item_padding_bottom'] ?? 6, 0.0, 40.0 );
		$smp_l = (int) self::clamp_float( $cfg['submenu_item_padding_left'] ?? 12, 0.0, 60.0 );
		$sub_hover = self::sanitize_color_or_empty( $cfg['submenu_hover_bg'] ?? '' );
		$opensub_bg = self::sanitize_color_or_empty( $cfg['opensub_bg'] ?? '' );
		$current_bg = self::sanitize_color_or_empty( $cfg['current_bg'] ?? '' );
		$soft_text  = self::soft_hover_text( $hover_color, $hover_bg, $menu_bg, $menu_color );

		// v1.15.0：底色不是淡色的四個地方，各自看底色決定字色（預覽：ys-admin-menu-theme.js 的 solidTexts()）。
		$sub_back = static fn( float $part ): array => YSLoginStyle::mix( self::rgb( $submenu_bg ), self::rgb( $hover_bg ), $part );
		$texts    = [
			'current-text'         => self::readable_text( self::rgb( '' !== $current_bg ? $current_bg : $hover_bg ), $hover_color, $menu_color ),
			'opensub-text'         => self::readable_text( self::rgb( '' !== $opensub_bg ? $opensub_bg : $hover_bg ), $hover_color, $menu_color ),
			'submenu-hover-text'   => self::readable_text( '' !== $sub_hover ? self::rgb( $sub_hover ) : $sub_back( 0.28 ), $hover_color, $submenu_color ),
			'submenu-current-text' => self::readable_text( $sub_back( 0.36 ), $hover_color, $submenu_color ),
		];
		?>
<style id="ys-admin-menu-theme">
:root {
    --ys-theme-admin-main-bg: <?php echo esc_attr( $bg ); ?>;
    --ys-theme-admin-bar-bg: <?php echo esc_attr( $bar_bg ); ?>;
    --ys-theme-admin-bar-text: <?php echo esc_attr( $bar_text_color ); ?>;
    --ys-theme-menu-bg: <?php echo esc_attr( $menu_bg ); ?>;
    --ys-theme-menu-text: <?php echo esc_attr( $menu_color ); ?>;
    --ys-theme-menu-icon-color: <?php echo esc_attr( $icon_color ); ?>;
    --ys-theme-submenu-bg: <?php echo esc_attr( $submenu_bg ); ?>;
    --ys-theme-submenu-text: <?php echo esc_attr( $submenu_color ); ?>;
    --ys-theme-hover-bg: <?php echo esc_attr( $hover_bg ); ?>;
    --ys-theme-opensub-bg: <?php echo esc_attr( '' !== $opensub_bg ? $opensub_bg : $hover_bg ); ?>;
    --ys-theme-current-bg: <?php echo esc_attr( '' !== $current_bg ? $current_bg : $hover_bg ); ?>;
    --ys-theme-hover-text: <?php echo esc_attr( $hover_color ); ?>;
<?php if ( $soft_text !== $hover_color ) : // 一樣時不印，runtime CSS 會用 Hover 文字顏色。 ?>
    --ys-theme-hover-soft-text: <?php echo esc_attr( $soft_text ); ?>;
<?php endif; ?>
<?php foreach ( array_diff( $texts, [ $hover_color ] ) as $name => $text ) : // 同上，一樣的不印。 ?>
    --ys-theme-<?php echo esc_attr( $name ); ?>: <?php echo esc_attr( $text ); ?>;
<?php endforeach; ?>
    --ys-theme-menu-font-size: <?php echo esc_attr( (string) $m_size ); ?>px;
    --ys-theme-menu-line-height: <?php echo esc_attr( (string) $m_lh ); ?>;
    --ys-theme-submenu-font-size: <?php echo esc_attr( (string) $s_size ); ?>px;
    --ys-theme-submenu-line-height: <?php echo esc_attr( (string) $s_lh ); ?>;
    --ys-theme-submenu-font-weight: <?php echo esc_attr( (string) $s_fw ); ?>;
    --ys-theme-menu-width: 300px;
    --ys-theme-menu-drawer-width: 340px;
    --ys-theme-menu-item-height: 36px;
    --ys-theme-menu-item-radius: 7px;
    --ys-theme-menu-item-gap: 12px;
    --ys-theme-menu-item-x: 10px;
    --ys-theme-menu-item-pt: <?php echo esc_attr( (string) $mp_t ); ?>px;
    --ys-theme-menu-item-pr: <?php echo esc_attr( (string) $mp_r ); ?>px;
    --ys-theme-menu-item-pb: <?php echo esc_attr( (string) $mp_b ); ?>px;
    --ys-theme-menu-item-pl: <?php echo esc_attr( (string) $mp_l ); ?>px;
    --ys-theme-submenu-item-pt: <?php echo esc_attr( (string) $smp_t ); ?>px;
    --ys-theme-submenu-item-pr: <?php echo esc_attr( (string) $smp_r ); ?>px;
    --ys-theme-submenu-item-pb: <?php echo esc_attr( (string) $smp_b ); ?>px;
    --ys-theme-submenu-item-pl: <?php echo esc_attr( (string) $smp_l ); ?>px;
    --ys-theme-submenu-hover-bg: <?php echo esc_attr( '' !== $sub_hover ? $sub_hover : 'color-mix(in srgb, var( --ys-theme-hover-bg ) 28%, transparent)' ); ?>;
    --ys-theme-submenu-indent: <?php echo esc_attr( (string) $s_ind ); ?>px;
}
</style>
		<?php
	}

	/**
	 * v1.14.0：左側選單滑過與聚焦那一列的字色。底色是 Hover 背景色的 22% 疊在選單背景上，選單設成淺底時也是淺的，
	 * 「Hover 文字顏色」（預設白色）會看不清楚：對比不到 4.5、而選單文字比較清楚時，改用選單文字顏色。
	 * 設定頁的即時預覽（ys-admin-menu-theme.js 的 softHoverText()）是同一套算法。
	 */
	private static function soft_hover_text( string $hover_text, string $hover_bg, string $menu_bg, string $menu_text ): string {
		$back = YSLoginStyle::mix( self::rgb( $menu_bg ), self::rgb( $hover_bg ), 0.22 );
		$now  = YSLoginStyle::contrast( self::rgb( $hover_text ), $back );

		return $now < 4.5 && YSLoginStyle::contrast( self::rgb( $menu_text ), $back ) > $now ? $menu_text : $hover_text;
	}

	/**
	 * v1.15.0：在 $back 這個底色上看得清楚的字色。先用「Hover 文字顏色」，對比不到 4.5 時改用那一列平常的字色 $own；
	 * 兩個都不到 4.5 時，有 3 的照用（店家自己配的顏色不硬換），連 3 都沒有才換成深字或白字。
	 *
	 * @param array{0:int,1:int,2:int} $back 底色。
	 */
	private static function readable_text( array $back, string $hover_text, string $own ): string {
		foreach ( [ [ 4.5, [ $hover_text, $own ] ], [ 3, [ $hover_text, $own ] ], [ 4.5, [ '#1d2327', '#ffffff', '#000000' ] ] ] as [ $need, $texts ] ) {
			foreach ( $texts as $text ) {
				if ( YSLoginStyle::contrast( self::rgb( $text ), $back ) >= $need ) {
					return $text;
				}
			}
		}

		return $hover_text;
	}

	/** 色碼（3 碼或 6 碼）轉成 [ r, g, b ]。 */
	private static function rgb( string $hex ): array {
		return YSLoginStyle::rgb( 4 === strlen( $hex ) ? (string) preg_replace( '/[^#]/', '$0$0', $hex ) : $hex );
	}

	/**
	 * 啟用時為 admin body 加上 runtime class。
	 *
	 * @param string $classes Admin body classes.
	 */
	public static function add_body_class( $classes ): string {
		$base = is_string( $classes ) ? $classes : '';
		$cfg  = self::get_config();

		if ( empty( $cfg['enabled'] ) ) {
			return $base;
		}

		return $base . ' ys-theme-active ';
	}

	/**
	 * Enqueue the companion stylesheet/script on all wp-admin pages.
	 *
	 * 只在皮膚啟用時載入：停用後後台完全回到 WordPress 原生的選單樣式與點擊行為。
	 */
	public static function enqueue_runtime_css(): void {
		$cfg = self::get_config();
		if ( empty( $cfg['enabled'] ) ) {
			return;
		}

		wp_enqueue_style(
			'ys-admin-menu-theme-runtime',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/css/ys-admin-menu-theme-runtime.css',
			[ 'admin-menu' ],
			YS_ADMIN_MENU_VERSION
		);

		wp_enqueue_script(
			'ys-admin-menu-theme-runtime',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-theme-runtime.js',
			[],
			YS_ADMIN_MENU_VERSION,
			true
		);
	}

	/**
	 * 目前實際生效的樣式設定（已存的值疊上預設值）。
	 *
	 * 匯出設定用：從沒存過樣式的站也匯出完整內容，匯入另一站後外觀與來源站一致。
	 *
	 * @return array<string, mixed>
	 */
	public static function effective_config(): array {
		return self::get_config();
	}

	/**
	 * Read saved config with defaults. Missing option means default enabled.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_config(): array {
		$cfg = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $cfg ) ) {
			$cfg = [];
		}

		return wp_parse_args( $cfg, self::default_config() );
	}

	/**
	 * 沒存過的值。由 YS CART 畫的時候用它的（YS_CART_DEFAULTS）。
	 *
	 * @return array<string, mixed>
	 */
	public static function default_config(): array {
		$defaults = [
			'enabled'               => true,
			'admin_main_bg'         => '#f5f7fb',
			'menu_bg'               => '#1f2937',
			'menu_text_color'       => '#f8fafc',
			'menu_icon_color'       => '#cbd5e1',
			'admin_bar_bg'          => '#111827',
			'admin_bar_text_color'  => '#f8fafc',
			'submenu_bg'            => '#111827',
			'submenu_text_color'    => '#b8c4d2',
			'menu_font_size'        => 15,
			'menu_line_height'      => 1.5,
			'submenu_font_size'     => 14,
			'submenu_line_height'   => 1.45,
			'menu_hover_bg'         => '#2563eb',
			'menu_hover_text_color' => '#ffffff',
			'section_label_color'       => '',
			'section_label_bg'          => '',
			'section_label_font_size'   => 11,
			'section_label_font_weight' => 700,
			'section_label_padding_top'    => 7,
			'section_label_padding_right'  => 12,
			'section_label_padding_bottom' => 7,
			'section_label_padding_left'   => 12,
			'section_label_margin_top'    => 10,
			'section_label_margin_right'  => 0,
			'section_label_margin_bottom' => 4,
			'section_label_margin_left'   => 0,
			'menu_item_padding_top'    => 0,
			'menu_item_padding_right'  => 10,
			'menu_item_padding_bottom' => 0,
			'menu_item_padding_left'   => 10,
			'submenu_item_padding_top'    => 6,
			'submenu_item_padding_right'  => 12,
			'submenu_item_padding_bottom' => 6,
			'submenu_item_padding_left'   => 12,
			'submenu_font_weight'         => 500,
			'submenu_indent'              => 42,
			'submenu_hover_bg'            => '',
			'opensub_bg'                 => '',
			'current_bg'                 => '',
		];

		return self::sets_look_for_ys_cart() ? array_merge( $defaults, self::YS_CART_DEFAULTS ) : $defaults;
	}

	/**
	 * 分組標籤（帶標題分隔列）樣式，供 YSMenuRouter::output_section_label_css 套用。
	 * 無條件可讀（不依賴皮膚 enabled）。
	 *
	 * @return array{color:string,bg:string,font_size:int,font_weight:int,padding_y:int,padding_x:int}
	 */
	public static function get_section_label_style(): array {
		$cfg    = self::get_config();
		$before = class_exists( 'WPMenuEditor', false ) ? YSSettingsInUse::before() : null;
		if ( null !== $before ) { // v1.15.0：搬過來的只有分組標籤這幾項；Admin Menu Editor 還沒停用時照搬之前的。
			$is_label = static fn( string $key ): bool => 0 === strpos( $key, 'section_label_' );
			$old      = is_array( $before[ self::OPTION_KEY ] ?? null ) ? $before[ self::OPTION_KEY ] : [];
			$cfg      = array_filter( wp_parse_args( $old, self::default_config() ), $is_label, ARRAY_FILTER_USE_KEY ) + $cfg;
		}
		return [
			'color'       => self::sanitize_color_or_empty( $cfg['section_label_color'] ?? '' ),
			'bg'          => self::sanitize_color_or_empty( $cfg['section_label_bg'] ?? '' ),
			'font_size'   => (int) self::clamp_float( $cfg['section_label_font_size'] ?? 11, 8.0, 24.0 ),
			'font_weight' => (int) self::clamp_float( $cfg['section_label_font_weight'] ?? 700, 100.0, 900.0 ),
			'padding_top'    => (int) self::clamp_float( $cfg['section_label_padding_top'] ?? 7, 0.0, 40.0 ),
			'padding_right'  => (int) self::clamp_float( $cfg['section_label_padding_right'] ?? 12, 0.0, 60.0 ),
			'padding_bottom' => (int) self::clamp_float( $cfg['section_label_padding_bottom'] ?? 7, 0.0, 40.0 ),
			'padding_left'   => (int) self::clamp_float( $cfg['section_label_padding_left'] ?? 12, 0.0, 60.0 ),
			'margin_top'    => (int) self::clamp_float( $cfg['section_label_margin_top'] ?? 10, 0.0, 80.0 ),
			'margin_right'  => (int) self::clamp_float( $cfg['section_label_margin_right'] ?? 0, 0.0, 60.0 ),
			'margin_bottom' => (int) self::clamp_float( $cfg['section_label_margin_bottom'] ?? 4, 0.0, 80.0 ),
			'margin_left'   => (int) self::clamp_float( $cfg['section_label_margin_left'] ?? 0, 0.0, 60.0 ),
		];
	}

	/**
	 * Sanitize a hex color but allow empty string (empty = inherit / transparent).
	 */
	private static function sanitize_color_or_empty( $value ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return '';
		}
		$clean = sanitize_hex_color( trim( $value ) );
		return is_string( $clean ) ? $clean : '';
	}

	private static function sanitize_color( $value, string $default ): string {
		if ( ! is_string( $value ) ) {
			return $default;
		}

		$clean = sanitize_hex_color( $value );
		return $clean ? $clean : $default;
	}

	private static function clamp_float( $value, float $min, float $max ): float {
		$num = is_numeric( $value ) ? (float) $value : $min;
		if ( is_nan( $num ) ) {
			$num = $min;
		}

		return max( $min, min( $max, $num ) );
	}
}
