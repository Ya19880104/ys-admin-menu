<?php
/**
 * 兩步驟登入的入口（v1.13.0）：什麼時候作用、登入狀態上的標記、重設一個人、寫進操作歷史。
 *
 * 三道檢查在 YSTwoFactorGate，第二步頁在 YSTwoFactorLogin，規則在 YSTwoFactorPolicy。
 *
 * 進不去後台時：在 wp-config.php 加上 define( 'YS_ADMIN_MENU_2FA_DISABLED', true ); 就整個停用（設定都留著）；
 * 有主機權限時也可以用 wp ys-admin-menu two-factor 的指令。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Admin\YSTwoFactorProfile;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\TwoFactor\Integrations\YSCartTwoFactor;
use YangSheep\AdminMenu\TwoFactor\Integrations\YSSocialLogins;
use YangSheep\AdminMenu\TwoFactor\Integrations\YSWooTwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactor {

	/** 登入狀態（session）上的標記：[ m => 用什麼方式通過, t => 什麼時候 ]。只有伺服器端加得上去。 */
	public const SESSION_KEY = 'ys2fa';

	/** 緊急停用的常數。 */
	public const DISABLED_CONSTANT = 'YS_ADMIN_MENU_2FA_DISABLED';

	/**
	 * 主檔載入時呼叫：開著才掛登入檢查，不等 plugins_loaded（有外掛在 plugins_loaded 就會做登入判斷）。
	 */
	public static function bootstrap(): void {
		// 從舊版更新上來的站沒有存過這個設定：不存的話，每個請求都要多查一次資料庫才知道沒有。
		YSTwoFactorSettings::ensure_stored();
		if ( ! self::is_active() ) {
			return;
		}
		YSTwoFactorGate::register();
		YSTwoFactorLogin::register();
		YSTwoFactorAjax::register();
		foreach ( [ 'set_user_role', 'add_user_role', 'remove_user_role' ] as $hook ) {
			add_action( $hook, [ YSTwoFactorPolicy::class, 'on_role_change' ] );
		}
		add_action( 'deleted_user', [ self::class, 'on_user_deleted' ] );
	}

	/** plugins_loaded 之後（知道裝了哪些外掛）：接上會員登入與會員中心。後台頁面由 YSAdminMenuPlugin 註冊。 */
	public static function register(): void {
		if ( is_admin() ) {
			add_action( 'admin_init', [ YSTwoFactorSchema::class, 'maybe_ensure' ] );
		}
		if ( ! self::is_active() ) {
			return;
		}
		YSWooTwoFactor::register();
		YSCartTwoFactor::register();
		YSSocialLogins::register();
	}

	/** 外掛啟用時。停用過一段時間再啟用、或刪掉重裝時，緩衝重新起算，不會有人一打開就已經到期。 */
	public static function activate(): void {
		YSTwoFactorSettings::ensure_stored();
		if ( YSTwoFactorSettings::get()['enabled'] ) {
			YSTwoFactorSettings::restart_grace();
			YSTwoFactorSchema::ensure( true );
		}
	}

	/** 外掛停用時：拿掉清理與提醒信的排程。設定與每個人的資料都留著。 */
	public static function deactivate(): void {
		wp_unschedule_hook( YSTwoFactorLogin::CRON_HOOK );
		wp_unschedule_hook( YSTwoFactorProfile::CRON_HOOK );
	}

	/** 現在有沒有作用。 */
	public static function is_active(): bool {
		return '' === self::off_reason();
	}

	/** 沒有作用的原因：constant（常數停用）、multisite（多站網路不提供）、off（沒打開）；空字串＝有作用。 */
	public static function off_reason(): string {
		if ( defined( self::DISABLED_CONSTANT ) && constant( self::DISABLED_CONSTANT ) ) {
			return 'constant';
		}
		if ( is_multisite() ) {
			return 'multisite';
		}
		return YSTwoFactorSettings::get()['enabled'] ? '' : 'off';
	}

	/**
	 * 這個登入狀態通過第二步的紀錄；沒有就是 null。YS MCP 代替人操作後台時建的登入狀態也算通過。
	 *
	 * @return null|array{m:string,t:int}
	 */
	public static function session_mark( int $user_id, #[\SensitiveParameter] string $token ): ?array {
		if ( $user_id < 1 || '' === $token ) {
			return null;
		}
		$session = \WP_Session_Tokens::get_instance( $user_id )->get( $token );
		if ( ! is_array( $session ) ) {
			return null;
		}
		if ( is_array( $session[ self::SESSION_KEY ] ?? null ) ) {
			return [ 'm' => (string) ( $session[ self::SESSION_KEY ]['m'] ?? '' ), 't' => (int) ( $session[ self::SESSION_KEY ]['t'] ?? 0 ) ];
		}
		return empty( $session['ys_mcp_loopback'] ) ? null : [ 'm' => 'mcp', 't' => (int) ( $session['login'] ?? 0 ) ];
	}

	/** 目前這個登入狀態通過第二步的紀錄。 @return null|array{m:string,t:int} */
	public static function current_mark(): ?array {
		return self::session_mark( get_current_user_id(), wp_get_session_token() );
	}

	/** 在已經存在的登入狀態補上標記（已登入的人剛設定完、剛補驗完）。 */
	public static function mark_session( int $user_id, #[\SensitiveParameter] string $token, string $method ): void {
		if ( $user_id < 1 || '' === $token ) {
			return;
		}
		$manager = \WP_Session_Tokens::get_instance( $user_id );
		$session = $manager->get( $token );
		if ( is_array( $session ) ) {
			$session[ self::SESSION_KEY ] = [ 'm' => $method, 't' => time() ];
			$manager->update( $token, $session );
		}
	}

	/**
	 * 重設一個人：方式、備援碼、信任的裝置全部清掉，並登出所有裝置。下次登入照規則重新設定。
	 */
	public static function reset_user( int $user_id ): void {
		global $wpdb;
		foreach ( YSTwoFactorMethods::all() as $class ) {
			$class::remove( $user_id );
		}
		YSTwoFactorDevices::revoke_all( $user_id );
		YSTwoFactorUser::forget( $user_id );
		if ( YSTwoFactorSchema::is_ready() ) {
			$wpdb->delete( YSTwoFactorSchema::tables()['challenges'], [ 'user_id' => $user_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		/**
		 * 這個人的兩步驟被重設、或第一次啟用：其他地方發給他的長期登入（例如權杖）應該一併作廢。
		 *
		 * @param int $user_id
		 */
		do_action( 'ys_admin_menu_2fa_sessions_revoked', $user_id );
	}

	/**
	 * 寫進操作歷史。
	 *
	 * @param string              $event 2fa_ 開頭的事件代碼。
	 * @param \WP_User            $user  對象是誰。
	 * @param array<string,mixed> $more  要蓋掉或補上的欄位，見 YSHistory::record()。
	 */
	public static function log( string $event, \WP_User $user, array $more = [] ): void {
		// 分不出是不是後台帳號（別的外掛出錯）時當成會員，只寫編號：事情已經做完了，不可以因為寫不出名字就壞掉。
		$staff = YSTwoFactorTrouble::attempt( static fn(): bool => \YangSheep\AdminMenu\Security\YSStaff::is( $user ), false );
		YSHistory::record(
			array_merge(
				[
					'source'       => 'security',
					'event'        => $event,
					'object_type'  => 'user',
					'object_id'    => (int) $user->ID,
					// 一鍵登入外掛在 plugins_loaded 就登入，那時還不能翻譯。
					'object_label' => $staff ? (string) $user->user_login : sprintf( /* translators: %d: user ID */ did_action( 'after_setup_theme' ) ? __( '會員 #%d', 'ys-admin-menu' ) : '會員 #%d', (int) $user->ID ),
					'people'       => 'staff',
				],
				$more
			)
		);
	}

	/** 帳號被刪除：清掉自己資料表裡的東西（使用者資料 WordPress 會一起刪）。 @param mixed $user_id */
	public static function on_user_deleted( $user_id ): void {
		global $wpdb;
		if ( ! YSTwoFactorSchema::is_ready() ) {
			return;
		}
		foreach ( YSTwoFactorSchema::tables() as $table ) {
			$wpdb->delete( $table, [ 'user_id' => (int) $user_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
