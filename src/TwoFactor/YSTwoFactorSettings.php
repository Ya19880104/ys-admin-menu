<?php
/**
 * 兩步驟登入的設定（v1.13.0）。預設關。
 *
 * 讀這個設定一律走 get_option()，不看「在不在自動載入裡」這種捷徑：設定被別的工具改成不自動載入時，
 * 捷徑會把它當成沒開，等於兩步驟悄悄失效。沒存過的站由 ensure_stored() 補一份預設值，之後就不會每個請求多查一次。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorSettings {

	/** 設定（一個陣列，自動載入）。 */
	public const OPTION = 'ys_admin_menu_2fa';

	/** 內部：資料表版本（自動載入）。 */
	public const OPTION_DB_VERSION = 'ys_admin_menu_2fa_db_version';

	/** 套用對象。 */
	public const SCOPES = [ 'admins_optional', 'admins_required', 'custom' ];

	/** 每個角色的規則。 */
	public const RULES = [ 'off', 'optional', 'required' ];

	/** 三種驗證方式。備援碼不是獨立的方式，設定任何一種之後才有。 */
	public const METHODS = [ 'totp', 'passkey', 'email' ];

	/** 數字設定：[ 預設, 最小, 最大 ]。 */
	public const RANGES = [
		'grace_days'           => [ 7, 0, 90 ],
		'remember_member_days' => [ 30, 0, 90 ],
		'remember_admin_days'  => [ 0, 0, 90 ],
	];

	/** 是非設定的預設值。 */
	private const FLAGS = [
		'enabled'          => false,
		'email_only_admin' => false,
		'passkey_login'    => true,
		'woocommerce'      => false,
		'yscart'           => false,
	];

	private static ?array $cache = null;

	/**
	 * @return array{
	 *     enabled:bool, scope:string, roles:array<string,string>, required_since:array<string,int>,
	 *     grace_days:int, methods:string[], email_only_admin:bool, passkey_login:bool,
	 *     remember_member_days:int, remember_admin_days:int, social_member:string,
	 *     woocommerce:bool, yscart:bool, issuer:string
	 * }
	 *   enabled：總開關。scope：套用對象；custom 時看 roles（角色 => off／optional／required）。
	 *   required_since：每個角色從什麼時候開始「必須」（UTC 秒），緩衝從這裡算。
	 *   methods：開放哪些方式。email_only_admin：後台帳號可不可以只用 Email 驗證碼。
	 *   passkey_login：用通行密鑰可以不輸入密碼直接登入。
	 *   remember_*_days：「這台裝置 N 天內不用再驗證」，0＝不提供。
	 *   social_member：一般會員自己開了兩步驟、又用社群帳號登入時：skip 不問、ask 要問。
	 *   woocommerce／yscart：會員可以在各自的「我的帳號」設定。
	 *   issuer：驗證器 App 上顯示的網站名稱，空的＝網站標題。
	 */
	public static function defaults(): array {
		$out = [
			'scope'          => 'admins_optional',
			'roles'          => [],
			'required_since' => [],
			'methods'        => self::METHODS,
			'social_member'  => 'skip',
			'issuer'         => '',
		];
		foreach ( self::FLAGS as $key => $value ) {
			$out[ $key ] = $value;
		}
		foreach ( self::RANGES as $key => $range ) {
			$out[ $key ] = $range[0];
		}
		return $out;
	}

	/** 見 defaults()。 */
	public static function get(): array {
		if ( null === self::$cache ) {
			self::$cache = self::sanitize( get_option( self::OPTION, [] ) );
		}
		return self::$cache;
	}

	/**
	 * 清理。任何來源的值（資料庫、表單、WP-CLI）都經過這裡。
	 *
	 * @param mixed $raw
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : [];
		$out = self::defaults();
		foreach ( array_keys( self::FLAGS ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$out[ $key ] = (bool) $raw[ $key ];
			}
		}
		foreach ( self::RANGES as $key => $range ) {
			if ( isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ) {
				$out[ $key ] = max( $range[1], min( $range[2], (int) $raw[ $key ] ) );
			}
		}
		if ( in_array( $raw['scope'] ?? '', self::SCOPES, true ) ) {
			$out['scope'] = $raw['scope'];
		}
		if ( in_array( $raw['social_member'] ?? '', [ 'skip', 'ask' ], true ) ) {
			$out['social_member'] = $raw['social_member'];
		}
		if ( isset( $raw['methods'] ) && is_array( $raw['methods'] ) ) {
			// 全部沒勾等於沒有任何方式可用，會把必須設定的人卡住：當成全部開放。
			$methods        = array_values( array_intersect( self::METHODS, $raw['methods'] ) );
			$out['methods'] = [] !== $methods ? $methods : self::METHODS;
		}
		foreach ( (array) ( $raw['roles'] ?? [] ) as $role => $rule ) {
			$role = self::role_slug( $role );
			if ( '' !== $role && in_array( $rule, self::RULES, true ) ) {
				$out['roles'][ $role ] = $rule;
			}
		}
		foreach ( (array) ( $raw['required_since'] ?? [] ) as $role => $since ) {
			$role = self::role_slug( $role );
			if ( '' !== $role && is_numeric( $since ) && (int) $since > 0 ) {
				$out['required_since'][ $role ] = (int) $since;
			}
		}
		if ( isset( $raw['issuer'] ) && is_string( $raw['issuer'] ) ) {
			// 冒號在驗證器 App 的格式裡是分隔符號。
			$issuer        = trim( str_replace( ':', ' ', sanitize_text_field( $raw['issuer'] ) ) );
			$out['issuer'] = function_exists( 'mb_substr' ) ? mb_substr( $issuer, 0, 60 ) : substr( $issuer, 0, 60 );
		}
		return $out;
	}

	/**
	 * 存檔（呼叫的人先驗權限與 nonce）。剛變成「必須」的角色記下時間，不再是「必須」的拿掉；
	 * 關掉再打開總開關時緩衝重新起算，不會一打開就有人已經到期。
	 *
	 * @param array<string,mixed> $raw
	 */
	public static function save( array $raw ): array {
		$old                   = self::get();
		$new                   = self::sanitize( array_merge( $raw, [ 'required_since' => [] ] ) );
		$restart               = $new['enabled'] && ! $old['enabled'];
		$new['required_since'] = [];
		foreach ( self::rules_of( $new ) as $role => $rule ) {
			if ( 'required' === $rule ) {
				$since                          = (int) ( $old['required_since'][ $role ] ?? 0 );
				$new['required_since'][ $role ] = $since > 0 && ! $restart ? $since : time();
			}
		}
		update_option( self::OPTION, $new, true );
		self::$cache = null;
		return self::get();
	}

	/** 所有「必須」的角色從現在重新起算緩衝。 */
	public static function restart_grace(): void {
		$settings                   = self::get();
		$settings['required_since'] = [];
		foreach ( self::rules_of( $settings ) as $role => $rule ) {
			if ( 'required' === $rule ) {
				$settings['required_since'][ $role ] = time();
			}
		}
		update_option( self::OPTION, $settings, true );
		self::$cache = null;
	}

	/**
	 * 依套用對象展開成「角色 => 規則」。沒列到的角色＝off。
	 *
	 * @param array<string,mixed> $settings sanitize() 過的設定。
	 * @return array<string,string>
	 */
	public static function rules_of( array $settings ): array {
		if ( 'custom' === $settings['scope'] ) {
			return $settings['roles'];
		}
		return [ 'administrator' => 'admins_required' === $settings['scope'] ? 'required' : 'optional' ];
	}

	/**
	 * 沒存過就補一份預設值（外掛啟用時、每個請求載入時）。
	 *
	 * 資料庫剛好讀失敗時，get_option() 也說沒有，還會記住「沒有這個選項」，接著 add_option() 就直接蓋掉原本的設定，
	 * 兩步驟等於被關掉。所以先直接問資料庫，確定沒有才寫；有存過、或連有沒有都問不出來，就忘掉剛才的結果重讀。
	 */
	public static function ensure_stored(): void {
		global $wpdb;
		if ( null !== get_option( self::OPTION, null ) ) {
			return;
		}
		self::$cache = null;
		$rows        = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 要問的就是資料庫，不是快取
		if ( '0' === (string) $rows ) {
			add_option( self::OPTION, self::defaults(), '', true );
			return;
		}
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** 驗證器 App 上顯示的網站名稱。 */
	public static function issuer(): string {
		$issuer = self::get()['issuer'];
		if ( '' === $issuer ) {
			$issuer = trim( str_replace( ':', ' ', wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES ) ) );
		}
		if ( '' === $issuer ) {
			$issuer = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		return $issuer;
	}

	/** 換站或測試時清掉這個請求記住的值。 */
	public static function reset(): void {
		self::$cache = null;
	}

	/** @param mixed $role */
	private static function role_slug( $role ): string {
		return is_string( $role ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,60}$/D', $role ) ? $role : '';
	}
}
