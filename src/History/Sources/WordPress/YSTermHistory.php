<?php
/**
 * 分類、標籤與其他分類法（v1.13.0）。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSTermHistory {

	/** 不記的分類法：程式自己用的，或另外有來源在記的（選單）。 */
	private const SKIP = [ 'nav_menu', 'post_format', 'link_category', 'wp_theme', 'wp_template_part_area', 'product_type', 'product_visibility', 'product_shipping_class', 'action-group' ];

	/** @var array<string,bool> */
	private static array $taxonomies = [];

	/** 改之前的樣子。 @var array<int,array<string,string>> */
	private static array $old = [];

	/** 這個請求已經記過的。 @var array<int,string> */
	private static array $said = [];

	public static function tracks( string $taxonomy ): bool {
		if ( ! isset( self::$taxonomies[ $taxonomy ] ) ) {
			$object = get_taxonomy( $taxonomy );
			$yes    = ! in_array( $taxonomy, self::SKIP, true ) && $object && ( $object->public || $object->show_ui );
			/**
			 * 這種分類要不要記進操作歷史。
			 *
			 * @param bool   $yes
			 * @param string $taxonomy
			 */
			self::$taxonomies[ $taxonomy ] = (bool) apply_filters( 'ys_admin_menu_history_taxonomy', $yes, $taxonomy );
		}
		return self::$taxonomies[ $taxonomy ];
	}

	/** @param mixed $id @param mixed $tt_id @param mixed $taxonomy */
	public static function created( $id, $tt_id, $taxonomy ): void {
		$term = self::find( (int) $id, (string) $taxonomy );
		if ( null === $term ) {
			return;
		}
		YSMetaWatch::take( 'term', $term->term_id );
		self::$said[ $term->term_id ] = 'term_created';
		if ( YSPostHistory::is_saving() ) {
			return; // 存文章時打了新的標籤：那一筆文章紀錄會寫出加了哪個標籤。
		}
		self::tell( $term, 'term_created', [ 'changes' => [ 'name' => [ null, $term->name ] ] ] );
	}

	/** @param mixed $id @param mixed $taxonomy */
	public static function before_update( $id, $taxonomy ): void {
		$term = self::find( (int) $id, (string) $taxonomy );
		if ( null !== $term && ! isset( self::$old[ $term->term_id ] ) ) {
			self::$old[ $term->term_id ] = self::snapshot( $term );
		}
	}

	/** @param mixed $id @param mixed $tt_id @param mixed $taxonomy */
	public static function updated( $id, $tt_id, $taxonomy ): void {
		$term = self::find( (int) $id, (string) $taxonomy );
		if ( null === $term || ! isset( self::$old[ $term->term_id ] ) ) {
			return;
		}
		$changes = [];
		foreach ( self::snapshot( $term ) as $field => $value ) {
			$changes[ $field ] = [ self::$old[ $term->term_id ][ $field ], $value ];
		}
		unset( self::$old[ $term->term_id ] );
		self::$said[ $term->term_id ] = self::$said[ $term->term_id ] ?? 'term_updated';
		self::tell( $term, self::$said[ $term->term_id ], [ 'changes' => $changes, 'fields' => self::take_meta( $term->term_id ) ] );
		YSDeferred::once( 'terms', [ self::class, 'leftovers' ] ); // 分類圖片這類欄位，常在這之後才寫。
	}

	/** @return array<int,array<string,mixed>> */
	public static function leftovers(): array {
		$out = [];
		foreach ( self::$said as $id => $event ) {
			$fields = 'term_updated' === $event ? self::take_meta( $id ) : [];
			$term   = [] !== $fields ? get_term( $id ) : null;
			if ( $term instanceof \WP_Term ) {
				$out[] = self::row( $term, $event ) + [ 'changes' => [], 'fields' => $fields ];
			}
		}
		return $out;
	}

	/** @param mixed $id @param mixed $tt_id @param mixed $taxonomy @param mixed $term */
	public static function deleted( $id, $tt_id, $taxonomy, $term ): void {
		unset( self::$old[ (int) $id ], self::$said[ (int) $id ] );
		// WooCommerce 刪掉一個商品屬性時，會把底下的項目一個一個刪掉：那是一次操作，由 WooCommerce 來源記成一筆。
		if ( did_action( 'woocommerce_before_attribute_delete' ) > did_action( 'woocommerce_attribute_deleted' ) ) {
			return;
		}
		if ( $term instanceof \WP_Term && self::tracks( (string) $taxonomy ) ) {
			self::tell( $term, 'term_deleted', [ 'level' => 'notice', 'args' => [ 'taxonomy' => $term->taxonomy, 'posts' => (int) $term->count ] ] );
		}
	}

	/** @param mixed $id @param mixed $key */
	public static function meta_added( $id, $key ): void {
		self::meta_changed( 0, $id, $key );
	}

	/** @param mixed $ignored @param mixed $id @param mixed $key */
	public static function meta_changed( $ignored, $id, $key ): void {
		// 商品數量這種統計每次存商品都會寫，不算修改分類。
		if ( ! str_starts_with( (string) $key, 'product_count_' ) && YSHooks::is_editing() ) {
			YSMetaWatch::note( 'term', (int) $id, (string) $key );
		}
	}

	/** @return string[] */
	private static function take_meta( int $id ): array {
		return array_map( 'strval', array_keys( YSMetaWatch::take( 'term', $id ) ) );
	}

	/** @return array<string,string> */
	private static function snapshot( \WP_Term $term ): array {
		$parent = $term->parent > 0 ? get_term( $term->parent, $term->taxonomy ) : null;
		return [
			'name'        => (string) $term->name,
			'slug'        => urldecode( (string) $term->slug ),
			'description' => (string) $term->description,
			'parent'      => $parent instanceof \WP_Term ? (string) $parent->name : '',
		];
	}

	private static function find( int $id, string $taxonomy ): ?\WP_Term {
		if ( ! self::tracks( $taxonomy ) ) {
			return null;
		}
		$term = get_term( $id, $taxonomy );
		return $term instanceof \WP_Term ? $term : null;
	}

	/** @param array<string,mixed> $more */
	private static function tell( \WP_Term $term, string $event, array $more ): void {
		YSHistory::record( $more + self::row( $term, $event ) );
	}

	/** @return array<string,mixed> */
	private static function row( \WP_Term $term, string $event ): array {
		return [
			'source'       => 'wordpress',
			'event'        => $event,
			'object_type'  => 'term',
			'object_id'    => $term->term_id,
			'object_label' => $term->name,
			'args'         => [ 'taxonomy' => $term->taxonomy ],
			'people'       => 'none',
		];
	}
}
