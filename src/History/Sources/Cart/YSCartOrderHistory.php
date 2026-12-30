<?php
/**
 * YS CART 的訂單、退款、出貨、發票（v1.13.0）：都有現成的 hook。
 *
 * 顧客自己下單不記（訂單列表本來就有），下單那個請求裡跟著變的狀態也不記；
 * 之後付款通知改狀態才記，沒有「人」在做，標成系統。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSCartOrderHistory {

	/** 這個請求裡顧客剛下的單。 @var array<int,true> */
	private static array $fresh = [];

	public static function register(): void {
		YSShopHook::on( 'ys_ec_order_created', [ self::class, 'created' ], 10, 2 );
		YSShopHook::on( 'ys_ec_order_status_changed', [ self::class, 'status_changed' ], 10, 3 );
		YSShopHook::on( 'ys_ec_order_deleted', [ self::class, 'deleted' ], 10, 3 );
		YSShopHook::on( 'ys_ec_order_destination_revised', [ self::class, 'destination_revised' ], 10, 4 );
		YSShopHook::on( 'ys_ec_store_changed', [ self::class, 'store_changed' ], 10, 2 );
		YSShopHook::on( 'ys_ec_order_printed', [ self::class, 'printed' ], 10, 2 );
		YSShopHook::on( 'ys_ec_order_refunded', [ self::class, 'refunded' ], 10, 4 );
		YSShopHook::on( 'ys_ec_refund_finalization_resolved', [ self::class, 'refund_resolved' ], 10, 3 );
		YSShopHook::on( 'ys_ec_after_create_shipment', [ self::class, 'shipment_created' ], 10, 2 );
		YSShopHook::on( 'ys_ec_shipping_status_updated', [ self::class, 'shipping_status' ], 10, 3 );
		foreach ( [ 'issued', 'failed', 'voided' ] as $what ) {
			YSShopHook::on(
				'ys_ec_invoice_' . $what,
				static function ( $order_id, $invoice_id = 0, $row = [] ) use ( $what ): void {
					self::invoice( $what, (int) $order_id, (int) $invoice_id, $row );
				},
				10,
				3
			);
		}
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$fresh = [];
	}

	/** 這張訂單的事要不要記：顧客剛下的單不記。 */
	public static function wanted( int $order_id ): bool {
		return $order_id > 0 && ! isset( self::$fresh[ $order_id ] );
	}

	/** @param mixed $id @param mixed $data */
	public static function created( $id, $data = [] ): void {
		$id = (int) $id;
		if ( ! YSShopScope::person() ) {
			self::$fresh[ $id ] = true;
			YSCart::forget( 'order', $id ); // 結帳時先付款、改狀態、開發票，全部完成才通知「建立」。
			return;
		}
		self::note( 'order_created', $id, 'order' );
	}

	/** @param mixed $id @param mixed $old @param mixed $new */
	public static function status_changed( $id, $old = '', $new = '' ): void {
		$old = YSCart::text( $old );
		$new = YSCart::text( $new );
		if ( $old === $new ) {
			return;
		}
		// 垃圾桶在 YS CART 也是一種狀態。
		$event = 'trash' === $new ? 'order_trashed' : ( 'trash' === $old ? 'order_restored' : 'order_status_changed' );
		self::note(
			$event,
			(int) $id,
			'order.status',
			[
				'level'   => 'trash' === $new ? 'notice' : 'info',
				'changes' => [ 'status' => [ $old, $new ] ],
			]
		);
	}

	/** 刪除之後就查不到訂單編號了，用帶過來的那一份。 @param mixed $id @param mixed $context @param mixed $order */
	public static function deleted( $id, $context = '', $order = null ): void {
		YSCart::remember( 'order', (int) $id, YSCart::text( ( (object) $order )->order_number ?? '' ) );
		self::note( 'order_deleted', (int) $id, 'order.status', [ 'level' => 'notice' ] );
	}

	/** 收件資料改了哪幾欄；內容是顧客的個人資料，只留欄位名稱。 @param mixed $id @param mixed $entry @param mixed $before @param mixed $after */
	public static function destination_revised( $id, $entry = '', $before = [], $after = [] ): void {
		$before = (array) $before;
		$after  = (array) $after;
		$fields = [];
		foreach ( array_keys( $before + $after ) as $field ) {
			if ( ( $before[ $field ] ?? null ) != ( $after[ $field ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 資料庫讀出來的是文字
				$fields[] = (string) $field;
			}
		}
		self::note( 'order_updated', (int) $id, 'order.address', [ 'fields' => [] !== $fields ? $fields : [ 'shipping_address' ] ] );
	}

	/** @param mixed $id @param mixed $store */
	public static function store_changed( $id, $store = [] ): void {
		self::note( 'order_updated', (int) $id, 'order.address', [ 'fields' => [ 'pickup_store' ] ] );
	}

	/** 一次列印很多張：寫成一筆，附上訂單編號。 @param mixed $id @param mixed $type */
	public static function printed( $id, $type = '' ): void {
		$id = (int) $id;
		if ( ! YSShopScope::person() || ! self::wanted( $id ) ) {
			return;
		}
		$name = YSCart::name( 'order', $id );
		YSCart::hold(
			'order.print|' . $id,
			[
				'source'     => YSCart::SOURCE,
				'event'      => 'order_printed',
				'people'     => 'none',
				'args'       => [ 'paper' => 'invoice' === $type ? '訂單' : '出貨單' ],
				'merge'      => 'print|' . YSCart::text( $type ) . '|' . get_current_user_id(),
				'merge_list' => [ 'orders' => '' !== $name ? $name : '#' . $id ],
			]
		);
	}

	/** @param mixed $id @param mixed $amount @param mixed $reason @param mixed $request_id */
	public static function refunded( $id, $amount = 0, $reason = '', $request_id = '' ): void {
		self::note( 'order_refunded', (int) $id, 'refund', self::refund( (int) $id, YSCart::amount( $amount ), YSCart::text( $request_id ) ) );
	}

	/**
	 * 一次退款。後台按下去時先記一筆，YS CART 的通知之後才由排程補送，金流也可能重送：編號相同的都是同一次。
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed> YSHistory::record() 的欄位。
	 */
	public static function refund( int $id, string $amount, string $request_id, array $args = [] ): array {
		return array_filter(
			[
				'level'        => 'notice',
				'changes'      => '' !== $amount && '0' !== $amount ? [ 'refund_amount' => [ null, $amount ] ] : null,
				'args'         => $args + [ 'batch' => true ], // 補送與重送不是又退了一次，不顯示次數
				'merge'        => '' !== $request_id ? 'refund|' . $id . '|' . $request_id : null,
				'merge_window' => YSHistory::MERGE_MAX,
			]
		);
	}

	/** @param mixed $id @param mixed $request_id @param mixed $mark */
	public static function refund_resolved( $id, $request_id = '', $mark = '' ): void {
		if ( YSShopScope::person() ) {
			self::note( 'refund_resolved', (int) $id, 'refund', [ 'level' => 'notice', 'args' => [ 'mark' => sanitize_key( YSCart::text( $mark ) ) ] ] );
		}
	}

	/** @param mixed $id @param mixed $result */
	public static function shipment_created( $id, $result = [] ): void {
		if ( is_array( $result ) && ! empty( $result['success'] ) ) {
			self::note( 'shipment_created', (int) $id, 'shipping' );
		}
	}

	/** 注意順序：新的在前。 @param mixed $id @param mixed $new @param mixed $old */
	public static function shipping_status( $id, $new = '', $old = '' ): void {
		$pair = [ YSCart::text( $old ), YSCart::text( $new ) ];
		if ( $pair[0] !== $pair[1] ) {
			self::note( 'shipment_status_changed', (int) $id, 'shipping', [ 'changes' => [ 'shipping_status' => $pair ] ] );
		}
	}

	/** @param mixed $row */
	private static function invoice( string $what, int $order_id, int $invoice_id, $row ): void {
		$number = YSCart::text( ( (array) $row )['invoice_number'] ?? '' );
		if ( '' === $number && $invoice_id > 0 ) {
			$number = YSCart::look_up( 'invoices', 'invoice_number', 'id', $invoice_id );
		}
		self::note( 'invoice_' . $what, $order_id, 'invoice', [ 'level' => 'issued' === $what ? 'info' : 'notice', 'args' => [ 'number' => $number ] ] );
	}

	/** @param array<string,mixed> $more */
	private static function note( string $event, int $order_id, string $topic, array $more = [] ): void {
		if ( ! self::wanted( $order_id ) ) {
			return;
		}
		if ( YSShopScope::storefront() ) {
			// 改收件資料、取消是顧客自己按的；付款結果、退款、發票、物流都是對方通知或自動做的。
			$by_shopper    = 'order_updated' === $event || 'cancelled' === ( $more['changes']['status'][1] ?? '' );
			$more['actor'] = $by_shopper ? YSShopScope::shopper_actor() : 'system';
		}
		YSCart::hold( $topic . '|' . $order_id, YSCart::event( $event, 'order', $order_id, $more ) );
	}
}
