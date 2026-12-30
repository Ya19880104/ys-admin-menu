<?php
/**
 * 跟 YS CART 一起使用時的「原生選單樣式」：在本外掛這一頁設定，畫面由 YS CART 畫。
 *
 * YS CART（有 YSMenuOwnership::YIELDS_MENU_LOOK 的版本，見 YSAdminThemeRenderer::sets_look_for_ys_cart()）看到 YS_ADMIN_MENU_OWNS_MENU_LOOK 就收起自己的「原生選單樣式」頁，
 * 照舊用它的 ys_ec_admin_theme_config 畫左側選單、頂端工具列與它自己頁面裡的選單。這個類別讓那一份跟本外掛的設定一致：
 *   - 本外掛的樣式設定每次寫入（設定頁儲存、重設、匯入、其他程式改 option）都寫一份過去。停用本外掛時它就是最後的樣子。
 *   - 兩邊不一樣時（第一次一起使用、本外掛停用或退回舊版期間在 YS CART 改過），以 YS CART 那一份為準帶進來：畫面一直是照它畫的，
 *     這樣外觀不變。本外掛原本的設定第一次被換掉之前先原樣存到 BACKUP_OPTION。
 *   - 例外：YS CART 沒有存過、之前也沒有一起用過（先用本外掛，後來才裝 YS CART）：以本外掛的為準。
 *
 * 舊版 YS CART（沒有那個常數）照舊由它自己那一頁設定，這裡什麼都不寫。
 *
 * @package YangSheep\AdminMenu\Theme
 */

namespace YangSheep\AdminMenu\Theme;

defined( 'ABSPATH' ) || exit;

final class YSThemeConfigBridge {

	/** YS CART 畫選單樣式時讀的設定。 */
	public const CORE_OPTION_KEY = 'ys_ec_admin_theme_config';

	/** 本外掛原本的樣式設定，第一次被 YS CART 那一份換掉之前的原樣（autoload no；之後只有 swap_with_backup() 會換）。 */
	public const BACKUP_OPTION = 'ys_admin_menu_theme_config_before_ys_cart';

	/** v1.13.0：備份裡的記號：按過「換回原本的」，備份裡放的是換回之前的那一份。 */
	private const SWAPPED_KEY = '_swapped';

	/** 兩邊都有的顏色。 */
	private const COLORS = [
		'admin_main_bg', 'menu_bg', 'menu_text_color', 'menu_icon_color', 'admin_bar_bg',
		'admin_bar_text_color', 'submenu_bg', 'submenu_text_color', 'menu_hover_bg', 'menu_hover_text_color',
	];

	/** YS CART 的頁面沒有的顏色（空字串＝沒設，用 Hover 背景色）。 */
	private const DETAIL_COLORS = [ 'submenu_hover_bg', 'opensub_bg', 'current_bg' ];

	/** 兩邊都有的數字：[ 最小, 最大 ]。 */
	private const NUMBERS = [
		'menu_font_size'      => [ 10, 20 ],
		'menu_line_height'    => [ 1, 2.5 ],
		'submenu_font_size'   => [ 10, 18 ],
		'submenu_line_height' => [ 1, 2.5 ],
	];

	/** YS CART 的頁面沒有的數字：[ 最小, 最大 ]。 */
	private const DETAIL_NUMBERS = [
		'menu_item_padding_top'       => [ 0, 40 ],
		'menu_item_padding_right'     => [ 0, 60 ],
		'menu_item_padding_bottom'    => [ 0, 40 ],
		'menu_item_padding_left'      => [ 0, 60 ],
		'submenu_item_padding_top'    => [ 0, 40 ],
		'submenu_item_padding_right'  => [ 0, 60 ],
		'submenu_item_padding_bottom' => [ 0, 40 ],
		'submenu_item_padding_left'   => [ 0, 60 ],
		'submenu_font_weight'         => [ 100, 900 ],
		'submenu_indent'              => [ 0, 80 ],
	];

	/** 正在把 YS CART 那一份帶進來：這時候寫本外掛的設定不寫回去（見 take_from_core()）。 */
	private static bool $taking = false;

