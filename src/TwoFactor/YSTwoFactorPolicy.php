<?php
/**
 * 誰要做兩步驟、現在是什麼狀態（v1.13.0）。登入檢查、後台、會員中心、WP-CLI 都問這裡，不各自判斷。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSStaff;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorPolicy {

	/** 不需要、也不開放。 */
	public const NONE = 'none';

	/** 可以自己設定，還沒設定。 */
	public const OPTIONAL = 'optional';

	/** 已經設定好。 */
	public const CONFIGURED = 'configured';

	/** 必須設定，還在緩衝期。 */
	public const GRACE = 'grace';

	/** 必須設定，緩衝期已過。 */
	public const EXPIRED = 'expired';

	/** 設定過，但原本的方式全部失效（換過網站金鑰、換網域），要重新確認身分並重設。 */
	public const RECOVER = 'recover';

	private const RANK = [ 'off' => 0, 'optional' => 1, 'required' => 2 ];

	/**
	 * 這個人適用的規則：多個角色取最嚴的；有管理整站權限的至少照管理員；開放會員設定時，一般會員至少可選。
	 *
	 * @return string off／optional／required。
	 */
	public static function rule( \WP_User $user ): string {
		if ( ! YSTwoFactor::is_active() || $user->ID < 1 || self::is_assistant( (int) $user->ID ) ) {
			return 'off';
		}
		$settings = YSTwoFactorSettings::get();
		$rules    = YSTwoFactorSettings::rules_of( $settings );
		$best     = 'off';
		foreach ( (array) $user->roles as $role ) {
			$best = self::stricter( $best, (string) ( $rules[ $role ] ?? 'off' ) );
		}
		if ( YSStaff::is_admin( $user ) ) {
			$best = self::stricter( $best, (string) ( $rules['administrator'] ?? 'off' ) );
		}
		// 管理員先認出來：算不算後台帳號要問別的外掛，它出錯時不可以讓管理員整個後台進不去。
		if ( 'off' === $best && ( $settings['woocommerce'] || $settings['yscart'] ) && ! YSStaff::is_admin( $user ) && ! YSStaff::is( $user ) ) {
			$best = 'optional';
		}
		return $best;
	}

	/**
	 * 現在的狀態。
	 *
	 * @return array{state:string,rule:string,methods:string[],weak:bool,deadline:int,days_left:int}
	 *   methods：現在真的能用的方式（照顯示順序）。
	 *   weak：後台帳號只設了 Email、而設定不允許只用 Email：登入時照樣要驗 Email，但還算沒設定完成。
	 *   deadline：緩衝到什麼時候（UTC 秒），只有 grace／expired 有值。days_left：還剩幾天（無條件進位）。
	 */
	public static function status( \WP_User $user ): array {
		$rule = self::rule( $user );
		$out  = [ 'state' => self::NONE, 'rule' => $rule, 'methods' => [], 'weak' => false, 'deadline' => 0, 'days_left' => 0 ];
		if ( 'off' === $rule ) {
			return $out;
		}
		$user_id = (int) $user->ID;
		if ( YSTwoFactorUser::is_configured( $user_id ) ) {
			$out['methods'] = self::usable_methods( $user );
			if ( [] === $out['methods'] ) {
				$out['state'] = self::RECOVER;
				return $out;
			}
			$out['weak'] = [ 'email' ] === $out['methods'] && ! self::email_alone_ok( $user );
			if ( ! $out['weak'] || 'required' !== $rule ) {
				$out['state'] = self::CONFIGURED;
				return $out;
			}
		}
		if ( 'required' !== $rule ) {
			$out['state'] = self::OPTIONAL;
			return $out;
		}
		$out['deadline']  = self::deadline( $user );
		$left             = $out['deadline'] - time();
		$out['state']     = $left > 0 ? self::GRACE : self::EXPIRED;
		$out['days_left'] = $left > 0 ? (int) ceil( $left / DAY_IN_SECONDS ) : 0;
		return $out;
	}

	/** 緩衝到什麼時候：開始要求、帳號建立、變成該角色，取最晚的那個起算；有個別延長時取較晚的。 */
	public static function deadline( \WP_User $user ): int {
		$settings = YSTwoFactorSettings::get();
		$rules    = YSTwoFactorSettings::rules_of( $settings );
		$roles    = array_map( 'strval', (array) $user->roles );
		if ( YSStaff::is_admin( $user ) ) {
			$roles[] = 'administrator';
		}
		$since = 0;
		foreach ( array_unique( $roles ) as $role ) {
			if ( 'required' === ( $rules[ $role ] ?? 'off' ) ) {
				$at    = (int) ( $settings['required_since'][ $role ] ?? 0 );
				$since = 0 === $since ? $at : min( $since, $at );
			}
		}
		$created = strtotime( (string) $user->user_registered . ' UTC' );
		$start   = max( $since, false === $created ? 0 : $created, YSTwoFactorUser::since( (int) $user->ID ) );
		return max( $start + $settings['grace_days'] * DAY_IN_SECONDS, YSTwoFactorUser::extension( (int) $user->ID ) );
	}

	/**
	 * 登入時要不要第二步：'' 不用、verify 要驗證、setup 要先確認身分再設定。不看裝置與一次放行，那兩件由登入檢查處理。
	 * 問不出來時（別的外掛出錯、使用者資料讀不到）丟例外，由登入檢查擋下。
	 */
	public static function demand( \WP_User $user ): string {
		if ( $user->ID > 0 && YSTwoFactor::is_active() ) {
			YSTwoFactorUser::ensure_loaded( $user );
		}
		$status = self::status( $user );
		if ( in_array( $status['state'], [ self::EXPIRED, self::RECOVER ], true ) ) {
			return 'setup';
		}
		return self::CONFIGURED === $status['state'] || $status['weak'] ? 'verify' : '';
	}

	/**
	 * 這個人可以設定哪些方式（精靈與管理畫面用）。後台帳號不允許只用 Email 時，Email 排在最後，由畫面說明。
	 * 問不出來時（別的外掛出錯）照後台帳號算：不給 Email，其他的照樣可以設定。
	 *
	 * @return string[]
	 */
	public static function allowed_methods( \WP_User $user ): array {
		if ( 'off' === YSTwoFactorTrouble::attempt( static fn(): string => self::rule( $user ), 'optional' ) ) {
			return [];
		}
		$email   = static fn(): bool => self::email_alone_ok( $user );
		$allowed = [];
		foreach ( YSTwoFactorSettings::get()['methods'] as $method ) {
			$class = YSTwoFactorMethods::get( $method );
			if ( null !== $class && $class::available() && ( 'email' !== $method || YSTwoFactorTrouble::attempt( $email, false ) ) ) {
				$allowed[] = $method;
			}
		}
		return $allowed;
	}

	/**
	 * 這個人現在登入時能用的方式。後台帳號不允許只用 Email 時，有別的方式就不列 Email；只剩 Email 時照樣列，
	 * 有驗總比不驗好。
	 *
	 * @param bool $careful 問不出算不算後台帳號時（別的外掛出錯）：true 照後台帳號算，給第二步頁、精靈與自己的設定用，那裡寧可嚴一點；
	 *                      false 丟例外，由登入檢查擋下。
	 * @return string[]
	 */
	public static function usable_methods( \WP_User $user, bool $careful = false ): array {
		$usable = [];
		foreach ( YSTwoFactorUser::methods( (int) $user->ID ) as $method ) {
			$class = YSTwoFactorMethods::get( $method );
			if ( null !== $class && $class::available() && $class::usable( (int) $user->ID ) ) {
				$usable[] = $method;
			}
		}
		if ( count( $usable ) > 1 ) {
			$email = static fn(): bool => self::email_alone_ok( $user );
			if ( ! ( $careful ? YSTwoFactorTrouble::attempt( $email, false ) : $email() ) ) {
				$usable = array_values( array_diff( $usable, [ 'email' ] ) );
			}
		}
		return $usable;
	}

	/** 這個人可不可以只用 Email 驗證碼：一般會員可以；後台帳號看設定。 */
	public static function email_alone_ok( \WP_User $user ): bool {
		return ! YSStaff::is( $user ) || YSTwoFactorSettings::get()['email_only_admin'];
	}

	/** 這個人的「這台裝置 N 天內不用再驗證」是幾天；0＝不提供。 */
	public static function remember_days( \WP_User $user ): int {
		$settings = YSTwoFactorSettings::get();
		return YSStaff::is( $user ) ? $settings['remember_admin_days'] : $settings['remember_member_days'];
	}

	/** 用社群帳號登入時可不可以不問第二步：只有一般會員、規則不是「必須」、而且設定成不問。 */
	public static function social_skips( \WP_User $user ): bool {
		return ! YSStaff::is( $user ) && 'required' !== self::rule( $user ) && 'skip' === YSTwoFactorSettings::get()['social_member'];
	}

	/** YS MCP 建給工具用的帳號：本來就不能登入，不列進需要設定的人。 */
	public static function is_assistant( int $user_id ): bool {
		return 1 === (int) get_user_meta( $user_id, '_ys_mcp_assistant', true );
	}

	/**
	 * set_user_role／add_user_role／remove_user_role：變成「必須」的角色時記下時間，緩衝從這時候起算；
	 * 不再是「必須」時拿掉，之後再變回來重新起算。
	 *
	 * 註冊、結帳時建立帳號也會跑到。問不出來（別的外掛出錯）就不記，那件事照常做完；沒記到只會讓期限早一點到。
	 *
	 * @param mixed $user_id
	 */
	public static function on_role_change( $user_id ): void {
		YSTwoFactorTrouble::attempt(
			static function () use ( $user_id ): void {
				$user = get_userdata( (int) $user_id );
				if ( ! $user instanceof \WP_User ) {
					return;
				}
				$since = YSTwoFactorUser::since( (int) $user->ID );
				if ( 'required' !== self::rule( $user ) ) {
					if ( $since > 0 ) {
						delete_user_meta( (int) $user->ID, YSTwoFactorUser::META_SINCE );
					}
					return;
				}
				if ( $since < 1 ) {
					YSTwoFactorUser::mark_since( (int) $user->ID, time() );
				}
			}
		);
	}

	private static function stricter( string $a, string $b ): string {
		return ( self::RANK[ $b ] ?? 0 ) > ( self::RANK[ $a ] ?? 0 ) ? $b : $a;
	}
}
