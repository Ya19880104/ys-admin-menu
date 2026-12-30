<?php
/**
 * YS CART 的商品與設定（v1.13.0）：有 hook 的部分，以及存在 WordPress 設定裡、看得到前後值的那幾個。
 *
 * YS CART 大部分的商店設定存在自己的資料表，改了沒有對外通知；那些由 YSCartRequestHistory 記「誰在哪一頁送出儲存」。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\WordPress\YSHooks;
use YangSheep\AdminMenu\History\YSHistoryDiff;

defined( 'ABSPATH' ) || exit;

final class YSCartStoreHistory {

	/** 存在 WordPress 設定裡、店家自己改得到的。其他 ys_ec_ 開頭的是內部狀態。 */
	private const SETTINGS = '/^ys_ec_(?:invoice_settings|amego_enabled|amego_settings|print_settings|rate_limit_config|rate_limit_enabled|whitelabel_\w+|coupon_center_enabled|admin_enable_new_menu|admin_theme_config)$/D';

	/** 內容是一大包清單，前後值看不懂，只記有改。 */
	private const LISTS = '/^ys_ec_(?:donate_codes|\w+_prompt_templates)$/D';

	private const LICENSE = 'ys_ec_access_state';

	/** 這個請求改到的設定。 @var array<string,array{0:mixed,1:mixed}> */
	private static array $changes = [];

	/** 這個請求只知道有改的設定。 @var string[] */
	private static array $names = [];

	public static function register(): void {
		YSShopHook::on( 'ys_ec_product_admin_saved', [ self::class, 'product_saved' ], 10, 3 );
		YSShopHook::on( 'ys_ec_product_auto_published', [ self::class, 'published' ] );
		YSShopHook::on( 'ys_ec_product_auto_unpublished', [ self::class, 'unpublished' ] );
		YSShopHook::on( 'updated_option', [ self::class, 'option_changed' ], 10, 3 );
		YSShopHook::on(
			'added_option',
			static function ( $name, $value = null ): void {
				self::option_changed( $name, null, $value );
			},
			10,
			2
		);
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$changes = [];
		self::$names   = [];
	}

	/** 商品頁存好之後才會通知，但沒有說改了哪些欄位。 @param mixed $id @param mixed $data @param mixed $is_update */
	public static function product_saved( $id, $data = [], $is_update = true ): void {
		$id = (int) $id;
		YSCart::remember( 'product', $id, is_array( $data ) && is_scalar( $data['title'] ?? null ) ? (string) $data['title'] : '' );
		YSCart::hold( 'product|' . $id, YSCart::event( $is_update ? 'product_updated' : 'product_created', 'product', $id ) );
	}

	/** @param mixed $id */
	public static function published( $id ): void {
		YSCart::hold( 'product|' . (int) $id, YSCart::event( 'product_published', 'product', (int) $id ) );
	}

	/** @param mixed $id */
	public static function unpublished( $id ): void {
		YSCart::hold( 'product|' . (int) $id, YSCart::event( 'product_unpublished', 'product', (int) $id ) );
	}

	/** @param mixed $name @param mixed $old @param mixed $new */
	public static function option_changed( $name, $old = null, $new = null ): void {
		$name = (string) $name;
		if ( ! str_starts_with( $name, 'ys_ec_' ) || YSShopScope::storefront() ) {
			return;
		}
		if ( self::LICENSE === $name ) {
			self::license( is_array( $old ) ? $old : [], is_array( $new ) ? $new : [] );
			return;
		}
		$short = substr( $name, 6 );
		if ( 1 === preg_match( self::LISTS, $name ) ) {
			self::$names[] = $short;
		} elseif ( 1 === preg_match( self::SETTINGS, $name ) ) {
			// 第一次存的時候舊值是整包沒有：不要把每個預設值都寫成「有改」。
			$changes = null === $old && is_array( $new ) ? [] : YSHistoryDiff::fields( [ $short => $old ], [ $short => $new ] );
			foreach ( $changes as $field => $pair ) {
				self::$changes[ $field ] = isset( self::$changes[ $field ] ) ? [ self::$changes[ $field ][0], $pair[1] ] : $pair;
			}
			if ( [] === $changes ) {
				self::$names[] = $short;
			}
		}
	}

	/** 授權狀態每天都會重新確認一次，真的變了才記。 @param array<string,mixed> $old @param array<string,mixed> $new */
	private static function license( array $old, array $new ): void {
		$status = static fn( array $state ): string => (string) ( $state['status'] ?? '' ) ?: 'unconfigured'; // 沒有存過＝未授權
		$pair   = [ $status( $old ), $status( $new ) ];
		if ( $pair[0] !== $pair[1] ) {
			YSCart::hold(
				'license|0',
				[
					'source'      => YSCart::SOURCE,
					'event'       => 'license_status_changed',
					'level'       => 'active' === $pair[1] ? 'notice' : 'warning',
					'object_type' => YSCart::PREFIX . 'page',
					'object_id'   => 'ys-cart-license',
					'people'      => 'none',
					'changes'     => [ 'status' => $pair ],
				] + self::by()
			);
		}
	}

	/** 有人只是打開頁面時變了的，是 YS CART 自己改的（第一次進後台放進預設值、順便確認授權），不算在打開頁面的人頭上。 @return array<string,string> */
	public static function by(): array {
		return YSHooks::is_just_viewing() ? [ 'actor' => 'system' ] : [];
	}

	/**
	 * 這個請求改到的設定，拿走就清空。
	 *
	 * @return array{changes:array<string,array{0:mixed,1:mixed}>,fields:string[]}
	 */
	public static function take(): array {
		$out = [
			'changes' => self::$changes,
			'fields'  => array_values( array_unique( self::$names ) ),
		];
		self::reset();
		return $out;
	}
}
