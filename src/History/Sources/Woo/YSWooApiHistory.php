<?php
/**
 * WooCommerce 的 API 金鑰與 Webhook（v1.13.0）：拿到金鑰的人可以改訂單與商品，所以都算要注意的事。
 *
 * API 金鑰的新增、修改、撤銷沒有任何事件：動作開始前先看有哪些，請求結束時再比一次資料表。
 * 金鑰與密鑰的內容一律不讀、不存。Webhook 的網址只留主機名稱，後面常常帶著權杖。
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

final class YSWooApiHistory {

	private const WEBHOOK = [ 'name', 'status', 'topic', 'user_id', 'api_version' ];

	/** 動作開始前最大的金鑰編號；null＝這個請求沒有要動金鑰。 */
	private static ?int $last = null;

	/** 動作開始前的金鑰（沒有金鑰內容）。 @var array<int,array<string,string>> */
	private static array $keys = [];

	/** @var array<int,array{created:bool,pairs:array<string,array{0:mixed,1:mixed}>,fields:string[]}> */
	private static array $waiting = [];

	public static function register(): void {
		YSShopHook::on( 'wp_ajax_woocommerce_update_api_key', [ self::class, 'keys_begin' ], 0 );
		YSShopHook::on( 'admin_init', [ self::class, 'revoke_begin' ], 0 );
		YSShopHook::on( 'parse_request', [ self::class, 'grant_begin' ], -1 ); // WooCommerce 在 0 建金鑰。
		YSShopHook::on( 'shutdown', [ self::class, 'keys_end' ], -10 );
		foreach ( [ 'data', 'webhook' ] as $type ) {
			YSShopHook::on( 'woocommerce_before_' . $type . '_object_save', [ self::class, 'before_webhook' ], PHP_INT_MAX );
			YSShopHook::on( 'woocommerce_after_' . $type . '_object_save', [ self::class, 'after_webhook' ] );
		}
		YSShopHook::on( 'woocommerce_webhook_deleted', [ self::class, 'webhook_deleted' ], 10, 2 );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$last    = null;
		self::$keys    = [];
		self::$waiting = [];
	}

	// ------------------------------------------------------------------
	// API 金鑰
	// ------------------------------------------------------------------

	/** 「進階 › REST API」的新增與修改。 */
	public static function keys_begin(): void {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			self::remember( [ self::posted( 'key_id' ) ] );
		}
	}

	/** 撤銷：單筆是網址，批次是列表表單。 */
	public static function revoke_begin(): void {
		if ( 'wc-settings' !== YSShopScope::request( 'page' ) || 'keys' !== YSShopScope::request( 'section' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$one  = self::posted( 'revoke-key' );
		$many = $_REQUEST['key'] ?? []; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只取編號；真的撤銷由 WooCommerce 驗過
		if ( $one > 0 || ( is_array( $many ) && [] !== $many && in_array( 'revoke', [ YSShopScope::request( 'action' ), YSShopScope::request( 'action2' ) ], true ) ) ) {
			self::remember( $one > 0 ? [ $one ] : array_map( static fn( $id ): int => is_scalar( $id ) ? (int) $id : 0, (array) $many ) );
		}
	}

	/** 店家按「允許」讓外部服務連進來（/wc-auth/）：WooCommerce 會直接建一組金鑰給對方。 */
	public static function grant_begin(): void {
		$route = $GLOBALS['wp']->query_vars['wc-auth-route'] ?? '';
		if ( ( is_string( $route ) && '' !== $route ) || '' !== YSShopScope::request( 'wc-auth-route' ) ) {
			self::remember( [] );
		}
	}

	/** @param int[] $ids */
	private static function remember( array $ids ): void {
		global $wpdb;
		self::$last = (int) $wpdb->get_var( "SELECT MAX( key_id ) FROM {$wpdb->prefix}woocommerce_api_keys" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 要知道現在有哪些
		$ids        = array_values( array_filter( $ids ) );
		if ( [] !== $ids ) {
			self::$keys = self::read( 'key_id IN ( ' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ' )', $ids );
		}
	}

	/** @param int[] $values @return array<int,array<string,string>> 沒有金鑰欄位。 */
	private static function read( string $where, array $values ): array {
		global $wpdb;
		$out = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where 只有固定的欄位與 %d
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT key_id, user_id, description, permissions FROM {$wpdb->prefix}woocommerce_api_keys WHERE {$where} ORDER BY key_id LIMIT 100", $values ), ARRAY_A ) as $row ) {
			$out[ (int) $row['key_id'] ] = [
				'description' => (string) $row['description'],
				'permissions' => (string) $row['permissions'],
				'user_id'     => (string) $row['user_id'],
			];
		}
		return $out;
	}

	/** 請求結束：多了哪些、少了哪些、改了哪些。 */
	public static function keys_end(): void {
		if ( null === self::$last ) {
			return;
		}
		$last       = self::$last;
		$old        = self::$keys;
		self::$last = null;
		self::$keys = [];
		foreach ( self::read( 'key_id > %d', [ $last ] ) as $id => $key ) {
			self::key( 'api_key_created', $id, $key, [ 'permissions' => [ null, $key['permissions'] ], 'user_id' => [ null, self::owner( $key['user_id'] ) ] ] );
		}
		if ( [] === $old ) {
			return;
		}
		$now = self::read( 'key_id IN ( ' . implode( ',', array_fill( 0, count( $old ), '%d' ) ) . ' )', array_keys( $old ) );
		foreach ( $old as $id => $key ) {
			if ( ! isset( $now[ $id ] ) ) {
				self::key( 'api_key_revoked', $id, $key, null );
				continue;
			}
			$changes = [];
			foreach ( $key as $field => $value ) {
				if ( $value !== $now[ $id ][ $field ] ) {
					$changes[ $field ] = 'user_id' === $field ? [ self::owner( $value ), self::owner( $now[ $id ][ $field ] ) ] : [ $value, $now[ $id ][ $field ] ];
				}
			}
			if ( [] !== $changes ) {
				self::key( 'api_key_updated', $id, $now[ $id ], $changes );
			}
		}
	}

	/** @param array<string,string> $key @param null|array<string,array{0:mixed,1:mixed}> $changes */
	private static function key( string $event, int $id, array $key, ?array $changes ): void {
		$row = [
			'source'       => YSWoo::SOURCE,
			'event'        => $event,
			'level'        => 'warning',
			'object_type'  => 'api_key',
			'object_id'    => $id,
			'object_label' => 'API 金鑰：' . YSShopText::titled( $key['description'], '編號', $id ),
			'people'       => 'staff',
		];
		if ( null !== $changes ) {
			$row['changes'] = $changes;
		}
		YSHistory::record( $row );
	}

	private static function owner( string $user_id ): string {
		$user = get_userdata( (int) $user_id );
		return $user instanceof \WP_User ? (string) $user->user_login : '#' . (int) $user_id;
	}

	private static function posted( string $name ): int {
		$value = $_REQUEST[ $name ] ?? 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 轉成數字
		return is_scalar( $value ) ? absint( $value ) : 0;
	}

	// ------------------------------------------------------------------
	// Webhook
	// ------------------------------------------------------------------

	/** @param mixed $webhook */
	public static function before_webhook( $webhook ): void {
		if ( ! $webhook instanceof \WC_Webhook ) {
			return;
		}
		$new    = (int) $webhook->get_id() < 1;
		$old    = $new ? [] : YSWoo::data( $webhook );
		$pairs  = [];
		$fields = [];
		foreach ( (array) $webhook->get_changes() as $field => $value ) {
			$before = $old[ $field ] ?? null;
			if ( YSHistoryDiff::same( $before, $value ) ) {
				continue;
			}
			if ( 'secret' === $field ) {
				$fields[] = 'secret';
			} elseif ( 'delivery_url' === $field ) {
				$pair = [ self::host( $before ), self::host( $value ) ];
				if ( $pair[0] === $pair[1] ) {
					$fields[] = 'delivery_url';
				} else {
					$pairs['delivery_url'] = $pair;
				}
			} elseif ( in_array( $field, self::WEBHOOK, true ) ) {
				$pairs[ $field ] = 'user_id' === $field ? [ (int) $before > 0 ? self::owner( (string) $before ) : null, self::owner( (string) $value ) ] : [ $before, $value ];
			}
		}
		self::$waiting[ spl_object_id( $webhook ) ] = [
			'created' => $new,
			'pairs'   => $pairs,
			'fields'  => $fields,
		];
	}

	/** @param mixed $webhook */
	public static function after_webhook( $webhook ): void {
		if ( ! $webhook instanceof \WC_Webhook ) {
			return;
		}
		$save = self::$waiting[ spl_object_id( $webhook ) ] ?? null;
		unset( self::$waiting[ spl_object_id( $webhook ) ] );
		if ( null !== $save && ( [] !== $save['pairs'] || [] !== $save['fields'] ) ) {
			self::webhook( $save['created'] ? 'webhook_created' : 'webhook_updated', $webhook, $save['pairs'], $save['created'] ? [] : $save['fields'] );
		}
	}

	/** @param mixed $id @param mixed $webhook */
	public static function webhook_deleted( $id, $webhook = null ): void {
		if ( $webhook instanceof \WC_Webhook ) {
			self::webhook( 'webhook_deleted', $webhook, null, [], (int) $id );
		}
	}

	/**
	 * @param null|array<string,array{0:mixed,1:mixed}> $pairs
	 * @param string[]                                  $fields
	 */
	private static function webhook( string $event, \WC_Webhook $webhook, ?array $pairs, array $fields = [], int $id = 0 ): void {
		$id  = $id > 0 ? $id : (int) $webhook->get_id();
		$row = [
			'source'       => YSWoo::SOURCE,
			'event'        => $event,
			'level'        => 'notice',
			'object_type'  => 'webhook',
			'object_id'    => $id,
			'object_label' => 'Webhook：' . YSShopText::titled( (string) $webhook->get_name( 'edit' ), '編號', $id ),
			'people'       => 'staff',
		];
		if ( null !== $pairs ) {
			$row['changes'] = $pairs;
			$row['fields']  = $fields;
		}
		// 連續送失敗時 WooCommerce 會自己停用，可能剛好在顧客結帳的那個請求裡。
		if ( YSShopScope::storefront() ) {
			$row['actor'] = 'system';
		}
		YSHistory::record( $row );
	}

	/** @param mixed $url */
	private static function host( $url ): string {
		$host = is_string( $url ) && '' !== $url ? wp_parse_url( $url, PHP_URL_HOST ) : '';
		return is_string( $host ) ? $host : '';
	}

	/** @param array<string,mixed> $row @return null|array<string,mixed> */
	public static function describe( array $row ): ?array {
		$label = (string) ( $row['object_label'] ?? '' );
		$names = [
			'api_key_created' => '新增 ',
			'api_key_revoked' => '撤銷 ',
			'webhook_created' => '新增 ',
			'webhook_deleted' => '刪除 ',
		];
		if ( ! isset( $names[ $row['event'] ] ) && ! in_array( $row['event'], [ 'api_key_updated', 'webhook_updated' ], true ) ) {
			return null;
		}
		$titles = [
			'description'  => '說明',
			'permissions'  => '權限',
			'user_id'      => '使用者',
			'name'         => '名稱',
			'status'       => '狀態',
			'topic'        => '主題',
			'delivery_url' => '傳送網址',
			'secret'       => '密鑰',
			'api_version'  => 'API 版本',
		];
		$words  = [
			'read'       => '讀取',
			'write'      => '寫入',
			'read_write' => '讀取／寫入',
			'active'     => '啟用',
			'paused'     => '暫停',
			'disabled'   => '停用',
		];
		$edited = YSShopText::edited(
			$row,
			static fn( string $field ): string => $titles[ $field ] ?? $field,
			static function ( string $field, $value ) use ( $words ): string {
				$text = YSShopText::plain( $value );
				return in_array( $field, [ 'permissions', 'status' ], true ) ? ( $words[ $text ] ?? $text ) : $text;
			}
		);
		if ( isset( $names[ $row['event'] ] ) ) {
			$edited['text'] = $names[ $row['event'] ] . $label;
		}
		return $edited;
	}
}
