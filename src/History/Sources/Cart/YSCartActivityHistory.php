<?php
/**
 * 較新的 YS CART 的通用通知（v1.13.0）：每一種寫入都發同一個 ys_ec_activity，帶名稱與前後值。
 *
 * 有它就用它：同一個請求裡同一個對象的舊 hook、以及「送出了哪一頁」都不再另外寫（YSCart::release()）。
 * 不看版本、也不看有沒有人掛，真的收到了才算。
 *
 * 寬鬆地接：少了欄位、多了不認得的對象或動作，都照樣記得下來。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\YSHistoryMask;

defined( 'ABSPATH' ) || exit;

final class YSCartActivityHistory {

	/** 每一種對象都可能有的動作；其他的動作記成「修改」，動作代碼另外留著。 */
	private const ACTIONS = [ 'created', 'updated', 'trashed', 'restored', 'deleted' ];

	/** 要提醒店家看一眼的動作。 */
	private const NOTICE = '/(?:trashed|deleted|refunded|exported|imported|voided|canceled|failed)$/';

	/** 訂單動作的代碼 => [ 事件, 哪一類 ]。由上往下比對，沒對到的算修改訂單。 */
	private const ORDER_ACTIONS = [
		'/^refund(?:ed)?$/'                    => [ 'order_refunded', 'refund' ],
		'/refund/'                             => [ 'refund_resolved', 'refund' ],
		'/invoice/'                            => [ 'invoice_updated', 'invoice' ],
		'/^cancel_shipment$|shipment_cancel/'  => [ 'shipment_canceled', 'shipping' ],
		'/^(?:re)?create_shipment$|^auto_shipment$/' => [ 'shipment_created', 'shipping' ],
		'/ship|label|logistic/'                => [ 'shipment_updated', 'shipping' ],
		'/print/'                              => [ 'order_printed', 'order.print' ],
		'/address|destination|store|customer/' => [ 'order_updated', 'order.address' ],
		'/paid|payment|repay|remit|timeout|cancel/' => [ 'order_updated', 'order.status' ],
	];

	public static function register(): void {
		YSShopHook::on( 'ys_ec_activity', [ self::class, 'received' ] );
	}

	/** @param mixed $given */
	public static function received( $given ): void {
		$given = is_object( $given ) ? get_object_vars( $given ) : $given;
		if ( ! is_array( $given ) ) {
			return;
		}
		$kind   = self::code( $given['object'] ?? $given['object_type'] ?? '' );
		$action = self::code( $given['action'] ?? $given['event'] ?? '' );
		$id     = $given['id'] ?? $given['object_id'] ?? 0;
		$id     = is_scalar( $id ) ? (string) $id : '';
		$source = self::code( $given['source'] ?? '' );
		if ( '' === $kind || '' === $action ) {
			return;
		}
		$shopper = in_array( $source, [ 'storefront', 'webhook' ], true ) || YSShopScope::storefront();
		if ( $shopper && ! self::is_shopper_worth( $kind, $action, (int) $id ) ) {
			return;
		}

		[ $changes, $names ]     = self::differences( $given['changes'] ?? [], $kind );
		[ $event, $topic, $did ] = self::event( $kind, $action, array_merge( array_keys( $changes ), $names ) );
		$name                    = $given['name'] ?? $given['label'] ?? '';
		$made                    = self::target( $kind, $id, is_scalar( $name ) ? (string) $name : '' ) + [
			'source'  => YSCart::SOURCE,
			'event'   => $event,
			'level'   => 1 === preg_match( self::NOTICE, $event ) || 'gateway_updated' === $event ? 'notice' : 'info',
			'args'    => '' !== $did ? [ 'action' => $did ] : [],
		] + array_filter(
			[
				'changes' => self::by_label( $changes, $given['changes'] ?? [] ),
				'fields'  => self::by_label( array_fill_keys( $names, true ), $given['changes'] ?? [], true ),
			]
		); // 沒有的就不要帶：帶一個空的進去是「比過了，沒有改」，整筆不會記
		$count = (int) ( $given['count'] ?? 0 );
		if ( $count > 1 ) {
			$made['count'] = $count;
		}
		$actor = self::actor( $given['actor'] ?? null, $source, $shopper );
		if ( null !== $actor ) {
			$made['actor'] = $actor;
		}
		// 購物金、發票的編號不一定是顧客或訂單的編號，整類一起對。
		YSCart::hold( $topic . '|' . ( in_array( $kind, [ 'credit', 'invoice' ], true ) ? '*' : (int) $id ), $made, true );
	}

	/** 顧客那一側的：下單、扣庫存、消費回饋不記；付款通知改訂單、顧客自己改資料才記。 */
	private static function is_shopper_worth( string $kind, string $action, int $id ): bool {
		if ( 'created' === $action ) {
			return false;
		}
		return 'order' === $kind ? YSCartOrderHistory::wanted( $id ) : in_array( $kind, [ 'subscription', 'customer', 'invoice' ], true );
	}

	/** @param mixed $given @return null|int|string */
	private static function actor( $given, string $source, bool $shopper ) {
		if ( is_numeric( $given ) && (int) $given > 0 ) {
			return (int) $given;
		}
		if ( in_array( $source, [ 'cron', 'webhook' ], true ) ) {
			return 'system';
		}
		return $shopper ? YSShopScope::shopper_actor() : null;
	}

	/**
	 * 事件代碼、哪一類、不認得的動作代碼。
	 *
	 * @param string[] $fields 改到的欄位。
	 * @return array{0:string,1:string,2:string}
	 */
	private static function event( string $kind, string $action, array $fields ): array {
		if ( in_array( $action, [ 'imported', 'exported' ], true ) ) {
			return [ 'data_' . $action, 'transfer', $kind ];
		}
		$action = 'cancelled' === $action ? 'canceled' : $action;
		switch ( $kind ) {
			case 'order':
				if ( in_array( $action, [ 'status_changed', 'trashed', 'restored', 'deleted' ], true ) || ( 'updated' === $action && in_array( 'status', $fields, true ) ) ) {
					return [ 'updated' === $action ? 'order_status_changed' : 'order_' . $action, 'order.status', '' ];
				}
				if ( 'created' === $action || 'updated' === $action ) {
					return [ 'order_' . $action, 'order', '' ];
				}
				foreach ( self::ORDER_ACTIONS as $pattern => $found ) {
					if ( 1 === preg_match( $pattern, $action ) ) {
						return [ $found[0], $found[1], $action ];
					}
				}
				return [ 'order_updated', 'order', $action ];
			case 'subscription':
				$known = in_array( $action, self::ACTIONS, true ) || in_array( $action, [ 'canceled', 'suspended', 'reactivated', 'skipped' ], true );
				return [ 'subscription_' . ( $known ? $action : 'updated' ), 'subscription', $known ? '' : $action ];
			case 'invoice':
				$known = in_array( $action, [ 'issued', 'failed', 'voided' ], true );
				return [ 'invoice_' . ( $known ? $action : 'updated' ), 'invoice', $known || 'updated' === $action ? '' : $action ];
			case 'credit':
				return [ 'credit_adjusted', 'credit', '' ];
			case 'customer':
				$is_tier = [] !== array_intersect( $fields, [ 'tier', 'tier_id', 'member_tier', 'member_tier_id' ] );
				return $is_tier ? [ 'customer_tier_changed', 'customer.tier', '' ] : [ 'customer_' . ( 'deleted' === $action ? $action : 'updated' ), 'customer', '' ];
			case 'payment':
			case 'shipping':
				return [ 'gateway_updated', 'settings', '' ];
			case 'setting':
			case 'settings':
			case 'email_template':
				$money = YSCartRequestHistory::place()[2];
				return [ $money ? 'gateway_updated' : 'settings_updated', 'settings', '' ];
		}
		$kind  = isset( YSCart::KINDS[ $kind ] ) ? $kind : 'other';
		$known = in_array( $action, self::ACTIONS, true );
		return [ $kind . '_' . ( $known ? $action : 'updated' ), $kind, $known ? '' : $action ];
	}

	/**
	 * 對象。設定類的對象是「哪一頁」：存一次設定會通知很多項，同一頁的合成一筆。
	 *
	 * @return array<string,mixed>
	 */
	private static function target( string $kind, string $id, string $name ): array {
		if ( in_array( $kind, [ 'payment', 'shipping', 'setting', 'settings', 'email_template' ], true ) ) {
			[ $place, $label ] = YSCartRequestHistory::place();
			return [
				'object_type'  => YSCart::PREFIX . 'page',
				'object_id'    => $place,
				'object_label' => 'email_template' === $kind && '' !== $name ? YSShopText::titled( $name, '', 0 ) : $label,
				'people'       => 'none',
			];
		}
		$number = (int) $id;
		if ( 'customer' === $kind || 'credit' === $kind ) {
			$name = ''; // 顧客的名稱是個人資料
			$kind = 'customer';
		}
		if ( ! isset( YSCart::KINDS[ $kind ] ) ) {
			return [
				'object_type'  => YSCart::PREFIX . $kind,
				'object_id'    => $id,
				'object_label' => 'invoice' === $kind ? '發票 ' . ( '' !== $name ? $name : '#' . $id ) : YSShopText::titled( $name, $kind, $number ),
				'people'       => 'customer', // 不知道是什麼，照最嚴的處理
			];
		}
		if ( 'subscription' !== $kind ) {
			YSCart::remember( $kind, $number, $name );
		}
		$made = YSCart::event( '', $kind, $number );
		return array_intersect_key( $made, array_flip( [ 'object_type', 'object_id', 'object_label', 'people' ] ) );
	}

	/**
	 * 跟人有關的對象，這一欄能不能存內容。顧客資料只有等級、狀態可以；訂單的備註、原因是自由填寫的，常常寫到人。
	 */
	private static function is_private( string $kind, string $name ): bool {
		if ( 'customer' === $kind ) {
			return 1 !== preg_match( '/^(?:status|(?:member_)?tier(?:_id)?|狀態|.*等級)$/u', $name ) && '' !== $name;
		}
		return YSHistoryMask::is_personal_name( $name ) || 1 === preg_match( '/note|memo|remark|message|reason|comment|備註|留言|理由|原因/iu', $name );
	}

	/**
	 * 前後值整理成 [ 欄位 => [ 舊, 新 ] ]，加上只知道名稱的欄位。金鑰與個人資料看欄位代碼與中文名稱，有一個像就只留名稱。
	 *
	 * @param mixed  $given
	 * @param string $kind  對象的種類。
	 * @return array{0:array<string,array{0:mixed,1:mixed}>,1:string[]}
	 */
	private static function differences( $given, string $kind ): array {
		$about   = isset( YSCart::KINDS[ $kind ] ) && ! in_array( $kind, [ 'order', 'subscription', 'customer' ], true ) || in_array( $kind, [ 'setting', 'settings', 'payment', 'shipping', 'email_template' ], true ) ? '' : $kind;
		$changes = [];
		$names   = [];
		foreach ( is_array( $given ) ? $given : [] as $field => $change ) {
			$change = is_object( $change ) ? get_object_vars( $change ) : $change;
			if ( ! is_array( $change ) ) {
				$names[] = is_int( $field ) && is_string( $change ) ? $change : (string) $field; // 只給一串名稱的寫法
				continue;
			}
			$field = (string) $field;
			$from  = $change['from'] ?? $change['old'] ?? $change[0] ?? null;
			$to    = $change['to'] ?? $change['new'] ?? $change[1] ?? null;
			$label = is_scalar( $change['label'] ?? null ) ? (string) $change['label'] : '';
			$hide  = null === $from && null === $to;
			foreach ( [ $field, $label ] as $text ) {
				$hide = $hide || YSHistoryMask::is_secret_name( $text ) || ( '' !== $about && self::is_private( $about, $text ) );
			}
			if ( $hide ) {
				$names[] = $field;
			} else {
				$changes[ $field ] = [ $from, $to ];
			}
		}
		return [ $changes, $names ];
	}

	/**
	 * 換成 YS CART 給的中文名稱：外掛不用另外維護一份欄位表。狀態與等級要換成文字，留著代碼。
	 *
	 * @param array<string,mixed> $items
	 * @param mixed               $given
	 * @return array<int|string,mixed>
	 */
	private static function by_label( array $items, $given, bool $names_only = false ): array {
		$out = [];
		foreach ( $items as $field => $value ) {
			$one   = $given[ $field ] ?? null;
			$one   = is_object( $one ) ? get_object_vars( $one ) : $one;
			$label = is_array( $one ) && is_scalar( $one['label'] ?? null ) ? trim( wp_strip_all_tags( (string) $one['label'] ) ) : '';
			$label = '' !== $label && 'status' !== $field ? $label : (string) $field;
			if ( $names_only ) {
				$out[] = $label;
			} else {
				$out[ $label ] = $value;
			}
		}
		return $out;
	}

	/** 代號：小寫英數與底線。 @param mixed $value */
	private static function code( $value ): string {
		return is_scalar( $value ) ? str_replace( '-', '_', sanitize_key( (string) $value ) ) : '';
	}
}
