<?php
/**
 * v1.15.0：接手 Admin Menu Editor 的清單：轉換（YSMenuEditorConverter）＋替每一種帳號算搬之前與搬完後（YSTakeoverPreview）。只算，不寫入。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;
use YangSheep\AdminMenu\Takeover\YSTakeoverPeople;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorPlan {

	/** 一人多角色、有個人能力的帳號最多列幾個；超過就一個都不列（只列一部分，沒列到的會跟試算的那一個人不同）。 */
	private const MAX_ACCOUNTS = 1000;

	/** 不能搬的那一句最多寫幾種帳號；各自多看到哪幾頁列在 wider。 */
	private const MOST_NAMES = 5;

	/**
	 * @param array<string,mixed> $source  YSMenuEditorReader 的結果。
	 * @param array<string,mixed> $base    要當底的我們的設定：{ config、access、dashboard_widgets、theme }，沒有的是 []。
	 * @param array<string,mixed> $now     搬之前真正在用的設定，同上；多半跟 $base 一樣。
	 * @param int                 $seconds 最多算幾秒；0＝不限。
	 * @param string[]            $leaving 這一輪會一起停用的其他工作（YSMenuEditorList::from() 用）。
	 * @return array{
	 *     ours:array{config:?array,access:?array,dashboard_widgets:?array,theme:?array},hash:string,
	 *     moves:array<int,array>,look:array<int,array>,narrower:array<int,array>,wider:array<int,array>,lost:array<int,array>,blocks:array<int,array>,
	 *     checked:array{people:int,pages:int}|null,seen:array<string,array>
	 * }
	 *   ours、hash：見 YSMenuEditorConverter::convert()。checked：試算算了幾種人、幾頁；已經知道不能搬就不試算，是 null。seen：搬之前每個人看得到的，搬完核對用。
	 * @throws \RuntimeException 沒有擷取到原始選單（no_menu）。
	 */
	public static function make( array $source, array $base, array $now, int $seconds, array $leaving = [] ): array {
		$raw  = YSTakeoverMenu::raw();
		$site = self::site( $source, [ $base, $now ] );
		$made = YSMenuEditorConverter::convert( $source, $raw, $site, $base );
		$out  = [
			'ours'     => $made['ours'],
			'hash'     => $made['hash'],
			'moves'    => $made['moves'],
			'look'     => $made['look'],
			'narrower' => $made['narrow'],
			'wider'    => [],
			'lost'     => $made['lost'],
			'blocks'   => array_merge( $source['problems'], $site['problems'], $made['stop'] ),
			'checked'  => null,
			'seen'     => [],
		];
		if ( [] !== $out['blocks'] ) {
			return $out;
		}
		$new  = [ 'config' => $made['ours']['config'] ?? $base['config'], 'access' => $made['ours']['access'] ?? $base['access'] ];
		$seen = YSTakeoverPreview::run( $source, $raw, $site, [ 'config' => $now['config'], 'access' => $now['access'] ], $new, $seconds );
		$out  = array_merge( $out, YSMenuEditorList::from( $made, $seen, $leaving, $source['active'] ), [ 'blocks' => $seen['problems'] ] );
		if ( [] !== $seen['wider'] ) {
			$pages           = array_column( $seen['wider'], 'title', 'id' );
			$who             = array_values( array_unique( array_column( $seen['wider'], 'label' ) ) );
			$some            = implode( '、', array_slice( $who, 0, self::MOST_NAMES ) ) . ( count( $who ) > self::MOST_NAMES ? '等 ' . count( $who ) . ' 種帳號' : '' );
			$out['blocks'][] = YSTakeoverText::line( 'would_widen', [ 'who' => $some, 'n' => count( $pages ) ], array_values( $pages ), $who );
			if ( 'free' !== $source['edition'] ) { // 免費版不能照帳號、角色設。
				$out['blocks'][] = YSTakeoverText::line( $source['active'] ? 'widen_ways' : 'widen_ways_off' );
			}
		}
		$out['checked'] = [ 'people' => $seen['people'], 'pages' => $seen['pages'] ];
		$out['seen']    = $seen['before_seen'];
		return $out;
	}

	/**
	 * 站上的人（YSTakeoverPeople::site()），加上 accounts：要逐個對的帳號（YSMenuEditorAccess 用）。
	 *
	 * @param array<string,mixed>            $source
	 * @param array<int,array<string,mixed>> $ours   我們的設定；裡面點名的帳號也要自己算一次。
	 * @return array<string,mixed>
	 */
	public static function site( array $source, array $ours ): array {
		$limits = $source['limits'];
		$ids    = [ (int) $limits['user_id'] ];
		foreach ( $ours as $set ) {
			$ids = array_merge( $ids, YSAccess::sanitize( $set['access'] )['user_ids'], self::named_in( $set['config'] ) );
		}
		$site             = YSTakeoverPeople::site( $source['actors'], array_values( array_unique( array_filter( $ids ) ) ) );
		$site['accounts'] = self::accounts( $site['roles'], ! in_array( $limits['mode'], [ 'manage_options', 'specific_user' ], true ) );
		return $site;
	}

	/**
	 * 我們的選單設定裡點名的帳號：規則的名單、僅限本人、使用者覆寫。
	 *
	 * @param array<string,mixed> $config
	 * @return int[]
	 */
	private static function named_in( array $config ): array {
		$ids  = [];
		$rows = array_merge( (array) ( $config['wp_native']['items'] ?? [] ), (array) ( $config['ys_cart']['items'] ?? [] ) );
		foreach ( array_filter( $rows, 'is_array' ) as $row ) {
			$ids[] = $row['self_only_uid'] ?? 0;
			foreach ( array_merge( [ $row ], array_filter( (array) ( $row['access_also'] ?? [] ), 'is_array' ) ) as $rule ) {
				$access = YSMenuRouter::sanitize_access( $rule['access'] ?? null );
				$ids    = array_merge( $ids, $access['allow']['users'] ?? [], $access['deny']['users'] ?? [] );
			}
		}
		$ids = array_merge( $ids, array_column( array_filter( (array) ( $config['user_overrides']['items'] ?? [] ), 'is_array' ), 'user_id' ), array_keys( (array) ( $config['wp_native']['user_overrides'] ?? [] ) ) );
		return array_values( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) );
	}

	/**
	 * 一人多角色、有個人能力的帳號；$admins 時再加上全部管理員。
	 *
	 * @param array<string,array{name:string,caps:array<string,bool>}> $roles
	 * @return array<int,array{id:int,login:string,label:string,roles:string[],caps:array<string,bool>}>
	 */
	private static function accounts( array $roles, bool $admins ): array {
		global $wpdb;
		$which = [ "( m.meta_value NOT LIKE 'a:0:%%' AND m.meta_value NOT LIKE 'a:1:%%' )" ];
		foreach ( $admins ? $roles : [] as $role => $about ) {
			if ( ! empty( $about['caps']['manage_options'] ) ) {
				$which[] = $wpdb->prepare( 'm.meta_value LIKE %s', '%' . $wpdb->esc_like( '"' . $role . '"' ) . '%' );
			}
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 條件是固定的字或剛 prepare() 過的；一次請求只查一次。
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.ID AS id, u.user_login AS login, u.display_name AS label, m.meta_value AS caps
				FROM {$wpdb->usermeta} m INNER JOIN {$wpdb->users} u ON u.ID = m.user_id
				WHERE m.meta_key = %s AND ( " . implode( ' OR ', $which ) . ' ) ORDER BY u.ID LIMIT %d',
				$wpdb->get_blog_prefix() . 'capabilities',
				self::MAX_ACCOUNTS + 1
			)
		);
		// phpcs:enable
		$out = [];
		foreach ( is_array( $rows ) && count( $rows ) <= self::MAX_ACCOUNTS ? $rows : [] as $row ) {
			$caps = is_serialized( $row->caps ) ? @unserialize( $row->caps, [ 'allowed_classes' => false ] ) : []; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- 壞掉的當成沒有角色。
			$caps = array_map( 'boolval', is_array( $caps ) ? $caps : [] );
			$out[] = [ 'id' => (int) $row->id, 'login' => (string) $row->login, 'label' => (string) $row->label, 'roles' => array_map( 'strval', array_keys( array_intersect_key( $caps, $roles ) ) ), 'caps' => $caps ];
		}
		return $out;
	}
}
