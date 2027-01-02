<?php
/**
 * 權限與選單管理（v2.39.0 — 權限設置完善）
 *
 * v2.45.20：權限設置改套 YS CART admin shell（YSAdminApp::open/close）
 * --------------------------------------------------------------------------------
 * 過往（v2.39.12）刻意保留 WP-native UI，理由：權限設置給「架站者」使用、需切
 * 換到使用者/外掛/外觀等 WP 原生 sidebar。v2.45.20 重新評估：
 *
 *   1. 業界白牌標準是「整個 admin 介面 by default 都應同 visual surface」，即使
 *      此頁需要 WP-native sidebar、user 仍可透過 topbar 的 WP chrome toggle 開回。
 *   2. v2.45.x 系列白牌設置與權限設置同步收編到 YS shell，
 *      避免 sidebar nav 跳出 YS 視覺、影響白牌一致性。
 *   3. 「商店設定 / 權限」改放在 breadcrumb 表達層級，YS sidebar nav 仍導回電商
 *      工作流程；架站者真的要切 WP-native menu，topbar WP chrome toggle 一鍵展開。
 *
 * 變更：
 *   - render() 在 cap check 後、tab 分派之前統一 YSAdminApp::open( '權限設置',
 *     '商店設定 / 權限' )，render_rest_ui / render_user_overrides 結尾不再各自重複
 *     wrap，且舊 <h1>YS CART — 權限設置</h1> 由 shell page-head 提供、不再 render。
 *   - 舊 <div class="wrap ys-ec-permission-admin"> 改成 <div class="ys-ec-permission-admin
 *     ysca-section">（hub-style section 容器），維持既有 CSS scope。
 *   - capability matrix 表單 nonce / cap_check / REST save 邏輯**完全不變**，只動 wrapper。
 *
 * v2.38.2 → v2.39.0 變更：
 *   - 使用者覆寫 tab 從 legacy UI 完整重做為 server-side render + REST save
 *           （schema：user_overrides.items[] = { user_id, user_login, user_email, visible_slugs, hide_ys_cart }）
 *   - 個別選單 row 高度由 ~80px → ~38-40px（compact rows）；title + slug 同行 inline；
 *           title_override 變成 dashed-border 行內 input（hover-edit pattern）
 *   - 新增「隱藏」checkbox 欄位，勾選後（YSMenuRouter）既不顯示也擋直接訪問
 *   - 進階介面 已 OK；授權設置 placeholder 留待未來版本（v2.x license server）
 *
 * 三個子分頁（?tab=）：
 *   - wp_native       ：WordPress 原生選單（順序 / role / 顏色 / 隱藏 / 分隔列）
 *   - ys_cart         ：YS CART 選單（top + sub，順序 / role / 隱藏 / 分隔列）
 *   - user_overrides  ：個別使用者覆寫（v2.39 完整重做：search user → card list + REST save）
 *
 * Schema（wp_options 'ys_admin_menu_config'，由 YSMenuRouter 消費）：
 * ```
 * {
 *   "wp_native": {
 *     "items": [
 *       { "slug": "index.php", "title_override": null, "order": 10, "color": "#0073aa",
 *         "roles": ["administrator"], "hide": false },
 *       { "separator": true, "title": "— 內容 —", "order": 30 },
 *       ...
 *     ]
 *   },
 *   "ys_cart": {
 *     "items": [
 *       { "slug": "ys-ec-orders", "order": 10, "roles": ["administrator","shop_manager"],
 *         "level": "sub", "parent_slug": "ys-ec-dashboard", "hide": false },
 *       ...
 *     ],
 *     "hide_for_user_ids": [5, 7]   // legacy；v2.39 改走 user_overrides.items
 *   },
 *   "user_overrides": {
 *     "items": [
 *       { "user_id": 5, "user_login": "alice", "user_email": "alice@example.com",
 *         "visible_slugs": ["index.php","ys-ec-products"], "hide_ys_cart": false }
 *     ]
 *   },
 *   "top_copies": {                // v1.3.0：子選單「複製到主選單」（原子選單保留在原位）
 *     "items": [
 *       { "slug": "options-writing.php", "parent_slug": "options-general.php" }
 *     ]
 *   }
 * }
 * ```
 *
 * 複製項在主選單的排序、名稱、圖示（icon）、顏色、角色、隱藏、僅限本人存在 wp_native.items[]，
 * slug 是 YSMenuRouter::copy_menu_key() 算出的選單代稱（例：./options-writing.php）。
 *
 * 安全：
 *   - cap：manage_options
 *   - REST nonce：wp_rest（X-WP-Nonce header）
 *   - sanitize 移到 YSPermissionController 集中管理
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   2.37.1
 * @updated 2.39.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Rest\YSPermissionController;
use YangSheep\AdminMenu\Rest\YSStrayRows;
use YangSheep\AdminMenu\Rest\YSTopOrder;
use YangSheep\AdminMenu\Menu\YSMenuMovesMigrator;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSettingsInUse;

defined( 'ABSPATH' ) || exit;

class YSPermissionAdmin {

	private const SORTABLEJS_CDN       = 'https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js';
	private const SORTABLEJS_INTEGRITY = 'sha384-BSxuMLxX+FCbTdYec3TbXlnMGEEM2QXTFdtDaveen71o+jswm2J36+xFqp8k4VHM';
	private static bool $sortablejs_tag_filter_registered = false;

	/**
	 * v2.37.1 legacy nonce / action 常數 — 保留以避免外部相依破壞，
	 * 但 register() 已不再 hook admin_post，handle_save() 也不再運作。
	 */
	public const NONCE_ACTION      = 'ys_ec_save_menu_config';
	public const ADMIN_POST_ACTION = 'ys_ec_save_menu_config';

	/**
	 * 註冊 hook
	 *
	 * v2.38.2：刪除 admin_post hook，所有寫入改走 REST
	 * （YSPermissionController 由 YSAdminRouteRegistrar 註冊）。
	 */
	public static function register(): void {
		// no-op：v2.38.2 起所有 admin 互動走 REST。
		// 保留方法簽章避免外部呼叫者壞掉。
	}

	/**
	 * 分頁 → 名稱（四個分頁的導覽列共用）。v1.7.0：加「外掛使用權限」（YSAccessAdmin）。
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		return [
			'wp_native'          => '主選單（頂層）',
			'ys_cart'            => '全部選單（含子選單）',
			'user_overrides'     => '使用者覆寫',
			YSAccessAdmin::TAB   => '外掛使用權限',
		];
	}

	/**
	 * v1.8.0：四個分頁的頁籤列（YS 後台中央樣式的 .ysca-tabs）。分頁是各自的網址，用連結＋aria-current，
	 * 原本是 .ysca-wl-tabs，而且這一頁與白牌設定頁的頁籤長得不一樣。
	 *
	 * @param array<string,string> $tabs     tabs()。
	 * @param string               $active   目前的分頁鍵。
	 * @param string               $base_url 「選單與權限」頁網址。
	 */
	public static function tabs_nav( array $tabs, string $active, string $base_url ): string {
		$out = '<nav class="ysca-tabs ysca-tabs--navigation" aria-label="權限設定分頁">';
		foreach ( $tabs as $key => $label ) {
			$on   = ( $active === (string) $key );
			$out .= '<a href="' . esc_url( add_query_arg( 'tab', $key, $base_url ) ) . '" class="ysca-tab' . ( $on ? ' is-active' : '' ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		return $out . '</nav>';
	}

	/**
	 * 渲染權限設置頁
	 *
	 * 分頁 ?tab=：
	 *   - wp_native      （預設）動態列出所有 sidebar top-level
	 *   - ys_cart        列出 YS CART top + 全部 sub-page
	 *   - user_overrides v2.39.0 完整重做（search user + card list + REST save）
	 *   - access         v1.7.0：誰能使用本外掛（YSAccessAdmin）
	 *
	 * v2.45.20：cap check 後統一 YSAdminApp::open() / close()。
	 * Capability matrix nonce / cap_check / REST save 邏輯**完全不變**，只動 wrapper。
	 */
	public static function render(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( '權限不足。' );
		}

		$tab_raw = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'wp_native';
		$tab     = array_key_exists( $tab_raw, self::tabs() ) ? $tab_raw : 'wp_native';

		// 三個 tab 都共用一份 enqueue（含 sortablejs / wp-color-picker / 主 JS / 主 CSS）
		self::enqueue_assets();

		// v1.8.0：YS 後台中央樣式的頁面骨架（白色頁首＋.ysca-page-root），和本外掛其他設定頁、其他 YS 外掛的後台頁相同。
		echo YSMenuPage::page_open( '選單與權限', '拖拉排序、角色可見、僅限本人、隱藏與個別使用者覆寫，全面掌控 wp-admin 選單。', 'ys-am-permission-page' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page_open 內已逐欄 escape
		// v1.5.0：開頁當下的 YS CART 選單搬家標記。每次儲存都一起送回；這一頁若是在遷移之前打開的，存檔會被拒絕，
		// 不會把搬好的設定寫回舊分組。
		echo '<input type="hidden" id="ys-admin-menu-moves-token" value="' . esc_attr( YSMenuMovesMigrator::page_token() ) . '">';

		if ( YSAccessAdmin::TAB === $tab ) {
			YSAccessAdmin::render_tab( self::tabs() );
		} elseif ( 'user_overrides' === $tab ) {
			self::render_user_overrides();
		} else {
			// wp_native / ys_cart 走新 REST + SortableJS UI
			self::render_rest_ui( $tab );
		}

		echo YSMenuPage::page_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串
	}

	/**
	 * Enqueue scripts/styles for 新 REST UI
	 */
	private static function enqueue_assets(): void {
		// WP color picker（wp_native tab 才用，但兩個 tab 都共用 admin page → 統一 enqueue）
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );

		// SortableJS — CDN（jsDelivr 為主來源，可被 filter override 成 local bundle）
		// 註：之所以用 CDN 而非 local，原因：
		//   1. Sortable.min.js 約 28KB，CDN 命中率高
		//   2. 整個 plugin 目前沒有其他第三方 vendor JS 內含
		//   3. 開放 filter `ys_ec_sortablejs_src` 給離線環境改 local
		$sortable_src = apply_filters(
			'ys_admin_menu_sortablejs_src',
			self::SORTABLEJS_CDN
		);
		wp_enqueue_script( 'sortablejs', $sortable_src, [], '1.15.2', true );
		if ( self::SORTABLEJS_CDN === $sortable_src && ! self::$sortablejs_tag_filter_registered ) {
			add_filter( 'script_loader_tag', [ self::class, 'add_sortablejs_sri' ], 10, 3 );
			self::$sortablejs_tag_filter_registered = true;
		}

		// v1.11.0：存檔的基準與「送出之後又改過」的判斷（不碰畫面的小工具；permission JS 存檔時用它）。
		wp_enqueue_script(
			'ys-admin-menu-save-state',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-save-state.js',
			[],
			YS_ADMIN_MENU_VERSION,
			true
		);
		// v1.13.0：頂層順序與分組標籤（主選單、全部選單兩個分頁共用）。
		wp_enqueue_script(
			'ys-admin-menu-top-order',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-top-order.js',
			[],
			YS_ADMIN_MENU_VERSION,
			true
		);
		wp_enqueue_script(
			'ys-admin-menu-permission',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-permission.js',
			[ 'sortablejs', 'wp-color-picker', 'jquery', 'ys-admin-menu-save-state', 'ys-admin-menu-top-order' ],
			YS_ADMIN_MENU_VERSION,
			true
		);

		$role_choices = self::role_choices();
		wp_localize_script( 'ys-admin-menu-permission', 'ysPermissionAdmin', [
			'restUrl'    => esc_url_raw( rest_url( 'ys-admin-menu/v1/admin/permissions' ) ),
			'usersUrl'   => esc_url_raw( rest_url( 'wp/v2/users' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'currentUserId' => get_current_user_id(),
			// v1.7.0：動態新增的列（複製、移到主選單）也用站上全部角色畫角色面板。[ [ key, 顯示名稱 ], … ]
			'roles'      => array_map( static fn( $key, $label ): array => [ (string) $key, $label ], array_keys( $role_choices ), array_values( $role_choices ) ),
			// v1.7.0：「顯示在」下拉選單的頂層選單 [ [ slug, 名稱 ], … ]（側欄目前的順序）。
			// 自訂連結與複製項（代稱是 ./ 開頭或站外網址）不當上層：它們只是連結，底下不該掛別的選單。
			'tops'       => array_values(
				array_map(
					// v1.13.0：WordPress 換過代稱的上層送原本的代稱，其他帳號才對得到。
					static fn( array $it ): array => [ YSMenuRouter::original_parent( (string) $it['slug'] ) ?: (string) $it['slug'], '' !== (string) $it['title'] ? (string) $it['title'] : (string) $it['slug'] ],
					array_filter(
						YSPermissionController::get_all_admin_menu_items(),
						static fn( array $it ): bool => empty( $it['custom'] ) && ! str_starts_with( (string) $it['slug'], './' ) && ! YSMenuRouter::is_external_url( (string) $it['slug'] )
					)
				)
			),
		] );

		wp_enqueue_style(
			'ys-admin-menu-permission',
			YS_ADMIN_MENU_PLUGIN_URL . 'assets/css/ys-admin-menu-permission.css',
			[ 'wp-color-picker', 'ys-admin-ui' ],
			YS_ADMIN_MENU_VERSION
		);
	}

	/**
	 * 替拖拉元件的 script 標籤加上驗證碼。
	 *
	 * 前一個外掛的篩選器可能沒有回傳值（$tag 是 null），參數不寫死型別，不是我們的就原樣還回去。
	 *
	 * @param mixed $tag    script 標籤。
	 * @param mixed $handle 程式檔代稱。
	 * @param mixed $src    程式檔網址。
	 * @return mixed
	 */
	public static function add_sortablejs_sri( $tag, $handle, $src ) {
		if ( ! is_string( $tag ) || 'sortablejs' !== $handle || self::SORTABLEJS_CDN !== $src || false !== strpos( $tag, ' integrity=' ) ) {
			return $tag;
		}

		return str_replace(
			'<script ',
			'<script integrity="' . esc_attr( self::SORTABLEJS_INTEGRITY ) . '" crossorigin="anonymous" referrerpolicy="no-referrer" ',
			$tag
		);
	}

	/** v1.14.0：YSMenuRouter::suggested_rows()。更新外掛後的一兩秒，PHP 讀到的其他檔可能還是舊的，1.14.0 新增的方法呼叫前先檢查；沒有就當成沒有在用。 */
	private static function suggested_rows(): ?array {
		return method_exists( YSMenuRouter::class, 'suggested_rows' ) ? YSMenuRouter::suggested_rows() : null;
	}

	/**
	 * 主 render — wp_native / ys_cart 新 UI（v2.38.2 hotfix：改成 server-side render）
	 *
	 * 為何不再靠 JS fetch /menu-enumeration：
	 *   - REST request context 的 $menu / $submenu 通常為空（多數 plugin 的 admin_menu
	 *     hook 內有 if(!is_admin()) return guard，is_admin() 在 REST 為 false → skip）
	 *   - 即使 ensure_admin_menu_populated() 主動 do_action('admin_menu')，多數 plugin 仍
	 *     不會註冊（原因如上）
	 *   - 結果是 enumeration 永遠回傳 0 / 0，user 看到的表格永遠是空
	 *
	 * 解法：render() 是由 add_submenu_page 的 callback 執行，這個 callback 跑在
	 * wp-admin 完整 context、admin_menu hook 完成後 → $menu / $submenu 必定 populated
	 * → 直接讀全域 + 在 PHP 內輸出 <tr> rows，根本不需要再 fetch enumeration。
	 *
	 * JS 仍處理：drag (SortableJS)、新增分隔列、刪除 row、儲存（POST /menu-config）
	 *
	 * v2.39.0：compact rows + hide checkbox column
	 *
	 * @param string $tab 'wp_native' | 'ys_cart'
	 */
	private static function render_rest_ui( string $tab ): void {
		$base_url   = admin_url( 'admin.php?page=' . YSMenuPage::SLUG_PERMISSIONS );
		$tabs       = self::tabs();
		$tab_title  = $tabs[ $tab ] ?? '選單';
		$tab_desc   = ( 'wp_native' === $tab )
			? '管理 wp-admin 左側 sidebar 上 <strong>所有</strong>頂層選單（含 WordPress 核心與第三方外掛）：拖拉調整順序、限制角色可見、套色、勾選「隱藏」完全藏起來，或插入「空白標題」分隔列。還沒存進這裡的選單（例如存過之後才裝的外掛加的）照 WordPress 原本的相對位置，接在原本排在它前面的選單後面；前面沒有已存的選單時接在最後。從子選單複製來的項目標示「複製」，可在這裡排序、改名、換圖示、隱藏或刪除。'
			: '管理 <strong>所有</strong>選單端點 — 不只頂層，包含每個頂層底下的子選單（sub-page）。可拖拉調整順序（拖頂層選單時，底下的子選單一起搬）、限制角色可見、勾選「隱藏」、插入「空白標題」分隔列；每個子選單列右側的「移到主選單」「複製到主選單」可把它提升或複製成 wp-admin 頂層選單。';

		// v2.38.2 hotfix：直接在 admin context 讀全域 $menu / $submenu，在伺服器端輸出 rows
		$items        = ( 'wp_native' === $tab )
			? YSPermissionController::get_all_admin_menu_items()
			: YSPermissionController::get_all_ys_cart_endpoints();
		$saved_config = YSSettingsInUse::stored_config();
		if ( 'ys_cart' === $tab && is_array( $saved_config['ys_cart']['items'] ?? null ) ) {
			$saved_config['ys_cart']['items'] = YSStrayRows::bring_home( $saved_config['ys_cart']['items'], YSAllMenusTable::at_home( $items ), (array) ( $saved_config['wp_native']['items'] ?? [] ) ); // v1.14.0：存檔時也這樣搬。
		}
		$saved_slice  = (array) ( $saved_config[ $tab ] ?? [] );
		$saved_items  = (array) ( $saved_slice['items'] ?? [] );
		$suggested    = self::suggested_rows(); // v1.14.0：左側選單正在用建議排序時，兩個分頁的先後與分組標籤照同一份。
		if ( null !== $suggested && 'wp_native' === $tab ) {
			$saved_items = $suggested;
		}

		// v1.1.0：頂層 tab 標記「已提升」的項目（promoted 項的 $menu[2] = promoted URL）。
		$promoted_urls = [];
		$promoted_keys = [];
		if ( 'wp_native' === $tab ) {
			foreach ( (array) ( $saved_config['ys_cart']['items'] ?? [] ) as $pi ) {
				// v1.5.1：外部網址的子選單不移到主選單（YSMenuRouter::is_external_url()），不標「已提升」。
				if ( is_array( $pi ) && ! empty( $pi['promote_to_top'] )
					&& 'sub' === (string) ( $pi['level'] ?? '' ) && ! empty( $pi['slug'] ) && ! YSMenuRouter::is_external_url( (string) $pi['slug'] ) ) {
					$url                   = YSMenuRouter::promoted_menu_url( (string) $pi['slug'], (string) ( $pi['parent_slug'] ?? '' ) );
					$promoted_urls[ $url ] = true;
					$promoted_keys[ YSMenuRouter::slug_key( $url ) ] = true;
				}
			}
		}

		$saved_by_slug = self::saved_by_slug( $saved_items, $items );
		foreach ( $items as $it ) {
			$live = (string) ( $it['slug'] ?? '' );
			if ( YSMenuRouter::slug_is_altered( $live ) && isset( $promoted_keys[ YSMenuRouter::slug_key( $live ) ] ) ) {
				$promoted_urls[ $live ] = true;
			}
		}

		// v1.3.0/v1.3.2：子選單「複製到主選單」。copy_entries＝這次側欄實際出現的複製項
		// （由 YSMenuRouter 插入 $menu 時記錄，含原父選單名稱與圖示）。
		$copy_entries = YSMenuRouter::copy_entries();

		// 全部選單分頁：頂層選單的名稱（複製／移到主選單列的「原位置」說明用）。
		$top_titles = [];
		if ( 'wp_native' !== $tab ) {
			foreach ( $items as $it ) {
				if ( 'sub' !== (string) ( $it['level'] ?? 'top' ) ) {
					$live = (string) ( $it['slug'] ?? '' );
					$top_titles[ YSMenuRouter::original_parent( $live ) ?: $live ] = (string) ( $it['title'] ?? $live );
				}
			}
		}
		// v1.7.0：「顯示在」下拉選單的頂層名稱（JS 也用同一份 cfg.tops）。
		self::$top_titles_for_select = [];
		foreach ( YSPermissionController::get_all_admin_menu_items() as $it ) {
			$live = (string) $it['slug'];
			self::$top_titles_for_select[ YSMenuRouter::original_parent( $live ) ?: $live ] = '' !== (string) $it['title'] ? (string) $it['title'] : $live;
		}
		$defaults     = (array) ( $saved_config['defaults'] ?? [] );
		$self_mismatch = self::self_only_mismatch_count( $saved_config, $self_kept );
		self::$self_only_map = YSMenuRouter::sidebar_self_only_map( $saved_config );
		// v1.12.0：勾了「底下的子選單也照這個設定」的上層（子頁列的小標「跟著上層」用）。
		self::$cascading_parents = self::cascading_parent_keys( $saved_config );
		?>
		<div class="ys-ec-permission-admin ysca-section">
			<?php // v2.45.20：page title 由 YSAdminApp::open() 的 page-head 提供，不再 echo <h1>。 ?>

			<?php echo self::tabs_nav( $tabs, $tab, $base_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tabs_nav 內已逐欄 escape ?>

			<div class="ysca-card">
				<div class="ysca-card__head"><div>
					<h3 class="ysca-card__title"><?php echo esc_html( $tab_title ); ?></h3>
					<p class="ysca-card__sub"><?php echo wp_kses_post( $tab_desc ); ?></p>
				</div></div>
				<div class="inside">

					<p class="ys-ec-toolbar-hint description">
						<span class="dashicons dashicons-move ysca-icon-align-middle"></span>
						<span>
							可拖拉每列最左側的 <code>⋮⋮</code> 圖示調整順序，或直接修改「順序」數字。
						</span>
					</p>

					<?php if ( $self_mismatch > 0 ) : ?>
						<div class="ys-admin-note ys-admin-note--warning ys-ec-self-mismatch">
							<?php if ( $self_mismatch > $self_kept ) : ?>
								<p><?php echo esc_html( '有 ' . ( $self_mismatch - $self_kept ) . ' 個選單的「僅限本人」在兩個分頁設得不一樣（側欄看得到的人跟直接開網址進得去的人不同）。表上顯示的是側欄實際的設定，按一次「儲存設定」兩個分頁就會統一。' ); ?></p>
							<?php endif; ?>
							<?php if ( $self_kept > 0 ) : // v1.14.0：統一會讓某個帳號多看到東西的，存檔時照原樣留著。 ?>
								<p><?php echo esc_html( '有 ' . $self_kept . ' 個選單的「僅限本人」在兩個分頁設得不一樣，統一會讓綁定的帳號多看到原本看不到的頁面，所以儲存時照原樣保留。要統一：取消勾選「僅限本人」、儲存，再重新勾選。' ); ?></p>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ( 'wp_native' === $tab ) : // v1.7.0：預設行為。 ?>
						<div class="ys-ec-defaults" id="ys-ec-defaults">
							<label>
								新出現的頂層選單
								<select id="ys-ec-new-items-visibility">
									<option value="show"<?php echo 'managers_only' !== ( $defaults['new_items_visibility'] ?? '' ) ? ' selected' : ''; ?>>所有人照一般規則</option>
									<option value="managers_only"<?php echo 'managers_only' === ( $defaults['new_items_visibility'] ?? '' ) ? ' selected' : ''; ?>>先只給能使用本外掛的帳號看</option>
								</select>
							</label>
							<span class="description">新裝的外掛加的頂層選單，在這裡存一次之前只有你們看得到（只管側欄，網址照樣能開）。</span>
							<label class="ys-ec-defaults__check">
								<input type="checkbox" id="ys-ec-rename-page-titles" <?php checked( ! empty( $defaults['rename_page_titles'] ) ); ?>>
								改名時頁面標題也跟著改（瀏覽器分頁標題與外掛頁面的標題）
							</label>
						</div>
					<?php endif; ?>

					<div class="ys-ec-preview-bar" id="ys-ec-preview-bar">
						<label for="ys-ec-preview-search">以某位使用者試算</label>
						<input type="search" id="ys-ec-preview-search" placeholder="輸入名稱或 email" autocomplete="off">
						<ul id="ys-ec-preview-results" class="ys-ec-access__results" hidden></ul>
						<span id="ys-ec-preview-status" aria-live="polite"></span>
						<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-preview-clear" hidden>清除試算</button>
						<span class="description">照「已儲存」的設定算出這個帳號的側欄與直接網址，不會切換身分。</span>
					</div>

					<?php YSSuggestedOrderBar::render( $saved_config ); // v1.14.0：左側選單用哪一份順序。 ?>
					<?php YSSettingsInUse::say(); ?>

					<?php // v1.12.2：工具列只放編輯動作（左）與匯出、匯入（右，檔案操作另成一組、進度寫在旁邊）；儲存在分頁最下面的固定儲存列（savebar_html()）。 ?>
					<div class="ys-ec-edit-toolbar">
						<div class="ys-ec-edit-actions">
							<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-add-separator">
								<span class="dashicons dashicons-plus ysca-icon-align-middle"></span>
								新增空白標題（分隔列）
							</button>
							<?php if ( 'wp_native' === $tab ) : ?>
								<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-add-custom-link">
									<span class="dashicons dashicons-admin-links ysca-icon-align-middle"></span>
									新增自訂連結
								</button>
							<?php else : ?>
								<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-add-subhead" title="新增一列子選單標題，拖到某個選單的子選單之間">
									<span class="dashicons dashicons-editor-textcolor ysca-icon-align-middle"></span>
									新增子選單標題
								</button>
							<?php endif; ?>
						</div>
						<div class="ys-ec-file-actions">
							<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-export-config" title="把目前全部選單／權限／樣式設定匯出成 JSON 檔備份">
								<span class="dashicons dashicons-download ysca-icon-align-middle"></span>
								匯出設定
							</button>
							<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-import-config" title="從先前匯出的 JSON 檔還原全部設定（會覆蓋目前設定）">
								<span class="dashicons dashicons-upload ysca-icon-align-middle"></span>
								匯入設定
							</button>
							<input type="file" id="ys-ec-import-file" accept="application/json,.json" style="display:none">
							<span id="ys-ec-file-status" aria-live="polite"></span>
						</div>
					</div>

					<div class="ysca-table-wrap ysca-table-scroll">
					<table class="ys-ec-permission-table widefat ysca-table" data-tab="<?php echo esc_attr( $tab ); ?>" data-top-state="<?php echo esc_attr( YSTopOrder::state( (array) ( $saved_config['wp_native']['items'] ?? [] ) ) ); ?>"<?php echo null === $suggested || ! method_exists( YSTopOrder::class, 'base' ) ? '' : ' data-top-base="' . esc_attr( (string) wp_json_encode( YSTopOrder::base( $suggested ), JSON_HEX_AMP ) ) . '"'; ?>>
						<thead>
							<tr>
								<th class="ysca-table__drag"></th>
								<th class="ysca-table__order">順序</th>
								<th>選單</th>
								<th class="ysca-table__roles">誰看得到</th>
								<?php if ( 'wp_native' === $tab ) : ?>
									<th class="ysca-table__color">顏色</th>
								<?php else : ?>
									<th class="ysca-table__state ysca-text-center" title="把子選單提升為 wp-admin 頂層選單（原位置移除；連結沿用原生網址，頁面功能不受影響）">升頂層</th>
								<?php endif; ?>
								<th class="ysca-table__state ysca-text-center">隱藏</th>
								<th class="ysca-table__actions">操作</th>
							</tr>
						</thead>
						<tbody id="ys-ec-permission-rows">
							<?php
							if ( empty( $items ) ) :
								?>
								<tr>
									<td colspan="7" class="ysca-empty-row ysca-text-center">
										目前讀取不到任何選單項目。請確認此頁面從 wp-admin 直接開啟（而非 REST API 呼叫）。
									</td>
								</tr>
								<?php
							elseif ( 'wp_native' === $tab ) :
								self::render_wp_native_rows( YSPermissionController::get_all_admin_menu_items( true ), $saved_by_slug, $saved_items, $copy_entries, $promoted_urls );
							else :
								self::render_ys_cart_rows( YSAllMenusTable::at_home( $items ), $saved_config, $saved_by_slug, $copy_entries, $top_titles );
							endif;
							?>
						</tbody>
					</table>
					</div>
				</div>
			</div>
			<?php
			// v1.11.0：設定裡有、上面的表格沒列出來的頁面規則（不在你的側欄上，規則照樣生效）。讀不到側欄時不列，免得整份設定都被當成這一類。
			// v1.12.0：帶這次請求的選單快照分辨原因（外掛在畫面輸出前拿掉、沒有上層選單）；「全部選單」分頁另外列出登記過、不在側欄上、
			// 還沒有規則的頁面，並且一定有「新增一個不在側欄上的頁面規則」。
			if ( ! empty( $items ) ) {
				$listed   = array_map( static fn( array $it ): string => (string) ( $it['slug'] ?? '' ), $items );
				$snapshot = YSMenuRouter::menu_snapshot();
				$omitted  = 0;
				self::render_unlisted_section(
					$tab,
					YSPermissionController::unlisted_rows(
						$saved_config,
						$tab,
						$listed,
						get_current_user_id(),
						YSMenuRouter::registered_menu_keys(),
						$snapshot
					),
					'ys_cart' === $tab ? YSPermissionController::hidden_page_candidates( $saved_config, $listed, get_current_user_id(), $snapshot, $omitted ) : [],
					'ys_cart' === $tab,
					$omitted
				);
			}
			echo self::savebar_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串
			?>
		</div>
		<?php
	}

	/**
	 * v1.12.2：分頁最下面的儲存列（YS 後台中央樣式的 .ys-admin-savebar：固定在畫面底部，跟白牌設定、後台精簡等頁同一個元件）。
	 * 主選單、全部選單、使用者覆寫三個分頁共用；原本「儲存設定」夾在表格上方的工具列裡，表格很長時要捲回上面才存得到。
	 * 「有尚未儲存的變更」跟離開頁面的提醒同一個狀態（permission JS 的 isDirty）。
	 * v1.12.3：#ys-ec-unsaved-note 是常駐的 role="status" 容器，一開始是空的、不加 hidden；JS 有沒存的修改時把 data-unsaved-text 的字放進去，存好清空。
	 * 螢幕報讀器要先看到這個 status 區域，內容改變才會唸（用 hidden 切換時區域跟內容一起出現，有的報讀器不唸）。
	 * 按鈕與狀態的 id 不變，存檔流程不變。
	 */
	private static function savebar_html(): string {
		return '<div class="ys-admin-savebar">'
			. '<button type="button" class="ysca-btn ysca-btn--primary" id="ys-ec-save-permissions">儲存設定</button>'
			. '<span class="ys-ec-unsaved-note" id="ys-ec-unsaved-note" role="status" data-unsaved-text="有尚未儲存的變更"></span>'
			. '<span id="ys-ec-save-status" aria-live="polite"></span>'
			. '</div>';
	}

	/**
	 * v1.11.0：「不在側欄上的頁面規則（N）」那一區（YSPermissionController::unlisted_rows() 的結果；沒有就什麼都不輸出）。
	 * 用中央元件的卡片與表格，列裡的「誰看得到」面板、隱藏勾選與主表格同一套（存檔時 JS 只送改過的與移除的，unlisted）。
	 * 「僅限本人」綁給別的帳號的只讀：寫明綁給誰，不給任何控制項，存檔也不送。
	 *
	 * v1.12.0：「全部選單」分頁（$can_add）這一區一定出現：規則列之後另成一段「還沒有設定規則的頁面」（$candidates，
	 * YSPermissionController::hidden_page_candidates()；中央樣式的表格分段），最下面是「新增一個不在側欄上的頁面規則」欄位。
	 * 這兩種列設定之後按「儲存設定」，JS 當成 unlisted.added 送出。主選單分頁照 1.11.0（沒有這類規則就不出現）。
	 * 候選超過上限時（$omitted），分段標題寫「另有 N 個未列」，並請管理員用新增欄位加。
	 *
	 * @param string                           $tab        'wp_native' | 'ys_cart'
	 * @param array<int, array<string, mixed>> $entries
	 * @param array<int, array<string, mixed>> $candidates v1.12.0：還沒有規則、不在側欄上的頁面。
	 * @param bool                             $can_add    v1.12.0：顯示新增欄位（「全部選單」分頁）。
	 * @param int                              $omitted    v1.12.0：超過上限、沒列出的候選個數。
	 */
	private static function render_unlisted_section( string $tab, array $entries, array $candidates = [], bool $can_add = false, int $omitted = 0 ): void {
		if ( [] === $entries && [] === $candidates && ! $can_add ) {
			return;
		}
		$more = $can_add
			? '下面另外列出登記過、但不在側欄上、還沒有規則的頁面；其他頁面用最下面的「新增一個不在側欄上的頁面規則」加。'
			: '要替不在側欄上的頁面新增規則，請到「全部選單（含子選單）」分頁。';
		?>
		<section class="ysca-card ys-ec-unlisted" id="ys-ec-unlisted" data-tab="<?php echo esc_attr( $tab ); ?>">
			<div class="ysca-card__head"><div>
				<h3 class="ysca-card__title"><?php echo esc_html( '不在側欄上的頁面規則（' . count( $entries ) . '）' ); ?></h3>
				<p class="ysca-card__sub"><?php echo esc_html( '這些規則對應的頁面不在上面的表格裡（不是選單的頁面、停用中外掛的頁面、只有其他角色或帳號看得到的選單、外掛在畫面輸出前從側欄拿掉的頁，或沒有上層選單的頁），規則照樣生效，直接開網址也照樣擋。可以在這裡改「誰看得到」與「隱藏」，或按 × 移除，改完按「儲存設定」。「僅限本人」綁給別的帳號的只能看；綁定的帳號已不存在的只能移除。' . $more ); ?></p>
			</div></div>
			<div class="ysca-table-wrap ysca-table-scroll">
			<table class="ys-ec-permission-table ys-ec-unlisted-table widefat ysca-table" data-tab="<?php echo esc_attr( $tab ); ?>">
				<thead>
					<tr>
						<th>頁面</th>
						<th class="ysca-table__roles">誰看得到</th>
						<th class="ysca-table__state ysca-text-center">隱藏</th>
						<th class="ysca-table__actions">操作</th>
					</tr>
				</thead>
				<tbody id="ys-ec-unlisted-rows">
					<?php
					foreach ( $entries as $entry ) {
						self::render_unlisted_row( $entry );
					}
					if ( [] !== $candidates ) {
						echo '<tr class="ys-admin-table-group"><th colspan="4" scope="colgroup">' . esc_html( '還沒有設定規則的頁面（' . count( $candidates ) . ( $omitted > 0 ? '，另有 ' . $omitted . ' 個未列' : '' ) . '）' )
							. '<span>' . esc_html(
								'登記過、但不在側欄上：外掛在畫面輸出前從側欄拿掉的頁，或掛在側欄上沒有的上層選單底下的頁。設定「誰看得到」或「隱藏」後按「儲存設定」才會存成規則。'
								. ( $omitted > 0 ? '一次最多列 ' . count( $candidates ) . ' 個；沒列出的頁面請用最下面的「新增一個不在側欄上的頁面規則」加。' : '' )
							) . '</span></th></tr>';
						foreach ( $candidates as $candidate ) {
							self::render_unlisted_candidate_row( $candidate );
						}
					}
					?>
				</tbody>
			</table>
			</div>
			<?php if ( $can_add ) : ?>
				<div class="ysca-card__body">
					<div class="ysca-field">
						<label for="ys-ec-unlisted-add-slug" class="ysca-field__label">新增一個不在側欄上的頁面規則</label>
						<div class="ys-admin-actions">
							<input type="text" id="ys-ec-unlisted-add-slug" class="ysca-input ys-admin-w-md" maxlength="300"
								placeholder="例如：ys-ec-settings-payment、options.php" autocomplete="off" autocapitalize="off" spellcheck="false">
							<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" id="ys-ec-unlisted-add">新增</button>
							<span id="ys-ec-unlisted-add-status" aria-live="polite"></span>
						</div>
						<p class="ysca-field__hint">外掛的頁面填網址上 admin.php?page= 後面那一段（例如 ys-ec-settings-payment），也可以直接貼上那一頁的網址；WordPress 自己的頁面填 wp-admin 底下的檔名，例如 options.php、edit.php?post_type=product、edit-tags.php?taxonomy=product_cat。加上之後在那一列設定「誰看得到」或「隱藏」，再按「儲存設定」；兩個都沒設定的不會存。這些頁面不在側欄上，規則管的是直接開網址。</p>
					</div>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * v1.12.0：「全部選單」分頁「不在側欄上的頁面規則」那一區、還沒有規則的頁面的一列（YSPermissionController::hidden_page_candidates() 的一筆）。
	 * 控制項跟規則列同一套（「誰看得到」面板、隱藏勾選；本外掛自己的頁面只有角色）。設定之後按「儲存設定」，JS 當成 unlisted.added 送出
	 * （data-slug、data-unlisted-level、data-unlisted-parent），伺服器加一列規則；沒設定的不送。
	 *
	 * @param array<string, mixed> $c
	 */
	private static function render_unlisted_candidate_row( array $c ): void {
		$slug = (string) ( $c['slug'] ?? '' );
		if ( '' === $slug ) {
			return;
		}
		$level  = 'sub' === ( $c['level'] ?? 'top' ) ? 'sub' : 'top';
		$parent = 'sub' === $level ? (string) ( $c['parent'] ?? '' ) : '';
		$title  = (string) ( $c['title'] ?? '' );
		$where  = '' !== (string) ( $c['parent_title'] ?? '' ) ? (string) $c['parent_title'] : $parent;
		$why    = 'no_parent' === ( $c['kind'] ?? '' )
			? '這一頁掛在側欄上沒有的上層選單底下（沒有上層選單），側欄上一直看不到。' . ( '' !== $parent ? '登記的上層：' . $parent . '。' : '' )
			: '外掛在畫面輸出前把這一頁從側欄拿掉了（頁面照樣打得開）。' . ( '' !== $parent ? '登記在「' . $where . '」底下。' : '' );
		?>
		<tr data-unlisted-new="1" data-slug="<?php echo esc_attr( $slug ); ?>" data-unlisted-level="<?php echo esc_attr( $level ); ?>" data-unlisted-parent="<?php echo esc_attr( $parent ); ?>">
			<td>
				<div class="menu-line">
					<?php if ( '' !== $title ) : ?>
						<strong><?php echo esc_html( $title ); ?></strong>
					<?php endif; ?>
					<code><?php echo esc_html( $slug ); ?></code>
					<span class="level-badge<?php echo 'sub' === $level ? ' level-sub' : ''; ?>"><?php echo 'sub' === $level ? '子頁' : '頂層'; ?></span>
					<span class="ys-ec-preview-badges" aria-live="polite"></span>
				</div>
				<p class="description"><?php echo esc_html( $why ); ?></p>
			</td>
			<td>
				<div class="role-cb-group">
					<?php echo YSMenuRouter::is_own_page( $slug ) ? self::role_picker_html( [] ) : self::access_picker_html( [], null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 兩個函式內已逐欄 escape ?>
				</div>
			</td>
			<td class="ys-ec-hide-cb">
				<input type="checkbox" class="ys-ec-hide-checkbox" title="勾選後這一頁對管理員以外的帳號隱藏（直接開網址也擋）">
			</td>
			<td class="ys-ec-row-actions"><span class="ysca-text-muted">設定後儲存</span></td>
		</tr>
		<?php
	}

	/**
	 * v1.11.0：「不在側欄上的頁面規則」的一列。
	 *
	 * @param array<string, mixed> $e YSPermissionController::unlisted_rows() 的一筆。
	 */
	private static function render_unlisted_row( array $e ): void {
		$slug     = (string) ( $e['slug'] ?? '' );
		$level    = 'sub' === ( $e['level'] ?? 'top' ) ? 'sub' : 'top';
		$parent   = (string) ( $e['parent'] ?? '' );
		$kind     = (string) ( $e['kind'] ?? 'other' );
		$roles    = (array) ( $e['roles'] ?? [] );
		$access   = is_array( $e['access'] ?? null ) ? $e['access'] : null;
		$hide     = ! empty( $e['hide'] );
		$rows     = (int) ( $e['rows'] ?? 1 );
		$readonly = 'bound_to_other' === $kind;
		// v1.11.0：綁給的帳號已不存在：沒有人打得開這一頁（連管理員也一樣），只給移除（存檔時當成 deleted 送出）。
		$gone = 'bound_to_missing' === $kind;
		$page_parent = (string) ( $e['page_parent'] ?? '' );
		$why  = [
			'not_registered'   => '這一頁目前沒有登記在選單上（不是選單的頁面、停用中外掛的頁面，或已經改名、拿掉的選單）。',
			'other'            => '這一頁有登記在選單上，但只有其他角色或帳號的側欄有這個選單。',
			// v1.12.0：照這次請求的選單快照分（YSPermissionController::unlisted_rows()）。
			'removed_before_output' => '這一頁有登記在選單上，但外掛在畫面輸出前把這一頁從側欄拿掉了（例如 YS CART「商店設定」收編的頁）。',
			'no_parent'        => '這一頁掛在側欄上沒有的上層選單底下（沒有上層選單），側欄上一直看不到。' . ( '' !== $page_parent ? '登記的上層：' . $page_parent . '。' : '' ),
			'bound_to_other'   => '僅限本人：綁給 ' . self::user_label( (int) ( $e['bound_to'] ?? 0 ) ) . '，只有那個帳號能改。',
			'bound_to_missing' => '僅限本人：綁定的帳號 #' . (int) ( $e['bound_to'] ?? 0 ) . ' 已不存在（刪掉的帳號，或從別站匯入的設定），這一頁現在連管理員也打不開。按 × 移除這個頁面的規則，再按「儲存設定」。',
		][ $kind ] ?? '';
		$attrs = $readonly
			? ' data-unlisted-readonly="1" data-slug="' . esc_attr( $slug ) . '"'
			: ' data-unlisted-key="' . esc_attr( (string) ( $e['key'] ?? '' ) ) . '" data-slug="' . esc_attr( $slug ) . '"';
		$attrs .= ' data-unlisted-level="' . esc_attr( $level ) . '"';
		if ( ! empty( $e['core_rules'] ) ) {
			$attrs .= ' data-core-rules="1"';
		}
		if ( $gone ) {
			$attrs .= ' data-unlisted-bound-missing="1"';
		}
		?>
		<tr<?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 上面逐欄 escape ?>>
			<td>
				<div class="menu-line">
					<code><?php echo esc_html( $slug ); ?></code>
					<span class="level-badge<?php echo 'sub' === $level ? ' level-sub' : ''; ?>"><?php echo 'sub' === $level ? '子頁' : '頂層'; ?></span>
					<?php if ( ! empty( $e['core_rules'] ) ) : ?>
						<span class="level-badge level-core" title="這一列有 YS CART 寫入的可見規則：本外掛原樣保留、不執行。移除這個頁面的規則會一起刪掉。">YS CART 規則</span>
					<?php endif; ?>
					<span class="ys-ec-preview-badges" aria-live="polite"></span>
				</div>
				<p class="description"><?php echo esc_html( $why . ( 'sub' === $level && '' !== $parent ? '（設定在「' . $parent . '」底下）' : '' ) ); ?></p>
				<?php if ( $rows > 1 ) : ?>
					<p class="description"><?php echo esc_html( '這個頁面有 ' . $rows . ' 列設定，這裡顯示最後一列；儲存修改時會一起改成這裡的設定。' ); ?></p>
				<?php endif; ?>
				<?php if ( ! $readonly && ! $gone && (int) ( $e['self_only_uid'] ?? 0 ) > 0 ) : ?>
					<p class="description">僅限本人：你（要取消請移除這個頁面的規則）。</p>
				<?php endif; ?>
			</td>
			<?php if ( $readonly || $gone ) : ?>
				<td><?php echo esc_html( null !== $access ? '另有「誰看得到」的設定' : ( [] !== $roles ? '只有 ' . implode( '、', array_map( 'strval', $roles ) ) : '不限' ) ); ?>
					<?php echo self::access_also_html( $e['access_also'] ?? null, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- access_also_html() 內已逐欄 escape ?></td>
				<td class="ysca-text-center"><?php echo $hide ? '是' : '—'; ?></td>
				<?php if ( $gone ) : ?>
					<td class="ys-ec-row-actions">
						<button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-unlisted-remove" title="移除這個頁面的規則（按「儲存設定」後生效）">×</button>
					</td>
				<?php else : ?>
					<td class="ys-ec-row-actions"><span class="ysca-text-muted">只能看</span></td>
				<?php endif; ?>
			<?php else : ?>
				<td>
					<div class="role-cb-group">
						<?php echo YSMenuRouter::is_own_page( $slug ) ? self::role_picker_html( $roles ) : self::access_picker_html( $roles, $access ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 兩個函式內已逐欄 escape ?>
					</div>
					<?php echo self::access_also_html( $e['access_also'] ?? null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- access_also_html() 內已逐欄 escape ?>
				</td>
				<td class="ys-ec-hide-cb">
					<input type="checkbox" class="ys-ec-hide-checkbox" title="勾選後這一頁對管理員以外的帳號隱藏（直接開網址也擋）" <?php checked( $hide ); ?>>
				</td>
				<td class="ys-ec-row-actions">
					<button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-unlisted-remove" title="移除這個頁面的規則（按「儲存設定」後生效）">×</button>
				</td>
			<?php endif; ?>
		</tr>
		<?php
	}

	/**
	 * 一個分頁已存的列，以 slug 索引（分隔列不算；同一個 slug 有好幾列時用最後一列）。
	 *
	 * v1.5.1：網址帶 %xx 的選單（存檔時 %xx 被拿掉）、「自訂」（return 每頁不同）、v1.11.0：自訂文章類型的分類子選單
	 * （側欄是 &amp;post_type=，存下的是 &post_type=）：這次列出的實際 slug 原字串對不到已存的設定時，以鍵
	 * （YSMenuRouter::slug_key()）找，表格才會顯示已存的順序、名稱、角色、隱藏。
	 *
	 * @param array<int|string, mixed>         $saved_items 已存的列。
	 * @param array<int, array<string, mixed>> $items       這次列出的選單。
	 * @return array<string, array<string, mixed>>
	 */
	private static function saved_by_slug( array $saved_items, array $items ): array {
		$out    = [];
		$by_key = [];
		foreach ( $saved_items as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) ) {
				$out[ (string) $row['slug'] ] = $row;
				$by_key[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] = $row;
			}
		}
		foreach ( $items as $it ) {
			$live = (string) ( $it['slug'] ?? '' );
			if ( '' === $live || isset( $out[ $live ] ) || ! YSMenuRouter::slug_is_altered( $live ) ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( $live );
			if ( isset( $by_key[ $key ] ) ) {
				$out[ $live ] = $by_key[ $key ];
			}
		}
		return $out;
	}

	/**
	 * 左側選單上的分組標籤，各是設定裡的哪一個。
	 *
	 * 名稱可以一樣；兩個連在一起時左側選單只畫得出後面那一個。所以由下往上認：排在下一個選單前面的同名標籤裡，最靠近那個選單的。
	 *
	 * @param array<int, array<string, mixed>>               $items  左側選單的項目與分組標籤，由上到下。
	 * @param array<int, array{place:array{0:int,1:int},title:string}> $labels 設定裡的標籤，照位置由前到後。
	 * @param array<string, array{0:int,1:int}>              $place  選單在設定裡的位置。
	 * @return array<int, int> 第幾個項目 => $labels 的第幾個。
	 */
	private static function shown_labels( array $items, array $labels, array $place ): array {
		$which = [];
		$last  = [ PHP_INT_MAX, 0 ]; // 已經認到哪一個標籤。
		$next  = $last; // 下一個選單的位置；沒存過的不知道，看再下一個。
		foreach ( array_reverse( $items, true ) as $n => $item ) {
			if ( empty( $item['label'] ) ) {
				if ( empty( $item['access_hidden'] ) ) {
					$next = $place[ YSMenuRouter::slug_key( (string) ( $item['slug'] ?? '' ) ) ] ?? $next;
				}
				continue;
			}
			// 其他外掛把選單搬走時，位置對不上；那就只看標籤彼此的先後。
			foreach ( [ min( $last, $next ), $last ] as $before ) {
				foreach ( array_reverse( $labels, true ) as $i => $label ) {
					if ( $label['place'] < $before && wp_strip_all_tags( $label['title'] ) === $item['title'] ) {
						$which[ $n ] = $i;
						$last        = $label['place'];
						break 2;
					}
				}
			}
		}
		return $which;
	}

	/**
	 * v1.12.6：「主選單（頂層）」分頁有哪些列、照什麼順序、順序欄填多少：由上到下就是這次的左側選單（含分組標籤），逐項照列，不用順序值重排。
	 *
	 * 以前照順序值排，這幾種列跟左側選單不同，存一次左側選單就跟著跳：複製／已移到主選單的項目（位置是在「全部選單」分頁指定的 after，
	 * 順序值常是 0，全部列在最上面）、跟選單同一個順序值的分組標籤（側欄照存下的先後）、前面那個選單改「顯示在」別的上層的項目。
	 *
	 * 順序欄：
	 * - 存過順序的照存下的值。
	 * - 沒存過的、位置另外指定的跟前一列同一個值：側欄同一個值照送出的先後排，存完還是在同一個地方。
	 * - 沒存過、接在不在這張表上的選單（綁給另一個管理員的）後面的：那個選單的下一號。
	 * - 側欄放在最後的（YSMenuRouter::unlisted_top_positions() 是空字串）從目前最大的往上加 10。
	 * - 側欄這次沒有照設定重排的（主選單分頁沒存過；null）照 WordPress 的順序編 10、20、30…。
	 *
	 * 「誰看得到」把自己也擋掉的選單不在左側選單上，照存下的順序值插進來（位置另外指定的接在指定的那一列後面），之後才改得回去。
	 * 沒存過、接在它後面的選單列在它下面：看得到它的帳號就是這個先後。
	 *
	 * @param array<int, array<string, mixed>>   $items         get_all_admin_menu_items( true )：左側選單的項目與分組標籤，由上到下。
	 * @param array<string, array<string,mixed>> $saved_by_slug wp_native 已存設定（以 slug 索引）。
	 * @param array<int|string, mixed>           $saved_items   wp_native 已存的列（含分隔列），照存下的先後。
	 * @return array<int, array<string, mixed>> kind（item｜separator）、order、item、saved、title；kept＝位置另外指定的列存下的順序值（其他是 null）。
	 */
	private static function wp_native_table( array $items, array $saved_by_slug, array $saved_items ): array {
		$positions = YSMenuRouter::unlisted_top_positions();

		// 在設定裡的位置 [ 順序值, 第幾列 ]：同一個順序值時側欄照存下的先後（同一個選單有好幾列時照最後一列，跟表格顯示的設定同一列）。
		$labels = [];
		$place  = [];
		$pinned = []; // 位置另外指定的 => 接在哪個選單後面。
		foreach ( array_values( $saved_items ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$order = (int) ( $row['order'] ?? 0 );
			if ( ! empty( $row['separator'] ) ) {
				$labels[] = [ 'kind' => 'separator', 'order' => $order, 'place' => [ $order, $i ], 'last' => false, 'title' => (string) ( $row['title'] ?? '' ) ];
			} elseif ( ! empty( $row['slug'] ) && ! isset( $row['after'] ) ) {
				$place[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] = [ $order, $i ];
			} elseif ( ! empty( $row['slug'] ) ) {
				$pinned[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] = YSMenuRouter::slug_key( (string) $row['after'] );
			}
		}
		usort( $labels, static fn( array $a, array $b ): int => $a['place'] <=> $b['place'] );

		$rows   = [];
		$absent = []; // 不在左側選單上的（「誰看得到」把自己也擋掉的）。
		$count  = 0;
		$which  = self::shown_labels( $items, $labels, $place );
		foreach ( $items as $n => $item ) {
			if ( ! empty( $item['label'] ) ) {
				if ( isset( $which[ $n ] ) ) {
					$rows[] = $labels[ $which[ $n ] ];
					unset( $labels[ $which[ $n ] ] );
				}
				continue;
			}
			++$count;
			$slug   = (string) ( $item['slug'] ?? '' );
			$saved  = $saved_by_slug[ $slug ] ?? [];
			$kept   = is_string( $saved['after'] ?? null ) ? (int) ( $saved['order'] ?? 0 ) : null;
			$behind = null === $kept ? ( $positions[ $slug ] ?? null ) : $saved['after']; // 接在哪個選單後面（沒存過的：''＝最後）。
			$hidden = ! empty( $item['access_hidden'] );
			$entry  = [
				'kind'   => 'item',
				'order'  => null, // 跟前一列同一個值（下面編）。
				'place'  => null,
				'item'   => $item,
				'saved'  => $saved,
				'kept'   => $kept,
				'last'   => null === $kept && '' === $behind,
				'behind' => YSMenuRouter::slug_key( (string) $behind ),
			];
			if ( null === $kept && isset( $saved['order'] ) ) {
				$entry['order'] = (int) $saved['order'];
				$entry['place'] = $place[ YSMenuRouter::slug_key( $slug ) ] ?? [ $entry['order'], -1 ];
			} elseif ( $hidden ? null === $kept : null === $positions ) {
				$entry['order'] = $count * 10;
				$entry['place'] = [ $entry['order'], -1 ];
			}
			if ( $hidden ) {
				$absent[] = $entry;
				continue;
			}
			$rows[] = $entry;
		}

		// 側欄放在最後的只算最後那一段：其他外掛把它排到前面去的，跟前一列同一個值。
		$end   = true;
		$next  = [ PHP_INT_MAX, 0 ];
		$shown = [];
		for ( $i = count( $rows ) - 1; $i >= 0; --$i ) {
			$end = $end && null === $rows[ $i ]['order'];
			if ( ! $end ) {
				$rows[ $i ]['last'] = false;
			}
			$rows[ $i ]['next'] = $next;
			$next               = $rows[ $i ]['place'] ?? $next;
			if ( 'item' === $rows[ $i ]['kind'] ) {
				$shown[ YSMenuRouter::slug_key( (string) $rows[ $i ]['item']['slug'] ) ] = true;
			}
		}
		// 沒有自己的位置的（沒存過、位置另外指定）跟前一列同一個位置；接在不在左側選單上的選單後面的照那個選單的位置，才知道那個選單要插在它上面。
		$prev = [ PHP_INT_MIN, 0 ];
		foreach ( $rows as $i => $row ) {
			if ( null === $row['place'] ) {
				$above        = isset( $shown[ $row['behind'] ] ) ? $prev : ( $place[ $row['behind'] ] ?? $prev );
				$row['place'] = $row['last'] ? [ PHP_INT_MAX, 0 ] : max( $prev, min( $above, $row['next'] ) );
			}
			$prev                = $row['place'];
			$rows[ $i ]['place'] = $prev;
		}

		// 不在左側選單上的（底下這次沒有選單的標籤也是）：照位置插進來，排在最後那一段前面。
		$insert = static function ( array $entry ) use ( &$rows ): void {
			$to = count( $rows );
			foreach ( $rows as $i => $row ) {
				if ( $row['place'] >= $entry['place'] ) {
					$to = $i;
					break;
				}
			}
			array_splice( $rows, $to, 0, [ $entry ] );
		};
		foreach ( array_merge( $labels, $absent ) as $entry ) {
			if ( null === ( $entry['kept'] ?? null ) ) {
				$insert( $entry );
			}
		}
		foreach ( $absent as $entry ) {
			if ( null === $entry['kept'] ) {
				continue;
			}
			$after = YSMenuRouter::slug_key( (string) $entry['saved']['after'] );
			$found = '' === $after ? -1 : null;
			foreach ( $rows as $i => $row ) {
				if ( null === $found && 'item' === $row['kind'] && YSMenuRouter::slug_key( (string) $row['item']['slug'] ) === $after ) {
					$found = $i;
				}
			}
			if ( null === $found ) {
				// v1.14.0：它接的選單也不在這張表上：插在那個選單的位置。以前一律在最上面，接在它後面、沒存過的選單存檔時會跟著它跑到那個選單後面。
				for ( $seen = []; ! isset( $place[ $after ] ) && isset( $pinned[ $after ] ) && ! isset( $seen[ $after ] ); $after = $pinned[ $after ] ) {
					$seen[ $after ] = true;
				}
				$insert( array_merge( $entry, isset( $place[ $after ] ) ? [ 'place' => $place[ $after ], 'behind' => $after ] : [ 'order' => $entry['kept'], 'place' => [ $entry['kept'], -1 ] ] ) );
			} else {
				array_splice( $rows, $found + 1, 0, [ array_merge( $entry, [ 'place' => $rows[ $found ]['place'] ?? [ PHP_INT_MIN, 0 ] ] ) ] );
			}
		}

		// 編數字。不在這張表上的列（綁給另一個管理員的、外掛停用中的）存檔時照原本的數字接在最後，所以接在它後面的要比它大一號、
		// 排在最後的也要比它大，存完才不會跑到它前面。
		$cap  = [];
		$next = PHP_INT_MAX;
		foreach ( array_reverse( $rows, true ) as $i => $row ) {
			$cap[ $i ] = $next;
			$next      = $row['order'] ?? $next;
			if ( 'item' === $row['kind'] ) {
				unset( $place[ YSMenuRouter::slug_key( (string) $row['item']['slug'] ) ] );
			}
		}
		$prev = 0;
		$max  = max( [ 0, ...array_column( $place, 0 ) ] );
		foreach ( $rows as $i => $row ) {
			if ( null === $row['order'] ) {
				$above               = isset( $place[ $row['behind'] ] ) ? min( $place[ $row['behind'] ][0] + 1, $cap[ $i ] ) : 0;
				$rows[ $i ]['order'] = $row['last'] ? $max + 10 : max( $prev, $above );
			}
			$prev = $rows[ $i ]['order'];
			$max  = max( $max, $prev );
		}
		return $rows;
	}

	/**
	 * v1.3.2：「主選單（頂層）」分頁的列（哪些列、什麼順序見 wp_native_table()）。
	 *
	 * @param array<int, array<string, mixed>>   $items          get_all_admin_menu_items( true )。
	 * @param array<string, array<string,mixed>> $saved_by_slug  wp_native 已存設定（以 slug 索引）。
	 * @param array<int|string, mixed>           $saved_items    wp_native 已存的列（含分隔列）。
	 * @param array<string, array<string,mixed>> $copy_entries   YSMenuRouter::copy_entries()。
	 * @param array<string, bool>                $promoted_urls  已提升項的 URL => true。
	 */
	private static function render_wp_native_rows( array $items, array $saved_by_slug, array $saved_items, array $copy_entries, array $promoted_urls ): void {
		// v1.7.0：自訂連結（側欄上的代稱＝YSMenuRouter::custom_menu_key()）。只認側欄上真的是自訂連結的那一項：
		// 網址跟現有選單相同而沒加進側欄的，不會把那個真的選單畫成自訂連結。
		$custom_by_key = [];
		foreach ( YSPermissionController::sanitize_custom_items( (array) ( YSSettingsInUse::stored_config()['custom_items']['items'] ?? [] ) ) as $ci ) {
			$custom_by_key[ YSMenuRouter::slug_key( YSMenuRouter::custom_menu_key( $ci['url'] ) ) ] = $ci;
		}

		foreach ( self::wp_native_table( $items, $saved_by_slug, $saved_items ) as $entry ) {
			if ( 'separator' === $entry['kind'] ) {
				self::render_separator_row( 'wp_native', $entry['title'], $entry['order'] );
				continue;
			}
			$item_slug = (string) ( $entry['item']['slug'] ?? '' );
			$copy      = $copy_entries[ $item_slug ] ?? null;
			$extra     = [
				'copy'   => $copy,
				'custom' => ( null === $copy && ! empty( $entry['item']['custom'] ) ) ? ( $custom_by_key[ YSMenuRouter::slug_key( $item_slug ) ] ?? null ) : null,
				'kept'   => $entry['kept'],
				// v1.14.0：你自己看不到、也還沒有位置的選單（表上列在最後）。
				'loose'  => ! empty( $entry['item']['access_hidden'] ) && null === $entry['kept'] && ! isset( $entry['saved']['order'] ),
			];
			self::render_item_row( 'wp_native', $entry['item'], $entry['saved'], $entry['order'], $promoted_urls, $extra );
		}
	}

	/**
	 * v1.3.2：「全部選單（含子選單）」分頁的列。
	 *
	 * 子選單按「複製到主選單」或「移到主選單」後，會在主列表裡以一列完整的頂層列出現（可拖拉排序、改名、
	 * 換圖示、角色、隱藏、刪除），位置緊接在原父選單那一組之後。
	 * v1.13.0：由上到下就是這次的左側選單（YSAllMenusTable::arrange()）：頂層、分組標籤、複製／已移到主選單的項目跟主選單分頁
	 * 同一份；這次不在側欄上的複製／已移到主選單的項目依指定的位置（after 錨點，退回原父選單）插在對應位置。
	 *
	 * @param array<int, array<string, mixed>>   $items            YSAllMenusTable::at_home( get_all_ys_cart_endpoints() )（真實頂層＋子頁；不含複製／提升／分隔列）。
	 * @param array<string, mixed>               $saved_config     完整設定。
	 * @param array<string, array<string,mixed>> $saved_by_slug    ys_cart 已存設定（以 slug 索引）。
	 * @param array<string, array<string,mixed>> $copy_entries     YSMenuRouter::copy_entries()。
	 * @param array<string, string>              $top_titles       頂層 slug（WordPress 換過代稱的，是原本那一個）=> 名稱。
	 */
	private static function render_ys_cart_rows( array $items, array $saved_config, array $saved_by_slug, array $copy_entries, array $top_titles ): void {
		$ys_cart_items = (array) ( $saved_config['ys_cart']['items'] ?? [] );
		$native_items  = (array) ( $saved_config['wp_native']['items'] ?? [] );

		// wp_native 的頂層設定列（複製／已移到主選單項目的 after / 名稱 / 圖示 / 角色 / 隱藏 / 僅限本人）。
		// v1.5.1：另以鍵索引（YSMenuRouter::slug_key()）：「自訂」移到主選單後，兩個分頁存下的代稱字串不一樣。
		$native_by_slug = [];
		$native_by_key  = [];
		foreach ( $native_items as $r ) {
			if ( is_array( $r ) && empty( $r['separator'] ) && ! empty( $r['slug'] ) ) {
				$native_by_slug[ (string) $r['slug'] ] = $r;
				$native_by_key[ YSMenuRouter::slug_key( (string) $r['slug'] ) ] = $r;
			}
		}
		$native_for = static function ( string $key ) use ( $native_by_slug, $native_by_key ): array {
			return $native_by_slug[ $key ] ?? ( $native_by_key[ YSMenuRouter::slug_key( $key ) ] ?? [] );
		};

		// 已移到主選單（promote_to_top）的子選單：改成頂層列顯示，不在原父選單底下重複。
		// v1.5.1：外部網址的子選單不移到主選單，存過也照原位列成子選單（跟側欄一樣）。
		$promoted_subs   = [];
		$promoted_by_key = [];
		foreach ( $ys_cart_items as $ci ) {
			if ( is_array( $ci ) && ! empty( $ci['promote_to_top'] ) && 'sub' === (string) ( $ci['level'] ?? '' ) && ! empty( $ci['slug'] )
				&& ! YSMenuRouter::is_external_url( (string) $ci['slug'] ) ) {
				$promoted_subs[ (string) $ci['slug'] ]                            = $ci;
				$promoted_by_key[ YSMenuRouter::slug_key( (string) $ci['slug'] ) ] = $ci;
			}
		}

		// v1.5.1：複製項以鍵也找得到（原子選單網址帶 %xx 時，側欄上的複製項代稱是實際字串）。
		$copy_by_key = [];
		foreach ( $copy_entries as $ck => $ce ) {
			$ck = (string) $ck;
			if ( YSMenuRouter::slug_is_altered( $ck ) && ! isset( $copy_by_key[ YSMenuRouter::slug_key( $ck ) ] ) ) {
				$copy_by_key[ YSMenuRouter::slug_key( $ck ) ] = $ce;
			}
		}

		// 頂層名稱：存下的上層原字串對不到時，以鍵找存檔時會被改掉的頂層（網址帶 %xx）。
		$top_title_for = static function ( string $parent ) use ( $top_titles ): ?string {
			if ( isset( $top_titles[ $parent ] ) ) {
				return $top_titles[ $parent ];
			}
			foreach ( $top_titles as $top => $title ) {
				$top = (string) $top;
				if ( '' !== $parent && YSMenuRouter::slug_is_altered( $top ) && YSMenuRouter::slug_key( $top ) === YSMenuRouter::slug_key( $parent ) ) {
					return $title;
				}
			}
			return null;
		};

		// 1) 骨架：真實頂層＋父選單預設頁＋真實子頁＋分隔列，依 order 排序（略過已移到主選單的子頁）。
		//    v1.5.0：還沒有順序值的子頁（新出現的子選單、選單搬家時照預設順序或只帶規則的列）不照列舉序號排，
		//    排回它的上層選單那一組（place_unordered_subs）。
		$skeleton = [];
		$deferred = [];
		$idx      = 0;
		// v1.14.0：同一個代稱可能同時是頂層與它底下的第一個子選單（「文章」），各有各的列：名稱、順序、「顯示在」照自己那一列；
		// 規則照代稱算，兩列都生效，顯示最後一列的。以前名稱這些也照最後一列，存檔就把子選單那一列的「顯示在」寫到頂層。
		$own_rows = [];
		$has_own  = is_callable( [ YSPermissionController::class, 'row_identity' ] ); // 見 suggested_rows()；1.13.0 的這一支外面叫不到，照以前用最後一列。
		foreach ( $has_own ? $ys_cart_items : [] as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ) {
				$own_rows[ YSPermissionController::row_identity( $row, 'ys_cart' ) ] = $row;
			}
		}
		foreach ( $items as $item ) {
			++$idx;
			$slug = (string) ( $item['slug'] ?? '' );
			if ( '' === $slug ) {
				continue;
			}
			$is_sub = 'sub' === (string) ( $item['level'] ?? 'top' );
			$promo  = $promoted_subs[ $slug ]
				?? ( YSMenuRouter::slug_is_altered( $slug ) ? ( $promoted_by_key[ YSMenuRouter::slug_key( $slug ) ] ?? null ) : null );
			if ( $is_sub && null !== $promo
				&& YSMenuRouter::slug_key( (string) ( $promo['parent_slug'] ?? '' ) ) === YSMenuRouter::slug_key( (string) ( $item['parent_slug'] ?? '' ) ) ) {
				continue;
			}
			$saved = $saved_by_slug[ $slug ] ?? [];
			if ( $has_own && [] !== $saved ) {
				$saved = array_intersect_key( $saved, YSPermissionController::RULE_FIELDS + [ 'access_also' => 1 ] )
					+ array_diff_key( $own_rows[ YSPermissionController::row_identity( $item, 'ys_cart' ) ] ?? [], YSPermissionController::RULE_FIELDS + [ 'access_also' => 1 ] );
			}
			$entry = [
				'kind'  => 'item',
				'order' => isset( $saved['order'] ) ? (int) $saved['order'] : ( $idx * 10 ),
				'item'  => $item,
				'saved' => $saved,
			];
			if ( $is_sub && ! isset( $saved['order'] ) ) {
				$deferred[] = $entry;
				continue;
			}
			$skeleton[] = $entry;
		}
		// v1.7.0：子選單分組標題。v1.13.0：以前加的一般分隔列（沒有 subhead）從來沒有作用，不列；分組標籤照主選單分頁的。
		foreach ( $ys_cart_items as $sep ) {
			if ( is_array( $sep ) && ! empty( $sep['separator'] ) && ! empty( $sep['subhead'] ) ) {
				$skeleton[] = [
					'kind'   => 'separator',
					'order'  => (int) ( $sep['order'] ?? 0 ),
					'title'  => (string) ( $sep['title'] ?? '' ),
					'parent' => (string) ( $sep['parent_slug'] ?? '' ),
				];
			}
		}
		// v1.13.0：跟子選單同一個順序值的標題在它上面（側欄的規則，YSMenuRouter::insert_submenu_headings()）。
		usort(
			$skeleton,
			static function ( $a, $b ) {
				return [ $a['order'], $a['kind'] === 'item' ] <=> [ $b['order'], $b['kind'] === 'item' ];
			}
		);
		// v1.13.0：順序值只跟同一個上層底下的比，一組一組補（以前整份清單一起補，夾不進去時整串重編，不動直接存也會改掉存過的順序值）。
		$groups = [];
		foreach ( [ $skeleton, $deferred ] as $waiting => $entries ) {
			foreach ( $entries as $entry ) {
				$parent = (string) ( $entry['parent'] ?? ( 'sub' === ( $entry['item']['level'] ?? 'top' ) ? $entry['item']['parent_slug'] : '' ) );
				$groups[ YSMenuRouter::slug_key( $parent ) ][ $waiting ][] = $entry;
			}
		}
		$skeleton = [];
		foreach ( $groups as $group ) {
			$skeleton = array_merge( $skeleton, self::place_unordered_subs( $group[0] ?? [], $group[1] ?? [] ) );
		}

		// 2) 複製列與已移到主選單列的 descriptor（含錨點 after）。
		$copied_keys = [];
		$descriptors = [];
		foreach ( YSPermissionController::sanitize_top_copies( (array) ( $saved_config['top_copies']['items'] ?? [] ) ) as $sc ) {
			$key = YSMenuRouter::copy_menu_key( $sc['slug'], $sc['parent_slug'] );
			if ( '' === $key ) {
				continue;
			}
			$copied_keys[ $key ] = true;
			$live                = $copy_entries[ $key ] ?? ( $copy_by_key[ YSMenuRouter::slug_key( $key ) ] ?? null );
			$own                 = $native_for( $key );
			$parent_title        = $top_title_for( $sc['parent_slug'] ) ?? ( null !== $live ? $live['parent_title'] : $sc['parent_slug'] );
			$title               = null !== $live ? $live['title'] : self::copy_source_title( $sc['slug'], $sc['parent_slug'], $ys_cart_items );
			$descriptors[]       = [
				'kind'         => 'copy',
				'key'          => $key,
				'copy_slug'    => $sc['slug'],
				'copy_parent'  => $sc['parent_slug'],
				'title'        => $title,
				'parent_title' => $parent_title,
				'parent'       => $sc['parent_slug'],
				'after'        => isset( $own['after'] ) ? (string) $own['after'] : null,
				'own'          => $own,
				'default_icon' => null !== $live ? $live['parent_icon'] : 'dashicons-admin-generic',
				'live'         => null !== $live,
			];
		}
		foreach ( $promoted_subs as $sub_slug => $ci ) {
			$sub_slug = (string) $sub_slug;
			$parent   = (string) ( $ci['parent_slug'] ?? '' );
			$key      = YSMenuRouter::promoted_menu_url( $sub_slug, $parent );
			$own      = $native_for( $key );
			$descriptors[] = [
				'kind'         => 'promoted',
				'key'          => $key,
				'sub_slug'     => $sub_slug,
				'parent'       => $parent,
				'title'        => self::promoted_title( $key, $sub_slug, $ci ),
				'parent_title' => $top_title_for( $parent ) ?? $parent,
				'after'        => isset( $own['after'] ) ? (string) $own['after'] : null,
				'own'          => $own,
				'sub'          => $ci,
				'default_icon' => self::parent_icon_for( $parent ),
			];
		}

		// 3) v1.13.0：頂層與分組標籤照主選單分頁那一份，每個頂層底下接它自己的子選單。
		$native   = YSPermissionController::get_all_admin_menu_items( true );
		$top_rows = self::suggested_rows() ?? $native_items;
		[ $tokens, $descriptors ] = YSAllMenusTable::arrange(
			self::wp_native_table( $native, self::saved_by_slug( $top_rows, $native ), $top_rows ),
			$skeleton,
			$descriptors
		);

		// 4) 這次不在側欄上的 descriptor 插到錨點（after 的真實頂層；退回原父選單；再退回最後）。
		//    v1.5.1：after 與原父選單照原字串找不到時，以鍵找存檔時會被改掉的代稱（resolve_owner()）。
		foreach ( $descriptors as $d ) {
			$after  = null === $d['after'] ? '' : ( '' === $d['after'] ? '' : self::resolve_owner( $tokens, $d['after'] ) );
			$parent = self::resolve_owner( $tokens, $d['parent'] );
			$anchor = ( null !== $d['after'] && ( '' === $d['after'] || '' !== $after ) )
				? $after
				: ( '' !== $parent ? $parent : $d['parent'] );
			$at     = self::anchor_insert_index( $tokens, $anchor );
			array_splice( $tokens, $at, 0, [ [ 'type' => $d['kind'], 'owner' => $d['key'], 'desc' => $d ] ] );
		}

		// v1.7.0：有子選單的頂層（不能降為子選單顯示，display_parent 只給沒有其他子選單的頂層）。
		$has_subs = [];
		foreach ( $tokens as $token ) {
			if ( in_array( $token['type'], [ 'sub', 'shown' ], true ) ) {
				$has_subs[ (string) $token['owner'] ] = true;
			}
		}

		// 5) 輸出。
		foreach ( $tokens as $token ) {
			$entry     = $token['entry'] ?? [];
			$item      = $entry['item'] ?? [];
			$item_slug = (string) ( $item['slug'] ?? '' );
			switch ( $token['type'] ) {
				case 'label':
					self::render_separator_row( 'ys_cart', $entry['title'], $entry['order'] );
					break;
				case 'subhead':
					self::render_separator_row( 'ys_cart', $entry['title'], $entry['order'], '' !== $token['owner'] ? $token['owner'] : $entry['parent'] );
					break;
				case 'place':
					YSAllMenusTable::render_place_row( $entry, $token['group'] );
					break;
				case 'copy':
				case 'promoted':
					self::render_top_copy_row( $token['desc'] );
					break;
				case 'top':
					self::render_item_row( 'ys_cart', $item, $entry['saved'], $token['order'], [], [ 'can_demote' => ! isset( $has_subs[ $item_slug ] ), 'top' => $item_slug, 'list_order' => $entry['order'] ] );
					break;
				case 'self':
					$key = self::copyable_key( $token['page'], $token['owner'] );
					self::render_self_row( $token['page'], $token['owner'], (string) self::parent_self_row_title( $token['page'] ), $top_titles[ $token['owner'] ] ?? $token['owner'], $key, isset( $copied_keys[ $key ] ), $token['first'] );
					break;
				default: // sub、shown。
					$extra  = isset( $item['shown_under'] ) ? [ 'shown_under' => $item['shown_under'], 'list_order' => $entry['order'], 'can_demote' => true ] : [];
					$extra += [ 'unordered' => ! empty( $entry['inserted'] ) ];
					if ( 'sub' === $item['level'] ) {
						$item_parent = (string) $item['parent_slug'];
						$row_key     = self::copyable_key( $item_slug, $item_parent );
						$extra      += [
							'parent_title' => $top_titles[ $item_parent ] ?? $item_parent,
							'copy_key'     => $row_key,
							'copied'       => '' !== $row_key && isset( $copied_keys[ $row_key ] ),
							// 移到主選單用的頂層代稱（原生網址；% 編碼的代稱不提供；v1.5.1：外部網址不提供）。
							'promote_key'  => ( '' !== $row_key && false === strpos( $item_slug . $item_parent, '%' ) && ! YSMenuRouter::is_external_url( $item_slug ) )
								? YSMenuRouter::promoted_menu_url( $item_slug, $item_parent )
								: '',
						];
					}
					self::render_item_row( 'ys_cart', $item, $entry['saved'], $entry['order'], [], $extra );
			}
		}
	}

	/**
	 * v1.5.0：還沒有順序值的子選單排回它的上層選單那一組（接在那一組最後一列之後，依列舉順序＝側欄目前的順序）。
	 *
	 * 「全部選單」分頁的順序是整份清單共用的一串數字。沒有順序值的子選單以前用列舉序號×10，上層那一組前後
	 * 都存過順序時，就可能排進別組中間（例如選單搬家後，新上層底下照預設順序的子選單）。這裡給它們前後兩列之間
	 * 的數字，存檔後位置不會跑掉：原本的列舉序號×10 夾得進去就用它（從沒排過序的站，畫面與數字都跟以前一樣），
	 * 夾不進去就用前一列＋1；連這樣都不行時，整份清單依畫面順序改成 10、20、30…（相對順序不變，按「儲存設定」才寫入）。
	 * v1.13.0：一次只給一個上層的列（子選單一定接在那一組最後，前一列＋1 都夾得進去）。
	 *
	 * @param array<int, array<string, mixed>> $skeleton 已依 order 排好的列。
	 * @param array<int, array<string, mixed>> $deferred 還沒有順序值的子選單列（依列舉順序）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function place_unordered_subs( array $skeleton, array $deferred ): array {
		$out = array_values( $skeleton );
		foreach ( $deferred as $entry ) {
			$parent = (string) ( $entry['item']['parent_slug'] ?? '' );
			$at     = null;
			foreach ( $out as $i => $e ) {
				if ( 'item' !== $e['kind'] ) {
					// v1.13.0：同一個上層的子選單標題也算：側欄把沒有順序值的子選單排在標題後面，存了之後也要在後面。
					if ( isset( $e['parent'] ) && YSMenuRouter::slug_key( $e['parent'] ) === YSMenuRouter::slug_key( $parent ) ) {
						$at = $i;
					}
					continue;
				}
				$it     = $e['item'];
				$is_sub = 'sub' === (string) ( $it['level'] ?? 'top' );
				if ( ( ! $is_sub && (string) ( $it['slug'] ?? '' ) === $parent )
					|| ( $is_sub && (string) ( $it['parent_slug'] ?? '' ) === $parent ) ) {
					$at = $i;
				}
			}
			$entry['inserted'] = true;
			if ( null === $at ) {
				$out[] = $entry;
			} else {
				array_splice( $out, $at + 1, 0, [ $entry ] );
			}
		}

		$count = count( $out );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( empty( $out[ $i ]['inserted'] ) ) {
				continue;
			}
			$prev = $i > 0 ? (int) $out[ $i - 1 ]['order'] : null;
			$next = null;
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( empty( $out[ $j ]['inserted'] ) ) {
					$next = (int) $out[ $j ]['order'];
					break;
				}
			}
			$fits = static function ( int $v ) use ( $prev, $next ): bool {
				return $v >= 0 && ( null === $prev || $v > $prev ) && ( null === $next || $v < $next );
			};
			if ( $fits( (int) $out[ $i ]['order'] ) ) {
				continue;
			}
			if ( null !== $prev && $fits( $prev + 1 ) ) {
				$out[ $i ]['order'] = $prev + 1;
				continue;
			}
			foreach ( $out as $k => $e ) {
				$out[ $k ]['order'] = ( $k + 1 ) * 10;
			}
			break;
		}
		return $out;
	}

	/**
	 * v1.3.2：token 串裡對到某個代稱的擁有者（複製／提升列可錨定在真實頂層，或另一個複製／提升列之後）。
	 *
	 * v1.5.1：原字串有就用它；沒有才找存檔時會被改掉、鍵又相同的擁有者（網址帶 %xx、「自訂」，YSMenuRouter::slug_key()）。
	 * 都沒有回空字串。
	 *
	 * @param array<int, array<string, mixed>> $tokens
	 */
	private static function resolve_owner( array $tokens, string $want ): string {
		if ( '' === $want ) {
			return '';
		}
		$key      = YSMenuRouter::slug_key( $want );
		$fallback = '';
		foreach ( $tokens as $t ) {
			$owner = (string) ( $t['owner'] ?? '' );
			if ( '' === $owner ) {
				continue;
			}
			if ( $owner === $want ) {
				return $owner;
			}
			if ( '' === $fallback && '' !== $key && YSMenuRouter::slug_is_altered( $owner ) && YSMenuRouter::slug_key( $owner ) === $key ) {
				$fallback = $owner;
			}
		}
		return $fallback;
	}

	/**
	 * v1.3.2：某錨點那一組最後一列的下一個索引（錨點＝頂層 owner；空字串＝最前面）。
	 *
	 * @param array<int, array<string, mixed>> $tokens
	 */
	private static function anchor_insert_index( array $tokens, string $anchor ): int {
		if ( '' === $anchor ) {
			return 0;
		}
		$last = -1;
		foreach ( $tokens as $i => $t ) {
			if ( (string) ( $t['owner'] ?? '' ) === $anchor ) {
				$last = $i;
			}
		}
		return $last < 0 ? count( $tokens ) : $last + 1;
	}

	/**
	 * v1.3.2：複製來源的名稱（側欄沒出現時從 ys_cart.items 找）。
	 *
	 * @param array<int, array<string, mixed>> $ys_cart_items
	 */
	private static function copy_source_title( string $slug, string $parent, array $ys_cart_items ): string {
		if ( $slug === $parent ) {
			$t = self::parent_self_row_title( $parent );
			return null !== $t ? $t : $slug;
		}
		foreach ( $ys_cart_items as $ci ) {
			if ( is_array( $ci ) && (string) ( $ci['slug'] ?? '' ) === $slug && ! empty( $ci['title_override'] ) ) {
				return (string) $ci['title_override'];
			}
		}
		return $slug;
	}

	/**
	 * v1.3.2：已移到主選單項目的標題（從 $menu 的頂層項找，退回子選單設定名稱、slug）。
	 *
	 * @param array<string, mixed> $ci ys_cart.items 的那一列。
	 */
	private static function promoted_title( string $key, string $sub_slug, array $ci ): string {
		foreach ( self::live_top_rows( $key ) as $m ) {
			$t = YSMenuRouter::plain_title( $m[0] ?? '' );
			if ( '' !== $t ) {
				return $t;
			}
		}
		return ! empty( $ci['title_override'] ) ? (string) $ci['title_override'] : $sub_slug;
	}

	/**
	 * v1.3.2：頂層選單的圖示（複製／提升列預設沿用原父選單圖示）。
	 */
	private static function parent_icon_for( string $parent ): string {
		foreach ( self::live_top_rows( $parent ) as $m ) {
			if ( ! empty( $m[6] ) ) {
				return (string) $m[6];
			}
		}
		return 'dashicons-admin-generic';
	}

	/**
	 * v1.5.1：側欄上對到某個存下代稱的頂層項：原字串相同的；一個都沒有才找存檔時會被改掉、鍵又相同的
	 * （網址帶 %xx、「自訂」移到主選單後的連結，YSMenuRouter::slug_key()）。
	 *
	 * @return array<int, array<int, mixed>>
	 */
	private static function live_top_rows( string $stored ): array {
		global $menu;
		$exact = [];
		$keyed = [];
		$key   = YSMenuRouter::slug_key( $stored );
		foreach ( (array) $menu as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$live = (string) ( $m[2] ?? '' );
			if ( '' !== $stored && $live === $stored ) {
				$exact[] = $m;
			} elseif ( '' !== $key && YSMenuRouter::slug_is_altered( $live ) && YSMenuRouter::slug_key( $live ) === $key ) {
				$keyed[] = $m;
			}
		}
		return [] !== $exact ? $exact : $keyed;
	}

	/**
	 * v1.14.0：現在的名稱跟原名不同時，列上寫出原名；「自訂顯示名稱」的提示寫留空會用哪一個名稱。只有建議排序給了名稱的站才有，
	 * 其他站跟以前一樣。
	 *
	 * @param string $slug     左側選單上的代稱（空字串＝這一列沒有建議名稱）。
	 * @param string $shown    現在的名稱。
	 * @param string $override 這個欄位存的值。
	 * @return array{0:string,1:string} [ 原名的 HTML（沒有就是空字串）, 欄位的提示 ]
	 */
	private static function name_notes( string $slug, string $shown, string $override ): array {
		$notes = method_exists( YSMenuRouter::class, 'name_notes' ) ? YSMenuRouter::name_notes( $slug, $shown ) : [ 'original' => '', 'suggested' => '' ]; // 見 suggested_rows()。
		$empty = '' !== $override ? $notes['suggested'] : ( '' !== $notes['original'] ? $shown : '' );
		return [
			'' === $notes['original'] ? '' : '<span class="ys-ec-copy-source ys-ec-original-name" data-name="' . esc_attr( $notes['original'] ) . '">原名：' . esc_html( $notes['original'] ) . '</span>',
			'' === $empty ? '自訂顯示名稱（留空保留原名）' : '自訂顯示名稱（留空用「' . $empty . '」）',
		];
	}

	/**
	 * 渲染一般 menu item row（v2.39.0：compact + hide cb）
	 *
	 * 結構（單行 ~38px 高）：
	 *   | drag | order | menu-line(strong+code+badge) + title-override-inline | roles | [color?] | hide | 操作 |
	 *
	 * v1.3.0：
	 *   - 全部選單分頁的子選單列，「操作」欄多了「移到主選單」（等同升頂層，與勾選、提升區同步）與
	 *     「複製到主選單」（原位置保留，主選單另外多一個連到同一頁的項目）。
	 *   - 主選單分頁的複製項：標示「複製」與原位置，多一個圖示欄位，「×」換成「刪除複製」。
	 *
	 * @param string               $tab           'wp_native' | 'ys_cart'
	 * @param array<string, mixed> $item          enumeration item（slug / title / level / parent_slug / icon）
	 * @param array<string, mixed> $saved         該 slug 的已存設定（color / roles / title_override / hide / promote_to_top / icon）
	 * @param int                  $order         最終要寫入 input 的 order 值
	 * @param array<string, bool>  $promoted_urls （wp_native tab）promoted URL => true，用於標示「已提升」badge
	 * @param array<string, mixed> $extra         v1.3.0：全部選單分頁子選單列的 parent_title / copy_key / copied；
	 *                                            主選單分頁的 copy（YSMenuRouter::copy_entries() 的一筆，非複製項為 null）、
	 *                                            v1.12.6 kept（位置是在全部選單分頁指定的列：存下的順序值；其他是 null）；
	 *                                            v1.13.0 全部選單分頁的 top（頂層列在側欄上的代稱；順序欄是主選單分頁的順序值）、
	 *                                            list_order（這一列在 ys_cart 的順序值）、shown_under（現在顯示在哪個上層底下）、
	 *                                            unordered（這個子選單還沒排過順序）。
	 */
	private static function render_item_row( string $tab, array $item, array $saved, int $order, array $promoted_urls = [], array $extra = [] ): void {
		$slug           = (string) ( $item['slug'] ?? '' );
		$title          = (string) ( $item['title'] ?? $slug );
		$level          = (string) ( $item['level'] ?? 'top' );
		$parent_slug    = isset( $item['parent_slug'] ) && '' !== (string) $item['parent_slug']
			? (string) $item['parent_slug']
			: null;
		$roles          = isset( $saved['roles'] ) && is_array( $saved['roles'] ) ? $saved['roles'] : [];
		$color          = (string) ( $saved['color'] ?? '' );
		$title_override = (string) ( $saved['title_override'] ?? '' );
		$hide           = ! empty( $saved['hide'] );
		$self_only_uid  = (int) ( $saved['self_only_uid'] ?? 0 );
		$promoted       = ! empty( $saved['promote_to_top'] );
		$is_promoted_top = ( 'wp_native' === $tab ) && isset( $promoted_urls[ $slug ] );

		// v1.3.0：複製到主選單。
		$copy      = ( 'wp_native' === $tab && is_array( $extra['copy'] ?? null ) ) ? $extra['copy'] : null;
		$copy_key  = (string) ( $extra['copy_key'] ?? '' );
		$copied    = ! empty( $extra['copied'] );
		$copy_icon = (string) ( $saved['icon'] ?? '' );

		// v1.7.0：逐項目權限、開新分頁、自訂連結、換到別的上層顯示。
		$access         = YSMenuRouter::sanitize_access( $saved['access'] ?? null );
		$new_tab        = '_blank' === ( $saved['target'] ?? null );
		$custom         = ( 'wp_native' === $tab && is_array( $extra['custom'] ?? null ) ) ? $extra['custom'] : null;
		$own_page       = YSMenuRouter::is_own_page( $slug );
		// v1.12.0：頂層列（不是複製項、自訂連結、已移到主選單的連結、本外掛自己的頁面）可以勾「底下的子選單也照這個設定」。
		$cascadable     = 'sub' !== $level && null === $copy && null === $custom && ! $is_promoted_top && ! $own_page && empty( $item['separator'] );
		// v1.12.0：帶參數的連結列（<檔名>.php?page=X&k=v…；不是複製項、自訂連結、本外掛自己的頁面）可以勾「也擋帶這些參數的網址」。
		$subset_parts   = null === $copy && null === $custom && ! $own_page && empty( $item['separator'] ) ? YSMenuRouter::subset_rule_parts( $slug ) : null;
		$display_parent = (string) ( $saved['display_parent'] ?? '' );
		$can_move       = 'wp_native' !== $tab && ! $own_page && ( 'sub' === $level || ! empty( $extra['can_demote'] ) );
		// v1.7.0：「僅限本人」顯示側欄實際生效的綁定（同一個選單在兩個分頁都有列時，後面的列蓋前面）；存檔時兩個分頁一起改。
		// 複製項只看自己的列（它只管複製項）。
		if ( null === $copy ) {
			$self_only_uid = self::$self_only_map[ YSMenuRouter::slug_key( $slug ) ] ?? 0;
		}

		$attrs = '';
		if ( isset( $item['cap'] ) && '' !== (string) $item['cap'] ) {
			$attrs .= ' data-cap="' . esc_attr( (string) $item['cap'] ) . '"';
		}
		if ( isset( $extra['kept'] ) ) {
			// v1.12.6：沒在這一頁動過就送回這個值，伺服器保留指定的位置（permission.js）。
			$attrs .= ' data-kept-order="' . (int) $extra['kept'] . '"';
		}
		if ( ! empty( $extra['loose'] ) ) {
			// v1.14.0：這一頁沒動過順序就照樣不記，別的帳號左側選單上才不會跟著變（permission.js）。
			$attrs .= ' data-loose="1"';
		}
		// v1.13.0：全部選單分頁的頂層列參與主選單的排序；自己在 ys_cart 的順序值另外帶著，沒動就原樣送回。
		$shown_under = $extra['shown_under'] ?? null;
		foreach ( [ 'top' => 'data-top', 'list_order' => 'data-list-order', 'shown_under' => 'data-shown-under' ] as $k => $name ) {
			if ( isset( $extra[ $k ] ) ) {
				$attrs .= ' ' . $name . '="' . esc_attr( (string) $extra[ $k ] ) . '"';
			}
		}
		if ( ! empty( $extra['unordered'] ) ) {
			// v1.13.0：還沒排過順序的子選單：這一組沒動過就不送順序值，側欄照其他外掛原本排的（以前存一次就全部固定下來）。
			$attrs .= ' data-unordered="1"';
		}
		if ( null !== $custom ) {
			// data-slug 是選單代稱（YSMenuRouter::custom_menu_key()），data-custom-url 是網址（存檔時分辨刪掉的與沒列出來的）。
			$attrs .= ' data-custom="1" data-custom-url="' . esc_attr( (string) $custom['url'] ) . '"';
		}
		// v1.7.0：YS CART V3 寫進這一列的可見規則（visibility）：本外掛保留、不執行；移除這一列會一起刪掉，表上標出來。
		$core_rules = isset( $saved['visibility'] );
		if ( $core_rules ) {
			$attrs .= ' data-core-rules="1"';
		}
		if ( 'wp_native' === $tab && 'sub' !== $level && null === $copy ) {
			$attrs .= ' data-default-icon="' . esc_attr( (string) ( $item['icon'] ?? '' ) ) . '"';
		}
		if ( null !== $parent_slug ) {
			$attrs .= ' data-parent="' . esc_attr( $parent_slug ) . '"';
		}
		if ( 'wp_native' !== $tab && isset( $extra['parent_title'] ) ) {
			$attrs .= ' data-parent-title="' . esc_attr( (string) $extra['parent_title'] ) . '"';
		}
		if ( '' !== $copy_key && null !== $parent_slug ) {
			$attrs .= ' data-copy-key="' . esc_attr( $copy_key ) . '" data-copy-slug="' . esc_attr( $slug ) . '" data-copy-parent="' . esc_attr( $parent_slug ) . '"';
		}
		// v1.3.2：移到主選單用的頂層代稱。
		if ( ! empty( $extra['promote_key'] ) ) {
			$attrs .= ' data-promote-key="' . esc_attr( (string) $extra['promote_key'] ) . '"';
		}
		if ( null !== $copy ) {
			$attrs .= ' class="ys-ec-copy-top-row" data-copy="1" data-copy-slug="' . esc_attr( $copy['slug'] ) . '" data-copy-parent="' . esc_attr( $copy['parent'] ) . '" data-default-icon="' . esc_attr( $copy['parent_icon'] ) . '"';
		}

		$is_sub = ( 'sub' === $level );
		[ $original, $empty_means ] = $is_sub || null !== $copy || null !== $custom ? self::name_notes( '', '', '' ) : self::name_notes( $slug, $title, $title_override );
		?>
		<tr data-slug="<?php echo esc_attr( $slug ); ?>" data-level="<?php echo esc_attr( $level ); ?>" data-self-uid="<?php echo (int) $self_only_uid; ?>"<?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped above ?>>
			<?php if ( null !== $shown_under ) : // v1.13.0：換到別的上層顯示的固定接在那一組最後，不能拖。 ?>
				<td></td>
				<td class="ysca-text-center"><span class="ysca-text-muted" title="顯示在別的選單底下時，固定排在最後">—</span></td>
			<?php else : ?>
			<td class="ys-ec-drag-handle" title="拖拉以排序">&#x205E;&#x205E;</td>
			<td>
				<input type="number" class="ys-ec-order-input" value="<?php echo esc_attr( (string) $order ); ?>"
					min="0" max="9999">
			</td>
			<?php endif; ?>
			<td>
				<div class="menu-line">
					<?php if ( $is_sub ) : ?>
						<span class="menu-indent">&#8627;</span>
					<?php endif; ?>
					<strong><?php echo esc_html( $title ); ?></strong>
					<code><?php echo esc_html( null !== $copy ? $copy['slug'] : ( null !== $custom ? (string) $custom['url'] : $slug ) ); ?></code>
					<span class="level-badge<?php echo $is_sub ? ' level-sub' : ''; ?>"><?php echo $is_sub ? '子頁' : '頂層'; ?></span>
					<?php echo self::follows_parent_badge( [ 'level' => $level, 'parent_slug' => $parent_slug ] + $saved, self::$cascading_parents ) . $original; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串（這一列存的設定整份帶進去，access 與舊 roles 都看得到）；name_notes() 內已 escape ?>
					<?php if ( $is_promoted_top ) : ?>
						<span class="level-badge level-promoted" title="此項由「全部選單（含子選單）」的子頁提升而來；到該分頁取消勾選「升頂層」即可還原">已提升</span>
					<?php endif; ?>
					<?php if ( null !== $copy ) : ?>
						<span class="level-badge level-copy" title="從子選單複製到主選單的項目，連到同一頁；原子選單仍在原位">複製</span>
						<span class="ys-ec-copy-source">原位置：<?php echo esc_html( $copy['parent_title'] ); ?> › <?php echo esc_html( $copy['title'] ); ?></span>
					<?php endif; ?>
					<?php if ( null !== $custom ) : ?>
						<span class="level-badge level-custom" title="自己加的連結（不是外掛或 WordPress 註冊的選單）">自訂連結</span>
					<?php endif; ?>
					<?php if ( $core_rules ) : ?>
						<span class="level-badge level-core" title="這一列有 YS CART 寫入的可見規則：本外掛原樣保留、不執行。從清單移除這一列會一起刪掉。">YS CART 規則</span>
					<?php endif; ?>
					<?php if ( ! empty( $item['access_hidden'] ) ) : ?>
						<span class="level-badge level-core" title="「誰看得到」把你也排除了：你的側欄看不到這一項，這裡照樣列出，改回來後按「儲存設定」。">你目前看不到</span>
					<?php endif; ?>
					<span class="ys-ec-preview-badges" aria-live="polite"></span>
				</div>
				<?php if ( null !== $custom ) : ?>
					<div class="ys-ec-custom-fields">
						<input type="text" class="ys-ec-custom-title" value="<?php echo esc_attr( (string) $custom['title'] ); ?>"
							placeholder="連結名稱（必填）" aria-label="連結名稱">
						<input type="text" class="ys-ec-custom-url" value="<?php echo esc_attr( (string) $custom['url'] ); ?>"
							placeholder="網址：https://… 或 edit.php?post_status=draft" aria-label="連結網址" spellcheck="false">
					</div>
				<?php else : ?>
					<input type="text" class="title-override-inline ys-ec-title-override"
						value="<?php echo esc_attr( $title_override ); ?>"
						placeholder="<?php echo esc_attr( $empty_means ); ?>">
				<?php endif; ?>
				<?php if ( 'wp_native' === $tab ) : // v1.7.0：任何頂層項都可以換圖示（以前只有複製項）。 ?>
					<div class="ys-ec-icon-field">
						<button type="button" class="ys-ec-icon-btn" aria-expanded="false" title="選擇圖示">
							<span class="ys-ec-icon-preview" aria-hidden="true"></span>
							<span class="screen-reader-text">選擇圖示</span>
						</button>
						<input type="text" class="ys-ec-icon-input" value="<?php echo esc_attr( $copy_icon ); ?>"
							placeholder="<?php echo esc_attr( null !== $copy ? '圖示：留空沿用原父選單（dashicons-… 或圖片網址）' : '圖示：留空沿用原本的圖示（dashicons-… 或圖片網址）' ); ?>" spellcheck="false">
					</div>
				<?php endif; ?>
				<div class="ys-ec-row-options">
					<label class="ys-ec-newtab-label" title="點這個選單時在新分頁打開">
						<input type="checkbox" class="ys-ec-newtab" <?php checked( $new_tab ); ?>>
						開新分頁
					</label>
					<?php if ( $can_move ) : ?>
						<label class="ys-ec-display-parent-field" title="<?php echo esc_attr( 'sub' === $level ? '把這個子選單放到別的頂層選單底下顯示（連結與權限不變）' : '把這個頂層選單放到別的頂層選單底下，變成子選單顯示（只限沒有其他子選單的頂層）' ); ?>">
							顯示在
							<select class="ys-ec-display-parent">
								<option value=""><?php echo esc_html( 'sub' === $level ? '原本的位置' : '主選單（不搬）' ); ?></option>
								<?php if ( '' !== $display_parent ) : ?>
									<option value="<?php echo esc_attr( $display_parent ); ?>" selected><?php echo esc_html( self::$top_titles_for_select[ $display_parent ] ?? $display_parent ); ?></option>
								<?php endif; ?>
							</select>
						</label>
					<?php endif; ?>
				</div>
			</td>
			<td>
				<div class="role-cb-group">
					<?php
					// v1.7.0：「誰看得到」面板；本外掛自己的頁面只有角色（access 對它不生效，誰能用本外掛由「外掛使用權限」管）。
					// 複製項、自訂連結的規則只管側欄上的那個連結，面板不提供「只藏選單」。
					echo $own_page ? self::role_picker_html( $roles ) : self::access_picker_html( $roles, $access, null !== $copy || null !== $custom, $cascadable, true === ( $saved['access_cascade'] ?? null ), null !== $subset_parts ? $subset_parts['params'] : null, 'subset' === ( $saved['url_match'] ?? null ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 兩個函式內已逐欄 escape
					?>
				</div>
					<?php echo self::access_also_html( $saved['access_also'] ?? null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- access_also_html() 內已逐欄 escape ?>
					<label class="ys-ec-self-only-label" title="勾選後此選單只有目前登入的帳號看得到（含其他管理員）">
						<input type="checkbox" class="ys-ec-self-only" <?php checked( $self_only_uid > 0 ); ?>>
						僅限本人
					</label>
			</td>
			<?php if ( 'wp_native' === $tab ) : ?>
				<td>
					<input type="text" class="ys-ec-color-picker"
						value="<?php echo esc_attr( $color ); ?>"
						data-default-color=""
						placeholder="#0073aa" maxlength="7">
				</td>
			<?php else : ?>
				<td class="ys-ec-promote-cell ysca-text-center">
					<span class="ysca-text-muted" aria-hidden="true">—</span>
				</td>
			<?php endif; ?>
			<td class="ys-ec-hide-cb">
				<input type="checkbox" class="ys-ec-hide-checkbox"
					title="<?php echo esc_attr( null !== $copy ? '對管理員以外的帳號隱藏這個複製項（原子選單與頁面不受影響）' : ( null !== $custom ? '對管理員以外的帳號隱藏這個連結（那一頁本身不受影響）' : '勾選後完全隱藏（含 sidebar + 直接訪問）' ) ); ?>"
					<?php checked( $hide ); ?>>
			</td>
			<td class="ys-ec-row-actions">
				<?php if ( 'wp_native' !== $tab && $is_sub ) : ?>
					<?php if ( ! YSMenuRouter::is_external_url( $slug ) ) : // v1.5.1：外部網址不提供「移到主選單」（請用複製到主選單）。 ?>
					<button type="button" class="ys-ec-row-btn ys-ec-move-btn"
						title="移到主選單：變成 wp-admin 頂層選單，原位置移除">
						<span class="dashicons dashicons-arrow-up-alt" aria-hidden="true"></span><span class="ys-ec-row-btn__label">移到主選單</span>
					</button>
					<?php endif; ?>
					<?php if ( '' !== $copy_key ) : ?>
						<?php self::render_copy_button( $copied ); ?>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( null !== $copy ) : ?>
					<button type="button" class="ys-ec-row-btn ys-ec-row-btn--danger ys-ec-delete-copy" title="刪除這個複製項（原子選單不受影響）">
						<span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="ys-ec-row-btn__label">刪除複製</span>
					</button>
				<?php else : ?>
					<button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-delete-row" title="從清單移除">×</button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * v1.3.0：「複製到主選單」按鈕。已經有複製項時改成「已複製」（同一個子選單只能複製一次）。
	 */
	private static function render_copy_button( bool $copied ): void {
		?>
		<button type="button" class="ys-ec-row-btn ys-ec-copy-btn<?php echo $copied ? ' is-copied' : ''; ?>"
			<?php disabled( $copied ); ?>
			title="<?php echo esc_attr( $copied ? '已經複製到主選單（同一個子選單只能複製一次）；要刪除請按上方複製區的「刪除複製」' : '複製到主選單：主選單另外多一個連到同一頁的項目，原位置保留' ); ?>">
			<span class="dashicons <?php echo $copied ? 'dashicons-yes' : 'dashicons-admin-page'; ?>" aria-hidden="true"></span><span class="ys-ec-row-btn__label"><?php echo $copied ? '已複製' : '複製到主選單'; ?></span>
		</button>
		<?php
	}

	/**
	 * v1.3.0：子選單列可以複製時的選單代稱；不行（代稱帶 % 編碼、組不出安全連結）回空字串。
	 *
	 * 帶 % 的代稱（例：「自訂」的 customize.php?return=%2F…，每一頁都不同）存檔時會被清理掉 % 編碼，
	 * 之後對不回原子選單，所以不提供複製。
	 */
	private static function copyable_key( string $slug, string $parent ): string {
		if ( '' === $slug || '' === $parent || false !== strpos( $slug . $parent, '%' ) ) {
			return '';
		}
		return YSMenuRouter::copy_menu_key( $slug, $parent );
	}

	/**
	 * v1.3.0：父選單本身的預設頁（$submenu[ 父選單 ] 裡與父選單同代稱的那一列）的名稱；沒有回 null。
	 */
	private static function parent_self_row_title( string $parent ): ?string {
		global $submenu;
		if ( '' === $parent || empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
			return null;
		}
		foreach ( $submenu[ $parent ] as $sub ) {
			if ( is_array( $sub ) && (string) ( $sub[2] ?? '' ) === $parent ) {
				$title = YSMenuRouter::plain_title( $sub[0] ?? '' );
				return '' !== $title ? $title : $parent;
			}
		}
		return null;
	}

	/**
	 * v1.3.0：全部選單分頁的「父選單預設頁」列（例如「設定 → 一般」）。
	 *
	 * 它和父選單是同一個代稱：這一組排過順序後固定在第一個、隱藏與角色由父選單那一列決定，所以這一列只提供
	 * 「複製到主選單」。不送進儲存的 ys_cart.items。
	 * v1.13.0：$slug 是這一頁、$parent_slug 是上層；只有 WordPress 換過代稱的頂層兩個不一樣（「使用者」的「個人資料」）。
	 */
	private static function render_self_row( string $slug, string $parent_slug, string $title, string $parent_title, string $copy_key, bool $copied, bool $first ): void {
		$copy_attrs = '' !== $copy_key
			? ' data-copy-key="' . esc_attr( $copy_key ) . '" data-copy-slug="' . esc_attr( $slug ) . '" data-copy-parent="' . esc_attr( $parent_slug ) . '"'
			: '';
		?>
		<tr class="ys-ec-self-row" data-level="self" data-self-row="1" data-parent="<?php echo esc_attr( $parent_slug ); ?>" data-parent-title="<?php echo esc_attr( $parent_title ); ?>"<?php echo $copy_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped above ?>>
			<td></td>
			<td class="ysca-text-center"><span class="ysca-text-muted" title="父選單的預設頁不能排序">—</span></td>
			<td>
				<div class="menu-line">
					<span class="menu-indent">&#8627;</span>
					<strong><?php echo esc_html( $title ); ?></strong>
					<code><?php echo esc_html( $slug ); ?></code>
					<span class="level-badge level-sub">子頁</span>
					<span class="level-badge level-self" title="<?php echo esc_attr( '點父選單「' . $parent_title . '」本身開啟的頁面' ); ?>">父選單預設頁</span>
				</div>
				<p class="ys-ec-self-note"><?php echo $first ? '固定排在第一個' : '底下的子選單排過順序後，固定排在第一個'; ?>；隱藏、角色請設定在「<?php echo esc_html( $parent_title ); ?>」那一列。</p>
			</td>
			<td class="ysca-text-center"><span class="ysca-text-muted" aria-hidden="true">—</span></td>
			<td class="ysca-text-center"><span class="ysca-text-muted" aria-hidden="true">—</span></td>
			<td class="ysca-text-center"><span class="ysca-text-muted" aria-hidden="true">—</span></td>
			<td class="ys-ec-row-actions">
				<?php if ( '' !== $copy_key ) : ?>
					<?php self::render_copy_button( $copied ); ?>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * v1.3.2：「全部選單（含子選單）」分頁裡，由子選單複製或移到主選單而來的「頂層列」（主列表內、可拖拉）。
	 *
	 * 複製列（kind=copy）：原子選單保留，主選單多一個連到同一頁的項目；設定存在 top_copies.items
	 * ＋ wp_native.items 的 ./ 代稱列。已移到主選單列（kind=promoted）：原子選單移除；promote_to_top
	 * 與角色／隱藏／僅限本人存在 ys_cart.items 的子選單列，位置（after）／圖示／顯示名稱存在 wp_native.items
	 * 的原生網址代稱列。兩者的位置都由拖拉決定（after＝接在哪個頂層項後面）。
	 *
	 * @param array<string, mixed> $d descriptor（見 render_ys_cart_rows）。
	 */
	private static function render_top_copy_row( array $d ): void {
		$is_copy = 'copy' === $d['kind'];
		$own     = (array) ( $d['own'] ?? [] );
		$sub     = (array) ( $d['sub'] ?? [] );
		$source  = $is_copy ? $own : $sub; // 角色／隱藏／僅限本人：複製列用自己的 wp_native 列，提升列用子選單列。

		$roles          = isset( $source['roles'] ) && is_array( $source['roles'] ) ? $source['roles'] : [];
		$hide           = ! empty( $source['hide'] );
		$self_only_uid  = (int) ( $source['self_only_uid'] ?? 0 );
		if ( ! $is_copy ) {
			$self_only_uid = self::promoted_self_only_uid( (string) $d['key'], (string) ( $d['sub_slug'] ?? '' ), $self_only_uid );
		}
		$title_override  = (string) ( $own['title_override'] ?? '' );
		if ( '' === $title_override && ! $is_copy ) { // v1.14.0：1.3.1 以前移上去的，名稱只存在子選單那一列；左側選單照它，這裡不列出來的話一存檔就不見。
			$title_override = (string) ( $sub['title_override'] ?? '' );
		}
		$icon           = (string) ( $own['icon'] ?? '' );
		$after          = isset( $own['after'] ) ? (string) $own['after'] : '';
		// v1.7.0：逐項目權限（複製列用自己的列，提升列用子選單列，跟角色一樣）、開新分頁（存在頂層那一列）。
		$access         = YSMenuRouter::sanitize_access( $source['access'] ?? null );
		$new_tab        = '_blank' === ( $own['target'] ?? null );
		// v1.12.0：已移到主選單的帶參數連結也可以勾「也擋帶這些參數的網址」（跟「誰看得到」一樣讀子選單列；存檔時兩邊都寫）。
		$sub_slug       = (string) ( $d['sub_slug'] ?? '' );
		$subset_parts   = $is_copy || YSMenuRouter::is_own_page( $sub_slug ) ? null : YSMenuRouter::subset_rule_parts( $sub_slug );

		$attrs  = ' data-row-kind="' . esc_attr( $d['kind'] ) . '"';
		$attrs .= ' data-copy-key="' . esc_attr( $d['key'] ) . '"';
		$attrs .= ' data-after="' . esc_attr( $after ) . '"';
		$attrs .= ' data-default-icon="' . esc_attr( (string) ( $d['default_icon'] ?? '' ) ) . '"';
		$attrs .= ' data-self-uid="' . (int) $self_only_uid . '"';
		$attrs .= ' data-parent="' . esc_attr( (string) ( $d['parent'] ?? '' ) ) . '"';
		$attrs .= ' data-parent-title="' . esc_attr( (string) ( $d['parent_title'] ?? '' ) ) . '"';
		if ( isset( $d['top'] ) ) {
			// v1.13.0：在側欄上的：側欄上的代稱與主選單分頁的順序值，跟頂層列一起排。不在側欄上的不帶，不參與排序。
			$attrs .= ' data-top="' . esc_attr( $d['top'] ) . '" data-top-order="' . (int) $d['order'] . '"';
			if ( '' !== $d['group'] ) {
				$attrs .= ' data-group="' . esc_attr( $d['group'] ) . '"'; // WordPress 換過代稱的頂層就是這一頁：底下的子選單跟著它。
			}
		}
		if ( $is_copy ) {
			$class  = 'ys-ec-copy-top-row';
			$attrs .= ' data-copy="1" data-copy-slug="' . esc_attr( (string) $d['copy_slug'] ) . '" data-copy-parent="' . esc_attr( (string) $d['copy_parent'] ) . '"';
			$badge  = '複製';
			$badge_cls = 'level-copy';
			$badge_title = '從子選單複製到主選單的項目，連到同一頁；原子選單仍在原位';
		} else {
			$class  = 'ys-ec-promoted-top-row';
			$attrs .= ' data-promoted="1" data-slug="' . esc_attr( (string) $d['sub_slug'] ) . '"';
			$badge  = '已移到主選單';
			$badge_cls = 'level-promoted';
			$badge_title = '由子選單移到主選單的頂層項（原位置已移除）；按「移回原位」還原';
		}
		[ $original, $empty_means ] = $is_copy ? self::name_notes( '', '', '' ) : self::name_notes( (string) $d['key'], (string) $d['title'], $title_override );
		?>
		<tr class="<?php echo esc_attr( $class ); ?>"<?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped above ?>>
			<td class="ys-ec-drag-handle" title="拖拉以排序（放到想要的頂層選單後面）">&#x205E;&#x205E;</td>
			<td class="ysca-text-center">
				<span class="ys-ec-order-drag ysca-text-muted" title="拖拉左側把手調整位置">&#x21C5;</span>
			</td>
			<td>
				<div class="menu-line">
					<strong><?php echo esc_html( (string) $d['title'] ); ?></strong>
					<code><?php echo esc_html( $is_copy ? (string) $d['copy_slug'] : (string) $d['sub_slug'] ); ?></code>
					<span class="level-badge <?php echo esc_attr( $badge_cls ); ?>" title="<?php echo esc_attr( $badge_title ); ?>"><?php echo esc_html( $badge ); ?></span>
					<span class="ys-ec-copy-source">原位置：<?php echo esc_html( (string) ( $d['parent_title'] ?? '' ) ); ?> › <?php echo esc_html( (string) $d['title'] ); ?></span><?php echo $original . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- name_notes() 內已 escape ?>
				</div>
				<input type="text" class="title-override-inline ys-ec-title-override"
					value="<?php echo esc_attr( $title_override ); ?>"
					placeholder="<?php echo esc_attr( $empty_means ); ?>">
				<div class="ys-ec-icon-field">
					<button type="button" class="ys-ec-icon-btn" aria-expanded="false" title="選擇圖示">
						<span class="ys-ec-icon-preview" aria-hidden="true"></span>
						<span class="screen-reader-text">選擇圖示</span>
					</button>
					<input type="text" class="ys-ec-icon-input" value="<?php echo esc_attr( $icon ); ?>"
						placeholder="圖示：留空沿用原父選單（dashicons-… 或圖片網址）" spellcheck="false">
				</div>
				<div class="ys-ec-row-options">
					<label class="ys-ec-newtab-label" title="點這個選單時在新分頁打開">
						<input type="checkbox" class="ys-ec-newtab" <?php checked( $new_tab ); ?>>
						開新分頁
					</label>
				</div>
			</td>
			<td>
				<div class="role-cb-group">
					<?php echo self::access_picker_html( $roles, $access, $is_copy, false, false, null !== $subset_parts ? $subset_parts['params'] : null, 'subset' === ( $source['url_match'] ?? null ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- access_picker_html() 內已逐欄 escape ?>
				</div>
				<?php echo self::access_also_html( $source['access_also'] ?? null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- access_also_html() 內已逐欄 escape（v1.12.0：複製項自己的列也照顯示，跟它的 access 一樣只管這個連結） ?>
				<label class="ys-ec-self-only-label" title="勾選後此選單只有目前登入的帳號看得到（含其他管理員）">
					<input type="checkbox" class="ys-ec-self-only" <?php checked( $self_only_uid > 0 ); ?>>
					僅限本人
				</label>
			</td>
			<td class="ys-ec-promote-cell ysca-text-center">
				<span class="ysca-text-muted" aria-hidden="true">—</span>
			</td>
			<td class="ys-ec-hide-cb">
				<input type="checkbox" class="ys-ec-hide-checkbox"
					title="<?php echo esc_attr( $is_copy ? '對管理員以外的帳號隱藏這個複製項（原子選單與頁面不受影響）' : '對管理員以外的帳號隱藏這個項目' ); ?>"
					<?php checked( $hide ); ?>>
			</td>
			<td class="ys-ec-row-actions">
				<?php if ( $is_copy ) : ?>
					<button type="button" class="ys-ec-row-btn ys-ec-row-btn--danger ys-ec-delete-copy" title="刪除這個複製項（原子選單不受影響）">
						<span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="ys-ec-row-btn__label">刪除複製</span>
					</button>
				<?php else : ?>
					<button type="button" class="ys-ec-row-btn ys-ec-move-back-btn" title="移回原位：把這個項目放回原本的子選單位置">
						<span class="dashicons dashicons-undo" aria-hidden="true"></span><span class="ys-ec-row-btn__label">移回原位</span>
					</button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * 渲染 separator row（v2.39.0：與 main row colspan 對齊）
	 */
	private static function render_separator_row( string $tab, string $title, int $order, ?string $subhead_of = null ): void {
		$subhead = null !== $subhead_of; // v1.7.0：子選單標題。v1.13.0：帶著它在哪個上層底下（data-parent），拖頂層時才跟著走。
		// 主 row column 數：兩 tab 皆 7（wp_native: drag/order/menu/role/color/hide/del；
		// ys_cart: drag/order/menu/role/升頂層/hide/del）
		// separator 的 colspan = main 中間欄（menu+role+color|promote+hide）= 4
		$colspan = 4;
		?>
		<tr data-separator="1" class="ys-ec-separator-row ysca-separator-row<?php echo $subhead ? ' ys-ec-subhead-row' : ''; ?>"<?php echo $subhead ? ' data-subhead="1" data-parent="' . esc_attr( $subhead_of ) . '"' : ''; ?>>
			<td class="ys-ec-drag-handle" title="拖拉以排序">&#x205E;&#x205E;</td>
			<td>
				<input type="number" class="ys-ec-order-input" value="<?php echo esc_attr( (string) $order ); ?>"
					min="0" max="9999">
			</td>
			<td colspan="<?php echo (int) $colspan; ?>" class="ysca-separator-cell">
				<strong class="ysca-separator-title">&mdash;
					<input type="text" class="ys-ec-separator-title ysca-separator-input"
						value="<?php echo esc_attr( $title ); ?>"
						placeholder="標題文字">
					&mdash;</strong>
				<?php if ( $subhead ) : // v1.7.0：子選單分組標題：拖到某個頂層選單的子選單之間，側欄子選單裡會顯示成不可點的小標。 ?>
					<em class="ysca-separator-note ysca-text-muted">(子選單標題：拖到某個選單的子選單之間；後面沒有子選單時不顯示)</em>
				<?php else : ?>
					<em class="ysca-separator-note ysca-text-muted">(分隔列)</em>
				<?php endif; ?>
			</td>
			<td>
				<button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-delete-row" title="從清單移除">×</button>
			</td>
		</tr>
		<?php
	}

	/**
	 * 渲染 user_overrides tab（v2.39.0 完整重做）
	 *
	 * 取代 v2.37.1 的 render_legacy_user_overrides() — 改成：
	 *   1. 上方 toolbar：search input（v1.12.2：「儲存設定」移到分頁最下面的固定儲存列，savebar_html()）
	 *   2. 主清單：每個 user 一張 card（user_login + email + 「移除」 button）
	 *   3. card 內：「完全隱藏 YS CART」checkbox + details（展開可見 slug 多選 grid）
	 *   4. JS：debounced fetch wp/v2/users 自動完成，append/remove card
	 *   5. Save：JS 收集 cards → POST /menu-config payload.user_overrides.items[]
	 */
	private static function render_user_overrides(): void {
		$base_url        = admin_url( 'admin.php?page=' . YSMenuPage::SLUG_PERMISSIONS );
		$config          = YSSettingsInUse::stored_config();
		$saved_overrides = self::normalize_user_overrides_for_render( $config );
		$all_slugs       = self::collect_all_known_slugs();

		$tabs = self::tabs();
		?>
		<div class="ys-ec-permission-admin ysca-section">
			<?php // v2.45.20：page title 由 YSAdminApp::open() 的 page-head 提供，不再 echo <h1>。 ?>

			<?php echo self::tabs_nav( $tabs, 'user_overrides', $base_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tabs_nav 內已逐欄 escape ?>

			<div class="ysca-card">
				<div class="ysca-card__head"><div>
					<h3 class="ysca-card__title">使用者覆寫（指定使用者可見的選單）</h3>
					<p class="ysca-card__sub">
						為特定使用者設定「白名單」選單可見範圍。勾選的選單以外，該使用者
						<strong>看不到</strong>且<strong>無法直接訪問</strong>。<br>
						勾選「僅允許存取受保護的管理選單」後，該使用者只看得到、進得去 YS CART 的頁面（含 YS CART 附加外掛登記給 YS CART 的頁面，例如分潤）、本外掛的頁面，以及透過 <code>ys_admin_menu_extra_admin_slugs</code> filter 指定的頁面（側欄與直接開網址都是）；綁給這位使用者的「僅限本人」選單照樣看得到。控制台、個人資料，以及 Rank Math 這類跟 YS CART 無關的外掛頁面都進不去。
					</p>
					<?php YSSettingsInUse::say(); ?>
				</div></div>
				<div class="inside">

					<div class="ys-ec-user-overrides-toolbar">
						<div class="ys-ec-user-search-wrap">
							<input type="text" id="ys-ec-user-search"
								placeholder="搜尋使用者（輸入帳號或 email，至少 2 字元）"
								autocomplete="off">
							<ul class="ys-ec-user-search-results" id="ys-ec-user-search-results" hidden></ul>
						</div>
					</div>

					<div id="ys-ec-user-overrides-list" data-all-slugs='<?php echo esc_attr( wp_json_encode( $all_slugs ) ); ?>'>
						<?php
						if ( empty( $saved_overrides ) ) :
							?>
							<div class="empty-overrides" id="ys-ec-empty-overrides">
								目前還沒有任何使用者覆寫。<br>
								搜尋使用者後點擊建立第一筆覆寫設定。
							</div>
							<?php
						else :
							foreach ( $saved_overrides as $ov ) :
								self::render_user_override_card( $ov, $all_slugs );
							endforeach;
						endif;
						?>
					</div>

					<!-- 隱藏的 template，給 JS 動態 append 新 card 用 -->
					<template id="ys-ec-user-override-card-template">
						<?php self::render_user_override_card_template( $all_slugs ); ?>
					</template>
				</div>
			</div>
			<?php echo self::savebar_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串 ?>
		</div>
		<?php
	}

	/**
	 * 渲染單一 user override card（v2.39.0）
	 *
	 * @param array<string, mixed>  $ov         user override row（user_id / user_login / user_email / visible_slugs / hide_ys_cart）
	 * @param array<string, string> $all_slugs  全部可選 slug → title 對應表
	 */
	private static function render_user_override_card( array $ov, array $all_slugs ): void {
		$user_id       = (int) ( $ov['user_id'] ?? 0 );
		$user_login    = (string) ( $ov['user_login'] ?? '' );
		$user_email    = (string) ( $ov['user_email'] ?? '' );
		$visible_slugs = (array) ( $ov['visible_slugs'] ?? [] );
		$ys_cart_only  = ! empty( $ov['ys_cart_only'] );
		$slug_count    = count( $all_slugs );
		$picked_count  = count( $visible_slugs );
		// v1.5.1：勾選狀態以鍵也對得上（網址帶 %xx 的選單存檔時 %xx 被拿掉、「自訂」的 return 每頁不同；
		// 以前這種列顯示成沒勾，再按一次儲存就從清單裡掉了）。
		$visible_exact = array_fill_keys( array_map( 'strval', $visible_slugs ), true );
		$visible_keys  = [];
		foreach ( $visible_slugs as $vs ) {
			if ( is_scalar( $vs ) && '' !== YSMenuRouter::slug_key( (string) $vs ) ) {
				$visible_keys[ YSMenuRouter::slug_key( (string) $vs ) ] = true;
			}
		}
		?>
		<div class="ys-ec-user-override-card" data-user-id="<?php echo (int) $user_id; ?>">
			<div class="card-header">
				<strong><?php echo esc_html( $user_login ); ?></strong>
				<code><?php echo esc_html( $user_email ); ?></code>
				<span class="ysca-table__id ysca-text-muted">ID #<?php echo (int) $user_id; ?></span>
				<button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-remove-override" title="移除此使用者覆寫">移除此使用者覆寫</button>
			</div>
			<div class="card-body">
				<label class="ys-cart-only-label">
					<input type="checkbox" class="ys-cart-only" <?php checked( $ys_cart_only ); ?>>
					僅允許存取受保護的管理選單
				</label>
				<?php if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) : ?>
					<p class="description">這個站沒有安裝 YS CART，「受保護的管理選單」只有本外掛自己的頁面：勾選後，這位使用者會進不了後台的其他頁面（包含控制台）。一般情況請不要勾，改用下方的可見清單。</p>
				<?php endif; ?>
				<details>
					<summary>
						展開可見 slug 清單（已選 <span class="picked-count"><?php echo (int) $picked_count; ?></span> / <?php echo (int) $slug_count; ?> 個；空白 = 不限制）
					</summary>
					<div class="slug-grid">
						<?php foreach ( $all_slugs as $slug => $title ) :
							$slug   = (string) $slug;
							$picked = isset( $visible_exact[ $slug ] )
								|| ( YSMenuRouter::slug_is_altered( $slug ) && isset( $visible_keys[ YSMenuRouter::slug_key( $slug ) ] ) );
							?>
							<label>
								<input type="checkbox" class="visible-slug" value="<?php echo esc_attr( $slug ); ?>"
									<?php checked( $picked ); ?>>
								<span><?php echo esc_html( $title ); ?> <code><?php echo esc_html( $slug ); ?></code></span>
							</label>
						<?php endforeach; ?>
					</div>
				</details>
			</div>
		</div>
		<?php
	}

	/**
	 * 渲染 user override card template（給 JS 動態 append 用）
	 *
	 * 輸出與 render_user_override_card 結構相同，但用 placeholder（{{user_login}} 等）
	 * 給 JS 在 clone 時 string-replace。
	 */
	private static function render_user_override_card_template( array $all_slugs ): void {
		$slug_count = count( $all_slugs );
		?>
		<div class="ys-ec-user-override-card" data-user-id="{{user_id}}">
			<div class="card-header">
				<strong>{{user_login}}</strong>
				<code>{{user_email}}</code>
				<span class="ysca-table__id ysca-text-muted">ID #{{user_id}}</span>
				<button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-remove-override" title="移除此使用者覆寫">移除此使用者覆寫</button>
			</div>
			<div class="card-body">
				<label class="ys-cart-only-label">
					<input type="checkbox" class="ys-cart-only">
					僅允許存取受保護的管理選單
				</label>
				<?php if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) : ?>
					<p class="description">這個站沒有安裝 YS CART，「受保護的管理選單」只有本外掛自己的頁面：勾選後，這位使用者會進不了後台的其他頁面（包含控制台）。一般情況請不要勾，改用下方的可見清單。</p>
				<?php endif; ?>
				<details>
					<summary>
						展開可見 slug 清單（已選 <span class="picked-count">0</span> / <?php echo (int) $slug_count; ?> 個；空白 = 不限制）
					</summary>
					<div class="slug-grid">
						<?php foreach ( $all_slugs as $slug => $title ) : ?>
							<label>
								<input type="checkbox" class="visible-slug" value="<?php echo esc_attr( $slug ); ?>">
								<span><?php echo esc_html( $title ); ?> <code><?php echo esc_html( $slug ); ?></code></span>
							</label>
						<?php endforeach; ?>
					</div>
				</details>
			</div>
		</div>
		<?php
	}

	/**
	 * 把 v2.37.1 / v2.38.x 的舊 schema 與 v2.39.0 新 items[] schema 都標準化成 render-ready 格式
	 *
	 * 舊 schema 1（wp_native.user_overrides[user_id]）：
	 *   { "5": { "visible_slugs": [...] } }
	 * 舊 schema 2（ys_cart.hide_for_user_ids[]）：
	 *   [5, 7]
	 * 新 schema（user_overrides.items[]）：
	 *   [ { "user_id": 5, "user_login": "alice", "user_email": "...", "visible_slugs": [...], "hide_ys_cart": false }, ... ]
	 *
	 * @return array<int, array{user_id:int,user_login:string,user_email:string,visible_slugs:array,hide_ys_cart:bool}>
	 */
	private static function normalize_user_overrides_for_render( array $config ): array {
		$out = [];

		// 1. v2.39 新 schema 優先
		$new_items = (array) ( $config['user_overrides']['items'] ?? [] );
		foreach ( $new_items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$user_id = (int) ( $item['user_id'] ?? 0 );
			if ( $user_id <= 0 ) {
				continue;
			}
			$user        = get_userdata( $user_id );
			$visible     = (array) ( $item['visible_slugs'] ?? [] );
			$out[ $user_id ] = [
				'user_id'       => $user_id,
				'user_login'    => $user
					? (string) ( $user->user_login ?: $user->display_name )
					: (string) ( $item['user_login'] ?? ( '使用者 ID ' . $user_id ) ),
				'user_email'    => $user
					? (string) $user->user_email
					: (string) ( $item['user_email'] ?? '（已不存在）' ),
				'visible_slugs' => array_values( array_unique( array_map( 'sanitize_text_field', $visible ) ) ),
				'ys_cart_only'  => ! empty( $item['ys_cart_only'] ) || ! empty( $item['hide_ys_cart'] ),
			];
		}

		// 2. v2.37.1 legacy: wp_native.user_overrides → 補進去（避免遺漏舊資料）
		$legacy = (array) ( $config['wp_native']['user_overrides'] ?? [] );
		foreach ( $legacy as $uid => $row ) {
			$user_id = (int) $uid;
			if ( $user_id <= 0 || isset( $out[ $user_id ] ) ) {
				continue;
			}
			$user    = get_userdata( $user_id );
			$visible = (array) ( $row['visible_slugs'] ?? [] );
			$out[ $user_id ] = [
				'user_id'       => $user_id,
				'user_login'    => $user
					? (string) ( $user->user_login ?: $user->display_name )
					: '使用者 ID ' . $user_id,
				'user_email'    => $user ? (string) $user->user_email : '（已不存在）',
				'visible_slugs' => array_values( array_unique( array_map( 'sanitize_text_field', $visible ) ) ),
				'ys_cart_only'  => false,
			];
		}

		// 3. v2.37.1 legacy: ys_cart.hide_for_user_ids → 補成 hide_ys_cart=true（若未在 1/2 出現）
		$ys_hide = array_map( 'absint', (array) ( $config['ys_cart']['hide_for_user_ids'] ?? [] ) );
		foreach ( $ys_hide as $user_id ) {
			if ( $user_id <= 0 || isset( $out[ $user_id ] ) ) {
				continue;
			}
			$user            = get_userdata( $user_id );
			$out[ $user_id ] = [
				'user_id'       => $user_id,
				'user_login'    => $user
					? (string) ( $user->user_login ?: $user->display_name )
					: '使用者 ID ' . $user_id,
				'user_email'    => $user ? (string) $user->user_email : '（已不存在）',
				'visible_slugs' => [],
				'ys_cart_only'  => true,
			];
		}

		return array_values( $out );
	}

	/**
	 * 收集所有可選 slug → title（給 user override card 內的 slug grid 使用）
	 *
	 * 來源：
	 *   - YSPermissionController::get_all_admin_menu_items()（WP 原生 + 第三方 top-level）
	 *   - YSPermissionController::get_all_ys_cart_endpoints()（YS CART top + sub）
	 *
	 * v1.5.0：YS CART V3 上跟著它指向的頁面判斷的導覽列（YSMenuRouter::nav_target()，例如「顧客」底下的「會員生日」）不列：
	 * 可見清單比對的是那一頁，勾這一列沒有作用（要讓人看到就勾那一頁）。
	 *
	 * @return array<string, string> slug => title
	 */
	private static function collect_all_known_slugs(): array {
		$out = [];
		foreach ( YSPermissionController::get_all_ys_cart_endpoints() as $item ) {
			$slug   = (string) ( $item['slug'] ?? '' );
			$parent = 'sub' === ( $item['level'] ?? 'top' ) ? (string) ( $item['parent_slug'] ?? '' ) : null;
			if ( '' !== $slug && ! isset( $out[ $slug ] ) && YSMenuRouter::nav_target( $slug, $parent ) === $slug ) {
				$prefix       = ( ( $item['level'] ?? 'top' ) === 'sub' ) ? '↳ ' : '';
				$out[ $slug ] = $prefix . (string) ( $item['title'] ?? $slug );
			}
		}
		return $out;
	}

	/**
	 * 取得目前 WP 全域 $menu 中所有 top-level slug + label（snapshot）
	 *
	 * 保留 v2.37.1 簽章 — 給其他可能 import 此 method 的程式碼用。
	 *
	 * @return array<int, array{slug:string,title:string,is_separator:bool}>
	 */
	public static function current_wp_menu_snapshot(): array {
		global $menu;
		$out = [];
		if ( ! is_array( $menu ) ) {
			return $out;
		}
		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug    = isset( $item[2] ) ? (string) $item[2] : '';
			$title   = YSMenuRouter::plain_title( $item[0] ?? '' );
			$classes = isset( $item[4] ) ? (string) $item[4] : '';
			if ( '' === $slug ) {
				continue;
			}
			$out[] = [
				'slug'         => $slug,
				'title'        => $title,
				'is_separator' => ( false !== strpos( $classes, 'wp-menu-separator' ) ),
			];
		}
		return $out;
	}

	/**
	 * 取得 YS CART 自家頂層 menu snapshot（slug 以 ys- 開頭）
	 *
	 * 保留 v2.37.1 簽章。
	 *
	 * @return array<int, array{slug:string,title:string}>
	 */
	public static function current_ys_cart_menu_snapshot(): array {
		global $menu;
		$out = [];
		if ( ! is_array( $menu ) ) {
			return $out;
		}
		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug  = isset( $item[2] ) ? (string) $item[2] : '';
			$title = YSMenuRouter::plain_title( $item[0] ?? '' );
			if ( '' === $slug || 0 !== strpos( $slug, 'ys-' ) ) {
				continue;
			}
			$out[] = [ 'slug' => $slug, 'title' => $title ];
		}
		return $out;
	}

	/**
	 * v1.7.0：「角色可見」欄的下拉面板。
	 *
	 * 列出站上全部角色（role_choices()）；已存、但站上已經沒有的角色也列出並標示，勾選狀態照存的值。
	 * 1.6.0 以前只列 administrator、shop_manager、editor 三種，其他角色（作者、顧客、自訂角色…）在表上看不到，
	 * 按一次儲存就被清掉，該列從「只有這些角色」變成「不限角色」。
	 *
	 * @param array<int, mixed> $roles 這一列存的角色。
	 */
	private static function role_picker_html( array $roles ): string {
		$choices = self::role_choices();
		$labels  = [];
		$html    = '';
		foreach ( $choices as $key => $label ) {
			$key = (string) $key; // 純數字的角色鍵在 PHP 陣列裡是整數鍵，存下的是字串。
			$on  = in_array( $key, $roles, true );
			if ( $on ) {
				$labels[] = $label;
			}
			$html .= '<label><input type="checkbox" class="ys-ec-role-cb" data-role="' . esc_attr( $key ) . '"' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		foreach ( $roles as $key ) {
			if ( ! is_string( $key ) || '' === $key || isset( $choices[ $key ] ) ) {
				continue;
			}
			$labels[] = $key;
			$html    .= '<label class="ys-ec-roles__missing" title="站上已經沒有這個角色；取消勾選後儲存就會移除"><input type="checkbox" class="ys-ec-role-cb" data-role="' . esc_attr( $key ) . '"' . checked( true, true, false ) . '> ' . esc_html( $key . '（角色已不存在）' ) . '</label>';
		}
		return '<details class="ys-ec-roles"><summary class="ys-ec-roles__sum" title="沒有勾選＝不限角色">' . esc_html( self::role_summary( $labels ) ) . '</summary><div class="ys-ec-roles__panel">' . $html . '</div></details>';
	}

	/** v1.7.0：「誰看得到」面板的流水號（每一列的單選鈕 name 要不同）。 */
	private static int $access_seq = 0;

	/** v1.7.0：「顯示在」下拉選單用的頂層名稱：slug => 名稱（render_rest_ui() 準備）。 @var array<string,string> */
	private static array $top_titles_for_select = [];

	/** v1.7.0：側欄「僅限本人」實際生效的帳號：鍵 => 帳號（render_rest_ui() 準備；YSMenuRouter::sidebar_self_only_map()）。 @var array<string,int> */
	private static array $self_only_map = [];

	/** v1.12.0：勾了「底下的子選單也照這個設定」的上層：鍵 => true（render_rest_ui() 準備）。 @var array<string,bool> */
	private static array $cascading_parents = [];

	/**
	 * v1.12.0：已存設定裡勾了串聯、而且有「誰看得到」的頂層列（兩個分頁；全部選單分頁只看 level=top）。移轉來的限制（access_also）裡
	 * 帶了「含子選單」的那一條也算（跟 YSMenuRouter::cascade_context() 一樣）。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,bool>
	 */
	private static function cascading_parent_keys( array $config ): array {
		$out = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( is_array( $config[ $tab ]['items'] ?? null ) ? $config[ $tab ]['items'] : [] as $row ) {
				if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) || ( 'ys_cart' === $tab && 'top' !== ( $row['level'] ?? 'top' ) ) ) {
					continue;
				}
				$cascades = true === ( $row['access_cascade'] ?? null ) && null !== YSMenuRouter::sanitize_access( $row['access'] ?? null );
				foreach ( YSMenuRouter::access_also_entries( $row['access_also'] ?? null ) as $entry ) {
					$cascades = $cascades || ! empty( $entry['cascade'] );
				}
				if ( $cascades ) {
					$out[ YSMenuRouter::slug_key( $row['slug'] ) ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * v1.12.0：子頁列的小標「跟著上層」：上層勾了串聯、這一列自己沒有「誰看得到」（access，或「只有這些角色」存成的舊 roles）時才有
	 * （照已存的設定；改了勾選要存檔後重新整理才會變）。這一列的移轉來的限制（access_also）不算自己的規則：有的話照樣跟著上層。
	 *
	 * @param array<string,mixed> $row       這一列（level、parent_slug、access、roles）。
	 * @param array<string,bool>  $cascading cascading_parent_keys()
	 */
	private static function follows_parent_badge( array $row, array $cascading ): string {
		$parent = is_string( $row['parent_slug'] ?? null ) ? YSMenuRouter::slug_key( $row['parent_slug'] ) : '';
		if ( 'sub' !== ( $row['level'] ?? 'top' ) || '' === $parent || ! isset( $cascading[ $parent ] ) || null !== YSMenuRouter::sanitize_access( $row['access'] ?? null )
			|| [] !== array_filter( array_map( 'sanitize_key', (array) ( $row['roles'] ?? [] ) ) ) ) {
			return '';
		}
		$who = 'profile.php' === ( $row['slug'] ?? '' ) && 'users.php' === $parent ? '只有看得到使用者清單的帳號這樣；其他帳號的「個人資料」是自己的主選單，不受影響。' : '';
		return '<span class="level-badge" title="' . esc_attr( '上層的規則含底下的子選單（勾了「底下的子選單也照這個設定」，或移轉來的限制含子選單），這一列沒有自己的「誰看得到」，照上層判斷。' . $who ) . '">跟著上層</span>';
	}

	/**
	 * v1.11.2：「全部選單」分頁「已移到主選單」的列，「僅限本人」跟其他列一樣顯示側欄實際生效的綁定（self::$self_only_map）：
	 * 主選單分頁那一列（鍵＝移上去之後的頂層連結）有設定就用它，沒有再看子選單列，都沒有才用子選單列存的值。
	 * 1.11.1 以前只顯示子選單列存的值：在主選單分頁勾了、這裡卻顯示沒勾，在這個分頁存檔就把主選單分頁的設定改回 0。
	 *
	 * @param string $top_key  移上去之後的頂層連結（YSMenuRouter::promoted_menu_url()）。
	 * @param string $sub_slug 子選單的代稱。
	 * @param int    $stored   子選單列存的值。
	 */
	private static function promoted_self_only_uid( string $top_key, string $sub_slug, int $stored ): int {
		$uid = self::$self_only_map[ YSMenuRouter::slug_key( $top_key ) ] ?? 0;
		if ( $uid > 0 ) {
			return $uid;
		}
		$uid = '' !== $sub_slug ? ( self::$self_only_map[ YSMenuRouter::slug_key( $sub_slug ) ] ?? 0 ) : 0;
		return $uid > 0 ? $uid : $stored;
	}

	/** v1.7.0：複製項、自訂連結的「誰看得到」面板說明（JS 的 LINK_ONLY_NOTE 相同）。 */
	private const LINK_ONLY_NOTE = '這一列只管側欄上的這個連結；直接開網址照那一頁原本的設定。';

	/**
	 * v1.7.0：「僅限本人」兩個分頁不一致的選單數：側欄實際生效的綁定（後面的列蓋前面）跟直接開網址看的綁定（第一列）不同。
	 *
	 * @param array<string,mixed> $config
	 * @param int|null            $kept   v1.14.0：回傳時是其中儲存時照原樣留著、不統一的（YSPermissionController::can_unify_self_only()）。
	 */
	private static function self_only_mismatch_count( array $config, ?int &$kept = null ): int {
		$slugs = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $row ) {
				if ( is_array( $row ) && empty( $row['separator'] ) && (int) ( $row['self_only_uid'] ?? 0 ) > 0 && is_string( $row['slug'] ?? null ) ) {
					$slugs[ YSMenuRouter::slug_key( $row['slug'] ) ] = true;
				}
			}
		}
		$n    = 0;
		$kept = 0;
		$asks = method_exists( YSPermissionController::class, 'can_unify_self_only' ); // 見 suggested_rows()；沒有就照以前，都說會統一。
		foreach ( array_keys( $slugs ) as $slug ) {
			$sidebar = YSMenuRouter::effective_self_only_uid( (string) $slug, $config );
			$url     = YSMenuRouter::url_self_only_uid( (string) $slug, $config );
			if ( $sidebar !== $url ) {
				++$n;
				$kept += ! $asks || YSPermissionController::can_unify_self_only( (string) $slug, $url, $sidebar ) ? 0 : 1;
			}
		}
		return $n;
	}

	/** v1.7.0：帳號 ID → 面板上顯示的名稱（同一個請求查一次）。 @var array<int,string> */
	private static array $user_labels = [];

	/**
	 * v1.7.0：「誰看得到」面板（取代角色面板）：不限／只有／除了 × 角色＋帳號，加上「也套用到管理員」「只藏選單」。
	 *
	 * 角色勾選框跟角色面板同一個寫法（.ys-ec-role-cb＋data-role），勾的是目前模式那一邊的角色。存檔時（JS readAccess()）
	 * 只在舊欄位表達不了時才送 access；「只有這些角色」照舊存 roles。這一列的 access 同時有「只有」與「除了」兩邊的名單時
	 * （匯入或手動寫入），面板標示 data-complex，沒動過就原樣送回。本外掛自己的頁面不用這個面板（access 對它不生效）。
	 *
	 * @param array<int, mixed>        $roles     這一列存的角色（舊欄位）。
	 * @param array<string,mixed>|null $access    這一列存的 access（YSMenuRouter::sanitize_access() 清過的）。
	 * @param bool                     $link_only  複製項、自訂連結：規則只管側欄上的這個連結（直接開網址照那一頁原本的設定），
	 *                                             不提供「只藏選單」，改放一行說明。
	 * @param bool                     $cascadable v1.12.0：頂層列（不是複製項、自訂連結、已移到主選單的連結）：多一個「底下的子選單也照這個設定」。
	 * @param bool                     $cascade    v1.12.0：這一列存的 access_cascade。
	 * @param array<string,string>|null $subset_params v1.12.0：帶參數的連結列的參數（YSMenuRouter::subset_rule_parts() 的 params；
	 *                                                 不能當子集規則的列給 null）：多一個「也擋帶這些參數的網址」。
	 * @param bool                      $url_match     v1.12.0：這一列存的 url_match 是 'subset'。
	 */
	private static function access_picker_html( array $roles, ?array $access, bool $link_only = false, bool $cascadable = false, bool $cascade = false, ?array $subset_params = null, bool $url_match = false ): string {
		$choices = self::role_choices();
		if ( null !== $access ) {
			$mode      = 'deny' === $access['others'] ? 'only' : 'except';
			$side      = 'only' === $mode ? $access['allow'] : $access['deny'];
			$other     = 'only' === $mode ? $access['deny'] : $access['allow'];
			$picked    = $side['roles'];
			$users     = $side['users'];
			$admins    = 'apply' === $access['super_admin'];
			$menu_only = ! $link_only && 'menu_only' === $access['scope'];
			$complex   = [] !== $other['roles'] || [] !== $other['users'];
			$also      = array_values( array_filter( $roles, static fn( $r ): bool => is_string( $r ) && '' !== $r ) ); // v1.14.0：同一列另外存著的角色。
		} else {
			$picked    = array_values( array_filter( $roles, static fn( $r ): bool => is_string( $r ) && '' !== $r ) );
			$mode      = [] !== $picked ? 'only' : 'any';
			$users     = [];
			$admins    = false;
			$menu_only = false;
			$complex   = false;
			$also      = [];
		}

		$labels = [];
		$boxes  = '';
		foreach ( $choices as $key => $label ) {
			$key = (string) $key;
			$on  = in_array( $key, $picked, true );
			if ( $on ) {
				$labels[] = $label;
			}
			$boxes .= '<label><input type="checkbox" class="ys-ec-role-cb" data-role="' . esc_attr( $key ) . '"' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		foreach ( $picked as $key ) {
			if ( isset( $choices[ $key ] ) ) {
				continue;
			}
			$labels[] = $key;
			$boxes   .= '<label class="ys-ec-roles__missing" title="站上已經沒有這個角色；取消勾選後儲存就會移除"><input type="checkbox" class="ys-ec-role-cb" data-role="' . esc_attr( $key ) . '"' . checked( true, true, false ) . '> ' . esc_html( $key . '（角色已不存在）' ) . '</label>';
		}
		$chips = '';
		foreach ( $users as $uid ) {
			$name     = self::user_label( (int) $uid );
			$labels[] = $name;
			$chips   .= '<span class="ys-ec-user-chip" data-uid="' . (int) $uid . '" data-name="' . esc_attr( $name ) . '">' . esc_html( $name )
				. '<button type="button" class="ys-ec-user-chip__x" aria-label="' . esc_attr( '移除 ' . $name ) . '">×</button></span>';
		}

		$n     = ++self::$access_seq;
		$modes = '';
		foreach ( [ 'any' => '不限', 'only' => '只有', 'except' => '除了' ] as $value => $text ) {
			$modes .= '<label><input type="radio" class="ys-ec-access-mode" name="ys-ec-access-mode-' . $n . '" value="' . $value . '"' . checked( $mode, $value, false ) . '> ' . esc_html( $text ) . '</label>';
		}
		$subset_ok = ! $link_only && null !== $subset_params && [] !== $subset_params;
		$subset_kv = [];
		foreach ( $subset_ok ? $subset_params : [] as $name => $value ) {
			$subset_kv[] = $name . '=' . $value;
		}

		return '<details class="ys-ec-roles ys-ec-access" data-mode="' . esc_attr( $mode ) . '"'
			. ( null !== $access ? ' data-access="' . esc_attr( (string) wp_json_encode( $access ) ) . '"' : '' )
			. ( [] !== $also ? ' data-roles="' . esc_attr( (string) wp_json_encode( $also ) ) . '"' : '' )
			. ( $complex ? ' data-complex="1"' : '' ) . '>'
			. '<summary class="ys-ec-roles__sum" title="誰看得到這個選單">' . esc_html( self::access_summary( $mode, $labels, $admins, $menu_only, $cascadable && $cascade, $subset_ok && $url_match ) ) . '</summary>'
			. '<div class="ys-ec-roles__panel">'
			. '<div class="ys-ec-access__modes" role="radiogroup" aria-label="誰看得到">' . $modes . '</div>'
			. '<div class="ys-ec-access__roles">' . $boxes . '</div>'
			. '<div class="ys-ec-access__users"><span class="ys-ec-access__chips">' . $chips . '</span>'
			. '<input type="search" class="ys-ec-access-user-search" placeholder="加帳號：輸入名稱或 email" autocomplete="off" aria-label="加帳號">'
			. '<ul class="ys-ec-access__results" hidden></ul></div>'
			. '<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-admins"' . checked( $admins, true, false ) . '> 也套用到管理員</label>'
			. ( $link_only
				? '<p class="ys-ec-access__note">' . esc_html( self::LINK_ONLY_NOTE ) . '</p>'
				: '<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-menu-only"' . checked( $menu_only, true, false ) . '> 只藏選單（網址照樣進得去）</label>' )
			// v1.12.0：子頁跟著上層擋。選「不限」時不能勾（存檔時 access 是 null，這個勾選也不存）。
			. ( $cascadable && ! $link_only
				? '<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-cascade"' . checked( $cascade, true, false ) . disabled( 'any' === $mode, true, false ) . '> 底下的子選單也照這個設定（包括之後才出現的子選單）</label>'
					. '<p class="ys-ec-access__note">' . esc_html( self::CASCADE_NOTE ) . '</p>'
				: '' )
			// v1.12.0：帶參數的連結列也擋直接開的網址（子集規則）。選「不限」或勾了「只藏選單」時不能勾（存檔時這個勾選也不存）。
			. ( $subset_ok
				? '<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-url-match"' . checked( $url_match, true, false ) . disabled( 'any' === $mode || $menu_only, true, false ) . '> '
					. esc_html( '也擋帶這些參數的網址（' . implode( '&', $subset_kv ) . '）' ) . '</label>'
					. '<p class="ys-ec-access__note">' . esc_html( self::URL_MATCH_NOTE ) . '</p>'
				: '' )
			. ( $complex ? '<p class="ys-ec-access__note">這一列同時有「只有」與「除了」兩種名單（匯入或手動寫入的規則）；沒改動就照原樣保留，改動後改成上面選的模式。</p>' : '' )
			. ( [] !== $also ? '<p class="ys-ec-access__note">' . esc_html( '這一列另外只給這些角色：' . implode( '、', array_map( static fn( string $r ): string => (string) ( $choices[ $r ] ?? $r ), $also ) ) . '，兩個都符合才看得到。沒改動就照原樣保留，改動後只照上面選的。' ) . '</p>' : '' )
			. '</div></details>';
	}

	/**
	 * v1.12.0：列上的移轉來的限制（access_also，其他外掛用 YSAdminMenuApi::merge_import() 併進來、或 YS CART 搬家帶過來的「也要過」
	 * 的規則）：「另有 N 條移轉來的限制」，底下每一條一行（摘要、旗標與來源）加那一條自己的「移除」鈕（data-also-id＝
	 * YSMenuRouter::access_also_id()）；沒有就是空字串。畫在「誰看得到」面板外面，「套用到底下的子選單」不會帶走或蓋掉。
	 * 存檔時伺服器照已存的保留（不看頁面送來的）；按了某一條的「移除」，JS 送 remove_access_also_ids，存檔後只拿掉那幾條。
	 * 沿用既有的說明文字與按鈕元件（.ys-ec-access__note、ysca-btn），.ys-ec-access-also-item 只給 JS 找那一行用，不加樣式。
	 *
	 * @param mixed $raw 這一列存的 access_also。
	 */
	private static function access_also_html( $raw, bool $removable = true ): string {
		$entries = YSMenuRouter::access_also_entries( $raw );
		if ( [] === $entries ) {
			return '';
		}
		$rows = '';
		foreach ( $entries as $entry ) {
			$id    = YSMenuRouter::access_also_id( $entry );
			$text  = self::access_text( $entry['access'] )
				. ( ! empty( $entry['cascade'] ) ? '・含子選單' : '' )
				. ( 'subset' === ( $entry['url_match'] ?? null ) ? '・也擋帶參數的網址' : '' )
				. ( '' !== $entry['source'] ? '（來源 ' . $entry['source'] . '）' : '' );
			$rows .= '<div class="ys-ec-access-also-item" data-also-id="' . esc_attr( $id ) . '">'
				. '<span class="ys-ec-access__note">' . esc_html( $text ) . '</span>'
				. ( $removable ? ' <button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost ys-ec-access-also-remove" data-also-id="' . esc_attr( $id ) . '" title="' . esc_attr( '只拿掉這一條移轉來的限制（按「儲存設定」後生效）' ) . '">移除</button>' : '' )
				. '</div>';
		}
		return '<div class="ys-ec-access-also" data-access-also="' . esc_attr( (string) wp_json_encode( $entries ) ) . '">'
			. '<span class="ys-ec-access__note">' . esc_html( '另有 ' . count( $entries ) . ' 條移轉來的限制（也要過）' ) . '</span>'
			. $rows
			. '</div>';
	}

	/**
	 * v1.12.0：一份 access（sanitize_access() 清過的）的一行摘要，跟面板收合時的摘要同一套寫法。
	 *
	 * @param array<string,mixed> $access
	 */
	private static function access_text( array $access ): string {
		$choices = self::role_choices();
		$mode    = 'deny' === $access['others'] ? 'only' : 'except';
		$side    = 'only' === $mode ? $access['allow'] : $access['deny'];
		$labels  = [];
		foreach ( $side['roles'] as $role ) {
			$labels[] = (string) ( $choices[ $role ] ?? $role );
		}
		foreach ( $side['users'] as $uid ) {
			$labels[] = self::user_label( (int) $uid );
		}
		return self::access_summary( $mode, $labels, 'apply' === $access['super_admin'], 'menu_only' === $access['scope'] );
	}

	/** v1.12.0：「底下的子選單也照這個設定」的說明（套用到底下的子選單時，JS applyToChildren() 連同這一段拿掉）。 */
	private const CASCADE_NOTE = '子選單沒有自己的「誰看得到」時，跟著這一列判斷（側欄與直接開網址）；子選單自己設了就照自己的。';

	/** v1.12.0：「也擋帶這些參數的網址」的說明（套用到底下的子選單時，上層的這一段不帶過去，子選單自己的照留：JS applyToChildren()）。 */
	private const URL_MATCH_NOTE = '直接開這一頁、而且帶著這些參數時也照這一列擋；這不是硬邊界，外掛用別的方式讀參數時可能對不上，要確實擋住請擋整頁。';

	/**
	 * v1.7.0：「誰看得到」面板收合時的摘要（JS 的 accessSummary() 同一套規則）。
	 *
	 * @param array<int, string> $labels 勾選的角色名稱與帳號名稱。
	 */
	private static function access_summary( string $mode, array $labels, bool $admins, bool $menu_only, bool $cascade = false, bool $url_match = false ): string {
		if ( 'any' === $mode ) {
			return '不限';
		}
		if ( [] === $labels ) {
			$text = 'only' === $mode ? ( $admins ? '沒有人' : '只有管理員' ) : '不限';
		} else {
			$list = count( $labels ) <= 2 ? implode( '、', $labels ) : $labels[0] . ' 等 ' . count( $labels ) . ' 項';
			$text = ( 'only' === $mode ? '只有 ' : '除了 ' ) . $list;
		}
		if ( $admins && ! ( 'only' === $mode && [] === $labels ) ) {
			$text .= '（含管理員）';
		}
		if ( $menu_only ) {
			$text .= '・只藏選單';
		}
		if ( $cascade ) {
			$text .= '・含子選單';
		}
		if ( $url_match && ! $menu_only ) {
			$text .= '・也擋帶參數的網址';
		}
		return $text;
	}

	/** v1.7.0：帳號在面板上的名稱：顯示名稱（登入名稱）；站上沒有這個帳號時標示出來。 */
	private static function user_label( int $uid ): string {
		if ( ! isset( self::$user_labels[ $uid ] ) ) {
			$user                      = $uid > 0 ? get_userdata( $uid ) : false;
			self::$user_labels[ $uid ] = $user
				? ( (string) $user->display_name !== (string) $user->user_login ? $user->display_name . '（' . $user->user_login . '）' : (string) $user->user_login )
				: '#' . $uid . '（帳號不存在）';
		}
		return self::$user_labels[ $uid ];
	}

	/**
	 * v1.7.0：角色面板收合時顯示的摘要（JS 的 roleSummary() 同一套規則）。
	 *
	 * @param array<int, string> $labels 已勾選角色的顯示名稱。
	 */
	private static function role_summary( array $labels ): string {
		if ( [] === $labels ) {
			return '不限角色';
		}
		if ( count( $labels ) <= 2 ) {
			return implode( '、', $labels );
		}
		return $labels[0] . ' 等 ' . count( $labels ) . ' 個角色';
	}

	/**
	 * v1.7.0：站上全部角色 → 顯示名稱（翻譯過的，例如「管理員」「商店管理員」）。設定頁與 JS 共用。
	 *
	 * @return array<string, string>
	 */
	public static function role_choices(): array {
		if ( null !== self::$role_choices_cache ) {
			return self::$role_choices_cache;
		}
		$out = [];
		foreach ( self::all_role_keys_with_label() as $key => $name ) {
			$out[ $key ] = function_exists( 'translate_user_role' ) ? (string) translate_user_role( $name ) : $name;
		}
		return self::$role_choices_cache = $out;
	}

	/** v1.7.0：role_choices() 的結果（每一列都會用到，同一個請求只算一次）。 @var array<string,string>|null */
	private static ?array $role_choices_cache = null;

	/**
	 * 取得全部 WP role keys（含 display label）
	 *
	 * @return array<string, string>
	 */
	public static function all_role_keys_with_label(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return [
				'administrator' => '管理員',
				'editor'        => '編輯',
				'author'        => '作者',
				'contributor'   => '投稿者',
				'subscriber'    => '訂閱者',
				'shop_manager'  => '商店管理員',
			];
		}
		$wp_roles = wp_roles();
		$out      = [];
		foreach ( $wp_roles->roles as $key => $info ) {
			$out[ sanitize_key( $key ) ] = (string) ( $info['name'] ?? $key );
		}
		return $out;
	}
}