	public static function register(): void {
		add_action( 'add_option_' . YSAdminThemeRenderer::OPTION_KEY, [ self::class, 'on_add' ], 10, 2 );
		add_action( 'update_option_' . YSAdminThemeRenderer::OPTION_KEY, [ self::class, 'on_update' ], 10, 2 );
		// 刪除之前的那個 hook：要讀得到刪掉以前的值（mirror() 用它判斷兩邊本來是不是一致）。
		add_action( 'delete_option', [ self::class, 'on_delete' ] );

		// 只有後台頁會畫選單；在 YS CART 於 admin_head 讀設定之前拉齊。
		if ( is_admin() && ! wp_doing_ajax() ) {
			self::synchronize();
		}
	}

	/** 啟用本外掛時：YS CART 已經在，畫面本來就是它畫的，它沒存過設定就是照預設。 */
	public static function activate(): void {
		self::synchronize( true );
	}

	public static function on_add( $option, $value ): void {
		self::mirror( (array) $value, [] );
	}

	public static function on_update( $old_value, $value ): void {
		self::mirror( (array) $value, (array) $old_value );
	}

	public static function on_delete( $option ): void {
		if ( YSAdminThemeRenderer::OPTION_KEY === $option ) {
			self::mirror( [], self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [] );
		}
	}

	/**
	 * 兩邊不一樣時拉齊；一樣就什麼都不寫（平常每個後台頁都是這樣，不多查資料庫）。
	 *
	 * @param bool $ys_cart_painted 確定畫面原本是 YS CART 畫的（它沒有存過設定時，照它的預設）。
	 */
	public static function synchronize( bool $ys_cart_painted = false ): void {
		if ( ! YSAdminThemeRenderer::sets_look_for_ys_cart() || self::in_sync() ) {
			return;
		}

		// 要動設定之前重讀一次：同時打開的另一個後台頁可能剛拉齊，使用者也可能已經又存過。
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( self::in_sync() ) {
			return;
		}

		$core = self::stored( self::CORE_OPTION_KEY );
		if ( null === $core && ! $ys_cart_painted && ! self::painted_by_ys_cart_before() ) {
			$own = self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [];
			self::mirror( $own, $own );
			return;
		}
		self::take_from_core( $core ?? [] );
	}

	/** 剛存的樣式有沒有套用：由 YS CART 畫的時候，它讀的那一份也要寫成了，不然下次打開後台會照它那一份換回去。 */
	public static function is_applied(): bool {
		return ! YSAdminThemeRenderer::sets_look_for_ys_cart() || self::in_sync();
	}

	/**
	 * v1.13.0：另外留著的那一份（BACKUP_OPTION）跟現在的不一樣時，設定頁給「換回」的按鈕。
	 *
	 * @return string 'own'＝這一頁原本的；'previous'＝按過「換回原本的」之後留下的前一份；''＝沒有留，或換了也一樣。
	 */
	public static function restorable(): string {
		$backup = self::stored( self::BACKUP_OPTION );
		$now    = self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [];
		if ( null === $backup || self::looks_same( self::with_look_of( $backup, $now ), $now ) ) {
			return '';
		}
		return empty( $backup[ self::SWAPPED_KEY ] ) ? 'own' : 'previous';
	}

	/**
	 * v1.13.0：換成另外留著的那一份；現在的這一份改放進備份，再按一次就換回來。
	 *
	 * @return bool 有沒有換成。
	 */
	public static function swap_with_backup(): bool {
		$backup = self::stored( self::BACKUP_OPTION );
		if ( null === $backup ) {
			return false;
		}
		$now  = self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [];
		$next = self::with_look_of( $backup, $now );
		update_option( YSAdminThemeRenderer::OPTION_KEY, $next, true );
		if ( ! self::looks_same( self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [], $next ) || ! self::is_applied() ) {
			return false; // 沒換成就不動備份，原本的那一份才不會不見。
		}
		update_option( self::BACKUP_OPTION, [ self::SWAPPED_KEY => empty( $backup[ self::SWAPPED_KEY ] ) ] + $now, false );
		return true;
	}

