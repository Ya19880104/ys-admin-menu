<?php
/**
 * 問 YS CART「現在正在處理哪一個登入」（v1.13.0）。
 *
 * YS CART 較新的版本把發登入狀態的地方收進同一個函式，並告訴別人現在做到哪一步；舊版沒有，這裡回 null／0。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

defined( 'ABSPATH' ) || exit;

final class YSCartLogin {

	private const COMPLETION = '\YangSheep\Ecommerce\Security\YSLoginCompletion';

	/** 有沒有啟用 YS CART。 */
	public static function active(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' );
	}

	/** 登入介面的版本：0＝舊版沒有；1＝社群登入走同一個函式；2＝全部登入都走、第二步由 YS CART 來問。 */
	public static function contract(): int {
		$constant = self::COMPLETION . '::CONTRACT';
		return class_exists( self::COMPLETION ) && defined( $constant ) ? (int) constant( $constant ) : 0;
	}

	/**
	 * 正在處理的登入；沒有就是 null。
	 *
	 * @return null|array{channel:string,transport:string,new_account:bool,user_id:int,phase:string,context:array<string,mixed>}
	 *         channel：password／social／register／checkout／password_change／token／phone。
	 *         phase：admit（問可不可以登入）、issue（正在發登入狀態）、resume（第二步通過後收尾）。
	 */
	public static function current(): ?array {
		if ( self::contract() < 1 || ! is_callable( [ self::COMPLETION, 'current' ] ) ) {
			return null;
		}
		$now = call_user_func( [ self::COMPLETION, 'current' ] );
		if ( ! is_array( $now ) ) {
			return null;
		}
		return [
			'channel'     => (string) ( $now['channel'] ?? '' ),
			'transport'   => (string) ( $now['transport'] ?? 'cookie' ),
			'new_account' => ! empty( $now['new_account'] ),
			'user_id'     => (int) ( $now['user_id'] ?? 0 ),
			'phase'       => (string) ( $now['phase'] ?? '' ),
			'context'     => is_array( $now['context'] ?? null ) ? $now['context'] : [],
		];
	}

	/** YS CART 的登入完成類別名稱（呼叫 complete()／resume() 用）；沒有就是空字串。 */
	public static function completion_class(): string {
		return self::contract() > 0 ? self::COMPLETION : '';
	}
}
