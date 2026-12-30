<?php
/**
 * 兩步驟登入的三張資料表（v1.13.0）：通行密鑰、進行中的第二步、信任的裝置。
 *
 * 能換到登入狀態的東西（挑戰的另一半、裝置的權杖）都只存雜湊：只拿到資料庫的人用不了。
 * 建表的時機同登入次數限制：外掛啟用、有 manage_options 的人打開後台、存設定、WP-CLI。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorSchema {

	public const DB_VERSION = '1';

	/** 建表失敗後多久內不再自動重試（秒）。 */
	private const RETRY_AFTER = 600;

	private const RETRY_KEY = 'ys_admin_menu_2fa_ensure_failed';

	/** @return array{passkeys:string,challenges:string,devices:string} */
	public static function tables(): array {
		global $wpdb;
		return [
			'passkeys'   => $wpdb->prefix . 'ys_admin_menu_2fa_passkeys',
			'challenges' => $wpdb->prefix . 'ys_admin_menu_2fa_challenges',
			'devices'    => $wpdb->prefix . 'ys_admin_menu_2fa_devices',
		];
	}

	public static function is_ready(): bool {
		return self::DB_VERSION === (string) get_option( YSTwoFactorSettings::OPTION_DB_VERSION, '' );
	}

	/** 時間一律是 UTC 的秒數。 @return string[] dbDelta 格式。 */
	public static function sql(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$t       = self::tables();
		return [
			"CREATE TABLE {$t['passkeys']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  cred_hash char(64) NOT NULL,
  credential_id varchar(1400) NOT NULL,
  public_key text NOT NULL,
  sign_count int(10) unsigned NOT NULL DEFAULT 0,
  rp_id varchar(191) NOT NULL DEFAULT '',
  aaguid varchar(36) NOT NULL DEFAULT '',
  transports varchar(100) NOT NULL DEFAULT '',
  synced tinyint(1) NOT NULL DEFAULT 0,
  name varchar(100) NOT NULL DEFAULT '',
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  last_used_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY cred_hash (cred_hash),
  KEY user_id (user_id)
) {$collate};",
			"CREATE TABLE {$t['challenges']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  selector char(32) NOT NULL,
  secret_hash char(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  purpose varchar(12) NOT NULL DEFAULT 'login',
  transport varchar(8) NOT NULL DEFAULT 'cookie',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  pass_check char(64) NOT NULL DEFAULT '',
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  data longtext,
  PRIMARY KEY  (id),
  UNIQUE KEY selector (selector),
  KEY user_id (user_id),
  KEY expires_at (expires_at)
) {$collate};",
			"CREATE TABLE {$t['devices']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  selector char(32) NOT NULL,
  token_hash char(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  pass_check char(64) NOT NULL DEFAULT '',
  name varchar(100) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  last_used_at int(10) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY selector (selector),
  KEY user_id (user_id),
  KEY expires_at (expires_at)
) {$collate};",
		];
	}

	/** admin_init：功能開著、版本不對、有 manage_options、不是 admin-ajax 才建表。先看有沒有開：沒開的站不可以為了版本多查一次。 */
	public static function maybe_ensure(): void {
		if ( ! YSTwoFactorSettings::get()['enabled'] || self::is_ready() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::ensure();
	}

	/**
	 * 讀寫失敗之後呼叫：表真的不見了就把版本拿掉，之後改用暫存、不再每次都撞錯，管理員打開後台時會重建。
	 * 只是暫時的錯誤（連線、磁碟）不動。
	 */
	public static function recheck(): void {
		global $wpdb;
		$silent = $wpdb->suppress_errors( true );
		foreach ( self::tables() as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( null === $found && '' === (string) $wpdb->last_error ) {
				delete_option( YSTwoFactorSettings::OPTION_DB_VERSION );
				break;
			}
		}
		$wpdb->suppress_errors( $silent );
	}

	/** @param bool $force 手動的入口（存設定、外掛啟用、WP-CLI）不管冷卻。 */
	public static function ensure( bool $force = false ): bool {
		global $wpdb;
		if ( ! $force && get_transient( self::RETRY_KEY ) ) {
			return false;
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
			if ( is_readable( $upgrade ) ) {
				require_once $upgrade;
			}
		}
		$ok = function_exists( 'dbDelta' );
		if ( $ok ) {
			try {
				foreach ( self::sql() as $sql ) {
					dbDelta( $sql );
				}
				foreach ( self::tables() as $table ) {
					$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
					$ok    = $ok && is_string( $found ) && 0 === strcasecmp( $found, $table ); // 有些主機的表名一律小寫
				}
			} catch ( \Throwable $e ) {
				$ok = false;
			}
		}
		if ( ! $ok ) {
			set_transient( self::RETRY_KEY, 1, self::RETRY_AFTER );
			return false;
		}
		delete_transient( self::RETRY_KEY );
		update_option( YSTwoFactorSettings::OPTION_DB_VERSION, self::DB_VERSION, true );
		return true;
	}
}
