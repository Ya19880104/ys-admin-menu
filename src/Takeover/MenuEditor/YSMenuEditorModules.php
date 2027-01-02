<?php
/**
 * v1.15.0：Admin Menu Editor 除了選單以外的功能，哪些真的有設定。
 *
 * 它掃過畫面就會建立選項，看到選項不算；要有實際的限制或改動才列。關掉的模組、這個版本沒有的模組也不列。
 * kind：exposes＝停用後有人會多看到或多做得到（整項不搬）；tidy＝只是整理畫面（列出來就好）。看不懂用途的一律當成 exposes。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorModules {

	/** 選項名 => 哪個版本有。 */
	private const OPTIONS = [
		'ws_ame_plugin_visibility' => 'both',
		'ws_ame_redirects'         => 'both',
		'ame_cpe_settings'         => 'both',
		'ame_cpe_restricted_items' => 'both',
		'ws_ame_dashboard_widgets' => 'pro',
		'ws_ame_meta_boxes'        => 'pro',
		'ws_ame_table_columns'     => 'pro',
		'ws_ame_dashboard_styler'  => 'pro',
		'ws_ame_tweak_settings'    => 'pro',
		'ws_ame_role_editor'       => 'pro',
	];

	/** 功能代號 => 設定放在哪個選項（放在文章、分類或主選項裡的不在這裡）。 */
	private const SAVED_IN = [
		'dashboard_widgets'   => 'ws_ame_dashboard_widgets',
		'meta_boxes'          => 'ws_ame_meta_boxes',
		'table_columns'       => 'ws_ame_table_columns',
		'redirects'           => 'ws_ame_redirects',
		'dashboard_styler'    => 'ws_ame_dashboard_styler',
		'tweaks'              => 'ws_ame_tweak_settings',
		'url_blocks'          => 'ws_ame_tweak_settings',
		'hide_others_posts'   => 'ws_ame_tweak_settings',
		'media_limits'        => 'ws_ame_tweak_settings',
		'plugin_visibility'   => 'ws_ame_plugin_visibility',
		'editable_roles'      => 'ws_ame_role_editor',
		'content_permissions' => 'ame_cpe_settings',
	];

	/** 文章、分類、前台選單項目上的設定：只數有幾筆，不讀內容。 */
	private const META = [ '_ame_cpe_post_policy' => 'postmeta', '_ame_cpe_term_policy' => 'termmeta', '_ame_nav_menu_visibility' => 'postmeta' ];

	/** 數到這裡就好。 */
	private const MAX_COUNT = 1000;

	/** 細目最多列幾個。 */
	private const MAX_ITEMS = 20;

	/** 只是整理畫面的調整；不在這裡的一律當成停用後會放寬。 */
	private const TIDY_TWEAKS = [ 'hide-screen-meta-links', 'hide-screen-options', 'hide-help-panel', 'hide-all-admin-notices', 'hide-gutenberg-options', 'hide-gutenberg-fs-wp-logo', 'show-environment-in-toolbar', 'environment-dependent-colors', 'hide-inserter-media-tab', 'hide-block-patterns', 'hide-patterns-tab-with-css', 'disable-remote-patterns', 'unregister-all-patterns', 'disable-gutenberg-welcome-guide', 'disable-gutenberg-block-locking', 'disable-gutenberg-code-editor', 'move-active-plugins-to-top', 'plugins-default-to-active-view' ];

	/** @return string[] 這個版本會用到的選項。 */
	public static function options( string $edition ): array {
		return array_keys( array_filter( self::OPTIONS, static fn( string $in ): bool => 'both' === $in || 'free' !== $edition ) );
	}

	/** 這些功能的設定放在哪些選項。 @param string[] $ids @return string[] */
	public static function options_of( array $ids ): array {
		return array_values( array_unique( array_intersect_key( self::SAVED_IN, array_flip( $ids ) ) ) );
	}

	/** 內容權限與前台選單各有幾筆。 @return array<string,int> */
	public static function counts(): array {
		global $wpdb;
		$out = [];
		foreach ( self::META as $key => $table ) {
			$name        = 'termmeta' === $table ? $wpdb->termmeta : $wpdb->postmeta;
			$out[ $key ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( SELECT 1 FROM {$name} WHERE meta_key = %s LIMIT %d ) ys_some", $key, self::MAX_COUNT ) ); // phpcs:ignore WordPress.DB -- 只數有幾筆；表名是固定的兩個。
		}
		return $out;
	}

	/** 這個模組有沒有開；沒寫＝有開。 @param array<string,mixed> $option */
	public static function is_on( array $option, string $module ): bool {
		$list = $option['is_active_module'] ?? null;
		return ! is_array( $list ) || ! isset( $list[ $module ] ) || (bool) $list[ $module ];
	}

	/**
	 * @param array<string,mixed> $option  主選項。
	 * @param array<string,mixed> $modules 選項名 => 解開後的內容；META 那幾個是筆數。
	 * @return array{modules:array<int,array{id:string,kind:string,count:int,items:string[],data:array}>,problems:array<int,array>}
	 *   problems：有內容但讀不懂的，不知道停用後會不會放寬，不能搬。
	 */
	public static function found( array $option, array $modules, bool $pro ): array {
		$bad = [];
		$get = static function ( string $name, string $module ) use ( $option, $modules, $pro, &$bad ): array {
			if ( ( ! $pro && 'both' !== self::OPTIONS[ $name ] ) || ! self::is_on( $option, $module ) ) {
				return [];
			}
			$value = YSMenuEditorReader::unpack( $modules[ $name ] ?? null );
			if ( is_string( $value ) && strlen( trim( $value ) ) > 1 ) {
				$bad[] = $name;
			}
			return is_array( $value ) ? $value : [];
		};
		$out = [
			self::widgets( $get( 'ws_ame_dashboard_widgets', 'dashboard-widget-editor' ) ),
			self::boxes( $get( 'ws_ame_meta_boxes', 'metaboxes' ) ),
			self::columns( $get( 'ws_ame_table_columns', 'table-columns' ) ),
			self::row( 'redirects', 'tidy', self::leaves( (array) ( $get( 'ws_ame_redirects', 'redirector' )['redirects'] ?? [] ) ) ),
			self::styler( $get( 'ws_ame_dashboard_styler', 'dashboard-styler' ) ),
		];
		$out = array_merge(
			$out,
			self::tweaks( $get( 'ws_ame_tweak_settings', 'tweaks' ), self::is_on( $option, 'hide-others-posts' ) ),
			[
				self::plugins( $get( 'ws_ame_plugin_visibility', 'plugin-visibility' ) ),
				self::roles( $get( 'ws_ame_role_editor', 'role-editor' ) ),
			]
		);
		if ( self::is_on( $option, 'content-permission' ) && empty( $get( 'ame_cpe_settings', 'content-permission' )['enforcementDisabled'] ) ) {
			$posts = (array) ( $get( 'ame_cpe_restricted_items', 'content-permission' )['posts'] ?? [] );
			$out[] = self::row( 'content_permissions', 'exposes', [], max( count( $posts ), (int) ( $modules['_ame_cpe_post_policy'] ?? 0 ) ) + (int) ( $modules['_ame_cpe_term_policy'] ?? 0 ) );
		}
		if ( $pro && self::is_on( $option, 'nav-menu-visibility' ) ) {
			$out[] = self::row( 'nav_menus', 'exposes', [], (int) ( $modules['_ame_nav_menu_visibility'] ?? 0 ) );
		}
		if ( $pro && self::is_on( $option, 'super-users' ) ) {
			$out[] = self::row( 'hidden_users', 'exposes', [], count( array_filter( (array) ( $option['super_users'] ?? [] ) ) ) );
		}
		return [
			'modules'  => array_values( array_filter( $out ) ),
			'problems' => [] === $bad ? [] : [ YSTakeoverText::line( 'ame_unreadable', [], array_values( array_unique( $bad ) ) ) ],
		];
	}

	/**
	 * @param string[]                 $items
	 * @param array<string,mixed>      $data
	 * @return array{id:string,kind:string,count:int,items:string[],data:array}|null 沒有設定是 null。
	 */
	private static function row( string $id, string $kind, array $items, ?int $count = null, array $data = [] ): ?array {
		$count ??= count( $items );
		$items   = array_values( array_unique( array_filter( array_map( static fn( $text ): string => trim( wp_strip_all_tags( (string) $text ) ), $items ), 'strlen' ) ) );
		return $count < 1 ? null : [ 'id' => $id, 'kind' => $kind, 'count' => $count, 'items' => array_slice( $items, 0, self::MAX_ITEMS ), 'data' => $data ];
	}

	/** 有沒有人（角色或帳號）是這個值。 @param mixed $list */
	private static function has( $list, bool $value ): bool {
		foreach ( is_array( $list ) ? $list : [] as $can ) {
			if ( is_scalar( $can ) && (bool) $can === $value ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $list @return array<string,bool> */
	private static function flags( $list ): array {
		return array_map( 'boolval', array_filter( is_array( $list ) ? $list : [], 'is_scalar' ) );
	}

	/** 控制台小工具。 @param array<string,mixed> $data */
	private static function widgets( array $data ): ?array {
		$list  = [];
		$names = [];
		foreach ( (array) ( $data['widgets'] ?? [] ) as $widget ) {
			$type   = (string) ( $widget['widgetType'] ?? 'wrapper' );
			$inner  = (array) ( $widget['wrappedWidget'] ?? [] );
			$grant  = self::flags( $widget['grantAccess'] ?? null );
			$custom = 0 === strpos( $type, 'custom' );
			if ( ! $custom && ! self::has( $grant, false ) ) {
				continue;
			}
			$id      = (string) ( $widget['id'] ?? $inner['id'] ?? '' );
			$title   = (string) ( $widget['title'] ?? '' );
			$title   = trim( wp_strip_all_tags( '' === $title ? (string) ( $inner['title'] ?? '' ) : $title ) );
			$names[] = '' === $title ? $id : $title;
			$list[]  = [ 'id' => $id, 'title' => '' === $title ? $id : $title, 'grant' => $grant, 'custom' => $custom ];
		}
		$welcome = self::flags( $data['welcomePanel']['grantAccess'] ?? null );
		if ( self::has( $welcome, false ) ) {
			$names[] = __( '歡迎面板', 'ys-admin-menu' );
		} else {
			$welcome = [];
		}
		return self::row( 'dashboard_widgets', 'tidy', $names, null, [ 'widgets' => $list, 'welcome' => $welcome ] );
	}

	/** 編輯畫面的區塊。 @param array<string,mixed> $data */
	private static function boxes( array $data ): ?array {
		$names = [];
		foreach ( (array) ( $data['screens'] ?? [] ) as $groups ) {
			foreach ( is_array( $groups ) ? $groups : [] as $boxes ) {
				foreach ( is_array( $boxes ) ? $boxes : [] as $id => $box ) {
					if ( is_array( $box ) && ( self::has( $box['grantAccess'] ?? null, false ) || self::has( $box['defaultVisibility'] ?? null, ! empty( $box['isHiddenByDefault'] ) ) ) ) {
						$names[] = (string) ( $box['title'] ?? $id );
					}
				}
			}
		}
		return self::row( 'meta_boxes', 'tidy', $names );
	}

	/** 列表的欄位。 @param array<string,mixed> $data */
	private static function columns( array $data ): ?array {
		$names = [];
		foreach ( (array) ( $data['screens'] ?? [] ) as $screen => $groups ) {
			foreach ( is_array( $groups ) ? $groups : [] as $name => $rows ) {
				if ( 'customOrderEnabled' === $name ) {
					$names = self::has( $rows, true ) ? array_merge( $names, [ (string) $screen ] ) : $names;
					continue;
				}
				foreach ( is_array( $rows ) ? $rows : [] as $id => $row ) {
					if ( is_array( $row ) && self::has( $row['enabledForActor'] ?? null, false ) ) {
						$names[] = (string) ( $row['title'] ?? $id );
					}
				}
			}
		}
		return self::row( 'table_columns', 'tidy', $names );
	}

	/** 控制台樣式。 @param array<string,mixed> $data */
	private static function styler( array $data ): ?array {
		$set = static function ( $value ) use ( &$set ): bool {
			return is_array( $value ) ? [] !== array_filter( $value, $set ) : null !== $value && '' !== $value;
		};
		unset( $data['lastModified'], $data['lastModifiedOn'], $data['_lastModified'] );
		return self::row( 'dashboard_styler', 'tidy', [], count( array_filter( $data, $set ) ) );
	}

	/**
	 * 「Tweaks」裡有開的，依用途分開列。
	 *
	 * @param array<string,mixed> $data
	 * @return array<int,array|null>
	 */
	private static function tweaks( array $data, bool $others_on ): array {
		$groups = [ 'tidy' => [], 'exposes' => [], 'others' => [], 'media' => [] ];
		foreach ( (array) ( $data['tweaks'] ?? [] ) as $id => $tweak ) {
			$id = (string) $id;
			if ( ! is_array( $tweak ) || ! self::has( $tweak['enabledForActor'] ?? null, true ) || 'mr-all-container' === $id ) {
				continue;
			}
			$name = (string) ( $tweak['label'] ?? $id );
			if ( 0 === strpos( $id, 'ame_hide_others_posts-' ) ) {
				if ( $others_on ) {
					$groups['others'][] = substr( $id, 22 );
				}
			} elseif ( 0 === strpos( $id, 'mr-' ) ) {
				$groups['media'][] = $name;
			} else {
				$groups[ in_array( $id, self::TIDY_TWEAKS, true ) ? 'tidy' : 'exposes' ][] = $name;
			}
		}
		$urls = [];
		foreach ( (array) ( $data['featureData']['url-blocks']['blocks'] ?? [] ) as $block ) {
			$list = trim( (string) ( $block['urlList'] ?? '' ) );
			if ( '' !== $list && self::has( $block['enabledForActor'] ?? null, true ) ) {
				$urls[] = '' === trim( (string) ( $block['title'] ?? '' ) ) ? strtok( $list, "\r\n" ) : (string) $block['title'];
			}
		}
		return [
			self::row( 'tweaks', 'tidy', $groups['tidy'] ),
			self::row( 'tweaks', 'exposes', $groups['exposes'] ),
			self::row( 'url_blocks', 'exposes', $urls ),
			self::row( 'hide_others_posts', 'exposes', $groups['others'] ),
			self::row( 'media_limits', 'exposes', $groups['media'] ),
		];
	}

	/** 外掛清單對誰藏哪一支；它自己那一列不算（看 limits.hides_plugin_row）。 @param array<string,mixed> $data */
	private static function plugins( array $data ): ?array {
		$names = [];
		foreach ( (array) ( $data['plugins'] ?? [] ) as $file => $about ) {
			if ( is_array( $about ) && 1 !== preg_match( '#(?:^|/)menu-editor\.php$#', (string) $file ) && ( empty( $about['isVisibleByDefault'] ?? true ) || self::has( $about['grantAccess'] ?? null, false ) ) ) {
				$names[] = '' === (string) ( $about['customName'] ?? '' ) ? (string) $file : (string) $about['customName'];
			}
		}
		if ( self::has( $data['grantAccessByDefault'] ?? null, false ) ) {
			$names[] = __( '之後新裝的外掛', 'ys-admin-menu' );
		}
		return self::row( 'plugin_visibility', 'exposes', $names );
	}

	/** 角色編輯器裡「這個角色只能指派哪些角色給別人」。角色本身的能力是 WordPress 的，停用後不變。 @param array<string,mixed> $data */
	private static function roles( array $data ): ?array {
		$names = [];
		foreach ( (array) ( $data['editableRoles'] ?? [] ) as $actor => $about ) {
			if ( 'user-defined-list' === ( $about['strategy'] ?? '' ) ) {
				$names[] = substr( (string) strstr( (string) $actor, ':' ), 1 );
			}
		}
		return self::row( 'editable_roles', 'exposes', $names );
	}

	/** 每一條設定（最底層的那一層陣列）算一條。 @param array<int|string,mixed> $list @return string[] */
	private static function leaves( array $list ): array {
		$out = [];
		foreach ( $list as $key => $value ) {
			if ( is_array( $value ) && [] !== array_filter( $value, 'is_array' ) ) {
				$out = array_merge( $out, self::leaves( $value ) );
			} elseif ( is_array( $value ) && [] !== $value ) {
				$out[] = (string) ( $value['urlTemplate'] ?? $key );
			}
		}
		return $out;
	}
}
