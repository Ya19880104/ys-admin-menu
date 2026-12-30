<?php
/**
 * YS CART 的訂閱、購物金、會員等級（v1.13.0）：都有現成的 hook。
 *
 * 購物金只記店家手動給或扣的；消費回饋、生日禮、下單折抵由系統自動算，會員的購物金明細本來就有。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

use YangSheep\AdminMenu\History\Sources\Shop\YSShopHook;
use YangSheep\AdminMenu\History\Sources\Shop\YSShopScope;
use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSCartMemberHistory {

	/** 系統自動產生的購物金。 */
	private const AUTOMATIC = [ 'earn', 'earn_clawback', 'clawback_shortfall', 'referral', 'referral_clawback', 'referral_shortfall', 'payment_failed', 'repay_settle', 'spend', 'spend_refund', 'spend_shortfall', 'spend_shortfall_void', 'birthday', 'birthday_fill', 'refund', 'register', 'expired', 'expire_deduct', 'campaign', 'first_purchase', 'first_purchase_claw', 'first_purchase_gap' ];

	/** 這個請求手動調整的購物金。 @var array<int,array{0:int,1:float,2:string}> */
	private static array $credits = [];

	/** 這個請求變過的等級：會員 => [ 原本, 後來, 是不是人工改的 ]。同一次變更會通知兩次。 @var array<int,array{0:int,1:int,2:bool}> */
	private static array $tiers = [];

	public static function register(): void {
		YSShopHook::on( 'ys_ec_subscription_created', [ self::class, 'created' ] );
		YSShopHook::on( 'ys_ec_subscription_cancelled', [ self::class, 'cancelled' ] );
		YSShopHook::on( 'ys_ec_subscription_suspended', [ self::class, 'suspended' ] );
		YSShopHook::on( 'ys_ec_subscription_reactivated', [ self::class, 'reactivated' ] );
		YSShopHook::on( 'ys_ec_subscription_amount_changed', [ self::class, 'amount_changed' ], 10, 3 );
		YSShopHook::on( 'ys_ec_subscription_upgraded', [ self::class, 'upgraded' ], 10, 4 );
		YSShopHook::on( 'ys_ec_subscription_custom_order_created', [ self::class, 'custom_order' ], 10, 3 );
		YSShopHook::on( 'ys_ec_subscription_period_resolved', [ self::class, 'period_resolved' ] );
		YSShopHook::on( 'ys_ec_subscription_period_skipped', [ self::class, 'skipped' ], 10, 3 );
		YSShopHook::on(
			'ys_ec_subscription_current_period_skipped',
			static function ( $id, $order_id = 0, $from = '', $to = '' ): void {
				self::skipped( $id, $from, $to );
			},
			10,
			4
		);
		YSShopHook::on( 'ys_ec_subscription_skip_undone', [ self::class, 'skip_undone' ], 10, 3 );

		YSShopHook::on( 'ys_ec_credit_added', [ self::class, 'credit' ], 10, 3 );
		YSShopHook::on( 'ys_ec_member_tier_upgraded', [ self::class, 'tier' ], 10, 3 );
		YSShopHook::on( 'ys_ec_member_tier_downgraded', [ self::class, 'tier' ], 10, 3 );
		YSShopHook::on( 'ys_ec_member_tier_changed', [ self::class, 'tier' ], 10, 4 );
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$credits = [];
		self::$tiers   = [];
	}

	/** 顧客買訂閱商品時建立的不記，店家自己建的才記。 @param mixed $id */
	public static function created( $id ): void {
		if ( YSShopScope::person() ) {
			self::note( 'subscription_created', $id );
		}
	}

	/** @param mixed $id */
	public static function cancelled( $id ): void {
		self::note( 'subscription_canceled', $id, [ 'level' => 'notice' ] );
	}

	/** @param mixed $id */
	public static function suspended( $id ): void {
		self::note( 'subscription_suspended', $id );
	}

	/** @param mixed $id */
	public static function reactivated( $id ): void {
		self::note( 'subscription_reactivated', $id );
	}

	/** @param mixed $id @param mixed $old @param mixed $new */
	public static function amount_changed( $id, $old = 0, $new = 0 ): void {
		self::note( 'subscription_updated', $id, [ 'changes' => [ 'amount' => [ YSCart::amount( $old ), YSCart::amount( $new ) ] ] ] );
	}

	/** 換方案時也會通知改金額，兩個合成一筆。 @param mixed $id @param mixed $product_id @param mixed $old @param mixed $new */
	public static function upgraded( $id, $product_id = 0, $old = 0, $new = 0 ): void {
		self::note(
			'subscription_updated',
			$id,
			[ 'changes' => [ 'amount' => [ YSCart::amount( $old ), YSCart::amount( $new ) ], 'plan' => [ null, YSCart::name( 'product', (int) $product_id ) ] ] ]
		);
	}

	/** @param mixed $id @param mixed $order_id @param mixed $amount */
	public static function custom_order( $id, $order_id = 0, $amount = 0 ): void {
		YSCart::forget( 'order', (int) $order_id ); // 這張單剛才也通知過「新增訂單」，是同一件事
		self::note( 'subscription_order_created', $id, [ 'args' => [ 'order' => YSCart::label( 'order', (int) $order_id ), 'amount' => YSCart::amount( $amount ) ] ] );
	}

	/** @param mixed $id */
	public static function period_resolved( $id ): void {
		self::note( 'subscription_period_resolved', $id );
	}

	/** @param mixed $id @param mixed $from @param mixed $to */
	public static function skipped( $id, $from = '', $to = '' ): void {
		self::note( 'subscription_skipped', $id, [ 'changes' => [ 'next_payment' => [ self::day( $from ), self::day( $to ) ] ] ] );
	}

	/** @param mixed $id @param mixed $from @param mixed $to */
	public static function skip_undone( $id, $from = '', $to = '' ): void {
		self::note( 'subscription_skip_undone', $id, [ 'changes' => [ 'next_payment' => [ self::day( $from ), self::day( $to ) ] ] ] );
	}

	/** 扣款日通常只定到哪一天，時間是 00:00:00，不用寫出來。 @param mixed $when */
	private static function day( $when ): string {
		return str_replace( ' 00:00:00', '', YSCart::text( $when ) );
	}

	/** @param mixed $id @param array<string,mixed> $more */
	private static function note( string $event, $id, array $more = [] ): void {
		if ( (int) $id < 1 ) {
			return;
		}
		if ( YSShopScope::storefront() ) {
			$more['actor'] = YSShopScope::shopper_actor();
		}
		YSCart::hold( 'subscription|' . (int) $id, YSCart::event( $event, 'subscription', (int) $id, $more ) );
	}

	/** 扣購物金也走這個通知，金額是負的。 @param mixed $customer_id @param mixed $amount @param mixed $type */
	public static function credit( $customer_id, $amount = 0, $type = '' ): void {
		if ( YSShopScope::person() && ! in_array( $type, self::AUTOMATIC, true ) ) {
			self::$credits[] = [ (int) $customer_id, (float) $amount, sanitize_key( YSCart::text( $type ) ) ];
		}
	}

	/** @param mixed $customer_id @param mixed $old @param mixed $new @param mixed $about */
	public static function tier( $customer_id, $old = 0, $new = 0, $about = [] ): void {
		$manual                             = is_array( $about ) && 'manual' === ( $about['action'] ?? '' ) && ! YSShopScope::storefront();
		self::$tiers[ (int) $customer_id ] = [ (int) $old, (int) $new, $manual || ( self::$tiers[ (int) $customer_id ][2] ?? false ) ];
	}

	/** 請求結束：把收集的寫成事件。 */
	public static function settle(): void {
		foreach ( [ true, false ] as $manual ) {
			self::settle_tiers( array_filter( self::$tiers, static fn( array $tier ): bool => $tier[2] === $manual ), $manual );
		}
		$credits       = self::$credits;
		self::$tiers   = [];
		self::$credits = [];
		if ( 1 === count( $credits ) ) {
			[ $customer_id, $amount, $type ] = $credits[0];
			YSCart::hold(
				'credit|' . $customer_id,
				YSCart::event( 'credit_adjusted', 'customer', $customer_id, [ 'level' => 'notice', 'args' => [ 'amount' => YSCart::amount( $amount ), 'type' => $type ] ] )
			);
		} elseif ( [] !== $credits ) {
			// 批次發放會分好幾次請求送完，一小時內金額一樣的合成一筆。
			$each = array_unique( array_map( 'strval', array_column( $credits, 1 ) ) );
			$each = 1 === count( $each ) ? YSCart::amount( $credits[0][1] ) : '';
			YSCart::hold(
				'credit|0',
				[
					'source'       => YSCart::SOURCE,
					'event'        => 'credit_batch',
					'level'        => 'notice',
					'people'       => 'none',
					'count'        => count( $credits ),
					'args'         => array_filter( [ 'type' => $credits[0][2], 'amount' => $each ] ),
					'merge'        => 'credit_batch|' . get_current_user_id() . '|' . $each,
					'merge_window' => YSHistory::MERGE_MAX,
				]
			);
		}
	}

	/** 一個人寫前後等級；一次改很多人合成一筆，附上顧客編號。 @param array<int,array{0:int,1:int,2:bool}> $tiers */
	private static function settle_tiers( array $tiers, bool $manual ): void {
		if ( [] === $tiers ) {
			return;
		}
		$ids = array_keys( $tiers );
		if ( 1 === count( $tiers ) ) {
			[ $old, $new ] = $tiers[ $ids[0] ];
			$event         = YSCart::event( 'customer_tier_changed', 'customer', $ids[0], [ 'changes' => [ 'tier' => [ self::tier_name( $old ), self::tier_name( $new ) ] ] ] );
		} else {
			$to    = array_unique( array_column( $tiers, 1 ) );
			$event = YSCart::event(
				'customer_tier_changed',
				'customer',
				0,
				[
					'count' => count( $tiers ),
					'args'  => [
						'tier'  => 1 === count( $to ) ? self::tier_name( (int) reset( $to ) ) : '',
						'items' => '#' . implode( '、#', array_slice( $ids, 0, 20 ) ),
					],
				]
			);
		}
		if ( ! $manual ) {
			$event['actor'] = 'system'; // 消費達標自動升級、到期自動降級
		}
		YSCart::hold( 'customer.tier|' . ( 1 === count( $ids ) ? $ids[0] : 0 ), $event );
	}

	/** 等級存的是當時的名稱：之後改名或刪掉，紀錄還看得懂。 */
	private static function tier_name( int $id ): string {
		return $id > 0 ? YSCart::label( 'tier', $id ) : '';
	}
}
