<?php
/**
 * 站上有沒有別的兩步驟外掛正在作用（v1.13.0）。兩套同時開會問兩次，或互相把人鎖在外面。
 *
 * 只在打開功能時擋：已經開著的時候才裝了別的，只提醒，不自動關掉。
 * 看的是「真的會問第二步」，不是有沒有安裝：很多站裝 Wordfence、Solid Security、Shield 只為了防火牆，沒有開它的兩步驟。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorConflicts {

	/** 正在作用的其他兩步驟外掛名稱；沒有就是空陣列。 @return string[] */
	public static function active(): array {
		$found = [];
		foreach (
			[
				'Wordfence'           => [ self::class, 'wordfence' ],
				'Two Factor'          => [ self::class, 'two_factor' ],
				'WP 2FA'              => [ self::class, 'wp_2fa' ],
				'Solid Security'      => [ self::class, 'solid_security' ],
				'miniOrange 2-Factor' => [ self::class, 'miniorange' ],
				'Shield Security'     => [ self::class, 'shield' ],
			] as $name => $check
		) {
			try {
				if ( $check() ) {
					$found[] = $name;
				}
			} catch ( \Throwable $e ) {
				continue; // 別人的外掛改版後查不到，不可以讓整個設定頁打不開。
			}
		}
		/**
		 * 正在作用的其他兩步驟外掛。站上用了這裡認不出來的外掛時可以加進來；加了就不能打開這裡的兩步驟。掛上來的程式出錯時照這裡找到的。
		 *
		 * @param string[] $found
		 */
		$found = YSTwoFactorTrouble::attempt( static fn() => apply_filters( 'ys_admin_menu_2fa_conflicts', $found ), $found );
		return array_values( array_filter( is_array( $found ) ? $found : [], 'is_string' ) );
	}

	/** Wordfence（完整版或單獨的 Login Security）：沒關掉它的兩步驟，而且有人設定過、或有角色被要求。 */
	private static function wordfence(): bool {
		global $wpdb;
		if ( ! defined( 'WORDFENCE_LS_VERSION' ) ) {
			return false;
		}
		$secrets  = $wpdb->base_prefix . 'wfls_2fa_secrets';
		$settings = $wpdb->base_prefix . 'wfls_settings';
		$silent   = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		$off      = $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$settings} WHERE name = %s", 'enable-2fa' ) );
		$used     = $wpdb->get_var( "SELECT 1 FROM {$secrets} LIMIT 1" );
		$required = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$settings} WHERE name LIKE %s AND value NOT IN ('', '0') LIMIT 1", $wpdb->esc_like( 'required-2fa-role.' ) . '%' ) );
		// phpcs:enable
		$wpdb->suppress_errors( $silent );
		return ! in_array( $off, [ '', '0' ], true ) && ( null !== $used || null !== $required );
	}

	/** Two Factor（WordPress 官方貢獻者的外掛）：啟用了就能設定，沒有另外的總開關。 */
	private static function two_factor(): bool {
		return class_exists( '\Two_Factor_Core', false );
	}

	/** WP 2FA：同上。 */
	private static function wp_2fa(): bool {
		return defined( 'WP_2FA_VERSION' );
	}

	/** Solid Security（以前叫 iThemes Security）：兩步驟是一個可以開關的模組。 */
	private static function solid_security(): bool {
		return is_callable( [ '\ITSEC_Modules', 'is_active' ] ) && (bool) \ITSEC_Modules::is_active( 'two-factor' );
	}

	/** miniOrange：外掛啟用、而且它自己的總開關沒關。 */
	private static function miniorange(): bool {
		return self::plugin_active( 'miniorange-2-factor-authentication/' ) && ! in_array( get_option( 'mo2f_activate_plugin', '1' ), [ '0', 0, false ], true );
	}

	/** Shield：防火牆外掛，兩步驟的每一種方式各有開關，有任何一種是開的才算。 */
	private static function shield(): bool {
		if ( ! self::plugin_active( 'wp-simple-firewall/' ) ) {
			return false;
		}
		$names = [ 'enable_google_authenticator', 'enable_email_authentication', 'enable_yubikey', 'enable_u2f', 'enable_passkeys' ];
		foreach ( [ 'icwp_wpsf_opts_all', 'icwp_wpsf_login_protect_options' ] as $option ) {
			$values = get_option( $option );
			$on     = false;
			if ( is_array( $values ) ) {
				array_walk_recursive(
					$values,
					static function ( $value, $key ) use ( $names, &$on ): void {
						$on = $on || ( in_array( $key, $names, true ) && 'Y' === $value );
					}
				);
			}
			if ( $on ) {
				return true;
			}
		}
		return false;
	}

	/** 外掛資料夾開頭是 $folder 的有沒有啟用。 */
	private static function plugin_active( string $folder ): bool {
		foreach ( (array) get_option( 'active_plugins', [] ) as $file ) {
			if ( is_string( $file ) && str_starts_with( $file, $folder ) ) {
				return true;
			}
		}
		return false;
	}
}
