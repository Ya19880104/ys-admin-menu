<?php
/**
 * v1.15.0：除了 WPS Hide Login，站上還有誰在改登入網址。
 *
 * 只認得出來就好：這些外掛還有別的功能，不能整支停用，請店家自己到那支外掛關掉。
 *
 * @package YangSheep\AdminMenu\Takeover\HideLogin
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\HideLogin;

defined( 'ABSPATH' ) || exit;

final class YSLoginRivals {

	/** @return string[] 啟用中、而且真的打開了「改登入網址」的外掛名稱。 */
	public static function names(): array {
		$folders = [];
		foreach ( (array) get_option( 'active_plugins', [] ) as $file ) {
			$folders[ strtok( (string) $file, '/' ) ] = true;
		}
		$out = [];
		foreach ( self::known() as [ $name, $dirs, $is_on ] ) {
			if ( [] !== array_intersect_key( array_flip( $dirs ), $folders ) && $is_on() ) {
				$out[] = $name;
			}
		}
		if ( class_exists( 'LoginPress_Pro', false ) && '' !== self::text( 'loginpress_hidelogin', 'rename_login_slug' ) ) {
			$out[] = 'LoginPress Pro';
		}
		return $out;
	}

	/** 有客製程式改 WPS Hide Login 的網址或登入後去哪裡；LoginPress 自己掛的那一個不算。 */
	public static function custom_code(): bool {
		if ( false !== has_filter( 'wps_hide_login_home_url' ) ) {
			return true;
		}
		$hook = $GLOBALS['wp_filter']['whl_logged_in_redirect'] ?? null;
		foreach ( is_object( $hook ) ? $hook->callbacks : [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$owner = is_array( $callback['function'] ) ? $callback['function'][0] : '';
				if ( 'LoginPress_Compatibility' !== ( is_object( $owner ) ? get_class( $owner ) : $owner ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return array<int,array{0:string,1:string[],2:callable}> 名稱、資料夾、有沒有打開。 */
	private static function known(): array {
		return [
			[ 'Rename wp-login.php', [ 'rename-wp-login' ], static fn(): bool => true ],
			[ 'All In One Login', [ 'change-wp-admin-login' ], static fn(): bool => 'on' === get_option( 'aio_login__cwpal_enable' ) ],
			[ 'Admin and Site Enhancements', [ 'admin-site-enhancements', 'admin-site-enhancements-pro' ], static fn(): bool => self::on( 'admin_site_enhancements', 'change_login_url' ) && '' !== self::text( 'admin_site_enhancements', 'custom_login_slug' ) ],
			[ 'All-In-One Security', [ 'all-in-one-wp-security-and-firewall' ], static fn(): bool => self::on( 'aio_wp_security_configs', 'aiowps_enable_rename_login_page' ) ],
			[ 'Solid Security', [ 'better-wp-security', 'ithemes-security-pro' ], static fn(): bool => ! empty( self::value( 'itsec-storage', 'hide-backend' )['enabled'] ) ],
			[ 'SiteGround Security', [ 'sg-security' ], static fn(): bool => 'custom' === get_option( 'sg_security_login_type' ) ],
			[ 'SiteGuard', [ 'siteguard' ], static fn(): bool => self::on( 'siteguard_config', 'renamelogin_enable' ) ],
			[ 'WP Ghost', [ 'hide-my-wp', 'hide-my-wp-pack' ], static fn(): bool => ! in_array( self::text( 'hmwp_options', 'hmwp_login_url' ), [ '', 'wp-login.php' ], true ) && 'default' !== self::text( 'hmwp_options', 'hmwp_mode' ) ],
			[ 'WP Hide & Security Enhancer', [ 'wp-hide-security-enhancer', 'wp-hide-security-enhancer-pro' ], static fn(): bool => self::deep( get_option( 'wph_settings', [] ), 'new_wp_login_php' ) ],
			[ 'Defender', [ 'defender-security', 'wp-defender' ], static fn(): bool => self::on( 'wd_masking_login_settings', 'enabled' ) && '' !== self::text( 'wd_masking_login_settings', 'mask_url' ) ],
			[ 'Loginizer', [ 'loginizer-security' ], static fn(): bool => '' !== self::text( 'loginizer_security', 'login_slug' ) ],
			[ 'Really Simple Security', [ 'really-simple-ssl', 'really-simple-ssl-pro' ], static fn(): bool => self::on( 'rsssl_options', 'change_login_url_enabled' ) ],
			[ 'Hide login page', [ 'hide-login-page' ], static fn(): bool => ! empty( get_option( 'wbcr_hlp_hide_login_path' ) ) ],
			[ 'Hide Login+', [ 'hide-login' ], static fn(): bool => ! empty( get_option( 'hide_login_slug' ) ) ],
		];
	}

	/** 選項裡的一格；有的外掛存成 JSON 字串。 @return mixed */
	private static function value( string $option, string $key ) {
		$all = get_option( $option, [] );
		$all = is_string( $all ) ? json_decode( $all, true ) : $all;
		return is_array( $all ) ? ( $all[ $key ] ?? null ) : null;
	}

	private static function on( string $option, string $key ): bool {
		$value = self::value( $option, $key );
		return ! empty( $value ) && 'off' !== $value && 'no' !== $value;
	}

	private static function text( string $option, string $key ): string {
		$value = self::value( $option, $key );
		return is_string( $value ) ? trim( $value ) : '';
	}

	/** @param mixed $data */
	private static function deep( $data, string $key ): bool {
		foreach ( is_array( $data ) ? $data : [] as $name => $value ) {
			if ( ( $key === $name && ! empty( $value ) ) || ( is_array( $value ) && self::deep( $value, $key ) ) ) {
				return true;
			}
		}
		return false;
	}
}
