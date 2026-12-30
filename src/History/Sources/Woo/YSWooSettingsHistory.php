<?php
/**
 * WooCommerce 設定（v1.13.0）：各設定分頁、付款方式、運送方式、信件。
 *
 * WooCommerce 的設定都存在 woocommerce_ 開頭的 option，但裡面混了很多它自己記帳用的（版本、排程、快取、
 * 新手引導做到哪），那些排除。一次存檔、同一個分頁合成一筆。
 *
 * 付款方式的設定是高風險：不管從哪裡改的都記，並寫出是哪個外掛改的。金鑰只記哪一欄變了：
 * 欄位名稱看得出來的由門面擋，看不出來的看設定表單是不是密碼欄；沒有表單可以看的，只有 PLAIN 列的寫內容。
 *
 * 付款方式、運送方式、信件的設定等請求結束才查是哪一個（later()），而且只看 WooCommerce 這次已經建立好的：
 * 我們這裡絕不讓它提早建立付款方式。
 *
 * @package YangSheep\AdminMenu\History\Sources\Woo
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Woo;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\Sources\WordPress\YSDeferred;
use YangSheep\AdminMenu\History\Sources\WordPress\YSHooks;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;
use YangSheep\AdminMenu\History\YSHistoryDiff;
use YangSheep\AdminMenu\History\YSHistoryMask;

defined( 'ABSPATH' ) || exit;

final class YSWooSettingsHistory {

	private const PREFIX = 'woocommerce_';

	/** WooCommerce 自己記帳用的，不是店家的設定。比的是去掉 woocommerce_ 之後的名稱。 */
	private const INTERNAL = '/^(?:admin_|task_list_|extended_task_list_|onboarding_|tracker_|ces_|clear_ces_|update_\d|sales_record_|setup_|setting_payments_|hpos_|initial_|blocks_|block_|order_stats_|analytics_|email_improvements_|email_templates_|attribute_lookup_(?!enabled|direct|optimized)|marketplace_|marketing_|mobile_app|payments_(?:nox|provider)|paypal_account_|refund_returns_|schema_|agentic_|remote_|updated_instance|table_rate_|legacy_|inbox_|navigation_|private_link|share_key|show_lys_|store_id|store_had_|status_|newly_installed|queue_flush|meta_box_errors|maybe_regenerate|product_lookup|product_search|new_product_management|fulfillments_db|custom_orders_table_created|allow_tracking_|db_version|version|api_enabled|migrat|batch|homescreen|default_shipping_zones)|(?:_version|_last_send|_last_run|_lock|_transient|_cache|_dismissed|_timestamp|_last_error|_last_refresh|_cursor|_backup)$/';

	/** 名稱裡有「密碼」但存的是開關或網址代稱；換個代碼，內容才看得到。 */
	private const RENAMED = [
		'registration_generate_password'   => 'registration_send_setup_link',
		'myaccount_lost_password_endpoint' => 'myaccount_lost_endpoint',
	];

	/** 存檔時沒經過設定頁（API、命令列）就拿不到欄位標題，常用的先備著。 */
	private const TITLES = [
		'store_address'                       => '商店地址',
		'store_address_2'                     => '商店地址第二行',
		'store_city'                          => '商店城市',
		'store_postcode'                      => '商店郵遞區號',
		'default_country'                     => '商店國家／地區',
		'allowed_countries'                   => '銷售地區',
		'currency'                            => '幣別',
		'currency_pos'                        => '幣別位置',
		'price_num_decimals'                  => '小數位數',
		'price_decimal_sep'                   => '小數點符號',
		'price_thousand_sep'                  => '千分位符號',
		'calc_taxes'                          => '啟用稅金',
		'enable_coupons'                      => '啟用優惠券',
		'manage_stock'                        => '啟用庫存管理',
		'hold_stock_minutes'                  => '保留庫存（分鐘）',
		'enable_guest_checkout'               => '允許訪客結帳',
		'enable_myaccount_registration'       => '允許在我的帳號頁註冊',
		'enable_signup_and_login_from_checkout' => '允許在結帳時註冊',
		'registration_send_setup_link'        => '註冊後寄設定密碼的連結',
		'coming_soon'                         => '網站尚未開放',
		'store_pages_only'                    => '只有商店頁面尚未開放',
		'custom_orders_table_enabled'         => '使用新的訂單資料表',
		'custom_orders_table_data_sync_enabled' => '同步兩種訂單資料表',
		'gateway_order'                       => '付款方式順序',
		'permalinks'                          => '商品固定網址',
		'tax_classes'                         => '額外的稅別',
		// WooCommerce 裝好、更新後第一次進後台時自己改的那一批。
		'feature_email_improvements_enabled'  => '新版信件樣式',
		'email_base_color'                    => '信件主要顏色',
		'email_background_color'              => '信件背景色',
		'email_body_background_color'         => '信件內文背景色',
		'email_text_color'                    => '信件文字顏色',
		'email_footer_text_color'             => '信件頁尾文字顏色',
		'email_auto_sync_with_theme'          => '信件樣式跟著佈景主題',
		'back_in_stock_allow_signups'         => '開放登記到貨通知',
		'cart_page_id'                        => '購物車頁面',
		'checkout_page_id'                    => '結帳頁面',
		'myaccount_page_id'                   => '我的帳號頁面',
		'terms_page_id'                       => '條款與條件頁面',
		'shop_page_id'                        => '商店頁面',
	];

	private const TABS = [
		'general'         => '一般',
		'products'        => '商品',
		'tax'             => '稅金',
		'shipping'        => '運送',
		'checkout'        => '付款',
		'account'         => '帳號與隱私',
		'email'           => '信件',
		'integration'     => '整合',
		'site-visibility' => '網站開放狀態',
		'advanced'        => '進階',
		'point-of-sale'   => 'POS',
		'permalinks'      => '固定網址',
		'products/inventory'    => '商品（庫存）',
		'products/downloadable' => '商品（可下載商品）',
		'products/advanced'     => '商品（進階）',
		'shipping/options'      => '運送（運送設定）',
		'advanced/features'     => '進階（功能）',
		'advanced/woocommerce_com' => '進階（WooCommerce.com）',
	];

	/** 從選項裡挑的、只能填數字的欄位，不可能是密碼。 */
	private const CHOICES = '/^(?:checkbox|select|multiselect|radio|number|decimal|price|color|relative_date_selector|(?:single|multi)_select_.+)$/D';

	/** 名稱最後一個字是這些的，內容可以寫：標題、說明、收件人、地址、商店代號。 */
	private const PLAIN = '/(?:^|[_.-])(?:titles?|labels?|text|name|description|descriptor|instructions?|messages?|notice|subject|heading|content|recipients?|cc|bcc|email|address(?:_\d)?|city|state|country|countries|postcode|currency|locale|prefix|suffix|sep|endpoint|slug|image|icon|logo|status|type|mode|cost(?:_\d+)?|fee|amount|unit|format|id)$/D';

	/** 看內容就知道不是密碼的：空的、數字、選項的代碼（left_space）、國家代碼、顏色。 */
	private const PLAIN_VALUE = '/^(?:-?\d{1,12}(?:[.,]\d{1,6})?%?|[a-z]{1,12}(?:[_-][a-z]{1,12}){0,2}|[A-Z]{2}(?::[A-Z0-9]{1,4})?|#[0-9a-fA-F]{3,8})?$/D';

	/** 這次存檔看到的設定欄位（設定頁送出時才有）。 @var array<string,array<string,mixed>> */
	private static array $form = [];

	/** 等請求結束再看的設定：最早的舊值與最後的新值。 @var array<string,array{old:mixed,new:mixed,first:bool,background:bool,viewing:bool,via:string}> */
	private static array $waiting = [];

	/** 正在看欄位。有的付款外掛一被問欄位就存一次自己的設定，那不是有人改的。 */
	private static bool $looking = false;

	public static function register(): void {
		YSShopHook::on( 'updated_option', [ self::class, 'updated' ], 10, 3 );
		YSShopHook::on( 'added_option', [ self::class, 'added' ], 10, 2 );
		YSShopHook::on( 'delete_option', [ self::class, 'removing' ] );
		YSShopHook::watch( 'woocommerce_admin_settings_sanitize_option', [ self::class, 'learn' ], PHP_INT_MAX, 2 );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$form    = [];
		self::$waiting = [];
	}

	/** 設定頁存檔時會把每個欄位的定義交出來，記下標題、選項與預設值。 @param mixed $value @param mixed $field */
	public static function learn( $value, $field = null ): void {
		if ( ! is_array( $field ) || ! isset( $field['id'] ) || ! is_string( $field['id'] ) ) {
			return;
		}
		$name = (string) ( $field['field_name'] ?? $field['id'] );
		$key  = 1 === preg_match( '/^([^\[]+)\[([^\]]*)\]/', $name, $m ) ? $m[1] . '.' . $m[2] : $name;
		// 勾選的標題是一整組的名稱，勾選自己的名稱寫在說明文字。
		$words = [ (string) ( $field['title'] ?? '' ), (string) ( $field['desc'] ?? '' ) ];
		$words = array_values( array_filter( 'checkbox' === ( $field['type'] ?? '' ) ? array_reverse( $words ) : $words ) );
		$title = $words[0] ?? '';
		self::$form[ $key ] = [
			'title'   => self::title( $title ),
			'type'    => (string) ( $field['type'] ?? '' ),
			'options' => is_array( $field['options'] ?? null ) ? $field['options'] : [],
			'default' => $field['default'] ?? null,
		];
	}

	/** 第一次存：舊值是預設值，跟預設一樣就是沒改。 @param mixed $option @param mixed $value */
	public static function added( $option, $value = null ): void {
		if ( ! self::is_ours( $option ) ) {
			return;
		}
		self::changed( (string) $option, self::$form[ (string) $option ]['default'] ?? null, $value, true );
	}

	/** @param mixed $option @param mixed $old @param mixed $new */
	public static function updated( $option, $old = null, $new = null ): void {
		if ( self::is_ours( $option ) ) {
			self::changed( (string) $option, $old, $new, false );
		}
	}

	/** 整組刪掉的付款設定，等於換回預設值（多半是停用）。 @param mixed $option */
	public static function removing( $option ): void {
		if ( self::is_ours( $option ) && self::is_group( substr( $option, strlen( self::PREFIX ) ) ) ) {
			self::later( $option, get_option( $option ), null, false );
		}
	}

	/** 一個 option 裡放一整組設定的：付款方式、運送方式、信件、整合。 */
	private static function is_group( string $name ): bool {
		return 'bacs_accounts' === $name || str_ends_with( $name, '_settings' );
	}

	/** 每次有 option 寫入都會問，先用最便宜的比對擋掉。 @param mixed $option */
	private static function is_ours( $option ): bool {
		return is_string( $option ) && str_starts_with( $option, self::PREFIX )
			&& 1 !== preg_match( self::INTERNAL, substr( $option, strlen( self::PREFIX ) ) );
	}

	/** @param mixed $old @param mixed $new */
	private static function changed( string $option, $old, $new, bool $first ): void {
		$name = substr( $option, strlen( self::PREFIX ) );
		if ( self::is_group( $name ) ) {
			self::later( $option, $old, $new, $first );
			return;
		}
		if ( ! YSShopScope::person() ) {
			return; // 顧客與排程造成的 option 寫入都是記帳，只有付款設定例外。
		}
		$key = self::RENAMED[ $name ] ?? $name;
		if ( 'gateway_order' === $name ) {
			YSHistory::record( self::by( self::settings( [], [ $key ], [] ) ) );
			return;
		}

		$changes = [];
		$titles  = [];
		$hidden  = [];
		foreach ( YSHistoryDiff::fields( $old, $new, $key ) as $field => $pair ) {
			$part = substr( $field, strlen( $key ) );
			$form = self::$form[ $option . $part ] ?? ( self::$form[ $option ] ?? [] );
			$show = self::is_plain( (string) $field, $form, $pair, isset( self::TITLES[ $key ] ) );
			$pair = self::tidy( $form, $pair, ltrim( $part, '.' ) );
			if ( null === $pair ) {
				continue;
			}
			if ( '' !== (string) ( $form['title'] ?? '' ) ) {
				$titles[ $field ] = (string) $form['title'];
			}
			if ( $show ) {
				$changes[ $field ] = $pair;
			} else {
				$hidden[] = $field;
			}
		}
		YSHistory::record( self::by( self::settings( $changes, $hidden, $titles ) ) );
	}

	/**
	 * 有人只是打開頁面時變了的設定，是外掛自己改的（剛裝好、剛更新完），不算在打開頁面的人頭上。
	 *
	 * @param array<string,mixed> $event
	 * @return array<string,mixed>
	 */
	private static function by( array $event ): array {
		if ( YSHooks::is_just_viewing() ) {
			$event['actor']  = 'system';
			$event['args'] += array_filter( [ 'via' => YSHistoryContext::via_plugin( 'woocommerce' ) ] );
		}
		return $event;
	}

	/**
	 * 付款方式、運送方式、信件：這時候先記下值，請求結束時再看是哪一個。
	 *
	 * 要在這裡看，就得叫 WooCommerce 把付款方式全部建立出來。付款外掛常在被建立的當下存自己的設定（換存取權杖、記最後使用時間），
	 * 它還沒建立完就又被建立一次，付款通知會處理兩次，甚至一直重複到記憶體用完；網站剛載入時就建立的話，
	 * 晚一點才加入的付款方式整個請求都不見。
	 *
	 * @param mixed $old
	 * @param mixed $new
	 */
	private static function later( string $option, $old, $new, bool $first ): void {
		if ( self::$looking ) {
			return;
		}
		$key        = get_current_blog_id() . '|' . $option;
		$background = YSShopScope::background();
		if ( isset( self::$waiting[ $key ] ) ) {
			self::$waiting[ $key ]['new']        = $new;
			self::$waiting[ $key ]['background'] = self::$waiting[ $key ]['background'] && $background;
		} else {
			self::$waiting[ $key ] = [
				'old'        => $old,
				'new'        => $new,
				'first'      => $first,
				'background' => $background,
				'viewing'    => YSHooks::is_just_viewing(),
				'via'        => YSHistoryContext::via_plugin( 'woocommerce' ),
			];
		}
		YSDeferred::once( 'woo|' . $option, static fn(): array => self::settle( $key, $option ) );
	}

	/** 請求結束：看是哪一個，跟最早的舊值比。 @return array<int,array<string,mixed>> */
	private static function settle( string $key, string $option ): array {
		$was = self::$waiting[ $key ] ?? null;
		unset( self::$waiting[ $key ] );
		if ( null === $was ) {
			return [];
		}
		$name          = substr( $option, strlen( self::PREFIX ) );
		$person        = ! $was['background'] && ! YSShopScope::storefront();
		self::$looking = true;
		try {
			// 整組被清空時，要看原本的內容才認得出是付款方式。
			$kind = self::kind( $name, ( is_array( $was['new'] ) ? $was['new'] : [] ) + ( is_array( $was['old'] ) ? $was['old'] : [] ), $person );
			// 顧客與排程造成的 option 寫入都是記帳，只有付款設定例外；整組刪掉的也只看付款設定（刪運送方式另外有記）。
			$event = 'gateway' === $kind['type'] || ( $person && null !== $was['new'] ) ? self::group( $kind, $was, 'bacs_accounts' === $name ? 'accounts' : 'value', $person ) : null;
		} finally {
			self::$looking = false;
		}
		return null === $event ? [] : [ $event ];
	}

	/**
	 * 設定頁的一筆：同一個分頁合在一起。
	 *
	 * @param array<string,array{0:mixed,1:mixed}> $changes
	 * @param string[]                             $fields
	 * @param array<string,string>                 $titles
	 * @param string                               $name    不是在設定頁存的時候，寫是哪一組設定。
	 * @return array<string,mixed>
	 */
	private static function settings( array $changes, array $fields, array $titles, string $name = '' ): array {
		$place = self::place();
		$where = '' !== $place ? self::place_name( $place ) : $name;
		return [
			'source'       => YSWoo::SOURCE,
			'event'        => 'settings_updated',
			'object_type'  => 'settings',
			'object_id'    => $place,
			'object_label' => 'WooCommerce 設定' . ( '' !== $where ? '：' . $where : '' ),
			'changes'      => $changes,
			'fields'       => $fields,
			'args'         => array_slice( $titles, 0, 15, true ),
			'people'       => 'none',
		];
	}

	/**
	 * 付款方式、運送方式、信件：各自一筆。
	 *
	 * @param array{type:string,id:string,label:string,form:null|array<string,mixed>,open?:bool} $kind   open：每一欄都可以寫內容。
	 * @param array{old:mixed,new:mixed,first:bool,background:bool,viewing:bool,via:string}      $was
	 * @param bool                                                                               $person 店家的人改的。
	 * @return null|array<string,mixed> 沒有要記的回 null。
	 */
	private static function group( array $kind, array $was, string $name, bool $person ): ?array {
		$form = (array) $kind['form'];
		$old  = $was['old'];
		if ( $was['first'] && null === $old && is_array( $was['new'] ) && [] !== $form ) {
			$old = array_map( static fn( $field ) => is_array( $field ) ? ( $field['default'] ?? '' ) : '', $form ); // 第一次存：舊值是預設值。
		}
		$changes = [];
		$fields  = [];
		$titles  = [];
		$open    = false;
		foreach ( YSHistoryDiff::fields( $old, $was['new'], $name ) as $field => $pair ) {
			$field = (string) $field;
			$root  = explode( '.', $field, 2 )[0];
			$box   = is_array( $form[ $root ] ?? null ) ? $form[ $root ] : [];
			$raw   = $pair;
			$pair  = self::tidy( $box, $pair, '' );
			if ( null === $pair ) {
				continue;
			}
			if ( '' !== (string) ( $box['title'] ?? '' ) ) {
				$titles[ $field ] = self::title( (string) $box['title'] );
			}
			$open = $open || ! ( 'password' === ( $box['type'] ?? '' ) || YSHistoryMask::is_secret_name( $field ) || self::is_clock( $field, $raw ) );
			if ( self::is_plain( $field, $box, $raw, ! empty( $kind['open'] ) ) ) {
				$changes[ $field ] = $pair;
			} else {
				$fields[] = $field;
			}
		}
		if ( ( [] === $changes && [] === $fields ) || ( ! $open && ! $person ) ) {
			return null; // 付款外掛在背景換存取權杖，每小時一次，不是有人改設定。
		}
		$alone = ! $person || $was['viewing']; // 沒有人按儲存，是外掛自己改的。
		$via = $alone && '' !== $was['via'] ? [ 'via' => $was['via'] ] : [];
		if ( 'settings' === $kind['type'] ) {
			$event          = self::settings( $changes, $fields, $titles, $kind['label'] );
			$event['args'] += $via;
			return $event;
		}
		$gateway = 'gateway' === $kind['type'];
		return [
			'source'       => YSWoo::SOURCE,
			'event'        => $kind['type'] . '_updated',
			'level'        => $gateway ? 'notice' : 'info',
			'object_type'  => $kind['type'],
			'object_id'    => $kind['id'],
			'object_label' => $kind['label'],
			'changes'      => $changes,
			'fields'       => $fields,
			'args'         => array_slice( $titles, 0, 15, true ) + $via,
			'people'       => 'none',
		] + ( $alone ? [ 'merge_window' => YSHistory::MERGE_MAX ] : [] ); // 外掛自己常常改的，一小時合成一筆。
	}

	/**
	 * 這個 option 是什麼：付款方式、運送方式、信件，還是別的設定。
	 *
	 * 付款方式與信件只看 WooCommerce 這次已經建立好的；還沒建立就從內容看，絕不叫它建立。
	 * 運送方式只建立那一個，而且只在店家的人改的時候。
	 *
	 * @param array<mixed> $value 存下來的設定。
	 * @return array{type:string,id:string,label:string,form:null|array<string,mixed>,open?:bool}
	 */
	private static function kind( string $name, array $value, bool $person ): array {
		if ( 'bacs_accounts' === $name ) {
			return [ 'form' => null, 'open' => true ] + ( self::gateway( 'bacs' ) ?? [ 'type' => 'gateway', 'id' => 'bacs', 'label' => '付款方式：銀行轉帳' ] );
		}
		$id    = substr( $name, 0, -9 );
		$found = self::gateway( $id );
		if ( null !== $found ) {
			return $found;
		}
		if ( $person && 1 === preg_match( '/^(.+)_(\d+)$/D', $id, $m ) && class_exists( '\WC_Shipping_Zones' ) ) {
			$method = \WC_Shipping_Zones::get_shipping_method( (int) $m[2] );
			if ( is_object( $method ) && $m[1] === (string) ( $method->id ?? '' ) ) {
				return [
					'type'  => 'shipping_method',
					'id'    => $m[2],
					'label' => YSWooShippingHistory::method_label( $method ),
					'form'  => self::form_of( $method, 'get_instance_form_fields' ),
				];
			}
		}
		$found = $person ? self::mail( $id ) : null;
		if ( null !== $found ) {
			return $found;
		}
		if ( self::is_like_gateway( $id, $value, $person ? explode( '/', self::place() )[0] : '' ) ) {
			$title = is_string( $value['title'] ?? null ) ? trim( wp_strip_all_tags( $value['title'] ) ) : '';
			return [
				'type'  => 'gateway',
				'id'    => $id,
				'label' => '付款方式：' . ( '' !== $title ? $title . '（' . $id . '）' : $id ),
				'form'  => null,
			];
		}
		if ( isset( $value['subject'] ) || isset( $value['heading'] ) ) {
			return [
				'type'  => 'email',
				'id'    => $id,
				'label' => '信件：' . $id,
				'form'  => null,
			];
		}
		$found = $person ? self::integration( $id ) : null;
		return [
			'type'  => 'settings',
			'id'    => $id,
			'label' => null !== $found ? self::title( (string) $found->get_method_title() ) : $id,
			'form'  => null !== $found ? self::form_of( $found ) : self::learned( $name ),
		];
	}

	/** 它有哪些欄位。有的外掛一被問就壞：當成不知道，照樣記是哪一個、改了哪幾欄。 @return array<string,mixed> */
	private static function form_of( object $thing, string $ask = 'get_form_fields' ): array {
		try {
			return (array) $thing->$ask();
		} catch ( \Throwable $e ) {
			unset( $e );
			return [];
		}
	}

	/** 設定頁送出時看到的欄位裡，屬於這一組的。 @return array<string,mixed> */
	private static function learned( string $name ): array {
		$start = self::PREFIX . $name . '.';
		$form  = [];
		foreach ( self::$form as $key => $field ) {
			if ( str_starts_with( (string) $key, $start ) ) {
				$form[ substr( (string) $key, strlen( $start ) ) ] = $field;
			}
		}
		return $form;
	}

	/**
	 * 付款方式還沒建立時，看起來是不是：付款設定頁排過順序的，或有開關與標題、又不像運送方式與信件的。
	 *
	 * @param array<mixed> $value
	 * @param string       $tab   店家的人在哪個設定分頁存的；在運送、整合這些分頁存的不算。不是店家的人就不看：網址上的參數誰都能加。
	 */
	private static function is_like_gateway( string $id, array $value, string $tab ): bool {
		$order = get_option( 'woocommerce_gateway_order' );
		if ( is_array( $order ) && isset( $order[ $id ] ) ) {
			return true;
		}
		if ( '' !== $tab && 'checkout' !== $tab ) {
			return false;
		}
		return isset( $value['enabled'], $value['title'] ) && [] === array_intersect_key( $value, array_flip( [ 'subject', 'heading', 'cost', 'tax_status' ] ) );
	}

	/** 這次已經建立好的付款方式裡的一個。 @return null|array{type:string,id:string,label:string,form:array<string,mixed>} */
	private static function gateway( string $id ): ?array {
		if ( ! function_exists( 'WC' ) || did_action( 'wc_payment_gateways_initialized' ) < 1 ) { // WooCommerce 8.5 起，全部建立好才通知。
			return null;
		}
		foreach ( (array) WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( is_object( $gateway ) && $id === (string) ( $gateway->id ?? '' ) ) {
				$title = trim( wp_strip_all_tags( (string) $gateway->get_method_title() ) );
				return [
					'type'  => 'gateway',
					'id'    => $id,
					'label' => '付款方式：' . ( '' !== $title ? $title : $id ),
					'form'  => self::form_of( $gateway ),
				];
			}
		}
		return null;
	}

	/** 這次已經建立好的信件裡的一封。 @return null|array{type:string,id:string,label:string,form:array<string,mixed>} */
	private static function mail( string $id ): ?array {
		if ( ! function_exists( 'WC' ) || did_action( 'woocommerce_email' ) < 1 ) {
			return null;
		}
		foreach ( (array) WC()->mailer()->get_emails() as $email ) {
			if ( is_object( $email ) && $id === (string) ( $email->id ?? '' ) ) {
				$form = self::form_of( $email );
				if ( isset( $form['recipient'] ) && '' === (string) ( $form['recipient']['default'] ?? '' ) ) {
					$form['recipient']['default'] = get_option( 'admin_email' ); // 沒填過時寄給網站管理員信箱，按儲存會把它寫進去。
				}
				return [
					'type'  => 'email',
					'id'    => $id,
					'label' => '信件：' . (string) $email->get_title(),
					'form'  => $form,
				];
			}
		}
		return null;
	}

	/** 「整合」分頁的一個；WooCommerce 啟動時就都建立好了。 */
	private static function integration( string $id ): ?object {
		$all = function_exists( 'WC' ) ? ( WC()->integrations ?? null ) : null;
		$all = is_object( $all ) && method_exists( $all, 'get_integrations' ) ? (array) $all->get_integrations() : [];
		foreach ( $all as $one ) {
			if ( is_object( $one ) && $id === (string) ( $one->id ?? '' ) && method_exists( $one, 'get_form_fields' ) ) {
				return $one;
			}
		}
		return null;
	}

	/**
	 * 前後都是時間（權杖什麼時候到期、最後一次連線）：付款外掛自己記的，不是設定。
	 * 商店代號也可能是一長串數字，所以只認前後十年內的時間，名稱像編號、帳號的也不算。
	 *
	 * @param array{0:mixed,1:mixed} $pair
	 */
	private static function is_clock( string $field, array $pair ): bool {
		if ( 1 === preg_match( '/(^|[_.-])(id|no|num|number|code|account|merchant|store|shop|terminal|amount|limit|min|max)([_.\d-]|$)/i', $field ) ) {
			return false;
		}
		foreach ( $pair as $value ) {
			if ( in_array( $value, [ null, '', 0, '0', false ], true ) ) {
				continue;
			}
			$time = is_numeric( $value ) ? (float) $value : 0.0;
			if ( is_string( $value ) && 1 === preg_match( '/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d/', $value ) ) {
				$time = (float) strtotime( $value );
			}
			$time = $time > 1e14 ? $time / 1e6 : ( $time > 1e11 ? $time / 1e3 : $time ); // 微秒、毫秒
			if ( abs( $time - time() ) > 10 * 365 * 86400 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 這一欄的內容可不可以寫進去。付款外掛把金鑰放在哪一欄，看名稱不一定認得出來，所以反過來：認得出不是金鑰的才寫，其他只寫欄位名稱。
	 *
	 * @param array<string,mixed>    $form 欄位定義；不知道時是空的。
	 * @param array{0:mixed,1:mixed} $pair 存下來的原值。
	 * @param bool                   $known 已經知道這一欄是什麼。
	 */
	private static function is_plain( string $field, array $form, array $pair, bool $known = false ): bool {
		$type = (string) ( $form['type'] ?? '' );
		if ( 'password' === $type ) {
			return false;
		}
		$name = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $field ) );
		return $known || 1 === preg_match( self::CHOICES, $type ) || 1 === preg_match( self::PLAIN, $name ) || ( self::is_plain_value( $pair[0] ) && self::is_plain_value( $pair[1] ) );
	}

	/** @param mixed $value */
	private static function is_plain_value( $value ): bool {
		if ( is_array( $value ) ) {
			return count( $value ) <= 300 && [] === array_filter( $value, static fn( $item ): bool => is_array( $item ) || ! self::is_plain_value( $item ) );
		}
		return null === $value || is_bool( $value ) || ( is_scalar( $value ) && 1 === preg_match( self::PLAIN_VALUE, (string) $value ) );
	}

	/** 設定頁的欄位標題；說明文字當標題時常常一長串。 */
	private static function title( string $title ): string {
		return YSHistoryContext::cut( trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ) ), 40 );
	}

	/**
	 * 一個欄位的前後值換成看得懂的文字；其實沒變就回 null。
	 *
	 * 第一次按儲存時，WooCommerce 會把所有欄位都寫一份：沒存過的勾選變成 no、沒存過的單位變成預設值，
	 * 顏色換成小寫。這些都不是有人改了設定。
	 *
	 * @param array<string,mixed>     $form 欄位定義。
	 * @param array{0:mixed,1:mixed}  $pair
	 * @param string                  $part 一個設定裡的哪一部分（例如 unit）。
	 * @return null|array{0:mixed,1:mixed}
	 */
	private static function tidy( array $form, array $pair, string $part ): ?array {
		$default = $form['default'] ?? null;
		$default = is_array( $default ) && '' !== $part ? ( $default[ $part ] ?? null ) : $default;
		$pair[0] = $pair[0] ?? $default;
		$type    = (string) ( $form['type'] ?? '' );
		if ( 'checkbox' === $type ) {
			$pair = array_map( static fn( $value ): string => in_array( $value, [ 'yes', '1', 1, true ], true ) ? 'yes' : 'no', $pair );
		} elseif ( 'color' === $type ) {
			$pair = array_map( static fn( $value ) => is_string( $value ) ? strtolower( $value ) : $value, $pair );
		}
		foreach ( $pair as $side => $value ) {
			$pair[ $side ] = [] === $value ? '' : self::readable( $form, $value );
		}
		return YSHistoryDiff::same( $pair[0], $pair[1] ) ? null : $pair;
	}

	/** 選單的代碼換成當時看到的文字；頁面編號換成頁面名稱。 @param array<string,mixed> $form @param mixed $value @return mixed */
	private static function readable( array $form, $value ) {
		$type = (string) ( $form['type'] ?? '' );
		if ( str_starts_with( $type, 'single_select_page' ) ) {
			return (int) $value > 0 ? YSShopText::titled( (string) get_the_title( (int) $value ), '頁面', (int) $value ) : '';
		}
		$options = is_array( $form['options'] ?? null ) ? $form['options'] : [];
		if ( is_array( $value ) && [] !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			return YSShopText::listing(
				array_map( static fn( $item ) => is_scalar( $item ) && isset( $options[ $item ] ) && is_string( $options[ $item ] ) ? $options[ $item ] : $item, $value ),
				20
			);
		}
		if ( is_scalar( $value ) && ! is_bool( $value ) && isset( $options[ $value ] ) && is_string( $options[ $value ] ) ) {
			return trim( html_entity_decode( wp_strip_all_tags( $options[ $value ] ), ENT_QUOTES, 'UTF-8' ) );
		}
		return $value;
	}

	/** 在哪一個設定分頁存的。 */
	private static function place(): string {
		$page = YSShopScope::request( 'page' );
		if ( 'wc-settings' === $page ) {
			$tab     = YSShopScope::request( 'tab' );
			$section = YSShopScope::request( 'section' );
			return ( '' !== $tab ? $tab : 'general' ) . ( '' !== $section ? '/' . $section : '' );
		}
		return 'options-permalink.php' === ( $GLOBALS['pagenow'] ?? '' ) ? 'permalinks' : '';
	}

	private static function place_name( string $place ): string {
		if ( isset( self::TABS[ $place ] ) ) {
			return self::TABS[ $place ];
		}
		$parts = explode( '/', $place, 2 );
		return ( self::TABS[ $parts[0] ] ?? $parts[0] ) . ( isset( $parts[1] ) ? '（' . $parts[1] . '）' : '' );
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		if ( ! in_array( $row['event'], [ 'settings_updated', 'gateway_updated', 'email_updated', 'shipping_method_updated' ], true ) ) {
			return null;
		}
		$titles = (array) ( $row['data']['args'] ?? [] );
		return YSShopText::edited(
			$row,
			static function ( string $field ) use ( $titles ): string {
				$common = [
					'enabled'      => '啟用',
					'title'        => '標題',
					'description'  => '說明',
					'instructions' => '付款說明',
					'accounts'     => '收款帳戶',
					// 金鑰欄位的標題會跟金鑰一起被遮掉，常見的寫在這裡。
					'hash_key'       => 'HashKey',
					'hash_iv'        => 'HashIV',
					'api_key'        => 'API 金鑰',
					'api_secret'     => 'API 密鑰',
					'secret_key'     => '密鑰',
					'private_key'    => '私鑰',
					'client_secret'  => '用戶端密鑰',
					'webhook_secret' => 'Webhook 密鑰',
					'access_token'   => '存取權杖',
					'password'       => '密碼',
				];
				if ( 1 === preg_match( '/^accounts\.(\d+)(?:\.(\w+))?$/D', $field, $m ) ) {
					$parts = [
						'account_name'   => '戶名',
						'account_number' => '帳號',
						'bank_name'      => '銀行名稱',
						'sort_code'      => '分行代碼',
						'country_code'   => '國家',
						'iban'           => 'IBAN',
						'bic'            => 'BIC／SWIFT',
					];
					return '收款帳戶 ' . ( (int) $m[1] + 1 ) . ( isset( $m[2] ) ? '的' . ( $parts[ $m[2] ] ?? $m[2] ) : '' );
				}
				$title = self::TITLES[ $field ] ?? ( $titles[ $field ] ?? ( $common[ $field ] ?? $field ) );
				return is_string( $title ) ? $title : $field;
			},
			static fn( string $field, $value ): string => in_array( $value, [ 'yes', 'no' ], true ) ? YSShopText::on_off( $value ) : YSShopText::plain( $value )
		);
	}
}