	/**
	 * $look 的顏色、字級與留白；啟用、套用範圍、分組標籤照 $rest（YS CART 那一份換掉的不是它們）。
	 *
	 * @param array<string, mixed> $look
	 * @param array<string, mixed> $rest
	 * @return array<string, mixed>
	 */
	private static function with_look_of( array $look, array $rest ): array {
		$keep = array_filter(
			$rest,
			static fn( $key ): bool => in_array( $key, [ 'enabled', 'scope' ], true ) || 0 === strpos( (string) $key, 'section_label_' ),
			ARRAY_FILTER_USE_KEY
		);
		return $keep + array_diff_key( self::known( $look ), [ 'enabled' => true, 'scope' => true ] );
	}

	/**
	 * 本外掛的樣式設定改了：寫一份到 YS CART 讀的那一份。
	 *
	 * 舊版 YS CART 在時不寫（那是它自己那一頁的設定）。YS CART 沒啟用時，只有兩邊本來就一致（一起用過）才跟著改，
	 * 它再啟用時就是這裡最後的樣子；其他情形那一份是 YS CART 自己的，不動。
	 *
	 * @param array<string, mixed> $own    本外掛新的設定。
	 * @param array<string, mixed> $before 本外掛改之前的設定。
	 */
	private static function mirror( array $own, array $before ): void {
		$paired = YSAdminThemeRenderer::sets_look_for_ys_cart();
		if ( ! $paired && YSAdminThemeRenderer::yields_to_ys_cart() ) {
			return;
		}

		$core = self::stored( self::CORE_OPTION_KEY );
		if ( ! $paired ) {
			[ $own, $before ] = self::keep_untouched( $own, $before, $core ?? [] );
		}
		if ( ! self::$taking && ( $paired || ( null !== $core && ! self::painted_by_ys_cart_before() && self::looks_same( $before, $core ) ) ) ) {
			self::write_core( self::known( $own ), $core );
		}

		// 讓位紀錄只用來分辨「YS CART 沒存過設定，但畫面是它畫的」；這裡存過設定之後就以這裡的為準。
		delete_option( YSAdminThemeRenderer::STAND_DOWN_OPTION );
	}

	/**
	 * YS CART 沒啟用時存的設定，子選單項內距沒動過也會存成本外掛自己畫時的預設（跟 YS CART 畫的不同）：
	 * 改之前、改之後都是那個預設的，照 YS CART 那一份，不然它再啟用時留白會變。套用範圍在這時候沒有欄位，也一樣。
	 *
	 * @param array<string, mixed> $own
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $core
	 * @return array{0:array<string, mixed>,1:array<string, mixed>} [ 改之後, 改之前 ]
	 */
	private static function keep_untouched( array $own, array $before, array $core ): array {
		$defaults = YSAdminThemeRenderer::default_config();
		foreach ( array_keys( YSAdminThemeRenderer::YS_CART_DEFAULTS ) as $key ) {
			$default = $defaults[ $key ] ?? null;
			$theirs  = $core[ $key ] ?? null;
			if ( ( $before[ $key ] ?? $default ) != $default ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 6 與 6.0 要當成一樣。
				continue;
			}
			$before[ $key ] = $theirs;
			if ( ( $own[ $key ] ?? $default ) == $default ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 同上。
				$own[ $key ] = $theirs;
			}
		}
		return [ $own, $before ];
	}

	/**
	 * @param array<string, mixed>      $own  known() 整理過的設定。
	 * @param array<string, mixed>|null $core
	 */
	private static function write_core( array $own, ?array $core ): void {
		$defaults = self::painted_defaults();
		foreach ( array_merge( self::DETAIL_COLORS, array_keys( self::DETAIL_NUMBERS ) ) as $key ) {
			// 跟沒設一樣的不寫過去：YS CART 照它原本的樣子畫。
			if ( array_key_exists( $key, $own ) && $own[ $key ] == $defaults[ $key ] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 42 與 42.0 要當成一樣。
				unset( $own[ $key ] );
			}
		}
		if ( self::looks_same( $own, $core ?? [] ) ) {
			return;
		}

		// 本外掛不認得的鍵（YS CART 之後的版本加的）留著。
		$next = $own + array_diff_key( $core ?? [], $defaults );
		if ( [] === $next ) {
			delete_option( self::CORE_OPTION_KEY );
		} else {
			update_option( self::CORE_OPTION_KEY, $next, true );
		}
	}

