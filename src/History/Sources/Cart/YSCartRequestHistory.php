<?php
/**
 * YS CART 沒有對外通知的操作（v1.13.0）：從後台送出的表單與 REST 請求，知道誰在哪一頁做了什麼。
 *
 * 現在的 YS CART 改分類、優惠券、折扣、商店設定時沒有 hook，這裡只能補「有人按了儲存」，沒有前後值。
 * 表單看不到最後有沒有存成，所以寫「送出」，不寫「已修改」；REST 看得到結果，失敗的不記。
 *
 * 同一個請求裡有說得更清楚的（原本的 hook、較新的 YS CART 的通用通知）時，這一筆不寫。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopText;

defined( 'ABSPATH' ) || exit;

final class YSCartRequestHistory {

	/** 這個請求送出的那一件事。 @var null|array<string,mixed> */
	private static ?array $event = null;

	/** 送出「新增」的那一刻，這種對象最大的編號。 @var null|array{0:string,1:int} */
	private static ?array $newest = null;

	/** 送出「刪除」的那一個。 @var null|array{0:string,1:int} */
	private static ?array $leaving = null;

	/** 送出後被擋下來了：驗證碼不對、沒有權限。 */
	private static bool $failed = false;

	public static function register(): void {
		// 0：YS CART 的處理程式有的掛在 admin_init，做完就轉頁結束；刪除前也要先知道名稱。
		YSShopHook::on( 'admin_init', [ self::class, 'form_sent' ], 0, 0 );
		YSShopHook::watch( 'rest_request_after_callbacks', [ self::class, 'rest_done' ], PHP_INT_MAX, 3 );
		YSShopHook::on( 'wp_verify_nonce_failed', [ self::class, 'nonce_failed' ], 10, 2 );
		YSShopHook::watch(
			'wp_die_handler',
			static function (): void {
				self::$failed = true;
			}
		);
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$event   = null;
		self::$newest  = null;
		self::$leaving = null;
		self::$failed  = false;
	}

	/** @param mixed $nonce @param mixed $action */
	public static function nonce_failed( $nonce, $action = '' ): void {
		if ( is_string( $action ) && 1 === preg_match( '/^_?ys_(?:ec|cart)/', $action ) ) {
			self::$failed = true;
		}
	}

	/** 後台表單，或帶著驗證碼的連結（刪除、複製…）。 */
	public static function form_sent(): void {
		$page = YSShopScope::request( 'page' );
		if ( '' === $page && str_starts_with( YSShopScope::request( 'action' ), 'ys_ec_' ) && ! wp_doing_ajax() && YSShopScope::staff() ) {
			self::$event = self::admin_post( YSShopScope::request( 'action' ) );
			return;
		}
		if ( 1 !== preg_match( '/^ys-(?:ec|cart)-/', $page ) || wp_doing_ajax() || ! YSShopScope::staff() ) {
			return;
		}
		self::$event = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? self::posted( $page ) : self::linked( $page );
	}

	/** 送到 admin-post.php 的，網址沒有頁面。 @return null|array<string,mixed> */
	private static function admin_post( string $action ): ?array {
		if ( 'ys_ec_gateway_log_download' === $action ) {
			return self::say( 'data_exported', '下載金流記錄檔', [ 'level' => 'notice' ] );
		}
		$did = 'ys_ec_order_link_action' === $action ? YSCartRequests::ORDER_LINKS[ self::field( 'operation' ) ] ?? '' : '';
		return '' !== $did ? self::about( 'order_updated', 'order', self::number( 'order_id' ), $did ) : null;
	}

	/** @return null|array<string,mixed> */
	private static function posted( string $page ): ?array {
		switch ( $page ) {
			case 'ys-ec-orders':
				if ( str_starts_with( self::field( 'bulk_action' ), 'export' ) ) {
					return self::say( 'data_exported', '匯出訂單', [ 'level' => 'notice' ] );
				}
				foreach ( YSCartRequests::ORDER_FORMS as $field => $did ) {
					if ( self::number( $field ) > 0 ) {
						return self::about( 'order_updated', 'order', self::number( $field ), $did );
					}
				}
				return null;
			case 'ys-ec-subscriptions':
				$did = YSCartRequests::SUBSCRIPTION_FORMS[ self::field( 'ys_ec_sub_action' ) ] ?? '';
				return '' !== $did ? self::about( 'subscription_updated', 'subscription', self::number( 'subscription_id' ), $did ) : null;
			case 'ys-ec-members':
				$form = YSCartRequests::MEMBER_FORMS[ self::field( 'ys_ec_member_action' ) ] ?? null;
				if ( null === $form ) {
					return null;
				}
				return self::about( $form[0], 'customer', self::number( 'customer_id' ), $form[1], 'customer_updated' === $form[0] ? 'info' : 'notice' );
			case 'ys-ec-credits':
				return self::has( 'ys_ec_import_credits' ) ? self::say( 'data_imported', '匯入購物金', [ 'level' => 'notice' ] ) : null;
			case 'ys-ec-import-export':
				if ( self::has( 'ys_ec_import_execute' ) ) {
					return self::has( 'dry_run' ) ? null : self::say( 'data_imported', '匯入商品', [ 'level' => 'notice' ] );
				}
				return self::has( 'export_entity' ) ? self::say( 'data_exported', '匯出' . ( YSCartRequests::ENTITIES[ self::field( 'export_entity' ) ] ?? '資料' ), [ 'level' => 'notice' ] ) : null;
			case 'ys-ec-logs':
				return self::has( 'cleanup_logs' ) || self::has( 'ys_ec_debuglog_op' ) ? self::say( 'tool_run', '清除系統日誌', [ 'level' => 'notice' ] ) : null;
			case 'ys-cart-license':
				return self::say( 'license_updated', '儲存 YS CART 授權', [ 'level' => 'notice' ] );
			case 'ys-cart-permissions':
				return self::say( 'permission_updated', '儲存選單與權限', [ 'level' => 'warning' ] );
		}
		if ( isset( YSCartRequests::OBJECT_PAGES[ $page ] ) ) {
			return self::object_form( $page );
		}
		return self::settings_form( $page );
	}

	/** 改一種對象的頁面：批次操作、清單上的開關、編輯表單。 @return null|array<string,mixed> */
	private static function object_form( string $page ): ?array {
		[ $kind, $id_field, $name_field ] = YSCartRequests::OBJECT_PAGES[ $page ];
		if ( 'credit_campaign' === $kind && ! in_array( self::field( 'trigger' ), [ '', 'paid' ], true ) ) {
			[ $kind, $id_field ] = [ 'credit_rule', 'rule_id' ]; // 同一頁列了兩種活動，存在不同的資料表
		}
		foreach ( array_keys( $_POST ) as $field ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 只看送出了哪一種表單，寫入由 YS CART 驗過
			$field = (string) $field;
			if ( str_ends_with( $field, '_bulk_action' ) && '' !== self::field( $field ) ) {
				$action = self::field( $field );
				return self::many( $kind, 'delete' === $action ? 'deleted' : 'updated', '批次' . ( YSCartRequests::BULK[ $action ] ?? '修改' ), $id_field . 's' );
			}
			if ( str_ends_with( $field, '_switch' ) ) {
				return self::say( 'settings_updated', '儲存', [ 'object_type' => YSCart::PREFIX . 'page', 'object_id' => $page, 'object_label' => YSCart::KINDS[ $kind ][0] . '的開關' ] );
			}
		}
		if ( 'product' === $kind ) {
			return null; // 商品存好了 YS CART 會通知；沒有通知就是沒存成
		}
		$id = self::number( $id_field );
		if ( $id < 1 ) {
			$id = self::number( 'id' );
		}
		if ( $id > 0 ) {
			return self::about( $kind . '_updated', $kind, $id, '儲存' );
		}
		self::$newest = [ $kind, YSCart::newest( $kind ) ];
		return self::say(
			$kind . '_created',
			'新增',
			[
				'object_type'  => YSCart::PREFIX . $kind,
				'object_label' => YSShopText::titled( self::words( $name_field ), YSCart::KINDS[ $kind ][0], 0 ),
			]
		);
	}

	/** 清單上的連結：網址帶驗證碼。 @return null|array<string,mixed> */
	private static function linked( string $page ): ?array {
		if ( ! isset( $_GET['_wpnonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有帶，由 YS CART 驗
			return null;
		}
		$level = [ 'level' => 'notice' ];
		if ( 'ys-ec-members' === $page && 'csv' === YSShopScope::request( 'ys_ec_member_export' ) ) {
			return self::say( 'data_exported', '匯出會員', $level );
		}
		if ( 'ys-ec-credits' === $page && '' !== YSShopScope::request( 'ys_ec_export_credits' ) ) {
			return self::say( 'data_exported', '匯出購物金', $level );
		}
		if ( 'ys-ec-import-export' === $page && '' !== YSShopScope::request( 'download_job' ) ) {
			return self::say( 'data_exported', '下載匯出的檔案', $level );
		}
		$link = YSCartRequests::LINKS[ YSShopScope::request( 'action' ) ] ?? null;
		if ( null === $link || ! isset( YSCartRequests::OBJECT_PAGES[ $page ] ) ) {
			return null;
		}
		$kind = YSCartRequests::OBJECT_PAGES[ $page ][0];
		if ( 'credit_campaign' === $kind && 'rule' === YSShopScope::request( 'source' ) ) {
			$kind = 'credit_rule';
		}
		$id  = (int) YSShopScope::request( 'id' );
		$did = $link[1];
		if ( $id < 1 ) {
			return self::say( $kind . '_' . $link[0], $did . YSCart::KINDS[ $kind ][0], [ 'object_type' => YSCart::PREFIX . $kind ] + $level );
		}
		if ( 'created' === $link[0] ) {
			self::$newest = [ $kind, YSCart::newest( $kind ) ];
		} elseif ( 'deleted' === $link[0] ) {
			self::$leaving = [ $kind, $id ];
		}
		// 商品的「刪除」是先移到垃圾桶。
		$what = 'product' === $kind && 'delete' === YSShopScope::request( 'action' ) ? 'trashed' : $link[0];
		return self::about( $kind . '_' . $what, $kind, $id, 'trashed' === $what ? '移到垃圾桶' : $did, in_array( $what, [ 'deleted', 'trashed' ], true ) ? 'notice' : 'info' );
	}

	/** 設定頁。 @return null|array<string,mixed> */
	private static function settings_form( string $page ): ?array {
		if ( self::has( 'ys_ec_debuglog_op' ) ) {
			return self::say( 'tool_run', '刪除除錯記錄檔', [ 'level' => 'notice' ] );
		}
		if ( ! isset( YSCartRequests::MONEY_PAGES[ $page ] ) && ! isset( YSCartRequests::SETTING_PAGES[ $page ] ) ) {
			return null; // 不認得的頁面不猜
		}
		return self::settings( '儲存' );
	}

	/** 目前這一頁設定的事件，還沒說改了什麼。 @return array<string,mixed> */
	public static function settings( string $did, string $level = '' ): array {
		[ $place, $label, $money ] = self::place();
		$level                     = '' !== $level ? $level : ( $money ? 'notice' : 'info' );
		return self::say( $money ? 'gateway_updated' : 'settings_updated', $did, [ 'object_type' => YSCart::PREFIX . 'page', 'object_id' => $place, 'object_label' => '' !== $label ? $label : 'YS CART 設定', 'level' => $level ] );
	}

	/**
	 * 現在是哪一頁設定。後台頁面用 REST 存檔時，看是從哪一頁送出來的。
	 *
	 * @return array{0:string,1:string,2:bool} 編號（頁面／分頁）、名稱、是不是金流物流發票；不是設定頁時前兩個是空的。
	 */
	public static function place(): array {
		$page = YSShopScope::request( 'page' );
		$tab  = '';
		foreach ( [ 'ys_ec_tab', 'ys_ec_shipping_tab', 'ys_ec_payuni_tab', 'tab' ] as $field ) {
			$tab = '' !== $tab ? $tab : YSShopScope::request( $field );
		}
		$email = YSShopScope::request( 'toggle_email_key' );
		$email = '' !== $email ? $email : YSShopScope::request( 'email_key' );
		if ( '' === $page ) {
			$from = [];
			wp_parse_str( (string) wp_parse_url( (string) wp_get_raw_referer(), PHP_URL_QUERY ), $from );
			$page = is_string( $from['page'] ?? null ) ? sanitize_key( $from['page'] ) : '';
			$tab  = is_string( $from['tab'] ?? null ) ? sanitize_key( $from['tab'] ) : '';
		}
		$money = isset( YSCartRequests::MONEY_PAGES[ $page ] );
		$label = YSCartRequests::MONEY_PAGES[ $page ] ?? YSCartRequests::SETTING_PAGES[ $page ] ?? '';
		if ( '' === $label ) {
			return [ '', '', false ];
		}
		if ( 'ys-ec-emails' === $page && '' !== $email ) {
			$name = YSCart::look_up( 'email_templates', 'label', 'email_key', $email );
			return [ $page . '/' . $email, $label . '：' . ( '' !== $name ? $name : $email ), false ];
		}
		return isset( YSCartRequests::TABS[ $tab ] ) ? [ $page . '/' . $tab, $label . '：' . YSCartRequests::TABS[ $tab ], $money ] : [ $page, $label, $money ];
	}

	/**
	 * 新增與刪除做完了看得出結果：多了一個就是新增成功，寫清楚是哪一個；沒有多就是沒新增，不記。
	 *
	 * @param array<string,mixed> $event
	 * @return null|array<string,mixed>
	 */
	private static function checked( array $event ): ?array {
		if ( null !== self::$newest ) {
			[ $kind, $before ] = self::$newest;
			$id                = YSCart::newest( $kind );
			if ( $id <= $before ) {
				return null;
			}
			$event['object_id']    = (string) $id;
			$event['object_label'] = YSCart::label( $kind, $id );
			unset( $event['args']['sent'] );
		} elseif ( null !== self::$leaving && '' === YSCart::look_up( YSCart::KINDS[ self::$leaving[0] ][1], 'id', 'id', self::$leaving[1] ) ) {
			unset( $event['args']['sent'] );
		}
		return $event;
	}

	/** 後台頁面用 REST 做的事，做完了才來這裡。 @param mixed $response @param mixed $handler @param mixed $request */
	public static function rest_done( $response, $handler = null, $request = null ): void {
		if ( ! $request instanceof \WP_REST_Request || in_array( $request->get_method(), [ 'GET', 'HEAD', 'OPTIONS' ], true ) ) {
			return;
		}
		$sent = trim( $request->get_route() );
		$path = strtolower( $sent ); // WordPress 對網址不分大小寫
		if ( ! str_starts_with( $path, YSCartRequests::REST ) || ! YSShopScope::staff() || ! self::is_done( $response ) ) {
			return;
		}
		$path = substr( $path, strlen( YSCartRequests::REST ) );
		$id   = 1 === preg_match( '~^[a-z-]+/(\d+)(?:/|$)~', $path, $found ) ? (int) $found[1] : 0;
		$rule = YSCartRequests::ROUTES[ $path ] ?? YSCartRequests::ROUTES[ (string) preg_replace( '~(?<=/)(?:\d+|ysk_\w+|[0-9a-f]{32})(?=/|$)~', '#', $path ) ] ?? null;
		if ( null === $rule && 'DELETE' === $request->get_method() && str_starts_with( $path, 'ai/templates/' ) ) {
			$rule = YSCartRequests::ROUTES['ai/templates/#'];
		}
		if ( null === $rule || in_array( $request->get_param( 'ys_ec_access_do' ), [ 'validate', 'refresh_updates' ], true ) ) {
			return; // 授權頁的「立即驗證」「查詢更新」只是查，沒有改東西
		}
		[ $event, $kind, $did, $level ] = $rule;
		if ( 0 === $id && 'subscription' === $kind ) {
			$answer = $response instanceof \WP_HTTP_Response ? $response->get_data() : null; // 新增的，編號在回應裡
			$id     = (int) ( is_array( $answer ) ? $answer['data']['subscription_id'] ?? 0 : 0 );
		}
		self::$event                    = self::refund( $request, $path, $id );
		if ( null !== self::$event ) {
			return;
		}
		if ( in_array( $event, [ 'settings_updated', 'gateway_updated' ], true ) ) {
			$made = self::settings( $did, $level );
			// 從別的頁面、或用金鑰送來的：至少說得出存了哪一種設定。
			self::$event = [ 'event' => $event ] + $made;
		} elseif ( '' !== $kind ) {
			self::$event = self::about( $event, $kind, $id, $did, $level );
		} else {
			$many        = self::listed( $request );
			self::$event = self::say( $event, 'import-export/export' === $path ? $did . ( YSCartRequests::ENTITIES[ sanitize_key( (string) $request->get_param( 'entity' ) ) ] ?? '資料' ) : $did, [ 'level' => $level ] + ( $many > 1 ? [ 'count' => $many ] : [] ) );
		}
		if ( str_starts_with( $path, 'api-keys' ) ) {
			self::$event['object_label'] = self::key_name( $request, substr( $sent, strlen( YSCartRequests::REST ) ) ); // 金鑰的編號分大小寫
		}
		unset( self::$event['args']['sent'] ); // 看得到結果，不用寫「送出」
	}

	/** 哪一把 API 金鑰：寫店家取的名稱，金鑰的編號不留。 */
	private static function key_name( \WP_REST_Request $request, string $path ): string {
		$name = trim( YSCart::text( $request->get_param( 'name' ) ) );
		if ( '' !== $name || 1 !== preg_match( '~^api-keys/(\w+)~i', $path, $found ) ) {
			return $name;
		}
		return YSCart::look_up( 'api_keys', 'name', 'key_id', $found[1] );
	}

	/** 後台按下的退款；沒有帶編號、之後對不起來的回 null，照「送出退款」記。 @return null|array<string,mixed> */
	private static function refund( \WP_REST_Request $request, string $path, int $id ): ?array {
		$cancel = str_ends_with( $path, '/cancel-paid' ) && 'refund_and_cancel' === $request->get_param( 'mode' );
		$number = YSCart::text( $request->get_param( 'refund_request_id' ) );
		if ( '' === $number || ! ( $cancel || str_ends_with( $path, '/refund' ) ) ) {
			return null;
		}
		$args = array_filter(
			[
				'cancel'      => $cancel,
				'record_only' => true === $request->get_param( 'record_only' ),
			]
		);
		return YSCart::event( 'order_refunded', 'order', $id, YSCartOrderHistory::refund( $id, YSCart::amount( $request->get_param( 'amount' ) ), $number, $args ) );
	}

	/** REST 有沒有做成。 @param mixed $response */
	private static function is_done( $response ): bool {
		if ( ! $response instanceof \WP_HTTP_Response ) {
			return ! is_wp_error( $response );
		}
		$data = $response->get_data();
		foreach ( is_array( $data ) ? [ 'ok', 'success' ] : [] as $name ) {
			if ( isset( $data[ $name ] ) && false === $data[ $name ] ) {
				return false;
			}
		}
		return $response->get_status() < 400;
	}

	/** 一次選了幾個。 */
	private static function listed( \WP_REST_Request $request ): int {
		foreach ( [ 'ids', 'order_ids', 'subscription_ids', 'user_ids', 'customer_ids' ] as $name ) {
			$value = $request->get_param( $name );
			if ( is_array( $value ) ) {
				return count( $value );
			}
		}
		return 0;
	}

	/**
	 * 請求結束：把送出的那一件交出去。設定有前後值的（存在 WordPress 設定裡的那幾個）併進同一筆。
	 */
	public static function settle(): void {
		$changed     = YSCartStoreHistory::take();
		$event       = self::$failed || (int) http_response_code() >= 400 ? null : self::$event;
		$event       = null !== $event ? self::checked( $event ) : null;
		self::$event = null;
		$found       = [] !== $changed['changes'] || [] !== $changed['fields'];
		if ( $found && ! YSCart::is_setting_told() ) {
			// 存檔真的有寫進去，就不用管表單有沒有回應。
			$event            = in_array( $event['event'] ?? '', [ 'settings_updated', 'gateway_updated', 'permission_updated' ], true ) ? $event : self::settings( '修改' );
			$event            = $event + array_filter( $changed ) + YSCartStoreHistory::by();
			unset( $event['args']['sent'] );
		} elseif ( null !== $event && YSCart::is_told( $event['event'] ) ) {
			$event = null;
		}
		if ( null !== $event ) {
			YSCart::hold( 'request', $event );
		}
	}

	/**
	 * @param array<string,mixed> $more
	 * @return array<string,mixed>
	 */
	private static function say( string $event, string $did, array $more = [] ): array {
		return $more + [
			'source' => YSCart::SOURCE,
			'event'  => $event,
			'people' => 'none',
			'args'   => [
				'did'  => $did,
				'sent' => true,
			],
		];
	}

	/** 有特定對象的。 @return array<string,mixed> */
	private static function about( string $event, string $kind, int $id, string $did, string $level = 'info' ): array {
		$made = YSCart::event( $event, $kind, $id );
		return self::say( $event, $did, [ 'level' => $level, 'object_type' => $id > 0 ? $made['object_type'] : '', 'object_id' => $made['object_id'], 'object_label' => $made['object_label'], 'people' => $made['people'] ] );
	}

	/** 清單上勾了很多個。只勾一個時就寫那一個。 @return array<string,mixed> */
	private static function many( string $kind, string $what, string $did, string $field ): array {
		$ids   = array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST[ $field ] ?? [] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 只算個數
		$level = 'deleted' === $what ? 'notice' : 'info';
		if ( 1 === count( $ids ) ) {
			return self::about( $kind . '_' . $what, $kind, $ids[0], $did, $level );
		}
		$event = self::say( $kind . '_' . $what, $did, [ 'level' => $level, 'object_type' => YSCart::PREFIX . $kind, 'count' => max( 1, count( $ids ) ) ] );
		// 刪掉之後就查不到名稱了。
		$event['args']['items'] = implode( '、', array_map( static fn( int $id ): string => YSCart::label( $kind, $id ), array_slice( $ids, 0, 10 ) ) );
		return $event;
	}

	private static function has( string $field ): bool {
		return ! empty( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 只看送出了哪一種表單
	}

	/** 表單上的代號。 */
	private static function field( string $name ): string {
		$value = $_POST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 下一行清理
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	private static function number( string $name ): int {
		return max( 0, (int) self::field( $name ) );
	}

	/** 表單上的名稱。 */
	private static function words( string $name ): string {
		$value = $_POST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 下一行清理
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}
}
