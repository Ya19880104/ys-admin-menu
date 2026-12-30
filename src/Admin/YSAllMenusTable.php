<?php
/**
 * v1.13.0：「全部選單（含子選單）」分頁的表格怎麼排：由上到下就是左側選單。
 *
 * 頂層與分組標籤直接照主選單分頁那一份（YSPermissionAdmin::wp_native_table()），不另外算一次；每個頂層底下接它自己的子選單與
 * 子選單標題（先後照 ys_cart 存下的順序），最後是換到這裡顯示的項目（側欄也是接在最後）。
 * 以前頂層照 ys_cart 的順序值排，跟左側選單沒有關係，在這裡拖了也沒有作用。
 *
 * 帳號打不開某個頂層選單本身時，WordPress 把它換成底下第一個進得去的頁（沒有使用者清單權限的管理員，「使用者」是「個人資料」；
 * YSMenuRouter::original_parent()）。那一組底下的列照原本的上層列與存（data-group），跟其他帳號是同一列；頂層那一列跟底下的那一頁
 * 同一個代稱，在這裡只能調位置。以前照換過的代稱存：這種帳號不動直接存，就把「使用者 › 個人資料」原本的設定改掉了。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Menu\YSMenuRouter;

defined( 'ABSPATH' ) || exit;

final class YSAllMenusTable {

	/**
	 * 排成一串列。每一列：type、owner（屬於哪個頂層）與它的資料：
	 *   - label：分組標籤（entry＝wp_native_table() 的列）。
	 *   - top：頂層選單（entry＝骨架的列；order＝主選單分頁的順序值，entry.order 是 ys_cart 的）。
	 *   - place：只在主選單分頁管理的頂層項目（自訂連結、WordPress 換過代稱的頂層選單），這裡只能調位置（entry＝wp_native_table() 的列）。
	 *   - copy／promoted：複製、已移到主選單的項目（desc；top＝側欄上的代稱、order＝主選單分頁的順序值）。
	 *   - self：父選單預設頁（page＝它的代稱；側欄上通常是第一個；其他外掛把它加在後面、這一組又還沒排過的，照它實際的位置）。
	 *   - sub／subhead：子選單、子選單標題（entry＝骨架的列）。
	 *   - shown：換到這個上層顯示的項目（entry＝骨架的列）。
	 * 換過代稱的頂層那一列另有 group（原本的代稱）：底下的列記的上層、owner 都是它。
	 *
	 * @param array<int, array<string, mixed>> $native      wp_native_table()。
	 * @param array<int, array<string, mixed>> $skeleton    頂層、子選單、子選單標題，照 ys_cart 的順序排好。
	 * @param array<int, array<string, mixed>> $descriptors 複製、已移到主選單的項目。
	 * @return array{0:array<int, array<string, mixed>>,1:array<int, array<string, mixed>>} [ 列, 這次不在側欄上的 $descriptors ]
	 */
	public static function arrange( array $native, array $skeleton, array $descriptors ): array {
		$tops  = [];
		$under = []; // 上層 => 它底下的列。
		$shown = [];
		foreach ( $skeleton as $entry ) {
			$item = $entry['item'] ?? [];
			if ( 'separator' === $entry['kind'] ) {
				$under[ YSMenuRouter::slug_key( $entry['parent'] ) ][] = [ 'type' => 'subhead', 'entry' => $entry ];
			} elseif ( isset( $item['shown_under'] ) ) {
				$shown[ YSMenuRouter::slug_key( $item['shown_under'] ) ][] = [ 'type' => 'shown', 'entry' => $entry ];
			} elseif ( 'sub' === ( $item['level'] ?? 'top' ) ) {
				$under[ YSMenuRouter::slug_key( (string) $item['parent_slug'] ) ][] = [ 'type' => 'sub', 'entry' => $entry ];
			} else {
				$tops[ YSMenuRouter::slug_key( (string) $item['slug'] ) ][] = $entry;
			}
		}
		$by_key = [];
		foreach ( $descriptors as $i => $d ) {
			$by_key[ YSMenuRouter::slug_key( $d['key'] ) ] ??= $i;
		}

		$rows = [];
		foreach ( $native as $row ) {
			if ( 'separator' === $row['kind'] ) {
				$rows[] = [ 'type' => 'label', 'owner' => '', 'entry' => $row ];
				continue;
			}
			$slug  = (string) $row['item']['slug'];
			$key   = YSMenuRouter::slug_key( $slug );
			$group = YSMenuRouter::original_parent( $slug );
			$owner = '' !== $group ? $group : $slug;
			if ( ! empty( $tops[ $key ] ) ) {
				$rows[] = [ 'type' => 'top', 'owner' => $slug, 'entry' => array_shift( $tops[ $key ] ), 'order' => $row['order'] ];
			} elseif ( isset( $by_key[ $key ], $descriptors[ $by_key[ $key ] ] ) ) {
				$d      = $descriptors[ $by_key[ $key ] ];
				$rows[] = [ 'type' => $d['kind'], 'owner' => $d['key'], 'desc' => $d + [ 'top' => $slug, 'order' => $row['order'], 'group' => $group ] ];
				unset( $descriptors[ $by_key[ $key ] ] );
				if ( '' === $group ) {
					continue;
				}
			} else {
				$rows[] = [ 'type' => 'place', 'owner' => $owner, 'entry' => $row, 'group' => $group ];
				if ( '' === $group ) {
					continue;
				}
			}
			$key      = YSMenuRouter::slug_key( $owner );
			$children = array_merge( $under[ $key ] ?? [], $shown[ $key ] ?? [] );
			$self     = self::self_index( $slug, $children );
			if ( null !== $self ) {
				array_splice( $children, $self, 0, [ [ 'type' => 'self', 'page' => $slug, 'first' => 0 === $self ] ] );
			}
			foreach ( $children as $child ) {
				$rows[] = $child + [ 'owner' => $owner ];
			}
			unset( $under[ $key ], $shown[ $key ] );
		}
		// 上層這次不在側欄上的（例如停用中外掛的子選單標題）：放在最後，設定原樣留著。
		foreach ( array_merge( ...array_values( $under ), ...array_values( $shown ) ) as $child ) {
			$rows[] = $child + [ 'owner' => '' ];
		}
		return [ $rows, array_values( $descriptors ) ];
	}

	/**
	 * 列舉出來的選單（YSPermissionController::get_all_ys_cart_endpoints()），換過代稱的那幾組改照原本的上層：底下的列、顯示在那裡的項目
	 * 記原本的代稱；頂層那一列拿掉，由 arrange() 列成只能調位置的一列。
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	public static function at_home( array $items ): array {
		$out = [];
		foreach ( $items as $item ) {
			foreach ( [ 'parent_slug', 'shown_under' ] as $field ) {
				if ( isset( $item[ $field ] ) ) {
					$item[ $field ] = YSMenuRouter::original_parent( (string) $item[ $field ] ) ?: $item[ $field ];
				}
			}
			if ( 'sub' === ( $item['level'] ?? 'top' ) || isset( $item['shown_under'] ) || '' === YSMenuRouter::original_parent( (string) $item['slug'] ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * 父選單預設頁（跟頂層同一個代稱的那一列）在側欄上排在第幾個子選單前面；沒有這一列回 null。
	 *
	 * @param array<int, array<string, mixed>> $children 這個頂層底下的列。
	 */
	private static function self_index( string $top, array $children ): ?int {
		global $submenu;
		$above = [];
		foreach ( (array) ( $submenu[ $top ] ?? [] ) as $sub ) {
			$slug = is_array( $sub ) ? (string) ( $sub[2] ?? '' ) : '';
			if ( $slug === $top ) {
				$at = 0;
				foreach ( $children as $i => $child ) {
					if ( 'sub' === $child['type'] && isset( $above[ $child['entry']['item']['slug'] ] ) ) {
						$at = $i + 1;
					}
				}
				return $at;
			}
			$above[ $slug ] = true;
		}
		return null;
	}

	/**
	 * 只能調位置的頂層列（自訂連結、WordPress 換過代稱的頂層選單）。不帶 data-slug：名稱、誰看得到這些只在主選單分頁改，這個分頁不送它的設定。
	 *
	 * @param array<string, mixed> $entry wp_native_table() 的列。
	 * @param string               $group 換過代稱的頂層選單原本的代稱，底下的列記的是它；自訂連結是空字串。
	 */
	public static function render_place_row( array $entry, string $group = '' ): void {
		$item  = $entry['item'];
		$slug  = (string) $item['slug'];
		$title = '' !== (string) ( $item['title'] ?? '' ) ? (string) $item['title'] : $slug;
		$kind  = '' === $group ? 'data-row-kind="custom"' : 'data-level="top" data-group="' . esc_attr( $group ) . '"';
		?>
		<tr class="ys-ec-place-row" <?php echo $kind; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 上一行已 escape ?> data-top="<?php echo esc_attr( $slug ); ?>">
			<td class="ys-ec-drag-handle" title="拖拉以排序">&#x205E;&#x205E;</td>
			<td>
				<input type="number" class="ys-ec-order-input" value="<?php echo (int) $entry['order']; ?>" min="0" max="9999">
			</td>
			<td>
				<div class="menu-line">
					<strong><?php echo esc_html( $title ); ?></strong>
					<code><?php echo esc_html( str_starts_with( $slug, './' ) ? substr( $slug, 2 ) : $slug ); ?></code>
					<span class="level-badge<?php echo '' === $group ? ' level-custom' : ''; ?>"><?php echo '' === $group ? '自訂連結' : '頂層'; ?></span>
				</div>
				<p class="ys-ec-self-note">這裡只調位置；名稱、<?php echo '' === $group ? '網址' : '圖示'; ?>、角色請到「主選單（頂層）」分頁設定。</p>
			</td>
			<?php for ( $i = 0; $i < 3; $i++ ) : ?>
				<td class="ysca-text-center"><span class="ysca-text-muted" aria-hidden="true">—</span></td>
			<?php endfor; ?>
			<td class="ys-ec-row-actions"></td>
		</tr>
		<?php
	}
}
