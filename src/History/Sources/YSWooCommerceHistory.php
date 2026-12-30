<?php
/**
 * 操作歷史的來源：WooCommerce（v1.13.0）。
 *
 * 這裡只決定掛哪幾塊、動作怎麼分組、一列交給哪一塊寫成文字；實際的記錄在 Woo/ 底下，一種對象一個檔。
 *
 * @package YangSheep\AdminMenu\History\Sources
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopLinks;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooApiHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooCouponHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooCustomerHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooJobHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooOrderHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooProductHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooSettingsHistory;
use YangSheep\AdminMenu\History\Sources\Woo\YSWooShippingHistory;
use YangSheep\AdminMenu\History\YSHistorySource;

defined( 'ABSPATH' ) || exit;

final class YSWooCommerceHistory implements YSHistorySource {

	/** 每一塊各管一種對象。 */
	private const PARTS = [
		YSWooOrderHistory::class,
		YSWooProductHistory::class,
		YSWooCouponHistory::class,
		YSWooSettingsHistory::class,
		YSWooShippingHistory::class,
		YSWooApiHistory::class,
		YSWooCustomerHistory::class,
		YSWooJobHistory::class,
	];

	public static function id(): string {
		return 'woocommerce';
	}

	public static function label(): string {
		return 'WooCommerce';
	}

	public static function available(): bool {
		return class_exists( 'WooCommerce', false );
	}

	public static function register(): void {
		foreach ( self::PARTS as $part ) {
			$part::register();
		}
	}

	public static function groups(): array {
		return [
			'orders'      => [ '訂單', [ 'order_created', 'order_updated', 'order_status_changed', 'order_email_resent', 'order_trashed', 'order_restored', 'order_deleted' ] ],
			'refunds'     => [ '退款', [ 'order_refunded', 'refund_deleted' ] ],
			'order_notes' => [ '訂單備註', [ 'order_note_added', 'order_note_deleted' ] ],
			'products'    => [ '商品', [ 'product_created', 'product_updated', 'product_reordered', 'product_trashed', 'product_restored', 'product_deleted', 'variation_created', 'variation_updated', 'variations_generated', 'variation_trashed', 'variation_restored', 'variation_deleted', 'stock_synced', 'attribute_created', 'attribute_updated', 'attribute_deleted' ] ],
			'transfer'    => [ '匯入與匯出', [ 'products_imported', 'products_exported', 'report_exported' ] ],
			'coupons'     => [ '優惠券', [ 'coupon_created', 'coupon_updated', 'coupon_trashed', 'coupon_restored', 'coupon_deleted' ] ],
			'customers'   => [ '顧客資料', [ 'customer_updated' ] ],
			'gateways'    => [ '付款設定', [ 'gateway_updated' ] ],
			'shipping'    => [ '運送與稅率', [ 'shipping_zone_created', 'shipping_zone_updated', 'shipping_zone_deleted', 'shipping_zones_reordered', 'shipping_method_added', 'shipping_method_updated', 'shipping_method_deleted', 'shipping_class_created', 'shipping_class_updated', 'shipping_class_deleted', 'tax_rate_created', 'tax_rate_updated', 'tax_rate_deleted', 'tax_rates_imported' ] ],
			'settings'    => [ '商店設定', [ 'settings_updated', 'email_updated', 'tool_run' ] ],
			'api'         => [ 'API 與 Webhook', [ 'api_key_created', 'api_key_updated', 'api_key_revoked', 'webhook_created', 'webhook_updated', 'webhook_deleted' ] ],
		];
	}

	/**
	 * 畫一頁之前先把這頁的對象一次查完，describe() 就不用每一列各查一次。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function prime( array $rows ): void {
		global $wpdb;
		$ids   = YSShopLinks::ids( $rows, self::id() );
		$posts = array_merge( $ids['product'] ?? [], $ids['variation'] ?? [], $ids['coupon'] ?? [], self::hpos() ? [] : ( $ids['order'] ?? [] ) );
		YSShopLinks::load( 'woo_post', $posts, $wpdb->posts, 'ID', [ 'post_type', 'post_status', 'post_parent' ] );
		if ( self::hpos() ) {
			YSShopLinks::load( 'woo_order', $ids['order'] ?? [], $wpdb->prefix . 'wc_orders', 'id', [ 'status', 'type' ] );
		}
		YSShopLinks::load( 'woo_customer', $ids['customer'] ?? [], $wpdb->users, 'ID' );
	}

	public static function describe( array $row ): ?array {
		foreach ( self::PARTS as $part ) {
			$said = $part::describe( $row );
			if ( null !== $said ) {
				$url = self::url( (string) ( $row['object_type'] ?? '' ), (string) ( $row['object_id'] ?? '' ) );
				return '' !== $url ? $said + [ 'url' => $url ] : $said;
			}
		}
		return null;
	}

	/** 對象的後台網址；對象不在了、或這一頁沒先查過，就不給。 */
	private static function url( string $type, string $object_id ): string {
		$id = (int) $object_id;
		switch ( $type ) {
			case 'order':
				if ( self::hpos() ) {
					$order = YSShopLinks::get( 'woo_order', $id );
					$page  = 'shop_subscription' === ( $order['type'] ?? '' ) ? 'wc-orders--shop_subscription' : 'wc-orders';
					return null !== $order && 'trash' !== $order['status'] ? admin_url( 'admin.php?page=' . $page . '&action=edit&id=' . $id ) : '';
				}
				return self::post_url( $id );
			case 'product':
			case 'variation':
			case 'coupon':
				return self::post_url( $id );
			case 'customer':
				return null !== YSShopLinks::get( 'woo_customer', $id ) ? admin_url( 'user-edit.php?user_id=' . $id ) : '';
			case 'gateway':
				return '' !== $object_id ? admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . rawurlencode( strtolower( $object_id ) ) ) : '';
			case 'settings':
				if ( 'permalinks' === $object_id ) {
					return admin_url( 'options-permalink.php' );
				}
				$place = explode( '/', $object_id, 2 );
				return '' !== $object_id ? admin_url( 'admin.php?page=wc-settings&tab=' . rawurlencode( $place[0] ) . ( isset( $place[1] ) ? '&section=' . rawurlencode( $place[1] ) : '' ) ) : '';
			case 'shipping_class':
				return admin_url( 'admin.php?page=wc-settings&tab=shipping&section=classes' );
			case 'shipping_zone':
			case 'shipping_method':
				return admin_url( 'admin.php?page=wc-settings&tab=shipping' );
			case 'tax_rate':
				return admin_url( 'admin.php?page=wc-settings&tab=tax' );
			case 'api_key':
				return admin_url( 'admin.php?page=wc-settings&tab=advanced&section=keys' );
			case 'webhook':
				return admin_url( 'admin.php?page=wc-settings&tab=advanced&section=webhooks' );
			case 'attribute':
				return admin_url( 'edit.php?post_type=product&page=product_attributes' );
			case 'email':
				return admin_url( 'admin.php?page=wc-settings&tab=email' );
		}
		return '';
	}

	/** 規格沒有自己的編輯頁，點過去是它的商品。 */
	private static function post_url( int $id ): string {
		$post = YSShopLinks::get( 'woo_post', $id );
		if ( null === $post || in_array( $post['post_status'], [ 'trash', 'auto-draft' ], true ) ) {
			return '';
		}
		$target = 'product_variation' === $post['post_type'] ? (int) $post['post_parent'] : $id;
		return $target > 0 ? admin_url( 'post.php?post=' . $target . '&action=edit' ) : '';
	}

	/** 訂單是不是存在新的訂單表。 */
	private static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}
}
