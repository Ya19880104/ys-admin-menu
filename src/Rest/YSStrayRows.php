<?php
/**
 * v1.14.0：1.12.6 以前存壞的子選單列，照這一頁列出來的位置搬回原本的上層，名稱、順序與規則都留著。
 *
 * 帳號打不開某個頂層選單本身時，WordPress 把它換成底下第一個進得去的頁（「使用者」變成「個人資料」，YSMenuRouter::original_parent()）。
 * 1.12.6 以前這種帳號在「全部選單」分頁存檔，就照換過的代稱存：底下的子選單記在「個人資料」底下，「個人資料」自己記成頂層，
 * 其他帳號那裡這幾列都對不到，名稱就不見了。設定頁與存檔都先經過這裡，存一次就修好，不會另外多出一列。
 *
 * 只認這一種：會被換上去的只有 WordPress 自己的頁（檔名.php），而且原本不是頂層選單。外掛把選單搬到別的上層、匯入的設定寫了別的上層，
 * 那些列照舊，不然沒動過的設定存檔之後，左側選單會跟著變。
 *
 * 換過的代稱那一列勾了「底下的子選單也照這個設定」的（移轉來的限制也算），整組照舊、名稱不修：這個設定只有頂層列能有，搬走就不見，
 * 本來被擋的人直接開網址就進得去。移到主選單、又在「主選單」分頁設了規則的那一列也一樣照舊（has_link_rules()）。
 *
 * @package YangSheep\AdminMenu\Rest
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Rest;

use YangSheep\AdminMenu\Menu\YSMenuRouter;

defined( 'ABSPATH' ) || exit;

final class YSStrayRows {

	/** WordPress 自己的頂層選單：不會是換上去的，記在它底下的列照舊。「個人資料」不在這裡：打不開「使用者」時換上去的就是它。 */
	private const ALWAYS_TOP = [
		'index.php'           => true,
		'upload.php'          => true,
		'link-manager.php'    => true,
		'edit-comments.php'   => true,
		'themes.php'          => true,
		'site-editor.php'     => true,
		'plugins.php'         => true,
		'users.php'           => true,
		'tools.php'           => true,
		'options-general.php' => true,
	];

	/**
	 * @param array<int|string, mixed> $stored 已存的 ys_cart.items。
	 * @param array<int|string, mixed> $listed 這一頁列出來（或送來）的列：slug、level、parent_slug（原本的上層）。
	 * @param array<int|string, mixed> $native 已存的 wp_native.items。
	 * @return array<int|string, mixed>
	 */
	public static function bring_home( array $stored, array $listed, array $native ): array {
		$tops = [];
		$subs = []; // 子選單 => 它的上層。
		foreach ( $listed as $row ) {
			$slug = self::slug( $row );
			if ( '' === $slug ) {
				continue;
			}
			if ( 'sub' !== ( $row['level'] ?? 'top' ) ) {
				$tops[ YSMenuRouter::slug_key( $slug ) ] = true;
			} elseif ( is_string( $row['parent_slug'] ?? null ) && self::is_core_page( $row['parent_slug'] ) ) {
				$subs[ YSMenuRouter::slug_key( $slug ) ] = $row['parent_slug'];
			}
		}
		$subs  = array_diff_key( $subs, $tops );
		$tops += self::cascading( $stored ) + self::cascading( $native ); // 這幾個底下的整組照舊。
		$stray = []; // 子選單 => 第幾列（有好幾列時是最後一列，跟設定頁顯示的一樣）。
		foreach ( $stored as $i => $row ) {
			$key = '' === self::slug( $row ) ? '' : YSMenuRouter::slug_key( $row['slug'] );
			if ( ! isset( $subs[ $key ] ) ) {
				continue;
			}
			$is_sub = 'sub' === ( $row['level'] ?? 'top' );
			$parent = is_string( $row['parent_slug'] ?? null ) ? $row['parent_slug'] : '';
			if ( $is_sub && YSMenuRouter::slug_key( $parent ) === YSMenuRouter::slug_key( $subs[ $key ] ) ) {
				unset( $subs[ $key ], $stray[ $key ] ); // 原本那一列還在，不用修。
				continue;
			}
			// 頂層的那一種，存檔時一定帶著順序值；沒有的是另外加的頁面規則。
			$was = $is_sub ? $parent : ( isset( $row['order'] ) ? $row['slug'] : '' );
			if ( self::is_core_page( $was ) && ! isset( self::ALWAYS_TOP[ $was ] ) && ! str_starts_with( $was, 'edit.php' )
				&& ! isset( $tops[ YSMenuRouter::slug_key( $was ) ] ) && ! self::has_link_rules( $row, $was, $subs[ $key ], $native ) ) {
				$stray[ $key ] = $i;
			}
		}
		foreach ( $stray as $key => $i ) {
			$stored[ $i ] = [ 'level' => 'sub', 'parent_slug' => $subs[ $key ] ] + $stored[ $i ];
		}
		return $stored;
	}

	/**
	 * 勾了「底下的子選單也照這個設定」的頂層列（YSMenuRouter::cascade_context() 看的那些）：代稱的鍵 => true。
	 *
	 * @param array<int|string, mixed> $rows
	 * @return array<string, bool>
	 */
	private static function cascading( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( '' !== self::slug( $row ) && 'sub' !== ( $row['level'] ?? 'top' )
				&& ( ! empty( $row['access_cascade'] ) || [] !== array_column( YSMenuRouter::access_also_entries( $row['access_also'] ?? null ), 'cascade' ) ) ) {
				$out[ YSMenuRouter::slug_key( $row['slug'] ) ] = true;
			}
		}
		return $out;
	}

	/**
	 * 移到主選單的外掛頁，「主選單」分頁那一列的代稱帶著上層（profile.php?page=…，YSMenuRouter::promoted_menu_url()）：那一列設了規則的，
	 * 搬了就對不到。
	 *
	 * @param array<string, mixed>     $row
	 * @param array<int|string, mixed> $native
	 */
	private static function has_link_rules( array $row, string $was, string $home, array $native ): bool {
		$link = YSMenuRouter::slug_key( YSMenuRouter::promoted_menu_url( $row['slug'], $was ) );
		if ( empty( $row['promote_to_top'] ) || YSMenuRouter::slug_key( YSMenuRouter::promoted_menu_url( $row['slug'], $home ) ) === $link ) {
			return false;
		}
		foreach ( $native as $top ) {
			if ( '' !== self::slug( $top ) && YSMenuRouter::slug_key( $top['slug'] ) === $link
				&& [] !== array_filter( array_intersect_key( $top, [ 'access' => 1, 'access_also' => 1, 'roles' => 1, 'hide' => 1, 'self_only_uid' => 1 ] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $row */
	private static function slug( $row ): string {
		return is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) ? $row['slug'] : '';
	}

	/** WordPress 自己的頁：檔名.php，不是外掛的 xxx.php?page=…。 */
	private static function is_core_page( string $slug ): bool {
		return 1 === preg_match( '/^[a-z0-9-]+\.php(?:\?|$)/D', $slug ) && 1 !== preg_match( '/[?&;]page=/', $slug );
	}
}
