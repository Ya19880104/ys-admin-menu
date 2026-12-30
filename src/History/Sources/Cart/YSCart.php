<?php
/**
 * YS CART 來源共用的部分（v1.13.0）：有哪些對象、怎麼稱呼，以及「先放著、請求結束才交出去」。
 *
 * 同一件事可能有三個地方知道：YS CART 原本的 hook、較新的 YS CART 另外發的通用通知、後台送出的請求。
 * 三個都先放在這裡，請求結束時只留最清楚的那一個：
 * 1. 通用通知（main）：有名稱與前後內容。
 * 2. 原本的 hook：同一個對象、同一類的事有通用通知時就不寫，只把它知道的前後值補過去。
 * 3. 送出的請求：前面兩種都沒有時才寫（YSCartRequestHistory）。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;

defined( 'ABSPATH' ) || exit;

final class YSCart {

	public const SOURCE = 'ys-cart';

	/** 對象種類存進資料表時加上的開頭：WooCommerce 也有訂單與商品，編號會一樣，不可以混在一起。 */
	public const PREFIX = 'cart_';

	/** 種類 => [ 稱呼, 資料表, 名稱在哪一欄（空的＝只用編號，例如顧客，名稱是個人資料）, 編輯頁 ]。 */
	public const KINDS = [
		'order'           => [ '訂單', 'orders', 'order_number', 'ys-ec-orders&action=view' ],
		'subscription'    => [ '訂閱', 'subscriptions', '', 'ys-ec-subscriptions&action=view' ],
		'customer'        => [ '顧客', 'customers', '', 'ys-ec-members&action=detail' ],
		'product'         => [ '商品', 'products', 'title', 'ys-ec-products&action=edit' ],
		'category'        => [ '商品分類', 'categories', 'name', 'ys-ec-categories&action=edit' ],
		'brand'           => [ '品牌', 'brands', 'name', 'ys-ec-brands&action=edit' ],
		'file'            => [ '數位檔案', 'digital_files', 'file_name', 'ys-ec-digital-files&view=edit' ],
		'coupon'          => [ '優惠券', 'coupons', 'code', 'ys-ec-coupons&action=edit' ],
		'discount'        => [ '折扣活動', 'discounts', 'title', 'ys-ec-discounts&action=edit' ],
		'addon'           => [ '加價購活動', 'addon_campaigns', 'title', 'ys-ec-addon-campaigns&action=edit' ],
		'combo'           => [ '組合購', 'combos', 'title', 'ys-ec-combos&action=edit' ],
		'tier'            => [ '會員等級', 'member_tiers', 'name', 'ys-ec-member-tiers&action=edit' ],
		'credit_rule'     => [ '購物金規則', 'credit_rules', 'rule_name', 'ys-ec-credit-campaigns&action=edit&source=rule' ],
		'credit_campaign' => [ '購物金活動', 'credit_campaigns', 'campaign_name', 'ys-ec-credit-campaigns&action=edit' ],
		'webhook'         => [ 'Webhook', 'webhooks', 'name', 'ys-ec-webhooks&view=edit' ],
	];

	/** 對象是顧客的種類；其他的都跟人無關。 */
	private const PEOPLE = [ 'order', 'subscription', 'customer' ];

	/** 放著的事件超過這麼多就先交出去一批，留最後幾件：同一件事的另一個通知可能還沒到。 */
	private const HOLD_MAX  = 500;
	private const HOLD_KEEP = 20;

	/** @var array<int,array{topic:string,main:bool,event:array<string,mixed>}> */
	private static array $held = [];

	/** 這個請求已經說清楚的事件代碼；提早交出去的也算。 @var array<string,true> */
	private static array $told = [];

	/** 這個請求查過的名稱。 @var array<string,string> */
	private static array $names = [];

	/** 測試用。 */
	public static function reset(): void {
		self::$held  = [];
		self::$names = [];
		self::$told  = [];
	}

	/**
	 * 一個對象的事件，欄位先填好。
	 *
	 * @param array<string,mixed> $more YSHistory::record() 的其他欄位。
	 * @return array<string,mixed>
	 */
	public static function event( string $name, string $kind, int $id, array $more = [] ): array {
		return $more + [
			'source'       => self::SOURCE,
			'event'        => $name,
			'object_type'  => self::PREFIX . $kind,
			'object_id'    => $id > 0 ? (string) $id : '',
			// 結帳時的事件多半最後不記：名稱等到真的要寫的時候才查，不讓結帳多查資料庫。
			'object_label' => $id > 0 && ! YSShopScope::storefront() ? self::label( $kind, $id ) : '',
			'people'       => in_array( $kind, self::PEOPLE, true ) ? 'customer' : 'none',
		];
	}

	/**
	 * 先放著。誰做的、從哪裡，現在就要記下來：請求結束時背景工作已經收尾，會算到登入的人頭上。
	 *
	 * @param string              $topic 哪一類的事（加上編號）：同一類的通用通知來了，這一筆就不寫。
	 * @param array<string,mixed> $event
	 * @param bool                $main  是不是較新的 YS CART 發的通用通知。
	 */
	public static function hold( string $topic, array $event, bool $main = false ): void {
		$actor = YSHistoryContext::actor( $event['actor'] ?? null );
		if ( null !== $actor ) {
			$event['actor'] = $actor;
		}
		$event['origin'] = $event['origin'] ?? YSHistoryContext::origin();
		self::$held[]    = [
			'topic' => $topic,
			'main'  => $main,
			'event' => $event,
		];
		if ( 'system' !== ( $event['actor']['type'] ?? '' ) ) {
			self::$told[ (string) $event['event'] ] = true; // 剛好在同一個請求裡跑的自動工作，不是這個人做的事
		}
		if ( count( self::$held ) >= self::HOLD_MAX ) {
			$late = array_splice( self::$held, -self::HOLD_KEEP );
			self::release();
			self::$held = $late;
		}
	}

	/**
	 * 這個請求已經有說得清楚的事件，不用再記「送出了哪一頁」。
	 * 授權狀態會在任何一頁順便重新確認，只有正在處理授權時才算同一件事。
	 */
	public static function is_told( string $event ): bool {
		$told = self::$told;
		if ( ! str_starts_with( $event, 'license_' ) ) {
			unset( $told['license_status_changed'] );
		}
		return [] !== $told;
	}

	/** 這個請求已經有人說過設定改了什麼。 */
	public static function is_setting_told(): bool {
		return isset( self::$told['settings_updated'] ) || isset( self::$told['gateway_updated'] );
	}

	/** 先放著的這些不寫了：後來才知道是顧客剛下的單。 */
	public static function forget( string $kind, int $id ): void {
		foreach ( self::$held as $i => $item ) {
			if ( self::PREFIX . $kind === ( $item['event']['object_type'] ?? '' ) && (string) $id === $item['event']['object_id'] ) {
				unset( self::$held[ $i ] );
			}
		}
	}

	/** 交給門面。 */
	public static function release(): void {
		$held       = self::$held;
		self::$held = [];
		$main       = [];
		foreach ( $held as $i => $item ) {
			if ( $item['main'] ) {
				$main[ $item['topic'] ] = $main[ $item['topic'] ] ?? $i;
			}
		}
		foreach ( $held as $i => $item ) {
			// 有的通用通知只說得出是哪一類，不知道是哪一個對象的（編號是 *）。
			$at = $main[ $item['topic'] ] ?? $main[ strstr( $item['topic'], '|', true ) . '|*' ] ?? null;
			if ( $item['main'] || null === $at ) {
				continue;
			}
			// 通用通知沒帶前後內容時，用原本 hook 知道的補上。
			if ( ! isset( $held[ $at ]['event']['changes'] ) && ! isset( $held[ $at ]['event']['fields'] ) ) {
				$held[ $at ]['event']        += array_intersect_key( $item['event'], [ 'changes' => 1, 'fields' => 1 ] );
				$held[ $at ]['event']['args'] = (array) ( $held[ $at ]['event']['args'] ?? [] ) + (array) ( $item['event']['args'] ?? [] );
			}
			unset( $held[ $i ] );
		}
		foreach ( self::join_refunds( $held ) as $item ) {
			$event = $item['event'];
			$kind  = substr( (string) ( $event['object_type'] ?? '' ), strlen( self::PREFIX ) );
			if ( '' === ( $event['object_label'] ?? '' ) && isset( self::KINDS[ $kind ] ) && (int) ( $event['object_id'] ?? 0 ) > 0 ) {
				$event['object_label'] = self::label( $kind, (int) $event['object_id'] );
			}
			YSHistory::record( $event );
		}
	}

	/**
	 * 退款時狀態也會跟著變：併進退款那一筆，不要變成兩筆。
	 *
	 * @param array<int,array{topic:string,main:bool,event:array<string,mixed>}> $held
	 * @return array<int,array{topic:string,main:bool,event:array<string,mixed>}>
	 */
	private static function join_refunds( array $held ): array {
		$refunds = [];
		foreach ( $held as $i => $item ) {
			if ( 'order_refunded' === $item['event']['event'] ) {
				$refunds[ (string) $item['event']['object_id'] ] = $i;
			}
		}
		foreach ( [] === $refunds ? [] : $held as $i => $item ) {
			$at = $refunds[ (string) $item['event']['object_id'] ] ?? null;
			if ( null !== $at && 'order_status_changed' === $item['event']['event'] && 'refunded' === ( $item['event']['changes']['status'][1] ?? '' ) ) {
				$held[ $at ]['event']['changes'] = $item['event']['changes'] + (array) ( $held[ $at ]['event']['changes'] ?? [] );
				unset( $held[ $i ] );
			}
		}
		return $held;
	}

	/** 對象的稱呼。訂單用訂單編號；顧客與訂閱只用編號，不寫姓名。 */
	public static function label( string $kind, int $id ): string {
		$name = self::name( $kind, $id );
		if ( 'order' === $kind ) {
			return '訂單 ' . ( '' !== $name ? $name : '#' . $id );
		}
		return YSShopText::titled( $name, self::KINDS[ $kind ][0] ?? $kind, $id );
	}

	/** 已經知道名稱時先放進來，不用再查；刪除之後也查不到了。 */
	public static function remember( string $kind, int $id, string $name ): void {
		if ( '' !== $name ) {
			self::$names[ $kind . '|' . $id ] = $name;
		}
	}

	/** 照編號查名稱，同一個請求只查一次。 */
	public static function name( string $kind, int $id ): string {
		$key = $kind . '|' . $id;
		if ( ! isset( self::$names[ $key ] ) ) {
			$column              = self::KINDS[ $kind ][2] ?? '';
			self::$names[ $key ] = '' !== $column && $id > 0 ? self::look_up( self::KINDS[ $kind ][1], $column, 'id', $id ) : '';
		}
		return self::$names[ $key ];
	}

	/** 查一個值。表名與欄名都由程式寫死，不接受外面傳進來的。 @param int|string $value */
	public static function look_up( string $table, string $column, string $by, $value ): string {
		global $wpdb;
		$mark  = is_int( $value ) ? '%d' : '%s';
		$quiet = $wpdb->suppress_errors( true ); // 較舊的 YS CART 可能沒有這張表
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM " . self::table( $table ) . " WHERE {$by} = {$mark} LIMIT 1", $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名、欄名寫死
		$wpdb->suppress_errors( $quiet );
		return is_scalar( $found ) ? trim( (string) $found ) : '';
	}

	/** 這一種對象目前最大的編號：新增前後各看一次，就知道有沒有真的新增、是哪一個。 */
	public static function newest( string $kind ): int {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$found = $wpdb->get_var( 'SELECT MAX(id) FROM ' . self::table( self::KINDS[ $kind ][1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名寫死
		$wpdb->suppress_errors( $quiet );
		return (int) $found;
	}

	/** YS CART 的資料表全名。 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . ( defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ? (string) YS_ECOMMERCE_TABLE_PREFIX : 'ys_ec_' ) . $name;
	}

	/** hook 帶來的一個值；不是文字或數字時當作沒有。 @param mixed $value */
	public static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/** 金額：去掉尾巴的 0。 @param mixed $value */
	public static function amount( $value ): string {
		return is_numeric( $value ) ? rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' ) : '';
	}
}
