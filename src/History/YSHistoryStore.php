<?php
/**
 * 操作歷史的資料存取（v1.13.0）。只有這支會對歷史的資料表下 SQL。
 *
 * - 寫入發生在別人的操作途中：寫完把 $wpdb 的 insert_id、last_error 等還原，別的外掛才不會讀到我們的結果。
 * - 出錯一律吞掉、回 false，並累計沒寫成功的筆數；不讓使用者的操作失敗。
 * - 紀錄表被別人鎖住（備份、整理資料表）時很快放棄：寧可少一筆紀錄，也不讓結帳和付款通知陪著等。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryStore {

	/** 一次 INSERT 最多幾列、大約多大（位元組）：超過資料庫單次能收的大小時連線會直接斷掉，連使用者原本的操作一起失敗。 */
	private const BATCH       = 50;
	private const BATCH_BYTES = 262144;

	/** 一列的 data 最多多大（位元組）。超過時先拿掉最長的前後值，只留欄位名稱。 */
	private const DATA_BYTES = 100000;

	/** 清單上「總共幾筆」最多數到這個數字，超過顯示「超過 N 筆」：幾十萬列時不用每次全部數。 */
	public const COUNT_MAX = 10000;

	/** 等鎖等不到幾次就不再試。一次大約一到兩秒，見 wait_less()。 */
	private const WAITS_MAX = 2;

	/** 這次寫入等不到的次數。merge：要改的那一列被別人拿著，新增通常沒問題；table：整張表被鎖住，剩下的都不寫了。 @var array{merge:int,table:int} */
	private static array $waited = [ 'merge' => 0, 'table' => 0 ];

	/** 可以存的欄位與格式（merge_key 另外處理）。 */
	private const COLUMNS = [
		'created_at'   => '%d',
		'last_at'      => '%d',
		'hits'         => '%d',
		'source'       => '%s',
		'event'        => '%s',
		'level'        => '%s',
		'actor_type'   => '%s',
		'actor_id'     => '%d',
		'actor_label'  => '%s',
		'actor_role'   => '%s',
		'origin'       => '%s',
		'origin_label' => '%s',
		'object_type'  => '%s',
		'object_id'    => '%s',
		'object_label' => '%s',
		'ip'           => '%s',
		'ua'           => '%s',
		'data'         => '%s',
	];

	/**
	 * 寫入一批。有 merge_key 的先找同一件事最近的那一列，找到就加次數。
	 *
	 * @param array<int,array<string,mixed>> $rows YSHistory 整理好的列：欄位同資料表，data 是陣列，
	 *                                             另有 merge_key（null＝不合併）、merge_since（這個時間之後的才算同一件事）、
	 *                                             merge_list（合併時累加的清單）、merge_lock（可能有很多人同時寫同一件，例如登入失敗）、
	 *                                             chain（first＝一定新增一列；follow＝併進同一次操作的前一列，不加次數）。
	 */
	public static function write( array $rows ): bool {
		return [] === $rows || self::quietly( static fn(): bool => self::write_all( $rows ) );
	}

	/**
	 * 現在是不是在別人的資料庫交易裡。
	 *
	 * 交易途中不能改交易的設定，所以拿一句沒有作用的試一次：不在交易裡時，它只是說「下一個交易可以寫入」，本來就可以。
	 * 資料庫看不懂這一句時也當成在交易裡，留到請求結束再寫。
	 */
	public static function in_transaction(): bool {
		global $wpdb;
		return self::quietly( static fn(): bool => false === $wpdb->query( 'SET TRANSACTION READ WRITE' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 有些匯入工具把自動提交關掉，做完沒有開回來：接下來寫的要自己提交，不然一斷線就不見了。
	 * 要在讀寫任何資料表之前問：關掉的時候一讀就會開始交易，分不出是誰的。
	 *
	 * @return bool true＝寫完要呼叫 commit()。別人的交易還開著時不能替他提交，回 false。
	 */
	public static function must_commit(): bool {
		global $wpdb;
		return self::quietly( static fn(): bool => '0' === (string) $wpdb->get_var( 'SELECT @@SESSION.autocommit' ) ) && ! self::in_transaction(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function commit(): void {
		global $wpdb;
		self::quietly( static fn(): bool => false !== $wpdb->query( 'COMMIT' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 這幾篇文章裡，自訂欄位有這個值的是哪幾篇。直接問資料表：有的外掛自己寫資料表，WordPress 的快取裡沒有。
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	public static function posts_with( int $blog, array $ids, string $meta_key, string $value ): array {
		global $wpdb;
		$found = [];
		self::quietly(
			static function () use ( $wpdb, $blog, $ids, $meta_key, $value, &$found ): bool {
				$table = $wpdb->get_blog_prefix( $blog ) . 'postmeta';
				$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$table} WHERE post_id IN ({$marks}) AND meta_key = %s AND meta_value = %s", ...array_merge( $ids, [ $meta_key, $value ] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- 表名由 WordPress 組
				return true;
			}
		);
		return array_map( 'intval', (array) $found );
	}

	/** 在別人的操作途中用資料庫：不印錯誤，做完把 $wpdb 上的結果還原。 */
	private static function quietly( callable $fn ): bool {
		global $wpdb;
		$keep = [];
		foreach ( [ 'insert_id', 'last_error', 'last_query', 'last_result', 'num_rows', 'rows_affected' ] as $name ) {
			$keep[ $name ] = $wpdb->$name;
		}
		$quiet = $wpdb->suppress_errors( true );
		try {
			return $fn();
		} finally {
			$wpdb->suppress_errors( $quiet );
			foreach ( $keep as $name => $value ) {
				$wpdb->$name = $value;
			}
		}
	}

	/** @param array<int,array<string,mixed>> $rows */
	private static function write_all( array $rows ): bool {
		$left  = count( $rows ); // 還沒寫進去的；中途丟例外時就是沒寫成功的筆數
		$ready = false;
		$short = false;
		try {
			$ready = YSHistorySchema::is_ready();
			if ( $ready ) {
				self::$waited = [ 'merge' => 0, 'table' => 0 ];
				$short        = self::wait_less();
				$insert       = [];
				foreach ( self::latest( $rows ) as $i => $found ) {
					if ( null !== $found && ! self::is_hopeless( 'merge' ) && self::merge( $rows[ $i ], $found ) ) {
						--$left;
					} elseif ( ! empty( $rows[ $i ]['merge_lock'] ) ) {
						$left  -= self::insert_all( $insert ); // 前面的先寫，順序才對
						$insert = [];
						$left  -= self::insert_once( $rows[ $i ] ) ? 1 : 0;
					} else {
						$insert[] = $rows[ $i ];
					}
				}
				$left -= self::insert_all( $insert );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // 下面照 $left 記下沒寫成功的筆數。
		} finally {
			if ( $ready && $left > 0 ) {
				self::note_lost( $left );
			}
			if ( $short ) {
				self::wait_as_before();
			}
		}
		return 0 === $left;
	}

	/** 等鎖的時間先縮短成一秒：資料庫預設等一列 50 秒，等一張表要一天。 @return bool 有沒有改成。 */
	private static function wait_less(): bool {
		global $wpdb;
		return false !== $wpdb->query( 'SET @ys_amh_row = @@SESSION.innodb_lock_wait_timeout, @ys_amh_table = @@SESSION.lock_wait_timeout, SESSION innodb_lock_wait_timeout = 1, SESSION lock_wait_timeout = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private static function wait_as_before(): void {
		global $wpdb;
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = @ys_amh_row, SESSION lock_wait_timeout = @ys_amh_table' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** 失敗、又花了快一秒的，是等不到鎖。 */
	private static function count_wait( string $what, float $since ): void {
		if ( microtime( true ) - $since > 0.7 ) {
			++self::$waited[ $what ];
		}
	}

	/** 等過好幾次都等不到，不要再試。 */
	private static function is_hopeless( string $what ): bool {
		return self::$waited[ $what ] >= self::WAITS_MAX;
	}

	/**
	 * 分批寫，每批不超過 BATCH 列、BATCH_BYTES。一批失敗時改一列一列寫：一列有問題，不要連累其他列。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return int 寫進去幾列。
	 */
	private static function insert_all( array $rows ): int {
		$chunks = [];
		$at     = 0;
		$size   = 0;
		foreach ( $rows as $row ) {
			$row['data'] = self::encode( (array) ( $row['data'] ?? [] ) );
			$bytes       = strlen( $row['data'] ) + 1000;
			if ( isset( $chunks[ $at ] ) && ( count( $chunks[ $at ] ) >= self::BATCH || $size + $bytes > self::BATCH_BYTES ) ) {
				++$at;
				$size = 0;
			}
			$chunks[ $at ][] = $row;
			$size           += $bytes;
		}
		$done = 0;
		foreach ( $chunks as $chunk ) {
			if ( self::insert( $chunk ) ) {
				$done += count( $chunk );
				continue;
			}
			foreach ( $chunk as $row ) {
				if ( self::insert( [ $row ] ) || self::insert( [ self::plain_text( $row ) ] ) ) {
					++$done;
				}
			}
		}
		return $done;
	}

	/** 很舊的資料庫編碼（utf8）存不了表情符號這類四個位元組的字，整列會被拒絕：換成 ? 再試一次。 @param array<string,mixed> $row @return array<string,mixed> */
	private static function plain_text( array $row ): array {
		foreach ( $row as $name => $value ) {
			if ( is_string( $value ) ) {
				$row[ $name ] = (string) preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '?', $value );
			}
		}
		return $row;
	}

	/**
	 * 同一件事第一次寫入：很多人同時試密碼時，大家都查不到前一列，會各寫一列。先排隊再查一次；排不到就照樣寫。
	 *
	 * @param array<string,mixed> $row
	 */
	private static function insert_once( array $row ): bool {
		global $wpdb;
		if ( self::is_hopeless( 'table' ) ) {
			return false;
		}
		$name   = 'ys_amh_' . md5( YSHistorySchema::table() . '|' . $row['merge_key'] );
		$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 1 )', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			$found = $locked ? self::latest( [ $row ] )[0] : null;
			return ( null !== $found && self::merge( $row, $found ) ) || 1 === self::insert_all( [ $row ] );
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/** @param array<int,array<string,mixed>> $rows data 已經是文字。 */
	private static function insert( array $rows ): bool {
		global $wpdb;
		if ( self::is_hopeless( 'table' ) ) {
			return false;
		}
		$places = [];
		$values = [];
		foreach ( $rows as $row ) {
			$marks = [];
			foreach ( self::COLUMNS as $column => $format ) {
				$marks[]  = $format;
				$values[] = $row[ $column ] ?? ( '%d' === $format ? 0 : '' );
			}
			if ( empty( $row['merge_key'] ) ) {
				$marks[] = 'NULL';
			} else {
				$marks[]  = '%s';
				$values[] = $row['merge_key'];
			}
			$places[] = '(' . implode( ',', $marks ) . ')';
		}
		$sql  = 'INSERT INTO ' . YSHistorySchema::table() . ' (' . implode( ',', array_keys( self::COLUMNS ) ) . ',merge_key) VALUES ' . implode( ',', $places );
		$at   = microtime( true );
		$done = false !== $wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名與欄名是固定的
		if ( ! $done ) {
			self::count_wait( 'table', $at );
		}
		return $done;
	}

	/**
	 * 每一列要合併到哪一列：同一件事、在合併時間內、最近的那一列。一次查完，不一列查一次。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,null|array<string,mixed>> 鍵同 $rows；null＝沒有。
	 */
	private static function latest( array $rows ): array {
		global $wpdb;
		$since = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $row['merge_key'] ) && 'first' !== ( $row['chain'] ?? '' ) ) {
				$since[ $row['merge_key'] ] = (int) ( $row['merge_since'] ?? 0 );
			}
		}
		$found = [];
		foreach ( array_chunk( $since, 200, true ) as $part ) {
			$marks = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			$start = min( $part );
			$at    = microtime( true );
			$hits  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, created_at, merge_key, level, data FROM ' . YSHistorySchema::table() . " WHERE merge_key IN ({$marks}) AND last_at >= %d AND created_at >= %d ORDER BY id ASC", array_merge( array_map( 'strval', array_keys( $part ) ), [ $start, $start ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			if ( ! is_array( $hits ) || '' !== (string) $wpdb->last_error ) {
				self::count_wait( 'table', $at );
			}
			foreach ( is_array( $hits ) ? $hits : [] as $hit ) {
				if ( (int) $hit['created_at'] >= $since[ $hit['merge_key'] ] ) {
					$found[ $hit['merge_key'] ] = $hit;
				}
			}
		}
		return array_map(
			static function ( array $row ) use ( $found ): ?array {
				return empty( $row['merge_key'] ) ? null : ( $found[ $row['merge_key'] ] ?? null );
			},
			$rows
		);
	}

	/**
	 * 併進既有的那一列：加次數，內容留最後一次的，前後值取最早的舊值與最後的新值。
	 *
	 * @param array<string,mixed> $row
	 * @param array<string,mixed> $found latest() 找到的那一列。
	 */
	private static function merge( array $row, array $found ): bool {
		global $wpdb;
		$old    = self::decode( $found['data'] ?? '' );
		if ( ! empty( $row['merge_joined'] ) && ! self::joins( $old, (array) ( $row['data'] ?? [] ) ) ) {
			return false;
		}
		$new    = self::merge_data( $old, (array) ( $row['data'] ?? [] ), (array) ( $row['merge_list'] ?? [] ) );
		$set    = 'hits = hits + %d, last_at = GREATEST( last_at, %d )';
		$values = [ 'follow' === ( $row['chain'] ?? '' ) ? 0 : (int) $row['hits'], (int) $row['last_at'] ];
		if ( $new !== $old ) {
			$set     .= ', data = %s';
			$values[] = self::encode( $new );
		}
		if ( 'warning' === $row['level'] || ( 'notice' === $row['level'] && 'info' === $found['level'] ) ) {
			$set     .= ', level = %s';
			$values[] = $row['level'];
		}
		$values[] = (int) $found['id'];
		$at       = microtime( true );
		$done     = $wpdb->query( $wpdb->prepare( 'UPDATE ' . YSHistorySchema::table() . " SET {$set} WHERE id = %d", $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 0 列＝那一列剛好被清掉了，改成新增
		if ( false === $done ) {
			self::count_wait( 'merge', $at );
		}
		return 0 < (int) $done;
	}

	/**
	 * 這一筆的舊值就是前一筆的新值。不是的話，中間有別人改過，合在一起會把別人改的也算進來。
	 *
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 */
	private static function joins( array $old, array $new ): bool {
		foreach ( (array) ( $new['changes'] ?? [] ) as $field => $pair ) {
			$last = $old['changes'][ $field ] ?? null;
			if ( null !== $last ? ! YSHistoryDiff::same( $last[1], $pair[0] ) : in_array( $field, (array) ( $old['fields'] ?? [] ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 * @param array<string,mixed> $lists
	 * @return array<string,mixed>
	 */
	private static function merge_data( array $old, array $new, array $lists ): array {
		$args = array_merge( (array) ( $old['args'] ?? [] ), array_diff_key( (array) ( $new['args'] ?? [] ), $lists ) );
		if ( [] !== $args ) {
			$old['args'] = $args;
		}
		if ( '' !== (string) ( $new['text'] ?? '' ) ) {
			$old['text'] = $new['text'];
		}
		$changes = (array) ( $old['changes'] ?? [] );
		$names   = array_fill_keys( array_merge( (array) ( $old['fields'] ?? [] ), (array) ( $new['fields'] ?? [] ) ), true );
		foreach ( (array) ( $new['changes'] ?? [] ) as $field => $pair ) {
			$changes[ $field ] = [ isset( $changes[ $field ] ) ? $changes[ $field ][0] : $pair[0], $pair[1] ];
		}
		foreach ( $changes as $field => $pair ) {
			// 改了又改回來的，跨請求時只留名稱：確實有人動過。
			if ( isset( $names[ $field ] ) || count( $changes ) > YSHistoryMask::FIELDS_MAX || YSHistoryDiff::same( $pair[0], $pair[1] ) ) {
				unset( $changes[ $field ] );
				$names[ $field ] = true;
			}
		}
		unset( $old['changes'], $old['fields'] );
		if ( [] !== $changes ) {
			$old['changes'] = $changes;
		}
		if ( [] !== $names ) {
			$old['fields'] = array_slice( array_map( 'strval', array_keys( $names ) ), 0, YSHistoryMask::NAMES_MAX );
		}
		return self::add_lists( $old, $lists );
	}

	/**
	 * 太大的一列（一次改了很多長文字）：從最長的前後值開始拿掉，只留欄位名稱。
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function fit( array $data ): array {
		$size = strlen( self::encode( $data ) );
		if ( $size <= self::DATA_BYTES || empty( $data['changes'] ) ) {
			return $data;
		}
		$sizes = array_map(
			static function ( $pair ): int {
				return strlen( self::encode( [ $pair ] ) );
			},
			$data['changes']
		);
		arsort( $sizes );
		foreach ( $sizes as $field => $bytes ) {
			if ( $size <= self::DATA_BYTES ) {
				break;
			}
			unset( $data['changes'][ $field ] );
			$data['fields'][] = (string) $field;
			$size            -= $bytes;
		}
		return $data;
	}

	/**
	 * 把值加進 data.args 裡的清單（例如「最近幾個 IP」）：不重複、最新的在最後、最多 5 個。
	 *
	 * @param array<string,mixed> $data
	 * @param array<string,mixed> $lists 清單名稱 => 要加的值（一個或多個）。
	 * @return array<string,mixed>
	 */
	public static function add_lists( array $data, array $lists ): array {
		foreach ( $lists as $name => $items ) {
			$list = array_values( array_filter( (array) ( $data['args'][ $name ] ?? [] ), 'is_scalar' ) );
			foreach ( (array) $items as $item ) {
				if ( is_scalar( $item ) && '' !== (string) $item ) {
					$list   = array_values( array_diff( $list, [ $item ] ) );
					$list[] = $item;
				}
			}
			$data['args'][ $name ] = array_slice( $list, -5 );
		}
		return $data;
	}

	/**
	 * 查詢條件。每一項都可以不給。
	 *
	 * @param array{
	 *     search?:string, search_events?:array<string,string[]>, from?:int, to?:int, created_from?:int, created_to?:int, source?:string, events?:string[],
	 *     level?:string|string[], origin?:string, actor_type?:string, actor_id?:int, members?:bool, object_type?:string, object_id?:string, ip?:string
	 * } $filters search：好幾個詞用空白分開，每個詞都要有；search_events：某個詞另外算哪些事件（畫面上寫「刪除商品」，資料庫裡是代碼）。
	 *            from／to 看最後一次發生的時間；created_from／created_to 看第一次發生的時間（每天的檔案用這個分天）。都是 UTC 秒，含起點、不含終點。
	 * @return array{0:string,1:array<int,mixed>} WHERE 後面的條件與值。
	 */
	private static function where( array $filters ): array {
		global $wpdb;
		$where  = [ '1 = 1' ];
		$values = [];
		foreach ( [ 'from' => 'last_at >= %d', 'to' => 'last_at < %d' ] as $key => $sql ) {
			if ( isset( $filters[ $key ] ) ) {
				$where[]  = $sql;
				$values[] = (int) $filters[ $key ];
			}
		}
		if ( isset( $filters['created_from'] ) ) {
			// 同一列的兩個時間最多差一小時（合併的上限），所以先用有索引的 last_at 縮小範圍。
			$where[]  = 'last_at >= %d AND created_at >= %d';
			$values[] = (int) $filters['created_from'];
			$values[] = (int) $filters['created_from'];
		}
		if ( isset( $filters['created_to'] ) ) {
			$where[]  = 'last_at < %d AND created_at < %d';
			$values[] = (int) $filters['created_to'] + 2 * YSHistory::MERGE_MAX;
			$values[] = (int) $filters['created_to'];
		}
		foreach ( [ 'source', 'level', 'origin', 'actor_type', 'object_type', 'object_id', 'ip' ] as $column ) {
			$any = array_values( array_filter( array_map( 'strval', array_filter( (array) ( $filters[ $column ] ?? [] ), 'is_scalar' ) ), 'strlen' ) );
			if ( [] !== $any ) { // 給好幾個值＝其中一個就算
				$where[] = $column . ( 1 === count( $any ) ? ' = %s' : ' IN (' . implode( ',', array_fill( 0, count( $any ), '%s' ) ) . ')' );
				$values  = array_merge( $values, $any );
			}
		}
		if ( ! empty( $filters['members'] ) ) { // 一般會員：有編號、沒有存帳號名稱
			$where[] = "actor_id > 0 AND actor_label = ''";
		}
		if ( isset( $filters['actor_id'] ) && (int) $filters['actor_id'] > 0 ) {
			$where[]  = 'actor_id = %d';
			$values[] = (int) $filters['actor_id'];
		}
		if ( ! empty( $filters['events'] ) ) {
			$events   = array_values( array_filter( (array) $filters['events'], 'is_string' ) );
			$where[]  = [] === $events ? '1 = 0' : 'event IN (' . implode( ',', array_fill( 0, count( $events ), '%s' ) ) . ')';
			$values   = array_merge( $values, $events );
		}
		foreach ( self::terms( (string) ( $filters['search'] ?? '' ) ) as $term ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			// data 是 JSON：引號與反斜線在裡面會多一個反斜線，照存的樣子找。
			$inside  = '%' . $wpdb->esc_like( substr( self::encode( [ $term ] ), 2, -2 ) ) . '%';
			$one     = [ 'object_label LIKE %s', 'actor_label LIKE %s', 'object_id = %s', 'ip LIKE %s', 'data LIKE %s' ];
			$values  = array_merge( $values, [ $like, $like, ltrim( $term, '#' ), $wpdb->esc_like( $term ) . '%', $inside ] );
			$events  = array_values( array_filter( (array) ( $filters['search_events'][ $term ] ?? [] ), 'is_string' ) );
			if ( [] !== $events ) {
				$one[]  = 'event IN (' . implode( ',', array_fill( 0, count( $events ), '%s' ) ) . ')';
				$values = array_merge( $values, $events );
			}
			$where[] = '( ' . implode( ' OR ', $one ) . ' )';
		}
		return [ implode( ' AND ', $where ), $values ];
	}

	/** 搜尋的字拆成幾個詞（最多 5 個）。 @return string[] */
	public static function terms( string $search ): array {
		$terms = preg_split( '/[\s\x{3000}]+/u', YSHistoryContext::cut( $search, 200 ), -1, PREG_SPLIT_NO_EMPTY );
		return array_slice( array_values( array_unique( is_array( $terms ) ? $terms : [] ) ), 0, 5 );
	}

	/**
	 * 清單，最近的在前。
	 *
	 * @param array<string,mixed> $filters 見 where()。
	 * @return array<int,array<string,mixed>> 每列的 data 已經是陣列。
	 */
	public static function query( array $filters, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return [];
		}
		[ $where, $values ] = self::where( $filters );
		$values[] = max( 1, min( 500, $limit ) );
		$values[] = max( 0, $offset );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . YSHistorySchema::table() . " WHERE {$where} ORDER BY last_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( [ self::class, 'row' ], is_array( $rows ) ? $rows : [] );
	}

	/** 符合的筆數，最多數到 $max + 1。 @param array<string,mixed> $filters */
	public static function count( array $filters, int $max = self::COUNT_MAX ): int {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return 0;
		}
		[ $where, $values ] = self::where( $filters );
		$values[] = $max + 1;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT id FROM ' . YSHistorySchema::table() . " WHERE {$where} LIMIT %d ) t", $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @return null|array<string,mixed> */
	public static function get( int $id ): ?array {
		global $wpdb;
		if ( $id < 1 || ! YSHistorySchema::is_ready() ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . YSHistorySchema::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * 由舊到新一批一批讀，匯出用（不會一次把全部載進記憶體）。
	 *
	 * @param array<string,mixed> $filters 見 where()。
	 * @param callable            $fn      收一列；回 false 就停。
	 * @return int 讀了幾列；讀到一半資料庫出錯回 -1，呼叫的人不可以把它當成「讀完了」。
	 */
	public static function each( array $filters, callable $fn, int $chunk = 1000 ): int {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return -1;
		}
		[ $where, $values ] = self::where( $filters );
		$count = 0;
		$chunk = max( 1, min( 5000, $chunk ) );
		$fresh = time() - YSHistory::MERGE_MAX;
		$time  = 0;
		$last  = 0;
		$seen  = [];
		do {
			$wpdb->last_error = '';
			// 照時間往下翻（有索引），不照編號：只要其中一天時，照編號會把整張表從頭讀一遍。
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . YSHistorySchema::table() . " WHERE {$where} AND last_at >= %d AND ( last_at > %d OR id > %d ) ORDER BY last_at ASC, id ASC LIMIT %d", array_merge( $values, [ $time, $time, $last, $chunk ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				return -1;
			}
			foreach ( $rows as $row ) {
				$time = (int) $row['last_at'];
				$last = (int) $row['id'];
				if ( $time >= $fresh ) { // 讀到一半又發生一次的，時間會往後移：同一列不要給兩次
					if ( isset( $seen[ $last ] ) ) {
						continue;
					}
					$seen[ $last ] = true;
				}
				++$count;
				if ( false === $fn( self::row( $row ) ) ) {
					return $count;
				}
			}
		} while ( count( $rows ) === $chunk );
		return $count;
	}

	/** 出現過的來源（給篩選用）。 @return string[] */
	public static function sources(): array {
		global $wpdb;
		return YSHistorySchema::is_ready() ? array_map( 'strval', (array) $wpdb->get_col( 'SELECT DISTINCT source FROM ' . YSHistorySchema::table() . ' ORDER BY source LIMIT 100' ) ) : []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/** 出現過的操作者（給篩選用；最近的在前）。 @return array<int,array{id:int,label:string,role:string}> */
	public static function actors( int $limit = 200 ): array {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return [];
		}
		// 先用索引找出每個人最近的時間，再回去拿那一列的名稱：幾十萬列時不用整張表讀一遍。
		$table = YSHistorySchema::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT h.actor_id, h.actor_label, h.actor_role FROM ( SELECT actor_id, MAX( last_at ) AS seen FROM {$table} WHERE actor_id > 0 GROUP BY actor_id ) m JOIN {$table} h ON h.actor_id = m.actor_id AND h.last_at = m.seen WHERE h.actor_label <> '' ORDER BY m.seen DESC, h.id DESC LIMIT %d", 5 * max( 1, min( 500, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[ (int) $row['actor_id'] ] = $out[ (int) $row['actor_id'] ] ?? [ 'id' => (int) $row['actor_id'], 'label' => (string) $row['actor_label'], 'role' => (string) $row['actor_role'] ];
		}
		return array_slice( array_values( $out ), 0, $limit );
	}

	/** 跟這個人有關的：他做的、別人對他的帳號做的。由舊到新。 @return array<int,array<string,mixed>> */
	public static function about_user( int $user_id, int $limit, int $offset = 0 ): array {
		global $wpdb;
		if ( $user_id < 1 || ! YSHistorySchema::is_ready() ) {
			return [];
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . YSHistorySchema::table() . " WHERE actor_id = %d OR ( object_type = 'user' AND object_id = %s ) ORDER BY id ASC LIMIT %d OFFSET %d", $user_id, (string) $user_id, $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( [ self::class, 'row' ], is_array( $rows ) ? $rows : [] );
	}

	/** 改寫一列裡的個人資料（抹除個人資料用；紀錄平常不能改）。 @param array<string,mixed> $set 只收名稱、IP、瀏覽器與內容。 */
	public static function rewrite( int $id, array $set ): bool {
		global $wpdb;
		$set = array_intersect_key( $set, array_flip( [ 'actor_label', 'object_label', 'ip', 'ua', 'data' ] ) );
		if ( isset( $set['data'] ) ) {
			$set['data'] = self::encode( (array) $set['data'] );
		}
		return [] !== $set && YSHistorySchema::is_ready() && false !== $wpdb->update( YSHistorySchema::table(), $set, [ 'id' => $id ], '%s', '%d' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** 刪掉最後發生時間在 $before 之前的，一次最多 $limit 列。 @return int 刪了幾列；-1＝出錯。 */
	public static function delete_before( int $before, int $limit = 2000 ): int {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return 0;
		}
		$done = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . YSHistorySchema::table() . ' WHERE last_at < %d ORDER BY last_at ASC LIMIT %d', $before, max( 1, $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return false === $done ? -1 : (int) $done;
	}


	/** 全部幾列、最舊的一列是什麼時候。 @return array{rows:int,oldest:int} */
	public static function totals(): array {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return [ 'rows' => 0, 'oldest' => 0 ];
		}
		$row = $wpdb->get_row( 'SELECT COUNT(*) AS n, MIN( last_at ) AS oldest FROM ' . YSHistorySchema::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return [ 'rows' => (int) ( $row['n'] ?? 0 ), 'oldest' => (int) ( $row['oldest'] ?? 0 ) ];
	}

	/**
	 * 清空資料表。要清空操作歷史請用 YSHistory::clear()，那裡會接著記一筆是誰清空的。
	 *
	 * 先用 TRUNCATE（幾十萬列也是一下子），最多等 5 秒：有人正在用這張表時一直等下去，後面所有要寫紀錄的請求都會跟著卡住。
	 * 沒有權限或等不到就一批一批刪，只刪到按下去那一刻為止的；整張表被鎖住（例如正在備份）時，一樣最多等 5 秒就回報沒清完。
	 */
	public static function clear(): bool {
		global $wpdb;
		if ( ! YSHistorySchema::is_ready() ) {
			return false;
		}
		$table = YSHistorySchema::table();
		$last  = (int) $wpdb->get_var( "SELECT MAX( id ) FROM {$table}" ); // phpcs:ignore WordPress.DB
		$quiet = $wpdb->suppress_errors( true );
		$wait  = (int) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' ); // phpcs:ignore WordPress.DB
		try {
			$wpdb->query( 'SET SESSION lock_wait_timeout = 5' ); // phpcs:ignore WordPress.DB
			$done = false !== $wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB
			if ( $done && $last > 0 ) {
				$wpdb->query( $wpdb->prepare( "ALTER TABLE {$table} AUTO_INCREMENT = %d", $last + 1 ) ); // phpcs:ignore WordPress.DB -- 編號不重複使用
			}
			$stop = microtime( true ) + 20; // 幾十萬列一批一批刪要好幾分鐘，網頁會先逾時：到這裡就回報沒清完，再按一次接著清
			while ( ! $done ) {
				$gone = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d ORDER BY id ASC LIMIT 5000", $last ) ); // phpcs:ignore WordPress.DB
				if ( false === $gone ) {
					return false;
				}
				$done = $gone < 5000;
				if ( ! $done && microtime( true ) >= $stop ) {
					return false;
				}
			}
			return true;
		} finally {
			if ( $wait > 0 ) {
				$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', $wait ) ); // phpcs:ignore WordPress.DB
			}
			$wpdb->suppress_errors( $quiet );
		}
	}

	/** 清空之後，沒寫成功的筆數也重新算。 */
	public static function forget_lost(): void {
		$health = get_option( YSHistorySettings::OPTION_HEALTH, [] );
		if ( is_array( $health ) && isset( $health['lost'] ) ) {
			unset( $health['lost'], $health['last_lost_at'] );
			update_option( YSHistorySettings::OPTION_HEALTH, $health, false );
		}
	}

	/** 沒寫成功的筆數（設定頁顯示）。 @return array{lost:int,last_lost_at:int} */
	public static function health(): array {
		$health = get_option( YSHistorySettings::OPTION_HEALTH, [] );
		$health = is_array( $health ) ? $health : [];
		return [ 'lost' => (int) ( $health['lost'] ?? 0 ), 'last_lost_at' => (int) ( $health['last_lost_at'] ?? 0 ) ];
	}

	/** 表不見了就把版本清掉，下次有管理員打開後台時會重建。直接問表在不在，不看錯誤訊息：訊息的語言看資料庫設定。 */
	private static function note_lost( int $rows ): void {
		global $wpdb;
		$health                 = get_option( YSHistorySettings::OPTION_HEALTH, [] );
		$health                 = is_array( $health ) ? $health : [];
		$health['lost']         = (int) ( $health['lost'] ?? 0 ) + $rows;
		$health['last_lost_at'] = time();
		update_option( YSHistorySettings::OPTION_HEALTH, $health, false );
		$wpdb->last_error = '';
		$table            = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( YSHistorySchema::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null === $table && '' === (string) $wpdb->last_error ) {
			delete_option( YSHistorySettings::OPTION_DB_VERSION );
		}
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private static function row( array $row ): array {
		foreach ( [ 'id', 'created_at', 'last_at', 'hits', 'actor_id' ] as $column ) {
			$row[ $column ] = (int) ( $row[ $column ] ?? 0 );
		}
		$row['data'] = self::decode( $row['data'] ?? '' );
		return $row;
	}

	/** @param array<string,mixed> $data */
	private static function encode( array $data ): string {
		if ( [] === $data ) {
			return '';
		}
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
		return is_string( $json ) ? $json : '';
	}

	/** @param mixed $json @return array<string,mixed> */
	private static function decode( $json ): array {
		$data = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $data ) ? $data : [];
	}
}
