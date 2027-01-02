<?php
/**
 * 本外掛自己的設定（v1.13.0）：白牌與登入安全、後台精簡、選單與權限、原生選單樣式、外掛使用權限。
 *
 * 一頁按一次儲存會寫好幾個設定，合成一筆，寫出改了哪幾項。選單設定很大，只寫改了幾個項目。
 * 沒存過的設定等於預設值，所以第一次儲存時不會把沒動過的幾十項都列成「改了」。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Admin\YSWhiteLabelAdmin;
use YangSheep\AdminMenu\Comments\YSCommentsDisabler;
use YangSheep\AdminMenu\Content\YSRandomContent;
use YangSheep\AdminMenu\Dashboard\YSDashboardWidgets;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryDiff;
use YangSheep\AdminMenu\Login\YSLoginPage;
use YangSheep\AdminMenu\Menu\YSMenuConfigBridge;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;
use YangSheep\AdminMenu\Menu\YSSuggestedOrderChoice;
use YangSheep\AdminMenu\Rest\YSTopOrder;
use YangSheep\AdminMenu\Theme\YSAdminThemeRenderer;

defined( 'ABSPATH' ) || exit;

final class YSOwnSettings {

	private const PREFIX = 'ys_admin_menu_';

	/** 白牌設定頁的選項（去掉開頭的 ys_admin_menu_）=> 沒存過時的值。值是 yes／no 的寫成開啟／關閉。 */
	private const WHITELABEL = [
		'logo_url'                       => '',
		'footer_text'                    => '',
		'hide_footer'                    => 'no',
		'hide_wp_logo'                   => 'no',
		'purge_on_uninstall'             => 'no',
		'show_menu_logo'                 => 'no',
		'menu_logo_text'                 => '',
		'adminbar_hidden'                => [],
		'frontend_adminbar'              => 'default',
		'frontend_adminbar_roles'        => [],
		'login_enabled'                  => 'no',
		'login_brand'                    => '',
		'login_title'                    => '',
		'login_subtitle'                 => null,
		'login_tagline'                  => '',
		'login_logo_url'                 => '',
		'login_bg_url'                   => '',
		'login_footer_text'              => '',
		'login_back_link'                => 'yes',
		'login_language_switcher'        => 'no',
		'login_primary_color'            => '',
		'login_background'               => '',
		'login_background_color'         => '',
		'login_wordmark'                 => '',
		'login_url'                      => [],
		'turnstile_enabled'              => 'no',
		'turnstile_site_key'             => '',
		'turnstile_secret_key'           => '',
		'turnstile_scope'                => [ 'login' ],
		'turnstile_mode'                 => 'lenient',
		'disable_xmlrpc_login'           => 'no',
		'disable_app_passwords'          => 'no',
		'ip_source'                      => 'auto',
		'ip_custom_header'               => '',
		'ip_trusted_proxies'             => '',
		'ip_trust_cloudflare'            => 'no',
		'ip_turnstile_use'               => 'no',
		'login_guard_enabled'            => 'no',
		'login_guard_max_failures'       => 10,
		'login_guard_window'             => 15,
		'login_guard_lockout'            => 30,
		'login_guard_escalate'           => 'yes',
		'login_guard_escalate_after'     => 3,
		'login_guard_escalate_period'    => 24,
		'login_guard_escalated_lockout'  => 24,
		'login_guard_ipv6_aggregate'     => 'no',
		'login_guard_lock_private'       => 'no',
		'login_guard_cross_site_reject'  => 'yes',
		'login_guard_cross_site_origins' => '',
		'login_guard_allowlist'          => '',
		'login_guard_message'            => '',
		'login_guard_notify'             => 'no',
		'login_guard_notify_email'       => '',
		'login_guard_retention_days'     => 30,
	];

	/** 欄位代碼要跟選項名稱不同的：名稱裡有「密碼」會被當成秘密，只有開關、沒有內容要保護。 */
	private const FIELD = [ 'disable_app_passwords' => 'disable_app_login' ];

	/** 這些從開變成關，等於少了一層保護。 */
	private const PROTECTION = [ 'turnstile_enabled', 'disable_xmlrpc_login', 'disable_app_passwords', 'login_guard_enabled', 'login_guard_cross_site_reject' ];

	/** 選單設定的原值。 @var null|array<string,mixed> */
	private static ?array $menu = null;

	/** 左側選單用不用建議排序的原值（沒有這個設定是空字串）；null＝這次沒有改。 */
	private static ?string $order = null;

	/** @param mixed $option @param mixed $value */
	public static function added( $option, $value ): void {
		self::updated( $option, null, $value );
	}

	/** 刪掉設定＝回到預設。 @param mixed $option */
	public static function deleting( $option ): void {
		if ( str_starts_with( (string) $option, self::PREFIX ) ) {
			self::updated( $option, get_option( (string) $option, null ), null );
		}
	}

	/** @param mixed $option @param mixed $old @param mixed $new null＝沒有這個設定。 */
	public static function updated( $option, $old, $new ): void {
		$option = (string) $option;
		if ( YSMenuConfigBridge::CORE_OPTION_KEY === $option ) {
			// 用介面匯入選單時直接寫資料庫，沒有通知；接著寫給 YS CART 的那一份才有，內容相同。
			$own = YSMenuRouter::decode_config( get_option( YSMenuRouter::OPTION_KEY, [] ) );
			if ( null !== $own && $own == YSMenuRouter::decode_config( $new ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
				self::menu_changing( $old );
			}
			return;
		}
		if ( ! str_starts_with( $option, self::PREFIX ) ) {
			return;
		}
		$name = substr( $option, strlen( self::PREFIX ) );
		if ( array_key_exists( $name, self::WHITELABEL ) ) {
			self::whitelabel( $name, $old, $new );
			return;
		}
		switch ( $option ) {
			case YSMenuRouter::OPTION_KEY:
				self::menu_changing( $old );
				return;
			case YSSuggestedOrder::OPTION: // 還原成建議排序會接著改選單設定，合成一筆。
				self::menu_changing( get_option( YSMenuRouter::OPTION_KEY, [] ) );
				self::$order ??= is_string( $old ) ? $old : '';
				return;
			case YSAdminThemeRenderer::OPTION_KEY:
				self::whole( 'ys-admin-menu-theme', YSAdminThemeRenderer::default_config(), $old, $new );
				return;
			case YSWhiteLabelAdmin::OPTION_ADMIN_BG_COLOR:
				self::bg_everywhere( is_string( $old ) ? $old : '', is_string( $new ) ? $new : '' );
				return;
			case YSAccess::OPTION:
				self::access( $old, $new );
				return;
			case YSCommentsDisabler::OPTION:
				self::whole( 'ys-admin-menu-declutter', YSCommentsDisabler::defaults(), $old, $new, 'comments' );
				return;
			case YSDashboardWidgets::OPTION:
				self::whole( 'ys-admin-menu-declutter', YSDashboardWidgets::defaults(), $old, $new, 'dashboard' );
				return;
			case YSRandomContent::OPTION:
				self::whole( 'ys-admin-menu-declutter', YSRandomContent::defaults(), $old, $new, 'random' );
				return;
		}
	}

	/** 白牌設定頁的一項。 @param mixed $old @param mixed $new */
	private static function whitelabel( string $name, $old, $new ): void {
		$default = 'login_subtitle' === $name ? YSLoginPage::default_subtitle() : self::WHITELABEL[ $name ];
		$old     = $old ?? $default;
		$new     = $new ?? $default;
		$changes = [];
		if ( 'login_url' === $name ) {
			foreach ( [ 'slug' => 'login_url', 'redirect' => 'login_url_redirect' ] as $part => $field ) {
				$changes[ $field ] = [ is_array( $old ) ? $old[ $part ] ?? '' : '', is_array( $new ) ? $new[ $part ] ?? '' : '' ];
			}
		} else {
			$changes[ self::FIELD[ $name ] ?? $name ] = [ self::readable( $name, $old ), self::readable( $name, $new ) ];
		}
		$level = 'info';
		if ( in_array( $name, self::PROTECTION, true ) && 'yes' === $old && 'yes' !== $new ) {
			$level = 'warning';
		} elseif ( in_array( $name, [ 'turnstile_secret_key', 'turnstile_site_key' ], true ) ) {
			$level = 'warning';
		} elseif ( 'login_url' === $name || str_starts_with( $name, 'login_guard_' ) || str_starts_with( $name, 'ip_' ) || in_array( $name, self::PROTECTION, true ) ) {
			$level = 'notice';
		}
		self::tell( 'ys-admin-menu-whitelabel', $level, $changes );
	}

	/**
	 * 一個設定是一整包的：逐項比。
	 *
	 * @param array<string,mixed> $defaults
	 * @param mixed               $old
	 * @param mixed               $new
	 */
	private static function whole( string $page, array $defaults, $old, $new, string $prefix = '' ): void {
		$old     = array_merge( $defaults, is_array( $old ) ? $old : [] );
		$new     = array_merge( $defaults, is_array( $new ) ? $new : [] );
		$changes = [];
		foreach ( array_keys( $old + $new ) as $key ) {
			$field = '' === $prefix ? (string) $key : $prefix . '_' . $key;
			if ( 'version' !== $key && ! YSHistoryDiff::same( $old[ $key ] ?? null, $new[ $key ] ?? null ) ) {
				$changes[ $field ] = [ self::readable( $field, $old[ $key ] ?? null ), self::readable( $field, $new[ $key ] ?? null ) ];
			}
		}
		self::tell( $page, 'info', $changes );
	}

	/**
	 * 「原生選單樣式」頁背景色下面的勾選框：沒有套用選單樣式的後台頁也用這個顏色。存的是那個顏色，沒勾是空的。
	 * 一直勾著、只換了顏色時，跟同一頁的背景色是同一件事。
	 */
	private static function bg_everywhere( string $old, string $new ): void {
		self::tell(
			'ys-admin-menu-theme',
			'info',
			( '' === $old ) === ( '' === $new )
				? [ 'admin_main_bg' => [ $old, $new ] ]
				: [ 'admin_bg_everywhere' => [ YSReadable::on_off( '' !== $old ), YSReadable::on_off( '' !== $new ) ] ]
		);
	}

	/** 誰可以使用本外掛。 @param mixed $old @param mixed $new */
	private static function access( $old, $new ): void {
		$old   = YSAccess::sanitize( $old );
		$new   = YSAccess::sanitize( $new );
		$names = static function ( array $access ): string {
			$out = [];
			foreach ( 'users' === $access['mode'] ? $access['user_ids'] : [] as $id ) { // 沒有限定人的時候，名單沒有作用
				$user  = get_userdata( (int) $id );
				$out[] = $user instanceof \WP_User ? (string) $user->user_login : '#' . (int) $id;
			}
			return implode( '、', $out );
		};
		self::tell(
			'ys-admin-menu-access',
			'notice',
			[
				'access_mode'     => [ self::readable( 'access_mode', $old['mode'] ), self::readable( 'access_mode', $new['mode'] ) ],
				'access_users'    => [ $names( $old ), $names( $new ) ],
				'hide_plugin_row' => [ YSReadable::on_off( $old['hide_plugin_row'] ), YSReadable::on_off( $new['hide_plugin_row'] ) ],
			]
		);
	}

	/** @param array<string,array{0:mixed,1:mixed}> $changes */
	private static function tell( string $page, string $level, array $changes ): void {
		$event = [
			'source'      => 'security',
			'event'       => 'plugin_settings',
			'level'       => $level,
			'object_type' => 'ys_settings',
			'object_id'   => $page,
			'changes'     => $changes,
			'people'      => 'staff',
			'via'         => true,
		];
		if ( YSHooks::is_just_viewing() ) {
			$event['actor'] = 'system'; // 打開後台時跟 YS CART 對齊樣式，不是打開的人改的。
		}
		YSHistory::record( $event );
	}

	/** @param mixed $value @return mixed */
	private static function readable( string $name, $value ) {
		if ( 'yes' === $value || 'no' === $value || is_bool( $value ) ) {
			return YSReadable::on_off( 'yes' === $value || true === $value );
		}
		$names = [
			'frontend_adminbar' => [ 'default' => __( '照 WordPress 預設', 'ys-admin-menu' ), 'hide' => __( '完全不載入', 'ys-admin-menu' ), 'filtered' => __( '載入並套用隱藏清單', 'ys-admin-menu' ) ],
			'turnstile_mode'    => [ 'lenient' => __( '寬鬆（讓人登入）', 'ys-admin-menu' ), 'strict' => __( '嚴格（先擋下）', 'ys-admin-menu' ) ],
			'login_background'  => [ '' => __( '預設', 'ys-admin-menu' ), 'light' => __( '淺色', 'ys-admin-menu' ), 'custom' => __( '自訂顏色', 'ys-admin-menu' ) ],
			'ip_source'         => [ 'auto' => __( '自動', 'ys-admin-menu' ), 'remote_addr' => __( '只用連線位址', 'ys-admin-menu' ), 'custom' => __( '自訂標頭', 'ys-admin-menu' ) ],
			'comments_mode'     => [ 'off' => __( '不關閉', 'ys-admin-menu' ), 'everywhere' => __( '全站關閉', 'ys-admin-menu' ), 'post_types' => __( '只關閉指定的文章類型', 'ys-admin-menu' ) ],
			'random_mode'       => [ 'disable' => __( '停用', 'ys-admin-menu' ), 'core' => __( '照 WordPress', 'ys-admin-menu' ) ],
			'access_mode'       => [ 'capability' => __( '所有管理員', 'ys-admin-menu' ), 'users' => __( '只有指定的人', 'ys-admin-menu' ) ],
			'scope'             => [ 'global' => __( '整個後台', 'ys-admin-menu' ), 'ys_only' => __( '只有 YS CART 的頁面', 'ys-admin-menu' ) ],
		];
		if ( is_string( $value ) && isset( $names[ $name ][ $value ] ) ) {
			return $names[ $name ][ $value ];
		}
		if ( is_array( $value ) ) {
			if ( 'frontend_adminbar_roles' === $name ) {
				return implode( '、', array_map( [ YSReadable::class, 'role' ], array_filter( $value, 'is_string' ) ) );
			}
			if ( 'turnstile_scope' === $name ) {
				$places = [ 'login' => __( '登入', 'ys-admin-menu' ), 'register' => __( '註冊', 'ys-admin-menu' ), 'lostpassword' => __( '忘記密碼', 'ys-admin-menu' ) ];
				$value  = array_map( static fn( $place ) => is_string( $place ) ? $places[ $place ] ?? $place : '', $value );
			}
			return [] === array_filter( $value, 'is_array' ) ? implode( '、', array_filter( $value, 'is_scalar' ) ) : $value;
		}
		return $value;
	}

	/* ---------- 選單與權限 ---------- */

	/** @param mixed $old */
	private static function menu_changing( $old ): void {
		if ( null === self::$menu ) {
			self::$menu = YSMenuRouter::decode_config( $old ) ?? [];
			YSDeferred::once( 'ys_menu', [ self::class, 'settle_menu' ], true );
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle_menu(): array {
		$old         = self::$menu ?? [];
		$was         = self::$order;
		self::$menu  = null;
		self::$order = null;
		$new         = YSMenuRouter::decode_config( get_option( YSMenuRouter::OPTION_KEY, [] ) ) ?? [];
		$order       = self::order_change( $old, $new, $was );
		if ( 'restore' === $order ) { // 順序與分組標籤是一起清掉的，不算成移除了幾個。
			$old = YSSuggestedOrderChoice::without_order( $old );
		}
		$bare  = (array) ( $old['wp_native']['items'] ?? [] );
		$base  = YSTopOrder::fixed_from() ?? $bare;
		$fixed = [] !== $base && ! YSMenuRouter::has_saved_top_order( $old ) && YSMenuRouter::has_saved_top_order( $new );
		$count = [ 'changed' => 0, 'added' => 0, 'removed' => 0 ];
		$moved      = false;
		$had        = false;
		$has        = false;
		foreach ( [ 'wp_native', 'ys_cart', 'user_overrides', 'top_copies', 'custom_items' ] as $part ) {
			$before = self::by_key( (array) ( $old[ $part ]['items'] ?? [] ) );
			$after  = self::by_key( (array) ( $new[ $part ]['items'] ?? [] ) );
			$had    = $had || [] !== $before['rows'];
			$has    = $has || [] !== $after['rows'];
			if ( $fixed && 'wp_native' === $part ) { // 存檔之前左側選單就是建議排序：跟它比，原本就看得到的分組標籤不是新增的。
				$before = self::by_key( $base );
				if ( $base === $bare ) {
					$before['order'] = []; // 用的是原本的順序：設定裡沒有先後可以比，不算調整過。
				}
			}
			foreach ( [ 'added' => array_diff_key( $after['rows'], $before['rows'] ), 'removed' => array_diff_key( $before['rows'], $after['rows'] ) ] as $what => $rows ) {
				foreach ( $rows as $row ) {
					if ( ! empty( $row['separator'] ) || ! in_array( $part, [ 'wp_native', 'ys_cart' ], true ) ) {
						++$count[ $what ];
					} elseif ( [] !== array_filter( array_diff_key( $row, [ 'slug' => 1, 'parent_slug' => 1 ] ) ) ) {
						++$count['changed']; // 選單本來就有的項目：設定裡沒有它＝照原樣，不是新增或移除。
					}
				}
			}
			foreach ( array_intersect_key( $after['rows'], $before['rows'] ) as $key => $row ) {
				$count['changed'] += $row == $before['rows'][ $key ] ? 0 : 1; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 只看內容，不看鍵的順序
			}
			// 搬動一個項目，後面每一個的順序編號都會變：只寫「順序有改」，不算成改了幾十個。
			$moved = $moved || array_values( array_intersect( $before['order'], $after['order'] ) ) !== array_values( array_intersect( $after['order'], $before['order'] ) );
		}
		$rest = static function ( array $config ): array {
			foreach ( [ 'wp_native', 'ys_cart', 'user_overrides', 'top_copies', 'custom_items' ] as $part ) {
				unset( $config[ $part ]['items'] );
			}
			unset( $config['_meta'], $config['schema_version'], $config['wp_native'][ YSSuggestedOrder::FROM ] ); // 記號跟著順序走，不是另外改的設定。
			return array_filter( $config );
		};
		$other = $rest( $old ) != $rest( $new ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
		$first = ! $had && $has; // 之前沒存過：就算沒改任何一項，順序也從這一刻起固定下來。
		$fixed = $fixed && ! $first && 0 === array_sum( $count ) && ! $moved; // 之前存過別的設定，這次只把順序固定下來。
		if ( 0 === array_sum( $count ) && ! $moved && ! $other && ! $first && ! $fixed && '' === $order ) {
			return [];
		}
		return [
			[
				'source'      => 'security',
				'event'       => 'menu_config_updated',
				'level'       => 'info',
				'object_type' => 'ys_settings',
				'object_id'   => 'ys-admin-menu',
				'args'        => array_filter( $count + [ 'first' => $first, 'moved' => $moved, 'fixed' => $fixed, 'order' => $order, 'other' => $other && 0 === array_sum( $count ) ] ),
				'people'      => 'none',
				'merge'       => false,
			],
		];
	}

	/**
	 * 左側選單用哪一份順序有沒有換：on（建議排序）、off（原本的順序）、restore（清掉自己的順序，還原成建議排序）、auto（回到沒選過）；空字串＝沒換。
	 *
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 * @param string|null         $was 原本的選擇；null＝這次沒有改那個設定。
	 */
	private static function order_change( array $old, array $new, ?string $was ): string {
		$now  = YSSuggestedOrderChoice::choice();
		$rows = static fn( array $config ): array => (array) ( $config['wp_native']['items'] ?? [] );
		if ( 'on' === $now && YSMenuRouter::has_saved_top_order( $old ) && $rows( YSSuggestedOrderChoice::without_order( $old ) ) === $rows( $new ) ) {
			return 'restore';
		}
		return null === $was || ( '' === $was ? 'auto' : $was ) === $now ? '' : $now;
	}

	/** @param array<mixed> $items @return array{rows:array<string,array<mixed>>,order:string[]} */
	private static function by_key( array $items ): array {
		$rows  = [];
		$order = [];
		foreach ( array_values( $items ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = '';
			foreach ( [ 'slug', 'parent_slug', 'user_id', 'id', 'key' ] as $name ) {
				$key .= ( is_scalar( $row[ $name ] ?? null ) ? (string) $row[ $name ] : '' ) . '|';
			}
			if ( '' === trim( $key, '|' ) ) {
				$key = 'sep:' . ( is_scalar( $row['title'] ?? null ) ? (string) $row['title'] : $i );
			}
			while ( isset( $rows[ $key ] ) ) {
				$key .= '+';
			}
			$order[ $key ] = is_numeric( $row['order'] ?? null ) ? (float) $row['order'] : $i;
			unset( $row['order'] );
			ksort( $row );
			$rows[ $key ] = $row;
		}
		asort( $order );
		return [ 'rows' => $rows, 'order' => array_keys( $order ) ];
	}

	/* ---------- 顯示 ---------- */

	/** 欄位代碼 => 名稱。 @return array<string,string> */
	public static function field_names( string $page ): array {
		$out = [
			'login_url'               => __( '登入網址', 'ys-admin-menu' ),
			'login_url_redirect'      => __( '沒登入的人轉到', 'ys-admin-menu' ),
			'comments_mode'           => __( '留言', 'ys-admin-menu' ),
			'comments_post_types'     => __( '關閉留言的文章類型', 'ys-admin-menu' ),
			'comments_keep_existing'  => __( '已有的留言照樣顯示', 'ys-admin-menu' ),
			'dashboard_hidden'        => __( '控制台隱藏的小工具', 'ys-admin-menu' ),
			'dashboard_hide_welcome'  => __( '隱藏「歡迎使用 WordPress」面板', 'ys-admin-menu' ),
			'random_mode'             => __( '隨機文章網址', 'ys-admin-menu' ),
			'access_mode'             => __( '誰可以使用', 'ys-admin-menu' ),
			'access_users'            => __( '指定的人', 'ys-admin-menu' ),
			'hide_plugin_row'         => __( '在外掛列表隱藏本外掛', 'ys-admin-menu' ),
		];
		if ( 'ys-admin-menu-theme' === $page ) {
			return self::theme_names();
		}
		foreach ( self::whitelabel_names() as $name => $label ) {
			$out[ self::FIELD[ $name ] ?? $name ] = $label;
		}
		return $out;
	}

	/** 白牌設定頁各項的名稱。 @return array<string,string> */
	private static function whitelabel_names(): array {
		return [
			'logo_url'                       => __( '後台 LOGO', 'ys-admin-menu' ),
			'footer_text'                    => __( '頁尾文字', 'ys-admin-menu' ),
			'hide_footer'                    => __( '隱藏後台頁尾', 'ys-admin-menu' ),
			'hide_wp_logo'                   => __( '隱藏左上角的 WordPress 標誌', 'ys-admin-menu' ),
			'purge_on_uninstall'             => __( '刪除外掛時一併刪除設定', 'ys-admin-menu' ),
			'show_menu_logo'                 => __( '側欄上方的 LOGO', 'ys-admin-menu' ),
			'menu_logo_text'                 => __( '側欄 LOGO 旁的文字', 'ys-admin-menu' ),
			'adminbar_hidden'                => __( '工具列隱藏的項目', 'ys-admin-menu' ),
			'frontend_adminbar'              => __( '前台的工具列', 'ys-admin-menu' ),
			'frontend_adminbar_roles'        => __( '前台看得到工具列的角色', 'ys-admin-menu' ),
			'login_enabled'                  => __( '自訂登入頁', 'ys-admin-menu' ),
			'login_brand'                    => __( '登入頁品牌名稱', 'ys-admin-menu' ),
			'login_title'                    => __( '登入頁標題', 'ys-admin-menu' ),
			'login_subtitle'                 => __( '登入頁副標', 'ys-admin-menu' ),
			'login_tagline'                  => __( '登入頁標語', 'ys-admin-menu' ),
			'login_logo_url'                 => __( '登入頁 LOGO', 'ys-admin-menu' ),
			'login_bg_url'                   => __( '登入頁背景圖', 'ys-admin-menu' ),
			'login_footer_text'              => __( '登入頁頁尾文字', 'ys-admin-menu' ),
			'login_back_link'                => __( '登入頁的返回網站連結', 'ys-admin-menu' ),
			'login_language_switcher'        => __( '登入頁的語言選單', 'ys-admin-menu' ),
			'login_primary_color'            => __( '登入頁主色', 'ys-admin-menu' ),
			'login_background'               => __( '登入頁背景', 'ys-admin-menu' ),
			'login_background_color'         => __( '登入頁背景色', 'ys-admin-menu' ),
			'login_wordmark'                 => __( '登入頁左上字標', 'ys-admin-menu' ),
			'login_url'                      => __( '登入網址', 'ys-admin-menu' ),
			'turnstile_enabled'              => __( 'Cloudflare Turnstile 驗證', 'ys-admin-menu' ),
			'turnstile_site_key'             => __( 'Turnstile Site Key', 'ys-admin-menu' ),
			'turnstile_secret_key'           => __( 'Turnstile Secret Key', 'ys-admin-menu' ),
			'turnstile_scope'                => __( 'Turnstile 套用範圍', 'ys-admin-menu' ),
			'turnstile_mode'                 => __( '連不到 Cloudflare 時', 'ys-admin-menu' ),
			'disable_xmlrpc_login'           => __( '停用 XML-RPC 登入', 'ys-admin-menu' ),
			'disable_app_passwords'          => __( '停用應用程式密碼', 'ys-admin-menu' ),
			'ip_source'                      => __( '判斷訪客 IP 的方式', 'ys-admin-menu' ),
			'ip_custom_header'               => __( '自訂 IP 標頭', 'ys-admin-menu' ),
			'ip_trusted_proxies'             => __( '信任的代理', 'ys-admin-menu' ),
			'ip_trust_cloudflare'            => __( '信任 Cloudflare', 'ys-admin-menu' ),
			'ip_turnstile_use'               => __( 'Turnstile 驗證時帶上訪客 IP', 'ys-admin-menu' ),
			'login_guard_enabled'            => __( '登入次數限制', 'ys-admin-menu' ),
			'login_guard_max_failures'       => __( '失敗幾次就鎖', 'ys-admin-menu' ),
			'login_guard_window'             => __( '在幾分鐘之內', 'ys-admin-menu' ),
			'login_guard_lockout'            => __( '鎖幾分鐘', 'ys-admin-menu' ),
			'login_guard_escalate'           => __( '鎖定時間逐次加長', 'ys-admin-menu' ),
			'login_guard_escalate_after'     => __( '第幾次被鎖起加長', 'ys-admin-menu' ),
			'login_guard_escalate_period'    => __( '加長的計算期間（小時）', 'ys-admin-menu' ),
			'login_guard_escalated_lockout'  => __( '加長為幾小時', 'ys-admin-menu' ),
			'login_guard_ipv6_aggregate'     => __( 'IPv6 彙總計算', 'ys-admin-menu' ),
			'login_guard_lock_private'       => __( '私有位址也鎖', 'ys-admin-menu' ),
			'login_guard_cross_site_reject'  => __( '拒絕從其他網站送來的登入', 'ys-admin-menu' ),
			'login_guard_cross_site_origins' => __( '允許跨站登入的來源', 'ys-admin-menu' ),
			'login_guard_allowlist'          => __( '登入次數限制的白名單', 'ys-admin-menu' ),
			'login_guard_message'            => __( '鎖定時的訊息', 'ys-admin-menu' ),
			'login_guard_notify'             => __( '鎖定時寄信通知', 'ys-admin-menu' ),
			'login_guard_notify_email'       => __( '鎖定通知寄到', 'ys-admin-menu' ),
			'login_guard_retention_days'     => __( '登入安全紀錄保留天數', 'ys-admin-menu' ),
		];
	}

	/** @return array<string,string> */
	private static function theme_names(): array {
		$out = [
			'enabled'                   => __( '啟用原生選單樣式', 'ys-admin-menu' ),
			'scope'                     => __( '套用範圍', 'ys-admin-menu' ),
			'admin_main_bg'             => __( '後台內容區背景', 'ys-admin-menu' ),
			'admin_bg_everywhere'       => __( '沒有套用選單樣式的後台頁也用這個背景', 'ys-admin-menu' ),
			'admin_bar_bg'              => __( '工具列背景', 'ys-admin-menu' ),
			'admin_bar_text_color'      => __( '工具列文字', 'ys-admin-menu' ),
			'menu_bg'                   => __( '選單背景', 'ys-admin-menu' ),
			'menu_text_color'           => __( '選單文字', 'ys-admin-menu' ),
			'menu_icon_color'           => __( '選單圖示', 'ys-admin-menu' ),
			'menu_font_size'            => __( '選單字級', 'ys-admin-menu' ),
			'menu_line_height'          => __( '選單行高', 'ys-admin-menu' ),
			'menu_hover_bg'             => __( '選單滑過背景', 'ys-admin-menu' ),
			'menu_hover_text_color'     => __( '選單滑過文字', 'ys-admin-menu' ),
			'submenu_bg'                => __( '子選單背景', 'ys-admin-menu' ),
			'submenu_text_color'        => __( '子選單文字', 'ys-admin-menu' ),
			'submenu_font_size'         => __( '子選單字級', 'ys-admin-menu' ),
			'submenu_line_height'       => __( '子選單行高', 'ys-admin-menu' ),
			'submenu_font_weight'       => __( '子選單字重', 'ys-admin-menu' ),
			'submenu_indent'            => __( '子選單縮排', 'ys-admin-menu' ),
			'submenu_hover_bg'          => __( '子選項滑過背景', 'ys-admin-menu' ),
			'opensub_bg'                => __( '展開中的選單背景', 'ys-admin-menu' ),
			'current_bg'                => __( '目前頁面的背景', 'ys-admin-menu' ),
			'section_label_color'       => __( '分組標籤文字', 'ys-admin-menu' ),
			'section_label_bg'          => __( '分組標籤背景', 'ys-admin-menu' ),
			'section_label_font_size'   => __( '分組標籤字級', 'ys-admin-menu' ),
			'section_label_font_weight' => __( '分組標籤字重', 'ys-admin-menu' ),
		];
		$sides = [ 'top' => __( '上', 'ys-admin-menu' ), 'right' => __( '右', 'ys-admin-menu' ), 'bottom' => __( '下', 'ys-admin-menu' ), 'left' => __( '左', 'ys-admin-menu' ) ];
		foreach ( [ 'section_label_padding' => __( '分組標籤內距', 'ys-admin-menu' ), 'section_label_margin' => __( '分組標籤外距', 'ys-admin-menu' ), 'menu_item_padding' => __( '選單項目內距', 'ys-admin-menu' ), 'submenu_item_padding' => __( '子選單項目內距', 'ys-admin-menu' ) ] as $key => $name ) {
			foreach ( $sides as $side => $word ) {
				$out[ $key . '_' . $side ] = $name . '（' . $word . '）';
			}
		}
		return $out;
	}
}
