<?php
/**
 * 後台選單路由器（v2.39.0）
 *
 * 在 admin_menu hook（priority 9999，AFTER all add_menu_page 呼叫）讀取
 * `ys_admin_menu_config` JSON option，套用於 WordPress 全域 $menu / $submenu：
 *
 *   1. 若使用者 ID 在 ys_cart.hide_for_user_ids → 移除所有 ys-* 開頭的頂層選單
 *   2. 套用 wp_native.items 的 role-based 過濾
 *   3. 套用 wp_native.user_overrides — 指定使用者只看到允許的 slug
 *   4. **v2.39.0**：套用 items[].hide=true → 從 sidebar 完全移除（含 sub-page）
 *   5. 依 wp_native.items[].order 重排頂層選單順序
 *   6. 注入「空白標題」分隔列（separator items）
 *   7. 透過 admin_head echo inline CSS 套用顏色
 *   8. **v2.39.0**：admin_init 攔截 ?page= 直接訪問 hidden slugs（非 super-admin → 404）
 *   9. **v2.39.0**：套用 user_overrides.items[]（含 hide_ys_cart 完全隱藏）
 *
 * Schema 範例見 YSPermissionAdmin phpdoc。
 *
 * 容錯設計：
 *   - 沒有 config → 不動 $menu（pass-through）
 *   - super-admin（is_super_admin）：永遠不被 hide_for_user_ids / hide / user_overrides 影響
 *   - color sanitize via sanitize_hex_color
 *   - slug sanitize via sanitize_html_class
 *   - REST / WP-CLI / cron 上下文：guard_hidden_pages 自動 bypass
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   2.37.1
 * @updated 2.39.0
 */

namespace YangSheep\AdminMenu\Menu;

defined( 'ABSPATH' ) || exit;

class YSMenuRouter {

	/** wp_options key — 選單設定（JSON / array） */
	public const OPTION_KEY = 'ys_admin_menu_config';

	/** v1.15.0：with_preview() 做完要還原的全域變數。 */
	private const PREVIEW_GLOBALS = [
		'menu', 'submenu', '_wp_menu_nopriv', '_wp_submenu_nopriv', '_wp_real_parent_file', '_registered_pages', '_parent_pages', 'admin_page_hooks',
		'pagenow', 'plugin_page', 'typenow', 'parent_file', 'submenu_file', 'self', 'current_user',
	];

	/** v1.15.0：with_preview() 裡，從設定整理出來的表、這個人是不是管理員，都只算一次（試算要問幾萬次）：名稱 => [ 依據, 結果 ]。平常是 null，每次照舊重新整理。 @var array<string,array{0:array,1:mixed}>|null */
	private static ?array $preview_tables = null;

	/** v1.13.0：每個後台帳號自己的兩步驟登入頁（YSTwoFactorProfile::PAGE_SLUG），直接開網址一律放行。 */
	private const OWN_TWO_FACTOR_PAGE = 'ys-admin-menu-my-two-factor';

	/**
	 * 註冊 hook
	 */
	public static function register(): void {
		// admin_menu 預設 priority 為 10；此處用 9999 確保 AFTER 全部 add_menu_page
		add_action( 'admin_menu', [ self::class, 'apply_config' ], 9999 );
		add_action( 'admin_head', [ self::class, 'output_colors' ] );
		add_action( 'admin_head', [ self::class, 'output_section_label_css' ] );
		// v2.39.0：擋直接訪問 hidden slugs（非 super-admin）。v1.14.0：最前面先判斷一次（guard_before_others()），原本的時間再判斷一次。
		add_action( 'admin_init', [ self::class, 'guard_before_others' ], PHP_INT_MIN );
		add_action( 'admin_init', [ self::class, 'guard_hidden_pages' ] );
		// v1.15.0：有的外掛在 init、wp_loaded 就處理表單，這時就能確定會擋的先擋（guard_before_init()）。
		add_action( 'init', [ self::class, 'guard_before_init' ], PHP_INT_MIN );
		// v1.1.0：造訪「已提升至頂層」的頁面時，把側欄高亮指到提升後的頂層項。
		add_filter( 'parent_file', [ self::class, 'fix_promoted_highlight' ] );
		// v1.1.1：hook 型提升頁，WP 核心以 $self（請求檔名）比對仍會讓原父層帶
		// current/展開 class（繞過 parent_file filter）→ footer 收斂殘留 class。
		add_action( 'admin_footer', [ self::class, 'print_promoted_highlight_fix' ], 5 );
		// v1.3.0：子選單「複製到主選單」——原位置在這個帳號的側欄裡看不到時，目前頁的高亮改標在複製項。
		// 判斷排在 fix_promoted_highlight（10）之後；實際改 class 在 footer（WordPress 在 parent_file
		// filter 之後還會用 get_admin_page_parent() 重算父選單，伺服器端改不動）。
		add_filter( 'parent_file', [ self::class, 'fix_copy_highlight' ], 11 );
		add_action( 'admin_footer', [ self::class, 'print_copy_highlight_fix' ], 5 );
		// v1.7.0：換到別的上層顯示的選單（display_parent），目前頁的高亮改標在新位置。
		add_filter( 'parent_file', [ self::class, 'fix_moved_highlight' ], 12 );
		add_filter( 'submenu_file', [ self::class, 'fix_moved_submenu_file' ], 10, 2 );
		add_action( 'admin_footer', [ self::class, 'print_moved_highlight_fix' ], 5 );
		// v1.7.0：開新分頁的選單、子選單分組標題、改名時頁面標題也跟著改。
		add_action( 'admin_footer', [ self::class, 'print_menu_link_fix' ], 5 );
		add_filter( 'admin_title', [ self::class, 'filter_admin_title' ], 10, 2 );
		// v1.7.1 起掛在 admin_menu 最後一個 priority（比外掛載入時就掛好的 Hub client 晚註冊，同一個 priority 排在它後面）。
		// v1.11.5：名稱交給 Hub client 2.0.10 的名稱校正與 YS CART 核心，這裡只在不是電商網站時換圖示；本外掛接手時（有設定）不在這裡跑。
		add_action( 'admin_menu', [ self::class, 'neutral_toolbox_icon' ], PHP_INT_MAX );
		self::$toolbox_icon_hooked = true;
		// v1.12.0：admin_menu 跑完時的選單快照（只在「選單與權限」頁與列舉 REST 記；remember_menu_snapshot()）。
		add_action( 'admin_menu', [ self::class, 'remember_menu_snapshot' ], PHP_INT_MAX );
	}

	/** v1.11.5：register() 有把 neutral_toolbox_icon() 掛在 admin_menu 的 PHP_INT_MAX（接手時只拿掉自己掛的）。 */
	private static bool $toolbox_icon_hooked = false;

	/** v1.11.5：「YS 工具箱」頂層選單的統一名稱（Hub client 2.0.10、3.0.1 之後的 YS CART 核心都用這個名稱）。v1.7.1 起的常數名稱照舊。 */
	public const TOOLBOX_NEUTRAL_LABEL = 'YS 工具箱';
	private const TOOLBOX_NEUTRAL_ICON = 'dashicons-screenoptions';
	private const TOOLBOX_SHARED_ICON  = 'dashicons-store';

	/**
	 * v1.11.5：認得出「名稱還是統一名稱」用：名稱後面只准接空白，或（可隔空白）WordPress 的數字徽章。
	 * 與 Hub client 2.0.10（YSToolboxLabelPass）、YS CART 核心（YSAdminMenu）的工具箱改名同一條正規式；這裡只拿來判斷，不改名稱。
	 */
	private const TOOLBOX_BADGE_TAIL = '/^\s*(?:$|<span\s+class=(["\'])(?:[^"\']*\s)?(?:update-plugins|awaiting-mod)(?:\s[^"\']*)?\1)/';

	/**
	 * v1.11.5：在 admin_menu 最後（PHP_INT_MAX）整理「YS 工具箱」頂層的步驟。本外掛有設定時，在 9999 照這個順序各跑一次並拿掉，
	 * 之後才套用本外掛的設定（見 take_over_toolbox_late_steps()）：
	 * - Hub client 的共用整理（2.0.4 起）：名稱、圖示、位置 56，系統資訊與聯絡我們排最後（WordPress 上也一定是它先註冊）；
	 * - 舊副本的名稱類別：ys-cart-blocksy 1.2.5／1.2.6 內附的 2.0.8（改成「YS Plugin」）、2.0.9 開發期間的副本（改成「YS 外掛市集」）；
	 *   本外掛內附的（2.0.10 起）先載入時，這兩個類別是轉接，不會掛到這裡；
	 * - Hub client 2.0.10 的名稱校正（舊名稱改成「YS 工具箱」，自訂的名稱不動）：排在舊副本後面，舊副本寫的舊名稱由它改過來；
	 * - 3.0.1 之後的 YS CART 核心最後那次改名（規則與名稱校正相同；核心在 admin_menu 10 才掛，9990 已經先改過一次）。
	 *
	 * v1.14.0：Hub client 2.0.14 起另有一步不接手，照舊在最後跑：先載入的舊副本不看權限就寫「聯絡我們」，沒有權限的人由它拿掉
	 * （只動那一列，不改名稱與位置）。
	 */
	private const TOOLBOX_LATE_STEPS = [
		[ 'YangSheep\\PluginHubClient\\Admin\\YSToolboxMenuNormalizer', 'normalize' ],
		[ 'YangSheep\\PluginHubClient\\Admin\\YSToolboxBrandingCompatibility', 'normalize_label' ],
		[ 'YangSheep\\PluginHubClient\\Admin\\YSToolboxMenuLabel', 'apply' ],
		[ 'YangSheep\\PluginHubClient\\Admin\\YSToolboxLabelPass', 'apply' ],
		[ 'YangSheep\\Ecommerce\\Admin\\YSAdminMenu', 'rename_toolbox_menu' ],
	];

	/** v1.11.6：同一個請求的接手診斷只記一次。 */
	private static bool $toolbox_late_steps_checked = false;

	/**
	 * v1.7.1 起：不是電商網站時，「YS 工具箱」的商店圖示換成方塊圖示。
	 * v1.11.5：名稱不在這裡改了（以前只在不是電商網站時把「電商工具箱」改成「YS 工具箱」，而且只比開頭，「電商工具箱Pro」也會被改）。
	 * 現在每個網站的名稱都由 Hub client 2.0.10 的名稱校正與 YS CART 核心收斂成「YS 工具箱」，自訂的名稱不動。
	 * 這裡只在頂層還是共用的預設時（名稱是「YS 工具箱」、可以接數字徽章，圖示是商店圖示）換圖示；別的選單、改過名或換過圖示的都不動。
	 */
	public static function neutral_toolbox_icon(): void {
		global $menu;
		if ( ! is_array( $menu ) || self::is_commerce_site() ) {
			return;
		}
		foreach ( $menu as $key => $item ) {
			if ( ! is_array( $item ) || 'ys-toolbox' !== ( $item[2] ?? '' ) || self::TOOLBOX_SHARED_ICON !== ( $item[6] ?? '' ) ) {
				continue;
			}
			if ( self::is_unified_toolbox_label( $item[0] ?? null ) ) {
				$menu[ $key ][6] = self::TOOLBOX_NEUTRAL_ICON;
			}
		}
	}

	/**
	 * v1.11.5：名稱是不是統一名稱「YS 工具箱」（前面可有空白，後面只准接空白或數字徽章）。
	 *
	 * @param mixed $label 選單名稱。
	 */
	private static function is_unified_toolbox_label( $label ): bool {
		if ( ! is_string( $label ) ) {
			return false;
		}
		$trimmed = ltrim( $label );
		$name    = esc_html( self::TOOLBOX_NEUTRAL_LABEL );
		if ( 0 !== strpos( $trimmed, $name ) ) {
			return false;
		}
		$rest = (string) substr( $trimmed, strlen( $name ) );
		return '' === $rest || 1 === preg_match( self::TOOLBOX_BADGE_TAIL, $rest );
	}

	/** v1.7.1：有在賣東西的網站（YS CART、WooCommerce、FluentCart）。 */
	public static function is_commerce_site(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' ) || class_exists( 'WooCommerce', false ) || defined( 'FLUENTCART_VERSION' ) || defined( 'FLUENT_CART_VERSION' );
	}

	/** 目前請求是否為「已提升」頁（由 fix_promoted_highlight 判定後設定）。 */
	private static bool $current_is_promoted = false;

	/**
	 * v1.3.0：本次請求實際插入側欄的「複製到主選單」項目：選單代稱（$menu[2]）=> 來源資訊。
	 * v1.5.1：source＝原子選單在側欄上實際的 slug（網址帶 %xx 時跟存下的 slug 不同；判斷目前頁用它）。
	 *
	 * @var array<string, array{id:string,slug:string,source:string,parent:string,title:string,parent_title:string,parent_icon:string}>
	 */
	private static array $copy_entries = [];

	/** v1.3.0：本次請求改標在複製項上的選單代稱（只有原位置看不到時才有值）。 */
	private static string $current_copy_key = '';

	/** v1.5.0：站上有沒有 YS CART 的選單搬家清單（V3）。null＝還沒查；apply_config()、guard_hidden_pages() 開始時重查。 */
	private static ?bool $moves_site = null;

	/**
	 * v1.3.0：過濾前的頂層選單（複製項沿用原父選單圖示與位置、設定頁顯示原位置用）：
	 * 選單代稱 => [ $menu 鍵, 圖示, 名稱 ]。
	 *
	 * @var array<string, array{key:int|string,icon:string,title:string}>
	 */
	private static array $parent_meta = [];

	/**
	 * 已提升、但暫時還留在原父層的子選單列：[ 父層 slug, 子頁 slug ]。
	 *
	 * @var array<int, array{0:string,1:string}>
	 */
	private static array $promoted_rows = [];

	/**
	 * v1.5.1：這次請求移到主選單的頂層項實際用的連結：「存下的 slug \0 存下的上層」=> 連結（fix_promoted_highlight() 用）。
	 *
	 * @var array<string, string>
	 */
	private static array $promoted_links = [];

	/**
	 * 輸出「分組標籤」CSS（帶標題的分隔列）。
	 *
	 * 無條件輸出（不依賴原生選單樣式皮膚是否啟用），讓 .ys-am-section-label
	 * 呈現為不可點的灰色分組小標，而非可點的選單項。
	 */
	public static function output_section_label_css(): void {
		$s     = \YangSheep\AdminMenu\Theme\YSAdminThemeRenderer::get_section_label_style();
		$fs    = $s['font_size'];
		$fw    = $s['font_weight'];
		$pt    = $s['padding_top'];
		$pr    = $s['padding_right'];
		$pb    = $s['padding_bottom'];
		$pl    = $s['padding_left'];
		$mt    = $s['margin_top'];
		$mr    = $s['margin_right'];
		$mb    = $s['margin_bottom'];
		$ml    = $s['margin_left'];
		$color = $s['color'];
		$bg    = $s['bg'];

		// 文字色：有設定＝該色不透明；未設定＝繼承選單色並淡化。淡化只套在連結這一層，裡面的文字用
		// inherit 跟著走：兩層各套一次會變成原本的四分之一，在深色側欄上幾乎看不見。
		$color_rule = '' !== $color ? 'color:' . $color . ' !important;opacity:1 !important;' : 'opacity:.62 !important;';
		$bg_rule    = '' !== $bg ? 'background:' . $bg . ' !important;' : 'background:transparent !important;';
		// hover / focus / opensub 固定回非 hover 外觀（!important 蓋皮膚 runtime hover-bg）。
		$hover_bg  = '' !== $bg ? $bg : 'transparent';
		$hover_col = '' !== $color ? $color : 'inherit';

		echo '<style id="ys-am-section-label">'
			// v1.14.0：標籤不是選單項目，整列不回應滑鼠。只擋裡面的連結不夠：滑到列上時，各種皮膚的「滑過」規則仍會替列或名稱上底色。
			. '#adminmenu li.ys-am-section-label,#adminmenu .wp-submenu li.ys-am-subhead{pointer-events:none;}'
			. '#adminmenu li.ys-am-section-label>a.menu-top{'
			. 'pointer-events:none;cursor:default;margin:' . $mt . 'px ' . $mr . 'px ' . $mb . 'px ' . $ml . 'px !important;min-height:0 !important;height:auto !important;align-items:flex-start;'
			. 'padding:' . $pt . 'px ' . $pr . 'px ' . $pb . 'px ' . $pl . 'px !important;'
			. 'font-size:' . $fs . 'px !important;font-weight:' . $fw . ' !important;letter-spacing:.06em;text-transform:uppercase;'
			. $color_rule . $bg_rule . 'box-shadow:none !important;}'
			. '#adminmenu li.ys-am-section-label>a.menu-top .wp-menu-name{color:inherit !important;background:transparent !important;opacity:1 !important;'
			. 'font-size:inherit !important;font-weight:inherit !important;line-height:1.4 !important;}'
			. '#adminmenu li.ys-am-section-label>a.menu-top:hover,'
			. '#adminmenu li.ys-am-section-label>a.menu-top:focus,'
			. '#adminmenu li.ys-am-section-label.opensub>a.menu-top,'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label>a.menu-top:hover,'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label>a.menu-top:focus{'
			. 'background:' . $hover_bg . ' !important;color:' . $hover_col . ' !important;box-shadow:none !important;}'
			. '#adminmenu li.ys-am-section-label .wp-menu-image,#adminmenu li.ys-am-section-label .wp-menu-arrow{display:none;}'
			. '#adminmenu li.ys-am-section-label .wp-menu-name{padding-left:0;}'
			// 側欄收成圖示列時（手動收合，或 783–960px 被 WordPress 自動收合）標籤沒有文字可顯示，整列收掉。
			. '@media screen and (min-width:783px){.folded #adminmenu li.ys-am-section-label{display:none;}}'
			. '@media screen and (min-width:783px) and (max-width:960px){.auto-fold #adminmenu li.ys-am-section-label{display:none;}}'
			// v1.7.0：子選單分組標題（不可點的小標，字色淡化、字級縮小；收合側欄的浮出子選單照樣顯示）。
			. '#adminmenu .wp-submenu li.ys-am-subhead>a{pointer-events:none;cursor:default;font-size:11px !important;font-weight:600;'
			. 'letter-spacing:.06em;text-transform:uppercase;opacity:.62;padding-top:8px !important;box-shadow:none !important;background:transparent !important;}'
			. '#adminmenu .wp-submenu li.ys-am-subhead:first-child>a{padding-top:4px !important;}'
			. self::section_label_yield_css()
			. '</style>';
	}

	/**
	 * v1.12.0：站上有 YS CART 時，分組標籤與子選單標題的外觀讓位給 YS CART 的「原生選單樣式」。
	 *
	 * 只在 YS CART 的選單樣式套用的頁面（body.ys-theme-active）生效：字色、字級、行高、字重與左右內距改讀 YS CART 印的變數，
	 * 跟 YS CART 選單畫布的分組標題同一組，左側選單與 YS CART 頁面裡的選單長得一樣。上面本外掛自己的規則照印，
	 * YS CART 的選單樣式沒套用的頁面照本外掛的設定。結構規則（不可點、藏圖示與箭頭、名稱左內距 0、圖示列收掉）不在這裡、不變。
	 * 選擇器多一個 body class，權重比本外掛自己的規則高；滑過、聚焦、浮出開著的那條跟本外掛的同權重，靠較晚印勝出。
	 *
	 * v1.14.0：YS CART 的選單樣式讓主選單的項目上下相貼，選到的與滑過的會黏成一塊，所以補上間距。
	 * YS CART 有印 --ys-theme-menu-item-spacing 時照它的值；選擇器與屬性跟它的規則相同，兩邊都有寫也不會加倍。
	 */
	private static function section_label_yield_css(): string {
		if ( ! \YangSheep\AdminMenu\Theme\YSAdminThemeRenderer::yields_to_ys_cart() ) {
			return '';
		}

		return 'body.ys-theme-active #adminmenu li.menu-top{margin-bottom:var(--ys-theme-menu-item-spacing,2px);}'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label>a.menu-top{'
			. 'margin:.75em 0 .25em !important;padding:0 var(--ys-theme-menu-item-x) !important;'
			. 'color:var(--ys-theme-submenu-text) !important;opacity:1 !important;background:transparent !important;'
			. 'font-size:var(--ys-theme-submenu-font-size) !important;font-weight:700 !important;}'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label>a.menu-top .wp-menu-name{line-height:var(--ys-theme-submenu-line-height) !important;}'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label>a.menu-top:hover,'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label>a.menu-top:focus,'
			. 'body.ys-theme-active #adminmenu li.ys-am-section-label.opensub>a.menu-top{'
			. 'background:transparent !important;color:var(--ys-theme-submenu-text) !important;}'
			. 'body.ys-theme-active #adminmenu .wp-submenu li.ys-am-subhead>a{'
			. 'color:var(--ys-theme-submenu-text) !important;opacity:1 !important;'
			. 'font-size:var(--ys-theme-submenu-font-size) !important;font-weight:700 !important;'
			. 'line-height:var(--ys-theme-submenu-line-height) !important;}';
	}

	/**
	 * 取得設定（保證為 array）
	 *
	 * v1.11.0：對外介面（供 YS CART 呼叫），簽章與語意不改。讀 ys_admin_menu_config（陣列照原樣；舊站存成 JSON 字串的
	 * 解開；其他回空陣列）。新寫的外掛請用 YangSheep\AdminMenu\Api\YSAdminMenuApi。
	 * v1.15.0：給的是網站現在真正照的那一份。從 Admin Menu Editor 搬過來、它還沒停用時，是搬之前的（YSSettingsInUse）；
	 * 要存著的那一份（設定頁、匯出、存檔）用 YSSettingsInUse::stored_config()。
	 *
	 * @return array<string, mixed>
	 */
	public static function get_config(): array {
		$before = class_exists( 'WPMenuEditor', false ) ? YSSettingsInUse::before() : null;
		return self::decode_config( null === $before ? get_option( self::OPTION_KEY, [] ) : ( $before[ self::OPTION_KEY ] ?? [] ) ) ?? [];
	}

	/**
	 * v1.12.0：設定 option 的值解成陣列。get_config()、YSMenuConfigBridge、YSMenuConfigMerger（合併與還原）都用這一套：
	 *   - 陣列照用；字串是舊站存的 JSON，解開；空字串（只有空白也算）是沒有設定（空陣列）。
	 *   - 解不出陣列的（壞掉的 JSON、數字、false 等其他型別）回 null：執行時當成沒有規則；合併與還原不寫（回 failed、invalid），
	 *     不會把它當成空的設定蓋掉。
	 *
	 * @param mixed $value get_option() 讀到的值，或資料庫原值 maybe_unserialize() 之後的值。
	 * @return array<string,mixed>|null
	 */
	public static function decode_config( $value ): ?array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( '' === trim( $value ) ) {
			return [];
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/** v1.15.0：問的是目前這個人，就用目前的帳號物件（試算時可能是站上沒有的人）。 */
	private static function person( int $user_id ) {
		return $user_id > 0 && get_current_user_id() === $user_id ? wp_get_current_user() : get_userdata( $user_id );
	}

	/** v1.15.0：同上，問的是不是超級管理員。試算時同一個人只問一次。 */
	private static function person_is_admin( int $user_id ): bool {
		if ( get_current_user_id() !== $user_id ) {
			return is_super_admin( $user_id );
		}
		return self::preview_table( 'admin', [ $user_id ], static fn(): bool => is_super_admin() );
	}

	/** v1.15.0：見 $preview_tables。 @param array<int|string,mixed> $from 結果的依據，不同就重算。 @return mixed */
	private static function preview_table( string $name, array $from, callable $make ) {
		if ( null === self::$preview_tables ) {
			return $make();
		}
		$known                         = self::$preview_tables[ $name ] ?? null;
		self::$preview_tables[ $name ] = [ $from, null !== $known && $known[0] === $from ? $known[1] : $make() ];
		return self::$preview_tables[ $name ][1];
	}

	/** v1.15.0：rule_rows()；試算時只給代稱是 $slug 的列（呼叫的地方本來就只看這幾列）。 @param array<string,mixed> $config @return array<int|string,mixed> */
	private static function rule_rows_of( string $slug, array $config, string $tab ): array {
		if ( null === self::$preview_tables ) {
			return self::rule_rows( $config, $tab );
		}
		$make = static function () use ( $config, $tab ): array {
			$out = [];
			foreach ( self::rule_rows( $config, $tab ) as $row ) {
				if ( is_array( $row ) ) {
					$out[ self::normalize_admin_slug( (string) ( $row['slug'] ?? '' ) ) ][] = $row;
				}
			}
			return $out;
		};
		return self::preview_table( 'rows_' . $tab, $config, $make )[ $slug ] ?? [];
	}

	/**
	 * v1.15.0：用一份還沒存的設定、替某個帳號做一件事（搬家前的試算）。不寫資料庫，也不登入成那個帳號。
	 * 選單、全部的過濾器、目前帳號、本類別的靜態屬性，做完全部還原；$work 丟例外也會。
	 *
	 * @param array<string,mixed> $config 當成 ys_admin_menu_config。
	 * @param array<string,mixed> $access 當成 ys_admin_menu_access；空陣列＝沒存過。
	 * @param \WP_User            $user   可以是站上沒有的帳號（編號自己取，不可以是 0）。
	 * @return mixed $work 的結果。
	 */
	public static function with_preview( array $config, array $access, \WP_User $user, callable $work ) {
		global $wp_filter;
		$globals = [];
		foreach ( self::PREVIEW_GLOBALS as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$globals[ $name ] = $GLOBALS[ $name ];
			}
		}
		$filters = $wp_filter;
		$statics = ( new \ReflectionClass( self::class ) )->getStaticProperties();
		$on_site = false !== get_userdata( $user->ID );
		$option  = \YangSheep\AdminMenu\Access\YSAccess::OPTION;
		try {
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 在複本上做，finally 放回原本那一份。
			foreach ( $filters as $tag => $hook ) {
				$wp_filter[ $tag ] = is_object( $hook ) ? clone $hook : $hook;
			}
			add_filter( 'pre_option_' . self::OPTION_KEY, static fn() => $config, PHP_INT_MAX );
			add_filter( 'pre_option_' . $option, static fn() => $access, PHP_INT_MAX );
			// YSAccess::get() 先看自動載入的清單裡有沒有這個選項，才決定要不要讀。
			add_filter(
				'alloptions',
				static function ( $all ) use ( $access, $option ) {
					if ( is_array( $all ) && array_key_exists( $option, $all ) !== ( [] !== $access ) ) {
						unset( $all[ $option ] );
						$all += [] === $access ? [] : [ $option => $access ];
					}
					return $all;
				},
				PHP_INT_MAX
			);
			// 用編號問這個帳號的能力（user_can( 編號, … )）時也照 $user 的；站上沒有的帳號，WordPress 會當成 0 號來問。
			add_filter(
				'user_has_cap',
				static fn( $caps, $needs, $args ) => (int) ( $args[1] ?? -1 ) === ( $on_site ? $user->ID : 0 ) || (int) ( $args[1] ?? -1 ) === $user->ID ? $user->allcaps : $caps,
				PHP_INT_MIN,
				3
			);
			$GLOBALS['current_user'] = $user;
			self::$preview_tables    = [];
			return YSSettingsInUse::plain( $work );
		} finally {
			$wp_filter = $filters;
			foreach ( $statics as $name => $value ) {
				self::$$name = $value;
			}
			foreach ( self::PREVIEW_GLOBALS as $name ) {
				if ( array_key_exists( $name, $globals ) ) {
					$GLOBALS[ $name ] = $globals[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			// phpcs:enable
		}
	}

	/**
	 * 套用 config 到全域 $menu / $submenu
	 */
	public static function apply_config(): void {
		global $menu;

		// v1.12.4：unlisted_top_positions 這次沒有重排就是 null（reorder_and_insert_separators() 才記）。
		self::$moves_site             = null;
		self::$unlisted_top_positions = null;
		self::$saved_top_slugs        = null;
		self::$anchored_tops          = [];
		self::$suggested_rows         = null;
		self::$suggested_names        = [];
		self::$original_names         = [];
		$config                       = self::get_config();
		$suggested                    = YSSuggestedOrder::applies( $config ); // v1.14.0：沒存過順序的站可以用內建的建議排序。
		self::$look                   = $suggested ? YSSuggestedOrder::set() : YSSuggestedOrder::fixed_set( $config );
		if ( empty( $config ) && ! $suggested ) {
			return;
		}

		$user            = wp_get_current_user();
		$current_user_id = (int) $user->ID;

		if ( ! $user || ! $user->exists() ) {
			return;
		}

		// v1.11.0：「選單與權限」頁記下套用規則之前登記過的選單（「不在側欄上的頁面規則」分辨沒有這個選單、還是你的側欄看不到）。
		self::remember_registered_menus();
		// v1.12.0：設定裡有勾「底下的子選單也照這個設定」的上層時，記下這次請求「子頁 → 上層」的登記結構（本外掛的規則還沒動選單）。
		self::remember_page_parents( $config );

		// v1.5.1：「YS 工具箱」的共用整理（Hub client 2.0.4 起）先在這裡跑，本外掛的設定在它之後生效。
		// v1.11.5：名稱校正（Hub client 2.0.10、舊副本、YS CART 核心最後那次）也一起在這裡跑。
		self::take_over_toolbox_late_steps();
		self::remember_original_names(); // v1.14.0：改名之前的名稱，設定頁用。

		// ─────────────────────────────────────────────
		// 1. 隱藏 YS CART 給特定使用者（v2.37.1 legacy hide_for_user_ids
		//    + v2.39.0 user_overrides.items[].hide_ys_cart）
		//     super-admin 不被影響
		// ─────────────────────────────────────────────
		$user_roles = array_map( 'sanitize_key', (array) $user->roles );

		// ─────────────────────────────────────────────
		// 1.4 v1.2.0：套用「全部選單」tab 的自訂顯示名稱
		//     在 promote 之前執行 → 提升後的頂層項自動帶自訂名。
		// ─────────────────────────────────────────────
		$ys_cart_items = (array) ( $config['ys_cart']['items'] ?? [] );
		if ( ! empty( $ys_cart_items ) ) {
			self::apply_ys_cart_title_overrides( $ys_cart_items );
		}

		// ─────────────────────────────────────────────
		// 1.5 v1.1.0：子選單提升至頂層（promote_to_top）
		//     放在所有過濾/排序之前，讓 roles / hide / 僅限本人 /
		//     頂層排序等既有機制對提升後的頂層項一體適用。
		// ─────────────────────────────────────────────
		if ( ! empty( $ys_cart_items ) ) {
			self::promote_submenus_to_top( $ys_cart_items );
		}

		// 1.55 v1.7.0：自訂連結（custom_items）。在所有過濾之前加進側欄，角色、隱藏、僅限本人、access 跟一般頂層項一樣套用。
		self::insert_custom_items( $config );

		// 1.6 v1.3.0：記下各頂層選單的圖示與名稱。複製項預設沿用原父選單的圖示；原父選單對這個帳號
		//     隱藏時，過濾之後就查不到了，所以在過濾之前先記。
		self::remember_parent_menus( $config );

		// 1.7 v1.12.6：拿掉這個帳號看不到的選單之前先留一份，排順序時要用它們的位置（put_back_hidden_tops()）。
		$registered = is_array( $menu ) ? $menu : [];

		// ─────────────────────────────────────────────
		// 2. WP 原生選單 — role-based 過濾
		// ─────────────────────────────────────────────
		$wp_native_items = (array) ( $config['wp_native']['items'] ?? [] );
		if ( ! empty( $wp_native_items ) ) {
			// v1.5.1：外部網址複製項自己的那一列只管複製項（rule_rows()），不套到同網址的其他頂層選單。
			self::filter_menu_by_roles( self::rule_rows( $config, 'wp_native' ), $user_roles, $current_user_id );
		}

		// ─────────────────────────────────────────────
		// 3. WP 原生選單 — user override（白名單模式：指定 user 只看到允許的 slug）
		//    v2.39.0：優先讀新 user_overrides.items[]，回退 v2.37.1 wp_native.user_overrides
		// ─────────────────────────────────────────────
		$visible_slugs = self::resolve_visible_slugs_for_user( $config, $current_user_id );
		if ( null !== $visible_slugs && ! self::person_is_admin( $current_user_id ) ) {
			self::apply_user_override_whitelist( self::with_moved_links( $visible_slugs, $config ) );
		}

		// ─────────────────────────────────────────────
		// 4. v2.39.0：套用 hide flag — 從 sidebar 移除（含 sub-page）
		//     super-admin 不受影響
		// ─────────────────────────────────────────────
		if ( ! self::person_is_admin( $current_user_id ) ) {
			self::apply_hide_flags( $config );
			self::filter_menus_by_current_access( $config, $current_user_id );
		}

		// 5.「僅限本人」：不分 super-admin，綁定特定帳號的選單只有該帳號的 sidebar 看得到
		self::apply_self_only_filter( $config, $current_user_id );

		// 5.2 v1.7.0：逐項目權限（列上的 access）。每個帳號都套；管理員只在列上選了「也套用到管理員」或帳號被指定時才會被擋。
		self::apply_access_rules( $config, $current_user_id, $user_roles );

		// 5.25 v1.13.0：WordPress 換過代稱的頂層選單，原本那個選單設的規則照樣管它。
		self::apply_rules_to_replaced_tops( $config, $current_user_id, $user_roles );

		// 5.3 v1.7.0：新出現的頂層選單只給能使用本外掛的帳號看（defaults.new_items_visibility＝managers_only；預設關）。
		self::hide_new_top_items( $config );

		// 5.5 v1.3.0：子選單「複製到主選單」（top_copies）。放在所有過濾之後：原子選單對這個帳號
		//     還在（沒被隱藏、角色、僅限本人、白名單拿掉），複製項才會出現；複製項自己的
		//     隱藏／角色／僅限本人在插入時另外判斷。
		self::insert_top_level_copies( $config, $current_user_id, $user_roles );

		// ─────────────────────────────────────────────
		// 5. 重新排序頂層 + 注入分隔列
		//    v1.3.0：還沒排過序的複製項跟著原父選單（with_copy_placeholders）。
		//    v1.3.2：「全部選單」分頁指定了位置（after＝接在哪個頂層項後面）的複製項與已移到主選單
		//            的項目不照 order 排，排完再放到指定位置（place_anchored_top_items）。設定裡沒有
		//            其他頂層列時不照 order 重排（沒用過「主選單（頂層）」分頁的站維持 WordPress 原本順序）。
		//    v1.12.6：每個帳號的先後都跟設定頁一樣：這個帳號看不到的選單先放回去佔位置，排完再拿掉；WordPress 換過代稱的選單照原本那個
		//            選單的位置（rows_for_swapped_tops()）；指定接在後面的選單不在時，照它存下的位置（rows_with_anchors()）。
		//    v1.14.0：用建議排序時，只有這裡的列換成建議的那一份，再給選單建議的名稱（店家取過名稱的照店家的）。前面的隱藏、角色、
		//            誰看得到、新出現的選單，後面的圖示、開新分頁，都照真正存下的設定。
		// ─────────────────────────────────────────────
		self::put_back_hidden_tops( $registered );
		$tops = '' === self::$look ? [] : self::registered_tops( $ys_cart_items );
		if ( $suggested ) {
			self::$suggested_rows = YSSuggestedOrder::rows( $wp_native_items, $tops );
		}
		self::apply_suggested_names( $tops, $config );
		$placed_rows = self::rows_with_anchors( self::rows_for_swapped_tops( self::$suggested_rows ?? $wp_native_items, $ys_cart_items ), $config );
		[ $ordered_items, $anchored_items ] = self::split_anchored_rows( $placed_rows );
		$ordered_items = self::name_unplaced_tops( $ordered_items );
		if ( self::has_top_level_rows( $ordered_items ) ) {
			self::reorder_and_insert_separators( self::with_copy_placeholders( $ordered_items, $anchored_items, $ys_cart_items ) );
		}
		self::place_anchored_top_items( $anchored_items );
		self::take_out_hidden_tops();
		self::drop_lines(); // 先拿一次：WordPress 收尾時兩條線相連會拿掉後面那條，那一條可能是店家自己放的。

		// ─────────────────────────────────────────────
		// 6. 重新排序子選單（sub-page）— 依「全部選單（含子選單）」tab
		//    儲存的 ys_cart.items[] 中 level=sub 項目的 order。
		//    與頂層排序獨立，即使未使用頂層 tab 也會生效。
		// ─────────────────────────────────────────────
		if ( ! empty( $ys_cart_items ) ) {
			self::reorder_submenus( $ys_cart_items );
			// v1.7.0：子選單分組標題（全部選單分頁「新增子選單標題」的列）。
			self::insert_submenu_headings( $ys_cart_items );
		}

		// 6.5 v1.7.0：任何頂層列換圖示、開新分頁、頁面標題跟著改名；換到別的上層顯示的選單（輸出側欄前才搬）。
		self::apply_top_level_icons( $config );
		self::mark_new_tab_items( $config );
		self::apply_page_titles( $config );
		self::collect_display_moves( $ys_cart_items );

		// ─────────────────────────────────────────────
		// 7. v1.5.1：外部網址的子選單存了「移到主選單」、因為是外部網址而留在原位：「主選單」分頁替移上去的那一項
		//    存的角色、隱藏、僅限本人照樣套用（1.5.0 移上去時由那一列決定誰看得到；只會更嚴）。放在最後、只從 $submenu
		//    拿掉這幾列：複製項、排序、指定位置都跟 1.5.0 一樣（1.5.0 的複製項在原子選單移走之前就插入了）。
		// ─────────────────────────────────────────────
		self::apply_kept_promote_rows( $config, $current_user_id, $user_roles );
	}

	/**
	 * v1.11.0：這次請求在本外掛套用規則之前登記過的選單（鍵 => true）。只在「選單與權限」頁（?page=ys-admin-menu）記（v1.12.0 起列舉 REST
	 * 要求時也記，snapshot_wanted()），其他請求不多花時間；YSPermissionController::unlisted_rows() 用它分辨「不在側欄上的頁面規則」是沒有這個選單、
	 * 還是你的側欄看不到。
	 *
	 * @var array<string,bool>
	 */
	private static array $registered_keys = [];

	/**
	 * v1.11.0：registered_keys 的 slug（鍵）。不是「選單與權限」頁（或要求記選單的列舉 REST）、或還沒跑到 apply_config() 時是空陣列。
	 *
	 * @return array<int,string>
	 */
	public static function registered_menu_keys(): array {
		return array_map( 'strval', array_keys( self::$registered_keys ) );
	}

	/** v1.12.0：registered_keys 裡的頂層（鍵 => true）。分辨子選單的上層是不是登記過的頂層選單（menu_snapshot()）。 */
	private static array $registered_top_keys = [];

	/**
	 * v1.12.0：admin_menu 跑完時（本外掛 9999 套完規則、其他外掛晚段的登記之後；remember_menu_snapshot()）側欄上還在的選單。
	 * taken＝這次請求記過；tops：鍵 => [ slug, title, cap ]；subs：鍵 => [ [ slug, title, cap, parent ], … ]（同一個 slug 可能掛在好幾個上層，
	 * parent 是 $submenu 的鍵原字串，上層不是頂層選單的也記）。不含本外掛加的項目（分組標籤、分隔線、複製項、自訂連結、已移到主選單的頂層、
	 * 子選單標題）。
	 *
	 * @var array{taken:bool,tops:array<string,array{slug:string,title:string,cap:string}>,subs:array<string,array<int,array{slug:string,title:string,cap:string,parent:string}>>}
	 */
	private static array $menu_snapshot = [ 'taken' => false, 'tops' => [], 'subs' => [] ];

	/** v1.12.0：列舉 REST 要記快照（want_menu_snapshot()；那個請求不是「選單與權限」頁）。 */
	private static bool $snapshot_forced = false;

	/**
	 * v1.12.0：列舉 REST（YSPermissionController::enumerate_menus()）在觸發 admin_menu 之前叫：這次請求也記選單（registered_keys 與快照）。
	 */
	public static function want_menu_snapshot(): void {
		self::$snapshot_forced = true;
	}

	/**
	 * v1.12.0：這次請求要不要記選單：「選單與權限」頁（?page=ys-admin-menu），或列舉 REST 要了（want_menu_snapshot()）。
	 * 其他請求不記，不多花時間。
	 */
	private static function snapshot_wanted(): bool {
		if ( self::$snapshot_forced ) {
			return true;
		}
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定要不要記，不寫資料。
		return 'ys-admin-menu' === $page;
	}

	/**
	 * v1.12.0：admin_menu 的最後（PHP_INT_MAX）記下側欄上還在的選單（menu_snapshot()）。外掛在這之後、畫面輸出前才從側欄拿掉的頁
	 * （例如在 admin_head 才 remove_submenu_page() 的子選單），設定頁的表格讀不到，「不在側欄上的頁面規則」那一區靠這份列出來、分辨原因。
	 * 不要記的請求清空（同一個請求只會有一份）。
	 */
	public static function remember_menu_snapshot(): void {
		global $menu, $submenu;
		if ( ! self::snapshot_wanted() ) {
			self::$menu_snapshot = [ 'taken' => false, 'tops' => [], 'subs' => [] ];
			return;
		}
		$plain = static function ( $title ): string {
			return trim( (string) preg_replace( '/\s+/u', ' ', self::plain_title( $title ) ) );
		};
		$tops = [];
		foreach ( is_array( $menu ) ? $menu : [] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug    = (string) ( $item[2] ?? '' );
			$classes = (string) ( $item[4] ?? '' );
			if ( '' === $slug || 0 === strpos( $slug, 'separator' ) || 0 === strpos( $slug, 'ys-ec-sep-' )
				|| 1 === preg_match( '/(?:^|\s)(?:wp-menu-separator|ys-am-section-label|ys-am-copy|ys-am-custom|ys-am-promoted)(?:\s|$)/', $classes ) ) {
				continue;
			}
			$key = self::slug_key( $slug );
			if ( '' !== $key && ! isset( $tops[ $key ] ) ) {
				$tops[ $key ] = [ 'slug' => $slug, 'title' => $plain( $item[0] ?? '' ), 'cap' => (string) ( $item[1] ?? '' ) ];
			}
		}
		$subs = [];
		foreach ( is_array( $submenu ) ? $submenu : [] as $parent => $rows ) {
			foreach ( is_array( $rows ) ? $rows : [] as $sub ) {
				if ( ! is_array( $sub ) ) {
					continue;
				}
				$slug = (string) ( $sub[2] ?? '' );
				if ( '' === $slug || 0 === strpos( $slug, 'ys-am-subhead-' ) || false !== strpos( (string) ( $sub[4] ?? '' ), 'ys-am-subhead' ) ) {
					continue;
				}
				$key = self::slug_key( $slug );
				if ( '' !== $key ) {
					$subs[ $key ][] = [ 'slug' => $slug, 'title' => $plain( $sub[0] ?? '' ), 'cap' => (string) ( $sub[1] ?? '' ), 'parent' => (string) $parent ];
				}
			}
		}
		self::$menu_snapshot = [ 'taken' => true, 'tops' => $tops, 'subs' => $subs ];
	}

	/**
	 * v1.12.0：這次請求的選單快照（remember_menu_snapshot()），加上本外掛套用規則之前登記過的頂層（registered_tops：鍵 => true）。
	 * 沒記過時 taken 是 false、其他是空陣列。
	 *
	 * @return array{taken:bool,tops:array<string,array<string,string>>,subs:array<string,array<int,array<string,string>>>,registered_tops:array<string,bool>}
	 */
	public static function menu_snapshot(): array {
		return self::$menu_snapshot + [ 'registered_tops' => self::$registered_top_keys ];
	}

	private static function remember_registered_menus(): void {
		global $menu, $submenu;
		// v1.12.0：列舉 REST 要求時也記（snapshot_wanted()）；「選單與權限」頁照舊。
		if ( ! self::snapshot_wanted() ) {
			return;
		}
		self::$registered_keys     = [];
		self::$registered_top_keys = [];
		foreach ( is_array( $menu ) ? $menu : [] as $item ) {
			if ( is_array( $item ) && '' !== (string) ( $item[2] ?? '' ) ) {
				self::$registered_keys[ self::slug_key( (string) $item[2] ) ]     = true;
				self::$registered_top_keys[ self::slug_key( (string) $item[2] ) ] = true;
			}
		}
		foreach ( is_array( $submenu ) ? $submenu : [] as $rows ) {
			foreach ( is_array( $rows ) ? $rows : [] as $sub ) {
				if ( is_array( $sub ) && '' !== (string) ( $sub[2] ?? '' ) ) {
					self::$registered_keys[ self::slug_key( (string) $sub[2] ) ] = true;
				}
			}
		}
	}

	/**
	 * v1.5.1：內附的 YS Plugin Hub Client 2.0.4 起有 YSToolboxMenuNormalizer：在 admin_menu 的最後（PHP_INT_MAX）
	 * 把工具箱頂層改回固定的名稱、圖示與位置 56，系統資訊、聯絡我們補回並排在最後。那一步跑在本外掛
	 * （9999）之後，會蓋掉本外掛對工具箱的改名、排序、隱藏、角色、僅限本人與白名單。
	 *
	 * 本外掛有設定、要套用到側欄時：先在這裡跑一次（名稱、圖示、位置先照 Hub client 的共用規則，之後再照本外掛的設定），
	 * 再拿掉它最後那一步。沒有本外掛的設定時不在這裡跑（apply_config() 不會呼叫）。
	 *
	 * v1.11.5：同一個 priority 的名稱校正也一起接手（TOOLBOX_LATE_STEPS：Hub client 2.0.10 的名稱校正、舊副本的名稱類別、
	 * YS CART 核心最後那次改名），照 WordPress 執行的先後在這裡各跑一次再拿掉。名稱先收斂成「YS 工具箱」，之後才套用本外掛的設定，
	 * 這些步驟在 9999 之後不再改工具箱頂層的名稱：在本外掛「主選單」或「全部選單」分頁取的名稱（就算剛好是「電商工具箱」這種舊名稱）照設定顯示，
	 * 不會被這些步驟改回來。v1.11.6 也從實際 callback 辨識改過類別名的已知方法；找不到預期步驟時在 WP_DEBUG 下記錄。
	 * 只接手 PHP_INT_MAX；9999 與 PHP_INT_MAX 之間的第三方步驟維持原順序，不額外攔截或改名。
	 * 不是電商網站時換方塊圖示也在這裡先做，本外掛設定的圖示照樣蓋過去；最後一個 priority 那次就不再跑。
	 */
	private static function take_over_toolbox_late_steps(): void {
		global $wp_filter;
		$steps  = [];
		$issues = [];
		foreach ( self::TOOLBOX_LATE_STEPS as $rank => $callback ) {
			if ( class_exists( $callback[0], false ) && is_callable( $callback ) ) {
				$steps[ strtolower( implode( '::', $callback ) ) ] = [ $rank, $callback ];
			}
		}
		$hook = $wp_filter['admin_menu'] ?? null;
		if ( $hook instanceof \WP_Hook ) {
			foreach ( $hook->callbacks as $priority => $entries ) {
				if ( $priority <= 9999 ) {
					continue;
				}
				foreach ( $entries as $entry ) {
					$callback = $entry['function'];
					$parts    = is_string( $callback ) ? explode( '::', $callback ) : $callback;
					if ( ! is_array( $parts ) || 2 !== count( $parts ) || ! is_string( $parts[1] ) ) {
						continue;
					}
					$class = is_object( $parts[0] ) ? get_class( $parts[0] ) : $parts[0];
					if ( ! is_string( $class ) || ! class_exists( $class, false ) || ! is_callable( $callback ) ) {
						continue;
					}
					$rank = self::toolbox_late_step_rank( $class, $parts[1] );
					if ( null === $rank ) {
						continue;
					}
					if ( $priority !== PHP_INT_MAX || $rank < 0 ) {
						$issues[] = $class . '::' . $parts[1] . ' at ' . $priority;
						continue;
					}
					$key = is_object( $parts[0] ) ? spl_object_hash( $parts[0] ) . '::' . strtolower( $parts[1] ) : strtolower( $class . '::' . $parts[1] );
					$steps[ $key ] = [ $rank, $callback ];
				}
			}
		}
		// 已知類別維持原順序；改名類別依同一職責插入，同職責保留 WordPress 註冊順序。
		uasort( $steps, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$taken = [];
		foreach ( $steps as [ $rank, $callback ] ) {
			// 只接手掛在 PHP_INT_MAX 的那一個（核心同一個 callback 另外掛在 9990，已經跑過了，不動）。
			if ( remove_action( 'admin_menu', $callback, PHP_INT_MAX ) ) {
				call_user_func( $callback );
				$taken[ $rank ] = true;
			}
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! self::$toolbox_late_steps_checked ) {
			foreach ( [ 0 => 'Hub normalizer', 3 => 'Hub label pass' ] as $rank => $name ) {
				if ( empty( $taken[ $rank ] ) ) {
					$issues[] = $name . ' missing at PHP_INT_MAX';
				}
			}
			if ( defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( YS_ECOMMERCE_VERSION, '3.0.2', '>=' ) && empty( $taken[4] ) ) {
				$issues[] = 'YS CART rename missing at PHP_INT_MAX';
			}
			if ( [] !== $issues ) {
				\YangSheep\AdminMenu\YSErrorLog::write( '[YS Admin Menu] Toolbox late-step takeover: ' . implode( '; ', $issues ) );
			}
		}
		self::$toolbox_late_steps_checked = true;
		self::neutral_toolbox_icon();
		if ( self::$toolbox_icon_hooked ) {
			remove_action( 'admin_menu', [ self::class, 'neutral_toolbox_icon' ], PHP_INT_MAX );
			self::$toolbox_icon_hooked = false;
		}
	}

	/**
	 * v1.11.6：固定名單以外，只辨識 Hub／核心命名空間內帶工具箱 slug 常數的類別與已知方法。
	 * 核心的 rename_toolbox_menu 方法本身已限定工具箱；未知方法回傳 -1，只供診斷，不執行。
	 * 其他命名空間的同名 apply／normalize 不接手，避免提早執行第三方的一般選單工作。
	 */
	private static function toolbox_late_step_rank( string $class, string $method ): ?int {
		$class  = ltrim( $class, '\\' );
		$method = strtolower( $method );
		foreach ( self::TOOLBOX_LATE_STEPS as $rank => $known ) {
			if ( 0 === strcasecmp( $class, $known[0] ) && $method === $known[1] ) {
				return $rank;
			}
		}
		$hub  = 0 === stripos( $class, 'YangSheep\\PluginHubClient\\Admin\\' );
		$core = 0 === stripos( $class, 'YangSheep\\Ecommerce\\Admin\\' );
		if ( ! $hub && ! $core ) {
			return null;
		}
		$core_rename = $core && 'rename_toolbox_menu' === $method;
		if ( ! $core_rename && ! in_array( 'ys-toolbox', ( new \ReflectionClass( $class ) )->getConstants(), true ) ) {
			return null;
		}
		if ( ! method_exists( $class, $method ) || ( new \ReflectionMethod( $class, $method ) )->getNumberOfRequiredParameters() > 0 ) {
			return -1;
		}
		if ( $core_rename ) {
			return 4;
		}
		return [ 'normalize' => 0, 'normalize_label' => 1, 'apply' => 3 ][ $method ] ?? -1;
	}

	/**
	 * 改顯示名稱時留住原標題的數字泡泡：名稱換成設定值（純文字），原標題裡 WordPress 的數字泡泡照原順序接在後面（前面一個空白）。
	 *
	 * 新名稱先拆掉標籤、再做 HTML 跳脫，所以設定值帶 HTML 也只會變成純文字。
	 * 泡泡只認 WordPress 選單那一層：class 含 update-plugins、awaiting-mod 或 menu-counter（v1.14.0）的 span（可單引號或雙引號、可帶 count-N 等其他 class），
	 * 內層最多再一層 span（外掛更新數、留言待審、訂單數都是這個寫法）。不是數字泡泡的 span、拆不出來的寫法（巢狀更深）不帶，
	 * 只剩新名稱。同一個請求再套一次結果相同（泡泡從目前標題取，只會有原本那幾顆）。
	 *
	 * @param string $title    目前的選單標題（可能帶泡泡）。
	 * @param string $override 設定的顯示名稱。
	 */
	private static function title_with_badges( string $title, string $override ): string {
		$name = esc_html( wp_strip_all_tags( $override ) );
		if ( ! preg_match_all( self::TITLE_SPAN, $title, $spans, PREG_SET_ORDER ) ) {
			return $name;
		}
		foreach ( $spans as $span ) {
			if ( self::is_badge( $span ) ) {
				$name .= ' ' . $span[0];
			}
		}
		return $name;
	}

	/** 選單標題裡的 span，內層最多再一層。第一組是它的屬性。 */
	private const TITLE_SPAN = '#<span\b([^>]*)>(?:[^<]++|<span\b[^>]*>[^<]*</span>)*+</span>#i';

	/**
	 * 這個 span 是不是數字泡泡。menu-counter 有的外掛拿來寫字（例如「全新」），裡面有數字才算。
	 *
	 * @param array<int,string> $span TITLE_SPAN 的比對結果：整個 span、它的屬性。
	 */
	private static function is_badge( array $span ): bool {
		return 1 === preg_match( '/\bclass\s*=\s*(["\'])(?:[^"\']*\s)?(update-plugins|awaiting-mod|menu-counter)(?:\s[^"\']*)?\1/i', $span[1], $m )
			&& ( 'menu-counter' !== strtolower( $m[2] ) || 1 === preg_match( '/\d/', wp_strip_all_tags( $span[0] ) ) );
	}

	/**
	 * 選單名稱的純文字：先拿掉 WordPress 的數字泡泡，再拆標籤。不然設定頁上的「留言」會寫成「留言 00 則待審閱留言」。
	 *
	 * @since 1.13.0
	 * @param mixed $title 選單標題（可能帶 HTML）。
	 */
	public static function plain_title( $title ): string {
		$title = (string) $title;
		$plain = preg_replace_callback( self::TITLE_SPAN, static fn( array $span ): string => self::is_badge( $span ) ? '' : $span[0], $title );
		return trim( wp_strip_all_tags( $plain ?? $title ) );
	}

	/**
	 * v1.2.0：套用「全部選單（含子選單）」tab 的自訂顯示名稱（title_override）。
	 *
	 * 頂層項改 $menu[i][0]；子項改 $submenu[parent][i][0]。在 promote 與
	 * wp_native 重排之前執行：提升後的頂層項會帶著自訂名，而若「主選單（頂層）」
	 * tab 對同一頂層 slug 另設了 title_override，稍後 reorder_and_insert_separators
	 * 會以該值覆蓋（頂層 tab 為頂層命名的權威）。
	 *
	 * @param array<int, array<string, mixed>> $ys_cart_items ys_cart.items[]
	 */
	private static function apply_ys_cart_title_overrides( array $ys_cart_items ): void {
		global $menu, $submenu;
		$now = self::looks_for_swapped_tops( $ys_cart_items );

		foreach ( $ys_cart_items as $item ) {
			if ( ! is_array( $item ) || empty( $item['title_override'] ) ) {
				continue;
			}
			$slug = (string) ( $item['slug'] ?? '' );
			$name = wp_strip_all_tags( (string) $item['title_override'] );
			if ( '' === $slug || '' === $name ) {
				continue;
			}

			// v1.5.1：有原字串完全相同的列就用它（跟 1.5.0 一樣），沒有才比鍵（matching_rows()：網址帶 %xx 的子選單、「自訂」）。
			if ( 'sub' === (string) ( $item['level'] ?? 'top' ) ) {
				$parent = self::submenu_parent( (string) ( $item['parent_slug'] ?? '' ) );
				if ( null === $parent || empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
					continue;
				}
				$hit = self::matching_rows( $submenu[ $parent ], $slug );
				if ( [] !== $hit ) {
					$submenu[ $parent ][ $hit[0] ][0] = self::title_with_badges( (string) ( $submenu[ $parent ][ $hit[0] ][0] ?? '' ), (string) $item['title_override'] );
				}
			} elseif ( is_array( $menu ) ) {
				$hit = self::matching_rows( $menu, $now[ $slug ] ?? $slug );
				if ( [] !== $hit ) {
					$menu[ $hit[0] ][0] = self::title_with_badges( (string) ( $menu[ $hit[0] ][0] ?? '' ), (string) $item['title_override'] );
				}
			}
		}
	}

	/**
	 * v1.1.0：把勾選「升頂層」的子選單提升為頂層選單。
	 *
	 * 策略（參考 Admin Menu Editor 的 original-parent URL 作法）：搬移的只是
	 * 「顯示位置」——從 $submenu[parent] 移除該列、在 $menu 尾端插入一筆頂層項，
	 * 但頂層項的連結一律以「原生註冊時的父層」組合（promoted_menu_url）。
	 * WordPress 的 page hook 名稱依請求 URL 的父層檔案推導，保持原生組合即代表
	 * callback、capability、載入流程全部照舊命中，頁面不會因搬移而失效。
	 *
	 * 提升後的頂層項會出現在「主選單（頂層）」設定清單中（enumeration 讀 live
	 * $menu），可如一般頂層項排序、套色、限制角色。
	 *
	 * @param array<int, array<string, mixed>> $ys_cart_items ys_cart.items[]
	 */
	private static function promote_submenus_to_top( array $ys_cart_items ): void {
		global $menu, $submenu;
		self::$promoted_links = [];
		if ( ! is_array( $menu ) ) {
			return;
		}
		$user_id    = get_current_user_id();
		$user_roles = self::user_roles_of( $user_id );

		$promoted = []; // v1.5.1：已經移上去的列（上層 + 實際 slug）。用鍵對到的列只移一次。
		foreach ( $ys_cart_items as $item ) {
			if ( ! is_array( $item ) || empty( $item['promote_to_top'] ) ) {
				continue;
			}
			if ( 'sub' !== (string) ( $item['level'] ?? 'top' ) ) {
				continue;
			}
			$slug          = (string) ( $item['slug'] ?? '' );
			$stored_parent = (string) ( $item['parent_slug'] ?? '' );
			$parent        = self::submenu_parent( $stored_parent );
			if ( '' === $slug || null === $parent || empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
				continue;
			}
			// v1.5.1：外部網址的子選單一律不移（連結會組成 admin.php?page=https://…，打不開；1.1.0 起）。
			// 以前存下的設定也一樣，子選單留在原位；要放上主選單請用「複製到主選單」。
			if ( self::is_external_url( $slug ) ) {
				continue;
			}

			// 從原父層子選單取出該列（v1.5.1：原字串對不到時比鍵，matching_rows()）。
			$hit = self::matching_rows( $submenu[ $parent ], $slug );
			if ( [] === $hit ) {
				continue;
			}
			$row = $submenu[ $parent ][ $hit[0] ];
			$raw = (string) $row[2];
			if ( $raw !== $slug && isset( $promoted[ $parent . "\0" . $raw ] ) ) {
				continue; // 同一列存了兩份字串不同的設定（例如「自訂」從不同網址存過）：只移一次。
			}
			$replaced = $parent !== $stored_parent && self::replaced_parent( $stored_parent ) === $parent;
			// v1.13.0：上層被 WordPress 換過代稱時，不移：這一頁就是換成的那一項（已經在主選單上）；或子選單這一列自己擋這個帳號
			// （留在原位，跟 1.12.6 以前一樣由後面的規則拿掉）。
			if ( $replaced && ( $raw === $parent || self::promote_row_denies( $item, $user_id, $user_roles, self::person_is_admin( $user_id ) ) ) ) {
				continue;
			}
			$promoted[ $parent . "\0" . $raw ] = true;
			// 這一列先留在原父層：WordPress 要靠它找回這個頁面註冊時的父層（權限檢查與 page hook
			// 都從父層推導）。父層是外掛頂層（admin.php?page=…）時，提早拿掉會讓該頁對所有人 403。
			// 輸出側欄前才由 prepare_menu_for_render() 拿掉，畫面上仍然只出現在頂層。
			self::$promoted_rows[] = [ $parent, $raw ];

			// 頂層 icon：沿用原父層選單的 icon，找不到用預設。
			$icon = 'dashicons-admin-generic';
			foreach ( $menu as $m ) {
				if ( is_array( $m ) && (string) ( $m[2] ?? '' ) === $parent && ! empty( $m[6] ) ) {
					$icon = (string) $m[6];
					break;
				}
			}

			$title   = (string) ( $row[0] ?? $slug );
			$id_base = sanitize_html_class( str_replace( [ '.php', '?', '=', '&' ], '-', $slug ) );
			// v1.5.1：連結用側欄上那一列實際的 slug 與上層（存下的字串少了 %xx，組出來的網址打不開）。
			// WordPress 換過代稱的上層用原本的：網址跟其他帳號一樣，才對得到「主選單（頂層）」分頁存的那一列。
			$link = self::promoted_menu_url( $raw, $replaced ? $stored_parent : $parent );
			self::$promoted_links[ $slug . "\0" . $stored_parent ] = $link;

			// 先加在最後面；之後 reorder_and_insert_separators 可依「主選單（頂層）」tab 設定的 order 重排此項。
			self::append_menu_entry( [
				$title,
				(string) ( $row[1] ?? 'read' ),
				$link,
				(string) ( $row[3] ?? $title ),
				'menu-top ys-am-promoted menu-top-' . $id_base,
				'ys-am-promoted-' . $id_base,
				$icon,
			] );
		}
	}

	/**
	 * v1.1.0：組合「已提升子選單」作為頂層項時使用的連結。
	 *
	 * - slug 含 .php（wp-admin 檔案或含 query 的 .php）→ 直接使用 slug 本身。
	 * - hook 型 slug（外掛頁）→ 以「原生父層」組 URL：父層是 .php 檔用
	 *   `{parent}?page={slug}`，否則退回 `admin.php?page={slug}`。
	 *   page hook 依此父層推導，維持原生組合＝callback 照舊命中。
	 */
	public static function promoted_menu_url( string $slug, string $parent ): string {
		if ( false !== strpos( $slug, '.php' ) ) {
			return $slug;
		}
		$base = ( false !== strpos( $parent, '.php' ) ) ? $parent : 'admin.php';
		return $base . ( ( false === strpos( $base, '?' ) ) ? '?' : '&' ) . 'page=' . $slug;
	}

	/**
	 * v1.5.1：選單代稱是不是外部網址（https:// 這類「名稱://」開頭，跟 copy_menu_key() 同一個判斷）。
	 * 外部網址的子選單不移到主選單（promote_submenus_to_top()），設定頁也不提供「移到主選單」。
	 */
	public static function is_external_url( string $slug ): bool {
		return 1 === preg_match( '#^[a-z][a-z0-9+.\-]*://#i', trim( wp_specialchars_decode( $slug ) ) );
	}

	/**
	 * v1.1.0：造訪已提升頁面時，讓側欄高亮落在提升後的頂層項。
	 *
	 * WordPress 以 $parent_file 與 $menu[2] 比對決定哪個頂層項高亮；已提升頁的
	 * 請求父層仍是原生父層（original-parent URL 策略），WP 會誤高亮原父層選單。
	 * 此 filter 偵測目前請求對應某個 promoted slug 時，回傳提升項的選單 URL。
	 * v1.13.0：網址對不到時，看 WordPress 把哪一個子選單標成目前所在（is_marked_submenu()）：分類頁以前一直亮原本的上層。
	 *
	 * @param string $parent_file WP 推導的父層檔案。
	 */
	public static function fix_promoted_highlight( $parent_file ) {
		$config = self::get_config();
		$moved  = [];
		foreach ( (array) ( $config['ys_cart']['items'] ?? [] ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['promote_to_top'] ) && 'sub' === (string) ( $item['level'] ?? 'top' ) && '' !== (string) ( $item['slug'] ?? '' ) ) {
				$moved[] = $item;
			}
		}
		$current = [] === $moved ? '' : self::current_admin_request_slug();
		$here    = array_filter( $moved, static fn( array $item ): bool => '' !== $current && self::slug_key( (string) $item['slug'] ) === $current )
			?: array_filter( $moved, static fn( array $item ): bool => self::is_marked_submenu( (string) $item['slug'] ) );
		if ( [] === $here ) {
			return $parent_file;
		}

		global $submenu_file;
		$submenu_file = null; // 提升項無子選單，不高亮任何子項。

		self::$current_is_promoted = true;

		$item   = reset( $here );
		$slug   = (string) $item['slug'];
		$parent = (string) ( $item['parent_slug'] ?? '' );
		return self::$promoted_links[ $slug . "\0" . $parent ] ?? self::promoted_menu_url( $slug, $parent );
	}

	/**
	 * 輸出側欄前的最後整理（掛在 parent_file filter，wp-admin/menu-header.php 一開始就會跑）。
	 *
	 * 這個時間點 WordPress 已經做完權限檢查、也算好 page hook，可以安全地：
	 *   1. 把已提升的子選單列從原父層拿掉（頂層已有對應項）。
	 *   2. v1.7.0：拿掉只藏選單、留到這時才拿掉的目前這一頁（detach_deferred_rows()）。
	 *   3. 拿掉底下沒有任何選單的分組標籤（這個身分看不到該組的選單時）。
	 *
	 * @param string $parent_file WP 推導的父層檔案（原樣回傳）。
	 */
	public static function prepare_menu_for_render( $parent_file ) {
		self::detach_promoted_rows();
		self::detach_deferred_rows();
		self::perform_display_moves();
		self::prune_empty_submenu_headings(); // v1.14.0：排在分組標籤前面：只剩標題的上層會一起拿掉，它的分組標籤可能跟著空了。
		self::prune_empty_section_labels();
		return $parent_file;
	}

	private static function detach_promoted_rows(): void {
		global $submenu;
		if ( empty( self::$promoted_rows ) || ! is_array( $submenu ) ) {
			return;
		}

		foreach ( self::$promoted_rows as [ $parent, $slug ] ) {
			if ( empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
				continue;
			}
			foreach ( $submenu[ $parent ] as $idx => $sub ) {
				if ( is_array( $sub ) && (string) ( $sub[2] ?? '' ) === $slug ) {
					unset( $submenu[ $parent ][ $idx ] );
					break;
				}
			}
			self::settle_parent( $parent );
		}
		self::$promoted_rows = [];
	}

	/**
	 * v1.13.0：輸出側欄前從上層 $parent 拿掉幾列之後的整理。空了、或只剩上層自己那一列時不再展開成子選單（與 WordPress 自己的處理一致）。
	 *
	 * 這個帳號沒有上層本身的權限時，WordPress 靠子選單才印得出上層的連結；子選單沒了，側欄會多一塊空白：
	 *   - 空了：連上層一起拿掉（WordPress 收尾時也是這樣）。
	 *   - 只剩上層自己那一列（WordPress 換過代稱的上層，那一頁他進得去）：留著那一列。
	 */
	private static function settle_parent( string $parent ): void {
		global $menu, $submenu, $_wp_menu_nopriv;
		$rows = array_values( (array) ( $submenu[ $parent ] ?? [] ) );
		$shut = ! empty( $_wp_menu_nopriv[ $parent ] ); // WordPress 收尾時記的：這個帳號沒有上層本身的權限。
		if ( [] !== $rows && ( $shut || count( $rows ) > 1 || (string) ( $rows[0][2] ?? '' ) !== $parent ) ) {
			$submenu[ $parent ] = $rows; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			return;
		}
		unset( $submenu[ $parent ] );
		foreach ( $shut && is_array( $menu ) ? $menu : [] as $key => $item ) {
			if ( is_array( $item ) && (string) ( $item[2] ?? '' ) === $parent ) {
				unset( $menu[ $key ] );
			}
		}
	}

	/**
	 * 輸出前最後整理分組標籤與分隔線：底下沒有選單的標籤不出現。
	 *
	 * v1.14.0：標籤正下方不留 WordPress 與其他外掛的分隔線（看起來像標題底下沒有東西）；正在用建議排序、或順序是從它存下來的，
	 * 一條都不留（drop_lines()）。店家自己放的分隔列照店家的。
	 */
	private static function prune_empty_section_labels(): void {
		global $menu;
		if ( ! is_array( $menu ) ) {
			return;
		}

		self::drop_lines();
		$pending = null; // 後面還沒出現任何選單項的標籤。
		$under   = [];   // 它正下方的分隔線；標籤留下來時才拿掉。
		foreach ( $menu as $key => $item ) {
			$classes = is_array( $item ) ? (string) ( $item[4] ?? '' ) : '';
			if ( false !== strpos( $classes, 'ys-am-section-label' ) ) {
				if ( null !== $pending ) {
					unset( $menu[ $pending ] );
				}
				$pending = $key;
				$under   = [];
			} elseif ( false === strpos( $classes, 'wp-menu-separator' ) ) {
				$menu    = null === $pending ? $menu : array_diff_key( $menu, $under ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
				$pending = null;
			} elseif ( null !== $pending && self::is_line( $item ) ) {
				$under[ $key ] = true;
			}
		}
		if ( null !== $pending ) {
			unset( $menu[ $pending ] );
		}
	}

	/** v1.14.0：左側選單照建議排序的樣子時（$look），拿掉 WordPress 與其他外掛的分隔線：已經有分組標題了。 */
	private static function drop_lines(): void {
		global $menu;
		if ( '' !== self::$look && is_array( $menu ) ) {
			$menu = array_filter( $menu, static fn( $item ): bool => ! self::is_line( $item ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
		}
	}

	/**
	 * WordPress 與其他外掛的分隔線；店家在設定裡放的（ys-ec-sep-）不算。
	 *
	 * @param mixed $item $menu 的一項。
	 */
	private static function is_line( $item ): bool {
		return is_array( $item ) && str_contains( (string) ( $item[4] ?? '' ), 'wp-menu-separator' ) && ! str_starts_with( (string) ( $item[2] ?? '' ), 'ys-ec-sep-' );
	}

	/**
	 * 分組標籤是 WordPress 以連結輸出的頂層項，但它不是可以點的東西：拿掉 href 與鍵盤焦點，
	 * 避免用 Tab 走到它、按 Enter 之後跳到不存在的網址。
	 */
	public static function print_section_label_fix(): void {
		echo '<script id="ys-am-section-label-fix">'
			. 'document.querySelectorAll("#adminmenu li.ys-am-section-label > a, #adminmenu li.ys-am-subhead > a").forEach(function(a){'
			. 'a.removeAttribute("href");a.removeAttribute("aria-haspopup");a.setAttribute("tabindex","-1");});'
			. '</script>';
	}

	/**
	 * v1.1.1：造訪提升頁時，收斂原父層殘留的 current／展開 class。
	 *
	 * WP core menu-header 對頂層項有一條 `$self == $item[2]` 判定（請求檔名直接
	 * 比對），不經過 parent_file filter——hook 型提升頁（原生 URL 為
	 * parent.php?page=slug）會因此讓原父層同時帶 wp-has-current-submenu／
	 * wp-menu-open。此處於 footer（priority 5，早於 footer scripts）移除殘留，
	 * 高亮唯一落在提升項；亦避免 accordion 依 current-submenu 誤展開原父層。
	 */
	public static function print_promoted_highlight_fix(): void {
		if ( ! self::$current_is_promoted ) {
			return;
		}
		echo '<script id="ys-am-promoted-highlight-fix">'
			. 'document.querySelectorAll("#adminmenu li.wp-has-current-submenu:not(.ys-am-promoted)")'
			. '.forEach(function(li){li.classList.remove("wp-has-current-submenu","wp-menu-open");'
			. 'li.classList.add("wp-not-current-submenu");});'
			. '</script>';
	}

	// ─────────────────────────────────────────────
	// v1.3.0：子選單「複製到主選單」（top_copies）
	//
	// 設定：
	//   - top_copies.items[] = { slug, parent_slug }：要複製的子選單（原子選單保留在原位）。
	//   - 複製項在主選單的排序、改名、圖示、顏色、角色、隱藏、僅限本人，存在「主選單（頂層）」分頁
	//     （wp_native.items[]），slug 是 copy_menu_key() 算出的選單代稱，跟一般頂層項同一套欄位。
	// ─────────────────────────────────────────────

	/**
	 * v1.3.0：「複製到主選單」頂層項的選單代稱（$menu[2]，也就是側欄連結）。
	 *
	 * 與「移到主選單」一樣以原生父層組合連結（promoted_menu_url，AME original-parent URL 策略），
	 * 前面再加 "./"：
	 *   - 瀏覽器把 ./options-writing.php 解析成與原子選單完全相同的網址，伺服器收到的請求一樣，
	 *     page hook、權限檢查、載入流程照舊命中。
	 *   - 字串和原子選單、父選單都不一樣。WordPress 用 $menu[2] 比對目前頁（$self、$parent_file）、
	 *     也用它當 $submenu 的索引；若和原子選單同字串，會把複製項也標成目前頁，複製「設定 → 一般」
	 *     （options-general.php 與父選單同名）時還會把整組設定子選單掛到複製項底下。
	 *   - 字串只由來源決定：同一個子選單只會有一個複製項（同 Admin Menu Editor「頂層連結不得重複」
	 *     的規則），主選單分頁的設定、匯出匯入都以它為鍵，換網域也不變。
	 * 外部網址（含 ://）原樣使用；結果含引號、角括號、空白或反斜線時不建立複製項（避免破壞側欄 HTML）。
	 */
	public static function copy_menu_key( string $slug, string $parent ): string {
		$slug   = trim( wp_specialchars_decode( $slug ) );
		$parent = trim( wp_specialchars_decode( $parent ) );
		if ( '' === $slug || '' === $parent ) {
			return '';
		}

		if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $slug ) ) {
			$url = $slug;
		} else {
			$url  = self::promoted_menu_url( $slug, $parent );
			$file = explode( '?', $slug, 2 )[0];
			// 舊式外掛頁的代稱是外掛目錄裡的檔案（例：my-plugin/page.php），WordPress 以 ?page= 開啟它。
			if ( $url === $slug && false !== strpos( $file, '/' )
				&& defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
				$base = ( false !== strpos( $parent, '.php' ) && false === strpos( $parent, '/' ) ) ? $parent : 'admin.php';
				$url  = $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . 'page=' . $slug;
			}
			$url = './' . $url;
		}

		return preg_match( '/[\'"<>\s\\\\]/', $url ) ? '' : $url;
	}

	/**
	 * v1.3.0：這次請求插入側欄的複製項（設定頁標示「複製」、排序與 badge 用）。
	 *
	 * @return array<string, array{id:string,slug:string,source:string,parent:string,title:string,parent_title:string,parent_icon:string}>
	 */
	public static function copy_entries(): array {
		return self::$copy_entries;
	}

	/**
	 * v1.3.0：複製項的圖示只接受 WordPress 側欄認得的格式。
	 *
	 * dashicons-*、none／div（不顯示圖示）、data:image/svg+xml;base64、http(s) 圖片網址；其餘回空字串（沿用原父選單圖示）。
	 */
	public static function sanitize_menu_icon( string $icon ): string {
		$icon = trim( $icon );
		if ( '' === $icon ) {
			return '';
		}
		if ( preg_match( '/^dashicons-[a-z0-9-]+$/', $icon ) || 'none' === $icon || 'div' === $icon ) {
			return $icon;
		}
		if ( preg_match( '#^data:image/svg\+xml;base64,[A-Za-z0-9+/=]+$#', $icon ) ) {
			return strlen( $icon ) <= 20000 ? $icon : '';
		}
		if ( preg_match( '#^https?://#i', $icon ) && function_exists( 'esc_url_raw' ) ) {
			return (string) esc_url_raw( $icon, [ 'http', 'https' ] );
		}
		return '';
	}

	/**
	 * v1.3.0：把「複製到主選單」的子選單插入為頂層項（原子選單保留在原位）。
	 *
	 * 顯示規則：
	 *   - 原子選單這時還在 $submenu 裡（沒被本外掛的隱藏、角色、僅限本人、白名單規則拿掉）才插入；
	 *     複製項沿用原子選單的 capability，WordPress 稍後照同一個權限拿掉沒權限的人看到的複製項。
	 *   - 複製項自己的規則（主選單分頁以 copy_menu_key 為 slug 的那一列）：僅限本人對所有人生效；
	 *     隱藏、角色對 super admin 以外生效——與其他選單一致。它們只管複製項，不會擋原頁面。
	 *   - 位置：插在原父選單正下方；主選單分頁排過序之後依設定（見 with_copy_placeholders）。
	 *   - 圖示：主選單分頁設定的圖示，沒設定沿用原父選單的圖示。
	 */
	private static function insert_top_level_copies( array $config, int $user_id, array $user_roles ): void {
		global $menu, $_wp_real_parent_file;

		self::$copy_entries     = [];
		self::$current_copy_key = '';

		$copies = $config['top_copies']['items'] ?? [];
		if ( empty( $copies ) || ! is_array( $copies ) || ! is_array( $menu ) ) {
			return;
		}

		// v1.5.1：複製項自己的設定列以鍵索引（「自訂」這類 return 每頁不同的複製項，兩個分頁存下的字串不一樣）。
		$native_rows = [];
		foreach ( (array) ( $config['wp_native']['items'] ?? [] ) as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) ) {
				$native_rows[ self::slug_key( (string) $row['slug'] ) ] = $row;
			}
		}

		$is_super   = self::person_is_admin( $user_id );
		$last_after = []; // 父選單鍵 => 最後一個插在它後面的鍵（同一個父選單的多個複製項依設定順序排）。

		foreach ( $copies as $copy ) {
			if ( ! is_array( $copy ) ) {
				continue;
			}
			$slug   = (string) ( $copy['slug'] ?? '' );
			$parent = (string) ( $copy['parent_slug'] ?? '' );
			$key    = self::copy_menu_key( $slug, $parent );
			if ( '' === $key ) {
				continue;
			}

			$source = self::find_copy_source( $parent, $slug );
			if ( null === $source ) {
				continue; // 原子選單不在（外掛停用，或這個帳號看不到、進不去）。
			}
			[ $row, $real_parent ] = $source;
			if ( self::is_deferred( $real_parent, (string) ( $row[2] ?? '' ) ) ) {
				continue; // v1.7.0：原子選單對這個帳號只藏選單（輸出前才拿掉），複製項跟著不出現。
			}

			// v1.5.1：原子選單或它的上層是用鍵對到的（網址帶 %xx），連結改用側欄上實際的 slug 與上層組（存下的字串少了 %xx）。
			// 上層照原字串找得到（或是 WordPress 換過代稱的 $_wp_real_parent_file）時照 1.5.0 用存下的上層。
			$source_slug = (string) ( $row[2] ?? '' );
			$link_parent = ( $real_parent === $parent || ( is_array( $_wp_real_parent_file ?? null ) && ( $_wp_real_parent_file[ $parent ] ?? null ) === $real_parent ) )
				? $parent
				: $real_parent;
			if ( wp_specialchars_decode( $source_slug ) !== wp_specialchars_decode( $slug ) || $link_parent !== $parent ) {
				$key = self::copy_menu_key( $source_slug, $link_parent );
			}
			if ( '' === $key || isset( self::$copy_entries[ $key ] ) ) {
				continue;
			}

			$own     = $native_rows[ self::slug_key( $key ) ] ?? [];
			$own_uid = (int) ( $own['self_only_uid'] ?? 0 );
			if ( $own_uid > 0 && $own_uid !== $user_id ) {
				continue;
			}
			// v1.7.0：複製項自己的 access（管理員只在「也套用到管理員」或帳號被指定時擋）。v1.12.0：access_also 每一條也要過。
			if ( self::row_denies_link( $own, $user_id, $user_roles ) ) {
				continue;
			}
			if ( ! $is_super ) {
				if ( ! empty( $own['hide'] ) ) {
					continue;
				}
				$allowed = array_values( array_filter( array_map( 'sanitize_key', (array) ( $own['roles'] ?? [] ) ) ) );
				if ( ! empty( $allowed ) && empty( array_intersect( $user_roles, $allowed ) ) ) {
					continue;
				}
			}

			$parent_entry = self::find_menu_entry( $real_parent );
			$parent_meta  = self::$parent_meta[ $real_parent ] ?? ( self::$parent_meta[ $parent ] ?? [ 'icon' => '', 'title' => $parent ] );
			$parent_icon  = '' !== $parent_meta['icon'] ? $parent_meta['icon'] : 'dashicons-admin-generic';
			$icon         = self::sanitize_menu_icon( (string) ( $own['icon'] ?? '' ) );
			$title        = (string) ( $row[0] ?? $slug );
			$id_base      = substr( md5( $parent . '|' . $slug ), 0, 10 );
			// v1.3.2：改名在插入時就套用（指定了位置的複製項不經過依 order 的重排，那裡才套改名）。
			$name = isset( $own['title_override'] ) ? trim( wp_strip_all_tags( (string) $own['title_override'] ) ) : '';

			$entry = [
				'' !== $name ? self::title_with_badges( $title, (string) $own['title_override'] ) : $title,
				(string) ( $row[1] ?? 'read' ),
				$key,
				(string) ( $row[3] ?? self::plain_title( $title ) ),
				'menu-top ys-am-copy menu-top-ys-am-copy-' . $id_base,
				'ys-am-copy-' . $id_base,
				'' !== $icon ? $icon : $parent_icon,
			];

			// 原父選單對這個帳號隱藏時，仍用它原本的鍵排位置（WordPress 之後依鍵排序）。
			$base = null !== $parent_entry ? $parent_entry[0] : ( $parent_meta['key'] ?? null );
			if ( null !== $base ) {
				$last_after[ (string) $base ] = self::insert_menu_entry_after(
					$last_after[ (string) $base ] ?? ( null !== $parent_entry ? $base : null ),
					$base,
					$entry
				);
			} else {
				self::insert_menu_entry_after( null, null, $entry );
			}

			self::$copy_entries[ $key ] = [
				'id'           => 'ys-am-copy-' . $id_base,
				'slug'         => $slug,
				'source'       => $source_slug,
				'parent'       => $parent,
				'title'        => self::plain_title( $title ),
				'parent_title' => $parent_meta['title'],
				'parent_icon'  => $parent_icon,
			];
		}
	}

	/**
	 * v1.3.0：記下各頂層選單的圖示與名稱（只在設定裡有複製項時才做）。
	 */
	private static function remember_parent_menus( array $config ): void {
		global $menu;

		self::$parent_meta = [];
		if ( empty( $config['top_copies']['items'] ) || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $k => $m ) {
			if ( is_array( $m ) && ! empty( $m[2] ) ) {
				$title = self::plain_title( $m[0] ?? '' );
				self::$parent_meta[ (string) $m[2] ] = [
					'key'   => $k,
					'icon'  => (string) ( $m[6] ?? '' ),
					'title' => '' !== $title ? $title : (string) $m[2],
				];
			}
		}
	}

	/**
	 * v1.3.0：在 $submenu 裡找複製來源的那一列。
	 *
	 * 父選單被 WordPress 換過代稱（這個帳號進不了父選單本身時，$_wp_real_parent_file）也找得到。
	 * 代稱比對前先還原 &amp;（自訂文章類型的分類子選單以 &amp; 註冊，設定頁存的是 &）。
	 *
	 * @return array{0:array<int,mixed>,1:string}|null [ 子選單列, 實際父選單代稱 ]
	 */
	private static function find_copy_source( string $parent, string $slug ): ?array {
		global $submenu, $_wp_real_parent_file;
		if ( ! is_array( $submenu ) ) {
			return null;
		}

		$want    = wp_specialchars_decode( $slug );
		$parents = [ $parent ];
		if ( is_array( $_wp_real_parent_file ?? null ) && isset( $_wp_real_parent_file[ $parent ] ) ) {
			$parents[] = (string) $_wp_real_parent_file[ $parent ];
		}
		// v1.5.1：上層照原字串找不到時比鍵（submenu_parent()）。
		$found = [];
		foreach ( array_unique( $parents ) as $p ) {
			$actual = self::submenu_parent( (string) $p );
			if ( null !== $actual ) {
				$found[] = $actual;
			}
		}
		$found = array_values( array_unique( $found ) );

		foreach ( $found as $p ) {
			if ( empty( $submenu[ $p ] ) || ! is_array( $submenu[ $p ] ) ) {
				continue;
			}
			foreach ( $submenu[ $p ] as $sub ) {
				if ( is_array( $sub ) && wp_specialchars_decode( (string) ( $sub[2] ?? '' ) ) === $want ) {
					return [ $sub, (string) $p ];
				}
			}
		}

		// v1.5.1：原字串都對不到，才找存檔時會被改掉、鍵又相同的子選單（網址帶 %xx）。
		$key = self::slug_key( $want );
		if ( '' === $key ) {
			return null;
		}
		foreach ( $found as $p ) {
			if ( empty( $submenu[ $p ] ) || ! is_array( $submenu[ $p ] ) ) {
				continue;
			}
			foreach ( $submenu[ $p ] as $sub ) {
				if ( ! is_array( $sub ) ) {
					continue;
				}
				$raw = wp_specialchars_decode( (string) ( $sub[2] ?? '' ) );
				if ( self::slug_is_altered( $raw ) && self::slug_key( $raw ) === $key ) {
					return [ $sub, (string) $p ];
				}
			}
		}
		return null;
	}

	/**
	 * v1.3.0：找頂層選單項。
	 *
	 * @return array{0:int|string,1:array<int,mixed>}|null [ $menu 鍵, 選單項 ]
	 */
	private static function find_menu_entry( string $slug ): ?array {
		global $menu;
		foreach ( (array) $menu as $k => $m ) {
			if ( is_array( $m ) && (string) ( $m[2] ?? '' ) === $slug ) {
				return [ $k, $m ];
			}
		}
		return null;
	}

	/**
	 * v1.3.0：把一個頂層項插在指定鍵之後（陣列順序與鍵的排序都緊接在後）；沒有基準鍵就接在最後。
	 *
	 * WordPress 在 admin_menu 之後以 strnatcasecmp 依鍵排序 $menu，所以新鍵是「父選單鍵.0001」
	 * 這類字串（排在父選單之後、下一個整數之前；同一個父選單的第二個是 .0002）；陣列裡也緊接在後，
	 * 給之後依陣列順序重排的程式（reorder_and_insert_separators）用。父選單這次不在 $menu 裡時
	 * （對這個帳號隱藏），只用它原本的鍵產生新鍵、接在陣列最後。
	 *
	 * @param int|string|null   $after_key 要接在哪個鍵之後（同一個父選單的上一個複製項，或父選單本身）。
	 * @param int|string|null   $base_key  新鍵以哪個鍵為基準（父選單的鍵）。
	 * @param array<int, mixed> $entry     頂層選單項。
	 * @return int|string 新項目的鍵。
	 */
	private static function insert_menu_entry_after( $after_key, $base_key, array $entry ) {
		global $menu;

		if ( null === $base_key ) {
			return self::append_menu_entry( $entry );
		}

		$n = 1;
		do {
			$new_key = (string) $base_key . '.' . str_pad( (string) $n, 4, '0', STR_PAD_LEFT );
			++$n;
		} while ( array_key_exists( $new_key, $menu ) );

		if ( null === $after_key || ! array_key_exists( $after_key, $menu ) ) {
			$menu[ $new_key ] = $entry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			return $new_key;
		}

		$rebuilt = [];
		foreach ( $menu as $k => $m ) {
			$rebuilt[ $k ] = $m;
			if ( (string) $k === (string) $after_key ) {
				$rebuilt[ $new_key ] = $entry;
			}
		}
		$menu = $rebuilt; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。

		return $new_key;
	}

	/**
	 * v1.3.0：主選單分頁還沒排過序的複製項，排序時跟在原父選單之後（同一個 order，穩定排序保留先後）。
	 *
	 * 原父選單也沒排過序時不必處理：兩者都接在已排序項目之後，複製項本來就緊接在父選單後面。
	 *
	 * v1.3.2：指定了位置（after）的複製項與已移到主選單項目不參與依 order 的排序，這裡同樣先讓它們
	 * 跟在原父選單之後；之後 place_anchored_top_items 會放到指定位置（錨點這次沒有登記時見 rows_with_anchors()）。
	 *
	 * v1.14.0：緊接在原父選單那一列後面，不放在陣列最後：好幾個選單同一個 order 時（YSTopOrder 存下還沒有位置的選單），中間才不會隔著別的選單。
	 *
	 * @param array<int, array<string, mixed>> $wp_native_items 依 order 排的 wp_native.items[]（不含指定位置的列）。
	 * @param array<int, array<string, mixed>> $anchored        指定了位置的 wp_native.items[] 列。
	 * @param array<int, array<string, mixed>> $ys_cart_items   ys_cart.items[]（找已移到主選單項目的原父選單）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function with_copy_placeholders( array $wp_native_items, array $anchored = [], array $ys_cart_items = [] ): array {
		$parents = []; // 頂層代稱 => 原父選單
		foreach ( self::$copy_entries as $key => $info ) {
			$parents[ $key ] = $info['parent'];
		}
		if ( ! empty( $anchored ) ) {
			$anchored_ids = []; // v1.5.1：以鍵比（「自訂」移到主選單後，兩個分頁存下的代稱字串不同）。
			foreach ( $anchored as $row ) {
				$anchored_ids[ self::slug_key( wp_specialchars_decode( (string) $row['slug'] ) ) ] = true;
			}
			foreach ( $ys_cart_items as $item ) {
				if ( ! is_array( $item ) || empty( $item['promote_to_top'] ) || 'sub' !== (string) ( $item['level'] ?? '' ) ) {
					continue;
				}
				$parent = (string) ( $item['parent_slug'] ?? '' );
				$key    = self::promoted_menu_url( (string) ( $item['slug'] ?? '' ), $parent );
				if ( isset( $anchored_ids[ self::slug_key( wp_specialchars_decode( $key ) ) ] ) ) {
					$parents[ $key ] = $parent;
				}
			}
		}
		if ( empty( $parents ) ) {
			return $wp_native_items;
		}

		// v1.5.1：以鍵比（複製項的代稱是側欄上實際的連結，網址帶 %xx 時跟存下的字串不同）。
		$order_by_slug = [];
		$at_by_slug    = [];
		foreach ( $wp_native_items as $at => $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && isset( $row['slug'] ) ) {
				$order_by_slug[ self::slug_key( (string) $row['slug'] ) ] = (int) ( $row['order'] ?? 0 );
				$at_by_slug[ self::slug_key( (string) $row['slug'] ) ]    = $at;
			}
		}

		$behind = []; // 原父選單在第幾列 => 跟著它的列
		foreach ( $parents as $key => $parent ) {
			$key = (string) $key;
			if ( isset( $order_by_slug[ self::slug_key( $key ) ] ) || ! isset( $order_by_slug[ self::slug_key( (string) $parent ) ] ) ) {
				continue;
			}
			$behind[ $at_by_slug[ self::slug_key( (string) $parent ) ] ][] = [
				'slug'    => $key,
				'order'   => $order_by_slug[ self::slug_key( (string) $parent ) ],
				// v1.12.4：這是跟著原父選單的列（reorder_and_insert_separators() 讓原父選單後面沒列到的項目接在它後面，不夾在中間）。
				'follows' => (string) $parent,
			];
		}

		$out = [];
		foreach ( $wp_native_items as $at => $row ) {
			array_push( $out, $row, ...( $behind[ $at ] ?? [] ) );
		}
		return $out;
	}

	/**
	 * v1.12.6：排順序之前，把這個帳號看不到、已經被規則拿掉的頂層選單放回去佔位置（標記 ys_hidden），排完由 take_out_hidden_tops() 拿掉。
	 *
	 * 沒存過的選單要接在原本排在它前面的選單後面，複製／移到主選單的項目可以指定接在某個選單後面。前面那個這個帳號看不到時，
	 * 以前改接更前面看得到的（常常在別的分組）、或掉回原父選單後面，跟設定頁上看到的位置不同。
	 *
	 * @param array<int|string, mixed> $registered 規則拿掉選單之前的 $menu。
	 */
	private static function put_back_hidden_tops( array $registered ): void {
		global $menu;
		foreach ( is_array( $menu ) ? array_diff_key( $registered, $menu ) : [] as $key => $item ) {
			if ( is_array( $item ) ) {
				$menu[ $key ] = $item + [ 'ys_hidden' => true ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			}
		}
	}

	/** v1.12.6：拿掉 put_back_hidden_tops() 放回去佔位置的選單。 */
	private static function take_out_hidden_tops(): void {
		global $menu;
		foreach ( is_array( $menu ) ? $menu : [] as $key => $item ) {
			if ( is_array( $item ) && ! empty( $item['ys_hidden'] ) ) {
				unset( $menu[ $key ] );
			}
		}
	}

	/**
	 * v1.12.6：WordPress 換過代稱的頂層選單，照原本那個選單存下的位置排。
	 *
	 * 帳號進不了某個頂層選單本身、但進得了底下的子選單時，WordPress 把頂層的代稱換成那個子選單（「外觀」變成 customize.php…；
	 * 沒有使用者清單權限的帳號，「使用者」的位置是「個人資料」profile.php），記在 $_wp_real_parent_file（原代稱 => 換成的）。設定頁上只有
	 * 原本那個選單的列；跟換成的代稱同名的列是舊版設定留下的子選單列，它的數字是子選單的順序，不拿來排頂層。
	 *
	 * v1.13.0：名稱也照原本那個選單（圖示、顏色、開新分頁另外套，looks_for_swapped_tops()）；「個人資料」除外。同名的舊列有改過名稱的照舊套用。
	 *
	 * @param array<int, mixed> $rows          wp_native.items[]
	 * @param array<int, mixed> $ys_cart_items ys_cart.items[]
	 * @return array<int, mixed>
	 */
	private static function rows_for_swapped_tops( array $rows, array $ys_cart_items ): array {
		[ $swapped, $taken ] = self::swapped_tops( $ys_cart_items );
		if ( [] === $swapped ) {
			return $rows;
		}
		$looks = self::looks_for_swapped_tops( $ys_cart_items );

		$out = [];
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ) {
				$old = $taken[ self::slug_key( $row['slug'] ) ] ?? null;
				if ( null !== $old ) {
					self::apply_row_title( self::find_menu_entry( $old )[0] ?? '', $row );
					continue;
				}
				$now = $swapped[ $row['slug'] ] ?? '';
				if ( '' !== $now && isset( $taken[ self::slug_key( $now ) ] ) ) {
					if ( ! isset( $looks[ $row['slug'] ] ) ) {
						$row['title_override'] = null;
					}
					$row['slug'] = $now;
				}
				if ( is_string( $row['after'] ?? null ) ) {
					$row['after'] = $swapped[ $row['after'] ] ?? $row['after'];
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * v1.13.0：WordPress 換過代稱的頂層選單，存下的名稱、圖示、顏色、開新分頁要套在側欄的哪一項：原代稱 => 換成的。側欄上還是同一個選單
	 * （WordPress 沿用原本的名稱與圖示），只是點了開的是底下第一個進得去的頁。
	 *
	 * 「使用者」不算：換成的「個人資料」名稱、圖示都是 WordPress 另外給的，是每個帳號自己的頁，照它自己的列。
	 *
	 * @param array<int, mixed> $ys_cart_items ys_cart.items[]
	 * @return array<string, string>
	 */
	private static function looks_for_swapped_tops( array $ys_cart_items ): array {
		[ $swapped, $taken ] = self::swapped_tops( $ys_cart_items );
		unset( $swapped['users.php'] );
		return array_filter( $swapped, static fn( string $now ): bool => isset( $taken[ self::slug_key( $now ) ] ) );
	}

	/**
	 * 這個帳號的側欄上，WordPress 換過代稱的頂層選單。不處理：
	 *   - 能使用本外掛的帳號：設定頁上看到的就是換過代稱的那一項，照它自己的列（拖得動）。
	 *   - 那個子選單已移到主選單：設定頁上有它自己的列（不在第二個陣列裡）。
	 *   - WordPress 固定記的舊網址對照：不是換代稱（replaced_parent()）。
	 *
	 * @param array<int, mixed> $ys_cart_items ys_cart.items[]
	 * @return array{0:array<string,string>,1:array<string,string>} [ 原代稱 => 換成的, 換成的（slug_key()）=> 換成的 ]
	 */
	private static function swapped_tops( array $ys_cart_items ): array {
		global $menu, $_wp_real_parent_file;
		$tops = [];
		foreach ( is_array( $menu ) ? $menu : [] as $item ) {
			$tops[ is_array( $item ) ? (string) ( $item[2] ?? '' ) : '' ] = true;
		}
		$swapped = []; // 原代稱 => 換成的
		$taken   = []; // 換成的：鍵 => 代稱
		foreach ( array_keys( is_array( $_wp_real_parent_file ?? null ) ? $_wp_real_parent_file : [] ) as $was ) {
			$now = self::replaced_parent( (string) $was );
			if ( '' !== $now && isset( $tops[ $now ] ) && ! isset( $tops[ $was ] ) ) {
				$swapped[ (string) $was ]        = $now;
				$taken[ self::slug_key( $now ) ] = $now;
			}
		}
		if ( [] === $swapped || \YangSheep\AdminMenu\Access\YSAccess::can_manage() ) {
			return [ [], [] ];
		}
		foreach ( $ys_cart_items as $item ) {
			if ( is_array( $item ) && ! empty( $item['promote_to_top'] ) && is_string( $item['slug'] ?? null ) ) {
				unset( $taken[ self::slug_key( $item['slug'] ) ] );
			}
		}
		return [ $swapped, $taken ];
	}

	/**
	 * v1.12.6：指定接在某個選單後面的項目（複製、移到主選單的），那個選單這次不在 $menu 裡時（外掛停用、已刪除、這個帳號看不到的複製項）放哪裡。
	 *
	 *   - 那個選單在設定裡有自己的一列：照那一列的位置。$menu 裡先放一個佔位置的（ys_hidden），排完由 take_out_hidden_tops() 拿掉。
	 *   - 沒有（或那一列也沒有地方可以接）：緊接在項目的原父選單後面。
	 *
	 * 以前都當成沒有指定位置：幾個項目接成一串、中間那個複製項某個帳號看不到時，後面的項目在那個帳號掉回原父選單，跟設定頁不同；
	 * 原父選單也沒存過順序時，移到主選單的項目排在最後，按一次「儲存設定」又跳到原父選單後面。
	 *
	 * @param array<int, mixed>    $rows   wp_native.items[]（rows_for_swapped_tops() 換過代稱的）。
	 * @param array<string, mixed> $config 完整設定。
	 * @return array<int, mixed>
	 */
	private static function rows_with_anchors( array $rows, array $config ): array {
		global $menu, $_wp_real_parent_file;
		$placed = array_filter( $rows, static fn( $row ): bool => is_array( $row ) && is_string( $row['slug'] ?? null ) && is_string( $row['after'] ?? null ) );
		if ( ! is_array( $menu ) || [] === $placed ) {
			return $rows;
		}

		$id    = static fn( string $slug ): string => self::slug_key( wp_specialchars_decode( $slug ) );
		$there = [ '' => true ]; // 有位置的選單（鍵）；''＝最前面。
		foreach ( $menu as $item ) {
			$there[ is_array( $item ) ? $id( (string) ( $item[2] ?? '' ) ) : '' ] = true;
		}
		$row_of = []; // 選單（鍵）=> 設定裡它的位置在第幾列。
		foreach ( $rows as $i => $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) && ( isset( $placed[ $i ] ) || isset( $row['order'] ) ) ) {
				$row_of[ $id( $row['slug'] ) ] = $i;
			}
		}
		$from = []; // 複製、移到主選單的項目（鍵）=> 原父選單（WordPress 換過代稱的，換成的那一個）。
		foreach ( [ 'top_copies', 'ys_cart' ] as $part ) {
			foreach ( (array) ( $config[ $part ]['items'] ?? [] ) as $item ) {
				if ( ! is_array( $item ) || ( 'ys_cart' === $part && empty( $item['promote_to_top'] ) ) ) {
					continue;
				}
				$slug   = (string) ( $item['slug'] ?? '' );
				$parent = (string) ( $item['parent_slug'] ?? '' );
				$key    = $id( 'ys_cart' === $part ? self::promoted_menu_url( $slug, $parent ) : self::copy_menu_key( $slug, $parent ) );
				$parent = isset( $there[ $id( $parent ) ] ) ? $parent : (string) ( $_wp_real_parent_file[ $parent ] ?? '' );
				if ( '' !== $parent && isset( $there[ $id( $parent ) ] ) ) {
					$from[ $key ] = $parent;
				}
			}
		}

		// 這個選單後面能不能接：不在 $menu 裡的，照它那一列放一個佔位置的。
		$settle = static function ( string $slug, array $seen = [] ) use ( &$settle, &$rows, &$there, $placed, $row_of, $from, $id ): bool {
			global $menu;
			$key = $id( $slug );
			if ( isset( $there[ $key ] ) ) {
				return true;
			}
			$i = $row_of[ $key ] ?? null;
			if ( null === $i || isset( $seen[ $key ] ) ) {
				return false;
			}
			if ( isset( $placed[ $i ] ) && ! $settle( $placed[ $i ]['after'], $seen + [ $key => true ] ) ) {
				if ( ! isset( $from[ $key ] ) ) {
					return false;
				}
				$rows[ $i ]['after'] = $from[ $key ];
			}
			$there[ $key ]               = true;
			$menu[ 'ys-hidden-' . $key ] = [ '', 'read', $rows[ $i ]['slug'], '', 'ys-am-copy', '', '', 'ys_hidden' => true ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			return true;
		};
		foreach ( $placed as $i => $row ) {
			$key = $id( $row['slug'] );
			if ( isset( $there[ $key ] ) && ! $settle( $row['after'] ) && isset( $from[ $key ] ) ) {
				$rows[ $i ]['after'] = $from[ $key ];
			}
		}
		return $rows;
	}

	/**
	 * v1.12.6：把一列設定的名稱（有填的話）套到一個頂層選單上，數字泡泡照留。
	 *
	 * @param int|string           $key $menu 的鍵。
	 * @param array<string, mixed> $row wp_native.items[] 的一列。
	 */
	private static function apply_row_title( $key, array $row ): void {
		global $menu;
		if ( isset( $menu[ $key ], $row['title_override'] ) && '' !== trim( wp_strip_all_tags( (string) $row['title_override'] ) ) ) {
			$menu[ $key ][0] = self::title_with_badges( (string) ( $menu[ $key ][0] ?? '' ), (string) $row['title_override'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
		}
	}

	/**
	 * v1.3.2：把 wp_native.items 分成「依 order 排」與「指定了位置（after）」兩組，各自保留原本的先後。
	 *
	 * @param array<int, mixed> $items wp_native.items[]
	 * @return array{0:array<int, mixed>,1:array<int, array<string, mixed>>}
	 */
	private static function split_anchored_rows( array $items ): array {
		$ordered  = [];
		$anchored = [];
		foreach ( $items as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] )
				&& isset( $row['after'] ) && is_string( $row['after'] ) ) {
				$anchored[] = $row;
			} else {
				$ordered[] = $row;
			}
		}
		return [ $ordered, $anchored ];
	}

	/**
	 * v1.3.2：清單裡有沒有一般的頂層列（不算分隔列）。只有分隔列或空的時候不做依 order 的重排。
	 * v1.12.0：沒有 order 的列不算：設定頁與整份匯入存的主選單分頁列一定帶 order；沒有 order 的是 YS CART 拆頂層時補的規則列
	 * （只帶 slug 與 access_also，YSMenuMovesMigrator::preserve_parent_cascade()），它不能讓沒存過主選單分頁的站開始照 order 重排、
	 * 也不能讓「新出現的頂層選單」的預設開始作用（hide_new_top_items()）。
	 *
	 * @param array<int, mixed> $items
	 */
	private static function has_top_level_rows( array $items ): bool {
		foreach ( $items as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) && array_key_exists( 'order', $row ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.14.0：主選單分頁存過、還原成建議排序時拿掉了先後的列（YSSuggestedOrderChoice::without_order()）。
	 * 主選單分頁存的列一定帶 title_override 這一格；只有規則的列（has_top_level_rows()）沒有。
	 *
	 * @param mixed $row
	 */
	private static function is_unplaced_row( $row ): bool {
		return is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) && is_string( $row['slug'] )
			&& array_key_exists( 'title_override', $row ) && ! array_key_exists( 'order', $row );
	}

	/**
	 * v1.14.0：拿掉先後的列不照數字排（沒有數字會被當成 0，排到最上面），位置照沒列到的選單；店家改的名稱在這裡套用。
	 *
	 * @param array<int, mixed> $items split_anchored_rows() 的第一組。
	 * @return array<int, mixed> 其他的列。
	 */
	private static function name_unplaced_tops( array $items ): array {
		global $menu;
		$rows = array_filter( $items, [ self::class, 'is_unplaced_row' ] );
		if ( [] === $rows ) {
			return $items;
		}
		$at = []; // 代稱、鍵 => $menu 的鍵。
		foreach ( is_array( $menu ) ? $menu : [] as $key => $item ) {
			$slug                               = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			$at[ $slug ]                      ??= $key;
			$at[ self::slug_key( $slug ) ] ??= $key;
		}
		foreach ( $rows as $row ) {
			self::apply_row_title( $at[ $row['slug'] ] ?? $at[ self::slug_key( $row['slug'] ) ] ?? '', $row );
		}
		return array_diff_key( $items, $rows );
	}

	/**
	 * v1.13.0：存下的設定有沒有頂層選單的先後（跟 apply_config() 決定要不要重排同一個判斷）。對外介面是 YSAdminMenuApi::top_order_saved()。
	 *
	 * @param array<string, mixed> $config
	 */
	public static function has_saved_top_order( array $config ): bool {
		$items = $config['wp_native']['items'] ?? [];
		return self::has_top_level_rows( self::split_anchored_rows( is_array( $items ) ? $items : [] )[0] );
	}

	/**
	 * v1.14.0：這次請求的建議排序（YSSuggestedOrder::rows()）；null＝這次沒有用。
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static ?array $suggested_rows = null;

	/**
	 * v1.14.0：見 $suggested_rows。設定頁只拿它決定先後與分組標籤；規則、存檔、有沒有存過順序都照設定。
	 *
	 * @return array<int, array<string, mixed>>|null
	 */
	public static function suggested_rows(): ?array {
		return self::$suggested_rows;
	}

	/** v1.14.0：左側選單照哪一套建議排序的樣子（名稱、不留別的外掛的分隔線）：正在用它，或這個站的順序是從它存下來的；都不是就是空字串。 */
	private static string $look = '';

	/** v1.14.0：建議的名稱：頂層代稱（鍵）=> 名稱。店家取過名稱的也有，是清空之後會用的那一個。 */
	private static array $suggested_names = [];

	/** v1.14.0：改名之前的名稱：頂層代稱、子選單移到主選單後的代稱（鍵）=> 名稱。只在設定頁記，沒有建議名稱的站是空的。 */
	private static array $original_names = [];

	/**
	 * v1.14.0：設定頁一列的原名（沒有改名、或這個站沒有建議名稱時是空字串），與「自訂顯示名稱」留空時會用的名稱（沒有就是空字串＝照原名）。
	 *
	 * @param string $slug  左側選單上的代稱。
	 * @param string $shown 現在顯示的名稱。
	 * @return array{original:string,suggested:string}
	 */
	public static function name_notes( string $slug, string $shown ): array {
		$key      = self::slug_key( $slug );
		$original = '' === $key ? '' : self::$original_names[ $key ] ?? '';
		return [ 'original' => $original === $shown ? '' : $original, 'suggested' => '' === $key ? '' : self::$suggested_names[ $key ] ?? '' ];
	}

	/** v1.14.0：建議排序在這個站另外給了選單名稱。 */
	public static function has_suggested_names(): bool {
		return [] !== self::$suggested_names;
	}

	private static function remember_original_names(): void {
		global $menu, $submenu;
		if ( '' === self::$look || ! self::snapshot_wanted() ) {
			return;
		}
		foreach ( is_array( $menu ) ? $menu : [] as $item ) {
			if ( is_array( $item ) && '' !== (string) ( $item[2] ?? '' ) ) {
				self::$original_names[ self::slug_key( (string) $item[2] ) ] ??= self::plain_title( $item[0] ?? '' );
			}
		}
		foreach ( is_array( $submenu ) ? $submenu : [] as $parent => $rows ) {
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( is_array( $row ) && '' !== (string) ( $row[2] ?? '' ) ) {
					self::$original_names[ self::slug_key( self::promoted_menu_url( (string) $row[2], (string) $parent ) ) ] ??= self::plain_title( $row[0] ?? '' );
				}
			}
		}
	}

	/**
	 * v1.14.0：頂層選單換成建議的名稱（YSSuggestedOrder::names()），數字泡泡照留；頁面標題、子選單不動，也不寫進設定。
	 * 店家取過名稱的不換：全部選單分頁取的在這之前已經套上，主選單分頁取的在重排時套上。
	 *
	 * @param array<int, array<string, mixed>> $tops   registered_tops()。
	 * @param array<string, mixed>             $config
	 */
	private static function apply_suggested_names( array $tops, array $config ): void {
		global $menu;
		if ( [] === $tops ) {
			return;
		}
		$named = []; // 店家取的名稱：頂層代稱（鍵）=> 名稱。同一個選單兩個分頁都取過的照主選單分頁。
		foreach ( [ 'ys_cart', 'wp_native' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $row ) {
				$name = is_array( $row ) && empty( $row['separator'] ) && is_scalar( $row['title_override'] ?? null ) ? trim( wp_strip_all_tags( (string) $row['title_override'] ) ) : '';
				if ( '' === $name || ! is_string( $row['slug'] ?? null ) ) {
					continue;
				}
				$keys = [ $row['slug'] ];
				if ( 'ys_cart' === $tab && 'sub' === ( $row['level'] ?? 'top' ) ) { // 子選單：移到主選單的那一項、複製出去的那一項。
					$parent = (string) ( $row['parent_slug'] ?? '' );
					$keys   = [ self::$promoted_links[ $row['slug'] . "\0" . $parent ] ?? '', self::copy_menu_key( $row['slug'], $parent ) ];
				}
				foreach ( array_filter( $keys ) as $key ) {
					$named[ self::slug_key( $key ) ] = $name;
				}
			}
		}
		foreach ( $tops as $i => $top ) {
			$own        = $named[ self::slug_key( $top['now'] ) ] ?? $named[ self::slug_key( $top['is'] ) ] ?? null;
			$tops[ $i ] = [ 'own' => null !== $own, 'name' => $own ?? self::plain_title( $menu[ $top['at'] ][0] ?? '' ) ] + $top;
		}
		$new = []; // 頂層代稱 => 換過的名稱。
		foreach ( YSSuggestedOrder::names( $tops, self::$look ) as $i => $name ) {
			$top = $tops[ $i ];
			self::$suggested_names[ self::slug_key( $top['now'] ) ] = $name;
			if ( ! $top['own'] && $name !== $top['name'] ) {
				$new[ $top['now'] ]     = self::title_with_badges( (string) ( $menu[ $top['at'] ][0] ?? '' ), $name );
				$menu[ $top['at'] ][0] = $new[ $top['now'] ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			}
		}
		foreach ( self::$access_hidden['top'] as $i => $item ) { // 「誰看得到」把你也排除的，設定頁照樣列出，名稱跟別人看到的一樣。
			self::$access_hidden['top'][ $i ][0] = $new[ (string) ( $item[2] ?? '' ) ] ?? $item[0] ?? '';
		}
		if ( [] === self::$suggested_names ) {
			self::$original_names = [];
		}
	}

	/**
	 * v1.14.0：這次登記的頂層（含這個帳號看不到、先放回來佔位置的），照 WordPress 原本的先後，給 YSSuggestedOrder::rows() 與 names()。
	 *
	 * WordPress 換過代稱的照原本那個選單分組；要由 rows_for_swapped_tops() 換代稱的帳號，列上也寫原本的代稱。
	 *
	 * @param array<int, mixed> $ys_cart_items ys_cart.items[]
	 * @return array<int, array{slug:string,is:string,cap:string,parent:string,link:bool,now:string,at:int|string}> now＝左側選單上實際的代稱；at＝$menu 的鍵。
	 */
	private static function registered_tops( array $ys_cart_items ): array {
		global $menu;
		$from = []; // 複製、移到主選單的項目 => 原父選單。
		foreach ( self::$copy_entries as $key => $info ) {
			$from[ self::slug_key( (string) $key ) ] = $info['parent'];
		}
		foreach ( self::$promoted_links as $which => $link ) {
			$from[ self::slug_key( $link ) ] = explode( "\0", (string) $which, 2 )[1];
		}
		$taken = self::swapped_tops( $ys_cart_items )[1];
		$items = is_array( $menu ) ? $menu : [];
		uksort( $items, 'strnatcasecmp' );

		$out = [];
		foreach ( $items as $at => $item ) {
			$slug    = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			$classes = is_array( $item ) ? (string) ( $item[4] ?? '' ) : '';
			if ( '' === $slug || str_contains( $classes, 'wp-menu-separator' ) ) {
				continue;
			}
			$was   = self::original_parent( $slug );
			$out[] = [
				'slug'   => '' !== $was && isset( $taken[ self::slug_key( $slug ) ] ) ? $was : $slug,
				'is'     => '' !== $was ? $was : $slug,
				'cap'    => (string) ( $item[1] ?? '' ),
				'parent' => str_contains( $classes, 'ys-am-copy' ) || str_contains( $classes, 'ys-am-promoted' ) ? $from[ self::slug_key( $slug ) ] ?? '' : '',
				'link'   => str_contains( $classes, 'ys-am-custom' ),
				'now'    => $slug,
				'at'     => $at,
			];
		}
		return $out;
	}

	/**
	 * v1.3.2：把指定了位置的頂層項放到「緊接在某個頂層項後面」。
	 *
	 * after 是頂層項的代稱（$menu[2]；複製項是 ./ 開頭的代稱、已移到主選單的是原生網址），空字串＝最前面。
	 * 依 WordPress 之後的排序方式（鍵的 strnatcasecmp）給移動的項目一個緊接在錨點後面的鍵
	 * （「錨點鍵.0001」，同一個錨點的第二個是 .0002）。錨點本身也是指定位置的項目時，等它先放好。
	 * 互相指定成環時，項目留在原本的位置。v1.12.6：這個帳號看不到、或這次沒有登記的錨點，$menu 裡有佔位置的
	 * （put_back_hidden_tops()、rows_with_anchors()），項目一樣放到它後面。
	 *
	 * @param array<int, array<string, mixed>> $anchored 指定了位置的 wp_native.items[] 列（依設定順序）。
	 */
	private static function place_anchored_top_items( array $anchored ): void {
		global $menu;
		if ( empty( $anchored ) || ! is_array( $menu ) ) {
			return;
		}

		$key_of = []; // 代稱（還原 &amp;）=> $menu 鍵
		$by_key = []; // v1.5.1：存檔時會被改掉的代稱，鍵 => 代稱（第一個）
		foreach ( $menu as $k => $m ) {
			if ( ! is_array( $m ) || ! isset( $m[2] ) || '' === (string) $m[2] ) {
				continue;
			}
			$id = wp_specialchars_decode( (string) $m[2] );
			if ( ! isset( $key_of[ $id ] ) ) {
				$key_of[ $id ] = $k;
			}
			if ( self::slug_is_altered( $id ) && ! isset( $by_key[ self::slug_key( $id ) ] ) ) {
				$by_key[ self::slug_key( $id ) ] = $id;
			}
		}
		// v1.5.1：存下的代稱照原字串找不到時，換成鍵相同的實際代稱（網址帶 %xx、「自訂」的 return 每頁不同）。
		$live_id = static function ( string $stored ) use ( $key_of, $by_key ): string {
			if ( '' === $stored || isset( $key_of[ $stored ] ) ) {
				return $stored;
			}
			return $by_key[ self::slug_key( $stored ) ] ?? $stored;
		};

		$pending = []; // 代稱 => 錨點
		$named   = [];
		foreach ( $anchored as $row ) {
			$id    = $live_id( wp_specialchars_decode( (string) $row['slug'] ) );
			$after = $live_id( wp_specialchars_decode( (string) $row['after'] ) );
			if ( ! isset( $key_of[ $id ] ) || isset( $named[ $id ] ) ) {
				continue;
			}
			// v1.12.6：設定的名稱跟位置分開，位置不動的也照樣套用：這次沒有那個錨點，或錨點就是它自己（「個人資料」移到主選單、接在「使用者」
			// 後面，沒有使用者清單權限的帳號那裡「使用者」就是「個人資料」）。
			$named[ $id ] = true;
			self::apply_row_title( $key_of[ $id ], $row );
			if ( $after !== $id ) {
				$pending[ $id ] = $after;
			}
		}

		$used = []; // 錨點鍵 => 已用到的序號
		do {
			$progress = false;
			foreach ( $pending as $id => $after ) {
				if ( '' === $after ) {
					$base = '-1'; // 排在最前面（WordPress 依鍵排序時排在 0、1、2… 之前）。
				} elseif ( isset( $key_of[ $after ] ) && ! isset( $pending[ $after ] ) ) {
					$base = (string) $key_of[ $after ];
				} else {
					continue; // 錨點還沒放好，或這次沒有這個錨點。
				}

				$n = $used[ $base ] ?? 0;
				do {
					++$n;
					$new_key = $base . '.' . str_pad( (string) $n, 4, '0', STR_PAD_LEFT );
				} while ( array_key_exists( $new_key, $menu ) );
				$used[ $base ] = $n;

				$old_key = $key_of[ $id ];
				$entry   = $menu[ $old_key ];
				unset( $menu[ $old_key ] );
				$menu[ $new_key ] = $entry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
				$key_of[ $id ]    = $new_key;
				// v1.12.6：其他外掛在 menu_order 改了順序時，YSMenuOrder 照這份把它放回指定的選單後面。
				self::$anchored_tops[ (string) $entry[2] ] = '' === $after ? '' : (string) $menu[ $key_of[ $after ] ][2];
				unset( $pending[ $id ] );
				$progress = true;
			}
		} while ( $progress && ! empty( $pending ) );
	}

	/**
	 * v1.3.0：同一頁在側欄有兩個入口（原位置＋複製項）時，「目前所在」只標一個。
	 *
	 * 規則：原位置優先。原位置在這個帳號的側欄裡看得到時，完全交給 WordPress 原生判斷——原父選單
	 * 展開、原子選單標為目前頁；複製項的代稱前面有 "./"，WordPress 不會把它當成目前頁，所以不必處理。
	 * 原位置看不到時（例如原父選單對這個帳號隱藏），才把高亮改標在指向目前頁的複製項
	 * （print_copy_highlight_fix）。目前頁是「已提升」頁時沿用提升的規則（提升後的頂層項就是原位置）。
	 *
	 * 這裡只做判斷、原樣回傳：WordPress 在這個 filter 之後會用 get_admin_page_parent() 依 $submenu
	 * 重算父選單，複製來源那一列一直在 $submenu 裡，改了也會被蓋回去。
	 *
	 * @param string $parent_file WP 推導的父層檔案。
	 */
	public static function fix_copy_highlight( $parent_file ) {
		global $menu, $self, $typenow;

		self::$current_copy_key = '';
		if ( self::$current_is_promoted || empty( self::$copy_entries ) || ! is_array( $menu ) ) {
			return $parent_file;
		}

		$present = [];
		foreach ( $menu as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$item = (string) ( $m[2] ?? '' );
			if ( isset( self::$copy_entries[ $item ] ) ) {
				$present[ $item ] = true;
				continue;
			}
			// 這一項會被 WordPress 標成目前所在（與 menu-header.php 的判斷相同）＝原位置看得到。
			if ( '' !== $item
				&& ( ( is_string( $parent_file ) && '' !== $parent_file && $item === $parent_file )
					|| ( empty( $typenow ) && is_string( $self ) && $self === $item ) ) ) {
				return $parent_file;
			}
		}

		foreach ( self::$copy_entries as $key => $info ) {
			if ( isset( $present[ $key ] ) && self::copy_matches_request( $info['source'] ) ) {
				self::$current_copy_key = $key;
				break;
			}
		}

		return $parent_file;
	}

	/**
	 * v1.3.0：原位置看不到時，把目前頁標在複製項上（footer，早於其他 footer script）。
	 *
	 * 先拿掉側欄裡其他「目前所在」的標記（原父選單被隱藏時通常沒有），確保只標一個。
	 */
	public static function print_copy_highlight_fix(): void {
		if ( '' === self::$current_copy_key || ! isset( self::$copy_entries[ self::$current_copy_key ] ) ) {
			return;
		}
		$id = self::$copy_entries[ self::$current_copy_key ]['id'];

		echo '<script id="ys-am-copy-highlight-fix">(function(){'
			. 'var li=document.getElementById(' . wp_json_encode( $id ) . ');if(!li){return;}'
			. 'document.querySelectorAll("#adminmenu li.wp-has-current-submenu,#adminmenu li.wp-has-current-submenu > a").forEach(function(el){'
			. 'el.classList.remove("wp-has-current-submenu","wp-menu-open");el.classList.add("wp-not-current-submenu");});'
			. 'document.querySelectorAll("#adminmenu .current").forEach(function(el){el.classList.remove("current");el.removeAttribute("aria-current");});'
			. 'var a=li.querySelector(":scope > a");'
			. '[li,a].forEach(function(el){if(el){el.classList.remove("wp-not-current-submenu");el.classList.add("current");}});'
			. 'if(a){a.setAttribute("aria-current","page");}'
			. '})();</script>';
	}

	/**
	 * v1.13.0：WordPress（或外掛自己）在這一頁把 $slug 這個子選單標成目前所在（$submenu_file，跟 menu-header.php 用的一樣）。
	 * 網址跟選單的代稱不一樣的頁要靠它：分類列表、編輯單一分類、編輯單一內容、外掛自己的隱藏頁。
	 */
	private static function is_marked_submenu( string $slug ): bool {
		global $submenu_file;
		return is_string( $submenu_file ?? null ) && '' !== $submenu_file && self::slug_key( $submenu_file ) === self::slug_key( $slug );
	}

	/**
	 * v1.3.0：目前請求是不是複製來源的那一頁（只在原位置看不到、要改標複製項時用）。
	 *
	 * 外掛頁比 page 參數；.php 頁比檔名，代稱帶的查詢參數也要相同（edit.php／post-new.php 沒帶
	 * post_type 時視為 post，與 WordPress 一致）。v1.13.0：WordPress 標成目前所在的也算（is_marked_submenu()）。v1.15.0：搬家前的試算也問它。
	 */
	public static function copy_matches_request( string $slug ): bool {
		global $pagenow, $plugin_page;

		if ( self::is_marked_submenu( $slug ) ) {
			return true;
		}
		$slug = trim( wp_specialchars_decode( $slug ) );
		if ( '' === $slug ) {
			return false;
		}
		$page = ( is_string( $plugin_page ?? null ) && '' !== $plugin_page ) ? (string) $plugin_page : '';

		if ( '' !== $page || false === strpos( $slug, '.php' ) ) {
			return '' !== $page && $page === $slug;
		}

		$parts = explode( '?', $slug, 2 );
		if ( ! is_string( $pagenow ) || $parts[0] !== $pagenow ) {
			return false;
		}

		$args = [];
		if ( isset( $parts[1] ) ) {
			wp_parse_str( $parts[1], $args );
		}
		$post_default = in_array( $parts[0], [ 'edit.php', 'post-new.php' ], true );
		if ( $post_default && ! isset( $args['post_type'] ) ) {
			$args['post_type'] = 'post';
		}

		foreach ( $args as $name => $value ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只比對網址，不處理資料。
			$current = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? (string) wp_unslash( $_GET[ $name ] ) : null;
			if ( null === $current && 'post_type' === $name && $post_default ) {
				$current = 'post';
			}
			if ( ! is_string( $value ) || $current !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 依 ys_cart.items[] 中 level=sub 項目的 order，重排各父選單底下的子選單。
	 *
	 * WordPress 以 $submenu[$parent] 的陣列順序決定側欄子選單顯示順序。每個子項
	 * 依下列排序鍵升冪重排（穩定排序，同鍵維持原相對順序）：
	 *   - 父選單自身項（slug 與 parent 相同，如『設定 → 一般』，enumeration 會略過
	 *     故永遠未列入設定）→ 置頂（維持 WordPress 慣例的首位）。
	 *   - 有設定 order 的子項 → 依該 order。
	 *   - 未列入設定的子項（稍後才安裝的外掛子頁等）→ 排在最後。
	 * 如此不論使用者設定是否涵蓋全部子項，結果都可預測：已排序的照設定、父項置頂、
	 * 尚未排序的新項沉到底部。重建為 0 起始連續索引，確保 WP 以 foreach 或 ksort
	 * 渲染都維持正確順序。
	 *
	 * @param array<int, array<string, mixed>> $ys_cart_items ys_cart.items[]
	 */
	private static function reorder_submenus( array $ys_cart_items ): void {
		global $submenu;
		if ( ! is_array( $submenu ) || empty( $submenu ) ) {
			return;
		}

		// 實際的上層 => [ 實際的子選單 slug => order ]
		// v1.5.1：存下的上層、子選單照原字串找不到時比鍵（submenu_parent()、matching_rows()），換成側欄上實際的字串。
		$order_map = [];
		foreach ( $ys_cart_items as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['separator'] ) ) {
				continue;
			}
			if ( 'sub' !== (string) ( $item['level'] ?? 'top' ) ) {
				continue;
			}
			$slug   = (string) ( $item['slug'] ?? '' );
			$parent = (string) ( $item['parent_slug'] ?? '' );
			if ( '' === $slug || '' === $parent ) {
				continue;
			}
			// v1.5.0：沒有順序值的列（例如選單搬家時只帶隱藏規則的列）不參與排序，照目前的順序排在已排序的後面。
			if ( ! isset( $item['order'] ) ) {
				continue;
			}
			$parent = self::submenu_parent( $parent );
			if ( null === $parent || ! is_array( $submenu[ $parent ] ) ) {
				continue;
			}
			$hit = self::matching_rows( $submenu[ $parent ], $slug );
			if ( [] === $hit ) {
				continue;
			}
			$order_map[ $parent ][ (string) $submenu[ $parent ][ $hit[0] ][2] ] = (int) $item['order'];
		}

		if ( empty( $order_map ) ) {
			return;
		}

		foreach ( $order_map as $parent => $child_orders ) {
			if ( empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
				continue;
			}

			$rows        = array_values( $submenu[ $parent ] );
			$needs_sort  = false;
			$decorated   = [];
			foreach ( $rows as $idx => $sub ) {
				$slug = is_array( $sub ) && isset( $sub[2] ) ? (string) $sub[2] : '';
				if ( $slug === $parent ) {
					$key = PHP_INT_MIN; // 父選單自身項（如 設定→一般）永遠置頂。
				} elseif ( isset( $child_orders[ $slug ] ) ) {
					$key        = $child_orders[ $slug ];
					$needs_sort = true;
				} else {
					$key = PHP_INT_MAX; // 未列入設定的子項排在最後。
				}
				$decorated[] = [ 'key' => $key, 'idx' => $idx, 'sub' => $sub ];
			}

			// 該 parent 沒有任何「有設定 order」的子項 → 無需重排，避免無意義變動。
			if ( ! $needs_sort ) {
				continue;
			}

			// 穩定排序：主要依 key，key 相同時退回原始索引（保留原相對順序）。
			usort(
				$decorated,
				static function ( $a, $b ) {
					return ( $a['key'] <=> $b['key'] ) ?: ( $a['idx'] <=> $b['idx'] );
				}
			);

			$submenu[ $parent ] = array_map(
				static function ( $entry ) {
					return $entry['sub'];
				},
				$decorated
			);
		}
	}

	/**
	 * v2.39.0：解析該 user 的 visible_slugs 白名單
	 *
	 * 優先順序：
	 *   1. config.user_overrides.items[].user_id == $user_id 且 visible_slugs 非空 → 用此
	 *   2. config.wp_native.user_overrides[$user_id].visible_slugs 非空 → 用此（legacy）
	 *   3. 都沒設 → return null（= 不啟用 whitelist）
	 *
	 * @return array<int, string>|null
	 */
	private static function resolve_visible_slugs_for_user( array $config, int $user_id ): ?array {
		// v2.39 新 schema 優先
		$uo_items = (array) ( $config['user_overrides']['items'] ?? [] );
		foreach ( $uo_items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( (int) ( $item['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}
			$slugs = (array) ( $item['visible_slugs'] ?? [] );
			if ( ! empty( $slugs ) ) {
				return array_values( array_map( 'sanitize_text_field', $slugs ) );
			}
			return null; // 該 user 在 items 但沒勾任何 slug → 不啟用 whitelist
		}

		// v2.37.1 legacy fallback
		$legacy = (array) ( $config['wp_native']['user_overrides'] ?? [] );
		$key    = (string) $user_id;
		if ( isset( $legacy[ $key ] ) ) {
			$slugs = (array) ( $legacy[ $key ]['visible_slugs'] ?? [] );
			if ( ! empty( $slugs ) ) {
				return array_values( array_map( 'sanitize_text_field', $slugs ) );
			}
		}
		return null;
	}

	/**
	 * v1.13.0：可見清單加上「已移到主選單」的連結。清單裡勾的是那一頁（代稱 X），主選單上的連結是 {上層}?page=X，是同一頁；
	 * 以前只比字串，外掛的頁移到主選單之後，勾了它的帳號在左側選單上就看不到。
	 *
	 * @param array<int, string>  $visible
	 * @param array<string,mixed> $config
	 * @return array<int, string>
	 */
	private static function with_moved_links( array $visible, array $config ): array {
		$listed = null;
		foreach ( self::promoted_page_keys( $config ) as $link => $page ) {
			$listed ??= self::key_set( $visible );
			if ( isset( $listed[ $page ] ) && ! isset( $listed[ $link ] ) ) {
				$visible[] = (string) $link;
			}
		}
		return $visible;
	}

	/**
	 * 隱藏所有 ys-* 開頭的頂層選單（含本白牌頂層 ys-cart-*）
	 */

	/**
	 * 依 role 設定隱藏頂層選單項
	 *
	 * 規則：每個 wp_native.items[i] 有 roles[]；若使用者所有 role 都不在裡面，
	 * 該頂層 menu 被移除。super-admin 不受影響。
	 *
	 * @param array $items           wp_native.items
	 * @param array $user_roles      目前使用者的 role keys
	 * @param int   $current_user_id 用以判斷 super-admin
	 */
	private static function filter_menu_by_roles( array $items, array $user_roles, int $current_user_id ): void {
		global $menu;
		if ( ! is_array( $menu ) ) {
			return;
		}
		if ( self::person_is_admin( $current_user_id ) ) {
			return;
		}

		// slug → allowed roles 映射（v1.5.1：另存一份以鍵索引的，給存檔時會被改掉的實際 slug 用）
		$rule     = [];
		$rule_key = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['separator'] ) ) {
				continue;
			}
			$slug = isset( $item['slug'] ) ? (string) $item['slug'] : '';
			if ( '' === $slug ) {
				continue;
			}
			$roles = array_map( 'sanitize_key', (array) ( $item['roles'] ?? [] ) );
			$rule[ $slug ] = $roles;
			if ( '' !== self::slug_key( $slug ) ) {
				$rule_key[ self::slug_key( $slug ) ] = $roles;
			}
		}

		foreach ( $menu as $position => $menu_item ) {
			if ( ! is_array( $menu_item ) ) {
				continue;
			}
			$slug = isset( $menu_item[2] ) ? (string) $menu_item[2] : '';
			if ( '' === $slug ) {
				continue;
			}
			if ( isset( $rule[ $slug ] ) ) {
				$allowed = $rule[ $slug ];
			} elseif ( self::slug_is_altered( $slug ) && isset( $rule_key[ self::slug_key( $slug ) ] ) ) {
				$allowed = $rule_key[ self::slug_key( $slug ) ];
			} else {
				continue;
			}
			if ( empty( $allowed ) ) {
				// 沒設 roles → 不限制
				continue;
			}
			if ( empty( array_intersect( $user_roles, $allowed ) ) ) {
				unset( $menu[ $position ] );
			}
		}
	}

	/**
	 * 套用 user override 白名單模式：只保留 $visible_slugs 列出的頂層 menu
	 */
	private static function apply_user_override_whitelist( array $visible_slugs ): void {
		global $menu;
		if ( ! is_array( $menu ) || empty( $visible_slugs ) ) {
			return;
		}
		$visible     = array_flip( $visible_slugs );
		$visible_key = self::key_set( $visible_slugs ); // v1.5.1：存檔時會被改掉的實際 slug 用鍵比。
		foreach ( $menu as $position => $menu_item ) {
			if ( ! is_array( $menu_item ) ) {
				continue;
			}
			$slug = isset( $menu_item[2] ) ? (string) $menu_item[2] : '';
			if ( '' === $slug ) {
				continue;
			}
			// separator class 保留（避免破壞視覺）
			$classes = isset( $menu_item[4] ) ? (string) $menu_item[4] : '';
			if ( false !== strpos( $classes, 'wp-menu-separator' ) ) {
				continue;
			}
			// v1.5.0：導覽列（admin.php?page=<YS CART 頁面>&…）在 V3 上用它指向的頁面比對白名單（nav_target()）。
			$target = self::nav_target( $slug );
			if ( isset( $visible[ $target ] ) ) {
				continue;
			}
			if ( self::slug_is_altered( $target ) && isset( $visible_key[ self::slug_key( $target ) ] ) ) {
				continue;
			}
			unset( $menu[ $position ] );
		}
	}

	/**
	 * v2.39.0：套用 hide flag — 從 sidebar 完全移除
	 *
	 * 規則：
	 *   - wp_native.items[].hide=true → unset $menu[i]（top-level）
	 *   - ys_cart.items[].hide=true：
	 *       - level=top → unset $menu[i]（同 wp_native）
	 *       - level=sub → unset $submenu[parent_slug][i]
	 */
	/**
	 * Canonical permission decision for native WP menu, YS shell, and direct URLs.
	 *
	 * v1.11.0：對外介面（供 YS CART 呼叫），簽章與語意不改。某個帳號（null＝目前登入的人）在側欄看不看得到這個選單：
	 * 本外掛的隱藏、角色、僅限本人、使用者覆寫，加上「誰看得到」（只藏選單的列也算擋）；$parent＝子選單在側欄上的上層。
	 * 沒登入（帳號 0）與空字串一律回 true。新寫的外掛請用 YangSheep\AdminMenu\Api\YSAdminMenuApi::sidebar_allows()。
	 */
	public static function current_user_can_access_admin_slug( string $slug, ?int $user_id = null, ?string $parent = null ): bool {
		$slug = self::normalize_admin_slug( $slug );
		if ( '' === $slug ) {
			return true;
		}

		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( $user_id <= 0 ) {
			return true;
		}

		$config = self::get_config();
		// v1.7.0：逐項目權限（access）另外疊一道。側欄與工具列用這個判斷，只藏選單的列也算（直接網址看 page_access_decision()）。
		if ( self::access_denies( $slug, $config, $user_id, false, $parent ) ) {
			return false;
		}
		return self::access_decision( $slug, $config, $user_id, $parent );
	}

	/**
	 * current_user_can_access_admin_slug() 的判斷本體。v1.5.0 抽出來，讓選單搬家遷移能拿「某一份設定」來判斷；規則不變。
	 *
	 * @param string              $slug   已正規化、不是空字串。
	 * @param array<string,mixed> $config
	 * @param string|null         $parent 側欄上這一列的上層（子選單才有；nav_target() 用）。
	 */
	private static function access_decision( string $slug, array $config, int $user_id, ?string $parent = null ): bool {
		// v1.5.0：指向 YS CART 某一頁的導覽列（例如 V3 的「會員生日」）：導覽列自己與它指向的頁面兩邊都要過。
		$target = self::nav_target( $slug, $parent );
		if ( $target !== $slug ) {
			return self::passes_slug( $slug, $config, $user_id, false ) && self::passes_slug( $target, $config, $user_id, true );
		}

		// 「僅限本人」優先於 super-admin bypass：選單若綁定特定帳號，只有該帳號可見
		// （其他帳號含其他 super-admin 一律擋）；綁定者自己永遠可見＝不會鎖死自己。
		$self_only_uid = self::self_only_uid_for_slug( $slug, $config );
		if ( $self_only_uid > 0 ) {
			return $self_only_uid === $user_id;
		}

		if ( self::is_super_user( $user_id ) ) {
			return true;
		}

		if ( empty( $config ) ) {
			return true;
		}

		$user       = self::person( $user_id );
		$user_roles = $user ? array_map( 'sanitize_key', (array) $user->roles ) : [];

		return self::user_can_access_admin_slug( $slug, $config, $user_id, $user_roles );
	}

	/**
	 * 「僅允許存取受保護的管理選單」（與舊版 hide_for_user_ids）的帳號看得到、進得去的頁面。
	 *
	 * v1.5.1 起照字面：YS CART 核心的登錄表、YS CART 的頁面（ys-cart、ys-cart-*、ys-ec-*、ys-provider-*；導覽列照它指向的頁面）、
	 * 本外掛的頁面，以及 ys_admin_menu_extra_admin_slugs、ys_admin_menu_external_admin_pages 指定的頁面。
	 * 1.5.0 以前「全部選單」分頁存過的每一列也算，存過那個分頁的站幾乎每一頁都算受保護。
	 * YS CART 2.37.1～2.52.8 有核心的 YSMenuRouter 類別、沒有 is_ys_cart_admin_slug()：叫不到時當成核心沒有提供這個判斷。
	 */
	public static function is_ys_cart_admin_slug( string $slug ): bool {
		$slug = self::normalize_admin_slug( $slug );
		if ( '' === $slug ) {
			return false;
		}

		if (
			is_callable( [ \YangSheep\Ecommerce\Permission\YSMenuRouter::class, 'is_ys_cart_admin_slug' ] )
			&& \YangSheep\Ecommerce\Permission\YSMenuRouter::is_ys_cart_admin_slug( $slug )
		) {
			return true;
		}

		$page = self::admin_page_of( $slug );
		if ( self::is_ys_cart_namespace_slug( $slug ) || ( '' !== $page && self::is_ys_cart_namespace_slug( $page ) ) ) {
			return true;
		}

		if ( in_array( $slug, self::external_admin_slugs(), true ) ) {
			return true;
		}

		$slugs = self::ys_cart_admin_slug_map();
		return isset( $slugs[ $slug ] );
	}

	/**
	 * v1.5.0：「導覽列」對應到它指向的頁面。
	 *
	 * 只處理 admin.php?page=<YS CART 頁面>&… 這一種寫法（頁面 slug 是 ys-cart、ys-cart-*、ys-ec-*，與 YS CART 核心的
	 * access_decision_slug() 相同）。這種子選單不是獨立的頁面，只是那一頁的入口（例如 V3「顧客」底下的「會員生日」＝
	 * admin.php?page=ys-ec-settings&tab=birthday）。其他網址型 slug 原樣回傳。這裡只看寫法；側欄與存取判斷什麼時候真的換成
	 * 那一頁，由 nav_target() 決定。
	 */
	public static function access_target_slug( string $slug ): string {
		$decoded = wp_specialchars_decode( trim( $slug ) );
		if ( ! preg_match( '/^admin\.php\?page=([^&#=]+)&./', $decoded, $m ) ) {
			return $slug;
		}
		$page = self::normalize_admin_slug( $m[1] );
		if ( 'ys-cart' === $page || str_starts_with( $page, 'ys-cart-' ) || str_starts_with( $page, 'ys-ec-' ) ) {
			return $page;
		}
		return $slug;
	}

	/**
	 * v1.5.0：側欄上這一列要照哪一頁判斷（存取、白名單、「僅限本人」）。
	 *   - 站上沒有 YS CART 的選單搬家清單（2.69 等舊版：YSMenuMovesMigrator::detect() 是 null）：一律看它自己，跟 1.4.0 一樣。
	 *   - 有（V3）：導覽列（access_target_slug() 認得的寫法）不在它指向的那一頁底下時，換成那一頁，例如「顧客」底下的
	 *     「會員生日」；就在那一頁底下的（「商店設定」底下的分頁連結）照 1.4.0 看它自己。頂層沒有上層，照樣換。
	 *
	 * @param string|null $parent 子選單的上層；null＝頂層，或不知道在哪裡（例如直接問 current_user_can_access_admin_slug()）。
	 */
	public static function nav_target( string $slug, ?string $parent = null ): string {
		$target = self::access_target_slug( $slug );
		if ( $target === $slug || ! self::moves_site() ) {
			return $slug;
		}
		if ( null !== $parent && self::normalize_admin_slug( $parent ) === $target ) {
			return $slug;
		}
		return $target;
	}

	/**
	 * v1.5.0：站上有沒有 YS CART 的選單搬家清單（同一個請求只查一次）。
	 */
	private static function moves_site(): bool {
		if ( null === self::$moves_site ) {
			self::$moves_site = class_exists( YSMenuMovesMigrator::class ) && null !== YSMenuMovesMigrator::detect();
		}
		return self::$moves_site;
	}

	/**
	 * v1.5.0：導覽列與它指向的頁面各自判斷，任一邊拒絕就拒絕。
	 *   - 導覽列自己：current_user_can_access_admin_slug 的同一套規則（綁給自己就放行，跟 1.4.0 一樣）。
	 *   - 指向的頁面：「僅限本人」是純限制——綁給別人就拒絕，綁給自己也照樣看那一頁的隱藏、角色與白名單；不然被綁的人
	 *     會在導覽列上繞過那一頁的隱藏與白名單。super admin 照 1.4.0 不受隱藏、角色、白名單限制。
	 *   - 白名單與「僅允許存取受保護的管理選單」只看指向的頁面（白名單只會列真正的頁面）。
	 */
	private static function passes_slug( string $slug, array $config, int $user_id, bool $is_target ): bool {
		$self_only_uid = self::self_only_uid_for_slug( $slug, $config );
		if ( $self_only_uid > 0 && $self_only_uid !== $user_id ) {
			return false;
		}
		if ( $self_only_uid > 0 && ! $is_target ) {
			return true;
		}
		if ( self::is_super_user( $user_id ) ) {
			return true;
		}
		if ( empty( $config ) ) {
			return true;
		}
		$user       = self::person( $user_id );
		$user_roles = $user ? array_map( 'sanitize_key', (array) $user->roles ) : [];

		return ( ! $is_target || self::passes_user_overrides( $slug, $config, $user_id ) )
			&& self::passes_item_rules( $slug, $config, $user_roles );
	}

	/**
	 * v1.5.0（選單搬家遷移用）：照 $config，某個帳號在側欄看不看得到某個頂層選單或子選單。只看本外掛的規則，
	 * 跟 apply_config() 對這一列做的事相同：
	 *   - 頂層：主選單分頁同 slug 最後一列的角色（filter_menu_by_roles）、白名單（apply_user_override_whitelist）、
	 *     頂層的隱藏（apply_hide_flags）。
	 *   - 子選單：子選單的隱藏（apply_hide_flags）。
	 *   - 兩者：存取判斷（filter_menus_by_current_access）、「僅限本人」（apply_self_only_filter，同一個 slug 後面的列蓋掉前面）。
	 *   - super admin 只看「僅限本人」。
	 *
	 * @param array<string,mixed> $config
	 * @param array<int,string>   $also_listed 比對白名單時當作也有勾的 slug（判斷「白名單變多」這個事先宣告的例外用）。
	 * @param string|null         $parent      子選單在側欄上的上層（導覽列照 nav_target() 判斷，跟側欄一樣）；頂層不用給。
	 */
	public static function sidebar_allows( string $slug, bool $top, array $config, int $user_id, array $also_listed = [], ?string $parent = null ): bool {
		$slug = self::normalize_admin_slug( $slug );
		if ( '' === $slug || $user_id <= 0 ) {
			return true;
		}
		$under = $top ? null : $parent;

		foreach ( array_unique( [ $slug, self::nav_target( $slug, $under ) ] ) as $s ) {
			$bound = self::sidebar_self_only_uid( $s, $config );
			if ( $bound > 0 && $bound !== $user_id ) {
				return false;
			}
		}
		// v1.5.1：留在原位的外部網址子選單，「主選單」分頁替移上去的那一項存的列照樣擋（跟側欄 apply_kept_promote_rows() 一樣）。
		if ( ! $top && null !== $parent ) {
			$kept = self::kept_promote_rows( $config )[ $slug . "\0" . self::slug_key( (string) $parent ) ] ?? [];
			if ( [] !== $kept ) {
				$kept_user  = self::person( $user_id );
				$kept_roles = $kept_user ? array_map( 'sanitize_key', (array) $kept_user->roles ) : [];
				foreach ( $kept as $row ) {
					if ( self::promote_row_denies( $row, $user_id, $kept_roles, self::person_is_admin( $user_id ) ) ) {
						return false;
					}
				}
			}
		}
		// v1.7.0：逐項目權限（access），管理員也看（跟側欄 apply_access_rules() 一樣）。
		if ( self::access_denies( $slug, $config, $user_id, false, $under ) ) {
			return false;
		}
		if ( self::person_is_admin( $user_id ) ) {
			return true;
		}
		if ( ! empty( $also_listed ) ) {
			$config = self::with_listed_slugs( $config, $user_id, $also_listed );
		}

		$user       = self::person( $user_id );
		$user_roles = $user ? array_map( 'sanitize_key', (array) $user->roles ) : [];

		// v1.5.1：$slug 已經是鍵，存下的那邊也換成鍵再比（跟 apply_config() 對存檔時會被改掉的 slug 一樣）。
		if ( $top ) {
			$allowed = [];
			foreach ( self::rule_rows( $config, 'wp_native' ) as $item ) {
				if ( is_array( $item ) && empty( $item['separator'] ) && self::slug_key( (string) ( $item['slug'] ?? '' ) ) === $slug ) {
					$allowed = array_map( 'sanitize_key', (array) ( $item['roles'] ?? [] ) );
				}
			}
			if ( ! empty( $allowed ) && empty( array_intersect( $user_roles, $allowed ) ) ) {
				return false;
			}
			$visible = self::resolve_visible_slugs_for_user( $config, $user_id );
			if ( ! empty( $visible ) && ! isset( self::key_set( self::with_moved_links( $visible, $config ) )[ self::nav_target( $slug ) ] ) ) {
				return false;
			}
		}

		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( self::rule_rows( $config, $tab ) as $item ) {
				if ( ! is_array( $item ) || empty( $item['hide'] ) || self::slug_key( (string) ( $item['slug'] ?? '' ) ) !== $slug ) {
					continue;
				}
				$sub_row = 'sub' === (string) ( $item['level'] ?? 'top' );
				if ( $top ? ! $sub_row : $sub_row ) {
					return false;
				}
			}
		}

		return self::access_decision( $slug, $config, $user_id, $under );
	}

	/**
	 * v1.5.0（選單搬家遷移用）：照 $config，某個帳號在側欄看不看得到「複製到主選單」的這一項（insert_top_level_copies()
	 * 的同一套判斷）：設定裡有這個複製項、原子選單過完子選單的過濾還在，複製項自己的僅限本人、隱藏、角色也過得了。
	 * 原父選單本身看不看得到（頂層的白名單、角色、隱藏）不影響複製項。
	 *
	 * @param array<string,mixed> $config
	 */
	public static function copy_allows( string $slug, string $parent, array $config, int $user_id ): bool {
		// v1.5.1：以鍵比（跟側欄 insert_top_level_copies() 一樣）。
		$found = false;
		foreach ( (array) ( $config['top_copies']['items'] ?? [] ) as $copy ) {
			if ( is_array( $copy ) && self::slug_key( (string) ( $copy['slug'] ?? '' ) ) === self::slug_key( $slug )
				&& self::slug_key( (string) ( $copy['parent_slug'] ?? '' ) ) === self::slug_key( $parent ) ) {
				$found = true;
				break;
			}
		}
		if ( ! $found || ! self::sidebar_allows( $slug, false, $config, $user_id, [], $parent ) ) {
			return false;
		}

		$key = self::slug_key( self::copy_menu_key( $slug, $parent ) );
		$own = [];
		foreach ( (array) ( $config['wp_native']['items'] ?? [] ) as $row ) {
			if ( '' !== $key && is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) && self::slug_key( (string) $row['slug'] ) === $key ) {
				$own = $row;
			}
		}
		$own_uid = (int) ( $own['self_only_uid'] ?? 0 );
		if ( $own_uid > 0 && $own_uid !== $user_id ) {
			return false;
		}
		// v1.7.0：複製項自己的 access（跟 insert_top_level_copies() 一樣）。v1.12.0：access_also 每一條也要過。
		if ( self::row_denies_link( $own, $user_id, self::user_roles_of( $user_id ) ) ) {
			return false;
		}
		if ( self::person_is_admin( $user_id ) ) {
			return true;
		}
		if ( ! empty( $own['hide'] ) ) {
			return false;
		}
		$allowed = array_values( array_filter( array_map( 'sanitize_key', (array) ( $own['roles'] ?? [] ) ) ) );
		if ( empty( $allowed ) ) {
			return true;
		}
		$user = self::person( $user_id );
		return ! empty( array_intersect( $user ? array_map( 'sanitize_key', (array) $user->roles ) : [], $allowed ) );
	}

	/**
	 * v1.5.0：照 $config，某個帳號直接開這一頁的網址會不會被本外掛擋下（guard_hidden_pages() 的同一套判斷）。
	 * 選單搬家遷移、以某位使用者試算都用它。
	 *
	 * v1.11.0：對外介面（供 YS CART 呼叫），簽章與語意不改。$page 是 guard_hidden_pages() 判斷用的頁面寫法：
	 * admin.php?page=X 的 X、.php 檔名、edit.php?post_type=X；分類列表頁是 taxonomy_page_key() 的 edit-tags.php?taxonomy=X
	 * （自訂文章類型的分類另帶 &post_type=Y）。true＝進得去。
	 * 新寫的外掛請用 YangSheep\AdminMenu\Api\YSAdminMenuApi::url_allows()。
	 *
	 * @param array<string,mixed> $config
	 */
	public static function url_allows( string $page, array $config, int $user_id ): bool {
		return self::page_access_decision( self::normalize_admin_slug( $page ), $config, $user_id, self::is_super_user( $user_id ) );
	}

	/**
	 * v1.5.0（選單搬家遷移用）：這個帳號的白名單（側欄用的那一份：新格式優先、沒有才看舊格式；沒有白名單回 null）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int,string>|null
	 */
	public static function visible_slugs_for_user( array $config, int $user_id ): ?array {
		return self::resolve_visible_slugs_for_user( $config, $user_id );
	}

	/**
	 * 側欄「僅限本人」實際生效的帳號：apply_self_only_filter() 的對照表，同一個 slug 後面的列蓋掉前面（0＝沒綁）。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function sidebar_self_only_uid( string $slug, array $config ): int {
		$uid = 0;
		foreach ( [ 'wp_native', 'ys_cart' ] as $section ) {
			foreach ( self::rule_rows( $config, $section ) as $item ) {
				if ( ! is_array( $item ) || empty( $item['slug'] ) || (int) ( $item['self_only_uid'] ?? 0 ) <= 0 ) {
					continue;
				}
				if ( self::normalize_admin_slug( (string) $item['slug'] ) === $slug ) {
					$uid = (int) $item['self_only_uid'];
				}
			}
		}
		return $uid;
	}

	/**
	 * 把幾個 slug 加進某個帳號已有的白名單（新舊兩種存法都加；沒有白名單的帳號不動）。
	 *
	 * @param array<string,mixed> $config
	 * @param array<int,string>   $slugs
	 * @return array<string,mixed>
	 */
	private static function with_listed_slugs( array $config, int $user_id, array $slugs ): array {
		foreach ( (array) ( $config['user_overrides']['items'] ?? [] ) as $i => $uo ) {
			if ( is_array( $uo ) && (int) ( $uo['user_id'] ?? 0 ) === $user_id && ! empty( $uo['visible_slugs'] ) ) {
				$config['user_overrides']['items'][ $i ]['visible_slugs'] = array_merge( (array) $uo['visible_slugs'], $slugs );
			}
		}
		$key = (string) $user_id;
		if ( ! empty( $config['wp_native']['user_overrides'][ $key ]['visible_slugs'] ) ) {
			$config['wp_native']['user_overrides'][ $key ]['visible_slugs'] = array_merge( (array) $config['wp_native']['user_overrides'][ $key ]['visible_slugs'], $slugs );
		}
		return $config;
	}

	private static function user_can_access_admin_slug( string $slug, array $config, int $user_id, array $user_roles ): bool {
		return self::passes_user_overrides( $slug, $config, $user_id ) && self::passes_item_rules( $slug, $config, $user_roles );
	}

	/**
	 * 個別使用者的限制：舊版 hide_for_user_ids、「僅允許存取受保護的管理選單」、白名單（新舊兩種存法）。
	 */
	private static function passes_user_overrides( string $slug, array $config, int $user_id ): bool {
		$legacy_ys_cart_only_ids = array_map( 'absint', (array) ( $config['ys_cart']['hide_for_user_ids'] ?? [] ) );
		if ( ! self::$before_menu && in_array( $user_id, $legacy_ys_cart_only_ids, true ) && ! self::is_ys_cart_admin_slug( $slug ) ) { // 哪些頁受保護，其他外掛可能還沒登記完。
			return false;
		}

		foreach ( (array) ( $config['user_overrides']['items'] ?? [] ) as $uo ) {
			if ( ! is_array( $uo ) || (int) ( $uo['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}

			$ys_cart_only = ! empty( $uo['ys_cart_only'] ) || ! empty( $uo['hide_ys_cart'] );
			if ( ! self::$before_menu && $ys_cart_only && ! self::is_ys_cart_admin_slug( $slug ) ) {
				return false;
			}

			$visible_slugs = self::normalize_slug_list_for_match( (array) ( $uo['visible_slugs'] ?? [] ) );
			if ( ! empty( $visible_slugs ) && ! self::whitelist_contains( self::with_moved_links( $visible_slugs, $config ), $slug ) ) {
				return false;
			}
			break;
		}

		$legacy = (array) ( $config['wp_native']['user_overrides'] ?? [] );
		$key    = (string) $user_id;
		if ( isset( $legacy[ $key ] ) && is_array( $legacy[ $key ] ) ) {
			$visible_slugs = self::normalize_slug_list_for_match( (array) ( $legacy[ $key ]['visible_slugs'] ?? [] ) );
			if ( ! empty( $visible_slugs ) && ! self::whitelist_contains( self::with_moved_links( $visible_slugs, $config ), $slug ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 設定列的規則：任一列（兩個分頁）slug 相同、勾了隱藏或限制角色而不符合，就擋。
	 * v1.5.1：「複製到主選單」的複製項自己的那一列不算（rule_rows()），它只管複製項。
	 *
	 * @param array<int, string> $user_roles
	 */
	private static function passes_item_rules( string $slug, array $config, array $user_roles ): bool {
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( self::rule_rows_of( $slug, $config, $tab ) as $item ) {
				if ( ! is_array( $item ) || ! empty( $item['separator'] ) ) {
					continue;
				}
				if ( self::normalize_admin_slug( (string) ( $item['slug'] ?? '' ) ) !== $slug ) {
					continue;
				}
				if ( ! empty( $item['hide'] ) ) {
					return false;
				}
				$allowed_roles = array_values( array_filter( array_map( 'sanitize_key', (array) ( $item['roles'] ?? [] ) ) ) );
				if ( ! empty( $allowed_roles ) && empty( array_intersect( $user_roles, $allowed_roles ) ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * 白名單是否涵蓋這個 slug。
	 *
	 * 編輯畫面（post.php、term.php）與上傳端點沒有自己的選單項，勾不到；它們沿用所屬列表頁的結果，
	 * 否則白名單裡的使用者看得到列表、卻打不開任何一筆。只在判斷「目前這個請求」時才這樣對應。
	 *
	 * @param array<int, string> $visible_slugs 已正規化的白名單。
	 */
	private static function whitelist_contains( array $visible_slugs, string $slug ): bool {
		if ( in_array( $slug, $visible_slugs, true ) ) {
			return true;
		}
		foreach ( self::request_owner_slugs( $slug ) as $owner ) {
			if ( in_array( $owner, $visible_slugs, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.11.0：page_access_decision() 判斷參數裡的分類列表頁時，可見清單對應的擁有者（[ 'edit-tags.php' => 那一頁的
	 * 分類選單寫法 ]）。設了就照它、不讀目前這個請求；null＝照目前請求（1.10.0 的行為）。
	 *
	 * @var array<string, array<int,string>>|null
	 */
	private static ?array $owner_override = null;

	/**
	 * 目前請求若是沒有選單項的編輯畫面，回傳它所屬的選單 slug（可能有多種寫法）。
	 * v1.11.0：判斷 url_allows() 參數裡的分類列表頁時（owner_override），照那一頁算，不看目前這個請求。
	 *
	 * @return array<int, string>
	 */
	private static function request_owner_slugs( string $slug ): array {
		if ( null !== self::$owner_override ) {
			return self::$owner_override[ $slug ] ?? [];
		}
		global $pagenow;
		if ( ! is_string( $pagenow ) || $slug !== $pagenow ) {
			return [];
		}

		if ( 'post.php' === $slug ) {
			$post_id   = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : ( isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0 );
			$post_type = $post_id > 0 ? (string) get_post_type( $post_id ) : '';
			if ( '' === $post_type ) {
				return [];
			}
			if ( 'attachment' === $post_type ) {
				return [ 'upload.php' ];
			}
			return [ 'post' === $post_type ? 'edit.php' : 'edit.php?post_type=' . $post_type ];
		}

		if ( 'term.php' === $slug || 'edit-tags.php' === $slug ) {
			return self::taxonomy_owner_keys( self::requested_taxonomy_page() ); // v1.14.0：編輯一筆分類的畫面跟分類列表同一套。
		}

		if ( 'async-upload.php' === $slug || 'media-upload.php' === $slug ) {
			return [ 'upload.php', 'media-new.php' ];
		}

		return [];
	}

	/**
	 * v1.5.1：admin.php?page=X（後面可以接其他參數：導覽列、移到主選單的頁面）的 X；其他寫法回空字串。
	 * 跟 YS CART 核心判斷受保護頁面時一樣，看網址指向的那一頁。
	 */
	private static function admin_page_of( string $slug ): string {
		$decoded = wp_specialchars_decode( trim( $slug ) );
		return 1 === preg_match( '/^admin\.php\?page=([^&#=]+)/', $decoded, $m ) ? self::normalize_admin_slug( $m[1] ) : '';
	}

	/**
	 * 本外掛的頁面，以及 YS CART 的頁面（v1.5.1；跟 YS CART 核心的命名空間相同，沒裝 YS CART 時也照這個判斷）。
	 */
	private static function is_ys_cart_namespace_slug( string $slug ): bool {
		return 'ys-admin-menu' === $slug
			|| str_starts_with( $slug, 'ys-admin-menu-' )
			|| 'ys-cart' === $slug
			|| str_starts_with( $slug, 'ys-cart-' )
			|| str_starts_with( $slug, 'ys-ec-' )
			|| str_starts_with( $slug, 'ys-provider-' );
	}

	/**
	 * @return array<int,string>
	 */
	private static function external_admin_slugs(): array {
		return self::normalize_slug_list_for_match(
			(array) apply_filters( 'ys_admin_menu_external_admin_pages', [] )
		);
	}

	/**
	 * 非管理員的側欄：本外掛原本的規則（current_user_can_access_admin_slug() 去掉 access 的部分：僅限本人、隱藏、角色、
	 * 白名單、「僅允許存取受保護的管理選單」）。
	 * v1.7.0：access 一律交給 apply_access_rules()（每個帳號都套）：被拿掉的項目設定頁照樣列得出來；只藏選單的目前這一頁
	 * 留到輸出前才拿掉（WordPress 在 admin_menu 之後靠那一列找回外掛頁的上層）；同一項不用判斷兩次。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function filter_menus_by_current_access( array $config, int $user_id ): void {
		global $menu, $submenu;

		$allows = static function ( string $slug, ?string $parent ) use ( $config, $user_id ): bool {
			$key = self::normalize_admin_slug( $slug );
			return '' === $key || self::access_decision( $key, $config, $user_id, $parent );
		};

		if ( is_array( $menu ) ) {
			foreach ( $menu as $position => $menu_item ) {
				if ( ! is_array( $menu_item ) ) {
					continue;
				}
				$slug = isset( $menu_item[2] ) ? (string) $menu_item[2] : '';
				if ( '' !== $slug && ! $allows( $slug, null ) ) {
					unset( $menu[ $position ] );
				}
			}
		}

		if ( is_array( $submenu ) ) {
			foreach ( $submenu as $parent => $rows ) {
				if ( ! is_array( $rows ) ) {
					continue;
				}
				foreach ( $rows as $idx => $sub ) {
					if ( ! is_array( $sub ) ) {
						continue;
					}
					$slug = isset( $sub[2] ) ? (string) $sub[2] : '';
					if ( '' !== $slug && ! $allows( $slug, (string) $parent ) ) {
						unset( $submenu[ $parent ][ $idx ] );
					}
				}
			}
		}
	}

	/**
	 * 查某 slug 是否被設為「僅限本人」，回傳綁定的 user id（0＝未設定）。
	 */
	private static function self_only_uid_for_slug( string $slug, array $config ): int {
		$slug = self::normalize_admin_slug( $slug );
		foreach ( [ 'wp_native', 'ys_cart' ] as $section ) {
			$items = self::rule_rows_of( $slug, $config, $section );
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['slug'] ) ) {
					continue;
				}
				if ( self::normalize_admin_slug( (string) $item['slug'] ) === $slug ) {
					return (int) ( $item['self_only_uid'] ?? 0 );
				}
			}
		}
		return 0;
	}

	/**
	 * 套用「僅限本人」：綁定特定帳號的選單，從非綁定帳號（含其他 super-admin）的 sidebar 移除。
	 */
	private static function apply_self_only_filter( array $config, int $current_user_id ): void {
		global $menu, $submenu;

		$map = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $section ) {
			$items = self::rule_rows( $config, $section );
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['slug'] ) ) {
					continue;
				}
				$uid = (int) ( $item['self_only_uid'] ?? 0 );
				if ( $uid > 0 ) {
					$map[ self::normalize_admin_slug( (string) $item['slug'] ) ] = $uid;
				}
			}
		}
		if ( empty( $map ) ) {
			return;
		}

		// v1.5.0：導覽列（admin.php?page=<YS CART 頁面>&…）在 V3 上也看它指向的那一頁有沒有綁定別人（nav_target()）。
		$bound_elsewhere = static function ( string $slug, ?string $parent = null ) use ( $map, $current_user_id ): bool {
			if ( isset( $map[ $slug ] ) && $map[ $slug ] !== $current_user_id ) {
				return true;
			}
			$target = self::nav_target( $slug, $parent );
			return $target !== $slug && isset( $map[ $target ] ) && $map[ $target ] !== $current_user_id;
		};

		if ( is_array( $menu ) ) {
			foreach ( $menu as $position => $menu_item ) {
				if ( ! is_array( $menu_item ) ) {
					continue;
				}
				$slug = self::normalize_admin_slug( (string) ( $menu_item[2] ?? '' ) );
				if ( $bound_elsewhere( $slug ) ) {
					unset( $menu[ $position ] );
				}
			}
		}
		if ( is_array( $submenu ) ) {
			foreach ( $submenu as $parent => $rows ) {
				if ( ! is_array( $rows ) ) {
					continue;
				}
				foreach ( $rows as $idx => $sub ) {
					if ( ! is_array( $sub ) ) {
						continue;
					}
					$slug = self::normalize_admin_slug( (string) ( $sub[2] ?? '' ) );
					if ( $bound_elsewhere( $slug, (string) $parent ) ) {
						unset( $submenu[ $parent ][ $idx ] );
					}
				}
			}
		}
	}

	/**
	 * 「僅允許存取受保護的管理選單」額外放行的頁面：本外掛的首頁與兩個 filter 指定的頁面。
	 * v1.5.1：不再收「全部選單」分頁存過的列（那張表存的是整個側欄，收進來就幾乎每一頁都放行）。
	 *
	 * @return array<string,bool>
	 */
	private static function ys_cart_admin_slug_map(): array {
		$slugs = [ 'ys-admin-menu' ];

		$slugs = array_merge(
			$slugs,
			array_filter(
				array_map(
					static fn( $value ): string => self::normalize_admin_slug( (string) $value ),
					(array) apply_filters( 'ys_admin_menu_extra_admin_slugs', [] )
				)
			)
		);
		$slugs = array_merge( $slugs, self::external_admin_slugs() );

		$map = [];
		foreach ( $slugs as $slug ) {
			$slug = self::normalize_admin_slug( (string) $slug );
			if ( '' !== $slug ) {
				$map[ $slug ] = true;
			}
		}

		return $map;
	}

	/**
	 * @param array<int,mixed> $slugs
	 * @return array<int,string>
	 */
	private static function normalize_slug_list_for_match( array $slugs ): array {
		$out = [];
		foreach ( $slugs as $slug ) {
			$slug = self::normalize_admin_slug( (string) $slug );
			if ( '' !== $slug ) {
				$out[] = $slug;
			}
		}

		return array_values( array_unique( $out ) );
	}

	private static function normalize_admin_slug( string $slug ): string {
		return self::slug_key( $slug );
	}

	/** v1.5.1：slug_key() 的結果（同一個請求裡同一個字串會算很多次）。 */
	private static array $key_cache = [];

	/**
	 * v1.5.1：比對「存下的 slug」與「側欄上實際的 slug」用的鍵。
	 *
	 * - 存檔時 slug 經過 sanitize_text_field()，WordPress 會把 %xx 這種百分比編碼整段拿掉，舊存檔就是這個樣子。
	 *   實際的 slug 經過同一個函式就對得上，不用重存；sanitize_text_field() 對清過的字串不會再改，存下的鍵就是它自己。
	 * - customize.php 的 return 參數是 WordPress 依「目前這一頁」加上的，每一頁都不一樣：只留參數名、不比值。
	 *   直接開 customize.php 的請求鍵是 customize.php（不帶參數），跟「自訂」那一列的鍵不同，直連守門照舊。
	 * - 帶 %xx 的網址、customize.php 的連結與帶 &amp; 的 slug 先還原 HTML 實體（設定頁存下的是瀏覽器還原過的字串）。
	 *   帶 &amp; 的是 v1.11.0 起：自訂文章類型的分類子選單在側欄上是 edit-tags.php?taxonomy=X&amp;post_type=Y，設定頁存下的是
	 *   &post_type=Y，1.4.0～1.10.0 兩邊對不上（側欄藏不掉、表格看不到已存的設定、下一次存檔就被洗掉）。其他 slug 不還原。
	 *
	 * 什麼時候用鍵：原字串對得上的列一律照原字串（跟 1.5.0 完全一樣）；只有「存檔時會被改掉」的實際 slug
	 * （slug_is_altered()）原字串對不上，才改用鍵。權限判斷（current_user_can_access_admin_slug() 這一系列）
	 * 從 1.4.0 起就是兩邊都正規化再比，這裡只是讓 customize.php 的 return 也不比。
	 */
	public static function slug_key( string $slug ): string {
		if ( isset( self::$key_cache[ $slug ] ) ) {
			return self::$key_cache[ $slug ];
		}
		$key = trim( $slug );
		if ( '' !== $key ) {
			// 帶 %xx 的網址、customize.php 的連結、帶 &amp; 的 slug（自訂文章類型的分類子選單）：設定頁從表格（data-slug）讀回
			// slug 時，瀏覽器已經把 HTML 實體還原（&#038;、&amp; 變成 &，例如「頁首」「背景」的 &#038;autofocus），存下的是還原過的；
			// 比對時這邊也還原。
			if ( ( self::is_customize_link( $key ) || false !== strpos( $key, '&amp;' ) || 1 === preg_match( '/%[0-9a-f]{2}/i', $key ) ) && function_exists( 'wp_specialchars_decode' ) ) {
				$key = (string) wp_specialchars_decode( $key );
			}
			if ( self::is_customize_link( $key ) ) {
				$key = (string) preg_replace( '/([?&;])return=[^&]*/', '$1return=', $key );
			}
			$key = function_exists( 'sanitize_text_field' )
				? (string) sanitize_text_field( $key )
				: ( preg_replace( '/[^\w.\-?=&:\/]/', '', $key ) ?: '' );
		}
		if ( count( self::$key_cache ) >= 5000 ) {
			self::$key_cache = [];
		}
		self::$key_cache[ $slug ] = $key;
		return $key;
	}

	/** v1.5.1：customize.php 帶參數的連結（「自訂」「頁首」「背景」；複製到主選單的 ./customize.php?… 也算）。 */
	private static function is_customize_link( string $slug ): bool {
		return 1 === preg_match( '#^(?:\./)?customize\.php\?#', trim( $slug ) );
	}

	/**
	 * v1.5.1：這個實際的 slug 存檔時會不會被改掉（帶 %xx、前後空白、customize.php 的 return…；v1.11.0 起帶 &amp; 的也算）。
	 * 會被改掉的，存下的設定跟它的原字串永遠對不上，只能用鍵對。
	 */
	public static function slug_is_altered( string $slug ): bool {
		return '' !== $slug && self::slug_key( $slug ) !== $slug;
	}

	/**
	 * v1.5.1：在一串側欄列（$menu，或 $submenu 的某個上層）裡找存下的 slug 對到的列。
	 *   - 有原字串完全相同的列：就是它們（跟 1.5.0 一樣）。
	 *   - 一列都沒有：找「存檔時會被改掉」、鍵又相同的列（網址帶 %xx 的子選單、「自訂」）。
	 *
	 * @param array<int|string, mixed> $rows
	 * @return array<int, int|string> 對到的列在陣列裡的鍵（依陣列順序）。
	 */
	private static function matching_rows( array $rows, string $stored ): array {
		$exact = [];
		$keyed = [];
		$want  = self::slug_key( $stored );
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$raw = (string) ( $row[2] ?? '' );
			if ( '' === $raw ) {
				continue;
			}
			if ( $raw === $stored ) {
				$exact[] = $i;
			} elseif ( '' !== $want && self::slug_is_altered( $raw ) && self::slug_key( $raw ) === $want ) {
				$keyed[] = $i;
			}
		}
		return [] !== $exact ? $exact : $keyed;
	}

	/**
	 * v1.5.1：存下的上層 slug 對到的實際 $submenu 鍵：原字串有就用它，沒有才找鍵相同、存檔時會被改掉的上層。
	 *
	 * v1.13.0：這個帳號進不了上層本身、WordPress 換過代稱的（replaced_parent()），用換成的那一個：子選單的名稱、順序、移到主選單、
	 * 分組標題都跟設定頁一樣。
	 */
	private static function submenu_parent( string $parent ): ?string {
		global $submenu;
		if ( '' === $parent || ! is_array( $submenu ) ) {
			return null;
		}
		if ( isset( $submenu[ $parent ] ) ) {
			return $parent;
		}
		$now = self::replaced_parent( $parent );
		if ( '' !== $now && isset( $submenu[ $now ] ) ) {
			return $now;
		}
		$want = self::slug_key( $parent );
		if ( '' === $want ) {
			return null;
		}
		foreach ( array_keys( $submenu ) as $p ) {
			$p = (string) $p;
			if ( self::slug_is_altered( $p ) && self::slug_key( $p ) === $want ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * v1.13.0：這個帳號進不了某個頂層選單本身時，WordPress 把那個選單換成底下第一個進得去的子選單（沒有使用者清單權限的帳號，
	 * 「使用者」users.php 換成「個人資料」profile.php），記在 $_wp_real_parent_file。回傳換成的那一個；沒有換過回空字串。
	 *
	 * 同一個變數也有 WordPress 固定記的舊網址對照（post-new.php => edit.php；看得到使用者清單的帳號還有 profile.php => users.php），
	 * 那不是換代稱：會換代稱的只有 WordPress 自己在 admin_menu 之前登記的頂層選單（CORE_TOP_SLUGS 與自訂文章類型）。
	 */
	private static function replaced_parent( string $parent ): string {
		global $_wp_real_parent_file;
		$now    = is_array( $_wp_real_parent_file ?? null ) ? ( $_wp_real_parent_file[ $parent ] ?? '' ) : '';
		$is_top = isset( self::CORE_TOP_SLUGS[ $parent ] ) ? 'profile.php' !== $parent : str_starts_with( $parent, 'edit.php?post_type=' );
		return $is_top && is_string( $now ) && $now !== $parent ? $now : '';
	}

	/** v1.13.0：側欄上換過代稱的頂層選單，原本是哪一個（replaced_parent() 反過來查）；沒有換過回空字串。 */
	public static function original_parent( string $now ): string {
		global $_wp_real_parent_file;
		foreach ( '' !== $now && is_array( $_wp_real_parent_file ?? null ) ? array_keys( $_wp_real_parent_file ) : [] as $was ) {
			if ( self::replaced_parent( (string) $was ) === $now ) {
				return (string) $was;
			}
		}
		return '';
	}

	/**
	 * v1.13.0：加在側欄最後面，回傳用的鍵。
	 *
	 * 別的外掛把選單登記在最大的位置（PHP_INT_MAX）時，PHP 排不出下一個鍵，$menu[] 會丟例外、整個後台打不開；改用排在它後面的字串鍵。
	 *
	 * @param array<int, mixed> $entry 頂層選單項。
	 * @return int|string
	 */
	private static function append_menu_entry( array $entry ) {
		global $menu;
		try {
			$menu[] = $entry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			return array_key_last( $menu );
		} catch ( \Error $e ) {
			$n = 1;
			while ( isset( $menu[ PHP_INT_MAX . '.' . $n ] ) ) {
				++$n;
			}
			$menu[ PHP_INT_MAX . '.' . $n ] = $entry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 同上。
			return PHP_INT_MAX . '.' . $n;
		}
	}

	/** v1.5.1：copy_row_keys() 的結果（同一份 top_copies 只算一次）。 */
	private static array $copy_keys_cache = [];

	/**
	 * v1.5.1：「複製到主選單」的複製項在主選單分頁那一列（slug＝copy_menu_key()）的鍵。
	 *
	 * 這些列只管複製項（insert_top_level_copies()、copy_allows() 另外讀），不參與其他選單的權限判斷：外部網址的複製項代稱就是
	 * 網址本身，跟原子選單同一個字串，不排除的話複製項的角色、隱藏、僅限本人會一起套到原子選單（1.3.0 起）。
	 * ./ 開頭的代稱本來就對不到任何選單，排除了也一樣。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,bool>
	 */
	private static function copy_row_keys( array $config ): array {
		$copies = $config['top_copies']['items'] ?? [];
		if ( empty( $copies ) || ! is_array( $copies ) ) {
			return [];
		}
		$sig = md5( serialize( $copies ) );
		if ( isset( self::$copy_keys_cache[ $sig ] ) ) {
			return self::$copy_keys_cache[ $sig ];
		}
		$out = [];
		foreach ( $copies as $copy ) {
			if ( ! is_array( $copy ) ) {
				continue;
			}
			$key = self::slug_key( self::copy_menu_key( (string) ( $copy['slug'] ?? '' ), (string) ( $copy['parent_slug'] ?? '' ) ) );
			if ( '' !== $key ) {
				$out[ $key ] = true;
			}
		}
		if ( count( self::$copy_keys_cache ) >= 50 ) {
			self::$copy_keys_cache = [];
		}
		self::$copy_keys_cache[ $sig ] = $out;
		return $out;
	}

	/**
	 * v1.5.1：隱藏、角色、僅限本人要看的設定列：主選單分頁拿掉複製項自己的那幾列（copy_row_keys()）。
	 * 側欄的角色與隱藏過濾、權限判斷、僅限本人、sidebar_allows() 都讀這一份。外部網址的複製項代稱就是網址本身，
	 * 同網址的頂層選單分不出哪一列是誰的，這幾列一律算複製項的，只在插入複製項時用（insert_top_level_copies()）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int|string, mixed>
	 */
	private static function rule_rows( array $config, string $tab ): array {
		$items = $config[ $tab ]['items'] ?? [];
		if ( ! is_array( $items ) ) {
			return [];
		}
		if ( 'wp_native' !== $tab ) {
			return $items;
		}
		$copy_keys = self::copy_row_keys( $config );
		if ( [] === $copy_keys ) {
			return $items;
		}
		return array_filter(
			$items,
			static fn( $row ): bool => ! ( is_array( $row ) && empty( $row['separator'] ) && isset( $copy_keys[ self::slug_key( (string) ( $row['slug'] ?? '' ) ) ] ) )
		);
	}

	/**
	 * v1.5.1：存了「移到主選單」、但因為是外部網址而留在原位的子選單（promote_submenus_to_top() 不移），對到「主選單」分頁替
	 * 移上去的那一項存的列：wp_native 裡鍵＝slug_key( promoted_menu_url( 存下的 slug, 存下的上層 ) ) 的每一列。
	 * 鍵：子選單的鍵 + "\0" + 上層的鍵（都用存下的字串算，網址帶 %xx 的舊設定也對得上側欄上的實際 slug）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string, array<int, array<string,mixed>>>
	 */
	private static function kept_promote_rows( array $config ): array {
		$native = [];
		foreach ( (array) ( $config['wp_native']['items'] ?? [] ) as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) ) {
				$native[ self::slug_key( (string) $row['slug'] ) ][] = $row;
			}
		}
		if ( [] === $native ) {
			return [];
		}
		$out = [];
		foreach ( (array) ( $config['ys_cart']['items'] ?? [] ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['promote_to_top'] ) || 'sub' !== (string) ( $item['level'] ?? 'top' ) ) {
				continue;
			}
			$slug   = (string) ( $item['slug'] ?? '' );
			$parent = (string) ( $item['parent_slug'] ?? '' );
			if ( '' === $slug || ! self::is_external_url( $slug ) ) {
				continue;
			}
			$rows = $native[ self::slug_key( self::promoted_menu_url( $slug, $parent ) ) ] ?? [];
			if ( [] !== $rows ) {
				$k         = self::slug_key( $slug ) . "\0" . self::slug_key( $parent );
				$out[ $k ] = array_merge( $out[ $k ] ?? [], $rows );
			}
		}
		return $out;
	}

	/**
	 * v1.5.1：「主選單」分頁那一列擋不擋這個帳號（跟 1.5.0 移上去的那一項一樣：僅限本人綁給別人時連 super-admin 都擋；
	 * 隱藏與角色只擋 super-admin 以外的帳號）。
	 *
	 * @param array<string,mixed> $row
	 * @param array<int,string>   $user_roles
	 */
	private static function promote_row_denies( array $row, int $user_id, array $user_roles, bool $is_super ): bool {
		$bound = (int) ( $row['self_only_uid'] ?? 0 );
		if ( $bound > 0 && $bound !== $user_id ) {
			return true;
		}
		// v1.7.0：那一列的 access。v1.12.0：那一列的 access_also 每一條也要過（row_accesses()）。
		foreach ( self::row_accesses( $row ) as $access ) {
			if ( ! self::access_allows( $access, $user_id, $user_roles, $is_super ) ) {
				return true;
			}
		}
		if ( $is_super ) {
			return false;
		}
		if ( ! empty( $row['hide'] ) ) {
			return true;
		}
		$allowed = array_values( array_filter( array_map( 'sanitize_key', (array) ( $row['roles'] ?? [] ) ) ) );
		return ! empty( $allowed ) && empty( array_intersect( $user_roles, $allowed ) );
	}

	/**
	 * v1.5.1：留在原位的外部網址子選單，被「主選單」分頁那一列擋的帳號從側欄拿掉（kept_promote_rows()）。
	 *
	 * @param array<string,mixed> $config
	 * @param array<int,string>   $user_roles
	 */
	private static function apply_kept_promote_rows( array $config, int $user_id, array $user_roles ): void {
		global $submenu;
		$kept = self::kept_promote_rows( $config );
		if ( [] === $kept || ! is_array( $submenu ) ) {
			return;
		}
		$is_super = self::person_is_admin( $user_id );
		foreach ( $submenu as $parent => $rows ) {
			if ( ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $idx => $sub ) {
				if ( ! is_array( $sub ) ) {
					continue;
				}
				foreach ( $kept[ self::slug_key( (string) ( $sub[2] ?? '' ) ) . "\0" . self::slug_key( (string) $parent ) ] ?? [] as $row ) {
					if ( self::promote_row_denies( $row, $user_id, $user_roles, $is_super ) ) {
						unset( $submenu[ $parent ][ $idx ] );
						break;
					}
				}
			}
		}
	}

	/**
	 * v1.5.1：一串 slug 換成鍵的對照表（鍵 => true）；空字串不收。
	 *
	 * @param array<int, mixed> $slugs
	 * @return array<string, bool>
	 */
	private static function key_set( array $slugs ): array {
		$out = [];
		foreach ( $slugs as $slug ) {
			$key = is_scalar( $slug ) ? self::slug_key( (string) $slug ) : '';
			if ( '' !== $key ) {
				$out[ $key ] = true;
			}
		}
		return $out;
	}

	private static function apply_hide_flags( array $config ): void {
		global $menu, $submenu;

		// 收集所有 hide=true 的 slug（v1.5.1：另收一份鍵，給存檔時會被改掉的實際 slug 用：網址帶 %xx、「自訂」；
		// v1.11.0：自訂文章類型的分類子選單 &amp;post_type=）
		$hidden_top = [];
		$hidden_sub = []; // [ slug => true ]
		$top_keys   = [];
		$sub_keys   = [];

		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			// v1.5.1：外部網址複製項自己的那一列只管複製項（rule_rows()；複製項的隱藏在插入時另外判斷）。
			$items = self::rule_rows( $config, $tab );
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['hide'] ) ) {
					continue;
				}
				$slug  = (string) ( $item['slug'] ?? '' );
				$level = (string) ( $item['level'] ?? 'top' );
				if ( '' === $slug ) {
					continue;
				}
				$key = self::slug_key( $slug );
				if ( 'sub' === $level ) {
					$hidden_sub[ $slug ] = true;
					if ( '' !== $key ) {
						$sub_keys[ $key ] = true;
					}
				} else {
					$hidden_top[ $slug ] = true;
					if ( '' !== $key ) {
						$top_keys[ $key ] = true;
					}
				}
			}
		}

		if ( empty( $hidden_top ) && empty( $hidden_sub ) ) {
			return;
		}

		$hidden = static function ( string $slug, array $exact, array $keys ): bool {
			if ( '' === $slug ) {
				return false;
			}
			return isset( $exact[ $slug ] ) || ( self::slug_is_altered( $slug ) && isset( $keys[ self::slug_key( $slug ) ] ) );
		};

		// Top-level：從 $menu 移除
		if ( ! empty( $hidden_top ) && is_array( $menu ) ) {
			foreach ( $menu as $position => $menu_item ) {
				if ( ! is_array( $menu_item ) ) {
					continue;
				}
				$slug = isset( $menu_item[2] ) ? (string) $menu_item[2] : '';
				if ( $hidden( $slug, $hidden_top, $top_keys ) ) {
					unset( $menu[ $position ] );
				}
			}
		}

		// Sub-page：從 $submenu[parent] 移除
		if ( ! empty( $hidden_sub ) && is_array( $submenu ) ) {
			foreach ( $submenu as $parent => $rows ) {
				if ( ! is_array( $rows ) ) {
					continue;
				}
				foreach ( $rows as $idx => $sub ) {
					if ( ! is_array( $sub ) ) {
						continue;
					}
					$sub_slug = isset( $sub[2] ) ? (string) $sub[2] : '';
					if ( $hidden( $sub_slug, $hidden_sub, $sub_keys ) ) {
						unset( $submenu[ $parent ][ $idx ] );
					}
				}
			}
		}
	}

	/**
	 * v2.39.0：擋直接 URL 訪問 hidden / non-whitelisted pages
	 *
	 * Hooked on admin_init（最前面由 guard_before_others() 先呼叫一次）。super-admin / REST / cron / WP-CLI 自動 bypass。
	 *
	 * 三層檢查（順序執行）：
	 *   1. user_overrides.items.hide_ys_cart=true → 擋所有 ys-* 開頭 slug
	 *   2. user_overrides.items.visible_slugs 非空（白名單模式）→ 不在白名單就擋
	 *   3. wp_native/ys_cart items.hide=true → 該 slug 直接 404
	 */
	public static function guard_hidden_pages(): void {
		// REST / cron / WP-CLI bypass — 完全不影響非 admin context
		global $pagenow;
		$form_of_page = 'admin-post.php' === $pagenow && self::url_names_page();
		if ( ( wp_doing_ajax() || wp_doing_cron() ) && ! self::loads_admin_page() && ! $form_of_page ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		// admin-post.php 是表單處理端點、不是頁面：由各外掛自己的 capability 與 nonce 檢查把關。
		if ( 'admin-post.php' === $pagenow && ! $form_of_page ) {
			return;
		}

		self::$moves_site = null;
		$page             = self::denied_page( self::get_config() );
		if ( null !== $page ) {
			self::deny_access( $page );
		}
	}

	/**
	 * v1.15.0：這次請求要判斷的頁面（current_guard_pages()）裡，第一個擋目前帳號的；都放行是 null。
	 * 搬家前的試算把每個網址擺成真的請求再問這一支，結果才會跟 guard_hidden_pages() 一樣。
	 *
	 * @internal 不是給其他外掛的介面。
	 * @param array<string,mixed>    $config
	 * @param array<int,string>|null $pages v1.15.0：只看這幾頁；null＝照 current_guard_pages()。
	 */
	public static function denied_page( array $config, ?array $pages = null ): ?string {
		$user_id  = get_current_user_id();
		$is_super = self::preview_table( 'super', [ $user_id ], static fn(): bool => current_user_can( 'manage_network' ) || is_super_admin() );
		// v1.12.0：這次請求的參數（帶參數網址的子集規則用；只用來挑要多套用哪幾條擋的規則，不寫資料）。
		$request = [
			'get'  => (array) wp_unslash( $_GET ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定要比對哪幾條規則。
			'post' => (array) wp_unslash( $_POST ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 同上。
		];
		foreach ( $pages ?? self::current_guard_pages( $config ) as $page ) {
			if ( ! self::page_access_decision( $page, $config, $user_id, $is_super, $request ) ) {
				return $page;
			}
		}
		return null;
	}

	/**
	 * v1.14.0：admin_init 一開始就判斷，排在其他外掛的處理前面。WordPress 這時已經確認登入、算好這次是哪一頁、建好選單（本外掛的規則也套完了）。
	 * 原本的時間（10）再判斷一次：有的外掛會在中間換掉這次要開的頁。
	 *
	 * 登入後會到的地方（控制台、個人資料）只是打開、沒有帶任何參數時，照舊等到原本的時間：有的外掛在這之前把會員送到前台。
	 */
	public static function guard_before_others(): void {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- 只看有沒有帶參數。
		if ( in_array( $pagenow, [ 'index.php', 'profile.php' ], true ) && [] === $_GET && [] === $_POST && 'GET' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			return;
		}
		self::guard_hidden_pages();
	}

	/** v1.15.0：選單還沒建好（guard_before_init() 判斷時）：要等選單、或等其他外掛登記完才知道的規則先不算。 */
	private static bool $before_menu = false;

	/**
	 * v1.15.0：init 一開始先看一次。有的外掛在 init、wp_loaded 就處理表單（例：WooCommerce 的設定），等到 admin_init 已經存好了。
	 * 只看寫明是哪一頁（page）的後台請求，而且只擋現在就能確定的（surely_denied_page()）；其他的照舊等 admin_init。
	 * page 寫在表單裡的也看：有的外掛照它決定要不要存檔。表單裡的 page 可能是別的意思，所以只看設定裡有的頁。
	 *
	 * 只是打開一頁時照舊等 admin_init：有的外掛在那之前把舊的頁轉到新的頁。
	 */
	public static function guard_before_init(): void {
		global $pagenow;
		$in_form = self::names_page( $_POST['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 只看有沒有寫。
		if ( ! is_admin() || ( ! $in_form && ( ! self::url_names_page() || self::only_opens_page() ) ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		// 後台頁面都由 admin.php 載入，這時已經知道是哪一種後台；另外三支自己載入 WordPress。其他外掛自己的檔案不會走到 admin_init，不看。
		if ( ! is_blog_admin() && ! is_network_admin() && ! is_user_admin() && ! in_array( $pagenow, [ 'admin-ajax.php', 'admin-post.php', 'async-upload.php' ], true ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- names_page() 看過是文字；只拿來比對設定。
		$page = self::url_names_page() ? self::surely_denied_page( (string) wp_unslash( $_GET['page'] ), self::get_config(), 'admin-ajax.php' === $pagenow ) : null;
		if ( null === $page && $in_form ) {
			$page = self::surely_denied_page( (string) wp_unslash( $_POST['page'] ), self::get_config(), true );
		}
		// phpcs:enable
		if ( null !== $page ) {
			self::deny_access( $page );
		}
	}

	/** v1.15.0：只是打開一頁：GET，網址上除了頁面、文章類型、分頁與區段沒有別的。 */
	private static function only_opens_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- 只看有沒有帶參數。
		return [] === $_POST && [] === array_diff( array_keys( $_GET ), [ 'page', 'post_type', 'tab', 'section' ] )
			&& in_array( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), [ 'GET', 'HEAD' ], true );
	}

	/**
	 * v1.15.0：這次請求寫的那一頁（$page），選單還沒建好就能確定會擋目前帳號的；不擋或還不能確定是 null。
	 *   - 設定裡有這一頁：之後載入哪一頁，loaded_pages() 都會算它。
	 *   - 設定裡沒有、也沒有名稱只差 .php 的：之後載入哪一頁都是「設定裡沒有的頁」，結果一樣（可見清單）。本外掛自己的頁有例外，不算。
	 *
	 * @param array<string,mixed> $config
	 * @param bool                $listed_only 只看設定裡有的頁（背景請求與表單裡的 page 可能是別的意思）。
	 */
	private static function surely_denied_page( string $page, array $config, bool $listed_only ): ?string {
		$key = self::normalize_admin_slug( $page );
		if ( '' === $key || plugin_basename( $page ) !== $page || false !== strpbrk( $page, '?&#' ) || ! self::is_plugin_page( $key ) ) {
			return null;
		}
		$known = self::configured_pages( $config );
		if ( ! in_array( $key, $known, true ) && ( $listed_only || self::is_own_page( self::page_name( $key ) ) || [] !== self::same_name( $known, $key ) ) ) {
			return null;
		}
		self::$before_menu = true;
		try {
			return self::denied_page( $config, [ $key ] );
		} finally {
			self::$before_menu = false;
		}
	}

	/** v1.15.0：這個代稱是外掛頁，不是跟 wp-admin 底下的檔案同名的。 */
	private static function is_plugin_page( string $slug ): bool {
		return ! ( str_ends_with( $slug, '.php' ) && false === strpos( $slug, '/' ) && is_file( ABSPATH . 'wp-admin/' . $slug ) );
	}

	/** v1.14.0：已經登入，而且網址的 page 寫的是後台頁面的代稱（只有數字的是第幾頁，不算）。 */
	private static function url_names_page(): bool {
		return self::names_page( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 只看有沒有寫。
	}

	/**
	 * v1.15.0：url_names_page() 的判斷，網址與表單裡的 page 都用這一支。
	 *
	 * @param mixed $page
	 */
	private static function names_page( $page ): bool {
		return is_string( $page ) && '' !== $page && ! ctype_digit( $page ) && get_current_user_id() > 0;
	}

	/** v1.14.0：這次請求是不是在載入後台頁面（已經建好後台選單；admin-ajax.php 與上傳檔案不是）。 */
	private static function loads_admin_page(): bool {
		global $pagenow, $menu;
		return is_array( $menu ?? null ) && 'admin-ajax.php' !== $pagenow && ( 'async-upload.php' !== $pagenow || isset( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有帶
	}

	/**
	 * v1.14.0：guard_hidden_pages() 要判斷的頁面，照 WordPress 找頁面的方式（可能不只一個，每一個都要過）：
	 *   - 外掛頁：這次會載入的那一頁（loaded_pages()）。
	 *   - 文章列表（edit.php）：WordPress 會用到的文章類型（$typenow 與網址上的 post_type）。
	 *   - 其他頁：current_guard_page()。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int,string>
	 */
	private static function current_guard_pages( array $config ): array {
		global $pagenow, $typenow;
		if ( isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定要比對哪幾條規則。
			return self::loaded_pages( self::requested_plugin_page(), $config, $pagenow . ( empty( $typenow ) ? '' : '?post_type=' . $typenow ) );
		}
		$page = self::current_guard_page();
		if ( 'edit.php' === $pagenow && is_string( $typenow ?? null ) && '' !== $typenow ) {
			return array_values( array_unique( [ $page, 'post' === $typenow ? 'edit.php' : 'edit.php?post_type=' . sanitize_key( $typenow ) ] ) );
		}
		return [ $page ];
	}

	/** v1.14.0：照 WordPress 找頁面的方式換算外掛頁的名稱；登記的代稱與這次請求的都用這一支。 */
	private static function page_name( string $slug ): string {
		return str_replace( '.php', '', $slug );
	}

	/**
	 * v1.14.0：page 參數是 $page 時，WordPress 會載入的外掛頁：登記過、名稱（page_name()）相同的代稱。
	 * 找不到（自己登記的頁不在 $_parent_pages 裡），或找到的都跟 wp-admin 底下的檔案同名（可能只是核心頁的連結）時，也看設定裡的代稱；
	 * 設定裡跟 wp-admin 底下的檔案同名的是核心的頁，不算。都沒有就是 $page 自己。
	 * 同名的不只一頁時，給了 $from（從哪一支檔案開）就只留這次會載入的（pages_on_hook()），沒給就全部都算。
	 * 網址上寫的代稱本身登記過、或設定裡有（核心檔名的不算）時，不管載入哪一頁，它都算。
	 * 代稱帶 &、# 的（X&tab=2），側欄的連結開的是前面那一頁 X，X 也算。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int,string>
	 */
	public static function loaded_pages( string $page, array $config, string $from = '' ): array {
		$key     = self::normalize_admin_slug( $page );
		$parents = $GLOBALS['_parent_pages'] ?? null;
		$pages   = self::registered_as( is_array( $parents ) ? $parents : [], $page );
		if ( count( $pages ) > 1 && '' !== $from ) {
			$pages = self::pages_on_hook( $pages, $page, $from );
		}
		$plugin = [ self::class, 'is_plugin_page' ];
		if ( [] === array_filter( $pages, $plugin ) ) {
			$pages = array_merge( $pages, array_filter( self::same_name( self::configured_pages( $config ), $key ), $plugin ) );
		}
		$pages = array_map( [ self::class, 'normalize_admin_slug' ], $pages ) ?: [ $key ];
		if ( isset( $parents[ $page ] ) || ( self::is_plugin_page( $key ) && in_array( $key, self::configured_pages( $config ), true ) ) ) {
			$pages[] = $key;
		}
		$link  = substr( $page, 0, strcspn( $page, '&#' ) );
		if ( '' !== $link && $link !== $page ) {
			$pages = array_merge( $pages, self::loaded_pages( $link, $config, $from ) );
		}
		return array_values( array_unique( $pages ) );
	}

	/**
	 * v1.14.0：loaded_pages()，但問的是另一個網址（不是目前這次請求）：WordPress 找上層時會看目前的檔名、頁面與文章類型，
	 * 先換成那個網址的，算完放回原本的。
	 *
	 * @param array<string,mixed> $config
	 * @param string              $file      從哪一支檔案開（tools.php、admin.php…）。
	 * @param string              $post_type 網址上的文章類型；沒有就是空字串。
	 * @return array<int,string>
	 */
	public static function loaded_pages_at( string $page, array $config, string $file, string $post_type ): array {
		$ask = [
			'pagenow'     => $file,
			'plugin_page' => $page,
			'typenow'     => $post_type,
			'parent_file' => null,
		];
		$now = [];
		foreach ( $ask as $name => $value ) {
			$now[ $name ]     = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 下面放回。
		}
		try {
			return self::loaded_pages( $page, $config, $file . ( '' === $post_type ? '' : '?post_type=' . $post_type ) );
		} finally {
			foreach ( $now as $name => $value ) {
				$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 放回原本的。
			}
		}
	}

	/** v1.15.0：登記過的頁（$_parent_pages）裡名稱跟 $page 相同的；試算要問幾萬次，照名稱排好一次。 @param array<int|string,mixed> $parents @return array<int,string> */
	private static function registered_as( array $parents, string $page ): array {
		if ( null === self::$preview_tables ) {
			return self::same_name( array_keys( $parents ), $page );
		}
		$make = static function () use ( $parents ): array {
			$out = [];
			foreach ( array_keys( $parents ) as $slug ) {
				$out[ self::page_name( (string) $slug ) ][] = (string) $slug;
			}
			return $out;
		};
		return self::preview_table( 'registered', $parents, $make )[ self::page_name( $page ) ] ?? [];
	}

	/**
	 * v1.14.0：$slugs 裡名稱（page_name()）跟 $page 相同的。
	 *
	 * @param array<int,int|string> $slugs
	 * @return array<int,string>
	 */
	private static function same_name( array $slugs, string $page ): array {
		return array_values( array_filter( array_map( 'strval', $slugs ), static fn( string $slug ): bool => self::page_name( $slug ) === self::page_name( $page ) ) );
	}

	/**
	 * v1.14.0：名稱相同的幾頁（上層不同）裡，從 $from 開 $page 時 WordPress 會載入的：掛勾名跟這次用的那一個一樣的。
	 * 那個掛勾上的函式數跟找到的頁數不一樣時，分不出是哪幾頁的，全部都算。
	 *
	 * @param array<int,string> $slugs 登記過的代稱。
	 * @return array<int,string>
	 */
	private static function pages_on_hook( array $slugs, string $page, string $from ): array {
		if ( ! function_exists( 'get_plugin_page_hookname' ) ) {
			return $slugs;
		}
		$on    = [];
		$count = 0;
		foreach ( [ $from, $page ] as $parent ) { // WordPress 依序試這兩個上層。
			$hook  = get_plugin_page_hookname( $page, $parent );
			$calls = $GLOBALS['wp_filter'][ $hook ]->callbacks ?? null;
			$count = is_array( $calls ) ? array_sum( array_map( 'count', $calls ) ) : 0;
			if ( $count > 0 ) {
				$on = array_values( array_filter( $slugs, static fn( string $slug ): bool => get_plugin_page_hookname( $slug, (string) $GLOBALS['_parent_pages'][ $slug ] ) === $hook ) );
				break;
			}
		}
		return [] !== $on && count( $on ) === $count ? $on : $slugs;
	}

	/**
	 * v1.14.0：設定裡提到的頁面代稱：兩個分頁的列（帶 page 的網址取 page 的值）與使用者覆寫的可見清單。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int,string>
	 */
	private static function configured_pages( array $config ): array {
		return self::preview_table( 'configured', $config, static fn(): array => self::read_configured_pages( $config ) );
	}

	/** v1.15.0：configured_pages() 的本體。 @param array<string,mixed> $config @return array<int,string> */
	private static function read_configured_pages( array $config ): array {
		$slugs = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			$slugs = array_merge( $slugs, array_column( array_filter( (array) ( $config[ $tab ]['items'] ?? [] ), 'is_array' ), 'slug' ) );
		}
		foreach ( (array) ( $config['user_overrides']['items'] ?? [] ) as $uo ) {
			$slugs = array_merge( $slugs, is_array( $uo ) ? array_values( (array) ( $uo['visible_slugs'] ?? [] ) ) : [] );
		}
		$out = [];
		foreach ( array_filter( $slugs, 'is_string' ) as $slug ) {
			$out[] = self::normalize_admin_slug( 1 === preg_match( '/^[a-z0-9_\-]+\.php\?(?:.*&)?page=([^&#]+)/i', str_replace( '&amp;', '&', $slug ), $m ) ? $m[1] : $slug );
		}
		return $out;
	}

	/**
	 * v1.11.0：guard_hidden_pages() 判斷用的頁面：current_admin_request_slug()，只有分類列表頁（edit-tags.php）帶上分類與文章類型
	 * （taxonomy_page_key()；不帶 taxonomy 時跟 WordPress 一樣是標籤 post_tag），那個分類選單的列才擋得到網址。參數跟 1.5.1 起
	 * 可見清單對應分類頁（request_owner_slugs()）讀的一樣。其他頁不變；current_admin_request_slug() 本身不變（高亮照舊用它）。
	 */
	private static function current_guard_page(): string {
		$page = self::current_admin_request_slug();
		return 'edit-tags.php' === $page ? self::requested_taxonomy_page() : $page;
	}

	/** 目前請求的分類與文章類型，寫成分類列表頁的寫法（taxonomy_page_key()）；列表（edit-tags.php）與編輯一筆（term.php）共用。 */
	private static function requested_taxonomy_page(): string {
		$taxonomy  = isset( $_REQUEST['taxonomy'] ) && is_string( $_REQUEST['taxonomy'] ) ? (string) wp_unslash( $_REQUEST['taxonomy'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只決定要比對哪幾列規則，不寫資料；taxonomy_page_key() 會清。
		$post_type = isset( $_REQUEST['post_type'] ) && is_string( $_REQUEST['post_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return self::taxonomy_page_key( $taxonomy, $post_type );
	}

	/**
	 * v1.11.0：分類列表頁判斷用的頁面寫法：edit-tags.php?taxonomy=X，文章類型不是 post 時加 &post_type=Y（跟 edit.php?post_type=Y
	 * 一樣）。側欄上自訂文章類型的分類選單寫成 &amp;post_type=Y，設定頁存的是 &post_type=Y，比對時兩種都認（taxonomy_rule_keys()）。
	 * url_allows() 認這個寫法；以某位使用者試算也用它。
	 * v1.14.0：註冊過的分類名稱照原樣（WordPress 不改它），其他的才清成小寫英數；清完是空的當成標籤。
	 */
	public static function taxonomy_page_key( string $taxonomy, string $post_type = '' ): string {
		$taxonomy  = self::is_taxonomy( $taxonomy ) ? $taxonomy : ( sanitize_key( $taxonomy ) ?: 'post_tag' );
		$post_type = sanitize_key( $post_type );
		return 'edit-tags.php?taxonomy=' . $taxonomy . ( '' !== $post_type && 'post' !== $post_type ? '&post_type=' . $post_type : '' );
	}

	/**
	 * v1.11.0：taxonomy_page_key() 的寫法（&amp; 也認）解析成 [ 分類, 文章類型 ]；不是分類列表頁回 null。
	 *
	 * @return array{0:string,1:string}|null
	 */
	private static function parse_taxonomy_page( string $page ): ?array {
		if ( 1 !== preg_match( '/^edit-tags\.php\?taxonomy=([^&#]+)(?:&(?:amp;)?post_type=([a-z0-9_\-]+))?$/', $page, $m )
			|| ( sanitize_key( $m[1] ) !== $m[1] && ! self::is_taxonomy( $m[1] ) ) ) {
			return null;
		}
		return [ $m[1], (string) ( $m[2] ?? '' ) ];
	}

	/** v1.14.0：有沒有註冊這個名稱的分類（一字不差）；名稱帶 &、# 的寫不進頁面寫法，不算。 */
	private static function is_taxonomy( string $name ): bool {
		return false === strpbrk( $name, '&#' ) && function_exists( 'taxonomy_exists' ) && taxonomy_exists( $name );
	}

	/**
	 * v1.11.0：分類列表頁的寫法（taxonomy_page_key()）在可見清單裡對應的選單：edit-tags.php?taxonomy=X，文章類型
	 * 不是 post 時另加 …&amp;post_type=Y 與 …&post_type=Y。跟 request_owner_slugs() 對目前請求算的一樣，只是照參數裡那一頁算。
	 *
	 * @return array<int,string>
	 */
	private static function taxonomy_owner_keys( string $page ): array {
		$parsed = self::parse_taxonomy_page( $page );
		if ( null === $parsed ) {
			return [];
		}
		[ $taxonomy, $post_type ] = $parsed;
		$owners = [];
		foreach ( self::taxonomy_names( $taxonomy ) as $name ) {
			if ( $name !== $taxonomy && self::is_taxonomy( $name ) ) {
				continue; // 那是另一個分類，勾它不算勾這一個。
			}
			$owners[] = 'edit-tags.php?taxonomy=' . $name;
			if ( '' !== $post_type && 'post' !== $post_type ) {
				$owners[] = 'edit-tags.php?taxonomy=' . $name . '&amp;post_type=' . $post_type;
				$owners[] = 'edit-tags.php?taxonomy=' . $name . '&post_type=' . $post_type;
			}
		}
		return self::normalize_slug_list_for_match( $owners );
	}

	/**
	 * v1.14.0：比對分類選單的列時用的名稱：註冊的原名，加上清成小寫英數的寫法（「不在側欄上的頁面規則」存的是這一種）。
	 *
	 * @return array<int,string>
	 */
	private static function taxonomy_names( string $taxonomy ): array {
		return array_values( array_unique( array_filter( [ $taxonomy, sanitize_key( $taxonomy ) ], 'strlen' ) ) );
	}

	/**
	 * v1.11.0：直接開分類列表頁時，要另外判斷的設定列的鍵（側欄上那個分類選單的 slug 的各種寫法）；不是分類列表頁回 null。
	 *
	 * 網址上的 post_type 只決定 WordPress 把這一頁歸在哪個上層，列出的分類都一樣，所以：
	 *   - 網址對得到側欄上的那一項（不帶 post_type 而且這個分類給文章用；或帶的 post_type 用這個分類）：只看那一項。文章底下的是
	 *     edit-tags.php?taxonomy=X；自訂文章類型底下的是 …&amp;post_type=Y（設定頁存的是 &post_type=Y），兩種都比；這個分類不給文章用時
	 *     不帶 post_type 的寫法也比（側欄上沒有它，比了只會更嚴）。同一個分類給兩種文章類型用時，另一個上層底下那一項的規則不算。
	 *   - 對不到（拿掉 post_type、或帶了不用這個分類的 post_type）：側欄上沒有這個網址，照這個分類每一個選單項的列，任一列擋就擋。
	 *   - 讀不到分類給哪些文章類型用（get_taxonomy() 沒有結果）：看不帶 post_type 的寫法，加上網址帶的 post_type 那一項。
	 *
	 * @return array<int,string>|null
	 */
	private static function taxonomy_rule_keys( string $page ): ?array {
		$parsed = self::parse_taxonomy_page( $page );
		if ( null === $parsed ) {
			return null;
		}
		$keys = [];
		foreach ( self::taxonomy_names( $parsed[0] ) as $name ) {
			$keys = array_merge( $keys, self::taxonomy_keys_of( $name, 'post' === $parsed[1] ? '' : $parsed[1] ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * taxonomy_rule_keys() 對一個分類名稱（照註冊的寫法）的結果。
	 *
	 * @return array<int,string>
	 */
	private static function taxonomy_keys_of( string $taxonomy, string $post_type ): array {
		$base      = 'edit-tags.php?taxonomy=' . $taxonomy;
		$variants  = static fn( string $type ): array => [ $base . '&amp;post_type=' . $type, $base . '&post_type=' . $type ];

		$object = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;
		$types  = null;
		if ( is_object( $object ) && isset( $object->object_type ) && is_array( $object->object_type ) ) {
			$types = array_values( array_filter( array_map( static fn( $t ): string => is_string( $t ) ? sanitize_key( $t ) : '', $object->object_type ) ) );
		}

		if ( null === $types ) {
			$keys = '' === $post_type ? [ $base ] : array_merge( [ $base ], $variants( $post_type ) );
		} else {
			$for_post = in_array( 'post', $types, true );
			$on_menu  = '' === $post_type ? $for_post : in_array( $post_type, $types, true );
			if ( $on_menu ) {
				$keys = '' === $post_type ? [ $base ] : array_merge( $variants( $post_type ), $for_post ? [] : [ $base ] );
			} else {
				$keys = [ $base ];
				foreach ( $types as $type ) {
					if ( 'post' !== $type ) {
						$keys = array_merge( $keys, $variants( $type ) );
					}
				}
				if ( '' !== $post_type ) {
					$keys = array_merge( $keys, $variants( $post_type ) );
				}
			}
		}
		return $keys;
	}

	/**
	 * v1.11.0：一組設定列的鍵（taxonomy_rule_keys()）對這個帳號直接開網址的判斷，任一列擋就擋：僅限本人（綁給別人就擋，管理員也擋）、
	 * 誰看得到（只藏選單的不算；管理員照那一列的設定）、隱藏與角色（管理員不受影響）。跟其他頁面直接開網址時看的一樣；
	 * 使用者覆寫的可見清單不在這裡判斷（照舊看 edit-tags.php）。
	 *
	 * @param array<int,string>   $keys
	 * @param array<string,mixed> $config
	 */
	private static function rule_keys_allow( array $keys, array $config, int $user_id, bool $is_super ): bool {
		foreach ( $keys as $key ) {
			$self_uid = self::self_only_uid_for_slug( $key, $config );
			if ( $self_uid > 0 && $self_uid !== $user_id ) {
				return false;
			}
			if ( $user_id > 0 && self::access_denies( $key, $config, $user_id, true, null, $is_super ) ) {
				return false;
			}
		}
		if ( $is_super || $user_id <= 0 ) {
			return true;
		}
		$roles = self::user_roles_of( $user_id );
		foreach ( $keys as $key ) {
			if ( ! self::passes_item_rules( self::normalize_admin_slug( $key ), $config, $roles ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * guard_hidden_pages() 的判斷本體（v1.5.0 抽出來，讓選單搬家遷移能拿「某一份設定」來判斷；順序與規則不變）：
	 *   1. 「僅限本人」優先於 super-admin bypass：非綁定帳號（含其他 super-admin）直接擋。
	 *   2. super-admin bypass。
	 *   3. 存取判斷（current_user_can_access_admin_slug 的規則）。
	 *   4. Layer 1+2：user_overrides.items[] 該使用者的白名單（visible_slugs）。
	 *   5. Layer 3：wp_native + ys_cart items[].hide=true 全域生效。
	 *
	 * @param string              $page    目前請求的頁面（current_admin_request_slug() 的結果）。
	 * @param array<string,mixed> $config
	 * @param array<string,mixed> $request v1.12.0：這次請求的參數 [ 'get' => …, 'post' => … ]（帶參數網址的子集規則、v1.14.0 串聯底下帶參數的
	 *                                     連結用；不帶就不看子集規則）。
	 */
	private static function page_access_decision( string $page, array $config, int $user_id, bool $is_super, array $request = [] ): bool {
		if ( '' === $page ) {
			return true;
		}
		// v1.13.0：自己的兩步驟登入頁不受任何選單規則影響：被要求設定的人打不開這一頁，就沒有地方可以設定。
		if ( self::OWN_TWO_FACTOR_PAGE === $page || self::OWN_TWO_FACTOR_PAGE === self::admin_page_of( $page ) ) {
			return true;
		}

		// v1.14.0：上層勾了串聯、擋這個帳號，這次開的是它底下「某一頁＋參數」的連結（跟 access 一樣在管理員放行之前）。
		if ( $user_id > 0 && self::cascade_link_denies( $page, $config, $user_id, $is_super, $request ) ) {
			return false;
		}

		// v1.11.0：分類列表頁（edit-tags.php?taxonomy=…，current_guard_page()）：先照 1.10.0 用 edit-tags.php 判斷（使用者覆寫的
		// 可見清單、受保護選單照舊），再加判那個分類選單的列（taxonomy_rule_keys()）。兩邊都過才放行，只會比 1.10.0 嚴。
		// 可見清單對應的分類頁照 $page 算（taxonomy_owner_keys()），不讀目前這個請求的 taxonomy：守門判的就是目前
		// 這一頁，結果跟 1.10.0 一樣；url_allows()（其他外掛、以某位使用者試算）問別的分類頁時照那一頁判斷。
		$taxonomy_keys = self::taxonomy_rule_keys( $page );
		if ( null !== $taxonomy_keys ) {
			$previous             = self::$owner_override;
			self::$owner_override = [ 'edit-tags.php' => self::taxonomy_owner_keys( $page ) ];
			try {
				$base_ok = self::page_access_decision( 'edit-tags.php', $config, $user_id, $is_super );
			} finally {
				self::$owner_override = $previous;
			}
			return $base_ok && self::rule_keys_allow( $taxonomy_keys, $config, $user_id, $is_super );
		}

		$self_uid = self::self_only_uid_for_slug( $page, $config );
		if ( $self_uid > 0 && $self_uid !== $user_id ) {
			return false;
		}

		// v1.7.0：逐項目權限（access）在管理員放行之前判斷（列上選了「也套用到管理員」時管理員也擋）；只藏選單的列不擋網址。
		if ( $user_id > 0 && self::access_denies( $page, $config, $user_id, true, null, $is_super ) ) {
			return false;
		}

		// v1.12.0：帶參數網址的子集規則（subset_rows()）：這次請求的參數都對得上、而且那一列擋這個帳號就擋（跟 access 一樣在管理員放行之前）。
		if ( $user_id > 0 && [] !== $request && ! self::is_own_page( $page ) ) {
			$subset = self::subset_rows( $config );
			if ( isset( $subset[ $page ] )
				&& self::subset_denies( $subset[ $page ], (array) ( $request['get'] ?? [] ), (array) ( $request['post'] ?? [] ), $user_id, self::user_roles_of( $user_id ), $is_super ) ) {
				return false;
			}
		}

		if ( $is_super || $user_id <= 0 ) {
			return true;
		}

		$slug = self::normalize_admin_slug( $page );
		if ( '' !== $slug && ! self::access_decision( $slug, $config, $user_id ) ) {
			return false;
		}

		foreach ( (array) ( $config['user_overrides']['items'] ?? [] ) as $uo ) {
			if ( ! is_array( $uo ) || (int) ( $uo['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}
			$visible = self::normalize_slug_list_for_match( (array) ( $uo['visible_slugs'] ?? [] ) );
			if ( ! empty( $visible ) && ! self::whitelist_contains( $visible, $page ) ) {
				return false;
			}
		}

		// v1.5.1：存下的 slug 也換成鍵再比（$page 已經是鍵；存檔時清過的字串，鍵就是它自己）。
		// 「自訂」那一列的鍵是 customize.php?return=，直接開 customize.php 的鍵是 customize.php，照舊不相等。
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $item ) {
				if ( is_array( $item ) && ! empty( $item['hide'] ) && is_string( $item['slug'] ?? null ) && self::slug_key( $item['slug'] ) === $page ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * v2.39.0：終止 request 並回 404
	 *
	 * @param string $page 用於 log / debug
	 */
	private static function current_admin_request_slug(): string {
		global $pagenow;
		if ( isset( $_GET['page'] ) ) {
			return self::normalize_admin_slug( self::requested_plugin_page() );
		}

		$script = is_string( $pagenow ) && '' !== $pagenow
			? $pagenow
			: basename( (string) ( $_SERVER['PHP_SELF'] ?? '' ) );
		$script = self::normalize_admin_slug( $script );
		if ( '' === $script ) {
			return '';
		}

		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		if ( '' !== $post_type && 'post' !== $post_type && in_array( $script, [ 'edit.php', 'post-new.php' ], true ) ) {
			return $script . '?post_type=' . $post_type;
		}

		return $script;
	}

	/** 網址上的 page：WordPress 載入外掛頁面前會先正規化（去掉前後的斜線等），結果放在 $plugin_page，用同一個值。 */
	private static function requested_plugin_page(): string {
		global $plugin_page;
		if ( is_string( $plugin_page ?? null ) && '' !== $plugin_page ) {
			return $plugin_page;
		}
		return is_string( $_GET['page'] ?? null ) ? trim( str_replace( '\\', '/', (string) wp_unslash( $_GET['page'] ) ), '/' ) : '';
	}

	private static function deny_access( string $page ): void {
		// 留個 hook 給 dev 監控
		do_action( 'ys_admin_menu_access_denied', $page, get_current_user_id() );

		// 控制台是登入後的落點。它被規則擋下時，改送到這個帳號看得到的第一個選單，
		// 不讓人一登入就看到 404；沒有任何看得到的選單才照舊顯示 404。
		if ( 'index.php' === $page && 'GET' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			$target = self::first_accessible_menu_url();
			if ( '' !== $target ) {
				wp_safe_redirect( $target );
				exit;
			}
		}

		wp_die(
			esc_html__( '此頁面不存在或您無權存取。', 'ys-admin-menu' ),
			esc_html__( '404', 'ys-admin-menu' ),
			[ 'response' => 404 ]
		);
	}

	/**
	 * 這個帳號目前看得到、也進得去的第一個選單的網址（控制台除外）；沒有就回空字串。
	 *
	 * admin_init 時 $menu 已經套完本外掛的規則，WordPress 也已拿掉沒有權限的項目。
	 */
	private static function first_accessible_menu_url(): string {
		global $menu, $submenu;
		if ( ! is_array( $menu ) ) {
			return '';
		}

		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug    = (string) ( $item[2] ?? '' );
			$classes = (string) ( $item[4] ?? '' );
			// v1.7.0：自訂連結不算（可能是站外網址，也不是這個帳號「進得去的頁面」）。
			if ( '' === $slug || 'index.php' === $slug
				|| false !== strpos( $classes, 'wp-menu-separator' )
				|| false !== strpos( $classes, 'ys-am-section-label' )
				|| false !== strpos( $classes, 'ys-am-custom' ) ) {
				continue;
			}
			if ( ! current_user_can( (string) ( $item[1] ?? 'read' ) ) ) {
				continue;
			}

			// 有子選單時，WordPress 的頂層連結指向第一個子項。
			$target = $slug;
			$parent = null;
			if ( ! empty( $submenu[ $slug ] ) && is_array( $submenu[ $slug ] ) ) {
				$first = reset( $submenu[ $slug ] );
				if ( is_array( $first ) && ! empty( $first[2] ) ) {
					$target = (string) $first[2];
					$parent = $slug;
				}
			}
			if ( self::is_external_url( $target ) || ! self::current_user_can_access_admin_slug( $target, null, $parent ) ) {
				continue; // v1.7.0：站外網址（外部網址的複製項）組不成後台網址，跳過。
			}

			$target = wp_specialchars_decode( $target );
			if ( false !== strpos( $target, '.php' ) ) {
				return admin_url( $target );
			}
			$url = function_exists( 'menu_page_url' ) ? (string) menu_page_url( $target, false ) : '';
			return '' !== $url ? $url : admin_url( 'admin.php?page=' . rawurlencode( $target ) );
		}

		return '';
	}

	/**
	 * v1.12.4：這次請求的側欄重排（reorder_and_insert_separators()）把設定沒列到的頂層項目放在哪裡。
	 * null＝這次沒有重排（沒有設定；主選單分頁沒存過頂層列、也沒在用建議排序：側欄照 WordPress 原本的順序）；否則 slug（$menu[2]）=> 接在哪個項目後面
	 * （錨點的 slug，這個帳號不一定看得到；''＝放在最後）。沒列到的原生分隔線不在裡面。設定頁「主選單」分頁列沒存過的項目時照這份排（YSPermissionAdmin）。
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $unlisted_top_positions = null;

	/**
	 * v1.12.4：見 $unlisted_top_positions。
	 *
	 * @return array<string,string>|null
	 */
	public static function unlisted_top_positions(): ?array {
		return self::$unlisted_top_positions;
	}

	/**
	 * v1.12.6：這次照設定排進側欄、後面可以接沒列到的項目的頂層選單（slug => true；跟著原父選單的暫時列不算）。
	 * null＝這次沒有重排。YSMenuOrder 用它分辨哪些是店家存過順序的。
	 *
	 * @var array<string,bool>|null
	 */
	private static ?array $saved_top_slugs = null;

	/**
	 * v1.12.6：見 $saved_top_slugs。
	 *
	 * @return array<string,bool>|null
	 */
	public static function saved_top_slugs(): ?array {
		return self::$saved_top_slugs;
	}

	/**
	 * v1.12.6：這次放到指定位置的頂層項目（複製、移到主選單的；place_anchored_top_items()）：slug => 接在哪個項目後面（''＝最前面），
	 * 照放的先後（被接的一定排在前面）。YSMenuOrder 用。
	 *
	 * @var array<string,string>
	 */
	private static array $anchored_tops = [];

	/**
	 * v1.12.6：見 $anchored_tops。
	 *
	 * @return array<string,string>
	 */
	public static function anchored_tops(): array {
		return self::$anchored_tops;
	}

	/**
	 * 重排 + 注入空白標題分隔列
	 *
	 * 規則：依照 items[i].order 升冪排列；separator items 以 wp-menu-separator class 注入到對應 order 位置。
	 * v1.12.4：config 沒列到的頂層項目不再一律放最後，照 WordPress 原生的相對位置插入（unlisted_anchors()）：接在原生順序裡最近一個
	 * 這次有被 config 排進來的項目後面，同一個錨點後面有好幾個時照原生順序。往前找不到錨點的、沒列到的原生分隔線、本外掛自己接在最後的
	 * 項目（已移到主選單的項目、自訂連結）照舊放最後、保留原順序。config 排進來的列順序與內容不變，分組標籤的代稱也照舊
	 * （ys-ec-sep- 後面的數字只算 config 的列）；鍵最後整串重編 1、3、5…，沒有插入任何項目時跟以前逐位元組相同。
	 * v1.12.6：這個帳號看不到的項目也在 $menu 裡（ys_hidden，put_back_hidden_tops()），一樣照 config 排、當錨點。
	 * 鍵重編而不是用「錨點鍵.0001」：之後的 place_anchored_top_items() 用「錨點鍵.0001」放指定位置的列，指定接在同一個錨點後面的列
	 * 才會緊接在錨點後面，新項目排在它們後面。
	 */
	private static function reorder_and_insert_separators( array $items ): void {
		global $menu;
		if ( ! is_array( $menu ) || empty( $menu ) ) {
			return;
		}
		self::$unlisted_top_positions = [];

		// 收集現有 menu items（依 slug 索引）
		$existing_by_slug = [];
		$altered_by_key   = []; // v1.5.1：存檔時會被改掉的 slug：鍵 => [ slug, … ]（側欄順序）
		foreach ( $menu as $menu_item ) {
			if ( ! is_array( $menu_item ) ) {
				continue;
			}
			$slug = isset( $menu_item[2] ) ? (string) $menu_item[2] : '';
			if ( '' === $slug ) {
				continue;
			}
			$existing_by_slug[ $slug ] = $menu_item;
			if ( self::slug_is_altered( $slug ) && '' !== self::slug_key( $slug ) ) {
				$altered_by_key[ self::slug_key( $slug ) ][ $slug ] = true;
			}
		}

		// 排序 config items
		$sorted = $items;
		usort( $sorted, static function ( $a, $b ) {
			return ( (int) ( $a['order'] ?? 0 ) ) <=> ( (int) ( $b['order'] ?? 0 ) );
		} );

		$used_slugs = [];
		$sequence   = []; // v1.12.4：config 排進來的列，依序：[ 選單項, 排進來的 slug（分隔列是 null）, 跟著的原父選單（只有 with_copy_placeholders() 補的列） ]
		$position   = 1; // wp-admin 內 position 為任意 numeric key，遞增即可。v1.12.4：只算 config 的列（分組標籤的代稱用）。

		foreach ( $sorted as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			// separator → 有標題＝分組標籤（sidebar 顯示文字）；無標題＝純視覺分隔線
			if ( ! empty( $item['separator'] ) ) {
				$title        = isset( $item['title'] ) ? wp_strip_all_tags( (string) $item['title'] ) : '';
				$separator_id = 'ys-ec-sep-' . $position;
				if ( '' === $title ) {
					// 無標題：WP 原生視覺分隔線
					$sequence[] = [ [ '', 'read', $separator_id, '', 'wp-menu-separator', $separator_id, '' ], null ];
				} else {
					// 有標題：以 menu-top 結構承載標題，再由 output_section_label_css 樣式化為不可點分組小標。
					$sequence[] = [
						[
							$title,
							'read',
							$separator_id,
							$title,
							'menu-top ys-am-section-label',
							$separator_id,
							'',
						],
						null,
					];
				}
				$position += 2;
				continue;
			}

			$slug = isset( $item['slug'] ) ? (string) $item['slug'] : '';
			if ( '' === $slug ) {
				continue;
			}
			if ( ! isset( $existing_by_slug[ $slug ] ) ) {
				// v1.5.1：原字串對不到時，改用鍵相同、還沒排進去的第一列（網址帶 %xx、「自訂」的 return 每頁不同）。
				$found = null;
				foreach ( array_keys( $altered_by_key[ self::slug_key( $slug ) ] ?? [] ) as $candidate ) {
					if ( ! isset( $used_slugs[ (string) $candidate ] ) ) {
						$found = (string) $candidate;
						break;
					}
				}
				if ( null === $found ) {
					continue;
				}
				$slug = $found;
			}
			$menu_item = $existing_by_slug[ $slug ];

			// 套用 title_override（若有）
			if ( ! empty( $item['title_override'] ) ) {
				$menu_item[0] = self::title_with_badges( (string) ( $menu_item[0] ?? '' ), (string) $item['title_override'] );
			}

			$sequence[]          = [ $menu_item, $slug, isset( $item['follows'] ) ? (string) $item['follows'] : null ];
			$used_slugs[ $slug ] = true;
			$position += 2;
		}

		// v1.12.4：錨點的後面接在 $sequence 的哪一列後面：錨點自己那一列（config 裡同一個 slug 有兩列時用第一次排進來的）；錨點是某個複製項／
		// 已移到主選單項目的原父選單、而且有跟著它排的列（with_copy_placeholders() 補的）時，接在最後一個跟著它的列後面，
		// 才不會夾在原父選單和它的複製項／已移到主選單的項目中間（1.12.3 以前它們緊接在原父選單後面）。
		// v1.12.6：存過順序的複製項還緊接在原父選單後面的，也一樣接在它後面。
		$holder = [];
		$by_key = [];
		foreach ( $sequence as $i => $entry ) {
			$placed = $entry[1];
			if ( null !== $placed && ! isset( $holder[ $placed ] ) ) {
				$holder[ $placed ] = $i;
				$by_key[ self::slug_key( $placed ) ] ??= $placed;
			}
		}
		// 跟著原父選單的暫時列：原父選單也排進來了的，只是暫時佔位（複製項／已移到主選單項目指定了位置之後，隨後被
		// place_anchored_top_items() 搬走），不算店家排過的（$saved_top_slugs）。
		$skip = [];
		foreach ( $sequence as $i => $entry ) {
			$follows = $entry[2] ?? null;
			$behind  = (string) ( $follows ?? self::$copy_entries[ (string) $entry[1] ]['parent'] ?? '' );
			$parent  = '' === $behind ? null : ( $by_key[ self::slug_key( $behind ) ] ?? null );
			if ( null === $parent ) {
				continue;
			}
			if ( null !== $follows ) {
				$skip[ (string) $entry[1] ] = true;
			}
			if ( null !== $follows ? $i > $holder[ $parent ] : $i === $holder[ $parent ] + 1 ) {
				$holder[ $parent ] = $i;
			}
		}

		// config 沒列到的項目接在原生順序裡的錨點後面（錨點 slug => [ slug, … ]，原生順序）。
		self::$saved_top_slugs = array_diff_key( $used_slugs, $skip );
		$anchors   = self::unlisted_anchors( $used_slugs );
		$followers = [];
		foreach ( $anchors as $slug => $anchor ) {
			$followers[ $anchor ][] = (string) $slug;
		}
		$after_row = []; // $sequence 的索引 => [ 錨點 slug, … ]
		foreach ( array_keys( $followers ) as $anchor ) {
			if ( isset( $holder[ $anchor ] ) ) {
				$after_row[ $holder[ $anchor ] ][] = (string) $anchor;
			}
		}

		$new_menu = [];
		$position = 1;
		foreach ( $sequence as $i => $entry ) {
			$new_menu[ $position ] = $entry[0];
			$position += 2;
			foreach ( $after_row[ $i ] ?? [] as $anchor ) {
				foreach ( $followers[ $anchor ] as $slug ) {
					$new_menu[ $position ] = $existing_by_slug[ $slug ];
					$position += 2;
				}
			}
		}

		// 其餘 config 沒列到的 menu items 接在後面（保留原順序）：往前找不到錨點的、原生分隔線、已移到主選單的項目、自訂連結。
		foreach ( $existing_by_slug as $slug => $menu_item ) {
			$slug = (string) $slug;
			if ( isset( $used_slugs[ $slug ] ) || isset( $anchors[ $slug ] ) ) {
				continue;
			}
			$new_menu[ $position ] = $menu_item;
			$position += 2;
			if ( false === strpos( (string) ( $menu_item[4] ?? '' ), 'wp-menu-separator' ) ) {
				self::$unlisted_top_positions[ $slug ] = '';
			}
		}
		foreach ( $anchors as $slug => $anchor ) {
			self::$unlisted_top_positions[ (string) $slug ] = $anchor;
		}

		$menu = $new_menu;
	}

	/**
	 * v1.12.4：config 沒列到的頂層項目各自接在哪個項目後面（slug => 錨點 slug）。
	 *
	 * 原生順序＝WordPress 在 admin_menu 之後的排法：$menu 的鍵以 strnatcasecmp 排序（不是陣列的插入順序；外掛在 admin_menu 才登記的
	 * 選單在陣列後段，鍵是它要的位置，例如 '2.1'）。每個沒列到的項目往前找最近一個這次有被 config 排進來（$used）的項目當錨點。
	 * v1.12.6：錨點這個帳號看不看得到都一樣（ys_hidden，或 WordPress 之後才因為沒有權限拿掉的）：每個帳號的先後才會跟設定頁相同。
	 * 1.12.4、1.12.5 跳過看不到的，新選單會接到更前面、在別的分組裡的選單後面。
	 * 不列：往前找不到錨點的、原生分隔線（wp-menu-separator，例如 separator1、separator-last）、已移到主選單的項目（ys-am-promoted）、
	 * 自訂連結（ys-am-custom）：後兩種是本外掛接在 $menu 最後的，沒有原生位置。複製項（ys-am-copy）的鍵是「原父選單鍵.0001」，
	 * 照原生順序就緊接在原父選單後面，所以照一般項目處理。同一個 slug 出現兩次時以原生順序的第一次為準。
	 * v1.12.6：本外掛自己加的這三種（ys-am-）都不當錨點：它們的位置是店家另外排的，不是原生的位置；例如複製項拖到最上面之後，
	 * 原生排在它原父選單後面的新選單不會跟著它跑到最上面。
	 *
	 * @param array<string,bool> $used config 這次排進來的項目（slug => true）。
	 * @return array<string,string>
	 */
	private static function unlisted_anchors( array $used ): array {
		global $menu;
		$native = is_array( $menu ) ? $menu : [];
		uksort( $native, static fn( $a, $b ): int => strnatcasecmp( (string) $a, (string) $b ) );

		$out    = [];
		$seen   = [];
		$anchor = null;
		foreach ( $native as $item ) {
			$slug = is_array( $item ) && isset( $item[2] ) ? (string) $item[2] : '';
			if ( '' === $slug || isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ] = true;
			$classes       = (string) ( $item[4] ?? '' );
			if ( isset( $used[ $slug ] ) ) {
				$anchor = false === strpos( $classes, 'ys-am-' ) ? $slug : $anchor;
				continue;
			}
			if ( null === $anchor || false !== strpos( $classes, 'wp-menu-separator' )
				|| false !== strpos( $classes, 'ys-am-promoted' ) || false !== strpos( $classes, 'ys-am-custom' ) ) {
				continue;
			}
			$out[ $slug ] = $anchor;
		}
		return $out;
	}

	/**
	 * v1.11.0：單項字色不套用的狀態（掛在 li 上）：滑過去、鍵盤聚焦在裡面、浮出子選單開著（.opensub）、目前所在的選單
	 * （.current、.wp-has-current-submenu）。這幾種狀態照皮膚（YS CART 的原生選單樣式、本外掛的原生選單樣式）或 WordPress
	 * 配色的 hover 字色。
	 */
	private const ITEM_COLOR_STATES = ':not(:hover):not(:focus-within):not(.opensub):not(.current):not(.wp-has-current-submenu)';

	/**
	 * 在 admin_head 輸出 inline CSS — 為頂層 menu 套用自訂顏色
	 *
	 * WP admin menu li 的 ID 規則：menu-{slug-without-php-suffix}
	 * 例如：'index.php' → 'menu-dashboard'（WP 內建特殊 mapping）
	 *      'edit.php'  → 'menu-posts'
	 *      'admin.php?page=ys-cart' → 'toplevel_page_ys-cart'
	 *
	 * 這些 id 無法從 slug 推導，所以從 $menu 讀出每一項實際輸出的 id 再產生規則。
	 * v1.11.0：規則只在平常的狀態生效（ITEM_COLOR_STATES）。
	 */
	public static function output_colors(): void {
		$config = self::get_config();
		$items  = (array) ( $config['wp_native']['items'] ?? [] );
		if ( empty( $items ) ) {
			return;
		}

		// slug → 側欄 <li> 的 id。產生方式與 wp-admin/menu-header.php 相同（核心選單的 id 是
		// menu-dashboard、menu-pages 這種語意名稱，無法從 slug 推出來，只能查 $menu）。
		global $menu;
		$id_by_slug = [];
		$id_by_key  = []; // v1.5.1：存檔時會被改掉的 slug（網址帶 %xx、「自訂」）：鍵 => id（第一個）
		foreach ( (array) $menu as $menu_item ) {
			if ( is_array( $menu_item ) && isset( $menu_item[2] ) && ! empty( $menu_item[5] ) ) {
				$li_id = (string) preg_replace( '|[^a-zA-Z0-9_:.]|', '-', (string) $menu_item[5] );
				$slug  = (string) $menu_item[2];
				$id_by_slug[ $slug ] = $li_id;
				if ( self::slug_is_altered( $slug ) && '' !== self::slug_key( $slug ) && ! isset( $id_by_key[ self::slug_key( $slug ) ] ) ) {
					$id_by_key[ self::slug_key( $slug ) ] = $li_id;
				}
			}
		}

		$now   = self::looks_for_swapped_tops( (array) ( $config['ys_cart']['items'] ?? [] ) );
		$rules = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['separator'] ) ) {
				continue;
			}
			$slug  = isset( $item['slug'] ) ? (string) $item['slug'] : '';
			$slug  = $now[ $slug ] ?? $slug;
			$color = isset( $item['color'] ) ? (string) $item['color'] : '';
			if ( '' === $slug || '' === $color ) {
				continue;
			}
			$color = sanitize_hex_color( $color );
			if ( ! $color ) {
				continue;
			}
			$li_id = $id_by_slug[ $slug ] ?? ( $id_by_key[ self::slug_key( $slug ) ] ?? '' );
			if ( '' === $li_id ) {
				continue; // 這個身分的側欄沒有這一項。
			}
			// 文字與字型圖示一起上色：啟用原生選單樣式時，文字與圖示各有自己的顏色規則，只改連結看不出來。
			// v1.11.0：只管平常的樣子。滑過去、鍵盤聚焦、浮出子選單開著、目前所在的選單（ITEM_COLOR_STATES）交給皮膚或
			// WordPress 配色的 hover 字色；以前這裡的 !important 連那幾種狀態也蓋掉，字色跟 hover 底色一樣時那一項就看不見。
			$li      = '#adminmenu li#' . esc_attr( $li_id ) . self::ITEM_COLOR_STATES;
			$rules[] = sprintf(
				'%1$s > a.menu-top, %1$s > a.menu-top .wp-menu-name, %1$s > a.menu-top .wp-menu-image::before { color: %2$s !important; }',
				$li,
				esc_attr( $color )
			);
		}

		if ( empty( $rules ) ) {
			return;
		}

		echo "<style id=\"ys-ec-menu-colors\">\n";
		echo implode( "\n", $rules ); // already escaped above
		echo "\n</style>\n";
	}

	// ─────────────────────────────────────────────
	// v1.7.0：逐項目權限（列上的 access 欄位）
	//
	// 舊的隱藏、角色、僅限本人、白名單照舊，access 另外疊一道（兩邊都過才看得到）：
	//   - 形狀：{ v:1, allow:{roles[],users[]}, deny:{roles[],users[]}, others:inherit|deny, super_admin:exempt|apply, scope:block|menu_only }
	//   - 判斷（access_allows()）：帳號在 deny.users → 擋；在 allow.users → 過；管理員且 exempt → 過；角色在 deny.roles → 擋；
	//     在 allow.roles → 過；最後看 others（deny＝擋）。
	//   - scope：block＝側欄、工具列與直接網址都擋；menu_only＝只藏選單，網址照樣進得去。
	//   - 本外掛自己的頁面（ys-admin-menu…）不看 access：誰能用本外掛由「外掛使用權限」管，不會把自己鎖在設定頁外面。
	//   - 複製項自己的列只管複製項（跟隱藏、角色一樣），插入複製項時判斷。
	// ─────────────────────────────────────────────

	/** v1.7.0：access 每份名單（角色、帳號）最多幾筆。 */
	public const ACCESS_MAX_ENTRIES = 100;

	/**
	 * v1.11.0：列上 access 欄位的格式版本（sanitize_access() 寫進 v）。對外介面（YangSheep\AdminMenu\Api\YSAdminMenuApi
	 * 也宣告同一個值）：格式改版時升這個數字，舊格式照樣讀得懂。
	 */
	public const ACCESS_FORMAT_VERSION = 1;

	/**
	 * v1.7.0：清理 access 欄位。什麼都不擋（others＝inherit、沒有拒絕名單）回 null＝沒有限制。
	 *
	 * @param mixed $raw
	 * @return array{v:int,allow:array{roles:array<int,string>,users:array<int,int>},deny:array{roles:array<int,string>,users:array<int,int>},others:string,super_admin:string,scope:string}|null
	 */
	public static function sanitize_access( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$side = static function ( $part ): array {
			$part  = is_array( $part ) ? $part : [];
			$roles = [];
			foreach ( is_array( $part['roles'] ?? null ) ? $part['roles'] : [] as $role ) {
				$role = is_string( $role ) ? sanitize_key( $role ) : '';
				if ( '' !== $role && ! in_array( $role, $roles, true ) ) {
					$roles[] = $role;
				}
			}
			$users = [];
			foreach ( is_array( $part['users'] ?? null ) ? $part['users'] : [] as $uid ) {
				$uid = ( is_int( $uid ) || ( is_string( $uid ) && ctype_digit( $uid ) ) ) ? (int) $uid : 0;
				if ( $uid > 0 && ! in_array( $uid, $users, true ) ) {
					$users[] = $uid;
				}
			}
			return [
				'roles' => array_slice( $roles, 0, self::ACCESS_MAX_ENTRIES ),
				'users' => array_slice( $users, 0, self::ACCESS_MAX_ENTRIES ),
			];
		};
		$out = [
			'v'           => self::ACCESS_FORMAT_VERSION,
			'allow'       => $side( $raw['allow'] ?? null ),
			'deny'        => $side( $raw['deny'] ?? null ),
			'others'      => 'deny' === ( $raw['others'] ?? null ) ? 'deny' : 'inherit',
			'super_admin' => 'apply' === ( $raw['super_admin'] ?? null ) ? 'apply' : 'exempt',
			'scope'       => 'menu_only' === ( $raw['scope'] ?? null ) ? 'menu_only' : 'block',
		];
		if ( 'inherit' === $out['others'] && [] === $out['deny']['roles'] && [] === $out['deny']['users'] ) {
			return null;
		}
		return $out;
	}

	/** v1.12.0：一列最多幾條 access_also（YSAdminMenuApi::merge_import() 併進來的「也要過」的規則）。 */
	public const ACCESS_ALSO_MAX = 5;

	/**
	 * v1.12.0：清理列上的 access_also（其他外掛用 YSAdminMenuApi::merge_import() 併進來的規則；原本的 access 照留，這幾條也要過）。
	 * 每一條：access（sanitize_access()，是 null 的整條不收）、cascade（只收 true）、url_match（只收 'subset'）、source（sanitize_key()，
	 * 最長 40 字）、at（時間戳）。最多 ACCESS_ALSO_MAX 條。旗標能不能留，看那一列符不符合串聯、子集規則的條件，存檔前由
	 * strip_invalid_cascade()、strip_invalid_url_match() 再清一次。
	 *
	 * @param mixed $raw
	 * @return array<int,array{access:array<string,mixed>,source:string,at:int,cascade?:bool,url_match?:string}>
	 */
	public static function access_also_entries( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $entry ) {
			if ( count( $out ) >= self::ACCESS_ALSO_MAX ) {
				break;
			}
			$access = is_array( $entry ) ? self::sanitize_access( $entry['access'] ?? null ) : null;
			if ( null === $access ) {
				continue;
			}
			$clean = [
				'access' => $access,
				'source' => substr( sanitize_key( is_string( $entry['source'] ?? null ) ? $entry['source'] : '' ), 0, 40 ),
				'at'     => is_numeric( $entry['at'] ?? null ) ? max( 0, (int) $entry['at'] ) : 0,
			];
			if ( true === ( $entry['cascade'] ?? null ) ) {
				$clean['cascade'] = true;
			}
			if ( 'subset' === ( $entry['url_match'] ?? null ) ) {
				$clean['url_match'] = 'subset';
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * v1.12.0：一列的 access 與 access_also 每一條的 access（都清過；沒有就是空陣列）。
	 *
	 * @param array<string,mixed> $row
	 * @return array<int,array<string,mixed>>
	 */
	private static function row_accesses( array $row ): array {
		$out    = [];
		$access = self::sanitize_access( $row['access'] ?? null );
		if ( null !== $access ) {
			$out[] = $access;
		}
		foreach ( self::access_also_entries( $row['access_also'] ?? null ) as $entry ) {
			$out[] = $entry['access'];
		}
		return $out;
	}

	/**
	 * v1.12.0：複製項（主選單分頁 ./ 那一列）的 access 與 access_also 有沒有一條擋這個帳號（側欄上那個連結；只藏選單也算）。
	 *
	 * @param array<string,mixed> $row
	 * @param array<int,string>   $user_roles
	 */
	private static function row_denies_link( array $row, int $user_id, array $user_roles ): bool {
		$accesses = self::row_accesses( $row );
		if ( [] === $accesses ) {
			return false;
		}
		$is_super = self::is_super_user( $user_id );
		foreach ( $accesses as $access ) {
			if ( ! self::access_allows( $access, $user_id, $user_roles, $is_super ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.12.0：一條規則的比對鍵：access（sanitize_access() 清過的；名單不看順序）加上兩個旗標。鍵相同＝同一條規則（不看 source、at）。
	 * 合併匯入判斷「已經在了」、設定頁存檔與選單搬家併列時去掉重複的 access_also，都用這一個。
	 *
	 * @param array<string,mixed> $access
	 */
	public static function access_rule_key( array $access, bool $cascade = false, bool $url_match = false ): string {
		$access = self::sanitize_access( $access ) ?? [];
		foreach ( [ 'allow', 'deny' ] as $side ) {
			foreach ( [ 'roles', 'users' ] as $list ) {
				if ( isset( $access[ $side ][ $list ] ) ) {
					sort( $access[ $side ][ $list ] );
				}
			}
		}
		return serialize( [ $access, $cascade, $url_match ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只當比對鍵，不存、不反序列化。
	}

	/**
	 * v1.12.0：access_also 的一條的比對鍵（access_rule_key()，旗標照那一條自己的）。
	 *
	 * @param array<string,mixed> $entry access_also_entries() 清過的一條。
	 */
	public static function access_also_key( array $entry ): string {
		return self::access_rule_key( (array) ( $entry['access'] ?? [] ), ! empty( $entry['cascade'] ), 'subset' === ( $entry['url_match'] ?? null ) );
	}

	/**
	 * v1.12.0：access_also 一條的代號（設定頁逐條「移除」用）：access_also_key() 的 sha256 前 16 個小寫十六進位字。
	 * 只看規則本身（不看 source、at），同一頁同一條規則就是同一個代號；不存進設定，每次照規則算。
	 *
	 * @param array<string,mixed> $entry access_also_entries() 清過的一條。
	 */
	public static function access_also_id( array $entry ): string {
		return substr( hash( 'sha256', self::access_also_key( $entry ) ), 0, 16 );
	}

	/**
	 * v1.7.0：access（sanitize_access() 清過的）放不放行這個帳號。
	 *
	 * @param array<string,mixed> $access
	 * @param array<int,string>   $user_roles
	 */
	public static function access_allows( array $access, int $user_id, array $user_roles, bool $is_super ): bool {
		if ( in_array( $user_id, $access['deny']['users'], true ) ) {
			return false;
		}
		if ( in_array( $user_id, $access['allow']['users'], true ) ) {
			return true;
		}
		if ( $is_super && 'apply' !== $access['super_admin'] ) {
			return true;
		}
		if ( [] !== array_intersect( $user_roles, $access['deny']['roles'] ) ) {
			return false;
		}
		if ( [] !== array_intersect( $user_roles, $access['allow']['roles'] ) ) {
			return true;
		}
		return 'deny' !== $access['others'];
	}

	/** v1.7.0：本外掛自己的頁面（access 不管；admin.php?page=… 的寫法也算）。 */
	public static function is_own_page( string $slug ): bool {
		foreach ( [ self::slug_key( $slug ), self::admin_page_of( $slug ) ] as $s ) {
			if ( 'ys-admin-menu' === $s || str_starts_with( $s, 'ys-admin-menu-' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.7.0：設定裡帶 access 的列：鍵 => [ 清過的 access, … ]（兩個分頁都收；複製項自己的列不收，跟 rule_rows() 一樣）。
	 * 主選單分頁替「已移到主選單」的項目存的列（slug＝promoted_menu_url()）另外收在那一頁的鍵底下：直接開網址看的是那一頁
	 * （admin.php?page=x 的 x），不收的話在主選單分頁設的「誰看得到」只藏側欄、擋不了網址。
	 *
	 * v1.12.0：access_also 的每一條也收進同一個鍵（任何一條擋就擋）。$own_only＝true 時只收列自己的 access（不收 access_also）：
	 * 「這一頁自己有沒有規則」看這一份（cascade_context() 的 own_access）；移轉來的限制不算自己的規則，串聯照舊看上層、兩邊都要過。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string, array<int, array<string,mixed>>>
	 */
	private static function access_rows( array $config, bool $own_only = false ): array {
		return self::preview_table( $own_only ? 'own_access' : 'access', $config, static fn(): array => self::read_access_rows( $config, $own_only ) );
	}

	/** v1.15.0：access_rows() 的本體。 @param array<string,mixed> $config @return array<string, array<int, array<string,mixed>>> */
	private static function read_access_rows( array $config, bool $own_only ): array {
		$out       = [];
		$copy_keys = null;
		$promoted  = null; // 移到主選單的頂層連結的鍵 => 那一頁的鍵
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $item ) {
				if ( ! is_array( $item ) || ( ! isset( $item['access'] ) && ( $own_only || ! isset( $item['access_also'] ) ) ) || ! empty( $item['separator'] ) || ! is_string( $item['slug'] ?? null ) ) {
					continue;
				}
				$accesses = $own_only ? array_values( array_filter( [ self::sanitize_access( $item['access'] ?? null ) ] ) ) : self::row_accesses( $item );
				$key      = self::slug_key( $item['slug'] );
				if ( [] === $accesses || '' === $key ) {
					continue;
				}
				if ( 'wp_native' === $tab ) {
					$copy_keys ??= self::copy_row_keys( $config );
					if ( isset( $copy_keys[ $key ] ) ) {
						continue;
					}
					$promoted ??= self::promoted_page_keys( $config );
					if ( isset( $promoted[ $key ] ) && $promoted[ $key ] !== $key ) {
						foreach ( $accesses as $access ) {
							$out[ $promoted[ $key ] ][] = $access;
						}
					}
				}
				foreach ( $accesses as $access ) {
					$out[ $key ][] = $access;
				}
			}
		}
		return $out;
	}

	/**
	 * v1.7.0：已移到主選單的子選單：頂層連結（promoted_menu_url()）的鍵 => 那一頁的鍵（外部網址不移，不收）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,string>
	 */
	private static function promoted_page_keys( array $config ): array {
		$out = [];
		foreach ( (array) ( $config['ys_cart']['items'] ?? [] ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['promote_to_top'] ) || 'sub' !== (string) ( $item['level'] ?? 'top' ) || ! is_string( $item['slug'] ?? null ) ) {
				continue;
			}
			$slug = $item['slug'];
			if ( '' === $slug || self::is_external_url( $slug ) ) {
				continue;
			}
			$link = self::slug_key( self::promoted_menu_url( $slug, (string) ( $item['parent_slug'] ?? '' ) ) );
			if ( '' !== $link ) {
				$out[ $link ] = self::slug_key( $slug );
			}
		}
		return $out;
	}

	// ─────────────────────────────────────────────
	// v1.12.0：子頁跟著上層擋（上層列的 access_cascade；做成選項，不預設繼承）
	//
	//   - 上層列勾了「底下的子選單也照這個設定（包括之後才出現的子選單）」（access_cascade＝true，要有 access）時，
	//     沒有自己規則的子頁，側欄與直接網址都照上層的 access 判斷（index_denies() → cascade_denies()）。
	//   - 子頁自己有規則（access 列，或「只有這些角色」折回的舊 roles）就只看自己的；本外掛自己的頁面不跟著擋，也不當串聯的上層。
	//     子頁的隱藏、僅限本人不算自己的規則（照舊疊在上面）。
	//   - 子頁的移轉來的限制（access_also，YSAdminMenuApi::merge_import() 併進來的）也不算自己的規則：串聯照舊看上層，
	//     上層與 access_also 兩邊都要過（只會更嚴）。
	//   - 只看直接上層；原本的上層與現在顯示的上層都算（page_parent_keys()），只會更嚴。
	// ─────────────────────────────────────────────

	/** v1.12.0：這次請求的「子頁 → 上層」登記結構（remember_page_parents()；頂層記成沒有上層）。 @var array<string,array<int,string>> */
	private static array $page_parents = [];

	/** v1.12.0：filter ys_admin_menu_page_parents 的結果（每個請求每頁問一次；remember_page_parents() 清掉）。 @var array<string,array<int,string>> */
	private static array $filtered_parents = [];

	/** v1.14.0：這次請求登記過的選單連結（remember_page_parents() 記）：[ 代稱, 上層（頂層是 null）, 權限 ]。 @var array<int,array{0:string,1:?string,2:string}> */
	private static array $page_links = [];

	/**
	 * v1.12.0：設定裡有沒有勾了「底下的子選單也照這個設定」的上層列（試算要不要先把後台選單跑一次也看這個）。
	 *
	 * @param array<string,mixed> $config
	 */
	public static function has_cascade_rows( array $config ): bool {
		return null !== self::cascade_context( $config );
	}

	/**
	 * v1.12.0：設定裡「自己有規則」的頁的鍵 => true，跟 cascade_context() 的 own_access 與 own 同一套收法：列上自己的 access
	 * （access_rows( $config, true )，已移到主選單的連結也對到那一頁的鍵）或舊格式的「只有這些角色」（rule_rows()）。隱藏、僅限本人、
	 * access_also 不算。這種頁不看上層的串聯；YSMenuMovesMigrator 搬家時用它判斷上層的串聯規則要不要照原樣擋網址。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,bool>
	 */
	public static function own_rule_keys( array $config ): array {
		$out = array_fill_keys( array_keys( self::access_rows( $config, true ) ), true );
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( self::rule_rows( $config, $tab ) as $item ) {
				if ( is_array( $item ) && empty( $item['separator'] ) && is_string( $item['slug'] ?? null )
					&& [] !== array_filter( array_map( 'sanitize_key', (array) ( $item['roles'] ?? [] ) ) ) ) {
					$out[ self::slug_key( $item['slug'] ) ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * v1.12.0：串聯要用的資料；設定裡沒有勾串聯的上層列時回 null（不記、不查，現有的站零成本）。
	 *   - rows：上層的鍵 => [ 清過的 access, … ]（兩個分頁的頂層列；全部選單分頁只看 level=top；本外掛自己的頁面不算）。
	 *   - parents：全部選單分頁存過的列：頁 => [ 原本的上層（子選單列的 parent_slug）、顯示的上層（display_parent） ]。
	 *   - promoted：已移到主選單的頂層連結的鍵 => 那一頁的鍵（promoted_page_keys()）。
	 *   - own：有自己的舊 roles 規則（「只有這些角色」折回的存法）的列的鍵 => true（rule_rows()，跟 passes_item_rules() 讀的同一份）：
	 *     這種子頁跟有 access 列的一樣算「自己有規則」，不再看上層。
	 *   - own_access：列上自己有 access 的頁的鍵 => true（access_rows( $config, true )：跟 access_rows() 同一套收法，已移到主選單的
	 *     連結也對到那一頁的鍵；access_also 不算）。
	 *
	 * @param array<string,mixed> $config
	 * @return array{rows:array<string,array<int,array<string,mixed>>>,parents:array<string,array<string,bool>>,promoted:array<string,string>,own:array<string,bool>,own_access:array<string,bool>}|null
	 */
	private static function cascade_context( array $config ): ?array {
		if ( null === self::$cascade_memo || self::$cascade_memo[0] !== $config ) {
			self::$cascade_memo = [ $config, self::build_cascade_context( $config ) ];
		}
		return self::$cascade_memo[1];
	}

	/** v1.14.0：cascade_context() 上一次的設定與結果（只看設定；同一個請求會問很多次）。 @var array{0:array<string,mixed>,1:?array<string,mixed>}|null */
	private static ?array $cascade_memo = null;

	/**
	 * cascade_context() 的本體。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>|null
	 */
	private static function build_cascade_context( array $config ): ?array {
		$rows = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( is_array( $config[ $tab ]['items'] ?? null ) ? $config[ $tab ]['items'] : [] as $item ) {
				if ( ! is_array( $item ) || ! empty( $item['separator'] ) || ! is_string( $item['slug'] ?? null )
					|| ( 'ys_cart' === $tab && 'top' !== ( $item['level'] ?? 'top' ) ) ) {
					continue;
				}
				$key = self::slug_key( $item['slug'] );
				if ( '' === $key || self::is_own_page( $key ) ) {
					continue;
				}
				$access = ! empty( $item['access_cascade'] ) ? self::sanitize_access( $item['access'] ?? null ) : null;
				if ( null !== $access ) {
					$rows[ $key ][] = $access;
				}
				// v1.12.0：access_also 每一條看自己的 cascade。
				foreach ( self::access_also_entries( $item['access_also'] ?? null ) as $entry ) {
					if ( ! empty( $entry['cascade'] ) ) {
						$rows[ $key ][] = $entry['access'];
					}
				}
			}
		}
		if ( [] === $rows ) {
			return null;
		}
		$parents = [];
		foreach ( is_array( $config['ys_cart']['items'] ?? null ) ? $config['ys_cart']['items'] : [] as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['separator'] ) || ! is_string( $item['slug'] ?? null ) ) {
				continue;
			}
			$key = self::slug_key( $item['slug'] );
			foreach ( [ 'sub' === ( $item['level'] ?? 'top' ) ? ( $item['parent_slug'] ?? '' ) : '', $item['display_parent'] ?? '' ] as $p ) {
				$p = is_string( $p ) ? self::slug_key( $p ) : '';
				if ( '' !== $key && '' !== $p && $p !== $key ) {
					$parents[ $key ][ $p ] = true;
				}
			}
		}
		$own = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( self::rule_rows( $config, $tab ) as $item ) {
				if ( is_array( $item ) && empty( $item['separator'] ) && is_string( $item['slug'] ?? null )
					&& [] !== array_filter( array_map( 'sanitize_key', (array) ( $item['roles'] ?? [] ) ) ) ) {
					$own[ self::slug_key( $item['slug'] ) ] = true;
				}
			}
		}
		return [
			'rows'       => $rows,
			'parents'    => $parents,
			'promoted'   => self::promoted_page_keys( $config ),
			'own'        => $own,
			'own_access' => array_fill_keys( array_keys( self::access_rows( $config, true ) ), true ),
		];
	}

	/**
	 * v1.12.0：apply_config() 一開頭（本外掛的規則還沒搬、還沒拿掉選單）記下「子頁 → 上層」：頂層記成沒有上層，子選單記它登記在
	 * 哪個上層底下。admin_init 時本外掛已經搬過、拿掉過選單（移到主選單的子頁已經不在原上層底下），所以在這裡記。
	 * 設定裡沒有勾串聯的列時什麼都不記。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function remember_page_parents( array $config ): void {
		global $menu, $submenu;
		self::$page_parents     = [];
		self::$filtered_parents = [];
		self::$page_links       = [];
		if ( null === self::cascade_context( $config ) ) {
			return;
		}
		foreach ( is_array( $menu ) ? $menu : [] as $item ) {
			$key = is_array( $item ) ? self::slug_key( (string) ( $item[2] ?? '' ) ) : '';
			if ( '' !== $key ) {
				self::$page_parents[ $key ] ??= [];
				self::$page_links[]           = [ (string) $item[2], null, (string) ( $item[1] ?? '' ) ];
			}
		}
		foreach ( is_array( $submenu ) ? $submenu : [] as $parent => $rows ) {
			$p   = self::slug_key( (string) $parent );
			$was = self::original_parent( (string) $parent ); // v1.13.0：WordPress 換過代稱的上層，原本那一個也是它的上層。
			foreach ( is_array( $rows ) ? $rows : [] as $sub ) {
				$key = is_array( $sub ) ? self::slug_key( (string) ( $sub[2] ?? '' ) ) : '';
				if ( '' === $key ) {
					continue;
				}
				self::$page_links[] = [ (string) $sub[2], (string) $parent, (string) ( $sub[1] ?? '' ) ];
				foreach ( [ $p, self::original_parent_key( $was, $p, $key ) ] as $up ) {
					if ( '' !== $up && $key !== $up && ! in_array( $up, self::$page_parents[ $key ] ?? [], true ) ) {
						self::$page_parents[ $key ][] = $up;
					}
				}
			}
		}
	}

	/** v1.13.0：上層 $p 原本是 $was 時，這一頁（$key）另外算在 $was 底下；「使用者」換成的「個人資料」自己不算：那是每個帳號自己的頁。 */
	private static function original_parent_key( string $was, string $p, string $key ): string {
		return 'users.php' === $was && $key === $p ? '' : self::slug_key( $was );
	}

	/**
	 * v1.12.0：這一頁的直接上層（不一路往上找），四處合併、只會更嚴：
	 *   1. 側欄判斷時呼叫端給的 $parent（現在顯示在誰底下）；
	 *   2. 這次請求記的登記結構（remember_page_parents()）；沒記到的頁（本外掛的 admin_menu 之後才登記的，或這個請求沒有記）
	 *      看現在的 $submenu；
	 *   3. 全部選單分頁存過的列（原本的 parent_slug 與顯示的 display_parent）；
	 *   4. filter ys_admin_menu_page_parents（外掛宣告側欄上看不出來的對照）。
	 *
	 * @param array<string,mixed> $cascade cascade_context()
	 * @return array<int,string>
	 */
	private static function page_parent_keys( string $key, ?string $parent, array $cascade ): array {
		global $submenu;
		$out = [];
		if ( null !== $parent && '' !== $parent ) {
			$out[ self::slug_key( $parent ) ] = true;
		}
		if ( isset( self::$page_parents[ $key ] ) ) {
			foreach ( self::$page_parents[ $key ] as $p ) {
				$out[ $p ] = true;
			}
		} else {
			foreach ( is_array( $submenu ) ? $submenu : [] as $p => $rows ) {
				foreach ( is_array( $rows ) ? $rows : [] as $sub ) {
					if ( is_array( $sub ) && self::slug_key( (string) ( $sub[2] ?? '' ) ) === $key ) {
						$up         = self::slug_key( (string) $p );
						$out[ $up ] = true;
						$out[ self::original_parent_key( self::original_parent( (string) $p ), $up, $key ) ] = true;
					}
				}
			}
		}
		foreach ( array_keys( $cascade['parents'][ $key ] ?? [] ) as $p ) {
			$out[ (string) $p ] = true;
		}
		foreach ( self::filtered_parents( $key ) as $p ) {
			$out[ $p ] = true;
		}
		unset( $out[ $key ], $out[''] );
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * v1.12.0：filter ys_admin_menu_page_parents（$parents, $page）：外掛宣告某一頁在側欄上看不出來的上層（例：收編到別的設定頁的頁、
	 * 掛在虛擬上層的頁）。每個請求每頁問一次；回傳的不是陣列、callback 出錯都當成沒有。
	 *
	 * @return array<int,string>
	 */
	private static function filtered_parents( string $key ): array {
		if ( self::$before_menu ) {
			return [];
		}
		if ( ! array_key_exists( $key, self::$filtered_parents ) ) {
			try {
				$raw = apply_filters( 'ys_admin_menu_page_parents', [], $key );
			} catch ( \Throwable $e ) {
				$raw = [];
			}
			$out = [];
			foreach ( is_array( $raw ) ? $raw : [] as $p ) {
				$p = is_string( $p ) ? self::slug_key( $p ) : '';
				if ( '' !== $p && $p !== $key && ! in_array( $p, $out, true ) ) {
					$out[] = $p;
				}
			}
			self::$filtered_parents[ $key ] = $out;
		}
		return self::$filtered_parents[ $key ];
	}

	/**
	 * v1.12.0：這一頁的上層裡，有沒有勾了串聯、而且擋這個帳號的（直接網址只看 block；側欄只藏選單也算）。
	 *
	 * v1.14.0：「個人資料」只有看得到使用者清單的帳號才在「使用者」底下，其他帳號是自己的頂層（wp-admin/menu.php）。設定裡存的上層是管理員
	 * 看到的那一份，不能拿來擋其他帳號自己的頁。
	 *
	 * @param array<string,mixed> $cascade cascade_context()
	 * @param array<int,string>   $roles
	 */
	private static function cascade_denies( array $cascade, string $key, ?string $parent, int $user_id, array $roles, bool $is_super, bool $for_url ): bool {
		foreach ( self::page_parent_keys( $key, $parent, $cascade ) as $p ) {
			if ( 'users.php' === $p && 'profile.php' === $key && ! user_can( $user_id, 'list_users' ) ) {
				continue;
			}
			foreach ( $cascade['rows'][ $p ] ?? [] as $access ) {
				if ( ( ! $for_url || 'block' === $access['scope'] ) && ! self::access_allows( $access, $user_id, $roles, $is_super ) ) {
					return true;
				}
			}
		}
		return false;
	}

	// ─────────────────────────────────────────────
	// v1.14.0：串聯底下的子選單是「某一頁＋參數」的連結（例：設定頁的一個分頁）時，直接開網址也照上層判斷
	//
	//   - 上層擋這個帳號時，開那一頁而且帶著連結上全部的參數就擋（GET、POST 任一邊；多帶的不管）。同一頁沒帶這些參數、參數值不同的網址
	//     照舊。側欄不變。
	//   - 連結自己有規則、而且放行這個帳號時照它自己的，不看上層；自己的也擋時照上層擋（跟整頁的子選單一樣，多設一道不會變鬆）。
	//     上層放行、只有連結自己擋的帳號：網址照舊看那一列的「也擋帶這些參數的網址」。
	//   - 在瀏覽器裡讀參數的頁面看的是網址列上的網址，也照那一份比（address_bar_args()）。
	//   - 連結沒有其他參數（只是同一頁的另一種寫法）時等於那一頁：那一頁自己有規則就照它自己的。
	//   - 頂層本身就是帶參數的連結、第一個子選單跟它同名時，那個子選單照頂層判斷。
	//   - 這個帳號側欄上看得到另一個連結，網址就是這一個、參數一樣或更多時放行：側欄看得到的，點了要進得去。
	//   - 設定裡沒有勾串聯的列時不查。
	// ─────────────────────────────────────────────

	/** 連結上每次都不一樣、跟開哪一頁無關的參數：比對時不看。 */
	private const LINK_LOOSE_PARAMS = [ 'return' => true, 'return_to' => true, 'ver' => true, '_wpnonce' => true ];

	/** 表單用別的欄位說要存哪一個分頁的頁：頁 => [ 網址上的參數 => 表單欄位 ]。 */
	private const LINK_FORM_FIELDS = [ 'ys-ec-settings' => [ 'tab' => 'ys_ec_tab' ] ];

	/** link_request() 的結果（同一個請求裡同一個字串會算很多次）。 @var array<string,array{page:string,params:array<string,mixed>,flags:array<string,bool>}|null> */
	private static array $link_cache = [];

	/**
	 * v1.14.0：選單代稱指向的頁（守門看的寫法）與網址上的參數；不是這個站的後台網址回 null。
	 * 三種寫法都認：<檔名>.php?…、外掛頁的代稱（WordPress 組成 admin.php?page=代稱，代稱可以帶 &k=v）、這個站後台的完整網址。
	 * flags：沒寫 = 的參數（有帶就算，不看值）。
	 *
	 * @return array{page:string,params:array<string,mixed>,flags:array<string,bool>}|null
	 */
	public static function link_request( string $slug ): ?array {
		if ( array_key_exists( $slug, self::$link_cache ) ) {
			return self::$link_cache[ $slug ];
		}
		if ( count( self::$link_cache ) >= 5000 ) {
			self::$link_cache = [];
		}
		self::$link_cache[ $slug ] = self::parse_link( $slug );
		return self::$link_cache[ $slug ];
	}

	/** @return array{page:string,params:array<string,mixed>,flags:array<string,bool>}|null */
	private static function parse_link( string $slug ): ?array {
		$link  = trim( explode( '#', wp_specialchars_decode( $slug ), 2 )[0] );
		$admin = (string) preg_replace( '#^https?://#i', '', admin_url() );
		if ( self::is_external_url( $link ) ) {
			$link = (string) preg_replace( '#^https?://#i', '', $link );
			if ( 0 !== stripos( $link, $admin ) ) {
				return null;
			}
			$link = substr( $link, strlen( $admin ) );
		} elseif ( str_starts_with( $link, (string) strstr( $admin, '/' ) ) ) {
			$link = substr( $link, strlen( (string) strstr( $admin, '/' ) ) );
		}
		$link = str_starts_with( $link, './' ) ? substr( $link, 2 ) : $link;
		if ( '' === $link ) {
			return null;
		}
		if ( 1 !== preg_match( '/^([a-z0-9_\-]+\.php)(?:\?(.*))?$/is', $link, $m ) ) {
			$m = [ '', 'admin.php', 'page=' . $link ];
		}
		$file  = strtolower( $m[1] );
		$query = (string) ( $m[2] ?? '' );
		$args  = [];
		wp_parse_str( $query, $args );
		if ( array_key_exists( 'page', $args ) ) {
			$page = is_string( $args['page'] ) ? self::normalize_admin_slug( trim( str_replace( '\\', '/', $args['page'] ), '/' ) ) : '';
			unset( $args['page'] );
		} else {
			$page = $file;
			$type = is_string( $args['post_type'] ?? null ) ? sanitize_key( $args['post_type'] ) : '';
			if ( 'edit-tags.php' === $file ) {
				$taxonomy = is_string( $args['taxonomy'] ?? null ) ? sanitize_key( $args['taxonomy'] ) : '';
				$page     = self::taxonomy_page_key( '' !== $taxonomy ? $taxonomy : 'post_tag', $type );
				unset( $args['taxonomy'], $args['post_type'] );
			} elseif ( in_array( $file, [ 'edit.php', 'post-new.php' ], true ) ) {
				$page = $file . ( '' !== $type && 'post' !== $type ? '?post_type=' . $type : '' );
				unset( $args['post_type'] );
			}
		}
		$flags = [];
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' !== $pair && ! str_contains( $pair, '=' ) && '' === ( $args[ urldecode( $pair ) ] ?? null ) ) {
				$flags[ urldecode( $pair ) ] = true;
			}
		}
		return '' === $page ? null : [ 'page' => $page, 'params' => $args, 'flags' => $flags ];
	}

	/**
	 * v1.14.0：直接開 $page（帶著 $request 的參數）是不是串聯上層底下的某個連結、而且那個上層擋這個帳號（見上面的說明）。
	 *
	 * @param array<string,mixed> $config
	 * @param array<string,mixed> $request page_access_decision() 的 $request。
	 */
	private static function cascade_link_denies( string $page, array $config, int $user_id, bool $is_super, array $request ): bool {
		$cascade = self::$before_menu || self::is_own_page( $page ) ? null : self::cascade_context( $config ); // 側欄上有沒有別的連結也是這一頁，要等選單。
		if ( null === $cascade ) {
			return false;
		}
		$get   = (array) ( $request['get'] ?? [] );
		$post  = (array) ( $request['post'] ?? [] );
		$roles = null;
		$links = self::links_to( $page, $config );
		$bar   = [] === array_filter( array_column( $links, 'params' ) ) ? [] : self::address_bar_args( $get );
		$own   = $cascade['own_access'] + $cascade['own'];
		foreach ( $links as $link ) {
			if ( ( [] === $link['params'] && $link['key'] === $page ) || ! self::link_matches( $link, $page, $get, $post, $bar ) ) {
				continue; // 整頁的子選單照原本的規則（index_denies()）。
			}
			$roles ??= self::user_roles_of( $user_id );
			$denied  = false;
			foreach ( $link['first'] ? ( $cascade['rows'][ $link['key'] ] ?? [] ) : [] as $access ) {
				$denied = $denied || ( 'block' === $access['scope'] && ! self::access_allows( $access, $user_id, $roles, $is_super ) );
			}
			if ( ! $denied && ( [] !== $link['params'] || ! isset( $own[ $page ] ) )
				&& ( ! isset( $own[ $link['key'] ] ) || ! self::rule_keys_allow( [ $link['key'] ], $config, $user_id, $is_super ) ) ) {
				$denied = self::cascade_denies( $cascade, $link['key'], null, $user_id, $roles, $is_super, true );
			}
			if ( $denied && ! self::shown_link_covers( $link, $links, $page, $get, $config, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.14.0：連到 $page 的選單連結：這次請求登記過的（$page_links）、本外掛之後才登記的子選單、全部選單分頁存過而這次沒登記的子選單列。
	 *   - first：代稱跟它的上層一樣（頂層自己的那一列）。
	 *   - live：這次有登記、上層也在側欄上（shown_link_covers() 只看這種；這次完全沒有登記選單時，存過的也算）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int,array{slug:string,key:string,parent:?string,cap:string,params:array<string,mixed>,flags:array<string,bool>,first:bool,live:bool}>
	 */
	private static function links_to( string $page, array $config ): array {
		[ $rows, $live, $tops ] = self::preview_table( 'links', [ self::$page_links, $GLOBALS['submenu'] ?? null, self::$display_moves, $config ], static fn(): array => self::link_rows( $config ) );
		$out = [];
		foreach ( $rows as $i => [ $slug, $parent, $cap ] ) {
			if ( $slug === $page ) {
				$to = [ 'page' => $page, 'params' => [], 'flags' => [] ];
			} elseif ( false === strpbrk( $slug, '.?&#:/%\\ ' ) ) {
				continue; // 別的外掛頁的代稱，不用拆。
			} else {
				$to = self::link_request( $slug );
			}
			if ( null === $to || $to['page'] !== $page ) {
				continue;
			}
			$key   = self::slug_key( $slug );
			$out[] = [
				'slug'   => $slug,
				'key'    => $key,
				'parent' => $parent,
				'cap'    => $cap,
				'params' => array_diff_key( $to['params'], self::LINK_LOOSE_PARAMS ),
				'flags'  => $to['flags'],
				'first'  => null !== $parent && $key === self::slug_key( $parent ),
				'live'   => null === $parent || ( [] === $tops ? '' !== $parent : ( $i < $live && isset( $tops[ $parent ] ) ) ),
			];
		}
		return $out;
	}

	/** links_to() 要看的全部連結：[ 列（同 $page_links 的寫法）、前幾列是現在選單上有的、頂層的代稱 ]。 @param array<string,mixed> $config @return array{0:array,1:int,2:array<string,bool>} */
	private static function link_rows( array $config ): array {
		global $submenu;
		$rows  = self::$page_links;
		$known = [];
		$tops  = [];
		foreach ( $rows as [ $slug, $parent ] ) {
			$known[ self::slug_key( $slug ) ] = true;
			if ( null === $parent ) {
				$tops[ $slug ] = true;
			}
		}
		$moved = array_fill_keys( array_column( self::$display_moves, 'link' ), true ); // 換了上層顯示的那一列是原本連結的另一種寫法。
		foreach ( is_array( $submenu ) ? $submenu : [] as $parent => $subs ) {
			foreach ( is_array( $subs ) ? $subs : [] as $sub ) {
				$slug = is_array( $sub ) ? (string) ( $sub[2] ?? '' ) : '';
				if ( ! isset( $known[ self::slug_key( $slug ) ] ) && ! isset( $moved[ $slug ] ) ) {
					$rows[] = [ $slug, (string) $parent, (string) ( $sub[1] ?? '' ) ];
				}
			}
		}
		$live = count( $rows );
		foreach ( is_array( $config['ys_cart']['items'] ?? null ) ? $config['ys_cart']['items'] : [] as $item ) {
			if ( is_array( $item ) && 'sub' === ( $item['level'] ?? 'top' ) && is_string( $item['slug'] ?? null ) && ! isset( $known[ self::slug_key( $item['slug'] ) ] ) ) {
				$rows[] = [ $item['slug'], is_string( $item['parent_slug'] ?? null ) ? $item['parent_slug'] : '', '' ];
			}
		}
		return [ $rows, $live, $tops ];
	}

	/**
	 * v1.14.0：瀏覽器網址列上的參數。WordPress 後台每一頁都會把網址整理過再換到網址列（wp_admin_canonical_url()），在瀏覽器裡讀參數的頁面
	 * 看的是整理後的，不一定跟 $_GET 一樣。用 WordPress 整理時的同一組函式算，再照瀏覽器讀連結的方式還原（換行與定位字元不算）。
	 *
	 * @param array<string,mixed> $get
	 * @return array<string,mixed>
	 */
	private static function address_bar_args( array $get ): array {
		$url  = esc_url( remove_query_arg( wp_removable_query_args(), admin_url( 'admin.php' ) . '?' . http_build_query( $get, '', '&' ) ) );
		$url  = html_entity_decode( (string) preg_replace( '/&#(?:0*(?:9|10|13)|x0*[9ad]);/i', '', $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$args = [];
		wp_parse_str( explode( '?', explode( '#', $url, 2 )[0], 2 )[1] ?? '', $args );
		return $args;
	}

	/**
	 * v1.14.0：這次請求有沒有帶著這個連結全部的參數（GET、網址列、POST 任一邊；表單用別的欄位說要存哪一個分頁的也算）。
	 *
	 * @param array<string,mixed> $link links_to() 的一筆。
	 * @param array<string,mixed> $get
	 * @param array<string,mixed> $post
	 * @param array<string,mixed> $bar  address_bar_args()
	 */
	private static function link_matches( array $link, string $page, array $get, array $post, array $bar = [] ): bool {
		foreach ( $link['params'] as $name => $want ) {
			$field = self::LINK_FORM_FIELDS[ $page ][ $name ] ?? $name;
			$hit   = false;
			foreach ( [ $get[ $name ] ?? null, $bar[ $name ] ?? null, $post[ $name ] ?? null, $post[ $field ] ?? null ] as $got ) {
				$hit = $hit || ( isset( $link['flags'][ $name ] ) ? null !== $got : self::link_value_matches( $want, $got ) );
			}
			if ( ! $hit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * v1.14.0：連結的一個參數值比法：跟子集規則一樣（subset_value_matches()），另外先照 sanitize_text_field() 清過再比；陣列逐項比；
	 * 值是 0 時只認數字（文字轉成整數都是 0）。值裡還有 %xx 時解開再比（在瀏覽器裡換頁的程式會把路徑再解一次），最多三次。
	 *
	 * @param mixed $want
	 * @param mixed $got
	 */
	private static function link_value_matches( $want, $got ): bool {
		if ( is_array( $want ) ) {
			foreach ( $want as $name => $value ) {
				if ( ! is_array( $got ) || ! self::link_value_matches( $value, $got[ $name ] ?? null ) ) {
					return false;
				}
			}
			return true;
		}
		$want = (string) $want;
		if ( ! is_scalar( $got ) ) {
			return false;
		}
		$got = (string) $got;
		for ( $i = 0; $i <= 3; $i++ ) {
			if ( ( '0' !== $want || is_numeric( $got ) ) && ( self::subset_value_matches( $want, $got ) || self::subset_value_matches( $want, sanitize_text_field( $got ) ) ) ) {
				return true;
			}
			$raw = $got;
			$got = rawurldecode( $raw );
			if ( $got === $raw ) {
				break;
			}
		}
		return false;
	}

	/**
	 * v1.14.0：這個帳號側欄上有沒有另一個連結就是這次開的網址（只看 GET，值要一樣）、而且參數包含 $link 全部的參數。
	 *
	 * @param array<string,mixed>            $link
	 * @param array<int,array<string,mixed>> $links links_to()
	 * @param array<string,mixed>            $get
	 * @param array<string,mixed>            $config
	 */
	private static function shown_link_covers( array $link, array $links, string $page, array $get, array $config, int $user_id ): bool {
		foreach ( $links as $other ) {
			if ( ! $other['live'] || ! self::link_matches( $link, $page, $other['params'], [] ) ) {
				continue;
			}
			foreach ( $other['params'] as $name => $value ) {
				if ( ( $get[ $name ] ?? null ) !== $value ) {
					continue 2;
				}
			}
			if ( self::link_on_sidebar( $other, $config, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.14.0：這個連結（links_to() 的一筆）在某個帳號的側欄上看不看得到：自己過得了，而且上層（或改顯示的上層）看得到，或移到、複製到主選單的那一項看得到。
	 *
	 * @param array<string,mixed> $link
	 * @param array<string,mixed> $config
	 */
	private static function link_on_sidebar( array $link, array $config, int $user_id ): bool {
		[ 'slug' => $slug, 'parent' => $parent, 'cap' => $cap ] = $link;
		if ( '' !== $cap && ! user_can( $user_id, $cap ) ) {
			return false;
		}
		if ( null === $parent ) {
			return self::sidebar_allows( $slug, true, $config, $user_id );
		}
		$tops = [ $parent ];
		foreach ( is_array( $config['ys_cart']['items'] ?? null ) ? $config['ys_cart']['items'] : [] as $item ) {
			if ( ! is_array( $item ) || 'sub' !== ( $item['level'] ?? 'top' ) || ! is_string( $item['slug'] ?? null ) || self::slug_key( $item['slug'] ) !== $link['key']
				|| self::slug_key( (string) ( $item['parent_slug'] ?? '' ) ) !== self::slug_key( $parent ) ) {
				continue;
			}
			if ( ! empty( $item['promote_to_top'] ) && ! self::is_external_url( $slug ) ) {
				return self::sidebar_allows( self::promoted_menu_url( $slug, $parent ), true, $config, $user_id );
			}
			if ( is_string( $item['display_parent'] ?? null ) && '' !== trim( $item['display_parent'] ) ) {
				$tops[] = trim( $item['display_parent'] );
			}
		}
		if ( ! self::sidebar_allows( $slug, false, $config, $user_id, [], $parent ) ) {
			return false;
		}
		foreach ( $tops as $top ) {
			if ( self::sidebar_allows( $top, true, $config, $user_id ) ) {
				return true;
			}
		}
		return self::copy_allows( $slug, $parent, $config, $user_id );
	}

	/**
	 * v1.12.0：主選單分頁裡只管側欄連結的列的鍵（複製項、已移到主選單的連結、自訂連結）：這些列不能串聯。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,bool>
	 */
	public static function link_row_keys( array $config ): array {
		$links = self::copy_row_keys( $config ) + array_fill_keys( array_keys( self::promoted_page_keys( $config ) ), true );
		foreach ( is_array( $config['custom_items']['items'] ?? null ) ? $config['custom_items']['items'] : [] as $custom ) {
			$slug = is_array( $custom ) ? self::custom_menu_key( self::sanitize_custom_url( (string) ( $custom['url'] ?? '' ) ) ) : '';
			if ( '' !== $slug ) {
				$links[ self::slug_key( $slug ) ] = true;
			}
		}
		return $links;
	}

	/**
	 * v1.12.0：這一列能不能勾串聯（不看有沒有 access）：頂層列（主選單分頁的一般列、全部選單分頁 level=top），不是分隔、複製項、
	 * 自訂連結、已移到主選單的連結列、本外掛自己的頁面。
	 *
	 * @param array<string,mixed> $row
	 * @param array<string,bool>  $links link_row_keys()
	 */
	public static function cascade_row_ok( string $tab, array $row, array $links ): bool {
		$key = is_string( $row['slug'] ?? null ) ? self::slug_key( $row['slug'] ) : '';
		return empty( $row['separator'] ) && '' !== $key && ! self::is_own_page( $key )
			&& ( 'ys_cart' === $tab ? 'top' === ( $row['level'] ?? 'top' ) : ! isset( $links[ $key ] ) );
	}

	/**
	 * v1.12.0：存檔前拿掉不該有的 access_cascade。只有頂層列（主選單分頁的一般列、全部選單分頁 level=top）、而且有「誰看得到」時
	 * 留著；分隔、子選單列、複製項、自訂連結、已移到主選單的連結列、本外掛自己的頁面都拿掉。access_also 每一條的 cascade 也照同樣的
	 * 列條件清（那一條本身一定有 access）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>
	 */
	public static function strip_invalid_cascade( array $config ): array {
		$links = self::link_row_keys( $config );
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			if ( ! is_array( $config[ $tab ]['items'] ?? null ) ) {
				continue;
			}
			foreach ( $config[ $tab ]['items'] as $i => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$row_ok = self::cascade_row_ok( $tab, $item, $links );
				if ( array_key_exists( 'access_cascade', $item )
					&& ! ( true === $item['access_cascade'] && $row_ok && null !== self::sanitize_access( $item['access'] ?? null ) ) ) {
					unset( $config[ $tab ]['items'][ $i ]['access_cascade'] );
				}
				foreach ( is_array( $item['access_also'] ?? null ) ? $item['access_also'] : [] as $j => $entry ) {
					if ( is_array( $entry ) && array_key_exists( 'cascade', $entry ) && ! ( true === $entry['cascade'] && $row_ok ) ) {
						unset( $config[ $tab ]['items'][ $i ]['access_also'][ $j ]['cascade'] );
					}
				}
			}
		}
		return $config;
	}

	// ─────────────────────────────────────────────
	// v1.12.0：帶參數網址的「子集」規則（列上的 url_match＝'subset'；做成選項）
	//
	//   - 只在 <檔名>.php?page=X&k=v… 這種列上有效（subset_rule_parts()）：直接開的網址是 X 那一頁、而且帶著這一列全部的參數
	//     （其他參數不管）時，也照這一列的「誰看得到」擋（只看 block；管理員照那一列）。隱藏、角色、僅限本人照舊只管側欄連結。
	//   - 請求的參數看 $_GET 與 $_POST，任一邊符合就算；值去掉前後空白後不分大小寫相同，或兩邊 sanitize_key()／sanitize_title()
	//     後相同也算（外掛讀參數時常這樣清）；規則的值全是數字時，請求的值轉成整數後相同也算（absint()、(int)）；陣列不算。
	//     只會更嚴：參數只決定多套用哪一條擋的規則。
	//   - 外掛用別的方式讀參數時可能對不上：要確實擋一頁，請擋整頁（不帶參數的列）。
	// ─────────────────────────────────────────────

	/** v1.12.0：子集規則的參數名、值只收不用編碼的字元（值另外收 .）。 */
	private const SUBSET_NAME_RE  = '/^[A-Za-z0-9_\-]+$/';
	private const SUBSET_VALUE_RE = '/^[A-Za-z0-9_\-.]+$/';

	/**
	 * v1.12.0：<檔名>.php?page=X&k=v… 的列能不能當子集規則：回 [ 'page' => X 的鍵, 'params' => [ k => v ] ]，不能回 null。
	 * 要有 page、另外至少一個參數；參數名只有英數、_、-，值只有英數、_、-、.（不收 %xx、空值、陣列、重複的參數名）。
	 *
	 * @return array{page:string,params:array<string,string>}|null
	 */
	public static function subset_rule_parts( string $slug ): ?array {
		$slug = str_replace( '&amp;', '&', trim( $slug ) );
		if ( str_contains( $slug, '%' ) || 1 !== preg_match( '/^[a-z0-9_\-]+\.php\?(.+)$/i', $slug, $m ) ) {
			return null;
		}
		$page   = '';
		$params = [];
		foreach ( explode( '&', $m[1] ) as $pair ) {
			$kv = explode( '=', $pair, 2 );
			if ( 2 !== count( $kv ) || 1 !== preg_match( self::SUBSET_NAME_RE, $kv[0] ) ) {
				return null;
			}
			if ( 'page' === $kv[0] ) {
				if ( '' !== $page || '' === $kv[1] ) {
					return null;
				}
				$page = self::normalize_admin_slug( $kv[1] );
				continue;
			}
			if ( isset( $params[ $kv[0] ] ) || 1 !== preg_match( self::SUBSET_VALUE_RE, $kv[1] ) ) {
				return null;
			}
			$params[ $kv[0] ] = $kv[1];
		}
		return '' !== $page && [] !== $params ? [ 'page' => $page, 'params' => $params ] : null;
	}

	/**
	 * v1.12.0：設定裡的子集規則：頁的鍵 => [ [ 'params' => [ k => v ], 'access' => 清過的 access ], … ]。
	 * 只收勾了 url_match、寫法符合 subset_rule_parts()、access 是 block 的列（兩個分頁；複製項、自訂連結的代稱以 ./ 開頭，本來就不符合）。
	 * 沒有這種列時回 []（不查，現有的站零成本）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,array<int,array{params:array<string,string>,access:array<string,mixed>}>>
	 */
	private static function subset_rows( array $config ): array {
		return self::preview_table( 'subset', $config, static fn(): array => self::read_subset_rows( $config ) );
	}

	/** v1.15.0：subset_rows() 的本體。 @param array<string,mixed> $config @return array<string,array<int,array{params:array<string,string>,access:array<string,mixed>}>> */
	private static function read_subset_rows( array $config ): array {
		$out = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( is_array( $config[ $tab ]['items'] ?? null ) ? $config[ $tab ]['items'] : [] as $item ) {
				if ( ! is_array( $item ) || ! empty( $item['separator'] ) || ! is_string( $item['slug'] ?? null ) ) {
					continue;
				}
				// v1.12.0：列上的 url_match 配列上的 access；access_also 每一條看自己的 url_match。
				$accesses = 'subset' === ( $item['url_match'] ?? null ) ? [ self::sanitize_access( $item['access'] ?? null ) ] : [];
				foreach ( self::access_also_entries( $item['access_also'] ?? null ) as $entry ) {
					if ( 'subset' === ( $entry['url_match'] ?? null ) ) {
						$accesses[] = $entry['access'];
					}
				}
				$parts = [] === $accesses ? null : self::subset_rule_parts( $item['slug'] );
				if ( null === $parts || self::is_own_page( $parts['page'] ) ) {
					continue;
				}
				foreach ( $accesses as $access ) {
					if ( null !== $access && 'block' === $access['scope'] ) {
						$out[ $parts['page'] ][] = [ 'params' => $parts['params'], 'access' => $access ];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * v1.12.0：請求裡的一個值算不算子集規則的那個值（去掉前後空白後不分大小寫相同，或兩邊 sanitize_key()／sanitize_title() 後相同）。
	 * 規則的值全是數字（最多 18 位）時，請求的值照外掛常用的整數轉換（absint()、(int)）轉成整數後相同也算：05、5.0、5abc、-5 都算 5。
	 *
	 * @param mixed $got
	 */
	private static function subset_value_matches( string $want, $got ): bool {
		if ( ! is_scalar( $got ) ) {
			return false;
		}
		$got = trim( (string) $got );
		if ( 0 === strcasecmp( $got, $want ) ) {
			return true;
		}
		if ( '' !== $want && strlen( $want ) <= 18 && ctype_digit( $want ) && abs( (int) $got ) === (int) $want ) {
			return true;
		}
		$key = sanitize_key( $want );
		if ( '' !== $key && sanitize_key( $got ) === $key ) {
			return true;
		}
		$title = sanitize_title( $want );
		return '' !== $title && sanitize_title( $got ) === $title;
	}

	/**
	 * v1.12.0：這一頁的子集規則裡，有沒有參數都對得上、而且擋這個帳號的（直接網址；只看 block）。
	 *
	 * @param array<int,array{params:array<string,string>,access:array<string,mixed>}> $rules
	 * @param array<string,mixed>                                                      $get
	 * @param array<string,mixed>                                                      $post
	 * @param array<int,string>                                                        $roles
	 */
	private static function subset_denies( array $rules, array $get, array $post, int $user_id, array $roles, bool $is_super ): bool {
		foreach ( $rules as $rule ) {
			$all = true;
			foreach ( $rule['params'] as $name => $want ) {
				if ( ! self::subset_value_matches( $want, $get[ $name ] ?? null ) && ! self::subset_value_matches( $want, $post[ $name ] ?? null ) ) {
					$all = false;
					break;
				}
			}
			if ( $all && ! self::access_allows( $rule['access'], $user_id, $roles, $is_super ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.12.0：側欄上帶參數的連結（<檔名>.php?page=X&…，移到主選單的也是這個寫法）：網址符合某條子集規則、而且擋這個帳號時，
	 * 連結也藏。複製到主選單的連結不用另外看：原子選單藏了，複製項就不會出現（insert_top_level_copies()）。
	 *
	 * @param array<string,array<int,array{params:array<string,string>,access:array<string,mixed>}>> $subset subset_rows()
	 * @param array<int,string>                                                                     $roles
	 */
	private static function subset_link_denies( array $subset, string $key, int $user_id, array $roles, bool $is_super ): bool {
		$link = wp_specialchars_decode( $key );
		if ( 1 !== preg_match( '/^[a-z0-9_\-]+\.php\?(.+)$/i', $link, $m ) ) {
			return false;
		}
		$args = [];
		wp_parse_str( $m[1], $args );
		$page = is_string( $args['page'] ?? null ) ? self::normalize_admin_slug( trim( str_replace( '\\', '/', $args['page'] ), '/' ) ) : '';
		return '' !== $page && isset( $subset[ $page ] ) && ! self::is_own_page( $page )
			&& self::subset_denies( $subset[ $page ], $args, [], $user_id, $roles, $is_super );
	}

	/**
	 * v1.12.0：某個帳號直接開「頁 X＋這些參數」進不進得去（守門的同一套判斷，含子集規則）。
	 * 對外介面 YSAdminMenuApi::url_allows() 收到帶參數的寫法時、以某位使用者試算帶參數的列時用。
	 *
	 * @param array<string,mixed> $params 網址上的參數（page 以外的也可以帶，會被忽略）。
	 * @param array<string,mixed> $config
	 */
	public static function url_allows_with_params( string $page, array $params, array $config, int $user_id ): bool {
		return self::page_access_decision( self::normalize_admin_slug( $page ), $config, $user_id, self::is_super_user( $user_id ), [ 'get' => $params, 'post' => [] ] );
	}

	/**
	 * v1.12.0：存檔前拿掉不該有的 url_match：只有寫法符合 subset_rule_parts()、「誰看得到」是 block 的列留著
	 * （不限、只藏選單、複製項、自訂連結、沒有其他參數的列、本外掛自己的頁面都拿掉）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>
	 */
	public static function strip_invalid_url_match( array $config ): array {
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			if ( ! is_array( $config[ $tab ]['items'] ?? null ) ) {
				continue;
			}
			foreach ( $config[ $tab ]['items'] as $i => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$row_ok = self::url_match_row_ok( $item );
				if ( array_key_exists( 'url_match', $item ) && ! ( 'subset' === $item['url_match'] && $row_ok && self::blocks_url( $item['access'] ?? null ) ) ) {
					unset( $config[ $tab ]['items'][ $i ]['url_match'] );
				}
				// v1.12.0：access_also 每一條的 url_match 照同樣的條件（看那一條自己的 access）。
				foreach ( is_array( $item['access_also'] ?? null ) ? $item['access_also'] : [] as $j => $entry ) {
					if ( is_array( $entry ) && array_key_exists( 'url_match', $entry )
						&& ! ( 'subset' === $entry['url_match'] && $row_ok && self::blocks_url( $entry['access'] ?? null ) ) ) {
						unset( $config[ $tab ]['items'][ $i ]['access_also'][ $j ]['url_match'] );
					}
				}
			}
		}
		return $config;
	}

	/**
	 * v1.12.0：這一列能不能勾「也擋帶這些參數的網址」（不看 access）：寫法符合 subset_rule_parts()、不是分隔、不是本外掛自己的頁面。
	 *
	 * @param array<string,mixed> $row
	 */
	public static function url_match_row_ok( array $row ): bool {
		$parts = empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ? self::subset_rule_parts( $row['slug'] ) : null;
		return null !== $parts && ! self::is_own_page( $parts['page'] );
	}

	/**
	 * v1.12.0：清過的 access 是不是會擋網址（不是 null，也不是只藏選單）。
	 *
	 * @param mixed $access
	 */
	public static function blocks_url( $access ): bool {
		$access = self::sanitize_access( $access );
		return null !== $access && 'block' === $access['scope'];
	}

	/** @return array<int,string> */
	private static function user_roles_of( int $user_id ): array {
		$user = $user_id > 0 ? self::person( $user_id ) : false;
		return $user ? array_map( 'sanitize_key', (array) $user->roles ) : [];
	}

	/** v1.7.0：access 的「管理員」（跟 access_decision() 的放行條件相同）。v1.15.0：試算時直接問目前這個人（站上沒有的帳號用編號問，每問一次就查一次資料庫），只問一次。 */
	private static function is_super_user( int $user_id ): bool {
		if ( null !== self::$preview_tables && get_current_user_id() === $user_id ) {
			return self::preview_table( 'super', [ $user_id ], static fn(): bool => is_super_admin() || current_user_can( 'manage_network' ) );
		}
		return is_super_admin( $user_id ) || user_can( $user_id, 'manage_network' );
	}

	/**
	 * v1.7.0：這個帳號在這個選單或網址會不會被 access 擋下。
	 *
	 * 側欄、工具列（$for_url＝false）：只藏選單的列也算；導覽列（nav_target()）另外看它指向的那一頁會不會擋網址（點了也進不去，跟著藏）。
	 * 直接網址（$for_url＝true）：只藏選單的列不算。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function access_denies( string $slug, array $config, int $user_id, bool $for_url, ?string $parent = null, ?bool $is_super = null ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$index = self::access_rows( $config );
		if ( [] === $index ) {
			return false;
		}
		return self::index_denies( $index, $slug, $user_id, self::user_roles_of( $user_id ), $is_super ?? self::is_super_user( $user_id ), $for_url, $parent, self::cascade_context( $config ), self::subset_rows( $config ) );
	}

	/**
	 * v1.12.0：$cascade（cascade_context()）不是 null 時，這一頁自己沒有規則（access 列或舊 roles 規則；移到主選單的連結另外看它那一頁）
	 * 就看它的上層：任何一個勾了串聯的上層擋這個帳號就擋（cascade_denies()）。側欄只藏選單的上層也算，直接網址只看 block，
	 * 跟這一頁自己有這一列一樣。「自己有規則」看 $cascade['own_access'] 與 $cascade['own']，不看 $index：$index 也收移轉來的限制
	 * （access_also），那幾條照樣在上面擋，但不算自己的規則，上層照樣要過。
	 *
	 * v1.12.0：側欄（$for_url＝false）上帶參數的連結，網址符合某條子集規則（$subset）、而且擋這個帳號時也藏。
	 *
	 * @param array<string, array<int, array<string,mixed>>> $index   access_rows()
	 * @param array<int,string>                              $roles
	 * @param array<string,mixed>|null                       $cascade cascade_context()
	 * @param array<string,mixed>                            $subset  subset_rows()
	 */
	private static function index_denies( array $index, string $slug, int $user_id, array $roles, bool $is_super, bool $for_url, ?string $parent, ?array $cascade = null, array $subset = [] ): bool {
		$key = self::slug_key( $slug );
		if ( '' === $key || self::is_own_page( $key ) ) {
			return false;
		}
		foreach ( $index[ $key ] ?? [] as $access ) {
			if ( ( ! $for_url || 'block' === $access['scope'] ) && ! self::access_allows( $access, $user_id, $roles, $is_super ) ) {
				return true;
			}
		}
		if ( null !== $cascade && ! isset( $cascade['own_access'][ $key ] ) && ! isset( $cascade['own'][ $key ] ) ) {
			$page = $cascade['promoted'][ $key ] ?? $key;
			if ( ! isset( $cascade['own_access'][ $page ] ) && ! isset( $cascade['own'][ $page ] ) && ! self::is_own_page( $page )
				&& self::cascade_denies( $cascade, $page, $page === $key ? $parent : null, $user_id, $roles, $is_super, $for_url ) ) {
				return true;
			}
		}
		if ( $for_url ) {
			return false;
		}
		if ( [] !== $subset && self::subset_link_denies( $subset, $key, $user_id, $roles, $is_super ) ) {
			return true;
		}
		$target = self::nav_target( $key, $parent );
		return $target !== $key && self::index_denies( $index, $target, $user_id, $roles, $is_super, true, null, $cascade, $subset );
	}

	/**
	 * v1.7.0：側欄套用 access（每個帳號都套；管理員只在列上選了「也套用到管理員」或帳號被指定時才會被擋）。
	 *
	 * @param array<string,mixed> $config
	 * @param array<int,string>   $user_roles
	 */
	private static function apply_access_rules( array $config, int $user_id, array $user_roles ): void {
		global $menu, $submenu;
		self::$access_hidden = [ 'top' => [], 'sub' => [] ];
		self::$deferred_rows = [];
		$index               = self::access_rows( $config );
		if ( [] === $index ) {
			return;
		}
		$is_super = self::is_super_user( $user_id );
		$cascade  = self::cascade_context( $config );
		$subset   = self::subset_rows( $config );
		if ( is_array( $menu ) ) {
			foreach ( $menu as $position => $item ) {
				if ( is_array( $item ) && '' !== (string) ( $item[2] ?? '' )
					&& self::index_denies( $index, (string) $item[2], $user_id, $user_roles, $is_super, false, null, $cascade, $subset ) ) {
					self::$access_hidden['top'][] = $item;
					unset( $menu[ $position ] );
				}
			}
		}
		if ( is_array( $submenu ) ) {
			foreach ( $submenu as $parent => $rows ) {
				if ( ! is_array( $rows ) ) {
					continue;
				}
				foreach ( $rows as $idx => $sub ) {
					if ( is_array( $sub ) && '' !== (string) ( $sub[2] ?? '' )
						&& self::index_denies( $index, (string) $sub[2], $user_id, $user_roles, $is_super, false, (string) $parent, $cascade, $subset ) ) {
						self::$access_hidden['sub'][ (string) $parent ][] = $sub;
						// 只藏選單、而且就是目前這一頁：先留著。WordPress 在 admin_menu 之後靠這一列找回外掛頁（?page=）的上層，
						// 拿掉的話 user_can_access_admin_page() 找不到 page hook，連照設定進得去的人都回 403。輸出側欄前才拿掉。
						if ( self::copy_matches_request( (string) $sub[2] )
							&& ! self::index_denies( $index, (string) $sub[2], $user_id, $user_roles, $is_super, true, (string) $parent, $cascade, $subset ) ) {
							self::$deferred_rows[] = [ (string) $parent, (string) $sub[2] ];
							continue;
						}
						unset( $submenu[ $parent ][ $idx ] );
					}
				}
			}
		}
	}

	/**
	 * v1.13.0：WordPress 換過代稱的頂層選單（replaced_parent()；例：只能管分類的帳號，「文章」是「分類」那一頁）：原本那個選單設的隱藏、
	 * 角色、僅限本人、「誰看得到」照樣管它。以前只比代稱，對不到，設定頁上藏起來的選單這些帳號還是看得到。
	 *
	 * 不管：「使用者」換成的「個人資料」（每個帳號自己的頁，設定頁上有它自己的列）；換成的那一頁已移到主選單（設定頁上有它自己的列）。
	 * 使用者的可見清單照它自己的網址看，跟以前一樣。
	 *
	 * @param array<string,mixed> $config
	 * @param array<int,string>   $user_roles
	 */
	private static function apply_rules_to_replaced_tops( array $config, int $user_id, array $user_roles ): void {
		global $menu;
		$moved = null;
		foreach ( is_array( $menu ) ? $menu : [] as $position => $item ) {
			$now = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			$was = self::original_parent( $now );
			if ( '' === $was || 'users.php' === $was ) {
				continue;
			}
			$moved ??= self::promoted_page_keys( $config );
			if ( isset( $moved[ self::slug_key( $now ) ] ) ) {
				continue;
			}
			$owner = self::self_only_uid_for_slug( $was, $config );
			if ( self::access_denies( $was, $config, $user_id, false ) ) {
				self::$access_hidden['top'][] = $item;
				unset( $menu[ $position ] );
			} elseif ( $owner > 0 ? $owner !== $user_id
				: ( ! self::is_super_user( $user_id ) && ! self::passes_item_rules( self::normalize_admin_slug( $was ), $config, $user_roles ) ) ) {
				unset( $menu[ $position ] );
			}
		}
	}

	/**
	 * v1.7.0：只藏選單、留到輸出前才拿掉的子選單列：[ 上層, slug ]（apply_access_rules() 記、detach_deferred_rows() 拿掉）。
	 *
	 * @var array<int, array{0:string,1:string}>
	 */
	private static array $deferred_rows = [];

	/** v1.7.0：這一列是不是只藏選單、等輸出前才拿掉（複製項不能拿它當來源）。 */
	private static function is_deferred( string $parent, string $slug ): bool {
		foreach ( self::$deferred_rows as [ $p, $s ] ) {
			if ( $p === $parent && $s === $slug ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * v1.7.0：輸出側欄前拿掉 apply_access_rules() 留著的列；上層只剩它自己那一列或空了就不再展開（跟 WordPress 一樣）。
	 * WordPress 收尾時（wp-admin/includes/menu.php）上層因為還有這一列而留著：子選單空了、這個帳號又沒有上層本身的權限
	 * （$_wp_menu_nopriv）時，跟 WordPress 一樣連上層一起拿掉，側欄才不會多一條空白的頂層列。
	 */
	private static function detach_deferred_rows(): void {
		global $submenu, $menu, $_wp_menu_nopriv;
		$rows                = self::$deferred_rows;
		self::$deferred_rows = [];
		if ( [] === $rows || ! is_array( $submenu ) ) {
			return;
		}
		foreach ( $rows as [ $parent, $slug ] ) {
			if ( ! is_array( $submenu[ $parent ] ?? null ) ) {
				continue;
			}
			foreach ( $submenu[ $parent ] as $idx => $sub ) {
				if ( is_array( $sub ) && (string) ( $sub[2] ?? '' ) === $slug ) {
					unset( $submenu[ $parent ][ $idx ] );
				}
			}
			$submenu[ $parent ] = array_values( $submenu[ $parent ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( [] === $submenu[ $parent ] || ( 1 === count( $submenu[ $parent ] ) && (string) ( $submenu[ $parent ][0][2] ?? '' ) === $parent ) ) {
				unset( $submenu[ $parent ] );
				if ( isset( $_wp_menu_nopriv[ $parent ] ) && is_array( $menu ) ) {
					foreach ( $menu as $k => $m ) {
						if ( is_array( $m ) && (string) ( $m[2] ?? '' ) === $parent ) {
							unset( $menu[ $k ] );
						}
					}
				}
			}
		}
	}

	/**
	 * v1.7.0：這次請求被 access 從側欄拿掉的項目。設定頁照樣列出它們（YSPermissionController 的列舉），
	 * 不然管理員把自己排除之後（「也套用到管理員」、指定帳號），那一列就從表上消失、改不回來。
	 *
	 * @var array{top:array<int,array<int|string,mixed>>,sub:array<string,array<int,array<int|string,mixed>>>}
	 */
	private static array $access_hidden = [ 'top' => [], 'sub' => [] ];

	/**
	 * @return array{top:array<int,array<int|string,mixed>>,sub:array<string,array<int,array<int|string,mixed>>>}
	 */
	public static function access_hidden_items(): array {
		return self::$access_hidden;
	}

	/**
	 * v1.7.0：側欄「僅限本人」實際生效的帳號（同一個選單在兩個分頁都有列時，後面的列蓋前面；設定頁兩個分頁都顯示這個值）。
	 *
	 * @param array<string,mixed>|null $config
	 */
	public static function effective_self_only_uid( string $slug, ?array $config = null ): int {
		return self::sidebar_self_only_uid( self::normalize_admin_slug( $slug ), $config ?? self::get_config() );
	}

	/**
	 * v1.7.0：effective_self_only_uid() 整份一次算好：鍵 => 帳號（設定頁每一列都要查；逐列重掃整份設定，列一多就慢）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,int>
	 */
	public static function sidebar_self_only_map( array $config ): array {
		$map = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $section ) {
			foreach ( self::rule_rows( $config, $section ) as $item ) {
				if ( is_array( $item ) && ! empty( $item['slug'] ) && (int) ( $item['self_only_uid'] ?? 0 ) > 0 ) {
					$map[ self::normalize_admin_slug( (string) $item['slug'] ) ] = (int) $item['self_only_uid'];
				}
			}
		}
		return $map;
	}

	/**
	 * v1.7.0：直接開網址時「僅限本人」看的帳號（1.4.0 起看第一列）。跟 effective_self_only_uid() 不同＝兩個分頁的設定不一致。
	 *
	 * @param array<string,mixed>|null $config
	 */
	public static function url_self_only_uid( string $slug, ?array $config = null ): int {
		return self::self_only_uid_for_slug( $slug, $config ?? self::get_config() );
	}

	// ─────────────────────────────────────────────
	// v1.7.0：新出現的頂層選單（defaults.new_items_visibility）
	// ─────────────────────────────────────────────

	/** WordPress 核心的頂層選單（不算「新出現」）。 */
	private const CORE_TOP_SLUGS = [
		'index.php'               => true,
		'edit.php'                => true,
		'upload.php'              => true,
		'link-manager.php'        => true,
		'edit.php?post_type=page' => true,
		'edit-comments.php'       => true,
		'themes.php'              => true,
		'site-editor.php'         => true,
		'plugins.php'             => true,
		'users.php'               => true,
		'profile.php'             => true,
		'tools.php'               => true,
		'options-general.php'     => true,
	];

	/**
	 * v1.7.0：「新出現的頂層選單只給管理者看」（defaults.new_items_visibility＝managers_only）。
	 *
	 * 設定裡兩個分頁都沒有這一列的頂層選單（主選單分頁存過之後才裝的外掛加的），只有能使用本外掛的帳號
	 * （YSAccess::can_manage()）在側欄看得到；管理者在主選單分頁存一次（列進設定）之後照一般規則。只管側欄，網址照樣進得去。
	 * 不算新的：WordPress 核心選單、分隔列與分組、已移到主選單的項目、自訂連結、本外掛的選單。
	 * 主選單分頁從沒存過（沒有頂層列）時不做任何事。v1.14.0：存過、後來還原成建議排序的，照樣作用。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function hide_new_top_items( array $config ): void {
		global $menu;
		$rows = (array) ( $config['wp_native']['items'] ?? [] );
		if ( 'managers_only' !== ( $config['defaults']['new_items_visibility'] ?? null ) || ! is_array( $menu )
			|| ( ! self::has_top_level_rows( $rows ) && [] === array_filter( $rows, [ self::class, 'is_unplaced_row' ] ) )
			|| \YangSheep\AdminMenu\Access\YSAccess::can_manage() ) {
			return;
		}
		$known = self::known_top_keys( $config );
		foreach ( $menu as $position => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug    = (string) ( $item[2] ?? '' );
			$classes = (string) ( $item[4] ?? '' );
			if ( '' === $slug || false !== strpos( $classes, 'wp-menu-separator' ) || false !== strpos( $classes, 'ys-am-' ) ) {
				continue;
			}
			$key = self::slug_key( $slug );
			$was = self::slug_key( self::original_parent( $slug ) ); // v1.13.0：WordPress 換過代稱的，原本那個選單不是新的就不算新的。
			if ( isset( $known[ $key ] ) || isset( $known[ $was ] ) || array_key_exists( $key, self::CORE_TOP_SLUGS ) || array_key_exists( $was, self::CORE_TOP_SLUGS ) || self::is_own_page( $key ) ) {
				continue;
			}
			unset( $menu[ $position ] );
		}
	}

	/**
	 * v1.7.0：設定裡已經有列的選單（兩個分頁的每一列，加上已移到主選單項目的頂層連結）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,bool>
	 */
	private static function known_top_keys( array $config ): array {
		$known = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $row ) {
				if ( ! is_array( $row ) || ! is_string( $row['slug'] ?? null ) || '' === $row['slug'] ) {
					continue;
				}
				$known[ self::slug_key( $row['slug'] ) ] = true;
				if ( ! empty( $row['promote_to_top'] ) ) {
					$known[ self::slug_key( self::promoted_menu_url( $row['slug'], (string) ( $row['parent_slug'] ?? '' ) ) ) ] = true;
				}
			}
		}
		return $known;
	}

	// ─────────────────────────────────────────────
	// v1.7.0：自訂連結（custom_items.items[] = { url, title }）
	//
	// 選單代稱（$menu[2]）是 custom_menu_key()：http(s) 網址照原樣，wp-admin 底下的頁面前面加 "./"。排序、圖示、角色、隱藏、
	// 僅限本人、access、開新分頁都存在主選單分頁以代稱為 slug 的那一列，跟一般頂層項同一套欄位；這些規則只管這個連結，
	// 不會套到網址相同的那一頁（連到 post-new.php 的自訂連結設了僅限本人，其他人的「新增文章」照舊）。
	// ─────────────────────────────────────────────

	/** v1.7.0：自訂連結最多幾個。 */
	public const MAX_CUSTOM_ITEMS = 50;

	/**
	 * v1.7.0：自訂連結的網址：http(s) 完整網址，或 wp-admin 底下的頁面（例：edit.php?post_status=draft、admin.php?page=x）。
	 * 其他寫法（javascript:、跳出 wp-admin 的相對路徑、含引號／角括號／空白／反斜線）回空字串。
	 */
	public static function sanitize_custom_url( string $url ): string {
		$url = trim( wp_specialchars_decode( $url ) );
		if ( '' === $url || strlen( $url ) > 2000 || preg_match( '/[\'"<>\s\\\\]/', $url ) ) {
			return '';
		}
		if ( preg_match( '#^https?://[^/?\#]+#i', $url ) ) {
			$clean = function_exists( 'esc_url_raw' ) ? (string) esc_url_raw( $url, [ 'http', 'https' ] ) : $url;
			return ( '' !== $clean && ! preg_match( '/[\'"<>\s\\\\]/', $clean ) ) ? $clean : '';
		}
		return preg_match( '#^[a-z0-9_\-]+\.php(\?[^\#]*)?(\#.*)?$#i', $url ) ? $url : '';
	}

	/**
	 * v1.7.0：自訂連結的選單代稱（$menu[2]，也是主選單分頁那一列的 slug）；網址不合規回空字串。
	 *   - http(s) 網址：網址本身。
	 *   - wp-admin 底下的頁面：前面加 "./"（同 copy_menu_key()）。瀏覽器解析出同一個網址，但字串跟原本那一頁不同，
	 *     自訂連結那一列的規則只管這個連結；直接開網址照原本那一頁的設定。
	 */
	public static function custom_menu_key( string $url ): string {
		$url = self::sanitize_custom_url( $url );
		if ( '' === $url ) {
			return '';
		}
		return preg_match( '#^https?://#i', $url ) ? $url : './' . $url;
	}

	/**
	 * v1.7.0：把自訂連結加進側欄（頂層，排在最後；主選單分頁排過序的照順序）。
	 * 網址已經是側欄上的頂層選單、或跟「複製到主選單」的項目同一個代稱時不加（同一個連結不出現兩次）。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function insert_custom_items( array $config ): void {
		global $menu;
		$items = $config['custom_items']['items'] ?? [];
		if ( empty( $items ) || ! is_array( $items ) || ! is_array( $menu ) ) {
			return;
		}
		$present = [];
		foreach ( $menu as $m ) {
			if ( is_array( $m ) && isset( $m[2] ) ) {
				$present[ self::slug_key( (string) $m[2] ) ] = true;
			}
		}
		$copy_keys = self::copy_row_keys( $config );
		foreach ( array_slice( array_values( $items ), 0, self::MAX_CUSTOM_ITEMS ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$url   = self::sanitize_custom_url( (string) ( $item['url'] ?? '' ) );
			$title = trim( wp_strip_all_tags( (string) ( $item['title'] ?? '' ) ) );
			$slug  = self::custom_menu_key( $url );
			$key   = '' !== $slug ? self::slug_key( $slug ) : '';
			if ( '' === $key || '' === $title || isset( $present[ $key ] ) || isset( $present[ self::slug_key( $url ) ] ) || isset( $copy_keys[ $key ] ) ) {
				continue;
			}
			$present[ $key ] = true;
			$id              = 'ys-am-custom-' . substr( md5( $url ), 0, 10 );
			self::append_menu_entry( [ $title, 'read', $slug, $title, 'menu-top ys-am-custom menu-top-' . $id, $id, 'dashicons-admin-links' ] );
		}
	}

	// ─────────────────────────────────────────────
	// v1.7.0：圖示、開新分頁、頁面標題
	// ─────────────────────────────────────────────

	/**
	 * v1.7.0：主選單分頁任何頂層列都可以換圖示（以前只有複製項會用；已移到主選單的項目存了圖示也沒有套用，一併修正）。
	 * 複製項的圖示在插入時已經套用（複製項自己的列不在 rule_rows() 裡）。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function apply_top_level_icons( array $config ): void {
		global $menu;
		if ( ! is_array( $menu ) ) {
			return;
		}
		$now = self::looks_for_swapped_tops( (array) ( $config['ys_cart']['items'] ?? [] ) );
		foreach ( self::rule_rows( $config, 'wp_native' ) as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) || ! isset( $row['icon'] ) ) {
				continue;
			}
			$icon = self::sanitize_menu_icon( (string) $row['icon'] );
			if ( '' === $icon ) {
				continue;
			}
			foreach ( self::matching_rows( $menu, $now[ $row['slug'] ] ?? $row['slug'] ) as $k ) {
				$menu[ $k ][6] = $icon; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 選單管理外掛本來就在調整側欄。
			}
		}
	}

	/** v1.7.0：這次請求有沒有要開新分頁的選單（有才輸出 footer script）。 */
	private static bool $has_new_tab = false;

	/**
	 * v1.7.0：列上設了「開新分頁」（target＝_blank）的選單加上 ys-am-newtab class，footer 的 script 把連結改成開新分頁。
	 * 頂層看主選單分頁的列（複製項、已移到主選單的項目、自訂連結都在這裡）與全部選單分頁的頂層列；子選單看全部選單分頁的子選單列。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function mark_new_tab_items( array $config ): void {
		global $menu, $submenu;
		self::$has_new_tab = false;
		$now = self::looks_for_swapped_tops( (array) ( $config['ys_cart']['items'] ?? [] ) );
		$top = [];
		$sub = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $row ) {
				if ( ! is_array( $row ) || '_blank' !== ( $row['target'] ?? null ) || ! is_string( $row['slug'] ?? null ) ) {
					continue;
				}
				if ( 'ys_cart' === $tab && 'sub' === (string) ( $row['level'] ?? 'top' ) ) {
					$sub[ self::slug_key( $row['slug'] ) ] = true;
				} else {
					$top[ self::slug_key( $now[ $row['slug'] ] ?? $row['slug'] ) ] = true;
				}
			}
		}
		if ( [] === $top && [] === $sub ) {
			return;
		}
		foreach ( is_array( $menu ) ? $menu : [] as $k => $m ) {
			if ( is_array( $m ) && isset( $top[ self::slug_key( (string) ( $m[2] ?? '' ) ) ] ) ) {
				$menu[ $k ][4]     = trim( (string) ( $m[4] ?? '' ) . ' ys-am-newtab' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				self::$has_new_tab = true;
			}
		}
		foreach ( is_array( $submenu ) ? $submenu : [] as $parent => $rows ) {
			foreach ( is_array( $rows ) ? $rows : [] as $idx => $s ) {
				if ( is_array( $s ) && isset( $sub[ self::slug_key( (string) ( $s[2] ?? '' ) ) ] ) ) {
					$submenu[ $parent ][ $idx ][4] = trim( (string) ( $s[4] ?? '' ) . ' ys-am-newtab' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
					self::$has_new_tab             = true;
				}
			}
		}
	}

	/** v1.7.0：footer：開新分頁的選單連結加上 target 與 rel。 */
	public static function print_menu_link_fix(): void {
		if ( ! self::$has_new_tab ) {
			return;
		}
		// v1.12.0：名稱後面多一段只給讀屏的「（另開分頁）」（WordPress 的 screen-reader-text，畫面上看不到），同一個連結只加一次。
		$note = (string) wp_json_encode( __( '（另開分頁）', 'ys-admin-menu' ) );
		echo '<script id="ys-am-new-tab">document.querySelectorAll("#adminmenu a.ys-am-newtab").forEach(function(a){'
			. 'a.setAttribute("target","_blank");a.setAttribute("rel","noopener noreferrer");'
			. 'if(!a.querySelector(".ys-am-newtab-note")){var s=document.createElement("span");'
			. 's.className="screen-reader-text ys-am-newtab-note";s.textContent=' . $note . ';'
			. '(a.querySelector(".wp-menu-name")||a).appendChild(s);}});</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串，翻譯字經 wp_json_encode。
	}

	/**
	 * v1.7.0：「改名時頁面標題也跟著改」（defaults.rename_page_titles，預設關）：改過名稱的選單，頁面標題（$menu／$submenu 第 4 欄，
	 * WordPress 拿它當外掛頁面的標題）也換成自訂名稱。瀏覽器分頁的標題另外在 admin_title 換（filter_admin_title()）。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function apply_page_titles( array $config ): void {
		global $menu, $submenu;
		if ( empty( $config['defaults']['rename_page_titles'] ) ) {
			return;
		}
		$name_of = static fn( $row ): string => is_array( $row ) && ! empty( $row['title_override'] ) ? trim( wp_strip_all_tags( (string) $row['title_override'] ) ) : '';
		foreach ( (array) ( $config['ys_cart']['items'] ?? [] ) as $row ) {
			$name = $name_of( $row );
			if ( '' === $name || ! is_string( $row['slug'] ?? null ) ) {
				continue;
			}
			if ( 'sub' === (string) ( $row['level'] ?? 'top' ) ) {
				$parent = self::submenu_parent( (string) ( $row['parent_slug'] ?? '' ) );
				foreach ( null !== $parent && is_array( $submenu[ $parent ] ?? null ) ? self::matching_rows( $submenu[ $parent ], $row['slug'] ) : [] as $k ) {
					$submenu[ $parent ][ $k ][3] = $name; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			} elseif ( is_array( $menu ) ) {
				foreach ( self::matching_rows( $menu, $row['slug'] ) as $k ) {
					$menu[ $k ][3] = $name; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
		}
		// 頂層的名稱以主選單分頁為準（跟側欄的改名一樣）。
		foreach ( self::rule_rows( $config, 'wp_native' ) as $row ) {
			$name = $name_of( $row );
			if ( '' !== $name && is_string( $row['slug'] ?? null ) && is_array( $menu ) ) {
				foreach ( self::matching_rows( $menu, $row['slug'] ) as $k ) {
					$menu[ $k ][3] = $name; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
		}
	}

	/**
	 * v1.7.0：瀏覽器分頁的標題（admin_title）：目前這一頁的選單改過名稱時，換掉標題裡的原名。
	 * WordPress 核心頁面（文章、設定…）的標題由頁面自己決定，只能在這裡換；外掛頁面在 apply_page_titles() 已經換好。
	 *
	 * @param mixed $admin_title
	 * @param mixed $title
	 * @return mixed
	 */
	public static function filter_admin_title( $admin_title, $title = '' ) {
		if ( ! is_string( $admin_title ) || ! is_string( $title ) || '' === $title ) {
			return $admin_title;
		}
		$config = self::get_config();
		if ( empty( $config['defaults']['rename_page_titles'] ) ) {
			return $admin_title;
		}
		$name = self::current_page_title_override( $config );
		if ( '' === $name || $name === $title ) {
			return $admin_title;
		}
		$pos = strpos( $admin_title, $title );
		return false === $pos ? $admin_title : substr_replace( $admin_title, $name, $pos, strlen( $title ) );
	}

	/**
	 * v1.7.0：目前這一頁的自訂名稱：子選單列優先，其次頂層列（主選單分頁的列蓋全部選單分頁的列）；沒有回空字串。
	 *
	 * @param array<string,mixed> $config
	 */
	private static function current_page_title_override( array $config ): string {
		$page = self::current_guard_page(); // v1.13.0：分類列表頁帶上分類，以前對不到。
		if ( '' === $page ) {
			return '';
		}
		$match = static fn( $row ): bool => is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['title_override'] )
			&& is_string( $row['slug'] ?? null ) && self::slug_key( $row['slug'] ) === $page;
		foreach ( (array) ( $config['ys_cart']['items'] ?? [] ) as $row ) {
			if ( $match( $row ) && 'sub' === (string) ( $row['level'] ?? 'top' ) ) {
				return trim( wp_strip_all_tags( (string) $row['title_override'] ) );
			}
		}
		$name = '';
		foreach ( [ 'ys_cart', 'wp_native' ] as $tab ) {
			foreach ( self::rule_rows( $config, $tab ) as $row ) {
				if ( $match( $row ) && 'sub' !== (string) ( $row['level'] ?? 'top' ) ) {
					$name = trim( wp_strip_all_tags( (string) $row['title_override'] ) );
				}
			}
		}
		return $name;
	}

	// ─────────────────────────────────────────────
	// v1.7.0：子選單分組標題
	// ─────────────────────────────────────────────

	/**
	 * v1.7.0：子選單分組標題：全部選單分頁「新增子選單標題」加的列（ys_cart.items 裡 separator＋subhead＋parent_slug）。
	 * 依順序值插在那個上層的子選單之間：排在第一個順序值比它大的子選單前面（父選單自己那一列永遠在最前面）。
	 * 標題不會排在第一個（WordPress 拿第一個子選單當頂層的連結）；後面沒有選單的標題在輸出前拿掉（prune_empty_submenu_headings()）。
	 * 1.7.0 以前全部選單分頁的分隔列沒有 subhead，照舊只是設定頁上的分組，側欄不顯示。
	 *
	 * @param array<int, mixed> $ys_cart_items
	 */
	private static function insert_submenu_headings( array $ys_cart_items ): void {
		global $submenu;
		$any = false;
		foreach ( $ys_cart_items as $item ) {
			if ( is_array( $item ) && ! empty( $item['separator'] ) && ! empty( $item['subhead'] ) ) {
				$any = true;
				break;
			}
		}
		if ( ! $any || ! is_array( $submenu ) ) {
			return;
		}
		$heads  = []; // 實際上層 => [ [ order, 標題 ], … ]
		$orders = []; // 實際上層 => [ 實際 slug => order ]
		foreach ( $ys_cart_items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['parent_slug'] ?? null ) || '' === $item['parent_slug'] ) {
				continue;
			}
			$parent = self::submenu_parent( $item['parent_slug'] );
			if ( null === $parent || ! is_array( $submenu[ $parent ] ?? null ) ) {
				continue;
			}
			if ( ! empty( $item['separator'] ) ) {
				$title = trim( wp_strip_all_tags( (string) ( $item['title'] ?? '' ) ) );
				if ( ! empty( $item['subhead'] ) && '' !== $title ) {
					$heads[ $parent ][] = [ (int) ( $item['order'] ?? 0 ), $title ];
				}
				continue;
			}
			if ( 'sub' !== (string) ( $item['level'] ?? 'top' ) || ! isset( $item['order'] ) ) {
				continue;
			}
			$hit = self::matching_rows( $submenu[ $parent ], (string) ( $item['slug'] ?? '' ) );
			if ( [] !== $hit ) {
				$orders[ $parent ][ (string) $submenu[ $parent ][ $hit[0] ][2] ] = (int) $item['order'];
			}
		}
		foreach ( $heads as $parent => $list ) {
			usort( $list, static fn( $a, $b ): int => $a[0] <=> $b[0] );
			$rows  = array_values( $submenu[ $parent ] );
			$order = static function ( $row ) use ( $parent, $orders ): int {
				$slug = is_array( $row ) ? (string) ( $row[2] ?? '' ) : '';
				if ( (string) $parent === $slug ) {
					return PHP_INT_MIN;
				}
				return $orders[ $parent ][ $slug ] ?? PHP_INT_MAX;
			};
			$out = [];
			$i   = 0;
			$n   = count( $rows );
			foreach ( $list as $j => [ $at, $title ] ) {
				while ( $i < $n && $order( $rows[ $i ] ) < $at ) {
					$out[] = $rows[ $i++ ];
				}
				if ( [] === $out ) {
					continue; // 不排第一個。
				}
				$out[] = [ $title, 'read', 'ys-am-subhead-' . substr( md5( $parent . "\0" . $j . "\0" . $title ), 0, 8 ), $title, 'ys-am-subhead' ];
			}
			while ( $i < $n ) {
				$out[] = $rows[ $i++ ];
			}
			$submenu[ $parent ] = $out; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * v1.7.0：輸出側欄前拿掉後面沒有選單的子選單標題（這個帳號看不到那一組，或標題排到最前面）。
	 * v1.14.0：拿掉之後一列都不剩時照 settle_parent() 收：WordPress 收尾時因為還有標題而留著上層，這個帳號沒有上層本身的權限時，
	 * 側欄會多一塊空白。例如沒有管理權限的人，「YS 工具箱」底下看得到的子頁都移走了，只剩標題。
	 */
	private static function prune_empty_submenu_headings(): void {
		global $submenu;
		if ( ! is_array( $submenu ) ) {
			return;
		}
		foreach ( $submenu as $parent => $rows ) {
			if ( ! is_array( $rows ) ) {
				continue;
			}
			$keep    = [];
			$pending = null;
			$heads   = 0;
			foreach ( $rows as $sub ) {
				// 別的外掛可能在第 4 欄加 class：用包含比對（開新分頁也是在後面接 class）。
				if ( is_array( $sub ) && false !== strpos( (string) ( $sub[4] ?? '' ), 'ys-am-subhead' ) ) {
					++$heads;
					if ( self::TOOLBOX_HOLD === ( $sub[2] ?? '' ) ) {
						continue; // v1.14.0：只是佔位置的一列（keep_toolbox_for_moves()），不是標題。
					}
					$pending = [] !== $keep ? $sub : null;
					continue;
				}
				if ( null !== $pending ) {
					$keep[]  = $pending;
					$pending = null;
				}
				$keep[] = $sub;
			}
			if ( $heads > 0 ) {
				$submenu[ $parent ] = $keep; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				if ( [] === $keep ) {
					self::settle_parent( (string) $parent );
				}
			}
		}
	}

	// ─────────────────────────────────────────────
	// v1.7.0：換到別的上層顯示（ys_cart 列的 display_parent）
	//
	// 跟「移到主選單」一樣，原本那一列先留在原處（WordPress 靠它判斷權限與 page hook），輸出側欄前才搬（perform_display_moves()）；
	// 連結用它原本的網址（native_link()）。頂層降為子選單只限沒有其他子選單的頂層。新上層這個帳號看不到時留在原處；
	// v1.14.0：新上層是「YS 工具箱」時，只有本外掛的設定不給他看工具箱才留在原處（keep_toolbox_for_moves()）。
	// ─────────────────────────────────────────────

	/**
	 * @var array<int, array{from:string,slug:string,to:string,top:bool,link?:string,to_live?:string}>
	 */
	private static array $display_moves = [];

	/** v1.14.0：keep_toolbox_for_moves() 放的那一列的代稱。開頭跟子選單標題相同，列選單的地方照樣略過它。 */
	private const TOOLBOX_HOLD = 'ys-am-subhead-hold';

	/** v1.7.0：目前頁搬過去之後的連結（fix_moved_highlight() 判斷後設定；submenu_file 用）。 */
	private static string $current_moved = '';

	/**
	 * @param array<int, mixed> $ys_cart_items
	 */
	private static function collect_display_moves( array $ys_cart_items ): void {
		global $menu, $submenu;
		self::$display_moves = [];
		self::$current_moved = '';
		foreach ( $ys_cart_items as $item ) {
			if ( ! is_array( $item ) || ! empty( $item['separator'] ) || ! empty( $item['promote_to_top'] )
				|| ! is_string( $item['display_parent'] ?? null ) || '' === trim( $item['display_parent'] ) || ! is_string( $item['slug'] ?? null ) ) {
				continue;
			}
			$slug = $item['slug'];
			$to   = trim( $item['display_parent'] );
			if ( '' === $slug || self::slug_key( $to ) === self::slug_key( $slug ) ) {
				continue;
			}
			if ( 'sub' === (string) ( $item['level'] ?? 'top' ) ) {
				$from = self::submenu_parent( (string) ( $item['parent_slug'] ?? '' ) );
				if ( null === $from || self::slug_key( $from ) === self::slug_key( $to ) || ! is_array( $submenu[ $from ] ?? null ) ) {
					continue;
				}
				$hit = self::matching_rows( $submenu[ $from ], $slug );
				$raw = [] !== $hit ? (string) $submenu[ $from ][ $hit[0] ][2] : '';
				if ( '' === $raw || $raw === $from ) {
					continue; // 父選單自己那一列（頂層的連結）不搬。
				}
				self::$display_moves[] = [ 'from' => $from, 'slug' => $raw, 'to' => $to, 'top' => false ];
			} elseif ( is_array( $menu ) ) {
				$hit = self::matching_rows( $menu, $slug );
				if ( [] !== $hit ) {
					self::$display_moves[] = [ 'from' => '', 'slug' => (string) $menu[ $hit[0] ][2], 'to' => $to, 'top' => true ];
				}
			}
		}
		self::keep_toolbox_for_moves();
	}

	/**
	 * v1.14.0：店家移到「YS 工具箱」底下的選單，沒有管理權限的人照樣在那裡看到。Hub client 2.0.14 起不再替他補「聯絡我們」，底下沒有別的子頁時，
	 * WordPress 收尾會把工具箱拿掉，那時要移進來的選單還在原處。所以有選單要移進來時先放一列佔位置；
	 * 輸出側欄前由 prune_empty_submenu_headings() 拿掉，最後一個都沒移進來時工具箱也一起拿掉。
	 */
	private static function keep_toolbox_for_moves(): void {
		global $menu, $submenu;
		$hit = is_array( $menu ) ? self::matching_rows( $menu, 'ys-toolbox' ) : [];
		if ( [] === $hit || current_user_can( (string) ( $menu[ $hit[0] ][1] ?? 'manage_options' ) ) ) {
			return; // 本外掛的設定不給他看工具箱，或他本來就有工具箱的權限。
		}
		foreach ( self::$display_moves as $move ) {
			$rows = $move['top'] ? $menu : $submenu[ $move['from'] ];
			$row  = $rows[ self::matching_rows( $rows, $move['slug'] )[0] ];
			if ( 'ys-toolbox' === $move['to'] && current_user_can( (string) ( $row[1] ?? 'read' ) ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$submenu['ys-toolbox'] = array_merge( (array) ( $submenu['ys-toolbox'] ?? [] ), [ [ '', 'read', self::TOOLBOX_HOLD, '', 'ys-am-subhead' ] ] );
				return;
			}
		}
	}

	/** v1.7.0：搬到別的上層之後的連結：.php 頁與完整網址照舊，外掛頁組成它原本的網址（同 promoted_menu_url()）。 */
	private static function native_link( string $slug, string $parent ): string {
		if ( self::is_external_url( $slug ) || false !== strpos( $slug, '.php' ) ) {
			return $slug;
		}
		return self::promoted_menu_url( $slug, '' === $parent ? 'admin.php' : $parent );
	}

	private static function perform_display_moves(): void {
		global $menu, $submenu;
		if ( [] === self::$display_moves || ! is_array( $menu ) ) {
			return;
		}
		if ( ! is_array( $submenu ) ) {
			$submenu = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		foreach ( self::$display_moves as $i => $move ) {
			$to_hit = self::matching_rows( $menu, $move['to'] );
			if ( [] === $to_hit ) {
				$now    = self::replaced_parent( $move['to'] ); // v1.13.0：WordPress 換過代稱的上層（「使用者」是「個人資料」）。
				$to_hit = '' !== $now ? self::matching_rows( $menu, $now ) : [];
			}
			if ( [] === $to_hit ) {
				unset( self::$display_moves[ $i ] ); // 這個帳號看不到新上層：留在原處。
				continue;
			}
			$to_key = $to_hit[0];
			$to     = (string) $menu[ $to_key ][2];
			if ( $move['top'] ) {
				$own = self::matching_rows( $menu, $move['slug'] );
				$key = [] !== $own ? $own[0] : null;
				$subs = is_array( $submenu[ $move['slug'] ] ?? null ) ? $submenu[ $move['slug'] ] : [];
				$others = array_filter( $subs, static fn( $s ): bool => is_array( $s ) && (string) ( $s[2] ?? '' ) !== $move['slug'] );
				if ( null === $key || $key === $to_key || [] !== $others ) {
					unset( self::$display_moves[ $i ] ); // 只搬沒有其他子選單的頂層。
					continue;
				}
				$m   = $menu[ $key ];
				$row = [ (string) ( $m[0] ?? '' ), (string) ( $m[1] ?? 'read' ), self::native_link( $move['slug'], '' ), (string) ( $m[3] ?? ( $m[0] ?? '' ) ) ];
				unset( $menu[ $key ], $submenu[ $move['slug'] ] );
			} else {
				$from  = $move['from'];
				$found = null;
				foreach ( is_array( $submenu[ $from ] ?? null ) ? $submenu[ $from ] : [] as $idx => $sub ) {
					if ( is_array( $sub ) && (string) ( $sub[2] ?? '' ) === $move['slug'] ) {
						$found = $idx;
						break;
					}
				}
				if ( null === $found || $from === $to ) {
					unset( self::$display_moves[ $i ] );
					continue;
				}
				$row    = $submenu[ $from ][ $found ];
				$row[2] = self::native_link( $move['slug'], $from );
				unset( $submenu[ $from ][ $found ] );
				self::settle_parent( $from );
			}
			if ( empty( $submenu[ $to ] ) || ! is_array( $submenu[ $to ] ) ) {
				// 新上層原本沒有子選單：第一列放它自己（WordPress 拿第一個子選單當頂層的連結）。
				$t              = $menu[ $to_key ];
				$submenu[ $to ] = [ [ (string) ( $t[0] ?? '' ), (string) ( $t[1] ?? 'read' ), $to, (string) ( $t[3] ?? ( $t[0] ?? '' ) ) ] ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			if ( isset( $submenu[ $to ][ PHP_INT_MAX ] ) ) { // 別的外掛用了最大的位置，往後加會出錯：重新編號。
				$submenu[ $to ] = array_values( $submenu[ $to ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			$submenu[ $to ][] = $row; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			self::$display_moves[ $i ]['link']    = (string) $row[2];
			self::$display_moves[ $i ]['to_live'] = $to;
		}
	}

	/**
	 * v1.13.0：這次側欄上換到別的上層顯示的項目：slug（原本的代稱）、from（原本的上層）、to（現在的上層）、link（現在的連結）、
	 * top（原本是頂層）。設定頁的「全部選單」分頁照它們原本的身分列。
	 *
	 * @return array<int, array{slug:string,from:string,to:string,link:string,top:bool}>
	 */
	public static function shown_elsewhere(): array {
		$out = [];
		foreach ( self::$display_moves as $move ) {
			if ( isset( $move['link'], $move['to_live'] ) ) {
				$out[] = [ 'slug' => $move['slug'], 'from' => $move['from'], 'to' => $move['to_live'], 'link' => $move['link'], 'top' => $move['top'] ];
			}
		}
		return $out;
	}

	/**
	 * v1.7.0：造訪換了上層的頁面時，高亮改標在新位置（WordPress 之後的 get_admin_page_parent() 在子選單裡找不到原本的寫法，
	 * 不會蓋回去；.php 頁找到的就是新位置）。
	 *
	 * @param mixed $parent_file
	 * @return mixed
	 */
	public static function fix_moved_highlight( $parent_file ) {
		global $submenu_file;
		self::$current_moved = '';
		foreach ( self::$display_moves as $move ) {
			if ( ! empty( $move['link'] ) && self::copy_matches_request( $move['slug'] ) ) {
				self::$current_moved = (string) $move['link'];
				$submenu_file        = self::$current_moved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				return (string) $move['to_live'];
			}
		}
		return $parent_file;
	}

	/**
	 * @param mixed $submenu_file
	 * @param mixed $parent_file
	 * @return mixed
	 */
	public static function fix_moved_submenu_file( $submenu_file, $parent_file = '' ) {
		return '' !== self::$current_moved ? self::$current_moved : $submenu_file;
	}

	/** v1.7.0：原上層殘留的「目前所在」標記（WordPress 直接比對請求檔名，不經過 parent_file）拿掉。 */
	public static function print_moved_highlight_fix(): void {
		if ( '' === self::$current_moved ) {
			return;
		}
		echo '<script id="ys-am-moved-highlight-fix">(function(){'
			. 'var a=document.querySelector("#adminmenu .wp-submenu a[aria-current=\"page\"]");var keep=a?a.closest("li.menu-top"):null;if(!keep){return;}'
			. 'document.querySelectorAll("#adminmenu li.wp-has-current-submenu").forEach(function(li){if(li===keep){return;}'
			. '[li,li.querySelector(":scope > a")].forEach(function(el){if(el){el.classList.remove("wp-has-current-submenu","wp-menu-open");el.classList.add("wp-not-current-submenu");}});});'
			. '})();</script>';
	}
}
