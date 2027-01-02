<?php
/**
 * 權限設置 REST Controller（v2.38.2）
 *
 * 取代 v2.37.1 的 admin-post 寫法，全面改成 REST：
 *
 *   GET  /admin/permissions/menu-config       — 取得目前 menu_config（含三個 tab slice）
 *   POST /admin/permissions/menu-config       — 儲存指定 tab 的 slice
 *   GET  /admin/permissions/menu-enumeration  — 動態列出所有 wp-admin sidebar top-level
 *                                                  + YS CART top-level + sub-pages
 *
 * 設計重點：
 *   - 為了讓 enumeration 能拿到完整 $menu / $submenu，
 *     當全域 $menu 為空時（典型 REST request 不會載入 admin context），
 *     主動 require wp-admin/includes/admin.php（v1.11.1 起；以前只載 plugin.php）+ 觸發 admin_menu hook。
 *   - 列舉 enumeration 時 include 所有 plugin 註冊的 top-level（含 YS CART 自家 +
 *     第三方如「內容權限」/ 「YS POS」），跳過 wp-menu-separator slug。
 *
 * Auth（v2.52.22 起統一走 YSRestAuth::permission_admin）：
 *   - capability：manage_options（floor，不可降低）
 *   - nonce：X-WP-Nonce / x_wp_nonce / _wpnonce verify against 'wp_rest'
 *   - request body size cap：一般 64KB / multipart 16MB
 *
 * @package YangSheep\AdminMenu\Rest
 * @since   2.38.2
 */

namespace YangSheep\AdminMenu\Rest;

defined( 'ABSPATH' ) || exit;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Menu\YSMenuConfigBridge;
use YangSheep\AdminMenu\Menu\YSMenuMovesMigrator;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSettingsInUse;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;
use YangSheep\AdminMenu\Menu\YSSuggestedOrderChoice;

class YSPermissionController {

	/** REST namespace（本外掛專屬） */
	private const NAMESPACE_NAME = 'ys-admin-menu/v1';

	/** v1.3.0：「複製到主選單」最多幾個（防止異常 payload 塞爆設定）。 */
	private const MAX_TOP_COPIES = 100;

	/**
	 * v1.7.0：sanitize_native_items() 認得的欄位（keep_unknown_fields() 用；其他欄位存檔時照已存的值保留）。
	 * v1.12.0：access_also（merge_import() 併進來的規則）不在這裡：設定頁存檔時以伺服器已存的為準（照已存的值保留），
	 * 只有按了「移除」（逐條的 remove_access_also_ids，或整頁的 remove_access_also）才拿掉（settle_access_also()）。
	 */
	private const NATIVE_FIELDS = [ 'slug', 'title_override', 'order', 'color', 'roles', 'hide', 'self_only_uid', 'icon', 'after', 'access', 'target', 'access_cascade', 'url_match' ];

	/** v1.7.0：sanitize_ys_cart_items() 認得的欄位。 */
	private const YS_CART_FIELDS = [ 'slug', 'order', 'roles', 'level', 'parent_slug', 'hide', 'self_only_uid', 'promote_to_top', 'title_override', 'access', 'target', 'display_parent', 'access_cascade', 'url_match' ];

	/** v1.7.0：設定格式版本。1.7.0 起用設定頁存檔或匯入時寫進設定（1.6.0 以前沒有這個鍵＝第 1 版）。 */
	public const SCHEMA_VERSION = 2;

	/** v1.7.0：第一次用 1.7.0 存檔前，原本（第 1 版）設定的備份。只寫一次、不自動載入；解除安裝時一併清除。 */
	public const V1_BACKUP_OPTION = 'ys_admin_menu_config_v1_backup';

	/** v1.7.0：以某位使用者試算一次最多幾列。 */
	private const MAX_PREVIEW_ROWS = 600;

	/** v1.11.1：列舉時其他外掛在 admin_menu 丟出例外或錯誤的錯誤代碼（回 500）。 */
	public const ENUMERATION_FAILED = 'ys_admin_menu_enumeration_failed';

	/** v1.11.1：列舉時其他外掛在 admin_menu 直接結束請求（exit／die）的錯誤代碼（請求結束時補送 500）。 */
	public const ENUMERATION_INTERRUPTED = 'ys_admin_menu_enumeration_interrupted';

	/** v1.11.1：列舉觸發 admin_menu 的期間是 true；請求在這段期間結束時，關機檢查靠它補送錯誤回應。 */
	private static bool $firing_admin_menu = false;

	/** v1.11.1：開始觸發 admin_menu 時，各層輸出緩衝已有的位元組數（關機檢查用來分辨 callback 自己有沒有輸出東西）。 */
	private static int $buffered_before = 0;

	/** v1.11.1：關機檢查一個請求只註冊一次。 */
	private static bool $shutdown_registered = false;

	/** v1.11.1：觸發 admin_menu 時先取好的 blog_charset（請求結束時送 JSON 用）。 */
	private static string $charset = '';

	/** v1.12.0：這個請求裡，列舉有沒有把 _admin_menu、admin_menu 跑完（沒出錯）；enumerate_menus() 用來判斷快照是不是這次記的。 */
	private static bool $fired_admin_menu = false;

	/** v1.12.0：觸發 admin_menu 的是列舉 REST（錯誤說明寫「列出選單」）。 */
	private const FIRING_FOR_ENUMERATION = 'enumeration';

	/** v1.12.0：觸發 admin_menu 的是「以某位使用者試算」（有串聯列時；錯誤說明寫「以某位使用者試算」）。 */
	private const FIRING_FOR_PREVIEW = 'preview';

	/** v1.12.0：這一次觸發 admin_menu 是為了哪一個 REST（請求在觸發期間結束時，關機檢查照它寫說明）。 */
	private static string $firing_for = self::FIRING_FOR_ENUMERATION;

	/**
	 * 註冊路由（由 YSRouteRegistrar 在 rest_api_init 呼叫）
	 */
	public static function register_routes(): void {
		// GET：拿目前已存的 config（給 JS 預先 hydrate 表單）
		register_rest_route( self::NAMESPACE_NAME, '/admin/permissions/menu-config', [
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_menu_config' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'save_menu_config' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
			],
		] );

		// GET：動態列舉所有 wp-admin top-level + YS CART endpoints
		register_rest_route( self::NAMESPACE_NAME, '/admin/permissions/menu-enumeration', [
			'methods'             => 'GET',
			'callback'            => [ self::class, 'enumerate_menus' ],
			'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
		] );

