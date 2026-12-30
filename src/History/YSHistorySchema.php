<?php
/**
 * 操作歷史的資料表（v1.13.0）：一筆事件一列，前後差異放在 data（JSON）。
 *
 * 只在有權限的地方建表：外掛啟用、有 manage_options 的人打開後台、存設定、WP-CLI。前台、登入頁、REST、排程一律不建。
 * 表還沒建好時不記錄，也不影響原本的操作。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistorySchema {

	/** 資料表版本。結構改了就加一（只新增欄位與索引，不改舊的）。 */
	public const DB_VERSION = '1';

	/** 建表失敗後多久內不再自動重試（秒）。 */
	public const RETRY_AFTER = 600;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ys_admin_menu_history';
	}

	/** 資料表是不是目前的版本。 */
	public static function is_ready(): bool {
		return self::DB_VERSION === (string) get_option( YSHistorySettings::OPTION_DB_VERSION, '' );
	}

	/**
	 * 資料表在不在，直接問資料庫。平常看 is_ready() 就好；網站搬家只搬一部分時，記下的版本跟實際的表可能對不上。
	 *
	 * @return null|bool null＝資料庫沒有回答，不知道。
	 */
	public static function exists(): ?bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
		if ( is_string( $found ) && 0 === strcasecmp( $found, self::table() ) ) { // 有些主機的表名一律小寫
			return true;
		}
		return '' === (string) $wpdb->last_error ? false : null;
	}

	/**
	 * dbDelta 格式的建表語句。時間一律是 UTC 的秒數。
	 * - created_at 第一次發生、last_at 最後一次發生、hits 次數：短時間內重複的同一件事合併成一列。
	 * - merge_key：合併用的鍵（md5），NULL＝不合併。
	 */
	public static function sql(): string {
		global $wpdb;
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  last_at int(10) unsigned NOT NULL DEFAULT 0,
  hits int(10) unsigned NOT NULL DEFAULT 1,
  source varchar(32) NOT NULL DEFAULT '',
  event varchar(64) NOT NULL DEFAULT '',
  level varchar(8) NOT NULL DEFAULT 'info',
  actor_type varchar(8) NOT NULL DEFAULT '',
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  actor_label varchar(100) NOT NULL DEFAULT '',
  actor_role varchar(64) NOT NULL DEFAULT '',
  origin varchar(12) NOT NULL DEFAULT '',
  origin_label varchar(64) NOT NULL DEFAULT '',
  object_type varchar(40) NOT NULL DEFAULT '',
  object_id varchar(64) NOT NULL DEFAULT '',
  object_label varchar(191) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  ua varchar(191) NOT NULL DEFAULT '',
  merge_key char(32) DEFAULT NULL,
  data longtext,
  PRIMARY KEY  (id),
  KEY last_at (last_at),
  KEY source_last (source,last_at),
  KEY event_last (event,last_at),
  KEY level_last (level,last_at),
  KEY actor_last (actor_id,last_at),
  KEY object_last (object_type,object_id,last_at),
  KEY merge_last (merge_key,last_at)
) {$collate};";
	}

	/**
	 * admin_init：版本不對、有 manage_options、不是 admin-ajax 才建表。
	 */
	public static function maybe_ensure(): void {
		if ( ! YSHistorySettings::enabled() || self::is_ready() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::ensure();
	}

	/**
	 * 唯一建表的地方。成功才寫版本；失敗記下時間，10 分鐘內不再自動重試。
	 *
	 * @param bool $force 手動的入口（存設定、外掛啟用、WP-CLI）不管冷卻。
	 */
	public static function ensure( bool $force = false ): bool {
		global $wpdb;

		$health = get_option( YSHistorySettings::OPTION_HEALTH, [] );
		$failed = is_array( $health ) ? (int) ( $health['ensure_failed_at'] ?? 0 ) : 0;
		if ( ! $force && $failed > 0 && time() - $failed < self::RETRY_AFTER ) {
			return false;
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
			if ( is_readable( $upgrade ) ) {
				require_once $upgrade;
			}
		}
		$ok = false;
		if ( function_exists( 'dbDelta' ) ) {
			try {
				dbDelta( self::sql() );
				$ok = true === self::exists();
			} catch ( \Throwable $e ) {
				$ok = false;
			}
		}
		$health = is_array( $health ) ? $health : [];
		if ( ! $ok ) {
			$health['ensure_failed_at'] = time();
			update_option( YSHistorySettings::OPTION_HEALTH, $health, false );
			return false;
		}
		if ( isset( $health['ensure_failed_at'] ) ) {
			unset( $health['ensure_failed_at'] );
			update_option( YSHistorySettings::OPTION_HEALTH, $health, false );
		}
		update_option( YSHistorySettings::OPTION_DB_VERSION, self::DB_VERSION, true );
		return true;
	}
}
