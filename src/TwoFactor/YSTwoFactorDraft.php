<?php
/**
 * 已登入的人正在設定、還沒完成的東西（v1.13.0）：精靈走到哪一步、等著再確認的動作、要顯示一次的訊息。
 *
 * 綁目前這一次登入：同一個人在別台裝置的登入狀態讀不到，也接不下去。30 分鐘沒動就作廢。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorDraft {

	private const TTL = 1800;

	/**
	 * @return array<string,mixed> wizard：精靈的狀態。confirm：再確認的狀態。next：再確認之後要接著做的動作。flash：[ ok／error, 文字 ]。
	 */
	public static function get( int $user_id ): array {
		$key  = self::key( $user_id );
		$data = '' === $key ? null : get_user_meta( $user_id, YSTwoFactorUser::META_SETUP, true );
		if ( ! is_array( $data ) || ! hash_equals( $key, (string) ( $data['k'] ?? '' ) ) || time() >= (int) ( $data['exp'] ?? 0 ) ) {
			return [];
		}
		unset( $data['k'], $data['exp'] );
		return $data;
	}

	/** @param array<string,mixed> $data 空的值不存；整個是空的就刪掉。 */
	public static function set( int $user_id, array $data ): void {
		$key  = self::key( $user_id );
		$data = array_filter( $data );
		if ( '' === $key || [] === $data ) {
			delete_user_meta( $user_id, YSTwoFactorUser::META_SETUP );
			return;
		}
		update_user_meta( $user_id, YSTwoFactorUser::META_SETUP, wp_slash( $data + [ 'k' => $key, 'exp' => time() + self::TTL ] ) );
	}

	/** 目前這一次登入的記號。不是這個人在用、或不是用 cookie 登入的，都沒有。 */
	private static function key( int $user_id ): string {
		$token = $user_id > 0 && get_current_user_id() === $user_id ? wp_get_session_token() : '';
		return '' === $token ? '' : hash( 'sha256', 'ys2fa-draft|' . $token );
	}
}
