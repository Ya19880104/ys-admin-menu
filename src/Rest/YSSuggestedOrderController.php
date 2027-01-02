<?php
/**
 * v1.14.0：設定頁「左側選單用哪一份順序」的三個動作（YSSuggestedOrderChoice）。
 *
 * POST /admin/permissions/suggested-order
 *   { "action": "on" | "off" | "restore", "moves_token": 開頁當下的標記, "state": 開頁當下的順序指紋 }
 *
 * 權限跟同一頁的其他端點相同。跟「儲存設定」一樣，過期的頁面不動作：開頁之後選單設定被調整過（moves_token），或已經有人存過別的順序（state）。
 *
 * @package YangSheep\AdminMenu\Rest
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Rest;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSettingsInUse;
use YangSheep\AdminMenu\Menu\YSSuggestedOrderChoice;

defined( 'ABSPATH' ) || exit;

final class YSSuggestedOrderController {

	public static function register_routes(): void {
		register_rest_route( YSRouteRegistrar::REST_NAMESPACE, '/admin/permissions/suggested-order', [
			'methods'             => 'POST',
			'callback'            => [ self::class, 'change' ],
			'permission_callback' => [ YSRestAuth::class, 'permission_admin' ],
		] );
	}

	public static function change( \WP_REST_Request $request ): \WP_REST_Response {
		$sent   = $request->get_json_params();
		$sent   = is_array( $sent ) ? $sent : [];
		$action = $sent['action'] ?? null;
		if ( ! in_array( $action, YSSuggestedOrderChoice::ACTIONS, true ) ) {
			return new \WP_REST_Response( [ 'success' => false, 'error' => '沒有這個動作。' ], 400 );
		}

		$items = YSSettingsInUse::stored_config()['wp_native']['items'] ?? [];
		$state = YSTopOrder::state( is_array( $items ) ? $items : [] );
		if ( ! YSPermissionController::is_current_page( $sent ) || ! hash_equals( $state, is_string( $sent['state'] ?? null ) ? $sent['state'] : '' ) ) {
			return new \WP_REST_Response(
				[
					'success' => false,
					'code'    => 'ys_admin_menu_stale_page',
					'error'   => '選單設定在你打開這一頁之後被改過，請重新整理這一頁再試。',
				],
				409
			);
		}

		$did    = YSSuggestedOrderChoice::run( $action );
		$status = [ 'done' => 200, 'refused' => 409, 'failed' => 500 ][ $did['result'] ];
		return new \WP_REST_Response( 200 === $status ? [ 'success' => true ] : [ 'success' => false, 'error' => $did['error'] ], $status );
	}
}
