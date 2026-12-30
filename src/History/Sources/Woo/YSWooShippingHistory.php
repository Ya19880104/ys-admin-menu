<?php
/**
 * WooCommerce 運送區域、運送方式與稅率（v1.13.0）。
 *
 * 稅率的存檔事件只給新值，而且郵遞區號、城市另外寫、沒有事件：動作開始前先讀一次舊的，請求結束時再比。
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

final class YSWooShippingHistory {

	private const RATE = [ 'tax_rate_country', 'tax_rate_state', 'tax_rate', 'tax_rate_name', 'tax_rate_priority', 'tax_rate_compound', 'tax_rate_shipping', 'tax_rate_class' ];

	/** 一次最多先讀幾筆稅率；匯入幾千筆時不逐筆比。 */
	private const RATES_MAX = 200;

	/** @var array<int,array{created:bool,pairs:array<string,array{0:mixed,1:mixed}>}> */
	private static array $waiting = [];

	/** 看過的運送區域名稱：刪除的事件發生時，資料已經不在了。 @var array<int,string> */
	private static array $zones = [];

	/** 這個請求裡新增的區域。 @var array<int,bool> */
	private static array $born = [];

	/** 運送方式的標題，刪除前先留著。 @var array<int,string> */
	private static array $methods = [];

	/** 已經記過刪除的運送方式：同一次刪除會通知兩次。 @var array<int,bool> */
	private static array $gone = [];

	/** 修改前的運送類別。 @var array<int,\WP_Term> */
	private static array $terms = [];

	/** 動作開始前的稅率。 @var array<int,array<string,string>> */
	private static array $rates = [];

	/** 這個請求裡刪掉的稅率：WooCommerce 刪完之後有時還會再通知一次「更新」。 @var array<int,bool> */
	private static array $dropped = [];

	/** @var string[]|null 存檔前的稅別清單。 */
	private static ?array $classes = null;

	public static function register(): void {
		YSShopHook::on( 'woocommerce_before_shipping_zone_object_save', [ self::class, 'before_zone' ], PHP_INT_MAX );
		YSShopHook::on( 'woocommerce_after_shipping_zone_object_save', [ self::class, 'after_zone' ] );
		YSShopHook::on( 'woocommerce_shipping_zone_loaded', [ self::class, 'zone_loaded' ] );
		YSShopHook::on( 'woocommerce_delete_shipping_zone', [ self::class, 'zone_deleted' ] );
		YSShopHook::on( 'woocommerce_shipping_zone_method_added', [ self::class, 'method_added' ], 10, 3 );
		YSShopHook::on( 'delete_option', [ self::class, 'method_removing' ] );
		YSShopHook::on( 'woocommerce_shipping_zone_method_deleted', [ self::class, 'method_deleted' ], 10, 3 );
		YSShopHook::on( 'woocommerce_shipping_zone_method_status_toggled', [ self::class, 'method_toggled' ], 10, 4 );

		YSShopHook::on( 'created_product_shipping_class', [ self::class, 'class_created' ] );
		YSShopHook::on( 'edit_terms', [ self::class, 'class_editing' ], 10, 2 );
		YSShopHook::on( 'edited_product_shipping_class', [ self::class, 'class_edited' ] );
		YSShopHook::on( 'delete_product_shipping_class', [ self::class, 'class_deleted' ], 10, 3 );

		YSShopHook::on( 'wp_ajax_woocommerce_tax_rates_save_changes', [ self::class, 'rates_begin' ], 0 );
		YSShopHook::watch( 'rest_request_before_callbacks', [ self::class, 'rest_rates_begin' ], 0, 3 );
		YSShopHook::on( 'woocommerce_tax_rate_added', [ self::class, 'rate_added' ], 10, 2 );
		YSShopHook::on( 'woocommerce_tax_rate_updated', [ self::class, 'rate_updated' ], 10, 2 );
		YSShopHook::on( 'woocommerce_tax_rate_deleted', [ self::class, 'rate_deleted' ] );
		YSShopHook::on( 'shutdown', [ self::class, 'rates_end' ], -10 );
		// 稅別存在自己的資料表，沒有事件。
		YSShopHook::on( 'woocommerce_settings_save_tax', [ self::class, 'classes_begin' ], 0 );
		YSShopHook::on( 'woocommerce_settings_save_tax', [ self::class, 'classes_end' ], PHP_INT_MAX );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$waiting = [];
		self::$zones   = [];
		self::$born    = [];
		self::$methods = [];
		self::$gone    = [];
		self::$terms   = [];
		self::$rates   = [];
		self::$dropped = [];
		self::$classes = null;
	}

	// ------------------------------------------------------------------
	// 運送區域
	// ------------------------------------------------------------------

	/** @param mixed $zone */
	public static function before_zone( $zone ): void {
		if ( ! $zone instanceof \WC_Shipping_Zone ) {
			return;
		}
		$new     = null === $zone->get_id();
		$old     = $new ? [] : YSWoo::data( $zone );
		$changes = (array) $zone->get_changes();
		$pairs   = [];
		foreach ( [ 'zone_name', 'zone_order', 'zone_locations' ] as $field ) {
			if ( ! array_key_exists( $field, $changes ) ) {
				continue;
			}
			$pair = [ $old[ $field ] ?? null, $changes[ $field ] ];
			if ( 'zone_locations' === $field ) {
				$pair = [ $new ? null : self::locations( $pair[0] ), self::locations( $pair[1] ) ];
			}
			if ( ! YSHistoryDiff::same( $pair[0], $pair[1] ) ) {
				$pairs[ $field ] = $pair;
			}
		}
		self::$waiting[ spl_object_id( $zone ) ] = [
			'created' => $new,
			'pairs'   => $pairs,
		];
	}

	/** @param mixed $zone */
	public static function after_zone( $zone ): void {
		$key  = is_object( $zone ) ? spl_object_id( $zone ) : 0;
		$save = self::$waiting[ $key ] ?? null;
		unset( self::$waiting[ $key ] );
		if ( null === $save || ! $zone instanceof \WC_Shipping_Zone || null === $zone->get_id() ) {
			return;
		}
		$id                 = (int) $zone->get_id();
		$name               = (string) $zone->get_zone_name();
		self::$zones[ $id ] = $name;
		$created            = $save['created'] || isset( self::$born[ $id ] );
		if ( $created ) {
			self::$born[ $id ] = true;
			unset( $save['pairs']['zone_order'] );
			self::record( 'shipping_zone_created', 'shipping_zone', (string) $id, $name, [ 'zone_name' => [ null, $name ] ] + $save['pairs'] );
			return;
		}
		if ( [ 'zone_order' ] === array_keys( $save['pairs'] ) ) {
			// 拖曳排序會把每一個區域都存一次，合成一筆。
			self::record( 'shipping_zones_reordered', 'shipping_zone', '', '', null, 'info' );
			return;
		}
		if ( [] !== $save['pairs'] ) {
			self::record( 'shipping_zone_updated', 'shipping_zone', (string) $id, $name, $save['pairs'] );
		}
	}

	/** @param mixed $zone */
	public static function zone_loaded( $zone ): void {
		if ( $zone instanceof \WC_Shipping_Zone && null !== $zone->get_id() ) {
			self::$zones[ (int) $zone->get_id() ] = (string) $zone->get_zone_name( 'edit' );
		}
	}

	/** @param mixed $id */
	public static function zone_deleted( $id ): void {
		self::record( 'shipping_zone_deleted', 'shipping_zone', (string) (int) $id, YSShopText::titled( self::$zones[ (int) $id ] ?? '', '運送區域', (int) $id ), null, 'notice' );
	}

	/** @param mixed $locations */
	private static function locations( $locations ): string {
		$countries = function_exists( 'WC' ) && isset( WC()->countries ) ? WC()->countries : null;
		$out       = [];
		foreach ( is_array( $locations ) ? $locations : [] as $location ) {
			$code = (string) ( $location->code ?? '' );
			$type = (string) ( $location->type ?? '' );
			$name = $code;
			if ( null !== $countries && 'country' === $type ) {
				$name = (string) ( $countries->get_countries()[ $code ] ?? $code );
			} elseif ( null !== $countries && 'continent' === $type ) {
				$name = (string) ( $countries->get_continents()[ $code ]['name'] ?? $code );
			} elseif ( null !== $countries && 'state' === $type && str_contains( $code, ':' ) ) {
				[ $country, $state ] = explode( ':', $code, 2 );
				$states              = $countries->get_states( $country );
				$name                = is_array( $states ) ? (string) ( $states[ $state ] ?? $code ) : $code;
			} elseif ( 'postcode' === $type ) {
				$name = '郵遞區號 ' . $code;
			}
			$out[] = html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' );
		}
		return YSShopText::listing( $out, 20 );
	}

	// ------------------------------------------------------------------
	// 運送方式（內容的修改在設定那邊記）
	// ------------------------------------------------------------------

	/** @param mixed $instance_id @param mixed $type @param mixed $zone_id */
	public static function method_added( $instance_id, $type = '', $zone_id = 0 ): void {
		if ( YSShopScope::storefront() ) {
			return; // 不是要記的，就不建立那個運送方式。
		}
		$method = \WC_Shipping_Zones::get_shipping_method( (int) $instance_id );
		$label  = is_object( $method ) ? self::method_label( $method ) : (string) $type;
		self::record( 'shipping_method_added', 'shipping_method', (string) (int) $instance_id, $label, null, 'info', [ 'zone' => self::zone_name( (int) $zone_id ) ] );
	}

	/** 刪運送方式時會先刪它的設定，這時標題還讀得到。 @param mixed $option */
	public static function method_removing( $option ): void {
		if ( is_string( $option ) && str_starts_with( $option, 'woocommerce_' ) && 1 === preg_match( '/_(\d+)_settings$/D', $option, $m ) ) {
			$settings                      = get_option( $option );
			self::$methods[ (int) $m[1] ] = is_array( $settings ) && is_string( $settings['title'] ?? null ) ? $settings['title'] : '';
		}
	}

	/** @param mixed $instance_id @param mixed $type @param mixed $zone_id */
	public static function method_deleted( $instance_id, $type = '', $zone_id = 0 ): void {
		$id = (int) $instance_id;
		if ( isset( self::$gone[ $id ] ) ) {
			return;
		}
		self::$gone[ $id ] = true;
		$label             = self::$methods[ $id ] ?? '';
		self::record( 'shipping_method_deleted', 'shipping_method', (string) $id, '' !== $label ? $label : (string) $type, null, 'notice', [ 'zone' => self::zone_name( (int) $zone_id ) ] );
	}

	/** @param mixed $instance_id @param mixed $type @param mixed $zone_id @param mixed $enabled */
	public static function method_toggled( $instance_id, $type = '', $zone_id = 0, $enabled = 0 ): void {
		if ( YSShopScope::storefront() ) {
			return;
		}
		$method = \WC_Shipping_Zones::get_shipping_method( (int) $instance_id );
		$on     = in_array( $enabled, [ true, 1, '1', 'yes' ], true );
		self::record(
			'shipping_method_updated',
			'shipping_method',
			(string) (int) $instance_id,
			is_object( $method ) ? self::method_label( $method ) : (string) $type,
			[ 'enabled' => [ $on ? 'no' : 'yes', $on ? 'yes' : 'no' ] ],
			'info',
			[ 'zone' => self::zone_name( (int) $zone_id ) ]
		);
	}

	/** @param object $method */
	public static function method_label( $method ): string {
		$title = method_exists( $method, 'get_title' ) ? (string) $method->get_title() : '';
		$title = '' !== $title ? $title : ( method_exists( $method, 'get_method_title' ) ? (string) $method->get_method_title() : '' );
		return '運送方式：' . trim( wp_strip_all_tags( '' !== $title ? $title : (string) ( $method->id ?? '' ) ) );
	}

	private static function zone_name( int $id ): string {
		if ( ! isset( self::$zones[ $id ] ) ) {
			$zone               = \WC_Shipping_Zones::get_zone( $id );
			self::$zones[ $id ] = $zone instanceof \WC_Shipping_Zone ? (string) $zone->get_zone_name() : '';
		}
		return self::$zones[ $id ];
	}

	// ------------------------------------------------------------------
	// 運送類別
	// ------------------------------------------------------------------

	/** @param mixed $term_id */
	public static function class_created( $term_id ): void {
		$term = get_term( (int) $term_id, 'product_shipping_class' );
		self::shipping_class( 'shipping_class_created', (int) $term_id, $term, null );
	}

	/** @param mixed $term_id @param mixed $taxonomy */
	public static function class_editing( $term_id, $taxonomy = '' ): void {
		$term = 'product_shipping_class' === $taxonomy ? get_term( (int) $term_id, $taxonomy ) : null;
		if ( $term instanceof \WP_Term ) {
			self::$terms[ (int) $term_id ] = clone $term;
		}
	}

	/** @param mixed $term_id */
	public static function class_edited( $term_id ): void {
		$term = get_term( (int) $term_id, 'product_shipping_class' );
		$old  = self::$terms[ (int) $term_id ] ?? null;
		if ( ! $term instanceof \WP_Term || null === $old ) {
			return;
		}
		$changes = [];
		foreach ( [ 'name', 'slug', 'description' ] as $field ) {
			$changes[ $field ] = [ $old->$field, $term->$field ];
		}
		self::shipping_class( 'shipping_class_updated', (int) $term_id, $term, $changes );
	}

	/** @param mixed $term_id @param mixed $tt_id @param mixed $term */
	public static function class_deleted( $term_id, $tt_id = 0, $term = null ): void {
		self::shipping_class( 'shipping_class_deleted', (int) $term_id, $term, null, 'notice' );
	}

	/** @param mixed $term @param null|array<string,array{0:mixed,1:mixed}> $changes */
	private static function shipping_class( string $event, int $id, $term, ?array $changes, string $level = 'info' ): void {
		self::record( $event, 'shipping_class', (string) $id, YSShopText::titled( $term instanceof \WP_Term ? $term->name : '', '運送類別', $id ), $changes, $level );
	}

	// ------------------------------------------------------------------
	// 稅率
	// ------------------------------------------------------------------

	public static function rates_begin(): void {
		$changes = $_POST['changes'] ?? []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只取編號去讀舊值；沒通過 WooCommerce 的檢查就不會有差異
		if ( is_array( $changes ) && current_user_can( 'manage_woocommerce' ) ) {
			self::remember( array_filter( array_keys( $changes ), 'is_int' ) );
		}
	}

	/** @param mixed $response @param mixed $handler @param mixed $request */
	public static function rest_rates_begin( $response, $handler = null, $request = null ): void {
		if ( ! $request instanceof \WP_REST_Request || 'GET' === $request->get_method()
			|| 1 !== preg_match( '#^/wc/v\d+/taxes/(\d+|classes)(?:/|$)#D', strtolower( trim( (string) $request->get_route() ) ), $m ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( 'classes' === $m[1] ) {
			self::classes_begin();
		} else {
			self::remember( [ (int) $m[1] ] );
		}
	}

	/** @param int[] $ids */
	private static function remember( array $ids ): void {
		self::$rates += self::read( array_slice( $ids, 0, self::RATES_MAX ) );
	}

	/** @param int[] $ids @return array<int,array<string,string>> */
	private static function read( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( [] === $ids ) {
			return [];
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out   = [];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 要讀的就是目前存著的；$marks 只有 %d
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id IN ( {$marks} )", $ids ), ARRAY_A ) as $row ) {
			$out[ (int) $row['tax_rate_id'] ] = array_map( 'strval', array_intersect_key( $row, array_flip( self::RATE ) ) ) + [ 'postcode' => '', 'city' => '' ];
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT tax_rate_id, location_code, location_type FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id IN ( {$marks} ) ORDER BY location_id", $ids ), ARRAY_A ) as $row ) {
			$id   = (int) $row['tax_rate_id'];
			$type = (string) $row['location_type'];
			if ( isset( $out[ $id ][ $type ] ) ) {
				$out[ $id ][ $type ] .= ( '' !== $out[ $id ][ $type ] ? '、' : '' ) . $row['location_code'];
			}
		}
		// phpcs:enable
		return $out;
	}

	/** @param mixed $id @param mixed $rate */
	public static function rate_added( $id, $rate = [] ): void {
		if ( 'woocommerce_tax_rate_csv' === YSShopScope::request( 'import' ) ) {
			self::record( 'tax_rates_imported', 'tax_rate', '', '', null, 'notice' );
			return;
		}
		$rate    = is_array( $rate ) ? $rate : [];
		$changes = [];
		foreach ( [ 'tax_rate_name', 'tax_rate', 'tax_rate_country', 'tax_rate_class' ] as $field ) {
			if ( isset( $rate[ $field ] ) && '' !== (string) $rate[ $field ] ) {
				$changes[ $field ] = [ null, self::rate_value( $field, $rate[ $field ] ) ];
			}
		}
		self::record( 'tax_rate_created', 'tax_rate', (string) (int) $id, self::rate_label( (int) $id, $rate ), [] !== $changes ? $changes : null );
	}

	/** 動作開始前讀過舊值的，結束時一起比；沒讀過的（別的程式直接呼叫）只寫改了哪幾欄。 @param mixed $id @param mixed $rate */
	public static function rate_updated( $id, $rate = [] ): void {
		$id = (int) $id;
		if ( isset( self::$rates[ $id ] ) || isset( self::$dropped[ $id ] ) || ! is_array( $rate ) || [] === $rate ) {
			return;
		}
		YSHistory::record( self::row( 'tax_rate_updated', 'tax_rate', (string) $id, self::rate_label( $id, $rate ) ) + [ 'fields' => array_map( 'strval', array_keys( $rate ) ) ] );
	}

	/** @param mixed $id */
	public static function rate_deleted( $id ): void {
		$id   = (int) $id;
		$rate = self::$rates[ $id ] ?? [];
		unset( self::$rates[ $id ] );
		self::$dropped[ $id ] = true;
		self::record( 'tax_rate_deleted', 'tax_rate', (string) $id, self::rate_label( $id, $rate ), null, 'notice' );
	}

	/** 請求結束：跟動作開始前比。 */
	public static function rates_end(): void {
		self::classes_end();
		if ( [] === self::$rates ) {
			return;
		}
		$old         = self::$rates;
		self::$rates = [];
		foreach ( self::read( array_keys( $old ) ) as $id => $rate ) {
			$changes = [];
			foreach ( $rate as $field => $value ) {
				if ( ! YSHistoryDiff::same( $old[ $id ][ $field ] ?? '', $value ) ) {
					$changes[ $field ] = [ self::rate_value( $field, $old[ $id ][ $field ] ?? '' ), self::rate_value( $field, $value ) ];
				}
			}
			if ( [] !== $changes ) {
				self::record( 'tax_rate_updated', 'tax_rate', (string) $id, self::rate_label( $id, $rate ), $changes );
			}
		}
	}

	/** @param mixed $value */
	private static function rate_value( string $field, $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( 'tax_rate' === $field ) {
			return YSWoo::amount( $value ) . '%';
		}
		return $value;
	}

	/** @param array<string,mixed> $rate */
	private static function rate_label( int $id, array $rate ): string {
		$parts = array_filter(
			[
				(string) ( $rate['tax_rate_name'] ?? '' ),
				(string) ( $rate['tax_rate_country'] ?? '' ),
				isset( $rate['tax_rate'] ) && '' !== (string) $rate['tax_rate'] ? self::rate_value( 'tax_rate', $rate['tax_rate'] ) : '',
			],
			static fn( string $part ): bool => '' !== $part
		);
		return [] !== $parts ? '稅率：' . implode( ' ', $parts ) : '稅率 #' . $id;
	}

	public static function classes_begin(): void {
		self::$classes = \WC_Tax::get_tax_classes();
	}

	public static function classes_end(): void {
		if ( null === self::$classes ) {
			return;
		}
		$old           = self::$classes;
		self::$classes = null;
		$new           = \WC_Tax::get_tax_classes();
		if ( $old !== $new ) {
			self::record( 'settings_updated', 'settings', 'tax', 'WooCommerce 設定：稅金', [ 'tax_classes' => [ YSShopText::listing( $old, 30 ), YSShopText::listing( $new, 30 ) ] ] );
		}
	}

	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	private static function row( string $event, string $type, string $id, string $label ): array {
		return [
			'source'       => YSWoo::SOURCE,
			'event'        => $event,
			'object_type'  => $type,
			'object_id'    => $id,
			'object_label' => $label,
			'people'       => 'none',
		];
	}

	/**
	 * @param null|array<string,array{0:mixed,1:mixed}> $changes
	 * @param array<string,mixed>                       $args
	 */
	private static function record( string $event, string $type, string $id, string $label, ?array $changes, string $level = 'info', array $args = [] ): void {
		if ( YSShopScope::storefront() ) {
			return;
		}
		$row = self::row( $event, $type, $id, $label ) + [ 'level' => $level, 'args' => $args ];
		if ( null !== $changes ) {
			$row['changes'] = $changes;
		}
		YSHistory::record( $row );
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		$label = (string) ( $row['object_label'] ?? '' );
		$zone  = (string) YSShopText::arg( $row, 'zone' );
		switch ( $row['event'] ) {
			case 'shipping_class_created':
				return [ 'text' => '新增' . YSShopText::of( '運送類別', $label ) ];
			case 'shipping_class_deleted':
				return [ 'text' => '刪除' . YSShopText::of( '運送類別', $label ) ];
			case 'shipping_zone_updated':
			case 'shipping_class_updated':
			case 'tax_rate_updated':
				return self::edited( $row );
			case 'shipping_zone_created':
				return [ 'text' => '新增' . YSShopText::of( '運送區域', $label ) ] + self::edited( $row );
			case 'shipping_zone_deleted':
				return [ 'text' => '刪除' . YSShopText::of( '運送區域', $label ) ];
			case 'shipping_zones_reordered':
				return [ 'text' => '調整運送區域的順序' ];
			case 'shipping_method_added':
				return [ 'text' => '在' . YSShopText::of( '運送區域', $zone ) . ' 加了 ' . $label ];
			case 'shipping_method_deleted':
				return [ 'text' => '從' . YSShopText::of( '運送區域', $zone ) . ' 刪除 ' . $label ];
			case 'tax_rates_imported':
				return [ 'text' => '匯入 ' . max( 1, (int) ( $row['hits'] ?? 1 ) ) . ' 筆稅率' ];
			case 'tax_rate_created':
				return [ 'text' => '新增 ' . $label ] + self::edited( $row );
			case 'tax_rate_deleted':
				return [ 'text' => '刪除 ' . $label ];
		}
		return null;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private static function edited( array $row ): array {
		$names = [
			'zone_name'         => '區域名稱',
			'zone_order'        => '排列順序',
			'zone_locations'    => '適用地區',
			'name'              => '名稱',
			'slug'              => '代稱',
			'description'       => '說明',
			'tax_rate_country'  => '國家',
			'tax_rate_state'    => '州／縣市',
			'tax_rate'          => '稅率',
			'tax_rate_name'     => '稅名',
			'tax_rate_priority' => '優先順序',
			'tax_rate_compound' => '複合稅',
			'tax_rate_shipping' => '運費也課稅',
			'tax_rate_class'    => '稅別',
			'tax_rate_order'    => '排列順序',
			'postcode'          => '郵遞區號',
			'city'              => '城市',
		];
		return YSShopText::edited(
			$row,
			static fn( string $field ): string => $names[ $field ] ?? $field,
			static fn( string $field, $value ): string => in_array( $field, [ 'tax_rate_compound', 'tax_rate_shipping' ], true ) ? YSShopText::on_off( $value ) : YSShopText::plain( $value )
		);
	}
}
