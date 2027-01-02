<?php
/**
 * v1.15.0：Admin Menu Editor 選單以外的設定 → 誰能使用本外掛、控制台小工具、分組標題的樣式；搬不過來的功能列成清單。純計算。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Dashboard\YSDashboardWidgets;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorSettings {

	/**
	 * @param array<string,mixed> $source
	 * @param array<string,mixed> $site
	 * @param array<string,mixed> $base     我們現在的設定。
	 * @param bool                $headings 有沒有搬分組標題。
	 * @return array{access:?array,dashboard_widgets:?array,theme:?array,moves:array,look:array,narrow:array,lost:array,stop:array}
	 */
	public static function convert( array $source, array $site, array $base, YSMenuEditorAccess $who, bool $headings ): array {
		$out           = [ 'access' => null, 'dashboard_widgets' => null, 'theme' => null, 'moves' => [], 'look' => [], 'narrow' => [], 'lost' => [], 'stop' => [] ];
		$out['access'] = self::access( $source['limits'], $site, (array) ( $base['access'] ?? [] ), $who, $out );
		self::features( $source, $out );
		foreach ( $source['modules'] as $module ) {
			if ( 'dashboard_widgets' === $module['id'] ) {
				$out['dashboard_widgets'] = self::widgets( $module['data'], $site, (array) ( $base['dashboard_widgets'] ?? [] ), $out );
			}
		}
		if ( $headings ) {
			$out['theme'] = self::theme( $source['look']['headings'], (array) ( $base['theme'] ?? [] ) );
		}
		return $out;
	}

	/** 能用它的人要有的能力。 @param array{mode:string,capability:string} $limits */
	public static function owner_cap( array $limits ): string {
		return 'super_admin' === $limits['mode'] ? 'delete_users' : ( 'capability' === $limits['mode'] ? $limits['capability'] : 'manage_options' ); // 單站的超級管理員看 delete_users。
	}

	/**
	 * 誰能使用本外掛。它給全部管理員用時不動。
	 *
	 * @param array<string,mixed> $limits
	 * @param array<string,mixed> $site
	 * @param array<string,mixed> $base
	 * @param array<string,mixed> $out
	 * @return array{mode:string,user_ids:int[],hide_plugin_row:bool}|null
	 */
	private static function access( array $limits, array $site, array $base, YSMenuEditorAccess $who, array &$out ): ?array {
		$names = [];
		if ( 'specific_user' === $limits['mode'] ) {
			$person = $who->person( $limits['user_id'] );
			if ( null === $person ) {
				$out['stop'][] = YSTakeoverText::line( 'owner_missing' );
				return null;
			}
			if ( true !== $who->has( $person['caps'], 'manage_options' ) ) {
				$out['stop'][] = YSTakeoverText::line( 'owner_not_admin', [ 'who' => $person['label'] ] );
				return null;
			}
			$ids = [ $limits['user_id'] ];
		} else {
			$cap    = self::owner_cap( $limits );
			if ( null === $who->has( [], $cap ) ) { // 站上沒有人有過這個能力，不知道是誰。
				$out['stop'][] = YSTakeoverText::line( 'owner_none', [ 'cap' => $cap ] );
				return null;
			}
			$admins = array_filter( (array) ( $site['people'] ?? [] ), static fn( array $person ): bool => $person['count'] > 0 && true === $who->has( $person['caps'], 'manage_options' ) );
			if ( [] === array_filter( $admins, static fn( array $person ): bool => true !== $who->has( $person['caps'], $cap ) ) ) {
				return null;
			}
			$ids = array_values( array_intersect( $who->people_with( 'manage_options' ), $who->people_with( $cap ) ) );
			if ( [] === array_filter( $admins, static fn( array $person ): bool => true === $who->has( $person['caps'], $cap ) ) ) {
				$out['stop'][] = YSTakeoverText::line( 'owner_none', [ 'cap' => $cap ] );
				return null;
			}
			if ( count( $ids ) > YSAccess::MAX_USERS || count( $who->people_with( 'manage_options' ) ) < array_sum( array_column( $admins, 'count' ) ) ) { // 管理員太多，沒有全部列出來。
				$out['stop'][] = YSTakeoverText::line( 'owner_too_many', [ 'n' => YSAccess::MAX_USERS ] );
				return null;
			}
		}
		$had = YSAccess::sanitize( $base );
		if ( 'users' === $had['mode'] ) {
			$ids = array_values( array_intersect( $ids, $had['user_ids'] ) );
			if ( [] === $ids ) {
				$out['stop'][] = YSTakeoverText::line( 'owner_conflict' );
				return null;
			}
		}
		foreach ( $ids as $id ) {
			$names[] = $who->person( $id )['label'] ?? (string) $id;
		}
		$out['moves'][] = YSTakeoverText::line( 'moved_access', [ 'n' => count( $ids ) ], $names );
		return YSAccess::sanitize( [ 'mode' => 'users', 'user_ids' => $ids, 'hide_plugin_row' => $had['hide_plugin_row'] || ( 'specific_user' === $limits['mode'] && $limits['hides_plugin_row'] ) ] );
	}

	/**
	 * 沒有對應的功能：停用後有人會多看到或多做得到的不能搬，只是整理畫面的列出來。
	 *
	 * @param array<string,mixed> $source
	 * @param array<string,mixed> $out
	 */
	private static function features( array $source, array &$out ): void {
		$names = self::names();
		$open  = [];
		foreach ( $source['modules'] as $module ) {
			$name = $names[ $module['id'] ] ?? $module['id'];
			if ( 'exposes' === $module['kind'] ) {
				$open[] = $name . ( [] === $module['items'] ? '' : '：' . implode( '、', array_slice( $module['items'], 0, 5 ) ) . ( count( $module['items'] ) > 5 ? '…' : '' ) );
			} elseif ( 'dashboard_widgets' !== $module['id'] ) {
				$out['lost'][] = YSTakeoverText::line( 'lost_module', [ 'feature' => $name ], $module['items'] );
			}
		}
		$bars = false;
		foreach ( $source['look']['hides'] as $part => $who ) {
			if ( in_array( false, $who, true ) ) { // false＝對他藏起來。
				if ( 'adminMenu' === $part ) {
					$open[] = $names['side'];
				} else {
					$bars = true;
				}
			}
		}
		if ( $bars ) {
			$out['lost'][] = YSTakeoverText::line( 'lost_module', [ 'feature' => $names['bar'] ] );
		}
		if ( [] !== $open ) {
			$out['stop'][] = YSTakeoverText::line( 'exposes', [], $open );
		}
		$gone = [];
		foreach ( $source['granted'] as $actor => $caps ) {
			foreach ( array_keys( array_filter( $caps, static fn( bool $can ): bool => ! $can ) ) as $cap ) {
				$gone[] = substr( (string) $actor, (int) strpos( (string) $actor, ':' ) + 1 ) . '：' . $cap;
			}
		}
		if ( [] !== $gone ) {
			$out['stop'][] = YSTakeoverText::line( 'caps_removed', [], $gone );
		}
	}

	/** @return array<string,string> */
	private static function names(): array {
		return [
			'dashboard_widgets'   => __( '控制台小工具', 'ys-admin-menu' ),
			'meta_boxes'          => __( '編輯畫面的區塊', 'ys-admin-menu' ),
			'table_columns'       => __( '列表的欄位', 'ys-admin-menu' ),
			'redirects'           => __( '登入後轉址', 'ys-admin-menu' ),
			'dashboard_styler'    => __( '控制台樣式', 'ys-admin-menu' ),
			'tweaks'              => __( '藏後台的個別元件', 'ys-admin-menu' ),
			'url_blocks'          => __( '擋指定的網址', 'ys-admin-menu' ),
			'hide_others_posts'   => __( '看不到別人的文章', 'ys-admin-menu' ),
			'media_limits'        => __( '媒體庫的限制', 'ys-admin-menu' ),
			'plugin_visibility'   => __( '外掛清單只給某些人看', 'ys-admin-menu' ),
			'editable_roles'      => __( '能指派哪些角色', 'ys-admin-menu' ),
			'content_permissions' => __( '文章與分類的權限', 'ys-admin-menu' ),
			'nav_menus'           => __( '前台選單只給某些人看', 'ys-admin-menu' ),
			'hidden_users'        => __( '隱藏的使用者', 'ys-admin-menu' ),
			'side'                => __( '藏整個側欄', 'ys-admin-menu' ),
			'bar'                 => __( '藏工具列', 'ys-admin-menu' ),
			'own_widgets'         => __( '自訂的控制台小工具', 'ys-admin-menu' ),
		];
	}

	/**
	 * 控制台小工具：我們只能對所有人藏，有人看不到的就整個藏起來。
	 *
	 * @param array{widgets?:array,welcome?:array<string,bool>} $data
	 * @param array<string,mixed>                               $site
	 * @param array<string,mixed>                               $base
	 * @param array<string,mixed>                               $out
	 * @return array{version:int,hidden:string[],hide_welcome:bool}|null
	 */
	private static function widgets( array $data, array $site, array $base, array &$out ): ?array {
		$had    = YSDashboardWidgets::sanitize( $base );
		$new    = $had;
		$titles = [];
		$some   = []; // 現在還有人看得到的。
		$people = [];
		$own    = [];
		$bad    = [];
		$inside = array_filter( (array) ( $site['roles'] ?? [] ), static fn( array $role, $id ): bool => [] !== array_diff( array_map( 'strval', array_keys( array_filter( (array) $role['caps'] ) ) ), [ 'read', 'level_0', (string) $id ] ), ARRAY_FILTER_USE_BOTH ); // 只能讀的角色不進後台。
		$check  = static function ( array $grant, string $title ) use ( $inside, &$some, &$people, &$titles ): bool {
			if ( ! in_array( false, $grant, true ) ) {
				return false;
			}
			$see = array_filter( $inside, static fn( $id ): bool => $grant[ 'role:' . $id ] ?? true, ARRAY_FILTER_USE_KEY );
			if ( [] === array_diff_key( $inside, $see ) && [] === array_filter( $grant, static fn( bool $can, string $actor ): bool => ! $can && 0 === strpos( $actor, 'user:' ), ARRAY_FILTER_USE_BOTH ) ) {
				return false; // 被擋的角色本來就不進後台。
			}
			$titles[] = $title;
			if ( [] !== $see || in_array( true, $grant, true ) ) {
				$some[] = $title;
				$people = array_merge( $people, array_column( $see, 'name' ) );
			}
			return true;
		};
		foreach ( (array) ( $data['widgets'] ?? [] ) as $widget ) {
			$title = '' !== $widget['title'] ? $widget['title'] : $widget['id'];
			if ( $widget['custom'] ) {
				$own[] = $title;
			} elseif ( ! in_array( false, $widget['grant'], true ) ) {
				continue;
			} elseif ( ! YSDashboardWidgets::valid_id( $widget['id'] ) ) {
				$bad[] = $title;
			} elseif ( $check( $widget['grant'], $title ) ) {
				$new['hidden'][] = $widget['id'];
			}
		}
		if ( $check( (array) ( $data['welcome'] ?? [] ), __( '歡迎面板', 'ys-admin-menu' ) ) ) {
			$new['hide_welcome'] = true;
		}
		$names = self::names();
		if ( [] !== $titles ) {
			$out['moves'][] = YSTakeoverText::line( 'moved_widget', [ 'n' => count( $titles ) ], $titles );
		}
		if ( [] !== $some ) {
			$out['narrow'][] = YSTakeoverText::line( 'widget_all', [], $some, array_values( array_unique( $people ) ) );
		}
		if ( [] !== $own ) {
			$out['lost'][] = YSTakeoverText::line( 'lost_module', [ 'feature' => $names['own_widgets'] ], $own );
		}
		if ( [] !== $bad ) {
			$out['lost'][] = YSTakeoverText::line( 'lost_module', [ 'feature' => $names['dashboard_widgets'] ], $bad );
		}
		$new = YSDashboardWidgets::sanitize( $new );
		return $new === $had ? null : $new;
	}

	/**
	 * 分組標題的樣式：只補店家在我們這邊沒設過的。
	 *
	 * @param array<string,mixed> $look
	 * @param array<string,mixed> $base
	 * @return array<string,mixed>|null
	 */
	private static function theme( array $look, array $base ): ?array {
		$new   = [];
		$color = static fn( string $kind ): string => 'custom' === ( $look[ $kind . 'Type' ] ?? '' ) && is_string( $look[ $kind ] ?? null ) ? (string) sanitize_hex_color( $look[ $kind ] ) : '';
		foreach ( [ 'section_label_color' => $color( 'textColor' ), 'section_label_bg' => $color( 'backgroundColor' ) ] as $key => $value ) {
			if ( '' !== $value ) {
				$new[ $key ] = $value;
			}
		}
		$limit = static fn( $value, int $low, int $high ): int => (int) max( $low, min( $high, (float) $value ) );
		if ( 'px' === ( $look['fontSizeUnit'] ?? '' ) && is_numeric( $look['fontSizeValue'] ?? null ) && $look['fontSizeValue'] > 0 ) {
			$new['section_label_font_size'] = $limit( $look['fontSizeValue'], 8, 24 );
		}
		$weight = [ 'normal' => 400, 'bold' => 700 ][ is_string( $look['fontWeight'] ?? null ) ? $look['fontWeight'] : '' ] ?? null;
		if ( null !== $weight ) {
			$new['section_label_font_weight'] = $weight;
		}
		foreach ( 'custom' === ( $look['paddingType'] ?? '' ) ? [ 'top' => 40, 'right' => 60, 'bottom' => 40, 'left' => 60 ] : [] as $side => $high ) {
			if ( is_numeric( $look[ 'padding' . ucfirst( $side ) ] ?? null ) ) {
				$new[ 'section_label_padding_' . $side ] = $limit( $look[ 'padding' . ucfirst( $side ) ], 0, $high );
			}
		}
		$new = array_diff_key( $new, $base );
		return [] === $new ? null : $base + $new;
	}
}
