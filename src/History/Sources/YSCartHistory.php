<?php
/**
 * 操作歷史的來源：YS CART（v1.13.0）。
 *
 * 這裡只決定掛哪幾塊、動作怎麼分組、對象點過去是哪一頁；實際的記錄在 Cart/ 底下。
 *
 * @package YangSheep\AdminMenu\History\Sources
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources;

use YangSheep\AdminMenu\History\Sources\Cart\YSCart;
use YangSheep\AdminMenu\History\Sources\Cart\YSCartActivityHistory;
use YangSheep\AdminMenu\History\Sources\Cart\YSCartMemberHistory;
use YangSheep\AdminMenu\History\Sources\Cart\YSCartOrderHistory;
use YangSheep\AdminMenu\History\Sources\Cart\YSCartRequestHistory;
use YangSheep\AdminMenu\History\Sources\Cart\YSCartStoreHistory;
use YangSheep\AdminMenu\History\Sources\Cart\YSCartText;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopLinks;
use YangSheep\AdminMenu\History\YSHistorySource;

defined( 'ABSPATH' ) || exit;

final class YSCartHistory implements YSHistorySource {

	public static function id(): string {
		return YSCart::SOURCE;
	}

	public static function label(): string {
		return 'YS CART';
	}

	public static function available(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' );
	}

	public static function register(): void {
		YSCartOrderHistory::register();
		YSCartMemberHistory::register();
		YSCartStoreHistory::register();
		YSCartActivityHistory::register();
		YSCartRequestHistory::register();
		// 門面在 0 與最後各寫一次；趕在它們前面，把放著的交出去。
		YSShopHook::on( 'shutdown', [ self::class, 'settle' ], -10, 0 );
		YSShopHook::on( 'shutdown', [ self::class, 'settle' ], PHP_INT_MAX - 1, 0 );
	}

	/** 請求結束：同一件事留最清楚的那一個，交給門面。 */
	public static function settle(): void {
		YSCartMemberHistory::settle();
		YSCartRequestHistory::settle();
		YSCart::release();
	}

	public static function groups(): array {
		$each = static function ( string ...$kinds ): array {
			$out = [];
			foreach ( $kinds as $kind ) {
				foreach ( [ 'created', 'updated', 'trashed', 'restored', 'deleted' ] as $action ) {
					$out[] = $kind . '_' . $action;
				}
			}
			return $out;
		};
		return [
			'orders'        => [ '訂單', array_merge( $each( 'order' ), [ 'order_status_changed', 'order_printed' ] ) ],
			'refunds'       => [ '退款', [ 'order_refunded', 'refund_requested', 'refund_resolved' ] ],
			'shipments'     => [ '出貨', [ 'shipment_created', 'shipment_updated', 'shipment_status_changed', 'shipment_canceled' ] ],
			'invoices'      => [ '發票', [ 'invoice_issued', 'invoice_failed', 'invoice_voided', 'invoice_updated' ] ],
			'subscriptions' => [ '訂閱', array_merge( $each( 'subscription' ), [ 'subscription_canceled', 'subscription_suspended', 'subscription_reactivated', 'subscription_order_created', 'subscription_period_resolved', 'subscription_skipped', 'subscription_skip_undone' ] ) ],
			'products'      => [ '商品', array_merge( $each( 'product', 'category', 'brand', 'file' ), [ 'product_published', 'product_unpublished' ] ) ],
			'offers'        => [ '優惠活動', array_merge( $each( 'coupon', 'discount', 'addon', 'combo' ), [ 'coupon_granted' ] ) ],
			'members'       => [ '會員與購物金', array_merge( [ 'customer_updated', 'customer_deleted', 'customer_tier_changed', 'credit_adjusted', 'credit_batch' ], $each( 'tier', 'credit_rule', 'credit_campaign' ) ) ],
			'gateways'      => [ '金流與物流設定', [ 'gateway_updated' ] ],
			'settings'      => [ '商店設定', array_merge( [ 'settings_updated', 'tool_run' ], $each( 'other' ) ) ],
			'access'        => [ '授權與金鑰', array_merge( [ 'license_status_changed', 'license_updated', 'permission_updated', 'site_confirmed', 'api_key_created', 'api_key_updated', 'api_key_revoked' ], $each( 'webhook' ) ) ],
			'transfer'      => [ '匯入與匯出', [ 'data_imported', 'data_exported' ] ],
		];
	}

	/**
	 * 畫一頁之前先把這頁的對象一次查完，describe() 就不用每一列各查一次。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function prime( array $rows ): void {
		foreach ( YSShopLinks::ids( $rows, self::id() ) as $type => $ids ) {
			$kind = substr( $type, strlen( YSCart::PREFIX ) );
			if ( isset( YSCart::KINDS[ $kind ] ) ) {
				YSShopLinks::load( $type, $ids, YSCart::table( YSCart::KINDS[ $kind ][1] ), 'id' );
			}
		}
	}

	public static function describe( array $row ): ?array {
		$said = YSCartText::describe( $row );
		if ( null === $said ) {
			return null;
		}
		$url = self::url( (string) ( $row['object_type'] ?? '' ), (string) ( $row['object_id'] ?? '' ) );
		return '' !== $url ? $said + [ 'url' => $url ] : $said;
	}

	/** 對象的後台網址；對象不在了、或這一頁沒先查過，就不給。 */
	private static function url( string $type, string $object_id ): string {
		if ( ! self::available() || '' === $object_id ) {
			return '';
		}
		if ( YSCart::PREFIX . 'page' === $type ) {
			[ $page, $part ] = explode( '/', $object_id, 2 ) + [ 1 => '' ];
			$part            = '' === $part ? '' : ( 'ys-ec-emails' === $page ? '&action=edit&email_key=' : '&tab=' ) . rawurlencode( $part );
			return admin_url( 'admin.php?page=' . rawurlencode( $page ) . $part );
		}
		$kind = substr( $type, strlen( YSCart::PREFIX ) );
		return isset( YSCart::KINDS[ $kind ] ) && null !== YSShopLinks::get( $type, (int) $object_id )
			? admin_url( 'admin.php?page=' . YSCart::KINDS[ $kind ][3] . '&id=' . (int) $object_id )
			: '';
	}
}
