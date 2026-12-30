<?php
/**
 * WooCommerce 商品與規格（v1.13.0）：新增、修改、庫存、回收桶、刪除，以及全站的商品屬性。
 *
 * 後台按一次「更新」，標題與內文由 WordPress 存、價格由 WooCommerce 存、分類又是另一次寫入。
 * 三條路都接，用同一組欄位代碼交給門面，合成一筆。
 * 訂單扣庫存、退貨加回庫存不記（看訂單就知道）；背景工作同步庫存只記總筆數，不然一天就幾千筆。
 *
 * @package YangSheep\AdminMenu\History\Sources\Woo
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Woo;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;
use YangSheep\AdminMenu\History\YSHistoryDiff;

defined( 'ABSPATH' ) || exit;

final class YSWooProductHistory {

	private const POST_TYPES = [ 'product', 'product_variation' ];

	/** 不記的欄位：系統自己算的，或由別的路記過。 */
	private const SKIP = [ 'date_modified', 'date_created', 'total_sales', 'rating_counts', 'average_rating', 'review_count', 'price', 'category_ids', 'tag_ids', 'brand_ids', 'shipping_class_id', 'parent_id', 'attribute_summary', 'version' ];

	/** 規格的名稱與網址是 WooCommerce 自動產生的，不是人改的。 */
	private const SKIP_VARIATION = [ 'name', 'slug', 'short_description', 'menu_order', 'reviews_allowed', 'catalog_visibility' ];

	/** 內文：只存有變動的段落。 */
	private const LONG = [ 'description', 'short_description', 'purchase_note' ];

	/** 新增那一筆只寫這幾項，其餘是預設值。 */
	private const FIRST = [ 'name', 'status', 'sku', 'regular_price', 'sale_price', 'stock_quantity', 'type', 'category_ids', 'image_id', 'attributes' ];

	/** 文章欄位 → 商品欄位。 */
	private const POST_FIELDS = [
		'post_title'     => 'name',
		'post_name'      => 'slug',
		'post_status'    => 'status',
		'post_content'   => 'description',
		'post_excerpt'   => 'short_description',
		'menu_order'     => 'menu_order',
		'comment_status' => 'reviews_allowed',
		'post_password'  => 'post_password',
	];

	/** 別的外掛會繞過商品物件直接寫的欄位。 */
	private const META_FIELDS = [
		'_regular_price'         => 'regular_price',
		'_sale_price'            => 'sale_price',
		'_sku'                   => 'sku',
		'_stock'                 => 'stock_quantity',
		'_stock_status'          => 'stock_status',
		'_thumbnail_id'          => 'image_id',
		'_product_image_gallery' => 'gallery_image_ids',
	];

	private const TAXONOMIES = [
		'product_cat'            => 'category_ids',
		'product_tag'            => 'tag_ids',
		'product_brand'          => 'brand_ids',
		'product_type'           => 'type',
		'product_shipping_class' => 'shipping_class_id',
	];

	/** 訂單增減庫存的函式。 */
	private const ORDER_STOCK = [ 'wc_reduce_stock_levels', 'wc_increase_stock_levels', 'wc_maybe_adjust_line_item_product_stock', 'wc_restock_refunded_items' ];

	/** 存檔前比好的差異。 @var array<int,array{raw:array<string,mixed>,created:bool,pairs:array<string,array{0:mixed,1:mixed}>,fields:string[]}> */
	private static array $waiting = [];

	/** 正在由商品物件存檔的商品：同一次的文章與中繼資料寫入不用再比一次。 @var array<int,int> */
	private static array $saving = [];

	/** 這個請求裡新增的商品。 @var array<int,bool> */
	private static array $born = [];

	/** 還是「自動草稿」時就先寫好的欄位（分類比狀態先寫）。 @var array<int,array<string,array{0:mixed,1:mixed}>> */
	private static array $early = [];

	/** 直接改庫存之前的數量。 @var array<int,mixed> */
	private static array $stock = [];

	/** 正在刪除、移到回收桶、還原的商品。 @var array<int,null|array{variation:bool,label:string}> */
	private static array $removing = [];

	/** 正在刪除的屬性名稱。 @var array<int,string> */
	private static array $attributes = [];

	/** 這個請求裡記過的商品。 @var array<int,bool> */
	private static array $touched = [];

	/** 前台改到的自訂欄位，等商品真的有改才寫。 @var array<int,array<string,string>> */
	private static array $aside = [];

	public static function register(): void {
		YSShopHook::on( 'woocommerce_before_product_object_save', [ self::class, 'before_save' ], PHP_INT_MAX );
		YSShopHook::on( 'woocommerce_after_product_object_save', [ self::class, 'after_save' ] );
		YSShopHook::on( 'transition_post_status', [ self::class, 'status_moved' ], 10, 3 );
		YSShopHook::on( 'post_updated', [ self::class, 'post_updated' ], 10, 3 );
		YSShopHook::on( 'set_object_terms', [ self::class, 'terms_set' ], 10, 6 );
		YSShopHook::on( 'update_post_meta', [ self::class, 'meta_update' ], 10, 4 );
		YSShopHook::on( 'add_post_meta', [ self::class, 'meta_add' ], 10, 3 );
		YSShopHook::on( 'delete_post_meta', [ self::class, 'meta_delete' ], 10, 3 );
		foreach ( [ 'product', 'variation' ] as $kind ) {
			YSShopHook::on( 'woocommerce_' . $kind . '_before_set_stock', [ self::class, 'before_stock' ], 0 );
			YSShopHook::on( 'woocommerce_' . $kind . '_set_stock', [ self::class, 'stock_set' ] );
		}
		YSShopHook::on( 'product_variation_linked', [ self::class, 'variation_linked' ] );
		YSShopHook::on( 'woocommerce_product_duplicate', [ self::class, 'duplicated' ], 10, 2 );
		YSShopHook::on( 'woocommerce_after_product_ordering', [ self::class, 'reordered' ] );

		foreach ( [ 'wp_trash_post', 'untrash_post', 'before_delete_post' ] as $hook ) {
			YSShopHook::on( $hook, [ self::class, 'removing' ], 0 );
		}
		YSShopHook::on( 'trashed_post', [ self::class, 'trashed' ] );
		YSShopHook::on( 'untrashed_post', [ self::class, 'restored' ] );
		YSShopHook::on( 'deleted_post', [ self::class, 'deleted' ] );

		YSShopHook::on( 'woocommerce_attribute_added', [ self::class, 'attribute_added' ], 10, 2 );
		YSShopHook::on( 'woocommerce_attribute_updated', [ self::class, 'attribute_updated' ], 0, 2 );
		YSShopHook::on( 'woocommerce_before_attribute_delete', [ self::class, 'attribute_removing' ], 0, 2 );
		YSShopHook::on( 'woocommerce_attribute_deleted', [ self::class, 'attribute_deleted' ], 10, 2 );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$waiting    = [];
		self::$saving     = [];
		self::$born       = [];
		self::$early      = [];
		self::$stock      = [];
		self::$removing   = [];
		self::$attributes = [];
		self::$touched    = [];
		self::$aside      = [];
	}

	// ------------------------------------------------------------------
	// 商品物件存檔
	// ------------------------------------------------------------------

	/** @param mixed $product */
	public static function before_save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$id  = (int) $product->get_id();
		$key = spl_object_id( $product );
		if ( isset( self::$waiting[ $key ] ) && YSWoo::saved( $product, self::$waiting[ $key ]['raw'] ) ) {
			self::commit( $product );
		}
		unset( self::$waiting[ $key ] );
		if ( $id > 0 ) {
			self::$saving[ $id ] = ( self::$saving[ $id ] ?? 0 ) + 1;
		}
		$changes = (array) $product->get_changes();
		if ( ( [] === $changes && $id > 0 ) || ! self::wanted() ) {
			return;
		}
		$old       = YSWoo::data( $product );
		$variation = $product instanceof \WC_Product_Variation;
		if ( $id > 0 && 'auto-draft' === ( $changes['status'] ?? ( $old['status'] ?? '' ) ) ) {
			return; // 「新增商品」剛打開，還沒存。
		}
		$pairs  = [];
		$fields = [];
		foreach ( $changes as $prop => $new ) {
			$prop = (string) $prop;
			if ( in_array( $prop, self::SKIP, true ) || ( $variation && in_array( $prop, self::SKIP_VARIATION, true ) ) ) {
				continue;
			}
			$before = $id > 0 ? ( $old[ $prop ] ?? null ) : null;
			if ( 'post_password' === $prop ) {
				if ( ! YSHistoryDiff::same( $before, $new ) ) {
					$fields[] = $prop;
				}
				continue;
			}
			$pair = self::pair( $prop, $before, $new );
			if ( null !== $pair ) {
				$pairs[ $prop ] = $pair;
			} elseif ( 'downloads' === $prop && self::files( $before ) !== self::files( $new ) ) {
				$fields[] = $prop; // 檔名沒變、檔案換了；檔案網址不存，拿到的人就能下載。
			}
		}
		if ( $product instanceof \WC_Product_Variable && ! $product->get_manage_stock( 'edit' ) ) {
			unset( $pairs['stock_status'] ); // 有規格的商品，庫存狀態是照規格算出來的。
		}
		if ( ( isset( $pairs['stock_quantity'] ) || isset( $pairs['stock_status'] ) ) && $id > 0 && YSShopScope::called_from( self::ORDER_STOCK ) ) {
			unset( $pairs['stock_quantity'], $pairs['stock_status'] );
		}
		self::$waiting[ $key ] = [
			'raw'     => $changes,
			'created' => $id < 1,
			'pairs'   => $pairs,
			'fields'  => $fields,
		];
	}

	/** @param mixed $product */
	public static function after_save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$id = (int) $product->get_id();
		if ( isset( self::$saving[ $id ] ) && --self::$saving[ $id ] < 1 ) {
			unset( self::$saving[ $id ] );
		}
		self::commit( $product );
	}

	private static function commit( \WC_Product $product ): void {
		$id   = (int) $product->get_id();
		$save = self::$waiting[ spl_object_id( $product ) ] ?? null;
		unset( self::$waiting[ spl_object_id( $product ) ] );
		if ( null === $save || $id < 1 || ( [] === $save['pairs'] && [] === $save['fields'] ) ) {
			return;
		}
		self::changed( $id, $save['pairs'], $save['fields'], $save['created'], self::label( $product ) );
	}

	/**
	 * 交給門面。同一個請求裡才新增的商品，後續的寫入都算在新增那一筆。
	 *
	 * @param array<string,array{0:mixed,1:mixed}> $pairs
	 * @param string[]                             $fields
	 */
	private static function changed( int $id, array $pairs, array $fields = [], bool $created = false, string $label = '' ): void {
		$variation = 'product_variation' === get_post_type( $id );
		// 商品還沒存過就先加規格、一次產生全部規格（由 variation_linked() 寫一筆總數）：不逐個記。
		if ( $variation && ( self::parent_is_new( $id ) || YSShopScope::called_from( [ 'create_all_product_variations' ] ) ) ) {
			return;
		}
		$created = $created || isset( self::$born[ $id ] ) || YSShopScope::first_save( $id );
		if ( $created ) {
			self::$born[ $id ] = true;
			$pairs             = array_intersect_key( $pairs, array_flip( self::FIRST ) );
			foreach ( $pairs as $field => $pair ) {
				$pairs[ $field ] = [ null, $pair[1] ];
			}
			$fields = [];
			if ( 'simple' === ( $pairs['type'][1] ?? '' ) ) {
				unset( $pairs['type'] );
			}
		} elseif ( YSShopScope::background() && [] === $fields && self::is_stock_only( $pairs ) ) {
			self::stock_synced();
			return;
		}
		if ( [] === $pairs && [] === $fields ) {
			return;
		}
		self::$touched[ $id ] = true;
		$fields               = array_values( array_unique( array_merge( $fields, $created ? [] : array_values( self::$aside[ $id ] ?? [] ) ) ) );
		unset( self::$aside[ $id ] );
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => ( $variation ? 'variation_' : 'product_' ) . ( $created ? 'created' : 'updated' ),
				'object_type'  => $variation ? 'variation' : 'product',
				'object_id'    => $id,
				'object_label' => '' !== $label ? $label : self::label_of( $id ),
				'changes'      => $pairs,
				'fields'       => $fields,
				'long'         => self::LONG,
				'args'         => $variation ? [ 'product_id' => (int) wp_get_post_parent_id( $id ) ] : [],
				'people'       => 'none',
			] + ( ! $created && [] === $fields && self::is_stock_only( $pairs ) ? self::hourly( $id ) : [] )
		);
	}

	/** @param array<string,array{0:mixed,1:mixed}> $pairs */
	private static function is_stock_only( array $pairs ): bool {
		return [] !== $pairs && [] === array_diff_key( $pairs, [ 'stock_quantity' => 1, 'stock_status' => 1 ] );
	}

	/**
	 * 收銀機、進銷存用 API 改庫存：每賣一件就來一次。同一個商品、同一個帳號一小時內合成一筆，寫最早的舊值與最後的新值；
	 * 中間有別人改過的另開一筆。人在後台改的每次都是一筆。
	 *
	 * @return array{merge?:string,merge_window?:int,joined?:bool}
	 */
	private static function hourly( int $id ): array {
		$from = YSHistoryContext::origin()['type'];
		return in_array( $from, [ 'rest', 'cli', 'xmlrpc' ], true )
			? [ 'merge' => implode( '|', [ 'stock', $id, get_current_user_id(), $from ] ), 'merge_window' => YSHistory::MERGE_MAX, 'joined' => true ]
			: [];
	}

	/** 背景工作改庫存：一小時合成一筆，寫總筆數。 */
	private static function stock_synced(): void {
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => 'stock_synced',
				'object_type'  => 'product',
				'people'       => 'none',
				'merge'        => 'stock_synced',
				'merge_window' => YSHistory::MERGE_MAX,
			]
		);
	}

	/** 顧客這一側不會改商品；前台真的在編輯的只有店員與能編輯商品的廠商帳號。 */
	private static function wanted(): bool {
		return ! YSShopScope::autosaving() && ( ! YSShopScope::storefront() || current_user_can( 'edit_products' ) );
	}

	// ------------------------------------------------------------------
	// 文章、分類、中繼資料
	// ------------------------------------------------------------------

	/** @param mixed $new @param mixed $old @param mixed $post */
	public static function status_moved( $new, $old, $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::POST_TYPES, true ) || ! in_array( $old, [ 'new', 'auto-draft' ], true )
			|| in_array( $new, [ 'new', 'auto-draft', 'inherit', 'trash', 'importing' ], true ) || ! self::wanted() ) {
			return;
		}
		$id                = (int) $post->ID;
		self::$born[ $id ] = true;
		if ( 'product_variation' === $post->post_type ) {
			return; // 規格是哪個顏色、哪個尺寸要等物件存完才知道，在 after_save() 記。
		}
		$early = self::$early[ $id ] ?? [];
		unset( self::$early[ $id ] );
		self::changed( $id, [ 'name' => [ null, $post->post_title ], 'status' => [ null, (string) $new ] ] + $early, [], true, YSShopText::titled( $post->post_title, '商品', $id ) );
	}

	/** @param mixed $id @param mixed $after @param mixed $before */
	public static function post_updated( $id, $after = null, $before = null ): void {
		$id = (int) $id;
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || 'product' !== $after->post_type || isset( self::$saving[ $id ] ) ) {
			return;
		}
		$off = [ 'trash', 'auto-draft', 'importing' ];
		if ( in_array( $after->post_status, $off, true ) || in_array( $before->post_status, $off, true ) || ! self::wanted() ) {
			return;
		}
		if ( YSShopScope::first_save( $id ) ) {
			self::changed( $id, [ 'name' => [ null, $after->post_title ], 'status' => [ null, $after->post_status ] ], [], true, YSShopText::titled( $after->post_title, '商品', $id ) );
			return;
		}
		$pairs  = [];
		$fields = [];
		foreach ( self::POST_FIELDS as $column => $field ) {
			$old = $before->$column;
			$new = $after->$column;
			if ( $old === $new || ( 'slug' === $field && '' === $old ) ) {
				continue; // 第一次發布時網址是自動產生的。
			}
			if ( 'post_password' === $field ) {
				$fields[] = $field;
				continue;
			}
			if ( 'reviews_allowed' === $field ) {
				$old = 'open' === $old;
				$new = 'open' === $new;
			}
			$pair = self::pair( $field, $old, $new );
			if ( null !== $pair ) {
				$pairs[ $field ] = $pair;
			}
		}
		self::changed( $id, $pairs, $fields );
	}

	/** @param mixed $id @param mixed $terms @param mixed $tt_ids @param mixed $taxonomy @param mixed $append @param mixed $old_tt_ids */
	public static function terms_set( $id, $terms = [], $tt_ids = [], $taxonomy = '', $append = false, $old_tt_ids = [] ): void {
		$field = is_string( $taxonomy ) ? ( self::TAXONOMIES[ $taxonomy ] ?? '' ) : '';
		if ( '' === $field ) {
			return;
		}
		$old = array_map( 'intval', (array) $old_tt_ids );
		$new = array_map( 'intval', (array) $tt_ids );
		$new = $append ? array_unique( array_merge( $old, $new ) ) : $new;
		sort( $old );
		sort( $new );
		$id   = (int) $id;
		$type = $old === $new ? '' : (string) get_post_type( $id );
		if ( ! in_array( $type, self::POST_TYPES, true ) || ( 'product_variation' === $type && 'shipping_class_id' !== $field ) || ! self::wanted() ) {
			return;
		}
		$pair = [ self::term_names( $old, $taxonomy ), self::term_names( $new, $taxonomy ) ];
		if ( 'auto-draft' === get_post_status( $id ) && ! isset( self::$born[ $id ] ) ) {
			self::$early[ $id ][ $field ] = [ null, $pair[1] ];
			return;
		}
		self::changed( $id, [ $field => $pair ] );
	}

	/** @param mixed $meta_id @param mixed $id @param mixed $key @param mixed $value */
	public static function meta_update( $meta_id, $id = 0, $key = '', $value = null ): void {
		self::meta( $id, $key, $value );
	}

	/** @param mixed $id @param mixed $key @param mixed $value */
	public static function meta_add( $id, $key = '', $value = null ): void {
		self::meta( $id, $key, $value );
	}

	/** @param mixed $meta_ids @param mixed $id @param mixed $key */
	public static function meta_delete( $meta_ids, $id = 0, $key = '' ): void {
		self::meta( $id, $key, null );
	}

	/** 還沒寫進去之前呼叫，這時讀到的是舊值。 @param mixed $id @param mixed $key @param mixed $value */
	private static function meta( $id, $key, $value ): void {
		if ( ! is_string( $key ) || '' === $key || 'total_sales' === $key ) {
			return;
		}
		$field = self::META_FIELDS[ $key ] ?? '';
		$id    = (int) $id;
		if ( ( '' === $field && '_' === $key[0] ) || isset( self::$saving[ $id ] ) || array_key_exists( $id, self::$removing ) ) {
			return;
		}
		if ( ! in_array( get_post_type( $id ), self::POST_TYPES, true ) || in_array( get_post_status( $id ), [ 'auto-draft', 'importing' ], true ) || ! self::wanted() ) {
			return;
		}
		if ( '' === $field ) {
			// 店員逛商店時，瀏覽次數這類外掛每看一次就寫一次。前台的先記著，同一個請求裡商品真的有改才一起寫。
			if ( YSShopScope::storefront() && ! isset( self::$touched[ $id ] ) ) {
				self::$aside[ $id ][ 'meta.' . $key ] = 'meta.' . $key;
				return;
			}
			self::changed( $id, [], [ 'meta.' . $key ] );
			return;
		}
		$old = get_post_meta( $id, $key, true );
		if ( 'gallery_image_ids' === $field ) {
			$old   = array_filter( explode( ',', (string) $old ) );
			$value = array_filter( explode( ',', is_scalar( $value ) ? (string) $value : '' ) );
		}
		$pair = self::pair( $field, $old, $value );
		if ( null === $pair || ( 'stock_quantity' === $field && YSShopScope::called_from( self::ORDER_STOCK ) ) ) {
			return;
		}
		self::changed( $id, [ $field => $pair ] );
	}

	// ------------------------------------------------------------------
	// 庫存、規格、複製、排序
	// ------------------------------------------------------------------

	/** @param mixed $product */
	public static function before_stock( $product ): void {
		if ( $product instanceof \WC_Product && ! isset( self::$saving[ (int) $product->get_id() ] ) && self::wanted() ) {
			self::$stock[ (int) $product->get_id() ] = $product->get_stock_quantity( 'edit' );
		}
	}

	/** @param mixed $product */
	public static function stock_set( $product ): void {
		$id = $product instanceof \WC_Product ? (int) $product->get_id() : 0;
		if ( ! array_key_exists( $id, self::$stock ) || isset( self::$saving[ $id ] ) ) {
			return;
		}
		$old = self::$stock[ $id ];
		$new = $product->get_stock_quantity( 'edit' );
		unset( self::$stock[ $id ] );
		if ( ! YSHistoryDiff::same( $old, $new ) && ! YSShopScope::called_from( self::ORDER_STOCK ) ) {
			self::changed( $id, [ 'stock_quantity' => [ $old, $new ] ], [], false, self::label( $product ) );
		}
	}

	/** @param mixed $variation_id */
	public static function variation_linked( $variation_id ): void {
		$parent = (int) wp_get_post_parent_id( (int) $variation_id );
		if ( $parent < 1 || 'auto-draft' === get_post_status( $parent ) || ! self::wanted() ) {
			return;
		}
		self::simple( $parent, 'variations_generated', 'info' );
	}

	/** @param mixed $copy @param mixed $product */
	public static function duplicated( $copy, $product = null ): void {
		if ( ! $copy instanceof \WC_Product || ! $product instanceof \WC_Product || ! self::wanted() ) {
			return;
		}
		$id                = (int) $copy->get_id();
		self::$born[ $id ] = true;
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => 'product_created',
				'object_type'  => 'product',
				'object_id'    => $id,
				'object_label' => self::label( $copy ),
				'changes'      => [ 'name' => [ null, $copy->get_name( 'edit' ) ], 'status' => [ null, $copy->get_status( 'edit' ) ] ],
				'args'         => [ 'copied_from' => self::label( $product ) . '（#' . $product->get_id() . '）' ],
				'people'       => 'none',
			]
		);
	}

	/** @param mixed $id */
	public static function reordered( $id ): void {
		self::simple( (int) $id, 'product_reordered' );
	}

	// ------------------------------------------------------------------
	// 回收桶與刪除
	// ------------------------------------------------------------------

	/** @param mixed $id */
	public static function removing( $id ): void {
		$id   = (int) $id;
		$type = get_post_type( $id );
		if ( ! in_array( $type, self::POST_TYPES, true ) || array_key_exists( $id, self::$removing ) && null !== self::$removing[ $id ] ) {
			return;
		}
		$variation = 'product_variation' === $type;
		$parent    = $variation ? (int) wp_get_post_parent_id( $id ) : 0;
		// 刪商品時 WooCommerce 會把底下的規格一起刪掉，那不是另外的操作。
		$quiet                 = in_array( get_post_status( $id ), [ 'auto-draft', 'importing' ], true ) || ( $variation && array_key_exists( $parent, self::$removing ) );
		self::$removing[ $id ] = $quiet ? null : [
			'variation' => $variation,
			'label'     => self::label_of( $id ),
		];
	}

	/** @param mixed $id */
	public static function trashed( $id ): void {
		self::removed( (int) $id, 'trashed' );
	}

	/** @param mixed $id */
	public static function restored( $id ): void {
		self::removed( (int) $id, 'restored' );
	}

	/** @param mixed $id */
	public static function deleted( $id ): void {
		self::removed( (int) $id, 'deleted' );
	}

	private static function removed( int $id, string $what ): void {
		$post = self::$removing[ $id ] ?? null;
		// 刪除中的記號：規格要留著給父商品判斷，自己用過就收掉（同一個請求裡可能先移到回收桶、再還原）。
		if ( null !== $post ) {
			self::$removing[ $id ] = null;
			YSHistory::record(
				[
					'source'       => YSWoo::SOURCE,
					'event'        => ( $post['variation'] ? 'variation_' : 'product_' ) . $what,
					'level'        => 'deleted' === $what ? 'notice' : 'info',
					'object_type'  => $post['variation'] ? 'variation' : 'product',
					'object_id'    => $id,
					'object_label' => $post['label'],
					'people'       => 'none',
				]
			);
		}
	}

	// ------------------------------------------------------------------
	// 商品屬性（全站共用的顏色、尺寸）
	// ------------------------------------------------------------------

	/** @param mixed $id @param mixed $data */
	public static function attribute_added( $id, $data = [] ): void {
		$data = is_array( $data ) ? $data : [];
		self::attribute( 'attribute_created', (int) $id, (string) ( $data['attribute_label'] ?? '' ), null );
	}

	/** 這時快取裡還是舊的屬性清單。 @param mixed $id @param mixed $data */
	public static function attribute_updated( $id, $data = [] ): void {
		$data = is_array( $data ) ? $data : [];
		$old  = null;
		foreach ( (array) wc_get_attribute_taxonomies() as $row ) {
			if ( (int) ( $row->attribute_id ?? 0 ) === (int) $id ) {
				$old = $row;
				break;
			}
		}
		$changes = [];
		foreach ( [ 'attribute_label', 'attribute_name', 'attribute_type', 'attribute_orderby', 'attribute_public' ] as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$changes[ $field ] = [ null !== $old ? ( $old->$field ?? null ) : null, $data[ $field ] ];
			}
		}
		self::attribute( 'attribute_updated', (int) $id, (string) ( $data['attribute_label'] ?? ( $old->attribute_label ?? '' ) ), $changes );
	}

	/** @param mixed $id @param mixed $name */
	public static function attribute_removing( $id, $name = '' ): void {
		$label = is_string( $name ) ? $name : '';
		foreach ( (array) wc_get_attribute_taxonomies() as $row ) {
			if ( (int) ( $row->attribute_id ?? 0 ) === (int) $id ) {
				$label = (string) $row->attribute_label;
				break;
			}
		}
		self::$attributes[ (int) $id ] = $label;
	}

	/** @param mixed $id @param mixed $name */
	public static function attribute_deleted( $id, $name = '' ): void {
		self::attribute( 'attribute_deleted', (int) $id, self::$attributes[ (int) $id ] ?? ( is_string( $name ) ? $name : '' ), null );
	}

	/** @param null|array<string,array{0:mixed,1:mixed}> $changes */
	private static function attribute( string $event, int $id, string $label, ?array $changes ): void {
		$row = [
			'source'       => YSWoo::SOURCE,
			'event'        => $event,
			'level'        => 'attribute_deleted' === $event ? 'notice' : 'info',
			'object_type'  => 'attribute',
			'object_id'    => $id,
			'object_label' => YSShopText::titled( $label, '屬性', $id ),
			'people'       => 'none',
		];
		if ( null !== $changes ) {
			$row['changes'] = $changes;
		}
		YSHistory::record( $row );
	}

	// ------------------------------------------------------------------
	// 把值換成文字
	// ------------------------------------------------------------------

	/**
	 * 一個欄位的前後值；看起來一樣就回 null。編號換成名稱，因為之後商品、圖片可能已經刪掉。
	 *
	 * @param mixed $old
	 * @param mixed $new
	 * @return null|array{0:mixed,1:mixed}
	 */
	private static function pair( string $field, $old, $new ): ?array {
		if ( in_array( $field, self::LONG, true ) ) {
			$pair = YSHistoryDiff::text( is_scalar( $old ) ? (string) $old : '', is_scalar( $new ) ? (string) $new : '' );
			return [ '', '' ] === $pair ? null : $pair;
		}
		// 屬性與下載檔是 WooCommerce 的物件，內容不公開，直接比會以為都一樣：先換成文字再比。
		if ( ! in_array( $field, [ 'attributes', 'downloads' ], true ) && YSHistoryDiff::same( $old, $new ) ) {
			return null;
		}
		$old = self::readable( $field, $old );
		$new = self::readable( $field, $new );
		return YSHistoryDiff::same( $old, $new ) ? null : [ $old, $new ];
	}

	/** @param mixed $value @return mixed */
	private static function readable( string $field, $value ) {
		switch ( $field ) {
			case 'date_on_sale_from':
			case 'date_on_sale_to':
				return YSShopText::moment( $value );
			case 'image_id':
				return self::image( (int) ( is_scalar( $value ) ? $value : 0 ) );
			case 'gallery_image_ids':
				return YSShopText::listing( array_map( static fn( $id ): string => self::image( (int) $id ), (array) $value ) );
			case 'upsell_ids':
			case 'cross_sell_ids':
			case 'children':
				return YSShopText::listing( array_map( static fn( $id ): string => YSShopText::titled( (string) get_the_title( (int) $id ), '商品', (int) $id ), (array) $value ) );
			case 'attributes':
			case 'default_attributes':
				return self::attributes_text( (array) $value );
			case 'downloads':
				return YSShopText::listing(
					array_map(
						static fn( $file ): string => $file instanceof \WC_Product_Download ? (string) $file->get_name() : ( is_array( $file ) ? (string) ( $file['name'] ?? '' ) : '' ),
						(array) $value
					)
				);
			case 'cogs_value':
				return is_scalar( $value ) ? (string) $value : null;
		}
		return $value;
	}

	/** 下載檔案的位置，只拿來比有沒有換。 @param mixed $files @return string[] */
	private static function files( $files ): array {
		$out = [];
		foreach ( is_array( $files ) ? $files : [] as $file ) {
			$out[] = $file instanceof \WC_Product_Download ? (string) $file->get_file() : ( is_array( $file ) ? (string) ( $file['file'] ?? '' ) : '' );
		}
		return $out;
	}

	private static function image( int $id ): string {
		if ( $id < 1 ) {
			return '';
		}
		$file = get_post_meta( $id, '_wp_attached_file', true );
		return is_string( $file ) && '' !== $file ? wp_basename( $file ) : '圖片 #' . $id;
	}

	/** 顏色：紅、藍；尺寸：S、M。 @param array<int|string,mixed> $attributes @param null|\WC_Product $product 規格本身，用來找自訂屬性的名稱。 */
	private static function attributes_text( array $attributes, $product = null ): string {
		$out = [];
		foreach ( $attributes as $key => $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$name    = (string) $attribute->get_name();
				$options = [];
				foreach ( (array) $attribute->get_options() as $option ) {
					$term      = $attribute->is_taxonomy() ? get_term( (int) $option, $name ) : null;
					$options[] = $term instanceof \WP_Term ? $term->name : (string) $option;
				}
				$out[] = wc_attribute_label( $name ) . '：' . YSShopText::listing( $options )
					. ( $attribute->get_variation() ? '（用於規格）' : '' ) . ( $attribute->get_visible() ? '' : '（商品頁不顯示）' );
				continue;
			}
			// 規格與預設值存成 [ 屬性代碼 => 選項代碼 ]。
			$name  = is_string( $key ) ? $key : '';
			$value = is_scalar( $attribute ) ? (string) $attribute : '';
			$term  = '' !== $value && taxonomy_exists( $name ) ? get_term_by( 'slug', $value, $name ) : null;
			// 中文的自訂屬性名稱存成網址編碼，要從商品身上找回原本的名稱。
			$label = null !== $product ? (string) wc_attribute_label( $name, $product ) : (string) wc_attribute_label( $name );
			$out[] = ( str_contains( $label, '%' ) ? rawurldecode( $label ) : $label ) . '：' . ( $term instanceof \WP_Term ? $term->name : ( '' !== $value ? $value : '任何' ) );
		}
		return implode( '；', $out );
	}

	/** @param int[] $tt_ids */
	private static function term_names( array $tt_ids, string $taxonomy ): string {
		$names = [];
		foreach ( array_slice( $tt_ids, 0, 30 ) as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				$names[] = 'product_type' === $taxonomy ? $term->slug : $term->name;
			}
		}
		return YSShopText::listing( $names );
	}

	private static function label( \WC_Product $product ): string {
		$id = (int) $product->get_id();
		if ( ! $product instanceof \WC_Product_Variation ) {
			return YSShopText::titled( (string) $product->get_name( 'edit' ), '商品', $id );
		}
		$parent = (int) $product->get_parent_id( 'edit' );
		$text   = [];
		foreach ( (array) $product->get_attributes( 'edit' ) as $name => $value ) {
			$text[ (string) $name ] = $value;
		}
		return YSShopText::titled( (string) get_post_field( 'post_title', $parent, 'raw' ), '商品', $parent ) . '（' . ( [] !== $text ? self::attributes_text( $text, $product ) : '規格 #' . $id ) . '）';
	}

	private static function label_of( int $id ): string {
		$product = wc_get_product( $id );
		return $product instanceof \WC_Product ? self::label( $product ) : YSShopText::titled( (string) get_post_field( 'post_title', $id, 'raw' ), '商品', $id );
	}

	/** 規格的商品還是「自動草稿」：正在建立商品，不逐一記規格。 */
	private static function parent_is_new( int $id ): bool {
		$parent = (int) wp_get_post_parent_id( $id );
		return $parent > 0 && 'auto-draft' === get_post_status( $parent );
	}

	/** @param array<string,mixed> $args */
	private static function simple( int $id, string $event, string $level = 'info', array $args = [] ): void {
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => $event,
				'level'        => $level,
				'object_type'  => 'product',
				'object_id'    => $id,
				'object_label' => self::label_of( $id ),
				'args'         => $args,
				'people'       => 'none',
			]
		);
	}

	// ------------------------------------------------------------------
	// 顯示
	// ------------------------------------------------------------------

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		$label  = (string) ( $row['object_label'] ?? '' );
		$edited = YSShopText::edited( $row, [ self::class, 'field_name' ], [ self::class, 'field_value' ] );
		switch ( $row['event'] ) {
			case 'product_created':
				$from           = (string) YSShopText::arg( $row, 'copied_from' );
				$edited['text'] = '' !== $from ? '複製' . YSShopText::of( '商品', $from ) . '，新增 ' . $label : '新增' . YSShopText::of( '商品', $label );
				return $edited;
			case 'variation_created':
				$edited['text'] = '新增' . YSShopText::of( '規格', $label );
				return $edited;
			case 'product_updated':
			case 'attribute_updated':
				return $edited;
			case 'variation_updated':
				// 規格只有「啟用」這個勾選，存在狀態欄裡。
				return YSShopText::edited(
					$row,
					static fn( string $field ): string => 'status' === $field ? '啟用' : self::field_name( $field ),
					static fn( string $field, $value ): string => 'status' === $field ? YSShopText::on_off( 'publish' === $value ) : self::field_value( $field, $value )
				);
			case 'variations_generated':
				return [ 'text' => '一次產生 ' . max( 1, (int) ( $row['hits'] ?? 1 ) ) . ' 個規格' ];
			case 'stock_synced':
				return [ 'text' => '背景工作更新商品庫存，共 ' . max( 1, (int) ( $row['hits'] ?? 1 ) ) . ' 筆' ];
			case 'product_reordered':
				return [ 'text' => '調整' . YSShopText::of( '商品', $label ) . ' 的排列順序' ];
			case 'product_trashed':
				return [ 'text' => '把' . YSShopText::of( '商品', $label ) . ' 移到回收桶' ];
			case 'product_restored':
				return [ 'text' => '從回收桶還原' . YSShopText::of( '商品', $label ) ];
			case 'product_deleted':
				return [ 'text' => '永久刪除' . YSShopText::of( '商品', $label ) ];
			case 'variation_trashed':
				return [ 'text' => '把' . YSShopText::of( '規格', $label ) . ' 移到回收桶' ];
			case 'variation_restored':
				return [ 'text' => '從回收桶還原' . YSShopText::of( '規格', $label ) ];
			case 'variation_deleted':
				return [ 'text' => '刪除' . YSShopText::of( '規格', $label ) ];
			case 'attribute_created':
				return [ 'text' => '新增商品屬性 ' . $label ];
			case 'attribute_deleted':
				return [ 'text' => '刪除商品屬性 ' . $label ];
		}
		return null;
	}

	public static function field_name( string $field ): string {
		$names = [
			'name'               => '名稱',
			'slug'               => '網址代稱',
			'status'             => '狀態',
			'type'               => '商品類型',
			'featured'           => '精選商品',
			'catalog_visibility' => '目錄顯示',
			'description'        => '商品說明',
			'short_description'  => '簡短說明',
			'sku'                => '貨號（SKU）',
			'global_unique_id'   => '國際條碼',
			'regular_price'      => '原價',
			'sale_price'         => '特價',
			'date_on_sale_from'  => '特價開始',
			'date_on_sale_to'    => '特價結束',
			'cogs_value'         => '成本',
			'tax_status'         => '課稅方式',
			'tax_class'          => '稅別',
			'manage_stock'       => '管理庫存',
			'stock_quantity'     => '庫存數量',
			'stock_status'       => '庫存狀態',
			'backorders'         => '允許預購',
			'low_stock_amount'   => '低庫存門檻',
			'sold_individually'  => '每單限購一件',
			'weight'             => '重量',
			'length'             => '長',
			'width'              => '寬',
			'height'             => '高',
			'upsell_ids'         => '推薦商品',
			'cross_sell_ids'     => '交叉銷售商品',
			'children'           => '組合內的商品',
			'reviews_allowed'    => '開放評價',
			'purchase_note'      => '購買備註',
			'attributes'         => '屬性',
			'default_attributes' => '預設規格',
			'menu_order'         => '排列順序',
			'post_password'      => '密碼保護',
			'virtual'            => '虛擬商品',
			'downloadable'       => '可下載',
			'downloads'          => '下載檔案',
			'download_limit'     => '下載次數上限',
			'download_expiry'    => '下載期限（天）',
			'category_ids'       => '分類',
			'tag_ids'            => '標籤',
			'brand_ids'          => '品牌',
			'shipping_class_id'  => '運送類別',
			'image_id'           => '商品圖片',
			'gallery_image_ids'  => '商品圖庫',
			'product_url'        => '外部商品網址',
			'button_text'        => '按鈕文字',
			'attribute_label'    => '名稱',
			'attribute_name'     => '代稱',
			'attribute_type'     => '類型',
			'attribute_orderby'  => '排序方式',
			'attribute_public'   => '開放彙整頁',
		];
		if ( isset( $names[ $field ] ) ) {
			return $names[ $field ];
		}
		return str_starts_with( $field, 'meta.' ) ? '自訂欄位 ' . substr( $field, 5 ) : $field;
	}

	/** @param mixed $value */
	public static function field_value( string $field, $value ): string {
		$words = [
			'status'             => [ 'publish' => '已發佈', 'draft' => '草稿', 'pending' => '待審', 'private' => '私密', 'future' => '排程', 'trash' => '回收桶' ],
			'stock_status'       => [ 'instock' => '有庫存', 'outofstock' => '缺貨', 'onbackorder' => '預購中' ],
			'backorders'         => [ 'no' => '不允許', 'notify' => '允許，但提醒顧客', 'yes' => '允許' ],
			'catalog_visibility' => [ 'visible' => '商店與搜尋結果', 'catalog' => '只在商店', 'search' => '只在搜尋結果', 'hidden' => '隱藏' ],
			'tax_status'         => [ 'taxable' => '應稅', 'shipping' => '只有運費課稅', 'none' => '不課稅' ],
			'attribute_orderby'  => [ 'menu_order' => '自訂順序', 'name' => '名稱', 'name_num' => '名稱（數字）', 'id' => '編號' ],
			'type'               => [ 'simple' => '簡單商品', 'variable' => '可變商品', 'grouped' => '組合商品', 'external' => '外部商品' ],
		];
		$text  = YSShopText::plain( $value );
		if ( isset( $words[ $field ] ) ) {
			return $words[ $field ][ $text ] ?? $text;
		}
		if ( in_array( $field, [ 'featured', 'manage_stock', 'sold_individually', 'reviews_allowed', 'virtual', 'downloadable', 'attribute_public' ], true ) ) {
			return 'parent' === $value ? '跟著商品' : YSShopText::on_off( $value );
		}
		if ( in_array( $field, [ 'download_limit', 'download_expiry' ], true ) && '-1' === $text ) {
			return '不限';
		}
		return $text;
	}
}
