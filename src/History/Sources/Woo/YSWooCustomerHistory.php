<?php
/**
 * WooCommerce 顧客的帳單與收件資料（v1.13.0）。
 *
 * 存在使用者的中繼資料裡，後台的使用者頁、WooCommerce 的 API、顧客自己的「我的帳號」最後都寫到同一個地方，
 * 所以從那裡接。只記哪幾欄變了，內容一個字都不存。結帳時 WooCommerce 會順手更新一次，那不是有人在改資料，不記。
 *
 * @package YangSheep\AdminMenu\History\Sources\Woo
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Woo;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;
use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSWooCustomerHistory {

	/** 這個請求裡新增的帳號：第一次填資料算在新增帳號裡。 @var array<int,bool> */
	private static array $born = [];

	public static function register(): void {
		YSShopHook::on( 'user_register', [ self::class, 'registered' ], 0 );
		YSShopHook::on( 'update_user_meta', [ self::class, 'meta_update' ], 10, 4 );
		YSShopHook::on( 'add_user_meta', [ self::class, 'meta_add' ], 10, 3 );
		YSShopHook::on( 'delete_user_meta', [ self::class, 'meta_delete' ], 10, 3 );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$born = [];
	}

	/** @param mixed $user_id */
	public static function registered( $user_id ): void {
		self::$born[ (int) $user_id ] = true;
	}

	/** @param mixed $meta_id @param mixed $user_id @param mixed $key */
	public static function meta_update( $meta_id, $user_id = 0, $key = '' ): void {
		self::changed( $user_id, $key );
	}

	/** @param mixed $user_id @param mixed $key @param mixed $value */
	public static function meta_add( $user_id, $key = '', $value = '' ): void {
		if ( '' !== $value && null !== $value && false !== $value ) {
			self::changed( $user_id, $key ); // 打開使用者頁按儲存，沒填的欄位也會各存一個空的。
		}
	}

	/** @param mixed $meta_ids @param mixed $user_id @param mixed $key */
	public static function meta_delete( $meta_ids, $user_id = 0, $key = '' ): void {
		self::changed( $user_id, $key );
	}

	/** @param mixed $user_id @param mixed $key */
	private static function changed( $user_id, $key ): void {
		if ( ! is_string( $key ) || 1 !== preg_match( '/^(billing|shipping)_([a-z0-9_]{2,40})$/D', $key, $m ) || 'method' === $m[2] ) {
			return;
		}
		$user_id = (int) $user_id;
		if ( $user_id < 1 || isset( self::$born[ $user_id ] ) || YSShopScope::background()
			|| ( YSShopScope::storefront() && ! YSShopScope::called_from( [ 'save_address', 'save_account_details' ] ) ) ) {
			return;
		}
		YSHistory::record(
			[
				'source'       => YSWoo::SOURCE,
				'event'        => 'customer_updated',
				'object_type'  => 'customer',
				'object_id'    => $user_id,
				'object_label' => '顧客 #' . $user_id,
				'fields'       => [ $m[1] . '.' . $m[2] ],
				'people'       => 'customer',
			]
		);
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		if ( 'customer_updated' !== $row['event'] ) {
			return null;
		}
		$edited = YSShopText::edited( $row, [ YSWoo::class, 'address_field' ], static fn( string $field, $value ): string => YSShopText::plain( $value ) );
		$label  = (string) ( $row['object_label'] ?? '' );
		if ( '' !== $label && (int) ( $row['actor_id'] ?? 0 ) !== (int) $row['object_id'] ) {
			$edited['text'] = '替' . $label . ' ' . $edited['text']; // 不是顧客自己改的
		}
		return $edited;
	}
}
