<?php
/**
 * 上傳紀錄的讀寫（v1.13.0）。
 *
 * 一天只有一列（day 唯一）。要上傳那一天，先用一句有條件的 UPDATE 搶下來；完成時也要還是自己的才寫得進去。
 * 所以兩個排程同時跑、或跑到一半被中斷再重來，都不會有「沒傳完卻記成功」或「同一天兩筆」。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

use YangSheep\AdminMenu\History\YSHistoryStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 自己的資料表；表名由 YSRemoteSchema 給，值一律 prepare
final class YSRemoteUploads {

	/** 已經傳過（之後的處理不影響「這一天已備份」）。 */
	private const FINISHED = "'done','deleted','gone','kept'";

	/**
	 * 搶下這一天。
	 *
	 * @param int $stale 比這個時間（UTC 秒）早開始、還卡在上傳中的，視為中斷，可以接手。
	 * @return string 自己的代號；搶不到（別人正在傳、或已經傳過）回空字串。
	 */
	public static function claim( string $day, int $stale ): string {
		global $wpdb;
		$table = YSRemoteSchema::table();
		$claim = bin2hex( random_bytes( 16 ) );
		$now   = time();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (day, state) VALUES (%s, 'failed')", $day ) );
		$got = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET state = 'doing', claim = %s, claimed_at = %d, tries = tries + 1, error = '' WHERE day = %s AND ( state = 'failed' OR ( state = 'doing' AND claimed_at <= %d ) )",
				$claim,
				$now,
				$day,
				$stale
			)
		);
		return 1 === $got ? $claim : '';
	}

	/**
	 * 記成功。
	 *
	 * @param array{target:string,place:string,file:string,total:int,bytes:int,sha256:string,chain:string,from_at:int,to_at:int,data:array<string,mixed>} $row
	 * @return bool false＝這一天已經被別人接手，這次不算數。
	 */
	public static function finish( string $day, string $claim, array $row ): bool {
		global $wpdb;
		$row['data']        = (string) wp_json_encode( $row['data'] );
		$row['state']       = 'done';
		$row['uploaded_at'] = time();
		return 1 === $wpdb->update( YSRemoteSchema::table(), $row, [ 'day' => $day, 'claim' => $claim, 'state' => 'doing' ] );
	}

	public static function fail( string $day, string $claim, string $error ): void {
		global $wpdb;
		$error = function_exists( 'mb_substr' ) ? mb_substr( $error, 0, 250, 'UTF-8' ) : substr( $error, 0, 250 );
		$wpdb->update( YSRemoteSchema::table(), [ 'state' => 'failed', 'error' => $error ], [ 'day' => $day, 'claim' => $claim, 'state' => 'doing' ] );
	}

	/** @return null|array<string,mixed> */
	public static function find( string $day ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . YSRemoteSchema::table() . ' WHERE day = %s', $day ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/** 最後一個已經備份好的日子。 @param int $until 比這個時間（UTC 秒）晚才開始傳的不算。 @return null|array<string,mixed> */
	public static function last( int $until = PHP_INT_MAX ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . YSRemoteSchema::table() . ' WHERE state IN (' . self::FINISHED . ') AND claimed_at <= %d ORDER BY day DESC LIMIT 1', $until ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/** 有沒有比這個時間（UTC 秒）晚才開始傳的。看 claimed_at：日期可能是對的，上傳時間在傳到一半中斷時是空的。 */
	public static function has_after( int $time ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . YSRemoteSchema::table() . ' WHERE claimed_at > %d LIMIT 1', $time ) );
	}

	/** 把那些整列拿掉。 */
	public static function forget_after( int $time ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . YSRemoteSchema::table() . ' WHERE claimed_at > %d', $time ) );
	}

	/**
	 * 傳好之後，資料庫裡又多出紀錄的最早一天：傳的時候那一天其實還沒過完，那一份不完整。
	 *
	 * @param int $since 只看這個時間（UTC 秒）之後結束的日子。
	 * @return null|array<string,mixed>
	 */
	public static function outgrown( int $since ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . YSRemoteSchema::table() . " WHERE state = 'done' AND to_at > %d ORDER BY day ASC", $since ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$row = self::hydrate( $row );
			if ( YSHistoryStore::count( [ 'created_from' => $row['from_at'], 'created_to' => $row['to_at'] ], $row['total'] ) > $row['total'] ) {
				return $row;
			}
		}
		return null;
	}

	/** 從這一天起都當成沒傳過。 */
	public static function forget_from( string $day ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . YSRemoteSchema::table() . ' WHERE day >= %s', $day ) );
	}

	/** 到期、還在現在這個目的地的。 @return array<int,array<string,mixed>> */
	public static function expired( string $before, string $target, string $place, int $limit ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . YSRemoteSchema::table() . " WHERE state = 'done' AND day < %s AND target = %s AND place = %s ORDER BY day ASC LIMIT %d", $before, $target, $place, $limit ),
			ARRAY_A
		);
		return array_map( [ self::class, 'hydrate' ], is_array( $rows ) ? $rows : [] );
	}

	/** 刪除到期檔案之後的結果。 */
	public static function mark( int $id, string $state ): void {
		global $wpdb;
		$wpdb->update( YSRemoteSchema::table(), [ 'state' => $state, 'deleted_at' => time() ], [ 'id' => $id, 'state' => 'done' ] );
	}

	/** 給畫面看的，新的在前面。 @return array<int,array<string,mixed>> */
	public static function recent( int $limit, int $offset = 0 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . YSRemoteSchema::table() . ' ORDER BY day DESC LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A );
		return array_map( [ self::class, 'hydrate' ], is_array( $rows ) ? $rows : [] );
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSRemoteSchema::table() );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function hydrate( array $row ): array {
		foreach ( [ 'id', 'total', 'bytes', 'from_at', 'to_at', 'tries', 'claimed_at', 'uploaded_at', 'deleted_at' ] as $name ) {
			$row[ $name ] = (int) ( $row[ $name ] ?? 0 );
		}
		$data        = json_decode( (string) ( $row['data'] ?? '' ), true );
		$row['data'] = is_array( $data ) ? $data : [];
		return $row;
	}
}
