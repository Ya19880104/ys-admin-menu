<?php
/**
 * WooCommerce 優惠券（v1.13.0）：新增、改折扣與限制、回收桶、刪除。
 *
 * 優惠券沒有自己的存檔事件，走 WooCommerce 通用的那一個，要自己認是不是優惠券。
 * 使用次數、誰用過是顧客結帳時累加的，不記；限定的 Email 是顧客資料，只記有改過。
 *
 * @package YangSheep\AdminMenu\History\Sources\Woo
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Woo;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryDiff;

defined( 'ABSPATH' ) || exit;

final class YSWooCouponHistory {

	private const POST_TYPE = 'shop_coupon';

	private const NAMES = [
		'code'                        => '優惠碼',
		'description'                 => '說明',
		'status'                      => '狀態',
		'discount_type'               => '折扣類型',
		'amount'                      => '折扣數值',
		'free_shipping'               => '免運費',
		'date_expires'                => '到期日',
		'minimum_amount'              => '最低消費',
		'maximum_amount'              => '最高消費',
		'individual_use'              => '不可跟其他優惠券合用',
		'exclude_sale_items'          => '特價商品不適用',
		'product_ids'                 => '適用商品',
		'excluded_product_ids'        => '排除商品',
		'product_categories'          => '適用分類',
		'excluded_product_categories' => '排除分類',
		'usage_limit'                 => '總使用次數上限',
		'usage_limit_per_user'        => '每人使用次數上限',
		'limit_usage_to_x_items'      => '最多適用幾件',
		'email_restrictions'          => '限定的 Email',
	];

	/** 新增那一筆只寫這幾項。 */
	private const FIRST = [ 'code', 'status', 'discount_type', 'amount', 'date_expires', 'free_shipping' ];

	/** @var array<int,array{raw:array<string,mixed>,created:bool,pairs:array<string,array{0:mixed,1:mixed}>,fields:string[]}> */
	private static array $waiting = [];

	/** @var array<int,int> */
	private static array $saving = [];

	/** @var array<int,bool> */
	private static array $born = [];

	/** @var array<int,string> */
	private static array $removing = [];

	public static function register(): void {
		foreach ( [ 'data', 'coupon' ] as $type ) {
			YSShopHook::on( 'woocommerce_before_' . $type . '_object_save', [ self::class, 'before_save' ], PHP_INT_MAX );
			YSShopHook::on( 'woocommerce_after_' . $type . '_object_save', [ self::class, 'after_save' ] );
		}
		YSShopHook::on( 'transition_post_status', [ self::class, 'status_moved' ], 10, 3 );
		YSShopHook::on( 'post_updated', [ self::class, 'post_updated' ], 10, 3 );
		foreach ( [ 'wp_trash_post', 'untrash_post', 'before_delete_post' ] as $hook ) {
			YSShopHook::on( $hook, [ self::class, 'removing' ], 0 );
		}
		YSShopHook::on( 'trashed_post', [ self::class, 'trashed' ] );
		YSShopHook::on( 'untrashed_post', [ self::class, 'restored' ] );
		YSShopHook::on( 'deleted_post', [ self::class, 'deleted' ] );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$waiting  = [];
		self::$saving   = [];
		self::$born     = [];
		self::$removing = [];
	}

	/** @param mixed $coupon */
	public static function before_save( $coupon ): void {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return;
		}
		$id  = (int) $coupon->get_id();
		$key = spl_object_id( $coupon );
		if ( isset( self::$waiting[ $key ] ) && YSWoo::saved( $coupon, self::$waiting[ $key ]['raw'] ) ) {
			self::commit( $coupon );
		}
		unset( self::$waiting[ $key ] );
		if ( $id > 0 ) {
			self::$saving[ $id ] = ( self::$saving[ $id ] ?? 0 ) + 1;
		}
		$changes = (array) $coupon->get_changes();
		if ( ( [] === $changes && $id > 0 ) || ! self::wanted() ) {
			return;
		}
		$old    = YSWoo::data( $coupon );
		$pairs  = [];
		$fields = [];
		foreach ( $changes as $field => $new ) {
			$before = $id > 0 ? ( $old[ $field ] ?? null ) : null;
			if ( ! isset( self::NAMES[ $field ] ) || YSHistoryDiff::same( $before, $new ) ) {
				continue;
			}
			if ( 'email_restrictions' === $field ) {
				$fields[] = $field;
				continue;
			}
			$pair = [ self::readable( $field, $before ), self::readable( $field, $new ) ];
			if ( ! YSHistoryDiff::same( $pair[0], $pair[1] ) ) {
				$pairs[ $field ] = $pair;
			}
		}
		self::$waiting[ $key ] = [
			'raw'     => $changes,
			'created' => $id < 1,
			'pairs'   => $pairs,
			'fields'  => $fields,
		];
	}

	/** @param mixed $coupon */
	public static function after_save( $coupon ): void {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return;
		}
		$id = (int) $coupon->get_id();
		if ( isset( self::$saving[ $id ] ) && --self::$saving[ $id ] < 1 ) {
			unset( self::$saving[ $id ] );
		}
		self::commit( $coupon );
	}

	private static function commit( \WC_Coupon $coupon ): void {
		$id   = (int) $coupon->get_id();
		$save = self::$waiting[ spl_object_id( $coupon ) ] ?? null;
		unset( self::$waiting[ spl_object_id( $coupon ) ] );
		if ( null !== $save && $id > 0 ) {
			self::changed( $id, $save['pairs'], $save['fields'], $save['created'], (string) $coupon->get_code( 'edit' ) );
		}
	}

	/** @param mixed $new @param mixed $old @param mixed $post */
	public static function status_moved( $new, $old, $post = null ): void {
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type || ! in_array( $old, [ 'new', 'auto-draft' ], true )
			|| in_array( $new, [ 'new', 'auto-draft', 'inherit', 'trash' ], true ) || ! self::wanted() ) {
			return;
		}
		self::changed( (int) $post->ID, [ 'code' => [ null, $post->post_title ], 'status' => [ null, (string) $new ] ], [], true, $post->post_title );
	}

	/** 優惠碼、說明、狀態由 WordPress 的文章存檔寫，不經過優惠券物件。 @param mixed $id @param mixed $after @param mixed $before */
	public static function post_updated( $id, $after = null, $before = null ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || self::POST_TYPE !== $after->post_type || isset( self::$saving[ (int) $id ] ) ) {
			return;
		}
		$off = [ 'trash', 'auto-draft' ];
		if ( in_array( $after->post_status, $off, true ) || in_array( $before->post_status, $off, true ) || ! self::wanted() ) {
			return;
		}
		if ( YSShopScope::first_save( (int) $id ) ) {
			self::changed( (int) $id, [ 'code' => [ null, $after->post_title ], 'status' => [ null, $after->post_status ] ], [], true, $after->post_title );
			return;
		}
		$pairs = [];
		foreach ( [ 'post_title' => 'code', 'post_excerpt' => 'description', 'post_status' => 'status' ] as $column => $field ) {
			if ( $before->$column !== $after->$column ) {
				$pairs[ $field ] = [ $before->$column, $after->$column ];
			}
		}
		self::changed( (int) $id, $pairs, [], false, $after->post_title );
	}

	/**
	 * @param array<string,array{0:mixed,1:mixed}> $pairs
	 * @param string[]                             $fields
	 */
	private static function changed( int $id, array $pairs, array $fields, bool $created, string $code ): void {
		$created = $created || isset( self::$born[ $id ] ) || YSShopScope::first_save( $id );
		if ( $created ) {
			self::$born[ $id ] = true;
			$pairs             = array_intersect_key( $pairs, array_flip( self::FIRST ) );
			foreach ( $pairs as $field => $pair ) {
				$pairs[ $field ] = [ null, $pair[1] ];
			}
			$fields = [];
		}
		if ( [] === $pairs && [] === $fields ) {
			return;
		}
		self::record( $id, $created ? 'coupon_created' : 'coupon_updated', $code, $pairs, $fields );
	}

	private static function wanted(): bool {
		return ! YSShopScope::autosaving() && ! YSShopScope::storefront();
	}

	/** @param mixed $id */
	public static function removing( $id ): void {
		$id = (int) $id;
		if ( self::POST_TYPE === get_post_type( $id ) && 'auto-draft' !== get_post_status( $id ) ) {
			self::$removing[ $id ] = (string) get_post_field( 'post_title', $id, 'raw' );
		}
	}

	/** @param mixed $id */
	public static function trashed( $id ): void {
		self::removed( (int) $id, 'coupon_trashed' );
	}

	/** @param mixed $id */
	public static function restored( $id ): void {
		self::removed( (int) $id, 'coupon_restored' );
	}

	/** @param mixed $id */
	public static function deleted( $id ): void {
		self::removed( (int) $id, 'coupon_deleted' );
	}

	private static function removed( int $id, string $event ): void {
		if ( isset( self::$removing[ $id ] ) ) {
			$code = self::$removing[ $id ];
			unset( self::$removing[ $id ] );
			self::record( $id, $event, $code, null, [], 'coupon_deleted' === $event ? 'notice' : 'info' );
		}
	}

	/**
	 * @param null|array<string,array{0:mixed,1:mixed}> $pairs
	 * @param string[]                                  $fields
	 */
	private static function record( int $id, string $event, string $code, ?array $pairs, array $fields = [], string $level = 'info' ): void {
		$row = [
			'source'       => YSWoo::SOURCE,
			'event'        => $event,
			'level'        => $level,
			'object_type'  => 'coupon',
			'object_id'    => $id,
			'object_label' => YSShopText::titled( $code, '優惠券', $id ),
			'people'       => 'none',
		];
		if ( null !== $pairs ) {
			$row['changes'] = $pairs;
			$row['fields']  = $fields;
		}
		YSHistory::record( $row );
	}

	/** @param mixed $value @return mixed */
	private static function readable( string $field, $value ) {
		switch ( $field ) {
			case 'date_expires':
				return YSShopText::moment( $value );
			case 'product_ids':
			case 'excluded_product_ids':
				return YSShopText::listing( array_map( static fn( $id ): string => YSShopText::titled( (string) get_the_title( (int) $id ), '商品', (int) $id ), (array) $value ) );
			case 'product_categories':
			case 'excluded_product_categories':
				return YSShopText::listing(
					array_map(
						static function ( $id ): string {
							$term = get_term( (int) $id, 'product_cat' );
							return $term instanceof \WP_Term ? $term->name : '分類 #' . (int) $id;
						},
						(array) $value
					)
				);
			case 'usage_limit':
			case 'usage_limit_per_user':
			case 'limit_usage_to_x_items':
				return (int) $value > 0 ? (int) $value : null;
			case 'amount':
			case 'minimum_amount':
			case 'maximum_amount':
				return is_numeric( $value ) && (float) $value > 0 ? YSWoo::amount( $value ) : null;
		}
		return $value;
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		$label = (string) ( $row['object_label'] ?? '' );
		switch ( $row['event'] ) {
			case 'coupon_created':
			case 'coupon_updated':
				$edited = YSShopText::edited( $row, [ self::class, 'field_name' ], [ self::class, 'field_value' ] );
				if ( 'coupon_created' === $row['event'] ) {
					$edited['text'] = '新增' . YSShopText::of( '優惠券', $label );
				}
				return $edited;
			case 'coupon_trashed':
				return [ 'text' => '把' . YSShopText::of( '優惠券', $label ) . ' 移到回收桶' ];
			case 'coupon_restored':
				return [ 'text' => '從回收桶還原' . YSShopText::of( '優惠券', $label ) ];
			case 'coupon_deleted':
				return [ 'text' => '永久刪除' . YSShopText::of( '優惠券', $label ) ];
		}
		return null;
	}

	public static function field_name( string $field ): string {
		return self::NAMES[ $field ] ?? $field;
	}

	/** @param mixed $value */
	public static function field_value( string $field, $value ): string {
		if ( in_array( $field, [ 'free_shipping', 'individual_use', 'exclude_sale_items' ], true ) ) {
			return YSShopText::on_off( $value );
		}
		$text = YSShopText::plain( $value );
		if ( 'status' === $field ) {
			return YSWooProductHistory::field_value( $field, $value );
		}
		if ( 'discount_type' === $field && '' !== $text && function_exists( 'wc_get_coupon_types' ) ) {
			return (string) ( wc_get_coupon_types()[ $text ] ?? $text );
		}
		return $text;
	}
}
