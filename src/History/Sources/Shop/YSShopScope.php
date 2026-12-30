<?php
/**
 * 這個請求是誰在做事（v1.13.0）：顧客在前台、排程，還是店家的人。WooCommerce 與 YS CART 共用。
 *
 * 顧客下單、結帳扣庫存這些事不記（訂單列表本來就有），所以每個來源在記之前都要先問這裡。
 *
 * @package YangSheep\AdminMenu\History\Sources\Shop
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Shop;

use YangSheep\AdminMenu\History\YSHistoryContext;
use YangSheep\AdminMenu\Security\YSStaff;

defined( 'ABSPATH' ) || exit;

final class YSShopScope {

	/** 給顧客用的 REST 路徑開頭；店員在前台逛街、試下單時走的也是這些。 */
	private const SHOPPER_ROUTES = [ '/wc/store', '/ys-ecommerce-headless/v1/', '/ys-ecommerce/v1/' ];

	/** 同一個開頭底下，後台用的路徑。 */
	private const STAFF_ROUTES = [ '/ys-ecommerce-headless/v1/admin/' ];

	/** 顧客這一側的請求：前台網頁、結帳、購物車、付款通知。 */
	public static function storefront(): bool {
		$origin = YSHistoryContext::origin();
		if ( in_array( $origin['type'], [ 'front', 'login' ], true ) ) {
			return true;
		}
		if ( ! in_array( $origin['type'], [ 'rest', 'admin' ], true ) || ! str_starts_with( $origin['label'], '/' ) ) {
			return false;
		}
		$path = strtolower( $origin['label'] ); // WordPress 對網址不分大小寫
		foreach ( self::STAFF_ROUTES as $route ) {
			if ( str_starts_with( $path, $route ) ) {
				return ! self::staff();
			}
		}
		foreach ( self::SHOPPER_ROUTES as $route ) {
			if ( str_starts_with( $path, $route ) ) {
				return true;
			}
		}
		return ! self::staff();
	}

	/** 排程或背景工作。 */
	public static function background(): bool {
		return YSHistoryContext::is_background();
	}

	/** 店家的人在做事：後台、命令列、有後台權限的 API 金鑰、代替人操作的工具。 */
	public static function person(): bool {
		return ! self::background() && ! self::storefront();
	}

	/** 目前登入的是不是後台帳號。 */
	public static function staff(): bool {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		return $user instanceof \WP_User && YSStaff::is( $user );
	}

	/** 顧客這一側造成的改變算在誰頭上：訪客與付款通知沒有「人」，算系統；登入的顧客照記本人。 @return null|string */
	public static function shopper_actor() {
		return function_exists( 'is_user_logged_in' ) && is_user_logged_in() ? null : 'system';
	}

	/** 編輯頁打字到一半的自動存檔：沒有人按儲存，不算一次修改。 */
	public static function autosaving(): bool {
		return defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE;
	}

	/**
	 * 「新增」頁面第一次按下儲存。打字時的自動存檔已經先把它變成草稿，光看狀態會以為是在改舊的；
	 * 編輯頁有帶著打開那一刻的狀態，看那個才準。
	 */
	public static function first_save( int $id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- 只拿來分「新增」還是「修改」，寫入由 WordPress 驗過
		return 'auto-draft' === ( $_POST['original_post_status'] ?? '' ) && is_scalar( $_POST['post_ID'] ?? null ) && $id === (int) $_POST['post_ID'];
		// phpcs:enable
	}

	/** 正在執行的後台 AJAX 動作名稱；不是 AJAX 回空字串。 */
	public static function ajax_action(): string {
		if ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) {
			return '';
		}
		return self::request( 'action' );
	}

	/** 網址或表單上的代號（只留英數、底線、連字號）；只用來分類，不拿來做權限判斷。 */
	public static function request( string $name ): string {
		$value = $_REQUEST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只讀來分類，真正的動作由原外掛驗過
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	/** 是不是從這些函式裡呼叫過來的。只在真的要記一筆時才查，平常不花這個時間。 @param string[] $functions */
	public static function called_from( array $functions ): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- 要知道庫存是不是訂單扣的
			if ( in_array( $frame['function'] ?? '', $functions, true ) ) {
				return true;
			}
		}
		return false;
	}
}