	/**
	 * 以 YS CART 那一份為準。分組標籤的樣式是本外掛自己的，照留；其他換成 YS CART 的，它沒有的細部設定就是沒設
	 * （本外掛以前存的那幾項在一起使用時沒有作用，帶過去會讓畫面突然變樣）。
	 *
	 * 這裡只換本外掛自己的，不寫 YS CART 那一份：讀到寫的這段時間，使用者可能在另一個分頁剛存好新的樣式，寫回去會把它蓋掉。
	 * 兩邊因此又不一樣時，下一次打開後台再拉齊。
	 *
	 * @param array<string, mixed> $core
	 */
	private static function take_from_core( array $core ): void {
		$own = self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [];
		if ( [] !== $own && null === get_option( self::BACKUP_OPTION, null ) && ! add_option( self::BACKUP_OPTION, $own, '', false ) ) {
			return; // 原本的設定存不起來就先不換，下次打開後台頁再試。
		}

		$labels = array_filter( $own, static fn( $key ): bool => 0 === strpos( (string) $key, 'section_label_' ), ARRAY_FILTER_USE_KEY );
		$next   = self::known( $core ) + $labels;

		self::$taking = true;
		if ( [] === $next ) {
			delete_option( YSAdminThemeRenderer::OPTION_KEY );
		} else {
			update_option( YSAdminThemeRenderer::OPTION_KEY, $next, true );
		}
		self::$taking = false;
	}

	private static function in_sync(): bool {
		return self::looks_same(
			self::stored( YSAdminThemeRenderer::OPTION_KEY ) ?? [],
			self::stored( self::CORE_OPTION_KEY ) ?? []
		);
	}

	/**
	 * 兩份設定由 YS CART 畫出來是不是一樣（存的值疊上預設，只看兩邊同步的那些鍵）。
	 *
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private static function looks_same( array $a, array $b ): bool {
		$defaults = self::painted_defaults();
		return array_merge( $defaults, self::known( $a ) ) == array_merge( $defaults, self::known( $b ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 14 與 14.0 要當成一樣。
	}

	/** 以前一起用過（YS CART 畫、本外掛的樣式讓位時會記一筆）。 */
	private static function painted_by_ys_cart_before(): bool {
		return '' !== (string) get_option( YSAdminThemeRenderer::STAND_DOWN_OPTION, '' );
	}

	/**
	 * 兩邊同步的鍵與 YS CART 畫的時候沒設的值。
	 *
	 * @return array<string, mixed>
	 */
	private static function painted_defaults(): array {
		return array_filter(
			array_merge( YSAdminThemeRenderer::default_config(), YSAdminThemeRenderer::YS_CART_DEFAULTS ),
			static fn( $key ): bool => 0 !== strpos( (string) $key, 'section_label_' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * 只留同步的鍵、而且值合法的（不合法的拿掉＝照預設，跟 YS CART 畫的時候一樣）。
	 *
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private static function known( array $raw ): array {
		$out = [];
		if ( array_key_exists( 'enabled', $raw ) ) {
			$out['enabled'] = ! empty( $raw['enabled'] );
		}
		if ( in_array( $raw['scope'] ?? null, YSAdminThemeRenderer::SCOPES, true ) ) {
			$out['scope'] = $raw['scope'];
		}
		foreach ( array_merge( self::COLORS, self::DETAIL_COLORS ) as $key ) {
			$color = is_string( $raw[ $key ] ?? null ) ? sanitize_hex_color( $raw[ $key ] ) : '';
			if ( is_string( $color ) && '' !== $color ) {
				$out[ $key ] = $color;
			}
		}
		foreach ( self::NUMBERS + self::DETAIL_NUMBERS as $key => [ $min, $max ] ) {
			$value = $raw[ $key ] ?? null;
			if ( is_numeric( $value ) && ! is_nan( (float) $value ) ) {
				$out[ $key ] = max( $min, min( $max, 0 + $value ) );
			}
		}
		return $out;
	}

	/**
	 * @return array<string, mixed>|null 沒有這個 option，或存的不是陣列時是 null（YS CART 也當成沒存過）。
	 */
	private static function stored( string $name ): ?array {
		$value = get_option( $name, null );
		return is_array( $value ) ? $value : null;
	}
}
