<?php
/**
 * YS CART 的紀錄怎麼寫成一句話（v1.13.0）。只在畫面與匯出時用。
 *
 * 狀態的中文名稱問 YS CART 自己：店家在訂單頁看到什麼，這裡就寫什麼。問不到時照代碼寫。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;

defined( 'ABSPATH' ) || exit;

final class YSCartText {

	private const FIELDS = [
		'status'           => '狀態',
		'shipping_status'  => '物流狀態',
		'refund_amount'    => '退款金額',
		'amount'           => '每期金額',
		'plan'             => '方案',
		'next_payment'     => '下次扣款日',
		'tier'             => '會員等級',
		'pickup_store'     => '取貨門市',
		'shipping_address' => '收件資料',
		'recipient_name'   => '收件人',
		'recipient_phone'  => '電話',
		'postcode'         => '郵遞區號',
		'city'             => '縣市',
		'district'         => '鄉鎮區',
		'address'          => '地址',
		'customer_name'    => '姓名',
		'customer_email'   => 'Email',
		'customer_phone'   => '電話',

		'mode'                   => '開立方式',
		'auto_issue_trigger'     => '自動開立的時機',
		'auto_issue_delay_days'  => '延後幾天開立',
		'auto_void_on_cancel'    => '取消訂單時自動作廢',
		'max_retries'            => '重試次數',
		'active_provider'        => '使用的發票供應商',
		'invoice_enabled'        => '列印訂單明細',
		'shipping_enabled'       => '列印出貨單',
		'mark_status_on_print'   => '列印後改訂單狀態',
		'print_mark_status'      => '列印後改成的狀態',
		'send_email_on_print'    => '列印後寄信',
		'send_email_status'      => '列印後寄哪一封信',
		'temp_retention_days'    => '暫存檔保留天數',
		'amego_enabled'          => '光貿發票',
		'seller_tax_id_override' => '賣方統一編號',
		'whitelabel_logo_url'    => '標誌圖片',
		'whitelabel_footer_text' => '頁尾文字',
		'whitelabel_show_avatar' => '顯示會員頭像',
		'coupon_center_enabled'  => '領券中心',
		'rate_limit_enabled'     => '次數限制',
		'admin_enable_new_menu'  => '新版選單',
		'donate_codes'           => '捐贈碼',
	];

	/** 整包設定的名稱：裡面的欄位沒有列在上面時，至少說得出是哪一種。 */
	private const GROUPS = [
		'invoice_settings'   => '發票設定',
		'amego_settings'     => '光貿發票設定',
		'print_settings'     => '列印設定',
		'rate_limit_config'  => '次數限制',
		'admin_theme_config' => '選單樣式',
	];

	private const SWITCHES = '/(?:enabled|_on_print|_on_cancel|show_avatar|enable_new_menu)$/';

	private const LICENSE = [
		'unconfigured'  => '還沒設定',
		'active'        => '使用中',
		'grace'         => '寬限期',
		'network_error' => '連不上授權伺服器',
		'invalid'       => '授權碼不對',
		'expired'       => '已到期',
		'revoked'       => '已撤銷',
		'suspended'     => '已停用',
	];

	/** 較新的 YS CART 的動作代碼。 */
	private const ACTIONS = [
		'payment_success'                 => '付款成功',
		'payment_paid'                    => '付款成功',
		'payment_failed'                  => '付款失敗',
		'payment_review'                  => '付款需要人工確認',
		'offline_payment'                 => '等候付款',
		'timeout'                         => '逾時未付款',
		'repay'                           => '重新付款',
		'store_changed'                   => '改取貨門市',
		'change_store'                    => '改取貨門市',
		'store_change_failed'             => '改取貨門市失敗',
		'create_shipment'                 => '建立物流單',
		'recreate_shipment'               => '重新建立物流單',
		'cancel_shipment'                 => '取消物流單',
		'auto_shipment'                   => '自動建立物流單',
		'manual_shipping'                 => '儲存手動出貨資料',
		'query_shipping'                  => '查詢物流狀態',
		'label_print_arranged'            => '安排列印物流單',
		'refund_review'                   => '退款需要人工確認',
		'refund_pending_review'           => '退款需要人工確認',
		'refund_api_failed'               => '金流退款失敗',
		'address_updated'                 => '改收件地址',
		'customer_info_updated'           => '改顧客資料',
		'customer_autofill'               => '帶入會員資料',
		'customer_linked'                 => '連到會員',
		'destination_revised'             => '改收件資料',
		'destination_mismatch_resolved'   => '選擇收件地址',
		'subscription_amount_changed'     => '改訂閱金額',
		'subscription_upgraded'           => '更換訂閱方案',
		'subscription_custom_order'       => '建立單次訂單',
		'remit_cancel_unpaid_confirmed'   => '確認沒有收到款項並取消',
		'cancel_only_invoice_kept'        => '取消訂單，發票保留',
		'paid_order_cancelled'            => '取消已付款訂單',
	];

	/** 沒有其他內容可以寫時的說法；其餘照代碼組。 */
	private const SENTENCES = [
		'order_status_changed'    => '改狀態',
		'order_printed'           => '列印訂單',
		'order_deleted'           => '永久刪除訂單',
		'product_deleted'         => '永久刪除商品',
		'subscription_deleted'    => '永久刪除訂閱',
		'order_refunded'          => '退款',
		'refund_requested'        => '送出退款',
		'shipment_created'        => '建立物流單',
		'shipment_updated'        => '修改物流單',
		'shipment_canceled'       => '取消物流單',
		'shipment_status_changed' => '改物流狀態',
		'customer_tier_changed'   => '改會員等級',
		'coupon_granted'          => '發優惠券給會員',
		'tool_run'                => '執行維護工具',
		'site_confirmed'          => '確認網站搬家',
		'api_key_revoked'         => '撤銷 API 金鑰',
		'data_imported'           => '匯入資料',
		'data_exported'           => '匯出資料',
	];

	private const VERBS = [
		'created'     => '新增',
		'updated'     => '修改',
		'trashed'     => '移到垃圾桶',
		'restored'    => '從垃圾桶還原',
		'deleted'     => '刪除',
		'published'   => '自動上架',
		'unpublished' => '自動下架',
		'canceled'    => '取消',
		'suspended'   => '暫停',
		'reactivated' => '恢復',
	];

	/** 匯入匯出的對象。 */
	private const THINGS = [
		'order'        => '訂單',
		'product'      => '商品',
		'customer'     => '會員',
		'subscription' => '訂閱',
		'coupon'       => '優惠券',
		'credit'       => '購物金',
	];

	/**
	 * @param array<string,mixed> $row
	 * @return null|array{text:string,fields?:array<string,string>,changes?:array<string,array{0:string,1:string}>}
	 */
	public static function describe( array $row ): ?array {
		$event  = (string) $row['event'];
		$edited = YSShopText::edited(
			$row,
			[ self::class, 'field_name' ],
			static function ( string $field, $value ) use ( $row ): string {
				return self::field_value( $field, $value, (string) ( $row['object_type'] ?? '' ) );
			},
			''
		);
		$said   = self::special( $event, $row, $edited );
		if ( '' === $said && '' === $edited['text'] ) {
			$said = '' !== self::did( $row ) ? self::did( $row ) : self::plain( $event );
		}
		$said = '' !== $said ? self::named( $said, $row ) : self::named( $edited['text'], $row, true );
		return '' !== $said ? [ 'text' => $said ] + $edited : null;
	}

	/** 有自己說法的事件。 @param array<string,mixed> $row @param array<string,mixed> $edited */
	private static function special( string $event, array $row, array $edited ): string {
		$pair = static fn( string $field ): array => $edited['changes'][ $field ] ?? [ '', '' ];
		switch ( $event ) {
			case 'order_trashed':
			case 'order_restored':
			case 'order_deleted':
				return '' !== self::did( $row ) ? self::did( $row ) : self::plain( $event );
			case 'order_printed':
				$paper  = (string) YSShopText::arg( $row, 'paper' );
				$orders = (array) YSShopText::arg( $row, 'orders', [] );
				return [] === $orders ? '' : '列印' . $paper . '：' . YSShopText::listing( $orders );
			case 'order_refunded':
				$amount = $pair( 'refund_amount' )[1];
				$said   = ( YSShopText::arg( $row, 'cancel', false ) ? '取消訂單並退款' : '退款' ) . ( '' !== $amount ? ' ' . $amount : '' );
				$said  .= YSShopText::arg( $row, 'record_only', false ) ? '（只記錄，沒有送金流）' : '';
				return $said . ( '' !== $pair( 'status' )[1] ? '，狀態改成 ' . $pair( 'status' )[1] : '' );
			case 'refund_resolved':
				return '' === self::did( $row ) ? '確認退款結果' : '';
			case 'invoice_issued':
			case 'invoice_failed':
			case 'invoice_voided':
				$number = (string) YSShopText::arg( $row, 'number' );
				$verb   = [ 'invoice_issued' => '開立發票', 'invoice_failed' => '發票開立失敗', 'invoice_voided' => '作廢發票' ][ $event ];
				return $verb . ( '' !== $number ? ' ' . $number : '' );
			case 'subscription_updated':
				return '' !== $pair( 'plan' )[1] ? '更換方案成 ' . $pair( 'plan' )[1] . '，' . YSShopText::sentence( '每期金額', ...$pair( 'amount' ) ) : '';
			case 'subscription_order_created':
				return '建立單次' . YSShopText::arg( $row, 'order' ) . '，金額 ' . YSShopText::arg( $row, 'amount' );
			case 'subscription_period_resolved':
				return '' === self::did( $row ) ? '處理卡住的這一期' : '';
			case 'subscription_skipped':
				return '跳過一期' . ( '' !== $pair( 'next_payment' )[1] ? '，下次扣款日改成 ' . $pair( 'next_payment' )[1] : '' );
			case 'subscription_skip_undone':
				return '取消跳過' . ( '' !== $pair( 'next_payment' )[1] ? '，下次扣款日改成 ' . $pair( 'next_payment' )[1] : '' );
			case 'credit_adjusted':
				$amount = (string) YSShopText::arg( $row, 'amount' );
				$who    = '' !== (string) ( $row['object_label'] ?? '' ) ? $row['object_label'] . ' ' : '';
				if ( '' === $amount ) {
					return '' === $edited['text'] ? '調整購物金' : '';
				}
				return str_starts_with( $amount, '-' ) ? '扣' . $who . '購物金 ' . substr( $amount, 1 ) : '給' . $who . '購物金 ' . $amount;
			case 'credit_batch':
				$amount = (string) YSShopText::arg( $row, 'amount' );
				if ( '' === $amount ) {
					return '批次調整購物金';
				}
				return str_starts_with( $amount, '-' ) ? '批次扣購物金，每人 ' . substr( $amount, 1 ) : '批次發放購物金，每人 ' . $amount;
			case 'customer_tier_changed':
				$items = (string) YSShopText::arg( $row, 'items' );
				if ( '' === $items ) {
					return '';
				}
				$tier = (string) YSShopText::arg( $row, 'tier' );
				return '改會員等級' . ( '' !== $tier ? '成 ' . $tier : '' ) . '：顧客 ' . $items;
			case 'data_imported':
			case 'data_exported':
				$what = (string) YSShopText::arg( $row, 'action' );
				return '' !== $what ? ( 'data_imported' === $event ? '匯入' : '匯出' ) . ( self::THINGS[ $what ] ?? '資料' ) : '';
			case 'license_status_changed':
				return '授權狀態從 ' . ( '' !== $pair( 'status' )[0] ? $pair( 'status' )[0] : self::LICENSE['unconfigured'] ) . ' 變成 ' . $pair( 'status' )[1];
		}
		return '';
	}

	/**
	 * 把名稱寫進句子裡順的地方：「把訂單移到垃圾桶」→「把訂單 A1005 移到垃圾桶」。
	 * 句子沒提到這種對象的不動（「付款成功」），畫面會把名稱放在最前面。
	 *
	 * @param array<string,mixed> $row
	 * @param bool                $fields 這一句是改了哪些欄位：裡面的「商品」是欄位名稱，不是在說這個對象。
	 */
	private static function named( string $said, array $row, bool $fields = false ): string {
		$label = (string) ( $row['object_label'] ?? '' );
		$kind  = YSCart::KINDS[ substr( (string) ( $row['object_type'] ?? '' ), strlen( YSCart::PREFIX ) ) ][0] ?? '';
		if ( '' === $label || '' === $kind || str_contains( $said, $label ) ) {
			return $said;
		}
		$name = str_starts_with( $label, $kind . ' ' ) ? $label : $kind . ' ' . $label;
		if ( str_starts_with( $said, '送出' ) ) {
			return '對' . $name . ' ' . $said;
		}
		$find = preg_quote( $kind, '/' );
		if ( ! $fields && 1 === preg_match( '/(?<=把)' . $find . '|' . $find . '(?=$|[，（並的給還])/u', $said, $found, PREG_OFFSET_CAPTURE ) ) {
			$rest = substr( $said, $found[0][1] + strlen( $kind ) );
			return substr( $said, 0, $found[0][1] ) . $name . ( '' === $rest || 1 === preg_match( '/^[，（]/u', $rest ) ? '' : ' ' ) . $rest;
		}
		return YSCart::KINDS['customer'][0] === $kind ? '替' . $name . ' ' . $said : $said;
	}

	/** 只知道做了哪個動作時的說法。 @param array<string,mixed> $row */
	private static function did( array $row ): string {
		$action = (string) YSShopText::arg( $row, 'action' );
		if ( '' !== $action ) {
			return self::ACTIONS[ $action ] ?? '';
		}
		$did = (string) YSShopText::arg( $row, 'did' );
		if ( '' === $did ) {
			return '';
		}
		$items = (string) YSShopText::arg( $row, 'items' );
		$items = '' !== $items ? '：' . $items : '';
		$short = in_array( $did, [ '儲存', '新增', '刪除', '複製' ], true );
		if ( ! YSShopText::arg( $row, 'sent', false ) ) {
			return $short && '複製' !== $did ? '' : $did . $items; // 看得到結果的照事件寫：「新增優惠券」
		}
		// 表單看不到結果：寫「送出」，不說已經改好。
		return ( $short ? '送出' . $did : '送出「' . $did . '」' ) . $items;
	}

	/** 照事件代碼組一句。 */
	private static function plain( string $event ): string {
		if ( isset( self::SENTENCES[ $event ] ) ) {
			return self::SENTENCES[ $event ];
		}
		$at    = strrpos( $event, '_' );
		$verb  = false === $at ? '' : ( self::VERBS[ substr( $event, $at + 1 ) ] ?? '' );
		$kind  = false === $at ? '' : substr( $event, 0, $at );
		$names = [
			'settings'   => '設定',
			'gateway'    => '設定',
			'invoice'    => '發票',
			'license'    => '授權',
			'permission' => '選單與權限',
			'api_key'    => ' API 金鑰',
		];
		$what  = YSCart::KINDS[ $kind ][0] ?? $names[ $kind ] ?? '內容';
		return '' === $verb ? '' : ( str_starts_with( $verb, '移到' ) ? '把' . $what . $verb : $verb . $what );
	}

	/** 欄位代碼 → 欄位名稱。 */
	public static function field_name( string $field ): string {
		if ( isset( self::FIELDS[ $field ] ) ) {
			return self::FIELDS[ $field ];
		}
		$parts = explode( '.', $field );
		if ( isset( self::GROUPS[ $parts[0] ] ) ) {
			return self::FIELDS[ $parts[1] ?? '' ] ?? self::GROUPS[ $parts[0] ];
		}
		return $field;
	}

	/** 存下來的值 → 看得懂的值。 @param mixed $value */
	private static function field_value( string $field, $value, string $object_type ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		$code = is_scalar( $value ) ? (string) $value : '';
		if ( 'status' === $field && YSCart::PREFIX . 'page' === $object_type ) {
			return self::LICENSE[ $code ] ?? $code;
		}
		if ( in_array( $field, [ 'status', 'print_settings.print_mark_status', 'print_settings.send_email_status' ], true ) ) {
			return self::ask( YSCart::PREFIX . 'subscription' === $object_type ? 'Models\YSSubscription' : 'Models\YSOrder', 'get_status_label', $code );
		}
		if ( 'shipping_status' === $field ) {
			return self::ask( 'Services\Shipping\YSShippingStatusDisplay', 'label', $code );
		}
		if ( 1 === preg_match( self::SWITCHES, $field ) ) {
			return YSShopText::on_off( $value );
		}
		return YSShopText::plain( $value );
	}

	/** 問 YS CART 這個代碼的中文名稱。 */
	private static function ask( string $class, string $method, string $code ): string {
		static $known = [];
		$key = $class . '|' . $code;
		if ( ! isset( $known[ $key ] ) ) {
			$known[ $key ] = $code;
			$class         = '\YangSheep\Ecommerce\\' . $class;
			try {
				if ( is_callable( [ $class, $method ] ) ) {
					$label         = $class::$method( $code );
					$known[ $key ] = is_string( $label ) && '' !== $label ? $label : $code;
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // 名稱問不到就照代碼寫，不可以讓紀錄頁打不開
			}
		}
		return $known[ $key ];
	}
}
