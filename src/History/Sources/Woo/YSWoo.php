<?php
/**
 * WooCommerce 來源共用的小工具（v1.13.0）：讀物件的舊值、金額與狀態的文字、地址欄位名稱。
 *
 * @package YangSheep\AdminMenu\History\Sources\Woo
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Woo;

defined( 'ABSPATH' ) || exit;

final class YSWoo {

	public const SOURCE = 'woocommerce';

	/** 顧客地址的欄位名稱。 */
	private const ADDRESS = [
		'first_name' => '名字',
		'last_name'  => '姓氏',
		'company'    => '公司',
		'address_1'  => '地址',
		'address_2'  => '地址第二行',
		'city'       => '城市',
		'state'      => '縣市／州',
		'postcode'   => '郵遞區號',
		'country'    => '國家',
		'email'      => 'Email',
		'phone'      => '電話',
	];

	/**
	 * 物件目前存在資料庫裡的值（還沒存的修改不在裡面）。
	 *
	 * 不用 get_data()：訂單的 get_data() 會順便把品項、運費、稅全部讀出來，每存一次多查好幾次資料庫，
	 * 結帳時會變慢。
	 *
	 * @param object $thing WC_Data 的任何一種。
	 * @return array<string,mixed>
	 */
	public static function data( $thing ): array {
		static $read = null;
		if ( null === $read ) {
			$read = \Closure::bind(
				static function ( $thing ) {
					return $thing->data;
				},
				null,
				\WC_Data::class
			);
		}
		$data = $thing instanceof \WC_Data ? $read( $thing ) : [];
		return is_array( $data ) ? $data : [];
	}

	/**
	 * 這些修改是不是已經寫進去了。
	 *
	 * 有的外掛在訂單、商品存到一半時（資料已經寫好，但「存完」的事件還沒觸發）又把同一個物件存一次。
	 * 這時外面那一次要先記，不然會被裡面這次蓋掉；如果是上一次存失敗留下來的，就不能記。
	 *
	 * @param object              $thing   WC_Data。
	 * @param array<string,mixed> $changes 上一次要存的修改。
	 */
	public static function saved( $thing, array $changes ): bool {
		$data = self::data( $thing );
		foreach ( $changes as $field => $value ) {
			if ( ! array_key_exists( $field, $data ) || $data[ $field ] != $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 日期是物件，比內容
				return false;
			}
		}
		return true;
	}

	/** 金額：去掉多餘的零，1200.00 → 1200。 @param mixed $value */
	public static function amount( $value ): string {
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return '0';
		}
		$text = (string) $value;
		return is_numeric( $text ) && str_contains( $text, '.' ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;
	}

	public static function order_status( string $status ): string {
		return '' !== $status && function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $status ) : $status;
	}

	/** billing.phone → 帳單電話；不認得的照原樣。 */
	public static function address_field( string $field ): string {
		if ( 1 === preg_match( '/^(billing|shipping)[._](.+)$/D', $field, $m ) ) {
			return ( 'billing' === $m[1] ? '帳單' : '收件' ) . ( self::ADDRESS[ $m[2] ] ?? ' ' . $m[2] );
		}
		return $field;
	}
}
