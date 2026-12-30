<?php
/**
 * WooCommerce 訂單（v1.13.0）：建立、修改、狀態、退款、備註、回收桶、刪除。
 *
 * 傳統訂單（存在文章表）與新的訂單表（HPOS）都走訂單物件的存檔事件，存檔前比對、存檔成功後才記。
 * 顧客自己下單不記；付款通知改狀態算系統；後台改狀態造成的庫存增減、狀態備註不另外記一筆。
 * 顧客的姓名、電話、地址只記哪一欄變了；備註與退款理由的內容不存，裡面常有顧客的資料。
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

final class YSWooOrderHistory {

	/** 還不算訂單的狀態：後台「新增訂單」剛打開、結帳頁填到一半。 */
	private const DRAFT = [ 'new', 'auto-draft', 'draft', 'checkout-draft' ];

	/** 記前後值的欄位；其餘（稅的細項、內部旗標、購物車雜湊、瀏覽器與 IP）不記。 */
	private const FIELDS = [ 'currency', 'total', 'discount_total', 'shipping_total', 'total_tax', 'transaction_id', 'customer_id', 'date_created', 'parent_id' ];

	/** 文章表裡屬於訂單的類型。退款是訂單底下的另一筆，另外處理。 */
	private const POST_TYPES = [ 'shop_order', 'shop_subscription' ];

	/** 存檔前比好的差異，等存檔成功才用。 @var array<int,array<string,mixed>> */
	private static array $waiting = [];

	/** 這個請求裡才成立的訂單：真＝後台建立的，之後的修改都算在建立那一筆；假＝顧客下單，整個不記。 @var array<int,bool> */
	private static array $born = [];

	/** 這個請求裡改過狀態的訂單：後面跟著的修改併進去。 @var array<int,bool> */
	private static array $changed = [];

	/** 正在退款的訂單編號（0＝沒有）。 */
	private static int $refunding = 0;

	/** 這次退款真的加回庫存了沒。「加回庫存」預設是勾著的，只填金額、沒填數量時不會加。 */
	private static bool $restocked = false;

	/** 正在刪除或移到回收桶的訂單與名稱。 @var array<int,array{type:string,label:string,amount?:string}> */
	private static array $removing = [];

	/** 已經記過的回收桶與刪除，兩種訂單存法會各通知一次。 @var array<string,bool> */
	private static array $done = [];

	/** 品項存檔前的文字。 @var array<int,array{order:int,old:null|string,new:string}> */
	private static array $items = [];

	/** 訂單名稱。 @var array<int,array{draft:bool,label:string,refund:bool}> */
	private static array $known = [];

	public static function register(): void {
		YSShopHook::on( 'woocommerce_before_order_object_save', [ self::class, 'before_save' ], PHP_INT_MAX );
		YSShopHook::on( 'woocommerce_after_order_object_save', [ self::class, 'after_save' ] );
		YSShopHook::on( 'woocommerce_before_order_item_object_save', [ self::class, 'before_item' ], PHP_INT_MAX );
		YSShopHook::on( 'woocommerce_after_order_item_object_save', [ self::class, 'after_item' ] );
		YSShopHook::on( 'woocommerce_before_delete_order_item', [ self::class, 'delete_item' ] );

		YSShopHook::on( 'woocommerce_create_refund', [ self::class, 'refund_begin' ], 10, 2 );
		YSShopHook::on( 'woocommerce_restock_refunded_item', [ self::class, 'restocked' ] );
		YSShopHook::on( 'woocommerce_refund_created', [ self::class, 'refund_created' ], 10, 2 );
		YSShopHook::on( 'wp_ajax_woocommerce_delete_refund', [ self::class, 'refund_removing' ], 0 );
		YSShopHook::on( 'woocommerce_refund_deleted', [ self::class, 'deleted' ] );
		YSShopHook::on( 'woocommerce_rest_delete_shop_order_refund_object', [ self::class, 'rest_refund_deleted' ], 10, 3 );

		YSShopHook::on( 'woocommerce_order_note_added', [ self::class, 'note_added' ], 10, 2 );
		YSShopHook::on( 'woocommerce_rest_insert_order_note', [ self::class, 'rest_note_added' ], 10, 3 );
		YSShopHook::on( 'delete_comment', [ self::class, 'note_deleted' ], 10, 2 );
		YSShopHook::on( 'woocommerce_after_resend_order_email', [ self::class, 'email_resent' ], 10, 2 );

		// 新的訂單表。
		YSShopHook::on( 'woocommerce_before_trash_order', [ self::class, 'removing' ], 0, 2 );
		YSShopHook::on( 'woocommerce_trash_order', [ self::class, 'trashed' ] );
		YSShopHook::on( 'woocommerce_before_delete_order', [ self::class, 'removing' ], 0, 2 );
		YSShopHook::on( 'woocommerce_delete_order', [ self::class, 'deleted' ] );
		// 傳統訂單（文章表）。列表頁直接用文章的回收桶，不經過訂單物件。
		YSShopHook::on( 'wp_trash_post', [ self::class, 'post_removing' ], 0 );
		YSShopHook::on( 'trashed_post', [ self::class, 'post_trashed' ] );
		YSShopHook::on( 'untrashed_post', [ self::class, 'post_restored' ] );
		YSShopHook::on( 'before_delete_post', [ self::class, 'post_removing' ], 0 );
		YSShopHook::on( 'deleted_post', [ self::class, 'post_deleted' ] );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$waiting   = [];
		self::$born      = [];
		self::$changed   = [];
		self::$refunding = 0;
		self::$restocked = false;
		self::$removing  = [];
		self::$done      = [];
		self::$items     = [];
		self::$known     = [];
	}

	// ------------------------------------------------------------------
	// 存檔
	// ------------------------------------------------------------------

	/** @param mixed $order */
	public static function before_save( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$key = spl_object_id( $order );
		if ( isset( self::$waiting[ $key ] ) && YSWoo::saved( $order, self::$waiting[ $key ]['raw'] ) ) {
			self::after_save( $order );
		}
		unset( self::$waiting[ $key ] );
		$id      = (int) $order->get_id();
		$changes = (array) $order->get_changes();
		if ( [] === $changes && $id > 0 ) {
			return;
		}
		$old  = YSWoo::data( $order );
		$from = $id > 0 ? self::status( $old['status'] ?? '' ) : '';
		$to   = self::status( $changes['status'] ?? ( $old['status'] ?? '' ) );
		if ( in_array( $to, self::DRAFT, true ) ) {
			return;
		}
		[ $pairs, $fields ] = self::diff( $old, $changes );

		self::$waiting[ $key ] = [
			'raw'     => $changes,
			'from'    => $from,
			'to'      => '' === $to ? 'pending' : $to,
			'created' => $id < 1 || '' === $from || in_array( $from, self::DRAFT, true ),
			'changes' => $pairs,
			'fields'  => $fields,
		];
	}

	/** @param mixed $order */
	public static function after_save( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$key  = spl_object_id( $order );
		$save = self::$waiting[ $key ] ?? null;
		unset( self::$waiting[ $key ] );
		$id = (int) $order->get_id();
		if ( null === $save || $id < 1 ) {
			return;
		}
		if ( $save['created'] ) {
			self::created( $order, $save );
			return;
		}
		if ( isset( self::$born[ $id ] ) ) {
			// 顧客下單的同一個請求裡，扣款成功、改狀態都是下單的一部分；後台建立的就併進建立那一筆。
			if ( self::$born[ $id ] && ( [] !== $save['changes'] || $save['from'] !== $save['to'] ) ) {
				self::record( $order, 'order_created', [ 'status' => [ null, $save['to'] ] ] + $save['changes'] );
			}
			return;
		}
		if ( $save['from'] !== $save['to'] ) {
			self::status_changed( $order, $save );
			return;
		}
		if ( YSShopScope::person() && ( [] !== $save['changes'] || [] !== $save['fields'] ) ) {
			self::record( $order, isset( self::$changed[ $id ] ) ? 'order_status_changed' : 'order_updated', $save['changes'], $save['fields'] );
		}
	}

	/** @param array<string,mixed> $save */
	private static function created( \WC_Order $order, array $save ): void {
		$id                 = (int) $order->get_id();
		self::$born[ $id ]  = YSShopScope::person();
		self::$known[ $id ] = [ 'draft' => false, 'label' => self::label( $order ), 'refund' => false ];
		if ( ! self::$born[ $id ] ) {
			return;
		}
		// 後台建立時品項與總額在「自動草稿」階段就先存好了，看這次改了什麼會漏掉，所以直接讀訂單。
		$changes = [
			'status' => [ null, $save['to'] ],
			'total'  => [ null, YSWoo::amount( $order->get_total( 'edit' ) ) ],
		];
		$payment = (string) ( $order->get_payment_method_title( 'edit' ) ?: $order->get_payment_method( 'edit' ) );
		if ( '' !== $payment ) {
			$changes['payment_method'] = [ null, $payment ];
		}
		$items = [];
		foreach ( (array) $order->get_items( [ 'line_item', 'fee', 'shipping' ] ) as $item ) {
			$items[] = self::item_text( $item, YSWoo::data( $item ) );
		}
		if ( [] !== $items ) {
			$changes['items'] = [ null, YSShopText::listing( $items ) ];
		}
		self::record( $order, 'order_created', $changes, [], [ 'currency' => (string) $order->get_currency() ] );
	}

	/** @param array<string,mixed> $save */
	private static function status_changed( \WC_Order $order, array $save ): void {
		$id = (int) $order->get_id();
		if ( 'trash' === $save['to'] ) {
			return; // 移到回收桶有自己的事件。
		}
		if ( 'trash' === $save['from'] ) {
			self::once( $id, 'order_restored', self::label( $order ) );
			return;
		}
		$changes = [ 'status' => [ $save['from'], $save['to'] ] ];
		if ( $id === self::$refunding ) {
			// 退到剩 0 元時 WooCommerce 會自己改成「已退款」，併進退款那一筆。
			self::record( $order, 'order_refunded', $changes, [], [], 'notice', self::refund_actor() );
			return;
		}
		$person = YSShopScope::person();
		if ( $person ) {
			$changes             += $save['changes'];
			self::$changed[ $id ] = true;
		}
		$event = [ 'actor' => self::actor( $save['from'], $save['to'] ) ];
		self::record( $order, 'order_status_changed', $changes, $person ? $save['fields'] : [], [], 'info', $event );
	}

	/**
	 * 狀態是誰改的。null＝照實際登入的人。
	 * 前台沒有登入的（付款通知、取消連結）算系統；顧客付款完成、付款失敗是金流的結果，也不掛在顧客名下；
	 * 顧客自己按「取消訂單」照記本人。
	 *
	 * @return null|string
	 */
	private static function actor( string $from, string $to ) {
		if ( ! YSShopScope::storefront() ) {
			return null;
		}
		return 'cancelled' === $to ? YSShopScope::shopper_actor() : 'system';
	}

	/**
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $changes
	 * @return array{0:array<string,array{0:mixed,1:mixed}>,1:string[]} 有前後值的、只記名稱的。
	 */
	private static function diff( array $old, array $changes ): array {
		$pairs  = [];
		$fields = [];
		foreach ( $changes as $prop => $new ) {
			$prop = (string) $prop;
			if ( 'billing' === $prop || 'shipping' === $prop ) {
				foreach ( (array) $new as $part => $value ) {
					if ( ! YSHistoryDiff::same( $old[ $prop ][ $part ] ?? '', $value ) ) {
						$fields[] = $prop . '.' . $part;
					}
				}
				continue;
			}
			if ( 'customer_note' === $prop ) {
				if ( ! YSHistoryDiff::same( $old[ $prop ] ?? '', $new ) ) {
					$fields[] = $prop;
				}
				continue;
			}
			if ( ! in_array( $prop, self::FIELDS, true ) ) {
				continue;
			}
			$before = $old[ $prop ] ?? null;
			if ( 'date_created' === $prop ) {
				$before = YSShopText::moment( $before );
				$new    = YSShopText::moment( $new );
			}
			if ( ! YSHistoryDiff::same( $before, $new ) ) {
				$pairs[ $prop ] = [ $before, $new ];
			}
		}
		if ( isset( $changes['payment_method'] ) || isset( $changes['payment_method_title'] ) ) {
			$after  = array_merge( $old, $changes );
			$before = (string) ( ( $old['payment_method_title'] ?? '' ) ?: ( $old['payment_method'] ?? '' ) );
			$now    = (string) ( ( $after['payment_method_title'] ?? '' ) ?: ( $after['payment_method'] ?? '' ) );
			if ( $before !== $now ) {
				$pairs['payment_method'] = [ $before, $now ];
			}
		}
		return [ $pairs, $fields ];
	}

	// ------------------------------------------------------------------
	// 品項
	// ------------------------------------------------------------------

	/** @param mixed $item */
	public static function before_item( $item ): void {
		if ( ! $item instanceof \WC_Order_Item ) {
			return;
		}
		unset( self::$items[ spl_object_id( $item ) ] );
		$order_id = (int) $item->get_order_id();
		$changes  = (array) $item->get_changes();
		$id       = (int) $item->get_id();
		if ( [] === $changes && $id > 0 || ! self::wants_items( $item, $order_id ) ) {
			return;
		}
		$data = YSWoo::data( $item );
		$old  = $id > 0 ? self::item_text( $item, $data ) : null;
		$new  = self::item_text( $item, array_merge( $data, $changes ) );
		if ( $old !== $new ) {
			self::$items[ spl_object_id( $item ) ] = [
				'order' => $order_id,
				'old'   => $old,
				'new'   => $new,
			];
		}
	}

	/** @param mixed $item */
	public static function after_item( $item ): void {
		$key  = is_object( $item ) ? spl_object_id( $item ) : 0;
		$save = self::$items[ $key ] ?? null;
		unset( self::$items[ $key ] );
		if ( null !== $save && $item instanceof \WC_Order_Item ) {
			self::item_changed( $save['order'], (int) $item->get_id(), $save['old'], $save['new'] );
		}
	}

	/** @param mixed $item_id */
	public static function delete_item( $item_id ): void {
		if ( ! YSShopScope::person() || ! class_exists( '\WC_Order_Factory' ) ) {
			return;
		}
		$item = \WC_Order_Factory::get_order_item( (int) $item_id );
		if ( $item instanceof \WC_Order_Item && self::wants_items( $item, (int) $item->get_order_id() ) ) {
			self::item_changed( (int) $item->get_order_id(), (int) $item_id, self::item_text( $item, YSWoo::data( $item ) ), null );
		}
	}

	/** 這張訂單的品項要不要記：已經成立的訂單、後台的人改的、不是退款、不是稅。 */
	private static function wants_items( \WC_Order_Item $item, int $order_id ): bool {
		if ( $order_id < 1 || $item instanceof \WC_Order_Item_Tax || self::$refunding > 0 || isset( self::$born[ $order_id ] ) || isset( self::$removing[ $order_id ] ) ) {
			return false;
		}
		foreach ( self::$waiting as $save ) {
			if ( $save['created'] ) {
				return false; // 訂單正在建立，品項寫在建立那一筆。
			}
		}
		if ( ! YSShopScope::person() ) {
			return false;
		}
		$order = self::known( $order_id );
		return ! $order['draft'] && ! $order['refund'];
	}

	/** @param null|string $old @param null|string $new */
	private static function item_changed( int $order_id, int $item_id, $old, $new ): void {
		self::record_id(
			$order_id,
			self::known( $order_id )['label'],
			isset( self::$changed[ $order_id ] ) ? 'order_status_changed' : 'order_updated',
			[ 'item.' . $item_id => [ $old, $new ] ]
		);
	}

	/** @param array<string,mixed> $data */
	private static function item_text( \WC_Order_Item $item, array $data ): string {
		$name  = trim( html_entity_decode( wp_strip_all_tags( (string) ( $data['name'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) );
		$total = YSWoo::amount( $data['total'] ?? '' );
		if ( $item instanceof \WC_Order_Item_Product ) {
			return ( '' !== $name ? $name : '商品' ) . ' × ' . (int) ( $data['quantity'] ?? 1 ) . '，共 ' . $total;
		}
		if ( $item instanceof \WC_Order_Item_Shipping ) {
			return '運費 ' . $total . ( '' !== (string) ( $data['method_title'] ?? $name ) ? '（' . (string) ( $data['method_title'] ?? $name ) . '）' : '' );
		}
		if ( $item instanceof \WC_Order_Item_Coupon ) {
			return '優惠券 ' . (string) ( $data['code'] ?? $name ) . '，折 ' . YSWoo::amount( $data['discount'] ?? '' );
		}
		return ( '' !== $name ? $name : '費用' ) . ' ' . $total;
	}

	/** @return array{draft:bool,label:string,refund:bool} */
	private static function known( int $order_id ): array {
		if ( ! isset( self::$known[ $order_id ] ) ) {
			$order                    = wc_get_order( $order_id );
			self::$known[ $order_id ] = [
				'draft'  => ! $order instanceof \WC_Abstract_Order || in_array( self::status( $order->get_status( 'edit' ) ), self::DRAFT, true ),
				'label'  => $order instanceof \WC_Order ? self::label( $order ) : '訂單 #' . $order_id,
				'refund' => $order instanceof \WC_Order_Refund,
			];
		}
		return self::$known[ $order_id ];
	}

	// ------------------------------------------------------------------
	// 退款
	// ------------------------------------------------------------------

	/** @param mixed $refund @param mixed $args */
	public static function refund_begin( $refund, $args = [] ): void {
		self::$refunding = (int) ( is_array( $args ) ? ( $args['order_id'] ?? 0 ) : 0 );
		self::$restocked = false;
	}

	public static function restocked(): void {
		self::$restocked = true;
	}

	/** @param mixed $refund_id @param mixed $args */
	public static function refund_created( $refund_id, $args = [] ): void {
		$restocked       = self::$restocked;
		self::$refunding = 0;
		self::$restocked = false;
		$args            = is_array( $args ) ? $args : [];
		$order_id        = (int) ( $args['order_id'] ?? 0 );
		if ( $order_id < 1 ) {
			return;
		}
		$details = [
			'refund_id' => (int) $refund_id,
			'gateway'   => ! empty( $args['refund_payment'] ),
			'restock'   => $restocked,
		];
		// 手動把狀態改成「已退款」時 WooCommerce 會自己補一筆退款，跟那次改狀態是同一件事。
		$event = doing_action( 'woocommerce_order_status_refunded' ) ? 'order_status_changed' : 'order_refunded';
		self::record_id( $order_id, self::known( $order_id )['label'], $event, [ 'refund_amount' => [ null, YSWoo::amount( $args['amount'] ?? 0 ) ] ], [], $details, 'notice', self::refund_actor() );
	}

	/** 新的訂單表刪退款時沒有「刪除前」的事件，金額要先讀起來。 */
	public static function refund_removing(): void {
		$ids = $_POST['refund_id'] ?? []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 只取編號，真的刪除由 WooCommerce 驗過
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		foreach ( array_slice( (array) $ids, 0, 20 ) as $id ) {
			$refund = is_scalar( $id ) ? wc_get_order( absint( $id ) ) : false;
			if ( $refund instanceof \WC_Order_Refund ) {
				self::removing( $refund->get_id(), $refund );
			}
		}
	}

	/** @param mixed $refund @param mixed $response @param mixed $request */
	public static function rest_refund_deleted( $refund, $response = null, $request = null ): void {
		if ( $refund instanceof \WC_Order_Refund && $request instanceof \WP_REST_Request ) {
			$id = (int) $request['id'];
			self::$removing[ $id ] = self::$removing[ $id ] ?? [
				'type'   => 'refund',
				'parent' => (int) $request['order_id'],
				'label'  => '',
				'amount' => YSWoo::amount( $refund->get_amount() ),
			];
			self::finish( $id, 'order_deleted' );
		}
	}

	/** 金流通知來的退款不是哪個人按的。 @return array<string,mixed> */
	private static function refund_actor(): array {
		return YSShopScope::storefront() ? [ 'actor' => 'system' ] : [];
	}

	// ------------------------------------------------------------------
	// 備註與信件
	// ------------------------------------------------------------------

	/** @param mixed $note_id @param mixed $order */
	public static function note_added( $note_id, $order = null ): void {
		if ( ! $order instanceof \WC_Order || ! YSShopScope::person() || isset( self::$born[ (int) $order->get_id() ] ) ) {
			return;
		}
		$note = get_comment( (int) $note_id );
		// 系統自己寫的備註（改狀態、扣庫存、寄信）不記；人寫的才會用他的 Email 當作者。
		if ( ! $note instanceof \WP_Comment || '' !== (string) get_comment_meta( (int) $note_id, 'note_group', true ) ) {
			return;
		}
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User || $user->ID < 1 || 0 !== strcasecmp( (string) $note->comment_author_email, (string) $user->user_email ) ) {
			return;
		}
		self::note( $order, (int) $note_id );
	}

	/** 其他程式用 API 加的備註，作者一律是 WooCommerce，要從這裡記。 @param mixed $note @param mixed $request @param mixed $creating */
	public static function rest_note_added( $note, $request = null, $creating = true ): void {
		if ( ! $creating || ! $note instanceof \WP_Comment ) {
			return;
		}
		$order = wc_get_order( (int) $note->comment_post_ID );
		if ( $order instanceof \WC_Order ) {
			self::note( $order, (int) $note->comment_ID );
		}
	}

	private static function note( \WC_Order $order, int $note_id ): void {
		if ( isset( self::$done[ 'note|' . $note_id ] ) ) {
			return;
		}
		self::$done[ 'note|' . $note_id ] = true;
		$customer = '' !== (string) get_comment_meta( $note_id, 'is_customer_note', true );
		self::record( $order, 'order_note_added', null, [], [ 'customer' => $customer ], 'info', [ 'merge' => false ] ); // 有的會寄信給顧客，一則一筆。
	}

	/** @param mixed $note_id @param mixed $note */
	public static function note_deleted( $note_id, $note = null ): void {
		$note = $note instanceof \WP_Comment ? $note : get_comment( (int) $note_id );
		if ( ! $note instanceof \WP_Comment || 'order_note' !== $note->comment_type || ! YSShopScope::person() ) {
			return;
		}
		$order_id = (int) $note->comment_post_ID;
		if ( ! isset( self::$removing[ $order_id ] ) ) {
			self::record_id( $order_id, self::known( $order_id )['label'], 'order_note_deleted' );
		}
	}

	/** @param mixed $order @param mixed $type */
	public static function email_resent( $order, $type = '' ): void {
		if ( $order instanceof \WC_Order && YSShopScope::person() ) {
			self::record( $order, 'order_email_resent', null, [], [ 'letter' => is_string( $type ) ? $type : '' ] );
		}
	}

	// ------------------------------------------------------------------
	// 回收桶與刪除
	// ------------------------------------------------------------------

	/** @param mixed $id @param mixed $order */
	public static function removing( $id, $order = null ): void {
		$id    = (int) $id;
		$order = $order instanceof \WC_Abstract_Order ? $order : wc_get_order( $id );
		if ( ! $order instanceof \WC_Abstract_Order || isset( self::$removing[ $id ] ) ) {
			return;
		}
		if ( $order instanceof \WC_Order_Refund ) {
			$parent                = (int) $order->get_parent_id();
			self::$removing[ $id ] = [
				'type'   => isset( self::$removing[ $parent ] ) || self::$refunding > 0 ? 'skip' : 'refund',
				'parent' => $parent,
				'label'  => '',
				'amount' => YSWoo::amount( $order->get_amount() ),
			];
			return;
		}
		$draft                 = in_array( self::status( $order->get_status( 'edit' ) ), self::DRAFT, true );
		self::$removing[ $id ] = [
			'type'  => $draft || ! $order instanceof \WC_Order ? 'skip' : 'order',
			'label' => $order instanceof \WC_Order ? self::label( $order ) : '',
		];
	}

	/** @param mixed $id */
	public static function trashed( $id ): void {
		self::finish( (int) $id, 'order_trashed' );
	}

	/** @param mixed $id */
	public static function deleted( $id ): void {
		self::finish( (int) $id, 'order_deleted' );
	}

	/** @param mixed $id */
	public static function post_removing( $id ): void {
		if ( in_array( get_post_type( (int) $id ), array_merge( self::POST_TYPES, [ 'shop_order_refund' ] ), true ) ) {
			self::removing( $id );
		}
	}

	/** @param mixed $id */
	public static function post_trashed( $id ): void {
		self::finish( (int) $id, 'order_trashed' );
	}

	/** @param mixed $id */
	public static function post_deleted( $id ): void {
		self::finish( (int) $id, 'order_deleted' );
	}

	/** @param mixed $id */
	public static function post_restored( $id ): void {
		if ( in_array( get_post_type( (int) $id ), self::POST_TYPES, true ) ) {
			self::once( (int) $id, 'order_restored', self::known( (int) $id )['label'] );
		}
	}

	private static function finish( int $id, string $event ): void {
		$what = self::$removing[ $id ] ?? null;
		if ( null === $what ) {
			return;
		}
		if ( 'refund' === $what['type'] && 'order_deleted' === $event && ! isset( self::$done[ 'refund|' . $id ] ) ) {
			self::$done[ 'refund|' . $id ] = true;
			self::record_id( (int) $what['parent'], self::known( (int) $what['parent'] )['label'], 'refund_deleted', [ 'refund_amount' => [ $what['amount'], null ] ], [], [ 'refund_id' => $id ], 'notice' );
		}
		if ( 'order' === $what['type'] ) {
			self::once( $id, $event, $what['label'], 'order_deleted' === $event ? 'notice' : 'info' );
		}
		// 記號留到請求結束：新的訂單表同步到文章表時，同一張會再刪一次。
	}

	/** 同一張訂單的同一個動作，一個請求只記一次。 */
	private static function once( int $id, string $event, string $label, string $level = 'info' ): void {
		if ( isset( self::$done[ $event . '|' . $id ] ) ) {
			return;
		}
		self::$done[ $event . '|' . $id ] = true;
		self::record_id( $id, $label, $event, null, [], [], $level, YSShopScope::storefront() ? [ 'actor' => YSShopScope::shopper_actor() ] : [] );
	}

	// ------------------------------------------------------------------
	// 記錄與文字
	// ------------------------------------------------------------------

	/**
	 * @param null|array<string,array{0:mixed,1:mixed}> $changes
	 * @param string[]                                  $fields
	 * @param array<string,mixed>                       $args
	 * @param array<string,mixed>                       $more
	 */
	private static function record( \WC_Order $order, string $event, ?array $changes = null, array $fields = [], array $args = [], string $level = 'info', array $more = [] ): void {
		self::record_id( (int) $order->get_id(), self::label( $order ), $event, $changes, $fields, $args, $level, $more );
	}

	/**
	 * @param null|array<string,array{0:mixed,1:mixed}> $changes null＝這種事件沒有前後值。
	 * @param string[]                                  $fields
	 * @param array<string,mixed>                       $args
	 * @param array<string,mixed>                       $more
	 */
	private static function record_id( int $id, string $label, string $event, ?array $changes = null, array $fields = [], array $args = [], string $level = 'info', array $more = [] ): void {
		$row = [
			'source'       => YSWoo::SOURCE,
			'event'        => $event,
			'level'        => $level,
			'object_type'  => 'order',
			'object_id'    => $id,
			'object_label' => $label,
			'args'         => $args,
			'people'       => 'customer',
		];
		if ( null !== $changes || [] !== $fields ) {
			$row['changes'] = (array) $changes;
			$row['fields']  = $fields;
		}
		YSHistory::record( $more + $row );
	}

	private static function label( \WC_Order $order ): string {
		$kind = 'shop_subscription' === $order->get_type() ? '訂閱' : '訂單';
		return $kind . ' #' . ltrim( (string) $order->get_order_number(), '#' );
	}

	/** @param mixed $status */
	private static function status( $status ): string {
		$status = is_string( $status ) ? $status : '';
		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		$label  = (string) ( $row['object_label'] ?? '' ); // 「訂單 #123」
		$edited = YSShopText::edited( $row, [ self::class, 'field_name' ], [ self::class, 'field_value' ] );
		switch ( $row['event'] ) {
			case 'order_created':
				$total          = $edited['changes']['total'][1] ?? '';
				$edited['text'] = '新增' . $label . ( '' !== $total ? '，總金額 ' . trim( $total . ' ' . YSShopText::arg( $row, 'currency' ) ) : '' );
				return $edited;
			case 'order_updated':
				$item = 1 === count( $edited['fields'] ) ? (string) array_key_first( $edited['changes'] ) : '';
				if ( str_starts_with( $item, 'item.' ) ) {
					[ $old, $new ]  = $edited['changes'][ $item ];
					$edited['text'] = '' === $old ? '加了品項 ' . $new : ( '' === $new ? '拿掉品項 ' . $old : '把品項 ' . $old . ' 改成 ' . $new );
				}
				return $edited;
			case 'order_status_changed':
				$pair           = $edited['changes']['status'] ?? [ '', '' ];
				$refund         = $edited['changes']['refund_amount'][1] ?? '';
				$rest           = array_unique( array_diff_key( $edited['fields'], [ 'status' => 1, 'refund_amount' => 1 ] ) );
				$edited['text'] = '把狀態從 ' . $pair[0] . ' 改成 ' . $pair[1]
					. ( '' !== $refund ? '，退款 ' . $refund : '' )
					. ( [] !== $rest ? '，同時改了 ' . YSShopText::listing( $rest, 4 ) : '' );
				return $edited;
			case 'order_refunded':
				$edited['text'] = '退款 ' . ( $edited['changes']['refund_amount'][1] ?? '' )
					. ( YSShopText::arg( $row, 'gateway', false ) ? '，經由金流退回' : '，只做紀錄（沒有經由金流退）' )
					. ( YSShopText::arg( $row, 'restock', false ) ? '，商品加回庫存' : '' )
					. ( isset( $edited['changes']['status'] ) ? '，狀態改成 ' . $edited['changes']['status'][1] : '' );
				return $edited;
			case 'refund_deleted':
				$edited['text'] = '刪除一筆退款紀錄（' . ( $edited['changes']['refund_amount'][0] ?? '' ) . '）';
				return $edited;
			case 'order_note_added':
				return [ 'text' => YSShopText::arg( $row, 'customer', false ) ? '加了一則寄給顧客的備註' : '加了一則備註' ];
			case 'order_note_deleted':
				return [ 'text' => '刪除一則備註' ];
			case 'order_email_resent':
				return [ 'text' => 'new_order' === YSShopText::arg( $row, 'letter' ) ? '重寄' . $label . ' 的新訂單通知給商店' : '把' . $label . ' 的內容寄給顧客' ];
			case 'order_trashed':
				return [ 'text' => '把' . $label . ' 移到回收桶' ];
			case 'order_restored':
				return [ 'text' => '從回收桶還原' . $label ];
			case 'order_deleted':
				return [ 'text' => '永久刪除' . $label ];
		}
		return null;
	}

	public static function field_name( string $field ): string {
		$names = [
			'status'         => '狀態',
			'currency'       => '幣別',
			'total'          => '總金額',
			'discount_total' => '折扣',
			'shipping_total' => '運費',
			'total_tax'      => '稅額',
			'transaction_id' => '交易編號',
			'customer_id'    => '顧客',
			'date_created'   => '訂單日期',
			'parent_id'      => '上層訂單',
			'payment_method' => '付款方式',
			'customer_note'  => '顧客留言',
			'items'          => '品項',
			'refund_amount'  => '退款金額',
		];
		if ( isset( $names[ $field ] ) ) {
			return $names[ $field ];
		}
		if ( str_starts_with( $field, 'item.' ) ) {
			return '品項';
		}
		return YSWoo::address_field( $field );
	}

	/** @param mixed $value */
	public static function field_value( string $field, $value ): string {
		if ( 'status' === $field ) {
			return YSWoo::order_status( YSShopText::plain( $value ) );
		}
		if ( 'customer_id' === $field ) {
			return (int) $value > 0 ? '顧客 #' . (int) $value : '訪客';
		}
		return YSShopText::plain( $value );
	}
}
