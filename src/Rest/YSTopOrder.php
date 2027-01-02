<?php
/**
 * v1.13.0：頂層選單的順序與分組標籤從設定頁存進設定（主選單、全部選單兩個分頁共用）。
 *
 * 左側選單的頂層順序只有一份：wp_native.items。以前只有主選單分頁會寫它，全部選單分頁拖頂層、加分隔列都沒有作用；
 * 現在兩個分頁都帶著「開頁當下的先後」與「現在的先後」（payload 的 top_order），這裡判斷店家真的改了什麼：
 *   - 沒改：順序一格都不寫。主選單分頁從沒存過順序的站，存全部選單分頁不會突然被固定住。
 *   - 改了：照頁面上的先後寫。沒列在頁面上的選單（外掛停用中、這個帳號看不到）留在原本的選單後面。
 *   - 這一頁打開之後，別的分頁或別人先存過順序（state() 對不起來）：已存的先後為底，只搬這一頁動過的。
 *
 * top_order 的格式：
 *   state       開頁（或上次存成功）時的指紋。
 *   renumbered  這一頁拖拉過、整張重編過數字（數字變了不等於先後變了）。
 *   shown       開頁（或上次存成功）時由上到下：{ slug, order } 或標籤 { title, order }。
 *   items       現在由上到下：{ slug, order, moved?, pinned? } 或標籤 { title, order, was, moved? }。
 *               was＝它是 shown 的第幾個（新加的是 null）；moved＝這一頁拖過；pinned＝複製／移到主選單的項目（可以指定接在誰後面）。
 *   base        v1.14.0：開頁當下左側選單正在用建議排序時的那一份先後（base()；沒在用就不帶）。
 *
 * @package YangSheep\AdminMenu\Rest
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Rest;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;

defined( 'ABSPATH' ) || exit;

final class YSTopOrder {

	/**
	 * 已存的頂層順序的指紋：先後、數字、標籤文字、指定的位置有變才會變；名稱、角色這些不算。
	 *
	 * @param array<int|string, mixed> $stored wp_native.items[]
	 */
	public static function state( array $stored ): string {
		$out = [];
		foreach ( self::by_number( $stored ) as $row ) {
			if ( ! empty( $row['separator'] ) ) {
				$out[] = [ '', (string) ( $row['title'] ?? '' ), (int) ( $row['order'] ?? 0 ) ];
			} elseif ( isset( $row['order'] ) || isset( $row['after'] ) ) {
				$out[] = [ self::key( $row ), $row['order'] ?? null, $row['after'] ?? null ];
			}
		}
		return [] === $out ? 'none' : md5( (string) wp_json_encode( $out ) );
	}

	/**
	 * v1.14.0：建議排序的先後，放在頁面上、存檔時帶回來：{ slug, order } 或標籤 { title, order }。
	 *
	 * 存檔的請求沒有左側選單，不知道這個站登記了哪些頂層；沒列在這一頁上的（別的帳號才看得到的）也要記得原本排在哪一組。
	 *
	 * @param array<int, array<string, mixed>> $rows YSMenuRouter::suggested_rows()。
	 * @return array<int, array<string, mixed>>
	 */
	public static function base( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( isset( $row['order'] ) && ! isset( $row['after'] ) ) {
				$out[] = array_intersect_key( $row, empty( $row['separator'] ) ? [ 'slug' => 1, 'order' => 1 ] : [ 'title' => 1, 'order' => 1 ] );
			}
		}
		return $out;
	}

	/**
	 * v1.14.0：存頂層順序時的底。開頁當下用的是建議排序、店家還沒存過順序：建議的先後加上已存的規則；其他時候就是已存的列。
	 *
	 * 只給順序用。權限、隱藏、畫面是不是過期，一律照已存的列。
	 *
	 * 「僅限本人」要一起寫：直接開網址看的是這個選單的第一列（YSMenuRouter::url_self_only_uid()），綁給別人的選單只在全部選單分頁有列時，
	 * 這裡新加的列沒帶那個帳號的話，網址就變成每個人都進得去。所以新加的列帶網址現在看的那個帳號（不是側欄生效的那個：同一個選單有好幾列、
	 * 綁得不一樣時，兩個不同）；主選單分頁已經有列的，網址看的就是那一列，照原樣。
	 *
	 * @param array<int|string, mixed> $stored wp_native.items[]
	 * @param array<string, mixed>     $sent   payload 的 top_order。
	 * @param array<string, mixed>     $config 看「僅限本人」的選單設定：主選單分頁是存檔前的；全部選單分頁是已經套用這次修改的。
	 * @return array<int|string, mixed>
	 */
	public static function placed_rows( array $stored, array $sent, array $config ): array {
		if ( ! is_array( $sent['base'] ?? null ) || self::has_order( $stored ) ) {
			return $stored;
		}
		$known = self::keyed( $stored );
		$list  = [];
		foreach ( self::read( [ 'items' => $sent['base'] ] )['items'] as $row ) {
			if ( isset( $row['title'] ) ) {
				$list[] = self::label( $row );
				continue;
			}
			$new = self::menu_row( [], $row );
			if ( ! isset( $known[ YSMenuRouter::slug_key( $row['slug'] ) ] ) ) {
				$new['self_only_uid'] = YSMenuRouter::url_self_only_uid( $row['slug'], $config );
			}
			$list[] = $new;
		}
		self::$fixed_from = YSSuggestedOrder::lay( $stored, $list );
		return self::$fixed_from;
	}

	/**
	 * v1.14.0：這次請求存檔時的底是建議排序：那一份列；不是就是 null。操作歷史拿它分辨哪些分組標籤本來就在左側選單上。
	 *
	 * @var array<int|string, mixed>|null
	 */
	private static ?array $fixed_from = null;

	/**
	 * 見 $fixed_from。
	 *
	 * @return array<int|string, mixed>|null
	 */
	public static function fixed_from(): ?array {
		return self::$fixed_from;
	}

	/**
	 * 這一頁打開之後，已存的順序是不是被別的分頁（或別人）改過。
	 *
	 * @param array<int|string, mixed> $stored
	 * @param array<string, mixed>     $sent   payload 的 top_order。
	 */
	public static function is_stale( array $stored, array $sent ): bool {
		$now = self::state( $stored );
		return 'none' !== $now && ! hash_equals( $now, is_string( $sent['state'] ?? null ) ? $sent['state'] : '' );
	}

	/**
	 * 有存過位置的選單沒列在這一頁上（外掛停用中、這個帳號看不到、在這一頁按「×」移除的）。
	 * 只換掉列出來的數字的話，沒列出來的那幾個會散到別的選單之間：主選單分頁要照 settle() 存。
	 *
	 * @param array<int|string, mixed> $stored
	 * @param array<string, mixed>     $sent   payload 的 top_order。
	 */
	public static function leaves_out( array $stored, array $sent ): bool {
		return self::has_unlisted( $stored, self::read( $sent ) );
	}

	/**
	 * 全部選單分頁：回傳新的 wp_native.items。只動順序與標籤，每一列的名稱、角色、圖示照已存的。
	 *
	 * @param array<int|string, mixed> $stored
	 * @param array<string, mixed>     $sent   payload 的 top_order。
	 * @param bool                     $stale  is_stale()（要用存檔前的設定算）。
	 * @param array<int|string, mixed> $placed placed_rows()。
	 * @return array<int, mixed>
	 */
	public static function save( array $stored, array $sent, bool $stale, array $placed ): array {
		$rows = self::settled( $stored, $sent, $stale );
		// v1.14.0：這次才從建議排序固定下來的，以建議的先後為底；沒動順序的還是照已存的，不寫。
		if ( $placed !== $stored && ( self::has_order( $rows ) || self::crosses_label( self::read( $sent ) ) ) ) {
			$rows = self::settled( $placed, $sent, $stale );
		}
		return self::with_twins( $rows, $stored, [] );
	}

	/**
	 * v1.14.0：設定裡同一個選單有好幾列（手動寫入、匯入的）時，排順序只留得下一列。其他幾列的規則一樣有效，放回它前面，不然沒動過的選單會變成
	 * 原本看不到的人也看得到。
	 *
	 * @param array<int, mixed>        $rows   排好、準備存的列。
	 * @param array<int|string, mixed> $stored
	 * @param array<string, mixed>     $skip   這一頁送來的、移除的選單：照這一頁的（YSPermissionController::keep_same_rules()）。
	 * @return array<int, mixed>
	 */
	private static function with_twins( array $rows, array $stored, array $skip ): array {
		$all = [];
		foreach ( $stored as $row ) {
			$key = is_array( $row ) ? self::key( $row ) : '';
			if ( '' !== $key && ! isset( $skip[ $key ] ) ) {
				$all[ $key ][] = $row;
			}
		}
		$have = array_count_values( array_map( static fn( $row ): string => is_array( $row ) ? self::key( $row ) : '', $rows ) );
		$out  = [];
		foreach ( $rows as $row ) {
			$key = is_array( $row ) ? self::key( $row ) : '';
			if ( 1 === ( $have[ $key ] ?? 0 ) ) {
				array_push( $out, ...array_map( [ self::class, 'rules_only' ], array_slice( $all[ $key ] ?? [], 0, -1 ) ) );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * v1.14.0：同一個選單的第二列：只留規則。沒有順序值、有 title_override 這一格的列不排進左側選單（YSMenuRouter::is_unplaced_row()），不會多出一個。
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function rules_only( array $row ): array {
		return [ 'title_override' => null ] + array_diff_key( $row, [ 'title_override' => 1, 'order' => 1, 'after' => 1, 'icon' => 1, 'color' => 1, 'target' => 1 ] );
	}

	/**
	 * v1.14.0：複製／移到主選單的項目在分組標籤底下的先後變了（拖到標籤底下、標籤拖過它）。這種項目平常只記「接在哪個選單後面」（pin()），
	 * 標籤不是選單，記不下來，會跑到標籤上面；要整個順序一起存。
	 */
	private static function crosses_label( array $page ): bool {
		$above = static function ( array $list ): array { // 項目 => 它上面那一列是不是標籤；連在一起的幾個照第一個。
			$out   = [];
			$label = false;
			foreach ( $list as $id => $row ) {
				$out[ $id ] = $label;
				$label      = isset( $row['title'] ) || ( $row['pinned'] && $label );
			}
			return $out;
		};
		$was   = $above( $page['shown'] );
		foreach ( $above( $page['items'] ) as $id => $label ) {
			$row = $page['items'][ $id ];
			if ( $row['pinned'] && ( $label ? $row['moved'] || false === ( $was[ $id ] ?? true ) : ! $row['moved'] && ( $was[ $id ] ?? false ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** save() 的一種底：照這一頁動過的寫。 */
	private static function settled( array $stored, array $sent, bool $stale ): array {
		$page = self::read( $sent );
		if ( ! self::has_order( $stored ) ) {
			$list = $stale ? self::merge( $stored, $page ) : [];
			// 沒存過順序的站：只動了複製／移到主選單的項目時，記它接在誰後面就好，其他選單照 WordPress 原本的順序。
			if ( ! $page['relabelled'] && self::ids( $page['shown'], $page['items'], true ) === self::ids( $page['items'], $page['shown'], true ) ) {
				return self::pin( $stored, $stale ? self::with_items( $page, $list ) : $page );
			}
			return $stale ? self::number( $list ) : self::write( $stored, $page );
		}
		if ( ! self::changed( $page ) ) {
			if ( ! self::squeezed( $page ) ) {
				return $stored;
			}
			$page['renumbered'] = true;
			foreach ( array_keys( $page['items'] ) as $i => $id ) {
				$page['items'][ $id ]['order'] = ( $i + 1 ) * 10;
			}
		}
		return $stale ? self::number( self::merge( $stored, $page ) ) : self::write( $stored, $page );
	}

	/**
	 * 主選單分頁，已存的順序在開頁之後被別的分頁改過（$stale），或有選單沒列在這一頁上（leaves_out()）：
	 * 順序照已存的（加上這一頁動過的），其他設定照這一頁送來的。
	 *
	 * @param array<int, array<string, mixed>> $submitted 這一頁送來的列（已清理）。
	 * @param array<int|string, mixed>         $stored
	 * @param array<string, mixed>             $sent      payload 的 top_order。
	 * @param mixed                            $rendered  開頁時列出的代稱：列出過、這次沒送回的＝在這一頁移除的。
	 * @param bool                             $stale     is_stale()。
	 * @return array<int, array<string, mixed>>
	 */
	public static function settle( array $submitted, array $stored, array $sent, $rendered, bool $stale ): array {
		$page = self::read( $sent );
		$rows = self::merge( $stored, $page );
		if ( ! $stale ) {
			$rows = self::seat( $rows, $page );
		} else {
			$rows = self::changed( $page ) ? self::number( $rows ) : self::fit( $rows );
		}

		$mine = self::keyed( $submitted );
		$seen = $mine;
		$gone = [];
		foreach ( is_array( $rendered ) ? $rendered : [] as $slug ) {
			$gone[ is_string( $slug ) ? YSMenuRouter::slug_key( $slug ) : '' ] = true;
		}
		$out = [];
		foreach ( $rows as $row ) {
			$key = self::key( $row );
			if ( ! isset( $mine[ $key ] ) ) {
				if ( '' === $key || ! isset( $gone[ $key ] ) ) {
					$out[] = $row;
				}
				continue;
			}
			$out[] = self::placed( $mine[ $key ], $row );
			unset( $mine[ $key ] );
		}
		return self::with_twins( array_merge( $out, array_values( $mine ) ), $stored, $seen + $gone );
	}

	// ─────────────────────────────────────────────
	// 頁面送來的先後
	// ─────────────────────────────────────────────

	/**
	 * 讀 top_order。沒有文字的標籤不算（存檔時本來就不存）：剛加、還沒打字的當作沒加，清空文字的當作刪掉。
	 *
	 * @param array<string, mixed> $sent
	 * @return array{shown:array<string,array<string,mixed>>,items:array<string,array<string,mixed>>,renumbered:bool,relabelled:bool}
	 */
	private static function read( array $sent ): array {
		$lists = [];
		foreach ( [ 'shown', 'items' ] as $part ) {
			$lists[ $part ] = [];
			$rows           = is_array( $sent[ $part ] ?? null ) ? array_slice( array_values( $sent[ $part ] ), 0, YSPermissionController::MAX_ROWS ) : [];
			foreach ( $rows as $i => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$entry = [
					'order'  => is_numeric( $row['order'] ?? null ) ? (int) $row['order'] : 0,
					'moved'  => ! empty( $row['moved'] ),
					'pinned' => ! empty( $row['pinned'] ),
				];
				if ( is_string( $row['slug'] ?? null ) ) {
					$entry['slug'] = sanitize_text_field( $row['slug'] );
					$id            = 'menu:' . YSMenuRouter::slug_key( $row['slug'] );
				} else {
					$entry['title'] = wp_strip_all_tags( is_string( $row['title'] ?? null ) ? $row['title'] : '' );
					$was            = 'shown' === $part ? $i : ( $row['was'] ?? null );
					$id             = is_int( $was ) ? "label:{$was}" : "new:{$i}";
				}
				if ( '' !== ( $entry['slug'] ?? $entry['title'] ) ) {
					$lists[ $part ][ $id ] ??= $entry;
				}
			}
			// 左側選單照數字排，同一個數字照畫面的先後。
			uasort( $lists[ $part ], static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );
		}

		$titles = static fn( array $rows ): array => array_filter( array_map( static fn( array $r ): ?string => $r['title'] ?? null, $rows ), 'is_string' );
		$before = $titles( $lists['shown'] );
		$after  = $titles( $lists['items'] );
		ksort( $before );
		ksort( $after );
		return $lists + [
			'renumbered' => ! empty( $sent['renumbered'] ),
			'relabelled' => $before !== $after, // 有標籤新增、刪掉、改名。
		];
	}

	/**
	 * $list 裡 $other 也有的那幾個，照先後。$menus_only＝不算可以指定位置的項目。
	 *
	 * @return array<int, string>
	 */
	private static function ids( array $list, array $other, bool $menus_only = false ): array {
		$out = [];
		foreach ( $list as $id => $row ) {
			if ( isset( $other[ $id ] ) && ! ( $menus_only && ( $row['pinned'] || $other[ $id ]['pinned'] ) ) ) {
				$out[] = (string) $id;
			}
		}
		return $out;
	}

	/** 店家有沒有改順序或標籤。整張重編過的看先後（拖出去又拖回來＝沒改），沒重編的看數字。 */
	private static function changed( array $page ): bool {
		if ( $page['relabelled'] || self::ids( $page['shown'], $page['items'] ) !== self::ids( $page['items'], $page['shown'] ) ) {
			return true;
		}
		foreach ( $page['items'] as $id => $row ) {
			if ( isset( $page['shown'][ $id ] ) ? ! $page['renumbered'] && $row['order'] !== $page['shown'][ $id ]['order'] : $page['renumbered'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 剛複製／移到主選單的項目插在另一個可以指定位置的項目前面：兩個都接在同一個選單後面時分不出先後，要整張照畫面重編。
	 */
	private static function squeezed( array $page ): bool {
		$new = false;
		foreach ( $page['items'] as $id => $row ) {
			if ( $new && $row['pinned'] ) {
				return true;
			}
			$new = $row['pinned'] && ! isset( $page['shown'][ $id ] );
		}
		return false;
	}

	// ─────────────────────────────────────────────
	// 寫進設定
	// ─────────────────────────────────────────────

	/**
	 * 照頁面上的先後與數字寫。指定了位置的項目（after）：整張重編過就改照數字（跟畫面一樣），沒重編的保留指定的位置。
	 * 有存過位置的選單沒列在頁面上時見 seat()。
	 */
	private static function write( array $stored, array $page ): array {
		if ( self::has_unlisted( $stored, $page ) ) {
			return self::seat( self::merge( $stored, $page ), $page );
		}
		$rows = self::keyed( $stored );
		$out  = [];
		foreach ( $page['items'] as $row ) {
			if ( isset( $row['title'] ) ) {
				$out[] = self::label( $row );
				continue;
			}
			$new = self::menu_row( $rows, $row );
			unset( $rows[ YSMenuRouter::slug_key( $row['slug'] ) ] );
			if ( $page['renumbered'] || ! isset( $new['after'] ) ) {
				unset( $new['after'] );
				$new['order'] = $row['order'];
			}
			$out[] = $new;
		}
		return array_merge( $out, array_values( $rows ) );
	}

	/**
	 * merge() 的結果照這一頁的數字寫，沒列在頁面上的選單留在原本的選單後面：
	 *   - 整張重編過：指定的位置（after）也改照數字，跟畫面一樣；沒列出來的用前一列的數字（同一個數字照存下的先後排），
	 *     只有它接的選單還緊接在它前面的照舊（設定頁列「不在左側選單上的複製項」時照它接的選單放）。
	 *   - 沒重編：只換這一頁改過的，沒列出來的與指定的位置原樣留著。
	 * 列出來的數字跟頁面上一樣，沒重新整理就再存一次也不會變。
	 */
	private static function seat( array $rows, array $page ): array {
		$out  = [];
		$last = 0;
		$prev = ''; // 前一個；照舊接在它後面的不算。
		foreach ( $rows as $id => $row ) {
			$item  = $page['items'][ $id ] ?? null;
			$loose = ! empty( $row['_loose'] );
			$order = null;
			if ( null !== $item && ( $page['renumbered'] || $item['moved'] || ! isset( $row['after'] ) ) ) {
				$order = $loose ? $item['order'] : max( $last, $item['order'] );
			} elseif ( null === $item && $page['renumbered'] && ! $loose ) {
				$after = isset( $row['after'] ) && '' !== $row['after'] ? 'menu:' . YSMenuRouter::slug_key( $row['after'] ) : ( $row['after'] ?? null );
				$order = $after === $prev ? null : $last;
			}
			if ( null !== $order ) {
				unset( $row['after'] );
				$row['order'] = $order;
			}
			if ( ! $loose && ! isset( $row['after'] ) ) {
				$last = max( $last, (int) $row['order'] );
				$prev = (string) $id;
			}
			unset( $row['_new'], $row['_loose'] );
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * 沒存過順序的站，複製／移到主選單的項目：記它接在畫面上前一個選單後面。只改動過的那一串（連在一起的幾個互相接著），
	 * 沒動的保留原本指定的位置。
	 */
	private static function pin( array $stored, array $page ): array {
		$before = static function ( array $list ): array { // 項目 => 前一個。
			$out  = [];
			$last = '';
			foreach ( $list as $id => $row ) {
				if ( isset( $row['slug'] ) ) {
					$out[ $id ] = $last;
					$last       = $row['slug'];
				}
			}
			return $out;
		};
		$was   = $before( $page['shown'] );
		$now   = $before( $page['items'] );
		$runs  = [ [] ];
		foreach ( $page['items'] as $id => $row ) {
			if ( ! isset( $row['slug'] ) ) {
				continue;
			}
			if ( $row['pinned'] ) {
				$runs[ count( $runs ) - 1 ][] = $id;
			} else {
				$runs[] = [];
			}
		}
		$rows = $stored;
		foreach ( $runs as $run ) {
			if ( [] === array_filter( $run, static fn( $id ): bool => $page['items'][ $id ]['moved'] || ( isset( $was[ $id ] ) && $was[ $id ] !== $now[ $id ] ) ) ) {
				continue;
			}
			foreach ( $run as $id ) {
				$key = YSMenuRouter::slug_key( $page['items'][ $id ]['slug'] );
				foreach ( $rows as $i => $row ) {
					if ( is_array( $row ) && self::key( $row ) === $key ) {
						$rows[ $i ]['after'] = $now[ $id ];
					}
				}
			}
		}
		return $rows;
	}

	/** 頁面的先後換成 merge() 排好的（別的分頁動過的也在裡面）。位置不明的不算。 */
	private static function with_items( array $page, array $list ): array {
		$sent          = $page['items'];
		$page['items'] = [];
		foreach ( $list as $row ) {
			$id = 'menu:' . self::key( $row );
			if ( 'menu:' !== $id && empty( $row['_loose'] ) ) {
				$page['items'][ $id ] = ( $sent[ $id ] ?? [ 'moved' => false, 'pinned' => isset( $row['after'] ) ] ) + [ 'slug' => $row['slug'] ];
			}
		}
		return $page;
	}

	/**
	 * 從沒存過順序的站，開頁之後別的分頁指定過複製／移到主選單的項目接在誰後面：其他選單照這一頁打開時的先後當底，那幾個項目才有地方放。
	 */
	private static function as_shown( array $stored, array $page ): array {
		$rows = self::keyed( $stored );
		$out  = array_filter( $stored, static fn( $row ): bool => is_array( $row ) && '' === self::key( $row ) ); // 標籤。
		foreach ( $page['shown'] as $row ) {
			$entry = isset( $row['slug'] ) ? self::menu_row( $rows, $row ) : [ 'after' => '' ];
			if ( ! isset( $entry['after'] ) ) {
				$out[] = [ 'order' => $row['order'] ] + $entry;
				unset( $rows[ self::key( $entry ) ] );
			}
		}
		return array_merge( $out, array_values( $rows ) );
	}

	/**
	 * 已存的先後為底，放進這一頁動過的：拖過（或改過數字）的、新加的，都放到畫面上排在它前面的那一個後面（place_of()）。
	 * 回傳由上到下的列；指定了位置（after）、但它接的選單不在設定裡的，還有只有規則、沒有位置、這一頁也沒列出的，留在最後、不動。
	 *
	 * @return array<string, array<string, mixed>> 鍵跟頁面的列同一套（sequence()）；每一列另帶 _new（這次才加進設定）、_loose（位置不明）。
	 */
	private static function merge( array $stored, array $page ): array {
		$list = self::sequence( self::has_order( $stored ) ? $stored : self::as_shown( $stored, $page ), $page );
		foreach ( $page['shown'] as $id => $row ) {
			if ( isset( $row['title'] ) && ! isset( $page['items'][ $id ] ) ) {
				unset( $list[ $id ] ); // 在這一頁刪掉的標籤。
			}
		}
		$rows  = self::keyed( $stored );
		$above = [];
		$back  = $page['renumbered'] && self::ids( $page['shown'], $page['items'] ) === self::ids( $page['items'], $page['shown'] ); // 拖出去又拖回來。
		foreach ( $page['items'] as $id => $row ) {
			$old   = $page['shown'][ $id ] ?? null;
			$known = isset( $list[ $id ]['order'] ) || isset( $list[ $id ]['after'] ); // 只有規則、沒有位置的：照畫面放。
			$moved = null === $old ? $row['moved'] || $row['pinned'] : ( $page['renumbered'] ? $row['moved'] && ! $back : $row['moved'] || $old['order'] !== $row['order'] );
			$named = isset( $row['title'] ) && ( null === $old || $old['title'] !== $row['title'] );
			if ( $named && isset( $list[ $id ] ) ) {
				$list[ $id ]['title'] = $row['title'];
			}
			// 設定裡沒有的：選單（從沒存過的）、新標籤要加；別的分頁刪掉的標籤，這一頁沒動它就不再加回來。
			if ( $moved || ( ! $known && ( isset( $row['slug'] ) || $named ) ) ) {
				$entry = ( $list[ $id ] ?? ( isset( $row['title'] ) ? self::label( $row ) : self::menu_row( $rows, $row ) ) ) + ( $known ? [] : [ '_new' => true ] );
				unset( $entry['_loose'], $list[ $id ] );
				if ( isset( $row['title'] ) ) {
					$past = $row['moved'] && ! $page['renumbered'] ? $row['order'] : PHP_INT_MAX;
				} else {
					$past = $moved ? null : ( $old ?? $row )['order'];
				}
				$at   = self::place_of( $list, $above, $page['items'], $past );
				$list = array_slice( $list, 0, $at, true ) + [ $id => $entry ] + array_slice( $list, $at, null, true );
			}
			$above[] = (string) $id;
		}
		return $list;
	}

	/**
	 * 一列要放在 $list 的第幾個：畫面上排在它前面（$above）、最近的那一個後面。那一個後面接著沒列在頁面上的選單時：
	 *   - 拖過的選單緊接在那一個後面（$past 是 null）。
	 *   - 標籤排在它們後面，不把它們收進自己那一組；直接改數字的照數字。
	 *   - 從沒存過的選單照開頁時的數字：頁面給它的數字比誰大，就是原本排在誰後面（YSPermissionAdmin::wp_native_table()）。
	 */
	private static function place_of( array $list, array $above, array $items, ?int $past ): int {
		$ids = array_map( 'strval', array_keys( $list ) );
		$at  = 0;
		foreach ( array_reverse( $above ) as $before ) {
			if ( isset( $list[ $before ] ) && empty( $list[ $before ]['_loose'] ) ) {
				$at = (int) array_search( $before, $ids, true ) + 1;
				break;
			}
		}
		while ( null !== $past && isset( $ids[ $at ] ) && ! isset( $items[ $ids[ $at ] ] ) ) {
			$next = $list[ $ids[ $at ] ];
			if ( ! empty( $next['separator'] ) || ! empty( $next['_loose'] ) || ( ! isset( $next['after'] ) && (int) $next['order'] > $past ) ) {
				break;
			}
			++$at;
		}
		return $at;
	}

	/**
	 * 已存的列照左側選單的規則由上到下（指定了位置的緊接在它接的選單後面）。鍵跟頁面的列同一套：標籤照文字、第幾個同名的對。
	 * 同一個選單存了好幾列時，位置照左側選單用的第一列，其他設定照設定頁顯示的最後一列。沒有文字的標籤不算，跟頁面一樣。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function sequence( array $stored, array $page ): array {
		$labels = [];
		foreach ( $page['shown'] as $id => $row ) {
			if ( isset( $row['title'] ) ) {
				$labels[ $row['title'] ][] = $id;
			}
		}
		$list    = [];
		$pending = [];
		$rules   = []; // 只有規則、沒有順序值的列（別的外掛併進來的）：它的位置照 WordPress 原本的。
		$rows    = self::keyed( $stored );
		foreach ( self::by_number( $stored ) as $i => $row ) {
			if ( ! empty( $row['separator'] ) ) {
				$title = wp_strip_all_tags( (string) ( $row['title'] ?? '' ) );
				if ( '' !== $title ) {
					$list[ empty( $labels[ $title ] ) ? "stored:{$i}" : array_shift( $labels[ $title ] ) ] = $row;
				}
				continue;
			}
			$row = isset( $rows[ self::key( $row ) ] ) ? self::placed( $rows[ self::key( $row ) ], $row ) : $row;
			if ( isset( $row['after'] ) && is_string( $row['after'] ) ) {
				$pending[ 'menu:' . self::key( $row ) ] = $row;
			} elseif ( isset( $row['order'] ) ) {
				$list[ 'menu:' . self::key( $row ) ] ??= $row;
			} else {
				$rules[ 'menu:' . self::key( $row ) ] = $row;
			}
		}
		$tail = []; // 接的選單 => 目前接在它後面的最後一個。
		do {
			$placed = false;
			foreach ( $pending as $id => $row ) {
				$anchor = '' === $row['after'] ? '' : 'menu:' . YSMenuRouter::slug_key( $row['after'] );
				if ( '' !== $anchor && ! isset( $list[ $anchor ] ) ) {
					continue;
				}
				$after = $tail[ $anchor ] ?? $anchor;
				$at    = '' === $after ? 0 : (int) array_search( $after, array_map( 'strval', array_keys( $list ) ), true ) + 1;
				$list  = array_slice( $list, 0, $at, true ) + [ $id => $row ] + array_slice( $list, $at, null, true );

				$tail[ $anchor ] = $id;
				unset( $pending[ $id ] );
				$placed = true;
			}
		} while ( $placed && [] !== $pending );
		foreach ( $pending + $rules as $id => $row ) {
			$list[ $id ] ??= $row + [ '_loose' => true ];
		}
		return $list;
	}

	/** merge() 的結果整串重編 10、20、30…：先後就是這一串，指定的位置改照數字。 */
	private static function number( array $rows ): array {
		$out = [];
		$n   = 0;
		foreach ( $rows as $row ) {
			if ( empty( $row['_loose'] ) ) {
				unset( $row['after'] );
				$row['order'] = ++$n * 10;
			}
			unset( $row['_new'], $row['_loose'] );
			$out[] = $row;
		}
		return $out;
	}

	/** merge() 的結果不重編：已存的數字與指定的位置照舊，這次才加的跟前一列同一個數字（同數字照列的先後）。 */
	private static function fit( array $rows ): array {
		$out  = [];
		$last = 0;
		foreach ( $rows as $row ) {
			if ( ! empty( $row['_new'] ) ) {
				unset( $row['after'] );
				$row['order'] = $last;
			} elseif ( ! isset( $row['after'] ) ) {
				$last = (int) ( $row['order'] ?? $last );
			}
			unset( $row['_new'], $row['_loose'] );
			$out[] = $row;
		}
		return $out;
	}

	// ─────────────────────────────────────────────
	// 小工具
	// ─────────────────────────────────────────────

	/** 主選單分頁存過順序沒有（跟 YSMenuRouter 決定要不要重排同一個標準：有一般的頂層列、帶順序值）。 */
	private static function has_order( array $stored ): bool {
		foreach ( $stored as $row ) {
			if ( is_array( $row ) && empty( $row['separator'] ) && ! empty( $row['slug'] ) && array_key_exists( 'order', $row )
				&& ! ( isset( $row['after'] ) && is_string( $row['after'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** 照順序值排好的列（同一個值照存下的先後）。 */
	private static function by_number( array $stored ): array {
		$rows = array_values( array_filter( $stored, 'is_array' ) );
		usort( $rows, static fn( array $a, array $b ): int => (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 ) );
		return $rows;
	}

	/** 這一列的選單（YSMenuRouter::slug_key()）；標籤回空字串。 */
	private static function key( array $row ): string {
		return empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ? YSMenuRouter::slug_key( $row['slug'] ) : '';
	}

	/**
	 * 選單 => 它的列（同一個選單有好幾列時用最後一列，跟設定頁顯示的一樣）。標籤不在裡面。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function keyed( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && '' !== self::key( $row ) ) {
				$out[ self::key( $row ) ] = $row;
			}
		}
		return $out;
	}

	/** 有存過位置的選單沒列在這一頁上（leaves_out()）。 */
	private static function has_unlisted( array $stored, array $page ): bool {
		foreach ( $stored as $row ) {
			$key = is_array( $row ) ? self::key( $row ) : '';
			if ( '' !== $key && ( isset( $row['order'] ) || isset( $row['after'] ) ) && ! isset( $page['items'][ "menu:{$key}" ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** 一個選單的設定照 $row，位置（順序值、接在誰後面）照 $place。 */
	private static function placed( array $row, array $place ): array {
		$both  = [ 'order' => 1, 'after' => 1 ];
		$place = array_intersect_key( $place, $both );
		return array_merge( array_diff_key( $row, array_diff_key( $both, $place ) ), $place );
	}

	/** 這個選單已存的列；沒有就是一列只有位置、沒有任何規則的。 */
	private static function menu_row( array $rows, array $row ): array {
		return $rows[ YSMenuRouter::slug_key( $row['slug'] ) ] ?? YSPermissionController::sanitize_native_items( [ [ 'slug' => $row['slug'], 'order' => $row['order'] ] ] )[0];
	}

	/** 一個標籤存進設定的樣子。 */
	private static function label( array $row ): array {
		return [ 'separator' => true, 'title' => $row['title'], 'order' => $row['order'] ];
	}
}
