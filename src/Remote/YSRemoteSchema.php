<?php
/**
 * 遠端備份的上傳紀錄表（v1.13.0）：一天一列。
 *
 * 只在店家儲存設定、按測試或立即上傳時建表（都要有權限）；排程不建，沒有表就不上傳並留下說明。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSRemoteSchema {

	/** 資料表版本。結構改了就加一（只新增欄位與索引，不改舊的）。 */
	public const DB_VERSION = '1';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ys_admin_menu_history_uploads';
	}

	public static function is_ready(): bool {
		return self::DB_VERSION === (string) ( YSRemoteSettings::state()['db_version'] ?? '' );
	}

	/**
	 * - day：網站時區的日期，唯一：同一天不會有兩筆。
	 * - state：doing 上傳中、done 已上傳、failed 沒成功、deleted 到期刪除、gone 遠端已經不在、kept 跟紀錄對不上所以沒刪。
	 * - place：存在哪裡的代號（主機＋資料夾），換過主機後舊的檔案不會去新主機上找。
	 * - claim：誰在上傳這一天。完成時要對得上，才算數。
	 * - data：兩個檔案各自的遠端編號、大小、內容識別（JSON）。
	 */
	public static function sql(): string {
		global $wpdb;
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day char(10) NOT NULL DEFAULT '',
  state varchar(8) NOT NULL DEFAULT '',
  target varchar(8) NOT NULL DEFAULT '',
  place char(64) NOT NULL DEFAULT '',
  file varchar(191) NOT NULL DEFAULT '',
  total int(10) unsigned NOT NULL DEFAULT 0,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  sha256 char(64) NOT NULL DEFAULT '',
  chain char(64) NOT NULL DEFAULT '',
  from_at int(10) unsigned NOT NULL DEFAULT 0,
  to_at int(10) unsigned NOT NULL DEFAULT 0,
  tries int(10) unsigned NOT NULL DEFAULT 0,
  claim char(32) NOT NULL DEFAULT '',
  claimed_at int(10) unsigned NOT NULL DEFAULT 0,
  uploaded_at int(10) unsigned NOT NULL DEFAULT 0,
  deleted_at int(10) unsigned NOT NULL DEFAULT 0,
  error varchar(255) NOT NULL DEFAULT '',
  data longtext,
  PRIMARY KEY  (id),
  UNIQUE KEY day (day),
  KEY state_day (state,day)
) {$collate};";
	}

	/** 建表。成功才寫版本。 */
	public static function ensure(): bool {
		global $wpdb;
		if ( self::is_ready() ) {
			return true;
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
			if ( is_readable( $upgrade ) ) {
				require_once $upgrade;
			}
		}
		try {
			dbDelta( self::sql() );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( ! is_string( $found ) || 0 !== strcasecmp( $found, self::table() ) ) { // 有些主機的表名一律小寫
			return false;
		}
		YSRemoteSettings::set_state( [ 'db_version' => self::DB_VERSION ] );
		return true;
	}
}