		// v1.2.0：匯出（GET）／匯入（POST）全部設定（選單+權限、樣式、白牌）
		register_rest_route( self::NAMESPACE_NAME, '/admin/permissions/export', [
			'methods'             => 'GET',
			'callback'            => [ self::class, 'export_settings' ],
			'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
		] );
		register_rest_route( self::NAMESPACE_NAME, '/admin/permissions/import', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'import_settings' ],
			'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
		] );

		// v1.7.0：以某位使用者試算（只讀：照目前已存的設定算出每一列側欄看不看得到、網址進不進得去，不切換身分）。
		register_rest_route( self::NAMESPACE_NAME, '/admin/permissions/preview', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'preview_for_user' ],
			'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
		] );
	}

	/**
	 * v1.2.0：匯出的 option key 清單（選單設定除外，選單走 YSMenuRouter::OPTION_KEY）。
	 *
	 * @return array<int, string>
	 */
	private static function exportable_whitelabel_option_keys(): array {
		return [
			\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin::OPTION_LOGO_URL,
			\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin::OPTION_FOOTER_TEXT,
			\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin::OPTION_HIDE_FOOTER,
			\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin::OPTION_HIDE_WP_LOGO,
			\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin::OPTION_ADMIN_BG_COLOR,
			\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin::OPTION_PURGE_ON_UNINSTALL,
		];
	}

	/**
	 * GET /admin/permissions/export
	 *
	 * 打包全部設定為可下載 bundle：選單+權限（menu）、原生選單樣式（theme）、白牌（whitelabel）。
	 */
	public static function export_settings(): \WP_REST_Response {
		$whitelabel = [];
		foreach ( self::exportable_whitelabel_option_keys() as $key ) {
			$value = get_option( $key, null );
			if ( null !== $value ) {
				$whitelabel[ $key ] = $value;
			}
		}

		$bundle = [
			'_type'       => 'ys-admin-menu-export',
			'version'     => defined( 'YS_ADMIN_MENU_VERSION' ) ? YS_ADMIN_MENU_VERSION : '',
			'site'        => get_site_url(),
			'exported_at' => gmdate( 'c' ),
			'menu'        => (array) get_option( YSMenuRouter::OPTION_KEY, [] ),
			'suggested_order' => YSSuggestedOrderChoice::choice(), // v1.14.0：要不要用建議排序（auto＝沒選過）。
			// 匯出實際生效的樣式（已存的值疊上預設值）。從沒存過樣式的站若只匯出空陣列，
			// 匯入端會把它存成「停用」，外觀就和來源站不一樣了。
			'theme'       => \YangSheep\AdminMenu\Theme\YSAdminThemeRenderer::effective_config(),
			'whitelabel'  => $whitelabel,
		];

		return new \WP_REST_Response( $bundle, 200 );
	}

	/**
	 * POST /admin/permissions/import
	 *
	 * 以匯出 bundle 覆蓋目前設定。每部分都重新 sanitize：
	 *   - menu：走 save_menu_config 相同的 per-slice sanitize + YSMenuConfigBridge。
	 *   - theme：白名單鍵；顏色 sanitize_hex_color、數值 clamp、其餘忽略（renderer 另會於輸出再 sanitize）。
	 *   - whitelabel：逐鍵 sanitize（URL / kses / bool）。
	 */
	public static function import_settings( \WP_REST_Request $request ): \WP_REST_Response {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) || ( ( $payload['_type'] ?? '' ) !== 'ys-admin-menu-export' ) ) {
			return new \WP_REST_Response( [ 'success' => false, 'error' => '檔案不是有效的設定匯出檔' ], 400 );
		}

		// 1. menu（選單+權限）
		$warnings = [];
		$done     = []; // v1.13.0：已經寫進去的部分，寫到一半失敗時照實說。
		if ( isset( $payload['menu'] ) && is_array( $payload['menu'] ) ) {
			$menu     = $payload['menu'];
			$existing = [];
			$existing['wp_native']['items'] = self::sanitize_native_items( (array) ( $menu['wp_native']['items'] ?? [] ) );
			$existing['ys_cart']['items']   = self::sanitize_ys_cart_items( (array) ( $menu['ys_cart']['items'] ?? [] ) );
			if ( isset( $menu['ys_cart']['hide_for_user_ids'] ) ) {
				$existing['ys_cart']['hide_for_user_ids'] = self::sanitize_user_id_list( $menu['ys_cart']['hide_for_user_ids'] );
			}
			$existing['user_overrides']['items'] = self::sanitize_user_override_items( (array) ( $menu['user_overrides']['items'] ?? [] ) );
			// v1.3.0：子選單「複製到主選單」。舊版匯出檔沒有這一段＝沒有複製項（匯入是整份覆蓋）。
			$copies = self::sanitize_top_copies( (array) ( $menu['top_copies']['items'] ?? [] ) );
			if ( ! empty( $copies ) ) {
				$existing['top_copies']['items'] = $copies;
			}
			// v1.7.0：自訂連結、主選單分頁的預設行為。舊版匯出檔沒有＝沒有。
			$custom = self::sanitize_custom_items( (array) ( $menu['custom_items']['items'] ?? [] ) );
			if ( ! empty( $custom ) ) {
				$existing['custom_items']['items'] = $custom;
			}
			$defaults = self::sanitize_defaults( $menu['defaults'] ?? null );
			if ( ! empty( $defaults ) ) {
				$existing['defaults'] = $defaults;
			}

			// 維持 v2.37.1 legacy fallback（與 save_menu_config 一致）
			$legacy_map = [];
			foreach ( $existing['user_overrides']['items'] as $row ) {
				$uid = (int) ( $row['user_id'] ?? 0 );
				if ( $uid > 0 && ! empty( $row['visible_slugs'] ) ) {
					$legacy_map[ (string) $uid ] = [ 'visible_slugs' => $row['visible_slugs'] ];
				}
			}
			$existing['wp_native']['user_overrides'] = $legacy_map;

			// v1.14.0：順序是從哪一套建議排序存下來的，跟著順序一起過去。
			$from = YSSuggestedOrder::fixed_set( [ 'wp_native' => [ 'items' => $existing['wp_native']['items'] ] + (array) ( $menu['wp_native'] ?? [] ) ] );
			if ( '' !== $from ) {
				$existing['wp_native'][ YSSuggestedOrder::FROM ] = $from;
			}

			// v1.7.0：設定裡指到這個站上沒有的帳號（僅限本人、指定帳號、使用者覆寫）：照樣匯入，回傳提示讓管理員檢查。
			$warnings = self::unknown_user_warnings( $existing );
			if ( ! YSMenuConfigBridge::save_authoritative( self::stamp_schema( YSMenuRouter::strip_invalid_url_match( YSMenuRouter::strip_invalid_cascade( $existing ) ) ) ) ) {
				return self::import_failed( $done, '選單與權限' );
			}
			// v1.14.0：匯入之前就打開的設定頁還是舊的順序、名稱與權限，不讓它存回來（存檔時回 409，請重新整理）。
			YSMenuMovesMigrator::bump_import_seq();
			$done[] = '選單與權限';
		}

		// v1.14.0：要不要用建議排序。舊版的匯出檔沒有這一項，照這個站原本的。
		if ( in_array( $payload['suggested_order'] ?? null, [ 'auto', 'on', 'off' ], true ) ) {
			if ( ! YSSuggestedOrderChoice::choose( $payload['suggested_order'] ) ) {
				return self::import_failed( $done, '左側選單的排序' );
			}
			$done[] = '左側選單的排序';
		}

		// 2. theme（原生選單樣式）
		if ( isset( $payload['theme'] ) && is_array( $payload['theme'] ) ) {
			if ( ! self::store_option( \YangSheep\AdminMenu\Theme\YSAdminThemeRenderer::OPTION_KEY, self::sanitize_theme_config( $payload['theme'] ) )
				|| ! \YangSheep\AdminMenu\Theme\YSThemeConfigBridge::is_applied() ) {
				return self::import_failed( $done, '原生選單樣式' );
			}
			$done[] = '原生選單樣式';
		}

		// 3. whitelabel（白牌）
		if ( isset( $payload['whitelabel'] ) && is_array( $payload['whitelabel'] ) ) {
			if ( ! self::import_whitelabel_options( $payload['whitelabel'] ) ) {
				return self::import_failed( $done, '白牌設定' );
			}
		}

		$out = [ 'success' => true, 'imported_at' => time() ];
		if ( ! empty( $warnings ) ) {
			$out['warnings'] = $warnings;
		}
		return new \WP_REST_Response( $out, 200 );
	}

	/**
	 * v1.13.0：匯入時資料庫寫不進去。已經換掉一部分時請畫面重新載入（reload），不然接著按「儲存設定」會用舊的表格蓋回去。
	 *
	 * @param array<int,string> $done 已經寫進去的部分。
	 * @param string            $part 沒寫成的部分。
	 */
	private static function import_failed( array $done, string $part ): \WP_REST_Response {
		$error = [] === $done
			? '資料庫寫不進去，設定沒有改變。請再匯入一次；一直這樣時請主機商檢查資料庫。'
			: implode( '、', $done ) . '已匯入，' . $part . '沒有存進資料庫。請再匯入一次；一直這樣時請主機商檢查資料庫。';
		return new \WP_REST_Response( [ 'success' => false, 'error' => $error, 'reload' => [] !== $done ], 500 );
	}

	/**
	 * v1.13.0：寫入一個 option 並確認寫成（update_option() 回 false 可能只是值沒變）。
	 *
	 * @param array<string,mixed>|string $value
	 */
	private static function store_option( string $name, $value ): bool {
		update_option( $name, $value, true );
		return get_option( $name ) === $value;
	}

	/**
	 * v1.7.0：設定裡指到的帳號 ID（僅限本人、逐項目權限的指定帳號、使用者覆寫），這個站上沒有的列成提示。
	 * 匯入別的站的設定時，帳號 ID 通常對不上：規則照樣存，但不會套到預期的人。
	 *
	 * @param array<string,mixed> $config
	 * @return array<int,string>
	 */
	private static function unknown_user_warnings( array $config ): array {
		$ids = [];
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( (int) ( $row['self_only_uid'] ?? 0 ) > 0 ) {
					$ids[ (int) $row['self_only_uid'] ] = true;
				}
				// v1.12.0：移轉來的限制（access_also）每一條指定的帳號也算。
				$accesses = [ YSMenuRouter::sanitize_access( $row['access'] ?? null ) ];
				foreach ( YSMenuRouter::access_also_entries( $row['access_also'] ?? null ) as $entry ) {
					$accesses[] = $entry['access'];
				}
				foreach ( array_filter( $accesses ) as $access ) {
					foreach ( array_merge( $access['allow']['users'], $access['deny']['users'] ) as $uid ) {
						$ids[ (int) $uid ] = true;
					}
				}
			}
		}
		foreach ( (array) ( $config['user_overrides']['items'] ?? [] ) as $uo ) {
			if ( is_array( $uo ) && (int) ( $uo['user_id'] ?? 0 ) > 0 ) {
				$ids[ (int) $uo['user_id'] ] = true;
			}
		}
		$missing = [];
		foreach ( array_keys( $ids ) as $uid ) {
			if ( ! get_userdata( $uid ) ) {
				$missing[] = $uid;
			}
		}
		if ( [] === $missing ) {
			return [];
		}
		sort( $missing );
		return [ '設定裡有 ' . count( $missing ) . ' 個帳號在這個站上找不到（ID：' . implode( '、', array_slice( $missing, 0, 20 ) ) . ( count( $missing ) > 20 ? '…' : '' ) . '）。相關的「僅限本人」、指定帳號與使用者覆寫已照樣匯入，但不會套到任何人；請到各分頁檢查。' ];
	}

	/**
	 * v1.7.0：用設定頁存檔或匯入時，設定標上格式版本（schema_version＝2）與寫入的外掛版本（_meta）。
	 * 第一次寫第 2 版之前，把原本的第 1 版設定原樣備份到 V1_BACKUP_OPTION（只寫一次、不自動載入），降版或出問題時可以還原。
	 * 只用舊功能的站，第 2 版跟第 1 版的差別只有這兩個鍵：1.6.0 以前的版本讀得懂、照舊運作。
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>
	 */
	public static function stamp_schema( array $config ): array {
		$current = YSSettingsInUse::stored_config();
		if ( [] !== $current && ! isset( $current['schema_version'] ) && false === get_option( self::V1_BACKUP_OPTION, false ) ) {
			// 存原本的選項值（舊站可能存成 JSON 字串），不是解開後的陣列。
			update_option( self::V1_BACKUP_OPTION, get_option( YSMenuRouter::OPTION_KEY ), false );
		}
		$config['schema_version'] = self::SCHEMA_VERSION;
		$config['_meta']          = [
			'saved_by' => 'ys-admin-menu',
			'version'  => defined( 'YS_ADMIN_MENU_VERSION' ) ? (string) YS_ADMIN_MENU_VERSION : '',
		];
		return $config;
	}

	/**
	 * v1.7.0：主選單分頁的「預設行為」（defaults）。沒選任何一項回空陣列（不存這個鍵，舊設定的形狀不變）。
	 *   - new_items_visibility：managers_only＝新出現的頂層選單只給能使用本外掛的帳號看（只管側欄）。
	 *   - rename_page_titles：改名時頁面標題也跟著改。
	 *
	 * @param mixed $raw
	 * @return array<string,mixed>
	 */
	public static function sanitize_defaults( $raw ): array {
		$raw = is_array( $raw ) ? $raw : [];
		$out = [];
		if ( 'managers_only' === ( $raw['new_items_visibility'] ?? null ) ) {
			$out['new_items_visibility'] = 'managers_only';
		}
		if ( ! empty( $raw['rename_page_titles'] ) ) {
			$out['rename_page_titles'] = true;
		}
		return $out;
	}

	/**
	 * v1.7.0：自訂連結清單（custom_items.items[] = { url, title }）。網址照 YSMenuRouter::sanitize_custom_url() 清理，
	 * 名稱必填（最多 100 字），同一個網址只留第一筆，最多 YSMenuRouter::MAX_CUSTOM_ITEMS 筆。
	 *
	 * @param array<int, mixed> $raw
	 * @return array<int, array{url:string,title:string}>
	 */
	public static function sanitize_custom_items( array $raw ): array {
		$out  = [];
		$seen = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$url   = YSMenuRouter::sanitize_custom_url( is_scalar( $row['url'] ?? null ) ? (string) $row['url'] : '' );
			$title = is_scalar( $row['title'] ?? null ) ? trim( wp_strip_all_tags( (string) $row['title'] ) ) : '';
			if ( '' === $url || '' === $title ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( $url );
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = [
				'url'   => $url,
				'title' => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 100 ) : substr( $title, 0, 300 ),
			];
			if ( count( $out ) >= YSMenuRouter::MAX_CUSTOM_ITEMS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * v1.7.0：自訂連結——同 merge_unrendered_items() 的做法，頁面上沒列出的（例如設了僅限本人給別的帳號）原樣保留。
	 *
	 * @param array<int, array{url:string,title:string}> $submitted
	 * @param array<int, array{url:string,title:string}> $stored
	 * @param mixed                                      $rendered 頁面載入時列出的網址；沒帶就整份取代。
	 * @return array<int, array{url:string,title:string}>
	 */
	private static function merge_unrendered_custom( array $submitted, array $stored, $rendered ): array {
		if ( ! is_array( $rendered ) ) {
			return $submitted;
		}
		$known = [];
		foreach ( $rendered as $url ) {
			if ( is_string( $url ) && '' !== $url ) {
				$known[ YSMenuRouter::slug_key( $url ) ] = true;
			}
		}
		foreach ( $submitted as $row ) {
			$known[ YSMenuRouter::slug_key( $row['url'] ) ] = true;
		}
		foreach ( $stored as $row ) {
			if ( ! isset( $known[ YSMenuRouter::slug_key( $row['url'] ) ] ) ) {
				$submitted[] = $row;
			}
		}
		return self::sanitize_custom_items( $submitted );
	}

	/**
	 * v1.7.0：「僅限本人」兩個分頁一致。這次送出的選單，在兩個分頁的每一列都改成同一個帳號：
	 * 側欄看任何一列的設定（後面的列蓋前面）、直接網址看第一列（1.4.0 起），兩個分頁設得不一樣時會出現側欄看不到、網址卻進得去的情形。
	 * 複製項自己的列不動（它只管複製項）。
	 *
	 * v1.11.2：只有「這次真的改了」的值才算數，沒改的不會拿來蓋掉另一個分頁的設定。1.11.1 以前每個送出的分頁依序把送出的值
	 * 寫到兩個分頁：最後送的分頁贏，而且一個分頁沒動過的舊值 0 會把另一個分頁設好的限制悄悄解除。
	 *   - 改了沒有：設定頁（$synced 的 basis＝effective）跟畫面上顯示的值比：頁面送來的「載入或上次存檔成功時顯示的值」
	 *     （self_only_shown()）；頁面沒送的列（這一頁新加的）用存檔前側欄實際生效的值（YSMenuRouter::sidebar_self_only_map()，
	 *     設定頁兩個分頁都顯示它）。所以這一頁載入之後別的瀏覽器分頁或別的管理員改的設定，這一頁沒動就不會被蓋回去。
	 *     其他呼叫（REST 直接送、舊頁面）跟同一個分頁已存的值比。
	 *   - 改了：兩個分頁都改成新的值（勾掉＝兩邊都解除）。同一個選單有好幾個改動時，有設定的勝過沒設定的，都有設定時後面的列勝。
	 *   - 沒改：兩個分頁統一成存檔前側欄實際生效的值（有設定的勝過沒設定的；兩邊帳號不同時是後面的列，跟側欄一樣）。
	 *     v1.14.0：設定頁沒改、統一會讓綁定的帳號多看到東西的（can_unify_self_only()），側欄與網址照存檔前的，各看各的。
	 *
	 * @param array<string,mixed>                                                                         $config 已合併這次送出內容的設定。
	 * @param array<int, array{tab:string, rows:array<int,mixed>, basis:string, shown?:array<string,int>}> $synced 這次送出的分頁與列（已清理）。
	 * @param array<string,mixed>                                              $before 存檔前的設定。
	 * @return array<string,mixed>
	 */
	private static function sync_self_only( array $config, array $synced, array $before ): array {
		$copy = [];
		foreach ( (array) ( $config['top_copies']['items'] ?? [] ) as $c ) {
			if ( is_array( $c ) ) {
				$key = YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( (string) ( $c['slug'] ?? '' ), (string) ( $c['parent_slug'] ?? '' ) ) );
				if ( '' !== $key ) {
					$copy[ $key ] = true;
				}
			}
		}
		$effective = YSMenuRouter::sidebar_self_only_map( $before );
		$sent      = [];
		$changed   = [];
		$from_page = [];
		foreach ( $synced as $part ) {
			$now = self::self_only_by_key( $part['rows'], $copy );
			$was = 'effective' === $part['basis']
				? (array) ( $part['shown'] ?? [] ) + $effective
				: self::self_only_by_key( (array) ( $before[ $part['tab'] ]['items'] ?? [] ), $copy );
			foreach ( $now as $key => $uid ) {
				$sent[ $key ]      = true;
				$from_page[ $key ] = ( $from_page[ $key ] ?? true ) && 'effective' === $part['basis'];
				if ( $uid !== ( $was[ $key ] ?? 0 ) && ( $uid > 0 || ! isset( $changed[ $key ] ) ) ) {
					$changed[ $key ] = $uid;
				}
			}
		}
		$want  = [];
		$first = [];
		foreach ( array_keys( $sent ) as $key ) {
			$want[ $key ] = $changed[ $key ] ?? ( $effective[ $key ] ?? 0 );
			$url          = YSMenuRouter::url_self_only_uid( (string) $key, $before );
			if ( ! isset( $changed[ $key ] ) && $from_page[ $key ] && $url !== $want[ $key ] && ! self::can_unify_self_only( (string) $key, $url, $want[ $key ] ) ) {
				$first[ $key ] = $url; // 網址看第一列，側欄看最後一個有綁的。
			}
		}
		if ( [] === $want ) {
			return $config;
		}
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $i => $row ) {
				if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) ) {
					continue;
				}
				$key = YSMenuRouter::slug_key( $row['slug'] );
				if ( ! isset( $want[ $key ] ) || ( 'wp_native' === $tab && isset( $copy[ $key ] ) ) ) {
					continue;
				}
				$uid = $first[ $key ] ?? $want[ $key ];
				unset( $first[ $key ] );
				if ( (int) ( $row['self_only_uid'] ?? 0 ) !== $uid ) {
					$config[ $tab ]['items'][ $i ]['self_only_uid'] = $uid;
				}
			}
		}
		return $config;
	}

	/**
	 * v1.14.0：「僅限本人」側欄與直接開網址看的帳號不同時，這一頁沒改就存檔，能不能統一成側欄那一個。
	 *
	 * 網址綁給另一個帳號的不行：側欄那個帳號會變成打得開。網址沒綁的可以（其他帳號變成打不開，設定頁有寫），除非側欄那個帳號現在被
	 * 其他規則擋著：綁給他之後就不看那些規則了。
	 *
	 * @param string $slug    選單。
	 * @param int    $url     直接開網址看的帳號（0＝沒綁）。
	 * @param int    $sidebar 側欄看的帳號。
	 */
	public static function can_unify_self_only( string $slug, int $url, int $sidebar ): bool {
		return 0 === $url && $sidebar > 0 && YSMenuRouter::current_user_can_access_admin_slug( $slug, $sidebar );
	}

	/**
	 * v1.11.2：一組列裡每個選單的「僅限本人」帳號（鍵＝YSMenuRouter::slug_key()）。同一個選單有好幾列時，
	 * 有設定的勝過沒設定的，都有設定時後面的列勝（跟側欄一樣）。分組列、複製項自己的列不算。
	 *
	 * @param array<int,mixed>   $rows
	 * @param array<string,bool> $copy 複製項的鍵。
	 * @return array<string,int>
	 */
	private static function self_only_by_key( array $rows, array $copy ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) || '' === $row['slug'] ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( $row['slug'] );
			$uid = (int) ( $row['self_only_uid'] ?? 0 );
			if ( '' !== $key && ! isset( $copy[ $key ] ) && ( $uid > 0 || ! isset( $out[ $key ] ) ) ) {
				$out[ $key ] = $uid;
			}
		}
		return $out;
	}

	/**
	 * v1.11.2：設定頁送的「僅限本人」是畫面上顯示的值（側欄實際生效的值）時，那個分頁帶 self_only_basis＝effective。
	 *
	 * @param array<string,mixed> $slice 一個分頁送來的內容。
	 */
	private static function self_only_basis( array $slice ): string {
		return 'effective' === ( $slice['self_only_basis'] ?? null ) ? 'effective' : 'stored';
	}

	/**
	 * v1.11.2：設定頁送來的「僅限本人」顯示值：這一頁載入（或上次存檔成功）時每一列顯示的帳號，0＝沒勾。
	 * 鍵照列的代稱同樣清理（sanitize_text_field()＋YSMenuRouter::slug_key()）。沒帶 self_only_basis＝effective 時不用。
	 *
	 * @param array<string,mixed> $slice 一個分頁送來的內容。
	 * @return array<string,int>
	 */
	private static function self_only_shown( array $slice ): array {
		if ( 'effective' !== self::self_only_basis( $slice ) || ! is_array( $slice['self_only_shown'] ?? null ) ) {
			return [];
		}
		$out = [];
		foreach ( $slice['self_only_shown'] as $slug => $uid ) {
			if ( count( $out ) >= self::MAX_ROWS * 2 ) {
				break;
			}
			if ( ! is_numeric( $uid ) ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( sanitize_text_field( (string) $slug ) );
			if ( '' !== $key ) {
				$out[ $key ] = max( 0, (int) $uid );
			}
		}
		return $out;
	}

	/**
	 * v1.11.2：主選單分頁存檔時，複製／已移到主選單的列如果順序沒改（跟已存的一樣），保留它在「全部選單」分頁拖好的位置（after）。
	 *
	 * 主選單分頁不送 after（它只有順序欄），1.11.1 以前存一次就把 after 拿掉，全部選單分頁拖好的位置被悄悄改回順序。
	 * 順序數字改了＝在主選單分頁重新排過，以順序為準，照舊不帶 after。已存的列沒有順序時無從判斷，也保留 after。
	 * 同一個鍵存了好幾列時照最後一列（設定頁顯示的是最後一列）。
	 * v1.12.6：設定頁對這種列顯示它在左側選單上的位置，沒動過的送回存下的順序值，拖過、改過數字的另外標 moved：
	 * 重編之後的數字剛好跟存下的一樣時，也照新的位置。
	 *
	 * @param array<int, array<string,mixed>> $submitted 主選單分頁送出的列（已清理）。
	 * @param array<int, mixed>               $stored    已存的 wp_native 列。
	 * @param array<int|string, mixed>        $raw       v1.12.6：主選單分頁送出的原始列（看 moved）。
	 * @return array<int, array<string,mixed>>
	 */
	private static function keep_unmoved_anchors( array $submitted, array $stored, array $raw ): array {
		$anchor = [];
		foreach ( $stored as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) && '' !== $row['slug']
				&& isset( $row['after'] ) && is_string( $row['after'] ) ) {
				$anchor[ YSMenuRouter::slug_key( $row['slug'] ) ] = [ 'after' => $row['after'], 'order' => array_key_exists( 'order', $row ) ? (int) $row['order'] : null ];
			}
		}
		foreach ( $raw as $row ) {
			if ( is_array( $row ) && ! empty( $row['moved'] ) && is_string( $row['slug'] ?? null ) ) {
				unset( $anchor[ YSMenuRouter::slug_key( sanitize_text_field( $row['slug'] ) ) ] );
			}
		}
		if ( [] === $anchor ) {
			return $submitted;
		}
		foreach ( $submitted as $i => $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || empty( $row['slug'] ) || array_key_exists( 'after', $row ) ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( (string) $row['slug'] );
			if ( isset( $anchor[ $key ] ) && ( null === $anchor[ $key ]['order'] || (int) ( $row['order'] ?? 0 ) === $anchor[ $key ]['order'] ) ) {
				$submitted[ $i ]['after'] = $anchor[ $key ]['after'];
			}
		}
		return $submitted;
	}

	/**
	 * v1.12.6：主選單分頁存檔時，指定位置（after）的列彼此的先後照已存的：接在同一個選單後面的幾項，側欄照存下的先後排，在這一頁改不了
	 * （拖過、改過數字的已經不帶 after）。管理員自己看不到的不在表格上、存檔時接在最後，以前存一次，看得到的帳號那裡先後就反過來。
	 *
	 * v1.14.0：換到別的上層顯示的項目（ys_cart 的 display_parent）也一樣：側欄照存下的先後一個一個搬過去，在設定頁拖不動。同一列存了兩次的
	 * 一起排，最後一次的還是在最後（名稱、順序值以它為準）。
	 *
	 * @param array<int, mixed> $rows   合併好、準備存的列。
	 * @param array<int, mixed> $stored 已存的列。
	 * @param string            $field  'after'（wp_native）| 'display_parent'（ys_cart）。
	 * @return array<int, mixed>
	 */
	private static function keep_anchored_order( array $rows, array $stored, string $field = 'after' ): array {
		$id    = static fn( $row ): string => is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ? self::row_identity( $row, 'after' === $field ? 'wp_native' : 'ys_cart' ) : '';
		$moved = []; // 換到別的上層顯示的選單
		foreach ( 'after' === $field ? [] : $rows as $row ) {
			$moved[ is_string( $row[ $field ] ?? null ) ? $id( $row ) : '' ] = true;
		}
		$key = static fn( $row ): string => is_string( $row[ $field ] ?? null ) || isset( $moved[ $id( $row ) ] ) ? $id( $row ) : '';
		$was = []; // 選單 => 已存的第幾列（同一個選單有兩列時，側欄用第一列）
		foreach ( array_values( $stored ) as $i => $row ) {
			$was[ $key( $row ) ][] = $i;
		}
		$at = []; // 準備存的第幾列 => 已存的第幾列
		foreach ( $rows as $i => $row ) {
			$k = $key( $row );
			if ( '' !== $k && isset( $was[ $k ] ) ) {
				$at[ $i ] = count( $was[ $k ] ) > 1 ? array_shift( $was[ $k ] ) : $was[ $k ][0];
			}
		}
		$places = array_keys( $at );
		asort( $at );
		$out = $rows;
		foreach ( array_keys( $at ) as $n => $i ) {
			$out[ $places[ $n ] ] = $rows[ $i ];
		}
		return $out;
	}

	/**
	 * v1.7.0：POST /admin/permissions/preview — 以某位使用者試算。
	 *
	 * Body：{ user_id, rows: [ { kind: top|sub|copy|page, slug, parent, cap } ] }（設定頁表格上的列；v1.11.0 的 page＝「不在側欄上的頁面規則」那一區）。
	 * 回傳每一列：sidebar＝側欄看不看得到（page 是 null）、url＝直接開網址進不進得去（本外掛的規則＋WordPress 權限 cap）。
	 * 照目前已存的設定算；不切換身分、不寫任何東西。WordPress 自己的規則（例如子選單全部沒權限時頂層也不顯示）不在試算範圍。
	 */
	public static function preview_for_user( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		$uid  = is_array( $body ) && isset( $body['user_id'] ) && is_numeric( $body['user_id'] ) ? (int) $body['user_id'] : 0;
		$user = $uid > 0 ? get_userdata( $uid ) : false;
		// 多站網路：get_userdata() 不分站，不是這個站的成員就當成找不到（不透露其他站帳號的名稱與角色）。
		if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $uid ) ) ) {
			return new \WP_REST_Response( [ 'success' => false, 'error' => '找不到這個帳號' ], 404 );
		}
		$config = YSSettingsInUse::stored_config();
		// v1.12.0：有勾「底下的子選單也照這個設定」的上層時，先把後台選單跑一次（跟列舉 REST 同一個做法），
		// 試算才看得到這次請求登記的「子頁 → 上層」（設定裡沒有那一頁的列也算得到）。
		$cascades = YSMenuRouter::has_cascade_rows( $config );
		if ( $cascades ) {
			// v1.11.1 合入：其他外掛在 admin_menu 出錯時，「子頁 → 上層」只登記了一半，試算會算錯，跟列舉一樣回 500
			//（直接結束請求時由關機檢查補送 500 ys_admin_menu_enumeration_interrupted）；說明寫的是試算。
			$failure = self::ensure_admin_menu_populated( self::FIRING_FOR_PREVIEW );
			if ( null !== $failure ) {
				return new \WP_REST_Response(
					[
						'success' => false,
						'code'    => self::ENUMERATION_FAILED,
						'error'   => $failure,
					],
					500
				);
			}
		}
		$rows   = is_array( $body['rows'] ?? null ) ? array_slice( $body['rows'], 0, self::MAX_PREVIEW_ROWS ) : [];
		$out    = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// v1.11.0：page＝「不在側欄上的頁面規則」那一區的列：側欄上沒有，只算網址（sidebar 回 null）。
			$kind   = in_array( $row['kind'] ?? '', [ 'top', 'sub', 'copy', 'page' ], true ) ? (string) $row['kind'] : 'top';
			$slug   = is_scalar( $row['slug'] ?? null ) ? wp_specialchars_decode( (string) $row['slug'] ) : '';
			$parent = is_scalar( $row['parent'] ?? null ) ? wp_specialchars_decode( (string) $row['parent'] ) : '';
			$cap    = is_scalar( $row['cap'] ?? null ) ? sanitize_key( (string) $row['cap'] ) : '';
			if ( '' === $slug ) {
				continue;
			}
			// v1.14.0：有勾串聯的上層時，底下帶參數的連結各種寫法都連參數一起算，跟守門一樣。
			// 更新外掛後的一兩秒，YSMenuRouter 可能還是舊的，沒有 link_request()：照以前的算。
			$link = $cascades && method_exists( YSMenuRouter::class, 'link_request' ) ? YSMenuRouter::link_request( $slug ) : null;
			$page = $link['page'] ?? ( YSMenuRouter::is_external_url( $slug ) ? '' : self::preview_page_of( $slug ) );
			// v1.13.0：本外掛自己的頁還要看「外掛使用權限」：沒被指定的管理員側欄沒有，網址也進不去。
			$can = ( '' === $cap || user_can( $uid, $cap ) ) && YSAccess::own_page_allows( $page, $uid );
			if ( 'page' === $kind ) {
				$sidebar = null;
			} elseif ( 'copy' === $kind ) {
				$sidebar = YSMenuRouter::copy_allows( $slug, $parent, $config, $uid );
			} elseif ( 'sub' === $kind && 'profile.php' === $slug && 'users.php' === $parent && ! user_can( $uid, 'list_users' ) ) {
				$sidebar = YSMenuRouter::sidebar_allows( $slug, true, $config, $uid ); // v1.14.0：沒有使用者清單權限的帳號，「個人資料」是自己的主選單。
			} elseif ( 'sub' === $kind ) {
				$sidebar = YSMenuRouter::sidebar_allows( $parent, true, $config, $uid ) && YSMenuRouter::sidebar_allows( $slug, false, $config, $uid, [], $parent );
			} else {
				$sidebar = YSMenuRouter::sidebar_allows( $slug, true, $config, $uid );
			}
			$params = $link['params'] ?? ( '' === $page ? [] : self::preview_params_of( $slug ) );
			$out[]  = [
				'i'       => isset( $row['i'] ) && is_numeric( $row['i'] ) ? (int) $row['i'] : null,
				'slug'    => $slug,
				'parent'  => $parent,
				'kind'    => $kind,
				'sidebar' => null === $sidebar ? null : ( $can && $sidebar ),
				// v1.12.0：帶參數的連結（…?page=X&k=v）照「頁 X＋參數」算，跟守門一樣（含帶參數網址的子集規則）。
				'url'     => '' === $page ? null : ( $can && ( [] === $params ? YSMenuRouter::url_allows( $page, $config, $uid ) : YSMenuRouter::url_allows_with_params( $page, $params, $config, $uid ) ) ),
			];
		}
		return new \WP_REST_Response(
			[
				'success' => true,
				'user'    => [ 'id' => $uid, 'name' => (string) $user->display_name, 'roles' => array_values( (array) $user->roles ) ],
				'rows'    => $out,
				// v1.11.0：超過 MAX_PREVIEW_ROWS 沒算的列數（表格的列在前、「不在側欄上的頁面規則」在後），畫面照實寫出來。
				'skipped' => is_array( $body['rows'] ?? null ) ? max( 0, count( $body['rows'] ) - self::MAX_PREVIEW_ROWS ) : 0,
			],
			200
		);
	}

	/**
	 * v1.12.0：帶參數的選單代稱（<檔名>.php?page=X&k=v…）除了 page 以外的參數（試算照「頁 X＋參數」算，含帶參數網址的子集規則）；
	 * 不是這種寫法回 []。
	 *
	 * @return array<string,mixed>
	 */
	private static function preview_params_of( string $slug ): array {
		$slug = str_replace( '&amp;', '&', ltrim( trim( $slug ), './' ) );
		if ( 1 !== preg_match( '/^[a-z0-9_\-]+\.php\?(.+)$/i', $slug, $m ) ) {
			return [];
		}
		$args = [];
		wp_parse_str( $m[1], $args );
		if ( ! array_key_exists( 'page', $args ) ) {
			return [];
		}
		unset( $args['page'] );
		return $args;
	}

	/**
	 * v1.7.0：選單代稱直接開網址時，本外掛判斷用的頁面（跟 guard_hidden_pages() 看的同一種寫法）：
	 * admin.php?page=X → X；edit.php?post_type=X、post-new.php?post_type=X 保留 post_type；其他 .php 頁只看檔名；外掛頁的代稱照舊。
	 * v1.11.0：分類列表頁 edit-tags.php?taxonomy=X（&amp;post_type=Y）→ YSMenuRouter::taxonomy_page_key()（直接開網址也照那個分類選單的列判斷）。
	 */
	private static function preview_page_of( string $slug ): string {
		$slug = ltrim( trim( $slug ), './' );
		if ( preg_match( '/^[a-z0-9_\-]+\.php\?(?:.*&)?page=([^&#]+)/i', $slug, $m ) ) {
			return urldecode( $m[1] );
		}
		if ( false === strpos( $slug, '.php' ) ) {
			return $slug;
		}
		$file = explode( '?', $slug, 2 )[0];
		if ( in_array( $file, [ 'edit.php', 'post-new.php' ], true ) && preg_match( '/[?&]post_type=([a-z0-9_\-]+)/i', $slug, $m ) && 'post' !== strtolower( $m[1] ) ) {
			return $file . '?post_type=' . strtolower( $m[1] );
		}
		if ( 'edit-tags.php' === $file ) {
			$args = [];
			wp_parse_str( str_replace( '&amp;', '&', (string) ( explode( '?', $slug, 2 )[1] ?? '' ) ), $args );
			$type = is_string( $args['post_type'] ?? null ) ? sanitize_key( $args['post_type'] ) : '';
			return YSMenuRouter::taxonomy_page_key( ( is_string( $args['taxonomy'] ?? null ) ? $args['taxonomy'] : '' ) ?: 'post_tag', $type );
		}
		return $file;
	}

	/**
	 * v1.2.0：sanitize 匯入的原生選單樣式 config（白名單鍵 + 型別）。
	 *
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private static function sanitize_theme_config( array $raw ): array {
		$out = [];

		$out['enabled'] = ! empty( $raw['enabled'] );

		// 套用範圍（跟 YS CART 一起使用時才有）。匯出檔沒有這一項時（來源站沒有 YS CART，或是舊版匯出的）留著這個站原本的。
		$stored = get_option( \YangSheep\AdminMenu\Theme\YSAdminThemeRenderer::OPTION_KEY, [] );
		$scope  = $raw['scope'] ?? ( is_array( $stored ) ? ( $stored['scope'] ?? null ) : null );
		if ( in_array( $scope, \YangSheep\AdminMenu\Theme\YSAdminThemeRenderer::SCOPES, true ) ) {
			$out['scope'] = $scope;
		}

		$color_keys = [
			'admin_main_bg', 'menu_bg', 'menu_text_color', 'menu_icon_color', 'admin_bar_bg',
			'admin_bar_text_color', 'submenu_bg', 'submenu_text_color', 'menu_hover_bg', 'menu_hover_text_color',
		];
		foreach ( $color_keys as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$clean = sanitize_hex_color( (string) $raw[ $key ] );
				if ( $clean ) {
					$out[ $key ] = $clean;
				}
			}
		}

		// 允許留空（繼承/透明）的顏色
		$optional_color_keys = [ 'section_label_color', 'section_label_bg', 'submenu_hover_bg', 'opensub_bg', 'current_bg' ];
		foreach ( $optional_color_keys as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$clean = sanitize_hex_color( (string) $raw[ $key ] );
				$out[ $key ] = is_string( $clean ) ? $clean : '';
			}
		}

		// 數值鍵：直接吸收為 float/int（renderer 於輸出時 clamp，故此處只需為數值）
		$numeric_keys = [
			'menu_font_size', 'menu_line_height', 'submenu_font_size', 'submenu_line_height', 'submenu_font_weight',
			'submenu_indent', 'section_label_font_size', 'section_label_font_weight',
			'section_label_padding_top', 'section_label_padding_right', 'section_label_padding_bottom', 'section_label_padding_left',
			'section_label_margin_top', 'section_label_margin_right', 'section_label_margin_bottom', 'section_label_margin_left',
			'menu_item_padding_top', 'menu_item_padding_right', 'menu_item_padding_bottom', 'menu_item_padding_left',
			'submenu_item_padding_top', 'submenu_item_padding_right', 'submenu_item_padding_bottom', 'submenu_item_padding_left',
		];
		foreach ( $numeric_keys as $key ) {
			if ( isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ) {
				$out[ $key ] = 0 + $raw[ $key ];
			}
		}

		return $out;
	}

	/**
	 * v1.2.0：sanitize + 儲存匯入的白牌 options。
	 *
	 * @param array<string, mixed> $raw
	 * @return bool 有沒有全部寫成。
	 */
	private static function import_whitelabel_options( array $raw ): bool {
		$wl = '\YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin';
		$ok = true;

		if ( isset( $raw[ $wl::OPTION_LOGO_URL ] ) ) {
			$ok = self::store_option( $wl::OPTION_LOGO_URL, esc_url_raw( (string) $raw[ $wl::OPTION_LOGO_URL ] ) ) && $ok;
		}
		if ( isset( $raw[ $wl::OPTION_FOOTER_TEXT ] ) ) {
			$ok = self::store_option( $wl::OPTION_FOOTER_TEXT, wp_kses_post( (string) $raw[ $wl::OPTION_FOOTER_TEXT ] ) ) && $ok;
		}
		if ( isset( $raw[ $wl::OPTION_ADMIN_BG_COLOR ] ) ) {
			$clean = sanitize_hex_color( (string) $raw[ $wl::OPTION_ADMIN_BG_COLOR ] );
			$ok    = self::store_option( $wl::OPTION_ADMIN_BG_COLOR, is_string( $clean ) ? $clean : '' ) && $ok;
		}
		foreach ( [ $wl::OPTION_HIDE_FOOTER, $wl::OPTION_HIDE_WP_LOGO, $wl::OPTION_PURGE_ON_UNINSTALL ] as $bool_key ) {
			if ( isset( $raw[ $bool_key ] ) ) {
				$val = $raw[ $bool_key ];
				$on  = ( 'yes' === $val ) || ( true === $val ) || ( 1 === $val ) || ( '1' === $val );
				$ok  = self::store_option( $bool_key, $on ? 'yes' : 'no' ) && $ok;
			}
		}
		return $ok;
	}

	/**
	 * Permission callback — 統一走 YSRestAuth（v2.52.22）
	 *
	 * @deprecated 2.52.22 路由已直接掛 YSRestAuth::permission_admin()
	 *             （manage_options floor + nonce + request body size cap）。
	 *             先前自行實作的 cap+nonce 檢查缺 body size cap；本方法保留為
	 *             相容 shim，行為等同 permission_admin。
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public static function check_admin( \WP_REST_Request $request ) {
		return YSRestAuth::permission_admin( $request );
	}

	/**
	 * GET /admin/permissions/menu-config
	 *
	 * 回傳完整 ys_admin_menu_config（讓 JS 把已存項目套回 UI）
	 */
	public static function get_menu_config( \WP_REST_Request $request ): \WP_REST_Response {
		$config = YSSettingsInUse::stored_config();
		return new \WP_REST_Response(
			[
				'success' => true,
				'config'  => $config,
			],
			200
		);
	}

	/**
	 * POST /admin/permissions/menu-config
	 *
	 * Payload 結構（JSON body，per-tab slice）：
	 *
	 *   { "wp_native": { "items": [ ... ] } }
	 *   { "ys_cart":   { "items": [ ... ], "hide_for_user_ids": [5,7] } }
	 *   { "user_overrides": { ... } }  // future extension
	 *   { "top_copies": { "items": [ { "slug", "parent_slug" } ], "rendered": [ ... ] } }  // v1.3.0
	 *   { "top_rows":   { "items": [ { "slug":"./…"|promoted_url, "after", "title_override", "icon", "roles", "hide", "self_only_uid" } ], "rendered": [ ... ] } }  // v1.3.2
	 *
	 * 採 partial-merge：每次只覆寫提交的 tab，其他 slice 不動。
	 */
	public static function save_menu_config( \WP_REST_Request $request ): \WP_REST_Response {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) || empty( $payload ) ) {
			return new \WP_REST_Response(
				[ 'success' => false, 'error' => 'invalid_payload' ],
				400
			);
		}

		// v1.5.0：頁面帶著開頁當下的選單搬家標記（隱藏欄位）。跟目前的標記不同＝這一頁是在 YS CART 選單搬家遷移之前
		// 打開的，照舊分組畫的表格存回去會把搬好的設定寫回舊分組，所以不存，請管理員重新整理。沒有 Core moves 的站兩邊都是空字串。
		// v1.12.0：開頁之後有合併匯入或還原（YSMenuMovesMigrator::page_token() 也算它們寫成的次數）也一樣。v1.14.0：在設定頁匯入也算。
		if ( ! self::is_current_page( $payload ) ) {
			return new \WP_REST_Response(
				[
					'success' => false,
					'code'    => 'ys_admin_menu_stale_page',
					'error'   => '選單設定在你打開這一頁之後被調整過（配合新版 YS CART、匯入設定、其他外掛併入規則、或還原成建議排序），請重新整理這一頁再儲存。',
				],
				409
			);
		}

		// v1.11.0：「不在側欄上的頁面規則」一次最多改 1000 個、移除 1000 個頁面。超過就整批不存（什麼都不寫，不會只存前面一部分），
		// 回明確的錯誤，請分幾次儲存。v1.12.0：新增（added）也一樣最多 1000 個。
		if ( isset( $payload['unlisted'] ) && is_array( $payload['unlisted'] ) ) {
			foreach ( [ 'changed', 'deleted', 'added' ] as $part ) {
				if ( is_array( $payload['unlisted'][ $part ] ?? null ) && count( $payload['unlisted'][ $part ] ) > self::MAX_UNLISTED ) {
					return new \WP_REST_Response(
						[
							'success' => false,
							'code'    => 'ys_admin_menu_unlisted_too_many',
							'error'   => '「不在側欄上的頁面規則」一次最多新增、修改、移除各 ' . self::MAX_UNLISTED . ' 個頁面，這次超過了，什麼都沒有儲存。請分幾次修改後再儲存。',
						],
						400
					);
				}
			}
		}

		$existing = YSSettingsInUse::stored_config();
		$existing['wp_native'] = (array) ( $existing['wp_native'] ?? [] );
		$existing['ys_cart']   = (array) ( $existing['ys_cart'] ?? [] );
		if ( is_array( $existing['ys_cart']['items'] ?? null ) && is_array( $payload['ys_cart']['items'] ?? null ) ) {
			$existing['ys_cart']['items'] = YSStrayRows::bring_home( $existing['ys_cart']['items'], $payload['ys_cart']['items'], (array) ( $existing['wp_native']['items'] ?? [] ) ); // v1.14.0：舊版存壞的列，設定頁也這樣顯示。
		}
		$before                = $existing; // v1.11.2：存檔前的設定（「僅限本人」判斷這次改了沒有，sync_self_only()）。
		// v1.13.0：頁面帶著開頁當下與現在的頂層先後（YSTopOrder）；開頁之後別的分頁先存過順序的，不蓋掉它。
		$top_order = is_array( $payload['top_order'] ?? null ) ? $payload['top_order'] : null;
		$elsewhere = null !== $top_order && YSTopOrder::is_stale( (array) ( $before['wp_native']['items'] ?? [] ), $top_order );

		// wp_native slice
		// v1.7.0：每一列先跟已存的同一列合併不認得的欄位（keep_unknown_fields()），例如 YS CART V3 寫的 visibility。
		$synced = []; // v1.7.0：這次送出的列（「僅限本人」兩個分頁一致用，sync_self_only()）。
		$sent   = []; // v1.14.0：這次送出的原始列（keep_same_rules()）。
		$too_many_also = ''; // v1.12.0：移轉來的限制合起來超過 ACCESS_ALSO_MAX 條的頁（settle_access_also()）。
		if ( isset( $payload['wp_native'] ) && is_array( $payload['wp_native'] ) ) {
			$slice = $payload['wp_native'];
			if ( isset( $slice['items'] ) && is_array( $slice['items'] ) ) {
				$stored    = (array) ( $existing['wp_native']['items'] ?? [] );
				$placed    = null === $top_order ? $stored : YSTopOrder::placed_rows( $stored, $top_order, $before ); // v1.14.0：順序的底；用建議排序的站是建議的先後。
				$submitted = self::sanitize_native_items( $slice['items'], true );
				$sent[]    = [ $slice['items'], 'wp_native' ];
				$synced[]  = [ 'tab' => 'wp_native', 'rows' => $submitted, 'basis' => self::self_only_basis( $slice ), 'shown' => self::self_only_shown( $slice ) ];
				// v1.12.0：access_also 以伺服器已存的為準（keep_unknown_fields() 帶過去），按了「移除」的頁才拿掉。
				// v1.11.2：複製／已移到主選單的列順序沒改時，保留它在「全部選單」分頁拖好的位置（keep_unmoved_anchors()）。
				$rows = self::keep_unknown_fields( $submitted, $stored, 'wp_native' );
				[ $existing['wp_native']['items'], $over ] = self::settle_access_also(
					self::keep_anchored_order(
						self::merge_unrendered_items(
							$elsewhere || ( null !== $top_order && YSTopOrder::leaves_out( $placed, $top_order ) )
								? YSTopOrder::settle( $rows, $placed, $top_order, $slice['rendered_slugs'] ?? null, $elsewhere )
								: self::keep_unmoved_anchors( $rows, $stored, $slice['items'] ),
							$stored,
							$slice['rendered_slugs'] ?? null
						),
						$stored
					),
					$stored,
					self::access_also_removals( $slice['items'] )
				);
				$too_many_also = '' !== $too_many_also ? $too_many_also : $over;
			}
		}

		// v1.7.0：主選單分頁的預設行為（新出現的頂層選單、改名時頁面標題也跟著改）。都沒選就拿掉這個鍵。
		if ( isset( $payload['defaults'] ) && is_array( $payload['defaults'] ) ) {
			$defaults = self::sanitize_defaults( $payload['defaults'] );
			if ( [] === $defaults ) {
				unset( $existing['defaults'] );
			} else {
				$existing['defaults'] = $defaults;
			}
		}

		// v1.7.0：自訂連結。只動頁面載入時列出的（rendered），其餘原樣保留。
		if ( isset( $payload['custom_items'] ) && is_array( $payload['custom_items'] )
			&& isset( $payload['custom_items']['items'] ) && is_array( $payload['custom_items']['items'] ) ) {
			$custom = self::merge_unrendered_custom(
				self::sanitize_custom_items( $payload['custom_items']['items'] ),
				self::sanitize_custom_items( (array) ( $existing['custom_items']['items'] ?? [] ) ),
				$payload['custom_items']['rendered'] ?? null
			);
			if ( [] === $custom ) {
				unset( $existing['custom_items'] );
			} else {
				$existing['custom_items'] = [ 'items' => $custom ];
			}
		}

		// ys_cart slice
		if ( isset( $payload['ys_cart'] ) && is_array( $payload['ys_cart'] ) ) {
			$slice = $payload['ys_cart'];
			if ( isset( $slice['items'] ) && is_array( $slice['items'] ) ) {
				$stored    = (array) ( $existing['ys_cart']['items'] ?? [] );
				$submitted = self::sanitize_ys_cart_items( $slice['items'], true );
				$sent[]    = [ $slice['items'], 'ys_cart' ];
				$synced[]  = [ 'tab' => 'ys_cart', 'rows' => $submitted, 'basis' => self::self_only_basis( $slice ), 'shown' => self::self_only_shown( $slice ) ];
				$rows      = self::merge_unrendered_items(
					self::keep_unknown_fields( $submitted, $stored, 'ys_cart' ),
					$stored,
					$slice['rendered_slugs'] ?? null
				);
				if ( null !== $top_order ) { // v1.13.0 起的頁面才標了動過哪一個；其他程式、更新前就打開的頁面，照送來的數字存。
					$rows = YSSubOrder::settle( $rows, $submitted, $stored, $slice['items'] );
				}
				[ $existing['ys_cart']['items'], $over ] = self::settle_access_also(
					$rows,
					$stored,
					self::access_also_removals( $slice['items'] )
				);
				$too_many_also = '' !== $too_many_also ? $too_many_also : $over;
			}
			if ( isset( $slice['hide_for_user_ids'] ) ) {
				$existing['ys_cart']['hide_for_user_ids'] = self::sanitize_user_id_list( $slice['hide_for_user_ids'] );
			}
		}

		// v1.11.0：「不在側欄上的頁面規則」那一區的修改與移除（只動那個分頁裡同一個頁面的列；沒送這一段的舊頁面不動）。
		// 這次表格送出或列出的頁面（那個分頁的 rendered_slugs、items）不給這一段改刪：那些列以表格送來的為準。
		if ( isset( $payload['unlisted'] ) && is_array( $payload['unlisted'] ) ) {
			$rows_before = count( (array) ( $existing['ys_cart']['items'] ?? [] ) );
			$existing    = self::apply_unlisted_edits( $existing, $payload['unlisted'], get_current_user_id(), self::table_keys( $payload, $payload['unlisted'] ) );
			$rows_after  = count( (array) ( $existing['ys_cart']['items'] ?? [] ) );
			// v1.12.0：新增頁面規則之後「全部選單」分頁也最多 MAX_ROWS 列（跟每個分頁收的列數同一個上限；這份設定每個請求都會載入）。
			// 只擋讓列數變多的存檔，已經超過的站照樣可以修改、移除；擋下時整批不存，錯誤碼跟「一次最多新增、修改、移除各 MAX_UNLISTED 個」相同。
			if ( self::grows_past_row_limit( $rows_before, $rows_after ) ) {
				return new \WP_REST_Response(
					[
						'success' => false,
						'code'    => 'ys_admin_menu_unlisted_too_many',
						'error'   => '「全部選單」分頁加上這次新增的頁面規則會超過 ' . self::MAX_ROWS . ' 列，什麼都沒有儲存。請先移除用不到的規則再新增。',
					],
					400
				);
			}
		}

		// v1.3.0：子選單「複製到主選單」（top_copies）。兩個分頁都會送：「全部選單」新增與刪除、
		// 「主選單（頂層）」刪除。只動頁面載入時列出的複製項（rendered），其餘原樣保留；
		// 刪掉的複製項，它在主選單分頁的設定列（排序、名稱、圖示…）一併清掉。
		if ( isset( $payload['top_copies'] ) && is_array( $payload['top_copies'] )
			&& isset( $payload['top_copies']['items'] ) && is_array( $payload['top_copies']['items'] ) ) {
			$slice  = $payload['top_copies'];
			$stored = self::sanitize_top_copies( (array) ( $existing['top_copies']['items'] ?? [] ) );
			$merged = self::merge_unrendered_copies(
				self::sanitize_top_copies( $slice['items'] ),
				$stored,
				$slice['rendered'] ?? null
			);

			$existing['top_copies'] = [ 'items' => $merged ];
			if ( ! empty( $existing['wp_native']['items'] ) ) {
				$existing['wp_native']['items'] = self::drop_removed_copy_rows( (array) $existing['wp_native']['items'], $stored, $merged, (array) ( $before['wp_native']['items'] ?? [] ) );
			}
		}

		// v1.3.2：「全部選單（含子選單）」分頁把複製列、已移到主選單的列當頂層列直接拖拉與改設定，
		// 用 top_rows 把它們的位置與設定寫回 wp_native.items，不動真正的頂層列。
		if ( isset( $payload['top_rows'] ) && is_array( $payload['top_rows'] )
			&& isset( $payload['top_rows']['items'] ) && is_array( $payload['top_rows']['items'] ) ) {
			$slice    = $payload['top_rows'];
			$rendered = is_array( $slice['rendered'] ?? null ) ? $slice['rendered'] : [];
			$stored   = (array) ( $existing['wp_native']['items'] ?? [] );
			$top_rows = self::sanitize_native_items( $slice['items'], true );
			$sent[]   = [ $slice['items'], 'wp_native', true ];
			// v1.11.2：「已移到主選單」的列在主選單分頁那一列（移上去之後的頂層連結）的「僅限本人」也照同一套判斷（sync_self_only()），
			// 這次沒改就不會把主選單分頁設好的限制蓋掉。複製項自己的列不算（sync_self_only() 略過複製項的鍵）。
			$synced[] = [ 'tab' => 'wp_native', 'rows' => $top_rows, 'basis' => self::self_only_basis( $slice ), 'shown' => self::self_only_shown( $slice ) ];
			[ $existing['wp_native']['items'], $over ] = self::settle_access_also(
				self::merge_top_rows(
					$stored,
					self::keep_unknown_fields( $top_rows, $stored, 'wp_native' ),
					$rendered
				),
				$stored,
				self::access_also_removals( $slice['items'] )
			);
			$too_many_also = '' !== $too_many_also ? $too_many_also : $over;
		}

		// v1.13.0：「全部選單（含子選單）」分頁拖過頂層、改過分組標籤時，寫進主選單的順序（以前只有主選單分頁會寫，在這裡拖了沒有作用）。
		if ( null !== $top_order && isset( $payload['ys_cart'] ) ) {
			// v1.14.0：補的列照這次存檔改過之後的「僅限本人」帶帳號（$existing，不是 $before），不然同一次移除的規則又被寫回來。
			$stored                         = (array) ( $existing['wp_native']['items'] ?? [] );
			$existing['wp_native']['items'] = self::keep_anchored_order( YSTopOrder::save( $stored, $top_order, $elsewhere, YSTopOrder::placed_rows( $stored, $top_order, $existing ) ), $stored );
		}

		// v1.12.0：同一頁的移轉來的限制合起來超過一列的上限（例如合併匯入新增的列跟表格上那一列併在一起）：整批不存，請先移除。
		if ( '' !== $too_many_also ) {
			return new \WP_REST_Response(
				[
					'success' => false,
					'code'    => 'ys_admin_menu_access_also_too_many',
					'error'   => '「' . $too_many_also . '」這一頁的移轉來的限制合起來超過 ' . YSMenuRouter::ACCESS_ALSO_MAX . ' 條，什麼都沒有儲存。請先按那一列用不到的那幾條的「移除」再儲存。',
				],
				400
			);
		}

		// v1.14.0：第一次存下順序的時候，記下它是從哪一套建議排序來的（YSSuggestedOrder::FROM）。
		if ( ! YSMenuRouter::has_saved_top_order( $before ) ) {
			unset( $existing['wp_native'][ YSSuggestedOrder::FROM ] );
			if ( null !== YSTopOrder::fixed_from() && YSMenuRouter::has_saved_top_order( $existing ) ) {
				$existing['wp_native'][ YSSuggestedOrder::FROM ] = YSSuggestedOrder::set();
			}
		}
		$existing['wp_native']['items'] = self::keep_unplaced( (array) ( $existing['wp_native']['items'] ?? [] ), $before, $payload );

		// user_overrides slice
		// v2.39.0：支援兩種 payload 結構
		//   - 新（v2.39+）：{ user_overrides: { items: [ { user_id, visible_slugs, hide_ys_cart }, ... ] } }
		//   - 舊（legacy）：{ user_overrides: { "5": { visible_slugs: [...] }, ... } }
		// 兩者都存進 $existing['user_overrides']['items'] 統一格式
		if ( isset( $payload['user_overrides'] ) && is_array( $payload['user_overrides'] ) ) {
			$uo_payload = $payload['user_overrides'];
			$existing['user_overrides'] = (array) ( $existing['user_overrides'] ?? [] );

			if ( isset( $uo_payload['items'] ) && is_array( $uo_payload['items'] ) ) {
				// 新 schema
				$existing['user_overrides']['items'] = self::sanitize_user_override_items( $uo_payload['items'] );
			} elseif ( ! empty( $uo_payload ) ) {
				// 舊 schema → 升級成新 items[]
				$existing['user_overrides']['items'] = self::upgrade_legacy_user_overrides( $uo_payload );
			}

			// 同步維持 v2.37.1 legacy 路徑（讓 YSMenuRouter 既有邏輯也能 fallback；
			// 待未來 router 完全切到 user_overrides.items 後可移除）
			$legacy_map = [];
			foreach ( $existing['user_overrides']['items'] ?? [] as $row ) {
				$uid = (int) ( $row['user_id'] ?? 0 );
				if ( $uid > 0 && ! empty( $row['visible_slugs'] ) ) {
					$legacy_map[ (string) $uid ] = [ 'visible_slugs' => $row['visible_slugs'] ];
				}
			}
			$existing['wp_native']['user_overrides'] = $legacy_map;
		}

		// v1.14.0：規則沒動過的選單照已存的。順序、標籤、名稱都排好之後才做。
		foreach ( $sent as $part ) {
			$existing[ $part[1] ]['items'] = self::keep_same_rules( (array) ( $existing[ $part[1] ]['items'] ?? [] ), (array) ( $before[ $part[1] ]['items'] ?? [] ), ...$part );
			if ( 'ys_cart' === $part[1] ) {
				$existing['ys_cart']['items'] = self::keep_anchored_order( $existing['ys_cart']['items'], (array) ( $before['ys_cart']['items'] ?? [] ), 'display_parent' );
			}
		}

		// v1.7.0：「僅限本人」兩個分頁一致（這次送出的選單，在另一個分頁的列改成同一個帳號）。
		// v1.11.2：兩個分頁一起判斷，只有這次真的改了的值才算數（sync_self_only()）。
		if ( [] !== $synced ) {
			$existing = self::sync_self_only( $existing, $synced, $before );
		}

		// v1.12.0：「底下的子選單也照這個設定」只留在有「誰看得到」的頂層列（YSMenuRouter::strip_invalid_cascade()）；
		// 「也擋帶這些參數的網址」只留在符合寫法、「誰看得到」是 block 的列（YSMenuRouter::strip_invalid_url_match()）。
		$existing = YSMenuRouter::strip_invalid_url_match( YSMenuRouter::strip_invalid_cascade( $existing ) );

		if ( ! YSMenuConfigBridge::save_authoritative( self::stamp_schema( $existing ) ) ) {
			return new \WP_REST_Response( [ 'success' => false, 'error' => '設定沒有存進資料庫，沒有任何變更。請再按一次「儲存設定」；一直這樣時請主機商檢查資料庫。' ], 500 );
		}

		$done = [ 'success' => true, 'saved_at' => time() ];
		if ( null !== $top_order ) {
			// v1.13.0：存好之後的順序指紋，同一頁下一次存檔帶回來。別的分頁先存過的，這一頁的表格跟存下的不一樣了：給空的，之後每次都當成別處改過。
			$done['top_order_state']     = $elsewhere ? '' : YSTopOrder::state( (array) ( $existing['wp_native']['items'] ?? [] ) );
			$done['top_order_elsewhere'] = $elsewhere;
			$done['top_order_saved']     = YSMenuRouter::has_saved_top_order( $existing ); // v1.14.0：工具列上方那一行跟著換（YSSuggestedOrderBar）。
		}
		return new \WP_REST_Response( $done, 200 );
	}

	/**
	 * 頁面帶著的標記跟現在的一樣：開頁之後選單設定沒有被搬家、匯入或還原過。
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function is_current_page( array $payload ): bool {
		return hash_equals( YSMenuMovesMigrator::page_token( true ), is_string( $payload['moves_token'] ?? null ) ? $payload['moves_token'] : '' );
	}

	/**
	 * v1.7.0：已存列上「清理程式不認得的欄位」原樣保留，認得的欄位一律用這次送來的值。
	 *
	 * sanitize_native_items()／sanitize_ys_cart_items() 用白名單重建每一列；1.6.0 以前按一次儲存，已存列上別人寫的欄位
	 * （例如 YS CART V3 寫進設定的可見規則 visibility）、之後版本新增的欄位都會被刪掉。這裡以「同一列」比對：
	 *   - wp_native：slug_key( slug )
	 *   - ys_cart：slug_key( slug )＋level＋slug_key( parent_slug )
	 * 分組列不處理（沒有規則欄位）。同一列在已存資料裡出現多次時，取第一列的不認得欄位。
	 * v1.12.0：access_also（merge_import() 併進來的規則）也照這裡保留（不在 NATIVE_FIELDS／YS_CART_FIELDS）；按了「移除」與
	 * 「同一列」對不到的，由 settle_access_also() 處理。
	 *
	 * @param array<int, array<string, mixed>> $submitted 這次送出的列（已清理）。
	 * @param array<int, mixed>                $stored    目前已存的列。
	 * @param string                           $section   'wp_native' | 'ys_cart'
	 * @return array<int, array<string, mixed>>
	 */
	private static function keep_unknown_fields( array $submitted, array $stored, string $section ): array {
		$known = array_flip( 'ys_cart' === $section ? self::YS_CART_FIELDS : self::NATIVE_FIELDS );
		$extra = [];
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || empty( $row['slug'] ) || ! is_string( $row['slug'] ) ) {
				continue;
			}
			$unknown = array_diff_key( $row, $known );
			$key     = self::row_identity( $row, $section );
			if ( [] !== $unknown && ! isset( $extra[ $key ] ) ) {
				$extra[ $key ] = $unknown;
			}
		}
		if ( [] === $extra ) {
			return $submitted;
		}
		foreach ( $submitted as $i => $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || empty( $row['slug'] ) ) {
				continue;
			}
			$key = self::row_identity( $row, $section );
			if ( isset( $extra[ $key ] ) ) {
				$submitted[ $i ] = $row + $extra[ $key ];
				unset( $extra[ $key ] ); // 只帶給第一列：送來的同一列有好幾筆時，不會每一筆都複製一份（設定不會被撐大）。
			}
		}
		return $submitted;
	}

	/**
	 * v1.12.0：設定頁存檔送來的列裡，按了「移除」移轉來的限制的頁：slug_key() => true（舊的整頁移除，remove_access_also＝true），
	 * 或 slug_key() => [ 代號 => true ]（逐條移除，remove_access_also_ids，代號是 YSMenuRouter::access_also_id()）。
	 * 同一頁兩種都有時整頁移除為準。slug 跟存檔一樣先 sanitize_text_field()。
	 *
	 * @param array<int,mixed> $raw 送來的原始列。
	 * @return array<string,true|array<string,bool>>
	 */
	private static function access_also_removals( array $raw ): array {
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || ! is_scalar( $row['slug'] ?? null ) ) {
				continue;
			}
			$whole = true === ( $row['remove_access_also'] ?? null );
			$ids   = $whole ? [] : self::access_also_remove_ids( $row['remove_access_also_ids'] ?? null );
			if ( ! $whole && [] === $ids ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( sanitize_text_field( (string) $row['slug'] ) );
			if ( '' === $key || true === ( $out[ $key ] ?? null ) ) {
				continue;
			}
			$out[ $key ] = $whole ? true : $ids + ( is_array( $out[ $key ] ?? null ) ? $out[ $key ] : [] );
		}
		return $out;
	}

	/**
	 * v1.12.0：送來的 remove_access_also_ids 清理成 [ 代號 => true ]：只收 16 個小寫十六進位字（YSMenuRouter::access_also_id()），
	 * 其他的略過；一列最多看 ACCESS_ALSO_MAX × 2 個。
	 *
	 * @param mixed $raw
	 * @return array<string,bool>
	 */
	private static function access_also_remove_ids( $raw ): array {
		$out = [];
		foreach ( array_slice( is_array( $raw ) ? array_values( $raw ) : [], 0, YSMenuRouter::ACCESS_ALSO_MAX * 2 ) as $id ) {
			if ( is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{16}$/', $id ) ) {
				$out[ $id ] = true;
			}
		}
		return $out;
	}

	/**
	 * v1.12.0：一列的 access_also 拿掉代號在 $ids 裡的那幾條；拿完沒有就整個鍵拿掉。
	 *
	 * @param array<string,mixed> $row
	 * @param array<string,bool>  $ids access_also_remove_ids()
	 * @return array<string,mixed>
	 */
	private static function without_access_also_ids( array $row, array $ids ): array {
		if ( ! isset( $row['access_also'] ) ) {
			return $row;
		}
		$entries = YSMenuRouter::access_also_entries( $row['access_also'] );
		$keep    = array_values(
			array_filter(
				$entries,
				static fn( array $entry ): bool => ! isset( $ids[ YSMenuRouter::access_also_id( $entry ) ] )
			)
		);
		if ( count( $keep ) === count( $entries ) ) {
			return $row; // 對不到任何一條：原樣不動。
		}
		if ( [] === $keep ) {
			unset( $row['access_also'] );
		} else {
			$row['access_also'] = $keep;
		}
		return $row;
	}

	/**
	 * v1.12.0：設定頁存檔時，列上的移轉來的限制（access_also）以伺服器已存的為準：
	 *   - keep_unknown_fields() 已經把已存的 access_also 帶到這次送來的「同一列」（送來的不收，with_row_extras()）。
	 *   - 按了「移除」的頁（$remove）：這一次要存的列裡，那一頁的列全部拿掉 access_also。只動這個分頁，只動送來的那幾頁。
	 *     逐條移除（$remove 那一頁是代號清單）：那一頁的列只拿掉代號對到的那幾條，已存的列要帶過來的也跳過那幾條。
	 *   - 已存的列被這次存檔取代、但它的 access_also 沒有跟著「同一列」帶過去（例如合併匯入新增的是頂層列、表格上這一頁是子選單列）：
	 *     加到這一頁在這次要存的列上（同層級的先），不會因為存檔就不見。同一條已經在就不重複。
	 *   - 這一頁在這次要存的列裡已經沒有了（在表格上按 × 移除了那一列）：跟那一列一起移除。
	 *   - 加完一列超過 YSMenuRouter::ACCESS_ALSO_MAX 條：回傳那一列的 slug（存檔回 400，什麼都不存）。
	 *
	 * @param array<int,mixed>                         $items  這次要存的列（merge_unrendered_items()、merge_top_rows() 之後）。
	 * @param array<int,mixed>                         $stored 已存的列。
	 * @param array<string,true|array<string,bool>>    $remove access_also_removals()
	 * @return array{0:array<int,mixed>,1:string}
	 */
	private static function settle_access_also( array $items, array $stored, array $remove ): array {
		$have = []; // 頁的鍵 => [ 規則鍵 => true ]（這次要存的列已經有的）
		$rows = []; // 頁的鍵 => [ 索引, … ]
		foreach ( $items as $i => $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( $row['slug'] );
			if ( true === ( $remove[ $key ] ?? null ) ) {
				unset( $items[ $i ]['access_also'] );
				continue;
			}
			if ( is_array( $remove[ $key ] ?? null ) ) {
				$items[ $i ] = self::without_access_also_ids( $items[ $i ], $remove[ $key ] );
				$row         = $items[ $i ];
			}
			$rows[ $key ][] = $i;
			foreach ( YSMenuRouter::access_also_entries( $row['access_also'] ?? null ) as $entry ) {
				$have[ $key ][ YSMenuRouter::access_also_key( $entry ) ] = true;
			}
		}
		$over = '';
		foreach ( $stored as $old ) {
			if ( ! is_array( $old ) || ! empty( $old['separator'] ) || ! is_string( $old['slug'] ?? null ) ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( $old['slug'] );
			if ( ! isset( $rows[ $key ] ) ) {
				continue; // 按了移除，或這一頁的列已經不在了。
			}
			$level = 'sub' === ( $old['level'] ?? 'top' ) ? 'sub' : 'top';
			foreach ( YSMenuRouter::access_also_entries( $old['access_also'] ?? null ) as $entry ) {
				$k = YSMenuRouter::access_also_key( $entry );
				if ( isset( $have[ $key ][ $k ] ) ) {
					continue;
				}
				if ( is_array( $remove[ $key ] ?? null ) && isset( $remove[ $key ][ YSMenuRouter::access_also_id( $entry ) ] ) ) {
					continue; // 逐條移除的那一條：不從已存的列帶回來。
				}
				$target = $rows[ $key ][0];
				foreach ( $rows[ $key ] as $i ) {
					if ( ( 'sub' === ( $items[ $i ]['level'] ?? 'top' ) ? 'sub' : 'top' ) === $level ) {
						$target = $i;
						break;
					}
				}
				$list   = is_array( $items[ $target ]['access_also'] ?? null ) ? array_values( $items[ $target ]['access_also'] ) : [];
				$list[] = $entry;
				if ( count( $list ) > YSMenuRouter::ACCESS_ALSO_MAX && '' === $over ) {
					$over = (string) $items[ $target ]['slug'];
				}
				$items[ $target ]['access_also'] = $list;
				$have[ $key ][ $k ]              = true;
			}
		}
		return [ $items, $over ];
	}

	/**
	 * v1.7.0：每個分頁最多收幾列（防止異常 payload 把設定撐大；正常的站遠低於這個數）。v1.12.0：新增頁面規則加完、
	 * YSAdminMenuApi::merge_import() 新增的列加完也不超過這個數（grows_past_row_limit()）；公開給 YSMenuConfigMerger 用，只在這裡定義。
	 */
	public const MAX_ROWS = 1000;

	/**
	 * v1.12.0：一個分頁的列數從 $before 變成 $after，是不是「變多而且超過 MAX_ROWS」。只擋讓列數變多的寫入：已經超過的站照樣可以
	 * 修改、移除。設定頁新增頁面規則與 merge_import() 用同一個判斷。
	 */
	public static function grows_past_row_limit( int $before, int $after ): bool {
		return $after > $before && $after > self::MAX_ROWS;
	}

	/** v1.7.0：keep_unknown_fields() 判斷「同一列」用的鍵。v1.14.0：設定頁找頂層與子選單各自那一列也用它。 */
	public static function row_identity( array $row, string $section ): string {
		$key = YSMenuRouter::slug_key( (string) $row['slug'] );
		if ( 'ys_cart' === $section ) {
			$parent = isset( $row['parent_slug'] ) && is_string( $row['parent_slug'] ) ? $row['parent_slug'] : '';
			$key   .= "\0" . ( 'sub' === ( $row['level'] ?? 'top' ) ? 'sub' : 'top' ) . "\0" . ( '' === $parent ? '' : YSMenuRouter::slug_key( $parent ) );
		}
		return $key;
	}

	/**
	 * v1.14.0：還沒有自己位置的選單，這次沒動過順序就照樣沒有位置（YSMenuRouter::is_unplaced_row()）：別的帳號左側選單上，它還在原本的地方。
	 *   - 「誰看得到」把存檔的帳號自己也擋掉的（unplaced）：設定頁列在表格最後。不記順序值，不然看得到的帳號那裡會跟著跑到最後面。
	 *   - 不在表格上、只有規則的列：第一次存下順序時補上 title_override 這一格，不然會被當成 0 排到最上面。
	 *   - 「儀表板」例外：它前面沒有別的選單，沒有位置會掉到最後面。第一次存下順序時記在最前面。
	 *
	 * @param array<int|string, mixed> $rows    準備存的 wp_native 列。
	 * @param array<string, mixed>     $before  存檔前的選單設定。
	 * @param array<string, mixed>     $payload 這一頁送來的內容。
	 * @return array<int|string, mixed>
	 */
	private static function keep_unplaced( array $rows, array $before, array $payload ): array {
		$stored = (array) ( $before['wp_native']['items'] ?? [] );
		$loose  = [];
		foreach ( (array) ( $payload['wp_native']['items'] ?? [] ) as $row ) {
			if ( is_array( $row ) && true === ( $row['unplaced'] ?? null ) && is_string( $row['slug'] ?? null ) ) {
				$loose[ YSMenuRouter::slug_key( sanitize_text_field( $row['slug'] ) ) ] = true;
			}
		}
		foreach ( $stored as $row ) {
			if ( is_array( $row ) && isset( $row['order'] ) && is_string( $row['slug'] ?? null ) ) {
				unset( $loose[ YSMenuRouter::slug_key( $row['slug'] ) ] );
			}
		}
		foreach ( $rows as $i => $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! isset( $row['after'] ) && is_string( $row['slug'] ?? null ) && isset( $loose[ YSMenuRouter::slug_key( $row['slug'] ) ] ) ) {
				unset( $rows[ $i ]['order'] );
			}
		}
		if ( YSMenuRouter::has_saved_top_order( $before ) || ! YSMenuRouter::has_saved_top_order( [ 'wp_native' => [ 'items' => $rows ] ] ) ) {
			return $rows;
		}
		$first = [ 'order' => (int) min( array_column( array_filter( $rows, static fn( $row ): bool => ! isset( $row['after'] ) ), 'order' ) ) - 1 ];
		$is    = static fn( $row ): bool => is_array( $row ) && is_string( $row['slug'] ?? null ) && 'index.php' === YSMenuRouter::slug_key( $row['slug'] );
		$home  = array_filter( $rows, $is );
		if ( [] === $home && [] !== array_filter( (array) ( $before['ys_cart']['items'] ?? [] ), $is ) ) {
			// 只在全部選單分頁有規則、不在這一頁上的（綁給別的帳號）：直接開網址看的是主選單分頁這一列，帳號要一起寫（YSTopOrder::placed_rows()）。
			array_unshift( $rows, [ 'slug' => 'index.php', 'self_only_uid' => YSMenuRouter::url_self_only_uid( 'index.php', $before ) ] + $first );
		} elseif ( [] !== $home && [] === array_column( $home, 'order' ) ) {
			$rows[ array_key_last( $home ) ] += $first;
		}
		foreach ( $rows as $i => $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! isset( $row['order'] ) && ! isset( $row['after'] ) ) {
				$rows[ $i ] += [ 'title_override' => null ];
			}
		}
		return $rows;
	}

	/** v1.14.0：一列的規則欄位（「僅限本人」另外由 sync_self_only() 處理）。 */
	public const RULE_FIELDS = [ 'roles' => 1, 'access' => 1, 'access_cascade' => 1, 'url_match' => 1, 'hide' => 1 ];

	/**
	 * v1.14.0：規則在這一頁沒動過的選單（頁面送 rules_same），規則照已存的，一條都不少。
	 *
	 * 同一個選單可能有好幾條規則一起生效，頁面只顯示得出一份：同一列同時存著 roles 與 access、頂層與它底下的第一個子選單同一個代稱各有一列、
	 * 已移到主選單的項目在主選單分頁那一列設得跟子選單那一列不一樣。照頁面的存回去，其他幾條就不見了，或是寫到本來沒有的列上。
	 *   - 已存的同一列：規則照已存的，其他欄位（名稱、順序）照頁面。
	 *   - 已存的設定沒有這一列：不帶規則（頁面上顯示的是別的列的）。
	 *   - 同一個選單其他已存的列：原樣放回去。主選單分頁同一個選單的第二列只留規則，不然左側選單會多出一個。
	 * 規則動過的選單照頁面送來的，跟以前一樣。
	 *
	 * @param array<int|string, mixed> $rows    準備存的列。
	 * @param array<int|string, mixed> $stored  存檔前的列。
	 * @param array<int|string, mixed> $raw     這一頁送來的原始列。
	 * @param string                   $section 'wp_native' | 'ys_cart'
	 * @param bool                     $links   送來的是 top_rows：規則顯示的是「全部選單」分頁那一列的。
	 * @return array<int, mixed>
	 */
	private static function keep_same_rules( array $rows, array $stored, array $raw, string $section, bool $links = false ): array {
		$same = [];
		foreach ( $raw as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && is_scalar( $row['slug'] ?? null ) ) {
				$key          = YSMenuRouter::slug_key( sanitize_text_field( (string) $row['slug'] ) );
				$same[ $key ] = ( $same[ $key ] ?? true ) && true === ( $row['rules_same'] ?? null );
			}
		}
		$key_of = static fn( $row ): string => is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ? YSMenuRouter::slug_key( $row['slug'] ) : '';
		$old    = []; // 選單 => [ 同一列的鍵 => 已存的列（存了兩次的取最後一次，跟設定頁顯示的一樣）]
		$more   = []; // 選單 => 其他已存的列
		$shown  = []; // 選單 => 最後一列的鍵（設定頁顯示它的規則）
		foreach ( $stored as $row ) {
			$key = $key_of( $row );
			if ( empty( $same[ $key ] ) ) {
				continue;
			}
			$id = self::row_identity( $row, $section );
			if ( isset( $old[ $key ][ $id ] ) ) {
				$more[ $key ][] = $old[ $key ][ $id ];
			}
			$old[ $key ][ $id ] = $row;
			$shown[ $key ]      = $id;
		}

		$out  = [];
		$last = []; // 選單 => 它在 $out 的最後一列
		foreach ( $rows as $row ) {
			$key = $key_of( $row );
			if ( '' !== $key && ! empty( $same[ $key ] ) && ( $links || isset( $old[ $key ] ) ) ) {
				$id   = self::row_identity( $row, $section );
				$kept = array_intersect_key( $old[ $key ][ $id ] ?? [ 'roles' => [], 'hide' => false ], self::RULE_FIELDS );
				$row  = array_replace( array_diff_key( $row, array_diff_key( self::RULE_FIELDS, $kept ) ), $kept );
				unset( $old[ $key ][ $id ] );
				$last[ $key ] = count( $out );
			}
			$out[] = $row;
		}
		$back = [];
		foreach ( $last as $key => $at ) {
			$at += isset( $old[ $key ][ $shown[ $key ] ?? '' ] ) ? 1 : 0; // 設定頁顯示的那一列還是排在最後。
			foreach ( array_merge( $more[ $key ] ?? [], array_values( $old[ $key ] ?? [] ) ) as $row ) {
				[ $row, $out[ $last[ $key ] ] ] = self::give_back_cascades( $row, $out[ $last[ $key ] ] );
				if ( 'wp_native' === $section ) {
					$row = YSTopOrder::rules_only( $row );
				}
				$back[ $at ][] = $row;
			}
		}
		krsort( $back );
		foreach ( $back as $at => $list ) {
			array_splice( $out, $at, 0, $list );
		}
		return $out;
	}

	/**
	 * v1.14.0：keep_same_rules() 放回去的一列，移轉來的限制不帶：settle_access_also() 已經併到這次送來的那一列上，或照店家按的移除了。
	 * 頂層列放回去、送來的是子選單列時，含子選單的那幾條還給頂層列：子選單列留不住（YSMenuRouter::strip_invalid_cascade()）。
	 *
	 * @param array<string, mixed> $back 放回去的列。
	 * @param array<string, mixed> $sent 同一個選單這次送來的列。
	 * @return array{0:array<string, mixed>,1:array<string, mixed>}
	 */
	private static function give_back_cascades( array $back, array $sent ): array {
		$own = array_map( [ YSMenuRouter::class, 'access_also_key' ], YSMenuRouter::access_also_entries( $back['access_also'] ?? null ) );
		unset( $back['access_also'] );
		if ( [] === $own || 'sub' === ( $back['level'] ?? 'top' ) || 'sub' !== ( $sent['level'] ?? 'top' ) ) {
			return [ $back, $sent ];
		}
		$rest = [];
		foreach ( YSMenuRouter::access_also_entries( $sent['access_also'] ?? null ) as $entry ) {
			if ( ! empty( $entry['cascade'] ) && in_array( YSMenuRouter::access_also_key( $entry ), $own, true ) ) {
				$back['access_also'][] = $entry;
			} else {
				$rest[] = $entry;
			}
		}
		if ( isset( $back['access_also'] ) ) {
			unset( $sent['access_also'] );
			$sent += [] === $rest ? [] : [ 'access_also' => $rest ];
		}
		return [ $back, $sent ];
	}

	/**
	 * 把「頁面上沒列出來」的既有設定併回這次要存的清單。
	 *
	 * 設定頁只列得出目前登入者的側欄裡有的選單。別的管理員設成「僅限本人」的列、暫時停用的外掛的
	 * 選單、只有其他角色才有的選單（例如非管理員的「個人資料」）都不在頁面上；整段取代的話，
	 * 按一次儲存它們的設定就消失。這裡只保留「頁面載入時沒列出」的列——使用者自己按 × 移除的列
	 * 在載入時有列出，仍然照他的意思刪掉。
	 *
	 * @param array<int, array<string, mixed>> $submitted 這次送出的列（已清理）。
	 * @param array<int, array<string, mixed>> $stored    目前已存的列。
	 * @param mixed                            $rendered  頁面載入時列出的全部 slug；沒帶就維持整段取代（匯入、舊版頁面）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function merge_unrendered_items( array $submitted, array $stored, $rendered ): array {
		if ( ! is_array( $rendered ) ) {
			return $submitted;
		}

		// v1.5.1：以鍵比（YSMenuRouter::slug_key()）。「自訂」的 slug 帶著開頁那一頁的網址（return），存下的字串跟這次
		// 列出的不一定一樣；只比字串的話，舊的那一列會被當成「頁面上沒列出」一直留著。
		$known = [];
		foreach ( $rendered as $slug ) {
			if ( is_string( $slug ) && '' !== $slug ) {
				$known[ YSMenuRouter::slug_key( $slug ) ] = true;
			}
		}
		foreach ( $submitted as $row ) {
			if ( empty( $row['separator'] ) && isset( $row['slug'] ) ) {
				$known[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] = true;
			}
		}

		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || empty( $row['slug'] ) ) {
				continue;
			}
			if ( ! isset( $known[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] ) ) {
				$submitted[] = $row;
			}
		}

		return $submitted;
	}

	/** v1.11.0：「不在側欄上的頁面規則」一次最多處理幾個頁面（修改、移除各自算；超過就整批不存，save_menu_config()）。 */
	private const MAX_UNLISTED = 1000;

	/**
	 * v1.11.0：設定裡有、這次設定頁表格沒列出來的頁面規則（merge_unrendered_items() 會原樣保留、照樣生效的那些列），
	 * 給設定頁「不在側欄上的頁面規則」那一區列出來，能看、能改、能刪。一個頁面（slug_key()）一筆，照設定裡第一次出現的順序。
	 *
	 * 只列帶規則的列（隱藏、角色、僅限本人、誰看得到）；分隔列、沒有規則的列、複製項與自訂連結自己的列（它們在主選單分頁管）不列。
	 * 每一筆顯示那個頁面最後一列的值（跟表格一樣：同一個頁面有好幾列時，表格顯示最後一列），rows 是那個頁面在這個分頁有幾列。
	 *
	 * kind：
	 *   - bound_to_other：「僅限本人」綁給別的帳號（側欄看最後一列、網址看第一列，任一邊綁給別人就算；bound_to＝那個帳號）。只能看。
	 *   - bound_to_missing：「僅限本人」綁給的帳號都已經不存在（刪掉的帳號、從別站匯入的設定；bound_to＝那個帳號）。這一頁連管理員
	 *     都打不開，只能移除（v1.11.0）。
	 *   - not_registered：這次請求沒有這個選單（不是選單的頁面、停用中外掛的頁面、已經改名或拿掉的選單）。
	 *   - other：有登記在選單上，但你的側欄沒有（只有其他角色或帳號的側欄有）。
	 *   - removed_before_output（v1.12.0，要帶 $snapshot）：admin_menu 跑完時還在側欄上，畫面輸出前才被外掛拿掉（例：YS CART「商店設定」
	 *     收編的頁在 admin_head 才拿掉）。page_parent＝它登記時的上層。
	 *   - no_parent（v1.12.0，要帶 $snapshot）：子選單掛的上層不是頂層選單（虛擬上層，或沒有上層），側欄上看不到。page_parent＝那個上層。
	 *
	 * @param array<string,mixed>      $config
	 * @param string                   $tab             'wp_native' | 'ys_cart'
	 * @param array<int,mixed>         $listed_slugs    表格上列出的頁面（設定頁的 data-slug）。
	 * @param int                      $user_id         打開設定頁的帳號。
	 * @param array<int,mixed>         $registered_slugs 這次請求登記過的選單（YSMenuRouter::registered_menu_keys()）。
	 * @param array<string,mixed>|null $snapshot        v1.12.0：YSMenuRouter::menu_snapshot()；不帶（null）時原因照 1.11.0 分。
	 * @return array<int, array<string,mixed>>
	 */
	public static function unlisted_rows( array $config, string $tab, array $listed_slugs, int $user_id, array $registered_slugs, ?array $snapshot = null ): array {
		$tab   = 'ys_cart' === $tab ? 'ys_cart' : 'wp_native';
		$items = $config[ $tab ]['items'] ?? [];
		if ( ! is_array( $items ) || [] === $items ) {
			return [];
		}
		$set = static function ( array $slugs ): array {
			$out = [];
			foreach ( $slugs as $slug ) {
				if ( is_string( $slug ) && '' !== $slug ) {
					$out[ YSMenuRouter::slug_key( $slug ) ] = true;
				}
			}
			return $out;
		};
		$listed     = $set( $listed_slugs );
		$registered = $set( $registered_slugs );
		// 複製項、自訂連結自己的列（主選單分頁）：只管那個連結，由它們自己的列管。
		$own_links = [];
		if ( 'wp_native' === $tab ) {
			foreach ( self::sanitize_top_copies( (array) ( $config['top_copies']['items'] ?? [] ) ) as $copy ) {
				$own_links[ YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( $copy['slug'], $copy['parent_slug'] ) ) ] = true;
			}
			foreach ( self::sanitize_custom_items( (array) ( $config['custom_items']['items'] ?? [] ) ) as $custom ) {
				$own_links[ YSMenuRouter::slug_key( YSMenuRouter::custom_menu_key( $custom['url'] ) ) ] = true;
			}
		}

		$found = [];
		foreach ( $items as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) || '' === $row['slug'] ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( $row['slug'] );
			if ( '' === $key || isset( $listed[ $key ] ) || isset( $own_links[ $key ] ) ) {
				continue;
			}
			$found[ $key ][] = $row;
		}

		$sidebar_map = YSMenuRouter::sidebar_self_only_map( $config );
		$on_sidebar  = null !== $snapshot ? self::sidebar_keys() : []; // v1.12.0
		$out         = [];
		foreach ( $found as $key => $rows ) {
			$has_rules = false;
			$also      = []; // v1.12.0：這個頁面每一列的移轉來的限制（access_also），一起顯示、一起移除。
			foreach ( $rows as $row ) {
				$also = array_merge( $also, YSMenuRouter::access_also_entries( $row['access_also'] ?? null ) );
				if ( ! empty( $row['hide'] ) || [] !== array_filter( (array) ( $row['roles'] ?? [] ) ) || (int) ( $row['self_only_uid'] ?? 0 ) > 0
					|| null !== YSMenuRouter::sanitize_access( $row['access'] ?? null ) || [] !== $also ) {
					$has_rules = true;
				}
			}
			if ( ! $has_rules ) {
				continue;
			}
			$last  = $rows[ count( $rows ) - 1 ];
			$bound = self::bound_elsewhere( (string) $key, (string) $last['slug'], $config, $sidebar_map, $user_id );
			$gone  = self::bound_accounts_gone( $bound );
			$alive = array_values( array_filter( $bound, static fn( int $uid ): bool => false !== get_userdata( $uid ) ) );
			// v1.12.0：有快照時先看是不是畫面輸出前才被拿掉、或沒有上層選單的頁；都不是才照 1.11.0 分（快照裡有也算登記過）。
			$found_in = null !== $snapshot ? self::snapshot_kind( (string) $key, $snapshot, $user_id, $on_sidebar ) : [ '', [] ];
			$kind     = '' !== $found_in[0] ? $found_in[0]
				: ( isset( $registered[ $key ] ) || ( null !== $snapshot && self::in_snapshot( (string) $key, $snapshot ) ) ? 'other' : 'not_registered' );
			$out[] = [
				'key'           => (string) $key,
				'slug'          => (string) $last['slug'],
				'level'         => 'ys_cart' === $tab && 'sub' === ( $last['level'] ?? 'top' ) ? 'sub' : 'top',
				'parent'        => is_string( $last['parent_slug'] ?? null ) ? $last['parent_slug'] : '',
				'page_parent'   => (string) ( $found_in[1]['parent'] ?? '' ),
				'kind'          => [] === $bound ? $kind : ( $gone ? 'bound_to_missing' : 'bound_to_other' ),
				'bound_to'      => $gone ? $bound[0] : ( $alive[0] ?? 0 ),
				'rows'          => count( $rows ),
				'hide'          => ! empty( $last['hide'] ),
				'roles'         => array_values( array_filter( array_map( 'sanitize_key', array_filter( (array) ( $last['roles'] ?? [] ), 'is_string' ) ) ) ),
				'access'        => YSMenuRouter::sanitize_access( $last['access'] ?? null ),
				'access_also'   => $also,
				'self_only_uid' => (int) ( $last['self_only_uid'] ?? 0 ),
				'core_rules'    => [] !== array_filter( $rows, static fn( array $r ): bool => array_key_exists( 'visibility', $r ) ),
			];
		}
		return $out;
	}

	/**
	 * v1.12.0：側欄上（設定頁表格裡）沒有的頁面，在這次請求的選單快照（YSMenuRouter::menu_snapshot()）裡是哪一種：
	 *   - removed_before_output：admin_menu 跑完時還在側欄上（頂層；或子選單、而且它的上層也還在），畫面輸出前才被外掛拿掉。
	 *     要你有那一頁的權限（沒有權限的是 WordPress 自己拿掉的，照 1.11.0 算 other）。
	 *   - no_parent：子選單掛的上層從來不是頂層選單（快照裡的頂層、本外掛套用規則之前登記的頂層都沒有它；例：虛擬上層、空字串的上層），
	 *     側欄上一直看不到。一樣要有那一頁的權限。
	 *   - ''：都不是，或這一頁現在還在側欄上（$on_sidebar；例：主選單分頁的表格只列頂層，子選單不在那張表上，但還在側欄上）。
	 *
	 * @param array<string,mixed> $snapshot   YSMenuRouter::menu_snapshot()
	 * @param array<string,bool>  $on_sidebar sidebar_keys()
	 * @return array{0:string,1:array<string,string>} [ 種類, 快照裡的那一筆（slug、title、cap，子選單另有 parent） ]
	 */
	private static function snapshot_kind( string $key, array $snapshot, int $user_id, array $on_sidebar ): array {
		if ( empty( $snapshot['taken'] ) || isset( $on_sidebar[ $key ] ) ) {
			return [ '', [] ];
		}
		$tops     = is_array( $snapshot['tops'] ?? null ) ? $snapshot['tops'] : [];
		$subs     = is_array( $snapshot['subs'][ $key ] ?? null ) ? $snapshot['subs'][ $key ] : [];
		$reg_tops = is_array( $snapshot['registered_tops'] ?? null ) ? $snapshot['registered_tops'] : [];
		$can      = static fn( array $entry ): bool => '' === (string) ( $entry['cap'] ?? '' ) || user_can( $user_id, (string) $entry['cap'] );
		if ( isset( $tops[ $key ] ) && is_array( $tops[ $key ] ) ) {
			return $can( $tops[ $key ] ) ? [ 'removed_before_output', $tops[ $key ] ] : [ '', [] ];
		}
		$orphan = null;
		foreach ( $subs as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$parent_key = YSMenuRouter::slug_key( (string) ( $entry['parent'] ?? '' ) );
			if ( '' !== $parent_key && isset( $tops[ $parent_key ] ) ) {
				return $can( $entry ) ? [ 'removed_before_output', $entry ] : [ '', [] ];
			}
			if ( null === $orphan && ( '' === $parent_key || ! isset( $reg_tops[ $parent_key ] ) ) ) {
				$orphan = $entry;
			}
		}
		if ( null !== $orphan && [] === array_filter( $subs, static fn( $e ): bool => is_array( $e ) && isset( $reg_tops[ YSMenuRouter::slug_key( (string) ( $e['parent'] ?? '' ) ) ] ) ) ) {
			return $can( $orphan ) ? [ 'no_parent', $orphan ] : [ '', [] ];
		}
		return [ '', [] ];
	}

	/** v1.12.0：快照裡有這個頁面（頂層或子選單）。 */
	private static function in_snapshot( string $key, array $snapshot ): bool {
		return ! empty( $snapshot['taken'] ) && ( isset( $snapshot['tops'][ $key ] ) || ! empty( $snapshot['subs'][ $key ] ) );
	}

	/**
	 * v1.12.0：現在側欄上有的頁面（鍵 => true）：listing_menus() 的頂層，與上層也在側欄上的子選單（含這次被「誰看得到」拿掉、設定頁照樣列出的）。
	 * 設定頁的頁面回呼（畫面輸出時）讀到的是輸出前的側欄；列舉 REST 讀到的是 admin_menu 跑完時的側欄。
	 *
	 * @return array<string,bool>
	 */
	private static function sidebar_keys(): array {
		[ $menu, $submenu ] = self::listing_menus();
		$out  = [];
		$tops = [];
		foreach ( $menu as $item ) {
			$slug = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			if ( '' !== $slug ) {
				$out[ YSMenuRouter::slug_key( $slug ) ] = true;
				$tops[ $slug ]                         = true;
			}
		}
		foreach ( $submenu as $parent => $rows ) {
			if ( ! isset( $tops[ (string) $parent ] ) || ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$slug = is_array( $row ) ? (string) ( $row[2] ?? '' ) : '';
				if ( '' !== $slug ) {
					$out[ YSMenuRouter::slug_key( $slug ) ] = true;
				}
			}
		}
		return $out;
	}

	/** v1.12.0：「全部選單」分頁一次最多列幾個還沒有規則、不在側欄上的頁面（hidden_page_candidates()；其他的用新增欄位加）。 */
	private const MAX_HIDDEN_CANDIDATES = 200;

	/**
	 * v1.12.0：登記過、但不在側欄上（設定頁表格沒列出）、也還沒有規則的頁面，給「全部選單」分頁「不在側欄上的頁面規則」那一區列出來，
	 * 直接設定「誰看得到」「隱藏」（存檔時當成 unlisted.added 送出）。只列 snapshot_kind() 是 removed_before_output 或 no_parent 的頁；
	 * 兩個分頁任一個已經有帶規則的列的頁不列（它們在規則列裡）；頁面寫法收不進來的（unlisted_page_slug() 改得了或不收的）不列。
	 * 畫面輸出前才被拿掉的排前面，各自照登記的順序；最多 MAX_HIDDEN_CANDIDATES 個，超過的個數放在 $omitted（畫面寫「另有 N 個未列」）。
	 *
	 * @param array<string,mixed> $config
	 * @param array<int,mixed>    $listed_slugs 表格上列出的頁面。
	 * @param array<string,mixed> $snapshot     YSMenuRouter::menu_snapshot()
	 * @param int|null            $omitted      回傳時是超過上限、沒列出的候選個數（沒超過是 0）。
	 * @return array<int, array{key:string,slug:string,title:string,level:string,parent:string,parent_title:string,kind:string}>
	 */
	public static function hidden_page_candidates( array $config, array $listed_slugs, int $user_id, array $snapshot, ?int &$omitted = null ): array {
		$omitted = 0;
		if ( empty( $snapshot['taken'] ) ) {
			return [];
		}
		$skip = [];
		foreach ( $listed_slugs as $slug ) {
			if ( is_string( $slug ) && '' !== $slug ) {
				$skip[ YSMenuRouter::slug_key( $slug ) ] = true;
			}
		}
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( is_array( $config[ $tab ]['items'] ?? null ) ? $config[ $tab ]['items'] : [] as $row ) {
				if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) || '' === $row['slug'] ) {
					continue;
				}
				// v1.12.0：只有移轉來的限制（access_also）的頁也算有規則（它在「不在側欄上的頁面規則」那一區）。
				if ( ! empty( $row['hide'] ) || [] !== array_filter( (array) ( $row['roles'] ?? [] ) ) || (int) ( $row['self_only_uid'] ?? 0 ) > 0
					|| null !== YSMenuRouter::sanitize_access( $row['access'] ?? null ) || [] !== YSMenuRouter::access_also_entries( $row['access_also'] ?? null ) ) {
					$skip[ YSMenuRouter::slug_key( $row['slug'] ) ] = true;
				}
			}
		}
		$tops       = is_array( $snapshot['tops'] ?? null ) ? $snapshot['tops'] : [];
		$on_sidebar = self::sidebar_keys();
		$found      = [ 'removed_before_output' => [], 'no_parent' => [] ];
		$keys       = array_merge( array_keys( $tops ), array_keys( is_array( $snapshot['subs'] ?? null ) ? $snapshot['subs'] : [] ) );
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( '' === $key || isset( $skip[ $key ] ) ) {
				continue;
			}
			$skip[ $key ]     = true;
			[ $kind, $entry ] = self::snapshot_kind( $key, $snapshot, $user_id, $on_sidebar );
			$slug             = (string) ( $entry['slug'] ?? '' );
			if ( '' === $kind || '' === $slug || self::unlisted_page_slug( $slug ) !== $slug ) {
				continue;
			}
			$parent           = (string) ( $entry['parent'] ?? '' );
			$found[ $kind ][] = [
				'key'          => $key,
				'slug'         => $slug,
				'title'        => (string) ( $entry['title'] ?? '' ),
				'level'        => '' !== $parent ? 'sub' : 'top',
				'parent'       => $parent,
				'parent_title' => (string) ( $tops[ YSMenuRouter::slug_key( $parent ) ]['title'] ?? '' ),
				'kind'         => $kind,
			];
		}
		$all     = array_merge( $found['removed_before_output'], $found['no_parent'] );
		$omitted = max( 0, count( $all ) - self::MAX_HIDDEN_CANDIDATES );
		return array_slice( $all, 0, self::MAX_HIDDEN_CANDIDATES );
	}

	/** v1.12.0：wp-admin 底下不是頁面的檔案（admin.php 一定帶 page、另外兩個是處理請求的端點），新增規則不收。 */
	private const NOT_A_PAGE_FILES = [ 'admin.php', 'admin-ajax.php', 'admin-post.php' ];

	/**
	 * v1.12.0：「新增一個不在側欄上的頁面規則」收的頁面寫法 → 存進設定的 slug（跟擋網址時算的頁面一樣）；收不了回空字串。
	 * 設定頁的 JS（unlistedPageSlug()）用同一套規則先檢查，存檔時這裡再檢查一次。
	 *   - 前面的網站網址、/wp-admin/（網站裝在子目錄也一樣）、開頭的 ./ 與 / 拿掉；&amp; 還原；# 後面不看。
	 *   - admin.php?page=X 換成 X（只帶 page，沒有別的參數）。
	 *   - wp-admin 底下的檔名：小寫英文、數字、- _ 加 .php（大寫轉小寫；admin.php、admin-ajax.php、admin-post.php 不收）。
	 *     edit.php、post-new.php 可帶 ?post_type=X；edit-tags.php 可帶 ?taxonomy=X，再帶 &post_type=Y。post 是預設，不寫。
	 *   - 外掛頁的代稱：英文字母、數字、- _ . /，第一個字是英數字、- 或 _，不能有 ..、結尾不能是 /，最多 200 字。
	 *   - 其他寫法（帶別的參數、空白、其他符號）不收：擋網址時不看那些參數，存了也不會作用。
	 */
	public static function unlisted_page_slug( string $raw ): string {
		$s = trim( str_replace( '&amp;', '&', $raw ) );
		$s = (string) preg_replace( '#^https?://[^/?\#]*#i', '', $s );
		$s = (string) preg_replace( '/#.*$/s', '', $s );
		if ( 1 === preg_match( '#^(?:[^?]*/)?wp-admin/+(.*)$#is', $s, $m ) ) {
			$s = $m[1];
		}
		$s = (string) preg_replace( '#^(?:\./|/)+#', '', $s );
		if ( 1 === preg_match( '#^admin\.php\?page=([^&]+)$#i', $s, $m ) ) {
			$s = rawurldecode( $m[1] );
		}
		if ( 1 === preg_match( '/^[a-z0-9_\-]+\.php$/i', $s ) ) {
			$s = strtolower( $s );
			return in_array( $s, self::NOT_A_PAGE_FILES, true ) ? '' : $s;
		}
		if ( 1 === preg_match( '/^(edit|post-new)\.php\?post_type=([a-z0-9_\-]+)$/i', $s, $m ) ) {
			$type = strtolower( $m[2] );
			return strtolower( $m[1] ) . '.php' . ( 'post' === $type ? '' : '?post_type=' . $type );
		}
		if ( 1 === preg_match( '/^edit-tags\.php\?taxonomy=([a-z0-9_\-]+)(?:&post_type=([a-z0-9_\-]+))?$/i', $s, $m ) ) {
			return YSMenuRouter::taxonomy_page_key( strtolower( $m[1] ), strtolower( (string) ( $m[2] ?? '' ) ) );
		}
		if ( strlen( $s ) <= 200 && 1 === preg_match( '/^[A-Za-z0-9_\-][A-Za-z0-9_\-.\/]*$/', $s ) && false === strpos( $s, '..' ) && '/' !== substr( $s, -1 ) ) {
			return $s;
		}
		return '';
	}

	/**
	 * v1.11.0：這個頁面的「僅限本人」綁給的別的帳號：側欄看的（後面的列蓋前面，兩個分頁一起算）與直接開網址看的（第一列），
	 * 綁給 $user_id 以外的帳號就列出來（側欄的在前、不重複）；都沒有回空陣列。
	 *
	 * @param array<string,mixed> $config
	 * @param array<string,int>   $sidebar_map YSMenuRouter::sidebar_self_only_map()
	 * @return array<int,int>
	 */
	private static function bound_elsewhere( string $key, string $slug, array $config, array $sidebar_map, int $user_id ): array {
		$out  = [];
		$side = (int) ( $sidebar_map[ $key ] ?? 0 );
		if ( $side > 0 && $side !== $user_id ) {
			$out[] = $side;
		}
		$url = YSMenuRouter::url_self_only_uid( $slug, $config );
		if ( $url > 0 && $url !== $user_id && ! in_array( $url, $out, true ) ) {
			$out[] = $url;
		}
		return $out;
	}

	/**
	 * v1.11.0：綁給的帳號都已經不存在（刪掉的帳號、從別站匯入的 ID）。這種頁面誰都打不開（「僅限本人」優先於管理員），
	 * 「不在側欄上的頁面規則」那一區讓管理員移除；修改照樣不准。
	 *
	 * @param array<int,int> $uids bound_elsewhere()
	 */
	private static function bound_accounts_gone( array $uids ): bool {
		if ( [] === $uids ) {
			return false;
		}
		foreach ( $uids as $uid ) {
			if ( false !== get_userdata( (int) $uid ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * v1.11.0：設定頁「不在側欄上的頁面規則」那一區送來的修改與移除（unlisted：{ tab, changed:[ { key, roles, access, hide } ], deleted:[ key ] }）。
	 *   - 只動 tab 那個分頁裡同一個頁面（slug_key()）的列；同一個頁面有好幾列時一起改、一起刪。
	 *   - changed：只改誰看得到（roles／access：跟表格一樣，「只有這些角色」存成 roles）與隱藏；順序、名稱、顏色、開新分頁、
	 *     YS CART 的 visibility 等其他欄位不動。
	 *   - deleted：拿掉那個頁面的列。
	 *   - 「僅限本人」綁給別的帳號的頁面不動（設定頁也只讓看）；綁給的帳號都已經不存在的只准移除（bound_accounts_gone()）。
	 *     格式不對的部分略過。
	 *   - 這次表格送出或列出的頁面（$table_keys，table_keys()）不動：那些列以表格送來的為準（手寫的請求也一樣）。
	 *   - v1.12.0 added（[ { slug, level, parent, roles, access, hide } ]）：新增頁面規則，只收「全部選單」分頁（tab＝ys_cart）：主選單分頁
	 *     多一列頂層列，側欄就會改照設定的順序重排（沒用過主選單分頁的站原本照 WordPress 的順序）。頁面寫法照 unlisted_page_slug()；
	 *     沒有任何規則（角色、誰看得到、隱藏都沒有）的不收；同一個頁面只看第一筆；同一個頁面也在 deleted、changed 或表格裡的不收。
	 *     那個分頁已經有這個頁面的列時跟 changed 一樣改那幾列（綁給別人的照樣不動、不另外加），沒有才在最後加一列（不帶順序，不參與排序）。
	 *
	 * @param array<string,mixed> $config     已合併這次表格內容的設定。
	 * @param array<string,mixed> $slice
	 * @param array<string,bool>  $table_keys table_keys()
	 * @return array<string,mixed>
	 */
	private static function apply_unlisted_edits( array $config, array $slice, int $user_id, array $table_keys = [] ): array {
		$tab = 'ys_cart' === ( $slice['tab'] ?? null ) ? 'ys_cart' : 'wp_native';
		// v1.12.0：「全部選單」分頁還沒有任何列時，新增（added）照樣收（真的有要加的才建清單）；其他情況照舊什麼都不做。
		$no_items = ! is_array( $config[ $tab ]['items'] ?? null );
		if ( $no_items && ( 'ys_cart' !== $tab || ! is_array( $slice['added'] ?? null ) || [] === $slice['added'] ) ) {
			return $config;
		}

		// 筆數上限（MAX_UNLISTED）在 save_menu_config() 開頭整批檢查過，這裡不再截斷。
		$deleted = [];
		foreach ( is_array( $slice['deleted'] ?? null ) ? $slice['deleted'] : [] as $slug ) {
			$key = is_string( $slug ) ? YSMenuRouter::slug_key( $slug ) : '';
			if ( '' !== $key && ! isset( $table_keys[ $key ] ) ) {
				$deleted[ $key ] = true;
			}
		}
		$changed = [];
		foreach ( is_array( $slice['changed'] ?? null ) ? $slice['changed'] : [] as $edit ) {
			$key = is_array( $edit ) && is_string( $edit['key'] ?? null ) ? YSMenuRouter::slug_key( $edit['key'] ) : '';
			if ( '' === $key || isset( $deleted[ $key ] ) || isset( $table_keys[ $key ] ) ) {
				continue;
			}
			$roles = [];
			foreach ( is_array( $edit['roles'] ?? null ) ? $edit['roles'] : [] as $role ) {
				$role = is_string( $role ) ? sanitize_key( $role ) : '';
				if ( '' !== $role && ! in_array( $role, $roles, true ) ) {
					$roles[] = $role;
				}
			}
			// 跟表格的列同一套：清理過的 access 等於「只有這些角色」而且這一列沒有角色時，改存 roles。
			$rules           = self::with_row_extras( [ 'roles' => $roles ], [ 'access' => $edit['access'] ?? null ] );
			$changed[ $key ] = [
				'roles'     => $rules['roles'],
				'access'    => $rules['access'] ?? null,
				'hide'      => ! empty( $edit['hide'] ),
				// v1.12.0：按了「移除」的移轉來的限制（access_also）；沒按就照原樣留著。逐條移除只拿掉代號對到的那幾條。
				'drop_also' => true === ( $edit['remove_access_also'] ?? null ),
				'drop_ids'  => self::access_also_remove_ids( $edit['remove_access_also_ids'] ?? null ),
			];
		}
		$added = [];
		if ( 'ys_cart' === $tab ) {
			foreach ( is_array( $slice['added'] ?? null ) ? $slice['added'] : [] as $add ) {
				$slug = is_array( $add ) && is_string( $add['slug'] ?? null ) ? self::unlisted_page_slug( $add['slug'] ) : '';
				$key  = '' !== $slug ? YSMenuRouter::slug_key( $slug ) : '';
				if ( '' === $key || isset( $added[ $key ] ) || isset( $deleted[ $key ] ) || isset( $changed[ $key ] ) || isset( $table_keys[ $key ] ) ) {
					continue;
				}
				$parent = is_string( $add['parent'] ?? null ) ? trim( $add['parent'] ) : '';
				$is_sub = 'sub' === ( $add['level'] ?? null ) && '' !== $parent;
				// 跟表格的列同一套清理（sanitize_ys_cart_items()：角色、誰看得到、隱藏；沒帶順序就不存順序）。
				$rows = self::sanitize_ys_cart_items(
					[
						[
							'slug'        => $slug,
							'level'       => $is_sub ? 'sub' : 'top',
							'parent_slug' => $is_sub ? $parent : '',
							'roles'       => array_values( array_filter( is_array( $add['roles'] ?? null ) ? $add['roles'] : [], 'is_string' ) ),
							'access'      => $add['access'] ?? null,
							'hide'        => ! empty( $add['hide'] ),
						],
					]
				);
				$row = $rows[0] ?? null;
				if ( ! is_array( $row ) || ( [] === $row['roles'] && empty( $row['hide'] ) && ! isset( $row['access'] ) ) ) {
					continue;
				}
				$added[ $key ] = $row;
			}
		}
		if ( [] === $deleted && [] === $changed && [] === $added ) {
			return $config;
		}
		if ( $no_items ) {
			$config[ $tab ]          = is_array( $config[ $tab ] ?? null ) ? $config[ $tab ] : [];
			$config[ $tab ]['items'] = [];
		}

		$sidebar_map = YSMenuRouter::sidebar_self_only_map( $config );
		$out         = [];
		$had_rows    = []; // v1.12.0：added 裡已經有列的頁面（照 changed 改，不另外加）。
		foreach ( $config[ $tab ]['items'] as $row ) {
			$key = is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ? YSMenuRouter::slug_key( $row['slug'] ) : '';
			if ( '' === $key || ( ! isset( $deleted[ $key ] ) && ! isset( $changed[ $key ] ) && ! isset( $added[ $key ] ) ) ) {
				$out[] = $row;
				continue;
			}
			if ( isset( $added[ $key ] ) ) {
				$had_rows[ $key ] = true;
			}
			// 綁給別的帳號的頁面不動；綁給的帳號都已經不存在時只准移除（改照樣不准）。
			$bound = self::bound_elsewhere( $key, (string) $row['slug'], $config, $sidebar_map, $user_id );
			if ( [] !== $bound && ! ( isset( $deleted[ $key ] ) && self::bound_accounts_gone( $bound ) ) ) {
				$out[] = $row;
				continue;
			}
			if ( isset( $deleted[ $key ] ) ) {
				continue;
			}
			$edit         = $changed[ $key ] ?? [
				'roles'  => $added[ $key ]['roles'],
				'access' => $added[ $key ]['access'] ?? null,
				'hide'   => ! empty( $added[ $key ]['hide'] ),
			];
			$row['roles'] = $edit['roles'];
			$row['hide']  = $edit['hide'];
			unset( $row['access'] );
			if ( null !== $edit['access'] ) {
				$row['access'] = $edit['access'];
			}
			if ( ! empty( $edit['drop_also'] ) ) {
				unset( $row['access_also'] );
			} elseif ( ! empty( $edit['drop_ids'] ) ) {
				$row = self::without_access_also_ids( $row, $edit['drop_ids'] );
			}
			$out[] = $row;
		}
		foreach ( $added as $key => $row ) {
			if ( ! isset( $had_rows[ $key ] ) ) {
				$out[] = $row;
			}
		}
		$config[ $tab ]['items'] = $out;
		return $config;
	}

	/**
	 * v1.11.0：這次存檔表格送出或列出的頁面：unlisted 那個分頁的 rendered_slugs 與 items 的 slug（slug_key() 後）。
	 * apply_unlisted_edits() 不動這些頁面。
	 *
	 * @param array<string,mixed> $payload
	 * @param array<string,mixed> $slice unlisted
	 * @return array<string,bool>
	 */
	private static function table_keys( array $payload, array $slice ): array {
		$tab   = 'ys_cart' === ( $slice['tab'] ?? null ) ? 'ys_cart' : 'wp_native';
		$table = is_array( $payload[ $tab ] ?? null ) ? $payload[ $tab ] : [];
		$slugs = is_array( $table['rendered_slugs'] ?? null ) ? $table['rendered_slugs'] : [];
		foreach ( is_array( $table['items'] ?? null ) ? $table['items'] : [] as $row ) {
			if ( is_array( $row ) ) {
				$slugs[] = $row['slug'] ?? null;
			}
		}
		$out = [];
		foreach ( $slugs as $slug ) {
			$key = is_string( $slug ) ? YSMenuRouter::slug_key( $slug ) : '';
			if ( '' !== $key ) {
				$out[ $key ] = true;
			}
		}
		return $out;
	}

	/**
	 * v1.3.0：「複製到主選單」的清單——同 merge_unrendered_items 的做法，頁面上沒列出的複製項原樣保留。
	 *
	 * 「全部選單」分頁列出全部複製項；「主選單（頂層）」分頁只列出目前登入者側欄裡有的複製項
	 * （原子選單暫時不在、設了僅限本人給別人的不會列出）。以複製項的選單代稱（copy_menu_key）比對。
	 *
	 * @param array<int, array{slug:string,parent_slug:string}> $submitted 這次送出的複製項（已清理）。
	 * @param array<int, array{slug:string,parent_slug:string}> $stored    目前已存的複製項（已清理）。
	 * @param mixed                                             $rendered  頁面載入時列出的複製項；沒帶就整份取代。
	 * @return array<int, array{slug:string,parent_slug:string}>
	 */
	private static function merge_unrendered_copies( array $submitted, array $stored, $rendered ): array {
		if ( ! is_array( $rendered ) ) {
			return $submitted;
		}

		// v1.5.1：選單代稱也以鍵比（同 merge_unrendered_items()）。
		$known = [];
		foreach ( array_merge( self::sanitize_top_copies( $rendered ), $submitted ) as $row ) {
			$known[ YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( $row['slug'], $row['parent_slug'] ) ) ] = true;
		}
		foreach ( $stored as $row ) {
			if ( ! isset( $known[ YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( $row['slug'], $row['parent_slug'] ) ) ] ) ) {
				$submitted[] = $row;
			}
		}

		return self::sanitize_top_copies( $submitted );
	}

	/**
	 * v1.3.0：刪掉的複製項，它在「主選單（頂層）」分頁的設定列一併拿掉（重新複製時從預設值開始）。
	 *
	 * @param array<int, mixed>                                 $native_items wp_native.items[]
	 * @param array<int, array{slug:string,parent_slug:string}> $before       儲存前的複製項。
	 * @param array<int, array{slug:string,parent_slug:string}> $after        儲存後的複製項。
	 * @param array<int, mixed>                                 $source       v1.11.2：找被刪複製項原本位置用的列（drop_dangling_anchors()）。
	 * @return array<int, mixed>
	 */
	private static function drop_removed_copy_rows( array $native_items, array $before, array $after, array $source = [] ): array {
		// v1.5.1：以鍵比（同 merge_unrendered_items()）。
		$kept = [];
		foreach ( $after as $row ) {
			$kept[ YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( $row['slug'], $row['parent_slug'] ) ) ] = true;
		}
		$removed = [];
		foreach ( $before as $row ) {
			$key = YSMenuRouter::slug_key( YSMenuRouter::copy_menu_key( $row['slug'], $row['parent_slug'] ) );
			if ( '' !== $key && ! isset( $kept[ $key ] ) ) {
				$removed[ $key ] = true;
			}
		}
		if ( empty( $removed ) ) {
			return $native_items;
		}

		return self::drop_dangling_anchors(
			array_values(
				array_filter(
					$native_items,
					static function ( $row ) use ( $removed ): bool {
						return ! ( is_array( $row ) && empty( $row['separator'] ) && isset( $removed[ YSMenuRouter::slug_key( (string) ( $row['slug'] ?? '' ) ) ] ) );
					}
				)
			),
			$removed,
			array_merge( $source, $native_items )
		);
	}

	/**
	 * v1.11.2：錨點（after）指向這次拿掉的複製／已移到主選單項目的列，改接到被拿掉的項目原本的位置：
	 * 它有 after 就接它的 after（它的 after 也被拿掉時沿著往前找）；它照順序排的，拿掉 after、改用它的順序。
	 * 1.11.2 起沒移動的列保留原本的 after（keep_unmoved_anchors()、merge_top_rows()），錨點被刪掉時不能留著指向不存在的項目；
	 * 只拿掉 after 的話，在「全部選單」分頁建的列順序是 0，會跳到側欄最前面。
	 *
	 * @param array<int, mixed>  $native_items wp_native 列。
	 * @param array<string,bool> $removed      這次拿掉的鍵（YSMenuRouter::slug_key()）。
	 * @param array<int, mixed>  $source       找被拿掉的項目原本位置用的列（同一個鍵有好幾列時照最後一列，跟設定頁一樣）。
	 * @return array<int, mixed>
	 */
	private static function drop_dangling_anchors( array $native_items, array $removed, array $source ): array {
		if ( [] === $removed ) {
			return $native_items;
		}
		$pos = [];
		foreach ( $source as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ) {
				$key = YSMenuRouter::slug_key( $row['slug'] );
				if ( isset( $removed[ $key ] ) ) {
					$pos[ $key ] = [
						'after' => isset( $row['after'] ) && is_string( $row['after'] ) ? $row['after'] : null,
						'order' => array_key_exists( 'order', $row ) && is_numeric( $row['order'] ) ? (int) $row['order'] : null,
					];
				}
			}
		}
		foreach ( $native_items as $i => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['after'] ) || ! is_string( $row['after'] ) || '' === $row['after']
				|| ! isset( $removed[ YSMenuRouter::slug_key( $row['after'] ) ] ) ) {
				continue;
			}
			$after = $row['after'];
			$order = null;
			for ( $hop = 0; $hop < self::MAX_ROWS && '' !== $after && isset( $removed[ YSMenuRouter::slug_key( $after ) ] ); ++$hop ) {
				$p = $pos[ YSMenuRouter::slug_key( $after ) ] ?? null;
				if ( null === $p || null === $p['after'] ) {
					$order = null === $p ? null : $p['order'];
					$after = null;
					break;
				}
				$after = $p['after'];
			}
			if ( null !== $after && ( '' === $after || ! isset( $removed[ YSMenuRouter::slug_key( $after ) ] ) ) ) {
				$native_items[ $i ]['after'] = $after;
				continue;
			}
			unset( $native_items[ $i ]['after'] );
			if ( null !== $order ) {
				$native_items[ $i ]['order'] = $order;
			}
		}
		return $native_items;
	}

	/**
	 * v1.3.0：Sanitize「複製到主選單」清單（top_copies.items[]）。
	 *
	 * 每一筆只存來源：{ slug, parent_slug }（&amp; 還原成 &，與側欄比對時一致）。同一個子選單只留
	 * 第一筆（選單代稱相同即視為同一個，與 Admin Menu Editor 頂層連結不得重複的規則一致）；
	 * 代稱組不出安全連結的（含引號、角括號、空白）丟掉；最多 MAX_TOP_COPIES 筆。
	 *
	 * @param array<int, mixed> $raw
	 * @return array<int, array{slug:string,parent_slug:string}>
	 */
	public static function sanitize_top_copies( array $raw ): array {
		$out  = [];
		$seen = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$slug   = isset( $row['slug'] ) && is_scalar( $row['slug'] ) ? wp_specialchars_decode( sanitize_text_field( (string) $row['slug'] ) ) : '';
			$parent = isset( $row['parent_slug'] ) && is_scalar( $row['parent_slug'] ) ? wp_specialchars_decode( sanitize_text_field( (string) $row['parent_slug'] ) ) : '';
			$key    = YSMenuRouter::copy_menu_key( $slug, $parent );
			// v1.5.1：同一個複製項以鍵判斷（YSMenuRouter::slug_key()）。
			if ( '' === $key || isset( $seen[ YSMenuRouter::slug_key( $key ) ] ) ) {
				continue;
			}
			$seen[ YSMenuRouter::slug_key( $key ) ] = true;
			$out[]        = [
				'slug'        => $slug,
				'parent_slug' => $parent,
			];
			if ( count( $out ) >= self::MAX_TOP_COPIES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * GET /admin/permissions/menu-enumeration
	 *
	 * 回傳所有可被「管理」的 menu slug。
	 *
	 * 為了確保 $menu 已 populate，先檢查；空就 require admin/menu.php 並
	 * 主動 do_action( 'admin_menu' )，避免 REST 請求時拿到空陣列。
	 *
	 * v1.11.1：其他外掛在 admin_menu 丟出例外或 PHP 錯誤時回 500（code ys_admin_menu_enumeration_failed，error 寫出錯誤類別、
	 * 訊息與檔案位置），不列出只建了一半的選單；在 admin_menu 直接結束請求時，請求結束時補送 500（code
	 * ys_admin_menu_enumeration_interrupted）。以前前者整個請求致命錯誤、後者回 200 空白。
	 */
	public static function enumerate_menus( \WP_REST_Request $request ): \WP_REST_Response {
		// v1.12.0：這次請求也記選單（YSMenuRouter::want_menu_snapshot()）：admin_menu 由下面觸發時，本外掛在 admin_menu 的最後記快照；
		// admin_menu 這次請求已經跑過（沒有觸發）或沒記到時，照現在的側欄記一次。回應多 hidden_pages：登記過、不在側欄上、
		// 也還沒有規則的頁（hidden_page_candidates()；REST 沒有畫面輸出，列得到的是沒有上層選單的頁），超過上限的個數在 hidden_pages_omitted。
		// admin_menu 在這個請求裡早就跑過（不是這裡觸發的）時，本外掛的規則可能已經從側欄拿掉一些選單，又沒記到套用規則之前的頂層，
		// 分不出「沒有上層選單」與「上層被規則藏起來」，這時 hidden_pages 回空的，不用猜的。
		YSMenuRouter::want_menu_snapshot();
		self::$fired_admin_menu = false;
		$failure                = self::ensure_admin_menu_populated();
		if ( null !== $failure ) {
			// v1.11.1：其他外掛在 admin_menu 出錯，選單只建了一半，不列出（也不記快照）。
			return new \WP_REST_Response(
				[
					'success' => false,
					'code'    => self::ENUMERATION_FAILED,
					'error'   => $failure,
				],
				500
			);
		}
		$late = false;
		if ( ! self::$fired_admin_menu || empty( YSMenuRouter::menu_snapshot()['taken'] ) ) {
			$late = function_exists( 'did_action' ) && did_action( 'admin_menu' ) > 0;
			YSMenuRouter::remember_menu_snapshot();
		}
		$native  = self::get_all_admin_menu_items();
		$cart    = self::get_all_ys_cart_endpoints();
		$listed  = array_merge( array_column( $native, 'slug' ), array_column( $cart, 'slug' ) );
		$omitted = 0;
		$hidden  = $late ? [] : self::hidden_page_candidates( YSSettingsInUse::stored_config(), $listed, get_current_user_id(), YSMenuRouter::menu_snapshot(), $omitted );

		return new \WP_REST_Response(
			[
				'success'              => true,
				'wp_native_top'        => $native,
				'ys_cart_endpoints'    => $cart,
				'hidden_pages'         => $hidden,
				'hidden_pages_omitted' => $omitted,
			],
			200
		);
	}

	/**
	 * 嘗試確保全域 $menu / $submenu 已載入
	 *
	 * REST API 預設不載入 wp-admin context，$menu 通常為空。
	 * 我們需要動態列舉 sidebar 內容，所以主動 trigger admin_menu hook。
	 *
	 * v1.12.0：這一次有觸發而且跑完 admin_menu 時，self::$fired_admin_menu 設為 true（enumerate_menus() 判斷快照用）。
	 *
	 * v1.11.1：觸發前先載入 wp-admin/includes/admin.php。以前只載入 plugin.php，其他外掛在 admin_menu 用到後台其他函式檔的函式時
	 * （例：Simple History 5.36.0 的隱私設定頁呼叫 template.php 的 add_settings_section()）整個請求致命錯誤。
	 *
	 * @param string $for v1.12.0：哪一個 REST 要觸發（self::FIRING_FOR_ENUMERATION／FIRING_FOR_PREVIEW），錯誤說明照它寫動作。
	 * @return string|null 其他外掛在 admin_menu 丟出例外或錯誤時的說明（呼叫端回 500）；沒出錯、或這次不用觸發時是 null。
	 */
	private static function ensure_admin_menu_populated( string $for = self::FIRING_FOR_ENUMERATION ): ?string {
		global $menu;

		if ( ! empty( $menu ) ) {
			return null;
		}

		// v1.11.1：WordPress 後台在觸發 admin_menu 之前載入的函式檔（wp-admin/admin.php 經 wp-admin/includes/admin.php，
		// admin-ajax.php、admin-post.php 也載入這一支）：plugin.php 的 add_menu_page()、template.php 的 add_settings_section()、
		// misc.php、screen.php…，以及 admin-filters.php 的後台 hook。這時還沒定義 WP_ADMIN，admin.php 會順便載入後台翻譯
		//（WordPress 從後台頁面以外的地方載入它時的做法）。
		require_once ABSPATH . 'wp-admin/includes/admin.php';

		if ( ! defined( 'WP_ADMIN' ) ) {
			define( 'WP_ADMIN', true );
		}

		// 觸發所有 plugin 的 admin_menu hook（這是 $menu populate 的關鍵）
		// 注意：do_action 之後 $menu 和 $submenu 才會由各 plugin 的 add_menu_page() 建立
		if ( did_action( 'admin_menu' ) === 0 ) {
			return self::fire_admin_menu( $for );
		}
		return null;
	}

	/**
	 * v1.12.0：錯誤說明與錯誤紀錄裡的動作：[ 動作, 沒做成的事 ]。列舉是「列出選單」「沒有列出選單」（跟 1.11.1 一字不差），
	 * 試算是「以某位使用者試算」「沒有試算」（畫面上會顯示成「試算失敗：…」）。
	 *
	 * @return array{0:string,1:string}
	 */
	private static function firing_words( string $for ): array {
		return self::FIRING_FOR_PREVIEW === $for ? [ '以某位使用者試算', '沒有試算' ] : [ '列出選單', '沒有列出選單' ];
	}

	/**
	 * v1.11.1：觸發 _admin_menu、admin_menu，其他外掛在裡面出錯時不讓列舉整個壞掉。
	 *
	 * - 丟出例外或 PHP 錯誤（\Throwable，例：呼叫不存在的函式）：還原 current_filter() 的堆疊、寫一筆 error_log、回傳說明。
	 *   admin_menu 後面還沒跑的 callback 不會再跑，選單只建了一半，所以呼叫端不列出選單。
	 * - 在裡面直接結束請求（exit／die；例：LoginPress 6.2.5 的 LoginPress_Customizer::menu_url() 在沒有 $submenu['index.php']
	 *   時 exit）：請求結束時由 shutdown_after_interrupted_menu() 補送 500 與說明。
	 *
	 * @param string $for v1.12.0：哪一個 REST 要觸發（錯誤說明照它寫動作；請求在觸發期間結束時關機檢查也照它寫）。
	 * @return string|null 出錯時的說明；沒出錯是 null。
	 */
	private static function fire_admin_menu( string $for ): ?string {
		global $wp_current_filter;

		self::$firing_for        = $for;
		$depth                   = is_array( $wp_current_filter ) ? count( $wp_current_filter ) : 0;
		$ob_level                = ob_get_level();
		self::$buffered_before   = self::buffered_bytes();
		// 請求結束時（物件快取可能已經關掉）才要用的編碼，先在這裡取好。
		self::$charset           = (string) get_option( 'blog_charset' );
		self::$firing_admin_menu = true;
		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			register_shutdown_function( [ self::class, 'shutdown_after_interrupted_menu' ] );
		}

		try {
			do_action( '_admin_menu' );
			do_action( 'admin_menu' );
			self::$fired_admin_menu = true;
		} catch ( \Throwable $e ) {
			// do_action() 在 callback 出錯時來不及把 hook 名稱從堆疊拿掉，之後 current_filter()、doing_action() 會答錯。
			if ( is_array( $wp_current_filter ) && count( $wp_current_filter ) > $depth ) {
				array_splice( $wp_current_filter, $depth );
			}
			// callback 開了輸出緩衝、印了半截才出錯時，那一截不能接在 REST 的 JSON 前面。
			while ( ob_get_level() > $ob_level ) {
				$level = ob_get_level();
				$flags = (int) ( ob_get_status()['flags'] ?? 0 );
				if ( 0 === ( $flags & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
					// 開的人不准移除的緩衝：能清內容就清，留著那一層（不然會一直移除失敗、停不下來）。
					if ( 0 !== ( $flags & PHP_OUTPUT_HANDLER_CLEANABLE ) ) {
						ob_clean();
					}
					break;
				}
				if ( ! ob_end_clean() || ob_get_level() >= $level ) {
					break;
				}
			}
			$class = self::readable_class( get_class( $e ) );
			$words = self::firing_words( $for );
			\YangSheep\AdminMenu\YSErrorLog::write( sprintf( '[YS Admin Menu] %1$s時其他外掛在 admin_menu 出錯：%2$s: %3$s in %4$s:%5$d', $words[0], $class, str_replace( "\0", '\0', $e->getMessage() ), $e->getFile(), $e->getLine() ) ); // 取代原本的致命錯誤紀錄。
			return sprintf(
				'%1$s時，其他外掛在後台選單（admin_menu）階段出錯，這次%2$s。錯誤：%3$s：%4$s（%5$s:%6$d）',
				$words[0],
				$words[1],
				$class,
				self::strip_site_paths( wp_strip_all_tags( $e->getMessage() ) ),
				self::site_relative_path( $e->getFile() ),
				$e->getLine()
			);
		} finally {
			self::$firing_admin_menu = false;
		}
		return null;
	}

	/**
	 * v1.11.1：請求結束時的檢查。只在列舉觸發 admin_menu 的期間請求就結束了（其他外掛在 admin_menu 裡 exit／die）才動作：
	 * 這時 REST 回應還沒送出，原本會是 200 的空白，改送 500 與 JSON 說明（寫出當時在跑的 callback）。
	 * 標頭已經送出、callback 自己已經輸出東西（例：wp_die() 送出的 JSON 錯誤），或是 PHP 致命錯誤（交給 WordPress 的致命錯誤處理）時不動。
	 * v1.12.0：「以某位使用者試算」有串聯列時也觸發 admin_menu，同一個檢查，說明寫的是試算（firing_words()）。
	 */
	public static function shutdown_after_interrupted_menu(): void {
		if ( ! self::$firing_admin_menu ) {
			return;
		}
		self::$firing_admin_menu = false;

		$last = error_get_last();
		if ( is_array( $last ) && in_array( (int) ( $last['type'] ?? 0 ), [ E_ERROR, E_PARSE, E_USER_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR ], true ) ) {
			return;
		}
		if ( headers_sent() || self::buffered_bytes() > self::$buffered_before ) {
			return;
		}

		$words   = self::firing_words( self::$firing_for );
		$running = self::running_menu_callbacks( 10 );
		$message = $words[0] . '時，其他外掛在後台選單（admin_menu）階段直接結束了這次請求，' . $words[1] . '。'
			. ( '' === $running ? '' : '當時在跑的是 ' . $running . '。' );
		$all     = self::running_menu_callbacks( 0 );
		\YangSheep\AdminMenu\YSErrorLog::write( '[YS Admin Menu] ' . $words[0] . '時其他外掛在 admin_menu 結束了請求' . ( '' === $all ? '' : '：' . $all ) ); // 補一筆紀錄（列出全部），方便查是哪個外掛。

		header_remove( 'Location' );
		status_header( 500 );
		header( 'Content-Type: application/json; charset=' . ( '' === self::$charset ? 'UTF-8' : self::$charset ) );
		echo wp_json_encode( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON 回應。
			[
				'success' => false,
				'code'    => self::ENUMERATION_INTERRUPTED,
				'error'   => $message,
			]
		);
	}

	/**
	 * v1.11.1：請求結束時 _admin_menu／admin_menu 正在跑的那個優先順序上的 callback（WordPress 的 WP_Hook 記著目前的優先順序），
	 * 例：「admin_menu 優先順序 10 的其中一個：…、LoginPress_Customizer::menu_url、…」。找不到時是空字串。
	 *
	 * @param int $limit 最多列幾個（其餘寫「另有 N 個沒列出」）；0 是全部列出。
	 */
	private static function running_menu_callbacks( int $limit ): string {
		global $wp_filter;

		foreach ( [ 'admin_menu', '_admin_menu' ] as $tag ) {
			$hook = $wp_filter[ $tag ] ?? null;
			if ( ! is_object( $hook ) || ! method_exists( $hook, 'current_priority' ) || ! isset( $hook->callbacks ) || ! is_array( $hook->callbacks ) ) {
				continue;
			}
			$priority = $hook->current_priority();
			if ( false === $priority || empty( $hook->callbacks[ $priority ] ) || ! is_array( $hook->callbacks[ $priority ] ) ) {
				continue;
			}
			$names = [];
			foreach ( $hook->callbacks[ $priority ] as $entry ) {
				$name = self::callback_name( is_array( $entry ) ? ( $entry['function'] ?? null ) : null );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			if ( [] !== $names ) {
				// WP_Hook 只記得目前跑到哪個優先順序，不記得是那個優先順序上的第幾個，所以列出同一個優先順序上的全部（回應最多 10 個）。
				$shown = $limit > 0 ? array_slice( $names, 0, $limit ) : $names;
				return sprintf(
					'%1$s 優先順序 %2$s 的其中一個：%3$s%4$s',
					$tag,
					(string) $priority,
					implode( '、', $shown ),
					count( $names ) > count( $shown ) ? '（另有 ' . ( count( $names ) - count( $shown ) ) . ' 個沒列出）' : ''
				);
			}
		}
		return '';
	}

	/**
	 * v1.11.1：callback 的名稱（函式名、類別::方法；匿名函式寫出定義它的檔案與行號）。
	 *
	 * @param mixed $callback
	 */
	private static function callback_name( $callback ): string {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
			return ( is_object( $callback[0] ) ? self::readable_class( get_class( $callback[0] ) ) : (string) $callback[0] ) . '::' . $callback[1];
		}
		if ( $callback instanceof \Closure ) {
			try {
				$ref = new \ReflectionFunction( $callback );
				return '匿名函式（' . self::site_relative_path( (string) $ref->getFileName() ) . ':' . $ref->getStartLine() . '）';
			} catch ( \Throwable $e ) {
				return '匿名函式';
			}
		}
		return is_object( $callback ) ? self::readable_class( get_class( $callback ) ) . '::__invoke' : '';
	}

	/**
	 * v1.11.1：類別名稱。匿名類別的名稱是「父類別@anonymous」加 NUL 與定義它的絕對路徑，只留 NUL 前面那一段。
	 */
	private static function readable_class( string $class ): string {
		$cut = strpos( $class, "\0" );
		return false === $cut ? $class : substr( $class, 0, $cut );
	}

	/**
	 * v1.11.1：網站根目錄（ABSPATH）與 wp-content（WP_CONTENT_DIR）底下的檔案依序要試的路徑前綴，和換成的相對寫法。
	 *
	 * @return array<int,array{0:string,1:string}> [ 前綴（結尾是 /）, 換成 ]
	 */
	private static function site_path_prefixes(): array {
		$prefixes = [ [ rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/', '' ] ];
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$content = rtrim( str_replace( '\\', '/', (string) WP_CONTENT_DIR ), '/' );
			// wp-content 不在網站根目錄底下的站（例：Bedrock）。
			$prefixes[] = [ $content . '/', basename( $content ) . '/' ];
		}
		return array_values( array_filter( $prefixes, static fn( array $p ): bool => '/' !== $p[0] ) );
	}

	/** v1.11.1：檔案位置寫成相對網站根目錄的路徑（wp-content 在別處時從 wp-content 寫起）；都不在底下時只寫檔名。 */
	private static function site_relative_path( string $file ): string {
		$file = str_replace( '\\', '/', $file );
		foreach ( self::site_path_prefixes() as [ $prefix, $label ] ) {
			if ( 0 === strpos( $file, $prefix ) ) {
				return $label . substr( $file, strlen( $prefix ) );
			}
		}
		return basename( $file );
	}

	/**
	 * v1.11.1：訊息裡自帶的、網站目錄底下的絕對路徑（例：PHP 的 TypeError「called in …」）換成相對寫法，並拿掉 NUL。
	 * 只換路徑開頭的地方（前面不是英數、點、連字號、斜線或冒號），網址裡剛好有同一段時不換；Windows 的磁碟代號不分大小寫。
	 * v1.12.0：PHP 8.4 起匿名函式的名稱寫成「{closure:<檔案絕對路徑>:<行號>}」，緊接在「{closure:」後面的也換。
	 * 其他冒號後面（網址的 scheme、Windows 磁碟代號）照舊不換。
	 */
	private static function strip_site_paths( string $text ): string {
		$text = str_replace( "\0", '', $text );
		foreach ( self::site_path_prefixes() as [ $prefix, $label ] ) {
			foreach ( [ $prefix, str_replace( '/', '\\', $prefix ) ] as $variant ) {
				$quoted = preg_quote( $variant, '#' );
				if ( 1 === preg_match( '/^[A-Za-z]:/', $variant ) ) {
					$quoted = '[' . strtoupper( $variant[0] ) . strtolower( $variant[0] ) . ']' . substr( $quoted, 1 );
				}
				$text = (string) preg_replace_callback(
					'#(?:(?<=\{closure:)|(?<![A-Za-z0-9._:/\\\\-]))' . $quoted . '#',
					static fn(): string => $label,
					$text
				);
			}
		}
		return $text;
	}

	/** v1.11.1：各層輸出緩衝目前的位元組數加總。 */
	private static function buffered_bytes(): int {
		$total = 0;
		foreach ( ob_get_status( true ) as $level ) {
			$total += (int) ( $level['buffer_used'] ?? 0 );
		}
		return $total;
	}

	/**
	 * 列舉 sidebar 中所有 top-level menu
	 *
	 * 來源 = WP 全域 $menu。包含 WP-core（文章/媒體/...）+
	 * 所有 plugin 註冊的 top-level（YS CART 自家 + 第三方）。
	 *
	 * 跳過 separator（slug 'separator1'/'separator2' 等）— 但保留在 sidebar
	 * 視覺上有意義的真實 menu items，使 admin 能完整管理。
	 *
	 * v1.12.6：$with_labels＝連本外掛的分組標籤也列在它的位置（label＝true，設定頁「主選單（頂層）」分頁的表格照左側選單列時用）。
	 *
	 * @return array<int, array{slug:string,title:string,icon:string,position:mixed}>
	 */
	/**
	 * v1.7.0：列舉用的側欄：目前帳號的側欄，加上這次被「誰看得到」拿掉的項目（標 access_hidden）。設定頁要列得出來，
	 * 管理員把自己排除之後才改得回去；它們接在最後面（表格照已存的順序排）。
	 *
	 * @return array{0:array<int|string,mixed>,1:array<string,mixed>}
	 */
	private static function listing_menus(): array {
		global $menu, $submenu;
		$m      = is_array( $menu ) ? array_values( $menu ) : []; // v1.13.0：重新編號，別的外掛登記在最大的位置時才加得進去。
		$s      = is_array( $submenu ) ? $submenu : [];
		$hidden = YSMenuRouter::access_hidden_items();
		foreach ( $hidden['top'] as $item ) {
			$item['ys_access_hidden'] = true;
			$m[]                      = $item;
		}
		foreach ( $hidden['sub'] as $parent => $rows ) {
			$s[ $parent ] = array_values( (array) ( $s[ $parent ] ?? [] ) );
			foreach ( $rows as $row ) {
				$row['ys_access_hidden'] = true;
				$s[ $parent ][]          = $row;
			}
		}
		return [ $m, $s ];
	}

	public static function get_all_admin_menu_items( bool $with_labels = false ): array {
		[ $menu ] = self::listing_menus();

		if ( empty( $menu ) ) {
			return [];
		}

		$out = [];
		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			if ( '' === $slug ) {
				continue;
			}
			// 跳過 WP 自動產生的 separator slug
			// （形如 'separator1' / 'separator2' / 'separator-last'）
			if ( 0 === strpos( $slug, 'separator' ) ) {
				continue;
			}
			// 跳過 wp-menu-separator class（保險）
			$classes = isset( $item[4] ) ? (string) $item[4] : '';
			if ( false !== strpos( $classes, 'wp-menu-separator' ) ) {
				continue;
			}
			// 跳過本外掛注入的分組標籤（帶標題的分隔列），避免被當成真實選單重複列出
			if ( 0 === strpos( $slug, 'ys-ec-sep-' ) || false !== strpos( $classes, 'ys-am-section-label' ) ) {
				if ( $with_labels ) {
					$out[] = [ 'slug' => $slug, 'title' => wp_strip_all_tags( (string) ( $item[0] ?? '' ) ), 'label' => true ];
				}
				continue;
			}

			$out[] = [
				'slug'     => $slug,
				'title'    => YSMenuRouter::plain_title( $item[0] ?? '' ),
				'icon'     => (string) ( $item[6] ?? '' ),
				'position' => $item[5] ?? '',
				'cap'      => (string) ( $item[1] ?? '' ), // v1.7.0：以某位使用者試算時一起看 WordPress 權限。
			] + ( empty( $item['ys_access_hidden'] ) ? [] : [ 'access_hidden' => true ] )
				// v1.7.0：本外掛加的自訂連結（YSMenuRouter::insert_custom_items()），設定頁畫成自訂連結列。
				+ ( false !== strpos( $classes, 'ys-am-custom' ) ? [ 'custom' => true ] : [] );
		}

		return $out;
	}

	/**
	 * 列舉 YS CART 自家 top-level 與所有 sub-pages
	 *
	 * 來源 = WP 全域 $menu + $submenu。先過 white-list（ys-ec-* + ys-cart-platform），
	 * 再用 $submenu[ slug ] 把每個 top-level 對應的 sub-page 接在後面，
	 * level 標記 'top' / 'sub'，parent_slug 標出層級關係。
	 *
	 * @return array<int, array{slug:string,title:string,level:string,parent_slug:?string,shown_under?:string}>
	 */
	public static function get_all_ys_cart_endpoints(): array {
		[ $menu, $submenu ] = self::listing_menus(); // v1.7.0：含這次被「誰看得到」拿掉的項目。

		$out = [];
		if ( empty( $menu ) ) {
			return $out;
		}
		$moved = [];
		foreach ( YSMenuRouter::shown_elsewhere() as $move ) {
			$moved[ $move['to'] ][ $move['link'] ] = $move;
		}

		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			if ( '' === $slug ) {
				continue;
			}
			// 跳過 WP 自動產生的 separator（不可被管理）
			if ( 0 === strpos( $slug, 'separator' ) ) {
				continue;
			}
			$classes = isset( $item[4] ) ? (string) $item[4] : '';
			if ( false !== strpos( $classes, 'wp-menu-separator' ) ) {
				continue;
			}
			// 跳過本外掛注入的分組標籤（帶標題的分隔列），避免被當成真實選單重複列出
			if ( 0 === strpos( $slug, 'ys-ec-sep-' ) || false !== strpos( $classes, 'ys-am-section-label' ) ) {
				continue;
			}
			// v1.1.2：跳過「升頂層」的衍生頂層項——它的原始身分是子頁，
			// 由 append_promoted_endpoints 以 sub 列補回（否則 php 型 slug 與
			// 衍生頂層項同名，補回被誤判已列出，設定列消失無法取消提升）。
			if ( false !== strpos( $classes, 'ys-am-promoted' ) ) {
				continue;
			}
			// v1.3.0：跳過「複製到主選單」的頂層項——原子選單仍在原父選單底下列出，複製項由「主選單（頂層）」
			// 分頁管理（使用者覆寫的可見清單也不列：複製項跟著原子選單的權限走）。
			if ( false !== strpos( $classes, 'ys-am-copy' ) ) {
				continue;
			}
			// v1.7.0：自訂連結只在「主選單（頂層）」分頁管理（名稱、網址在那裡改；這裡的改名不會套用）。
			if ( false !== strpos( $classes, 'ys-am-custom' ) ) {
				continue;
			}

			$out[] = [
				'slug'        => $slug,
				'title'       => YSMenuRouter::plain_title( $item[0] ?? '' ),
				'level'       => 'top',
				'parent_slug' => null,
				'cap'         => (string) ( $item[1] ?? '' ),
			] + ( empty( $item['ys_access_hidden'] ) ? [] : [ 'access_hidden' => true ] );

			// 接上 sub-pages（若有）
			if ( ! empty( $submenu[ $slug ] ) && is_array( $submenu[ $slug ] ) ) {
				foreach ( $submenu[ $slug ] as $sub ) {
					if ( ! is_array( $sub ) ) {
						continue;
					}
					$sub_slug = isset( $sub[2] ) ? (string) $sub[2] : '';
					// 跳過 parent 自身（add_menu_page + add_submenu_page 同 slug 的 case）
					if ( '' === $sub_slug || $sub_slug === $slug ) {
						continue;
					}
					// v1.13.0：本外掛加的子選單標題不是選單（設定頁另外照設定畫標題列）；以前多列一次，存檔時當成一個子選單存進設定。
					if ( false !== strpos( (string) ( $sub[4] ?? '' ), 'ys-am-subhead' ) ) {
						continue;
					}
					// v1.13.0：換到這個上層顯示的項目（顯示在）照它原本的身分列：代稱、上層是設定裡的那一個，改的才是它自己的列。
					// 以前列成這個上層的子選單，存檔時「顯示在」就不見了。shown_under＝現在顯示在哪裡。
					$home = $moved[ $slug ][ $sub_slug ] ?? null;
					if ( null !== $home ) {
						$out[] = [
							'slug'        => $home['slug'],
							'title'       => YSMenuRouter::plain_title( $sub[0] ?? '' ),
							'level'       => $home['top'] ? 'top' : 'sub',
							'parent_slug' => $home['top'] ? null : $home['from'],
							'cap'         => (string) ( $sub[1] ?? '' ),
							'shown_under' => $slug,
						];
						continue;
					}
					$out[] = [
						'slug'        => $sub_slug,
						'title'       => YSMenuRouter::plain_title( $sub[0] ?? '' ),
						'level'       => 'sub',
						'parent_slug' => $slug,
						'cap'         => (string) ( $sub[1] ?? '' ),
					] + ( empty( $sub['ys_access_hidden'] ) ? [] : [ 'access_hidden' => true ] );
				}
			}
		}

		return self::append_promoted_endpoints( $out );
	}

	/**
	 * v1.1.0：把「已提升至頂層」的子頁補回列舉清單。
	 *
	 * 已提升的子頁在 router 執行後不存在於 $submenu（被搬去 $menu 頂層），
	 * 直接列舉會漏掉它們 → 設定頁看不到該列、也就無法取消「升頂層」。
	 * 此處從設定讀出 promoted 項，補回其原父層群組尾端（維持 level=sub、
	 * parent_slug 原值，checkbox 才能對回既有設定）。
	 *
	 * @param array<int, array{slug:string,title:string,level:string,parent_slug:?string}> $out
	 * @return array<int, array{slug:string,title:string,level:string,parent_slug:?string}>
	 */
	private static function append_promoted_endpoints( array $out ): array {
		global $menu;

		$cfg_items = (array) ( YSSettingsInUse::stored_config()['ys_cart']['items'] ?? [] );
		if ( empty( $cfg_items ) ) {
			return $out;
		}

		// v1.5.1：以鍵比（YSMenuRouter::slug_key()）：網址帶 %xx 的子選單，列舉出來的是實際字串，存下的少了 %xx。
		$listed = [];
		foreach ( $out as $row ) {
			$listed[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] = true;
		}

		// parent_slug => 補回列
		$insertions = [];
		foreach ( $cfg_items as $ci ) {
			if ( ! is_array( $ci ) || empty( $ci['promote_to_top'] ) || 'sub' !== (string) ( $ci['level'] ?? '' ) ) {
				continue;
			}
			$slug   = (string) ( $ci['slug'] ?? '' );
			$parent = (string) ( $ci['parent_slug'] ?? '' );
			if ( '' === $slug || '' === $parent || isset( $listed[ YSMenuRouter::slug_key( $slug ) ] ) ) {
				continue;
			}

			// title：從提升後的頂層項（classes 含 ys-am-promoted）以 URL 對照取回。
			$title        = $slug;
			$promoted_key = YSMenuRouter::slug_key( YSMenuRouter::promoted_menu_url( $slug, $parent ) );
			foreach ( (array) $menu as $m ) {
				if ( is_array( $m )
					&& false !== strpos( (string) ( $m[4] ?? '' ), 'ys-am-promoted' )
					&& YSMenuRouter::slug_key( (string) ( $m[2] ?? '' ) ) === $promoted_key ) {
					$title = YSMenuRouter::plain_title( $m[0] ?? $slug );
					break;
				}
			}

			$insertions[ $parent ][] = [
				'slug'        => $slug,
				'title'       => $title,
				'level'       => 'sub',
				'parent_slug' => $parent,
			];
			$listed[ YSMenuRouter::slug_key( $slug ) ] = true;
		}

		if ( empty( $insertions ) ) {
			return $out;
		}

		// 找每個 parent 群組（top 列 + 其 sub 列）在清單中的最後 index，插到群組尾端。
		$last_index_for_parent = [];
		foreach ( $out as $i => $row ) {
			$p = ( 'sub' === (string) $row['level'] ) ? (string) $row['parent_slug'] : (string) $row['slug'];
			$last_index_for_parent[ $p ] = $i;
		}

		$splices = [];
		foreach ( $insertions as $parent => $rows ) {
			$at        = isset( $last_index_for_parent[ $parent ] ) ? $last_index_for_parent[ $parent ] + 1 : count( $out );
			$splices[] = [ $at, $rows ];
		}
		usort(
			$splices,
			static function ( $a, $b ) {
				return $b[0] <=> $a[0]; // 由後往前插，避免 index 位移。
			}
		);
		foreach ( $splices as $splice ) {
			array_splice( $out, $splice[0], 0, $splice[1] );
		}

		return $out;
	}

	// ─────────────────────────────────────────────
	// Sanitization helpers（從 YSPermissionAdmin v2.37.1 移植過來）
	// ─────────────────────────────────────────────

	/**
	 * Sanitize wp_native items
	 *
	 * 預期 raw shape 由 JS 送來：
	 *   [
	 *     { slug: 'index.php', title_override: '...', order: 10, color: '#0073aa', roles: ['administrator'] },
	 *     { separator: true, title: '------ 內容 ------', order: 30 },
	 *     ...
	 *   ]
	 */
	public static function sanitize_native_items( array $raw, bool $from_page = false ): array {
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( count( $out ) >= self::MAX_ROWS ) {
				break;
			}
			$is_separator = ! empty( $row['separator'] );
			$order        = isset( $row['order'] ) ? (int) $row['order'] : 0;

			if ( $is_separator ) {
				$title = isset( $row['title'] ) ? wp_strip_all_tags( (string) $row['title'] ) : '';
				if ( '' === $title ) {
					continue;
				}
				$out[] = [
					'separator' => true,
					'title'     => $title,
					'order'     => $order,
				];
				continue;
			}

			$slug = isset( $row['slug'] ) ? sanitize_text_field( (string) $row['slug'] ) : '';
			if ( '' === $slug ) {
				continue;
			}
			$color           = isset( $row['color'] ) ? sanitize_hex_color( (string) $row['color'] ) : null;
			$title_override  = isset( $row['title_override'] )
				? wp_strip_all_tags( (string) $row['title_override'] )
				: '';
			$roles = [];
			if ( isset( $row['roles'] ) && is_array( $row['roles'] ) ) {
				$roles = array_values( array_unique( array_filter( array_map( 'sanitize_key', $row['roles'] ) ) ) );
			}

			// v2.39.0：hide flag（boolean）
			$hide = ! empty( $row['hide'] );

			$item = [
				'slug'           => $slug,
				'title_override' => '' !== $title_override ? $title_override : null,
				'order'          => $order,
				'color'          => $color ?: null,
				'roles'          => $roles,
				'hide'           => $hide,
				'self_only_uid'  => isset( $row['self_only_uid'] ) ? absint( $row['self_only_uid'] ) : 0,
			];

			// v1.3.0：圖示（目前只有「複製到主選單」的項目會用到）。沒設定就不存這個欄位，舊設定的形狀不變。
			$icon = isset( $row['icon'] ) && is_scalar( $row['icon'] ) ? YSMenuRouter::sanitize_menu_icon( (string) $row['icon'] ) : '';
			if ( '' !== $icon ) {
				$item['icon'] = $icon;
			}

			// v1.3.2：複製／已移到主選單的項目可以用「接在哪個頂層項後面」決定位置（after＝頂層代稱，
			// 空字串＝排在最前面）。只有送了 after 的列才存，real top 列的形狀不變。
			if ( isset( $row['after'] ) && is_string( $row['after'] ) ) {
				$item['after'] = sanitize_text_field( $row['after'] );
			}

			// v1.14.0：檔案裡沒有順序值的列（只有規則的、還原成建議排序之後的）照樣沒有，只留檔案裡有的欄位。補成 0 的話，匯入的站
			// 會變成存過順序，全部擠在同一個數字。設定頁送來的列一定有自己的位置，不在這裡面。
			if ( ! $from_page && ! array_key_exists( 'order', $row ) ) {
				$item = array_intersect_key( $item, $row );
			}

			$out[] = self::with_row_extras( $item, $row, $from_page );
		}
		return $out;
	}

	/**
	 * v1.7.0：列上的逐項目權限（access）與開新分頁（target）。沒設定就不存這兩個欄位，舊設定的形狀不變。
	 *   - access 照 YSMenuRouter::sanitize_access() 清理。清完等於「只有這些角色、管理員不受限、側欄與網址都擋」、而且這一列
	 *     沒有角色時，改存成舊的 roles：1.6.0 以前的版本也看得懂，降版不會變寬。
	 *   - target 只存 _blank（開新分頁）。
	 *   - v1.12.0：access_also（merge_import() 併進來的「也要過」的規則）只在整份匯入時照送來的帶（$from_page＝false）；設定頁存檔
	 *     （$from_page＝true）不收送來的，以伺服器已存的為準（keep_unknown_fields()、settle_access_also()）。
	 *
	 * @param array<string,mixed> $item      已清理的列。
	 * @param array<string,mixed> $row       送來的原始列。
	 * @param bool                $from_page v1.12.0：設定頁存檔送來的列。
	 * @return array<string,mixed>
	 */
	private static function with_row_extras( array $item, array $row, bool $from_page = false ): array {
		$access = YSMenuRouter::sanitize_access( $row['access'] ?? null );
		// v1.12.0：勾了「底下的子選單也照這個設定」（access_cascade）的列照存 access、不折回 roles：串聯讀的是 access。
		// 哪些列留得住這個欄位，存檔前由 YSMenuRouter::strip_invalid_cascade() 再過濾一次。
		$cascade = null !== $access && true === ( $row['access_cascade'] ?? null );
		// v1.12.0：勾了「也擋帶這些參數的網址」（url_match＝subset）也照存 access：子集規則讀的是 access。寫法用送來的原字串判斷
		// （存檔清理會把 %xx 拿掉，清完的字串看不出來），存檔前 YSMenuRouter::strip_invalid_url_match() 再過濾一次。
		$subset = null !== $access && 'subset' === ( $row['url_match'] ?? null )
			&& is_string( $row['slug'] ?? null ) && null !== YSMenuRouter::subset_rule_parts( $row['slug'] );
		if ( null !== $access ) {
			$only_roles = 'deny' === $access['others'] && 'exempt' === $access['super_admin'] && 'block' === $access['scope']
				&& [] !== $access['allow']['roles'] && [] === $access['allow']['users']
				&& [] === $access['deny']['roles'] && [] === $access['deny']['users'];
			if ( $only_roles && empty( $item['roles'] ) && ! $cascade && ! $subset ) {
				$item['roles'] = $access['allow']['roles'];
			} else {
				$item['access'] = $access;
			}
		}
		if ( $cascade ) {
			$item['access_cascade'] = true;
		}
		if ( $subset ) {
			$item['url_match'] = 'subset';
		}
		// v1.12.0：merge_import() 併進來的「也要過」的規則：整份匯入照檔案帶；設定頁存檔不收送來的（伺服器已存的為準）。
		$also = $from_page ? [] : YSMenuRouter::access_also_entries( $row['access_also'] ?? null );
		if ( [] !== $also ) {
			$item['access_also'] = $also;
		}
		if ( '_blank' === ( $row['target'] ?? null ) ) {
			$item['target'] = '_blank';
		}
		return $item;
	}

	/**
	 * v1.3.2：合併「複製／已移到主選單」頂層列的設定（top_rows）進 wp_native.items，不動真正的頂層列。
	 *
	 * 「全部選單（含子選單）」分頁把複製列、已移到主選單的列當成主列表裡的頂層列直接拖拉、改設定，
	 * 存檔時用這個管道把它們的位置（after）、顯示名稱、圖示、角色、隱藏、僅限本人寫回 wp_native.items
	 * 的對應列（複製項是 ./ 代稱、已移到主選單的是原生網址代稱）；真正的頂層列（有 order 的那些）原樣保留。
	 *
	 * 只動「這次頁面上列出的」代稱（rendered）：頁面上列出、但這次沒送回的＝使用者移除的，從 wp_native
	 * 移掉它的設定列；沒列出的（別的帳號看不到的複製項等）原樣保留。
	 *
	 * @param array<int, mixed>                $native_items wp_native.items[]
	 * @param array<int, array<string,mixed>>  $submitted    這次送回的頂層列設定（已 sanitize_native_items）。
	 * @param array<int, string>               $rendered     頁面載入時列出的代稱。
	 * @return array<int, mixed>
	 */
	private static function merge_top_rows( array $native_items, array $submitted, array $rendered ): array {
		// v1.5.1：以鍵比（YSMenuRouter::slug_key()）。「自訂」移到主選單後的代稱帶著開頁那一頁的網址，兩個分頁存下的
		// 字串不一樣；同一個鍵的既有列只留第一列（換成這次送回的），其餘是同一項的舊字串。
		$submitted_by_key = [];
		foreach ( $submitted as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) ) {
				$submitted_by_key[ YSMenuRouter::slug_key( (string) $row['slug'] ) ] = $row;
			}
		}

		$rendered_set = [];
		foreach ( $rendered as $slug ) {
			if ( is_string( $slug ) && '' !== $slug ) {
				$rendered_set[ YSMenuRouter::slug_key( $slug ) ] = true;
			}
		}

		$out     = [];
		$seen    = [];
		$removed = [];
		// 先走既有列：複製／已移到主選單的列若這次有送回就用新值；頁面上列出卻沒送回＝移除。其餘原樣保留。
		foreach ( $native_items as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || empty( $row['slug'] ) ) {
				$out[] = $row;
				continue;
			}
			$key = YSMenuRouter::slug_key( (string) $row['slug'] );
			if ( isset( $submitted_by_key[ $key ] ) ) {
				if ( empty( $seen[ $key ] ) ) {
					// v1.7.0：全部選單分頁沒有顏色與順序欄（top_rows 不送），沿用主選單分頁存的值（1.3.2～1.6.0 存一次就被清掉）。
					$new = $submitted_by_key[ $key ];
					foreach ( [ 'color', 'order' ] as $field ) {
						if ( array_key_exists( $field, $row ) ) {
							$new[ $field ] = $row[ $field ];
						}
					}
					// v1.11.2：設定頁只對親手放過位置的列（拖動過、剛「複製／移到主選單」插進來的）送 after。沒送＝這次沒移動，
					// 保留原本的位置：有 after 就留，沒有就照主選單分頁的順序。1.11.1 以前每一列都送它在表上的鄰居，存一次就蓋掉主選單分頁排好的順序。
					if ( ! array_key_exists( 'after', $new ) && isset( $row['after'] ) && is_string( $row['after'] ) ) {
						$new['after'] = $row['after'];
					}
					// v1.14.0：順序值與指定的位置都沒有的（還原成建議排序之後的列）照樣沒有；補成 0 會被當成存過順序。
					if ( ! array_key_exists( 'order', $row ) && ! isset( $new['after'] ) ) {
						unset( $new['order'] );
					}
					$out[]        = $new;
					$seen[ $key ] = true;
				}
				continue;
			}
			if ( isset( $rendered_set[ $key ] ) ) {
				$removed[ $key ] = true;
				continue; // 頁面列出、這次沒送回 → 使用者移除。
			}
			$out[] = $row; // 沒列出的原樣保留。
		}
		// 新增的（第一次複製／移到主選單的列）。
		foreach ( $submitted as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || empty( $row['slug'] ) ) {
				continue;
			}
			$key = YSMenuRouter::slug_key( (string) $row['slug'] );
			if ( empty( $seen[ $key ] ) ) {
				if ( ! isset( $row['after'] ) ) {
					unset( $row['order'] ); // v1.14.0：同上，沒有指定位置的不補成 0。
				}
				$out[]        = $row;
				$seen[ $key ] = true;
			}
		}
		// v1.11.2：錨點被移除（刪掉的複製項、移回原位的項目）時，接在它後面、這次沒送 after 的列不留指向它的 after。
		return [] === $removed ? $out : self::drop_dangling_anchors( $out, array_diff_key( $removed, $submitted_by_key ), $native_items );
	}

	/**
	 * Sanitize ys_cart items（無 color / 無 separator — sub-page 也允許）
	 *
	 * @param bool $from_page v1.12.0：設定頁存檔送來的列（access_also 不收送來的，見 with_row_extras()）。
	 */
	public static function sanitize_ys_cart_items( array $raw, bool $from_page = false ): array {
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( count( $out ) >= self::MAX_ROWS ) {
				break;
			}
			// v2.38.2：YS CART tab 也支援 separator（與 wp_native 一致）
			$is_separator = ! empty( $row['separator'] );
			$order        = isset( $row['order'] ) ? (int) $row['order'] : 0;

			if ( $is_separator ) {
				$title = isset( $row['title'] ) ? wp_strip_all_tags( (string) $row['title'] ) : '';
				// v1.13.0：以前在全部選單分頁加的一般分隔列（沒有 subhead）從來沒有作用，存這個分頁時拿掉。
				// 在這個分頁加的分組標籤現在存在主選單的順序裡（YSTopOrder）。
				if ( '' === $title || ( $from_page && empty( $row['subhead'] ) ) ) {
					continue;
				}
				$sep = [
					'separator' => true,
					'title'     => $title,
					'order'     => $order,
				];
				// v1.7.0：子選單分組標題（「新增子選單標題」的列）：記下它在哪個上層的子選單之間。沒有 subhead 的分隔列照舊。
				if ( ! empty( $row['subhead'] ) ) {
					$sep['subhead'] = true;
					$parent         = isset( $row['parent_slug'] ) && is_scalar( $row['parent_slug'] ) ? sanitize_text_field( (string) $row['parent_slug'] ) : '';
					if ( '' !== $parent ) {
						$sep['parent_slug'] = $parent;
					}
				}
				$out[] = $sep;
				continue;
			}

			$slug = isset( $row['slug'] ) ? sanitize_text_field( (string) $row['slug'] ) : '';
			if ( '' === $slug ) {
				continue;
			}
			$roles = [];
			if ( isset( $row['roles'] ) && is_array( $row['roles'] ) ) {
				$roles = array_values( array_unique( array_filter( array_map( 'sanitize_key', $row['roles'] ) ) ) );
			}
			// 保留 level / parent_slug — 給後續還原 sub-page 順序時用
			$level       = isset( $row['level'] ) ? sanitize_key( (string) $row['level'] ) : 'top';
			$parent_slug = isset( $row['parent_slug'] ) && '' !== $row['parent_slug']
				? sanitize_text_field( (string) $row['parent_slug'] )
				: null;

			// v2.39.0：hide flag（boolean）
			$hide = ! empty( $row['hide'] );

			// v1.2.0：自訂顯示名稱（先前 ys_cart 遺漏此欄位 → 使用者填了必被清空）
			$title_override = isset( $row['title_override'] )
				? wp_strip_all_tags( (string) $row['title_override'] )
				: '';

			$item = [
				'slug'        => $slug,
				'order'       => $order,
				'roles'       => $roles,
				'level'       => in_array( $level, [ 'top', 'sub' ], true ) ? $level : 'top',
				'parent_slug' => $parent_slug,
				'hide'        => $hide,
				'self_only_uid'  => isset( $row['self_only_uid'] ) ? absint( $row['self_only_uid'] ) : 0,
				// v1.1.0：升頂層（僅 sub 項有效）
				'promote_to_top' => ( 'sub' === $level ) && ! empty( $row['promote_to_top'] ),
				'title_override' => '' !== $title_override ? $title_override : null,
			];
			// v1.5.0：沒有順序值的列（選單搬家時只帶規則或照預設順序的列）維持沒有順序值，匯入後才不會變成 0 排到最前面。
			// 設定頁存檔每一列都會帶順序值，不受影響。
			if ( ! isset( $row['order'] ) ) {
				unset( $item['order'] );
			}
			// v1.7.0：換到別的上層顯示（display_parent＝新上層的 slug）。已移到主選單的列不用（它已經是頂層）；沒設定就不存。
			$display_parent = isset( $row['display_parent'] ) && is_scalar( $row['display_parent'] ) ? sanitize_text_field( (string) $row['display_parent'] ) : '';
			if ( '' !== $display_parent && empty( $item['promote_to_top'] )
				&& YSMenuRouter::slug_key( $display_parent ) !== YSMenuRouter::slug_key( $slug )
				&& ( null === $parent_slug || YSMenuRouter::slug_key( $display_parent ) !== YSMenuRouter::slug_key( $parent_slug ) ) ) {
				$item['display_parent'] = $display_parent;
			}
			$out[] = self::with_row_extras( $item, $row, $from_page );
		}
		return $out;
	}

	/**
	 * v2.39.0：Sanitize user_overrides items（新 schema）
	 *
	 * Payload shape:
	 *   [
	 *     { user_id: 5, user_login: 'alice', user_email: 'a@e.com',
	 *       visible_slugs: ['index.php','ys-ec-products'], hide_ys_cart: false },
	 *     ...
	 *   ]
	 *
	 * 規則：
	 *   - user_id 必須 > 0
	 *   - 若 visible_slugs 為空 → 不寫入 visible_slugs（= 不限制 whitelist 模式）
	 *   - hide_ys_cart 強制 cast bool
	 *   - user_login / user_email 用於 UI 顯示，會優先以 get_userdata 校正
	 *
	 * @return array<int, array{user_id:int,user_login:string,user_email:string,visible_slugs:array,hide_ys_cart:bool}>
	 */
	public static function sanitize_user_override_items( array $raw ): array {
		$out  = [];
		$seen = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user_id = (int) ( $row['user_id'] ?? 0 );
			if ( $user_id <= 0 || isset( $seen[ $user_id ] ) ) {
				continue;
			}
			$seen[ $user_id ] = true;

			// 以 get_userdata 為準（避免前端 spoof user_login/email）
			$user        = get_userdata( $user_id );
			$user_login  = $user
				? (string) ( $user->user_login ?: $user->display_name )
				: sanitize_text_field( (string) ( $row['user_login'] ?? '' ) );
			$user_email  = $user
				? (string) $user->user_email
				: sanitize_email( (string) ( $row['user_email'] ?? '' ) );

			$slugs_raw = $row['visible_slugs'] ?? [];
			$slugs     = is_array( $slugs_raw )
				? array_values( array_unique( array_filter( array_map(
					static function ( $s ) { return sanitize_text_field( (string) $s ); },
					$slugs_raw
				) ) ) )
				: [];

			$out[] = [
				'user_id'       => $user_id,
				'user_login'    => $user_login,
				'user_email'    => $user_email,
				'visible_slugs' => $slugs,
				'ys_cart_only'  => ! empty( $row['ys_cart_only'] ) || ! empty( $row['hide_ys_cart'] ),
			];
		}
		return $out;
	}

	/**
	 * v2.39.0：把 v2.37.1 legacy schema upgrade 成新 items[]
	 *
	 * Legacy:
	 *   { "5": { "visible_slugs": [...] }, "7": { "visible_slugs": [...] } }
	 *
	 * @return array<int, array{user_id:int,user_login:string,user_email:string,visible_slugs:array,hide_ys_cart:bool}>
	 */
	public static function upgrade_legacy_user_overrides( array $legacy ): array {
		$items = [];
		foreach ( $legacy as $user_id_raw => $row ) {
			$user_id = absint( $user_id_raw );
			if ( $user_id <= 0 || ! is_array( $row ) ) {
				continue;
			}
			$slugs_raw = $row['visible_slugs'] ?? [];
			if ( ! is_array( $slugs_raw ) ) {
				continue;
			}
			$user        = get_userdata( $user_id );
			$items[] = [
				'user_id'       => $user_id,
				'user_login'    => $user ? (string) $user->user_login : '',
				'user_email'    => $user ? (string) $user->user_email : '',
				'visible_slugs' => array_values( array_unique( array_filter( array_map(
					static function ( $s ) { return sanitize_text_field( (string) $s ); },
					$slugs_raw
				) ) ) ),
				'ys_cart_only'  => false,
			];
		}
		return self::sanitize_user_override_items( $items );
	}

	/**
	 * Sanitize user_overrides（v2.37.1 legacy — 保留以維 BC）
	 */
	public static function sanitize_user_overrides( array $raw ): array {
		$out = [];
		foreach ( $raw as $user_id_raw => $row ) {
			$user_id = absint( $user_id_raw );
			if ( $user_id <= 0 || ! is_array( $row ) ) {
				continue;
			}
			$slugs_raw = $row['visible_slugs'] ?? [];
			if ( ! is_array( $slugs_raw ) ) {
				continue;
			}
			$slugs = array_values( array_unique( array_filter( array_map(
				static function ( $s ) {
					return sanitize_text_field( (string) $s );
				},
				$slugs_raw
			) ) ) );
			if ( empty( $slugs ) ) {
				continue;
			}
			$out[ (string) $user_id ] = [ 'visible_slugs' => $slugs ];
		}
		return $out;
	}

	/**
	 * Sanitize user-id list（接受 array 或 CSV string）
	 *
	 * @param mixed $raw
	 * @return array<int, int>
	 */
	public static function sanitize_user_id_list( $raw ): array {
		if ( is_array( $raw ) ) {
			$tokens = $raw;
		} else {
			$tokens = preg_split( '/[\s,]+/', (string) $raw ) ?: [];
		}
		$out = [];
		foreach ( $tokens as $tok ) {
			$id = absint( $tok );
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
