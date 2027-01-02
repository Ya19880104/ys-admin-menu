<?php
/**
 * 每天把操作歷史備份到別的地方（v1.13.0）。
 *
 * - 一天一個檔案，從最早還沒備份的那天開始一天一天傳；中間有一天失敗就停在那天，下次從那天接著傳，不會跳過。
 * - 每一天都要「對方收到的跟原本一字不差」才記成功（各目的地的 put() 負責確認）。
 * - 遠端已經有同名的檔案時，內容是同一份才蓋掉，不然另存一份（pick_name()）：還原過資料庫的網站，不會用缺了紀錄的檔案蓋掉完整的。
 * - 同一時間只有一個在跑（資料庫的鎖）；鎖不能用、或傳到一半鎖掉了，靠每一天自己的認領（YSRemoteUploads::claim()）擋住。
 * - 到期的檔案只刪自己有紀錄，而且檔名、大小、內容識別都對得上的；同一個資料夾的其他檔案不列出、不碰。
 * - 主機的時間跑掉過就先停下來，不傳也不刪，等時間連續幾天都對了再自己接著傳（YSRemoteClock）。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\History\YSHistoryStore;
use YangSheep\AdminMenu\Security\YSLoginGuardStore;

defined( 'ABSPATH' ) || exit;

final class YSRemoteBackup {

	/** 每天上傳的排程。漏掉太多天、一次補不完時，另外排一次帶參數 more 的。 */
	public const CRON_HOOK = 'ys_admin_menu_history_upload';

	/** 一次最多補幾天。 */
	public const BATCH = 7;

	/** 連續幾天失敗要提醒。 */
	public const WARN_DAYS = 3;

	/** 按「測試連線」成功也不能證明已經好了的錯誤。 */
	private const NOT_TESTED = [ 'full', 'clock_jump', 'clock_early', 'clock_off', 'read_failed', 'mismatch', 'cut_off' ];

	/** 資料庫最多為了還沒備份的留幾天（YSHistorySettings 的上限）；更早的已經不在了，不用做空檔案。 */
	private const MAX_DAYS = 90;

	/** 一天結束後多久才算定案（秒）：午夜前開始的同一件事最多會合併到一小時後。再留 10 分鐘。 */
	private const SETTLE = 4200;

	/** 上傳時間分散在當地 01:10～04:50（從午夜算的分鐘數）。 */
	private const SLOT_FROM = 70;
	private const SLOT_SPAN = 221;

	/** 鎖不能用的主機：上傳中超過這麼久沒完成，才當成中斷（秒）。 */
	private const STALE = 3600;

	/** 驗證檔不會超過這麼大（位元組）；更大的不是自己放的，不下載。 */
	private const JSON_MAX = 65536;

	/** 傳過的日子，幾天以內的要回頭核對筆數。 */
	private const RECHECK = 31;

	/** 一次最多刪幾天的到期檔案。 */
	private const EXPIRE_BATCH = 30;

	/** @var array<string,class-string<YSRemoteTarget>> */
	private const TARGETS = [ 'ftp' => YSFtpTarget::class, 's3' => YSS3Target::class, 'google' => YSGoogleDriveTarget::class ];

	public static function register(): void {
		add_action( self::CRON_HOOK, [ self::class, 'run_cron' ] );
		if ( is_admin() && YSRemoteSettings::enabled() ) {
			add_action( 'admin_init', [ self::class, 'ensure_schedule' ] );
		}
	}

	/** @return class-string<YSRemoteTarget> */
	public static function target( string $id = '' ): string {
		return self::TARGETS[ '' !== $id ? $id : YSRemoteSettings::get()['target'] ] ?? YSFtpTarget::class;
	}

	/* ─────────────────────────── 排程 ─────────────────────────── */

	/** 這個網站的上傳時間（從當地午夜算的分鐘數）：照網址分散，很多網站不會同一分鐘擠在一起。 */
	public static function slot(): int {
		return self::SLOT_FROM + ( crc32( home_url( '/' ) ) & 0x7fffffff ) % self::SLOT_SPAN;
	}

	/** 下一次的上傳時間（UTC 秒）。 */
	public static function next_time(): int {
		$slot = self::slot();
		$at   = self::local( time() )->setTime( intdiv( $slot, 60 ), $slot % 60 );
		return $at->getTimestamp() > time() ? $at->getTimestamp() : $at->modify( '+1 day' )->getTimestamp();
	}

	/** 開著就要有排程；換了時區、夏令時間、或主機時間跑掉時排到很久以後的，重新排。 */
	public static function ensure_schedule(): void {
		if ( ! YSRemoteSettings::enabled() ) {
			self::unschedule();
			return;
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( max( (int) $next, (int) wp_next_scheduled( self::CRON_HOOK, [ 'more' ] ) ) > time() + 2 * DAY_IN_SECONDS ) {
			wp_unschedule_hook( self::CRON_HOOK );
			$next = false;
		}
		if ( false !== $next ) {
			$local = ( new \DateTimeImmutable( '@' . $next ) )->setTimezone( wp_timezone() );
			if ( $next <= time() || (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' ) === self::slot() ) {
				return;
			}
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		wp_schedule_event( self::next_time(), 'daily', self::CRON_HOOK );
	}

	/** 停用外掛、關掉遠端備份時拿掉排程（包括續傳的那一種），並清掉上次中途當掉留下的暫存檔。 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::CRON_HOOK );
		YSRemoteDayFile::sweep_mine();
	}

	/** 排程進來的。 */
	public static function run_cron(): void {
		if ( ! YSRemoteSettings::enabled() ) {
			self::unschedule();
			return;
		}
		$result = self::run( 240 );
		self::continue_later( $result );
		self::ensure_schedule();
	}

	/** 還沒補完：幾分鐘後接著補。 @param array{done:int,left:int,error:?\WP_Error} $result */
	public static function continue_later( array $result ): void {
		if ( $result['left'] > 0 && null === $result['error'] && ! wp_next_scheduled( self::CRON_HOOK, [ 'more' ] ) ) {
			wp_schedule_single_event( time() + 300, self::CRON_HOOK, [ 'more' ] );
		}
	}

	/* ─────────────────────────── 上傳 ─────────────────────────── */

	/**
	 * 上傳還沒備份的日子，再刪掉遠端到期的。
	 *
	 * @param int $seconds 超過這個時間就不再開始下一天。
	 * @return array{done:int,left:int,error:?\WP_Error} left：還有幾天沒傳。
	 */
	public static function run( int $seconds, int $days = self::BATCH ): array {
		$result = [ 'done' => 0, 'left' => 0, 'error' => null ];
		if ( ! YSRemoteSettings::enabled() ) {
			return $result;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- 有些主機停用這個函式；上傳要的時間比一般頁面長
		}
		ignore_user_abort( true );

		$lock = YSLoginGuardStore::get_lock( self::lock_name() );
		if ( 0 === $lock ) {
			$result['error'] = YSRemoteErrors::make( 'busy' );
			return $result;
		}
		$target = self::target();
		if ( ! YSRemoteClock::too_early( time() ) ) {
			YSRemoteSettings::set_state( [ 'clock' => YSRemoteClock::tick( YSRemoteSettings::state()['clock'] ?? null, time() ) ] );
		}
		try {
			YSRemoteDayFile::sweep();
			$result = self::work( $target, $seconds, $days, 1 === $lock ? time() : time() - self::STALE );
		} catch ( \Throwable $e ) {
			$result['error'] = YSRemoteErrors::make( 'read_failed' );
		} finally {
			$target::close();
			YSRemoteDayFile::clear();
			if ( 1 === $lock ) {
				YSLoginGuardStore::release_lock( self::lock_name() );
			}
		}
		if ( null === $result['error'] ) {
			self::note_success();
		} elseif ( 'busy' !== $result['error']->get_error_code() ) {
			self::note_failure( $result['error'] );
		}
		return $result;
	}

	/**
	 * @param class-string<YSRemoteTarget> $target
	 * @return array{done:int,left:int,error:?\WP_Error}
	 */
	private static function work( string $target, int $seconds, int $days, int $stale ): array {
		$result = [ 'done' => 0, 'left' => 0, 'error' => self::blocked( $target ) ?? self::clock_problem() ];
		if ( null !== $result['error'] ) {
			$result['left'] = YSRemoteSchema::is_ready() ? self::due()['left'] : 0;
			return $result;
		}
		$until          = time() + $seconds;
		$due            = self::due();
		$result['left'] = $due['left'];
		$connected      = $target::connect();
		if ( is_wp_error( $connected ) ) {
			$result['error'] = $connected;
			return $result;
		}
		while ( $due['left'] > 0 && $result['done'] < $days && ( 0 === $result['done'] || time() < $until ) ) {
			$error = self::upload_day( $target, $due, $stale );
			if ( null !== $error ) {
				$result['error'] = $error;
				return $result;
			}
			++$result['done'];
			$due            = self::due();
			$result['left'] = $due['left'];
		}
		self::delete_expired( $target, max( $until, time() + 10 ) );
		return $result;
	}

	/** 現在就知道不能傳的原因。 @param class-string<YSRemoteTarget> $target */
	private static function blocked( string $target ): ?\WP_Error {
		if ( '' !== $target::unavailable_reason() ) {
			return YSRemoteErrors::make( 'unavailable', [ $target::unavailable_reason() ] );
		}
		$ready = 'google' === $target::id() ? YSGoogleAuth::recheck() : null;
		$ready = $ready ?? $target::configured();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		return YSRemoteSchema::is_ready() ? null : YSRemoteErrors::make( 'no_table' );
	}

	/**
	 * 主機的時間不能相信時的原因。上傳紀錄裡有未來才開始傳的日子，就是時間跑掉過：那幾天記的成功不算數。
	 * 等現在的時間可信了，把它們整列拿掉（留著的話，未來的日子會一直排在紀錄最上面），從真正的最後一天接著傳。
	 * 只快了幾天的，真的時間很快就追上，從時間看不出來；改看筆數，傳完之後又多出紀錄的那一天起重傳。
	 */
	private static function clock_problem(): ?\WP_Error {
		$now = time();
		if ( YSRemoteClock::too_early( $now ) ) {
			return YSRemoteErrors::make( 'clock_early', [ self::today() ] );
		}
		if ( YSRemoteUploads::has_after( YSRemoteClock::soon( $now ) ) ) {
			$wait = YSRemoteClock::wait( YSRemoteSettings::state()['clock'] ?? null );
			if ( $wait > 0 ) {
				return YSRemoteErrors::make( 'clock_jump', [ (string) $wait ] );
			}
			YSRemoteUploads::forget_after( YSRemoteClock::soon( $now ) );
		}
		$short = YSRemoteUploads::outgrown( $now - self::RECHECK * DAY_IN_SECONDS );
		if ( null !== $short ) {
			YSRemoteUploads::forget_from( $short['day'] );
		}
		return null;
	}

	/**
	 * @param class-string<YSRemoteTarget> $target
	 * @param array{day:string,from:int,to:int,left:int,previous:?array<string,mixed>} $due
	 */
	private static function upload_day( string $target, array $due, int $stale ): ?\WP_Error {
		$day   = $due['day'];
		$claim = YSRemoteUploads::claim( $day, $stale );
		if ( '' === $claim ) {
			return YSRemoteErrors::make( 'busy' );
		}
		$file = YSRemoteDayFile::make(
			$day,
			$due['from'],
			$due['to'],
			$due['previous'],
			static function ( string $name, string $chain ) use ( $target ) {
				return self::pick_name( $target, $name, $chain );
			}
		);
		if ( is_wp_error( $file ) ) {
			YSRemoteUploads::fail( $day, $claim, $file->get_error_message() );
			return $file;
		}
		$data  = [];
		$bytes = [ 'json' => (int) filesize( $file['json'] ), 'csv' => $file['bytes'] ]; // 先量：別的分頁剛好關掉遠端備份的話，傳完時暫存檔已經被清掉
		foreach ( [ 'json', 'csv' ] as $kind ) { // 先傳驗證檔：傳到一半中斷時，下次才認得出遠端那份是自己的
			$remote = $target::put( $file[ $kind ], $file['file'] . '.' . $kind );
			$info   = is_wp_error( $remote ) ? $remote : $target::info( $remote );
			if ( null === $info ) {
				$info = YSRemoteErrors::make( 'mismatch' );
			}
			if ( is_wp_error( $info ) ) {
				YSRemoteUploads::fail( $day, $claim, $info->get_error_message() );
				return $info;
			}
			$data[ $kind ] = [ 'remote' => $remote, 'bytes' => $bytes[ $kind ], 'tag' => $info['tag'] ];
		}
		$done = YSRemoteUploads::finish(
			$day,
			$claim,
			[
				'target'  => $target::id(),
				'place'   => $target::place(),
				'file'    => $file['file'],
				'total'   => $file['total'],
				'bytes'   => $file['bytes'],
				'sha256'  => $file['sha256'],
				'chain'   => $file['chain'],
				'from_at' => $due['from'],
				'to_at'   => $due['to'],
				'data'    => $data,
			]
		);
		if ( $done ) {
			foreach ( $data as $kind => $one ) {
				$target::tidy( $file['file'] . '.' . $kind, $one['remote'] );
			}
		} else {
			self::step_back( $target, $day, $data );
		}
		wp_delete_file( $file['csv'] );
		wp_delete_file( $file['json'] );
		return null;
	}

	/**
	 * 這一天要用的檔名。遠端已經有同名的檔案時，chain 一樣（同一份內容，通常是上次傳到一半的）才用原本的檔名；
	 * 不一樣、或看不出來，就在後面加上 chain 的前 8 碼另存。用 chain 不用時間：同樣的內容重傳幾次都是同一個檔名。
	 *
	 * @param class-string<YSRemoteTarget> $target
	 * @return string|\WP_Error
	 */
	private static function pick_name( string $target, string $name, string $chain ) {
		$other = $name . '-' . substr( $chain, 0, 8 );
		$json  = $target::find( $name . '.json' );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		if ( null === $json ) {
			$csv = $target::find( $name . '.csv' );
			return is_wp_error( $csv ) ? $csv : ( null === $csv ? $name : $other );
		}
		$found = '' !== $json ? self::remote_chain( $target, $json ) : '';
		if ( is_wp_error( $found ) ) {
			return 'no_read' === $found->get_error_code() ? $other : $found;
		}
		return $chain === $found ? $name : $other;
	}

	/**
	 * 遠端那份驗證檔裡的 chain；讀不懂回空字串。
	 *
	 * @param class-string<YSRemoteTarget> $target
	 * @return string|\WP_Error
	 */
	private static function remote_chain( string $target, string $remote ) {
		$info = $target::info( $remote );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( null === $info || $info['size'] < 0 || $info['size'] > self::JSON_MAX ) {
			return '';
		}
		$local = YSRemoteDayFile::temp();
		$got   = '' !== $local ? $target::get( $remote, $local ) : YSRemoteErrors::make( 'temp_failed' );
		$data  = is_wp_error( $got ) ? null : json_decode( (string) file_get_contents( $local, false, null, 0, self::JSON_MAX ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 自己的暫存檔
		if ( '' !== $local ) {
			wp_delete_file( $local );
		}
		if ( is_wp_error( $got ) ) {
			return $got;
		}
		return is_array( $data ) && is_string( $data['chain'] ?? null ) ? $data['chain'] : '';
	}

	/**
	 * 傳完才發現這一天已經被別人接手（鎖中途掉了）：別人記的是另一份的話，把自己多傳的收掉。
	 * 別人還沒記好就不動，對方完成時會自己整理（tidy()）。
	 *
	 * @param class-string<YSRemoteTarget>      $target
	 * @param array<string,array<string,mixed>> $mine
	 */
	private static function step_back( string $target, string $day, array $mine ): void {
		$row = YSRemoteUploads::find( $day );
		if ( null === $row || 'done' !== $row['state'] || $target::id() !== $row['target'] || $target::place() !== $row['place'] ) {
			return;
		}
		$theirs = array_column( $row['data'], 'remote' );
		foreach ( $mine as $one ) {
			if ( ! in_array( $one['remote'], $theirs, true ) ) {
				$target::delete( (string) $one['remote'] );
			}
		}
	}

	/* ─────────────────────────── 遠端到期 ─────────────────────────── */

	/** @param class-string<YSRemoteTarget> $target */
	private static function delete_expired( string $target, int $until ): void {
		$keep  = YSRemoteSettings::get()['keep'];
		$place = $target::place();
		if ( $keep <= 0 || '' === $place || YSRemoteClock::wait( YSRemoteSettings::state()['clock'] ?? null ) > 0 ) {
			return;
		}
		$problem = null;
		foreach ( YSRemoteUploads::expired( self::shift( self::today(), -$keep ), $target::id(), $place, self::EXPIRE_BATCH ) as $row ) {
			if ( time() >= $until ) {
				break;
			}
			$state = self::delete_row( $target, $row );
			if ( is_wp_error( $state ) ) {
				$problem = $state;
				break;
			}
			YSRemoteUploads::mark( $row['id'], $state );
		}
		YSRemoteSettings::set_state( [ 'delete_error' => null !== $problem ? $problem->get_error_message() : null ] );
	}

	/**
	 * 刪掉一天的兩個檔案。先把兩個都對過，有一個對不上就都不刪。
	 *
	 * @param class-string<YSRemoteTarget> $target
	 * @param array<string,mixed>          $row
	 * @return string|\WP_Error 新的狀態：deleted、gone（本來就不在了）、kept（對不上，留著）。
	 */
	private static function delete_row( string $target, array $row ) {
		// 檔名要是這個網站這一天的：整站複製到測試站時，紀錄會一起過去，測試站不可以刪正式站的檔案。
		if ( 1 !== preg_match( '/^' . preg_quote( YSRemoteDayFile::name( $row['day'] ), '/' ) . '(-[0-9a-f]{8})?$/D', $row['file'] ) ) {
			return 'kept';
		}
		$delete = [];
		foreach ( [ 'csv', 'json' ] as $kind ) {
			$one    = (array) ( $row['data'][ $kind ] ?? [] );
			$remote = (string) ( $one['remote'] ?? '' );
			if ( '' === $remote ) {
				return 'kept';
			}
			$info = $target::info( $remote );
			if ( is_wp_error( $info ) ) {
				return $info;
			}
			if ( null === $info ) {
				continue;
			}
			$tag = (string) ( $one['tag'] ?? '' );
			if ( $info['name'] !== $row['file'] . '.' . $kind || $info['size'] !== (int) ( $one['bytes'] ?? -2 ) || ( '' !== $tag && $info['tag'] !== $tag ) ) {
				return 'kept';
			}
			$delete[] = $remote;
		}
		foreach ( $delete as $remote ) {
			$done = $target::delete( $remote );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		return [] === $delete ? 'gone' : 'deleted';
	}

	/* ─────────────────────────── 哪一天 ─────────────────────────── */

	/**
	 * 下一個要傳的日子。
	 *
	 * @return array{day:string,from:int,to:int,left:int,previous:?array<string,mixed>} left 是 0＝都傳完了（day 是還沒過完的那一天）。
	 */
	public static function due(): array {
		$previous = YSRemoteUploads::last( YSRemoteClock::soon( time() ) );
		$next     = null !== $previous ? self::shift( $previous['day'], 1 ) : '';
		$day      = max( $next, self::start_day(), self::shift( self::today(), -self::MAX_DAYS ) );
		$last     = self::last_day();
		$to       = self::midnight( self::shift( $day, 1 ) );
		// 接著前一天結束的地方：網站換過時區時，不會漏掉或重複幾個小時。
		$from = $day === $next && $previous['to_at'] > 0 ? min( $previous['to_at'], $to ) : self::midnight( $day );
		$left = '' !== $last && $day <= $last ? self::days_between( $day, $last ) + 1 : 0;
		return [ 'day' => $day, 'from' => $from, 'to' => $to, 'left' => $left, 'previous' => $previous ];
	}

	/**
	 * 還沒備份成功的日子從什麼時候開始（UTC 秒）；沒開遠端備份回 null，主機的時間跑掉過回 0（都先留著）。
	 * 資料庫清理時，這個時間之後的先不刪（最多延到 90 天）。
	 */
	public static function pending_since(): ?int {
		if ( ! YSRemoteSettings::enabled() ) {
			return null;
		}
		if ( ! YSRemoteSchema::is_ready() ) {
			return self::midnight( self::start_day() );
		}
		if ( YSRemoteUploads::has_after( YSRemoteClock::soon( time() ) ) ) {
			return 0;
		}
		$short = YSRemoteUploads::outgrown( time() - self::RECHECK * DAY_IN_SECONDS );
		return min( self::due()['from'], null !== $short ? $short['from_at'] : PHP_INT_MAX );
	}

	/** 剛打開時：從資料庫裡最舊的那一天開始。關掉一陣子再打開也重算，中間已經清掉的日子不做空檔案。 */
	public static function mark_start(): void {
		YSRemoteSettings::set_state(
			[ 'start' => self::oldest_day(), 'since' => time(), 'fail_days' => null, 'error' => null, 'mailed' => null, 'fixed_at' => null, 'delete_error' => null ]
		);
	}

	private static function start_day(): string {
		$start = (string) ( YSRemoteSettings::state()['start'] ?? '' );
		return 1 === preg_match( '/^\d{4}-\d\d-\d\d$/D', $start ) ? $start : self::oldest_day();
	}

	/** 資料庫裡最舊的紀錄是哪一天開始的。 */
	private static function oldest_day(): string {
		$at    = 0;
		$until = 0;
		YSHistoryStore::each(
			[],
			static function ( array $row ) use ( &$at, &$until ): bool {
				$at = 0 === $at ? (int) $row['created_at'] : min( $at, (int) $row['created_at'] );
				if ( 0 === $until ) {
					// 紀錄是照「最後一次」排的：前一天深夜開始、過了午夜又發生一次的，會排在後面一點，所以多看兩小時。
					$until = self::midnight( self::local( $at )->format( 'Y-m-d' ) ) + 2 * YSHistory::MERGE_MAX;
				}
				return (int) $row['last_at'] < $until;
			},
			500
		);
		return $at > 0 ? min( self::local( $at )->format( 'Y-m-d' ), self::today() ) : self::today();
	}

	/** 最後一個已經定案、可以上傳的日子。操作歷史關掉後，只補到最後有紀錄的那天。 */
	private static function last_day(): string {
		$last = self::local( time() - self::SETTLE )->modify( '-1 day' )->format( 'Y-m-d' );
		if ( YSHistorySettings::enabled() ) {
			return $last;
		}
		$rows = YSHistoryStore::query( [], 1, 0 );
		return isset( $rows[0]['last_at'] ) ? min( $last, self::local( (int) $rows[0]['last_at'] )->format( 'Y-m-d' ) ) : '';
	}

	private static function today(): string {
		return self::local( time() )->format( 'Y-m-d' );
	}

	private static function local( int $time ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( wp_timezone() );
	}

	private static function midnight( string $day ): int {
		return ( new \DateTimeImmutable( $day . ' 00:00:00', wp_timezone() ) )->getTimestamp();
	}

	private static function shift( string $day, int $days ): string {
		return ( new \DateTimeImmutable( $day . ' 12:00:00', new \DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	private static function days_between( string $from, string $to ): int {
		return (int) round( ( strtotime( $to . ' 12:00:00 UTC' ) - strtotime( $from . ' 12:00:00 UTC' ) ) / DAY_IN_SECONDS );
	}

	/* ─────────────────────────── 測試連線 ─────────────────────────── */

	/**
	 * 真的上傳一個小檔、讀回來、刪掉，回每一步的結果。
	 *
	 * @param bool $trust_host SFTP 主機的識別碼變了也照樣連，改認新的。只有店家自己按「測試連線」時才可以：
	 *                         密碼會送給現在回應的那一台；儲存時順便測的那一次不行，店家沒有確認過。
	 * @return array{ok:bool,target:string,at:int,steps:array<int,array{label:string,ok:?bool,text:string}>} ok 是 null＝沒做到這一步。
	 */
	public static function test( bool $trust_host = false ): array {
		$target = self::target();
		$labels = [ __( '連線與登入', 'ys-admin-menu' ), __( '上傳測試檔', 'ys-admin-menu' ), __( '讀回來比對', 'ys-admin-menu' ), __( '刪除測試檔', 'ys-admin-menu' ) ];
		$steps  = [];
		$note   = static function ( $result ) use ( &$steps, $labels ): bool {
			$failed  = is_wp_error( $result );
			$steps[] = [ 'label' => $labels[ count( $steps ) ], 'ok' => ! $failed, 'text' => $failed ? $result->get_error_message() : '' ];
			return ! $failed;
		};
		$known = $trust_host ? ( YSRemoteSettings::state()['host_key'] ?? null ) : null;
		if ( null !== $known ) {
			YSRemoteSettings::set_state( [ 'host_key' => null ] );
		}
		try {
			$reason = $target::unavailable_reason();
			$ready  = '' !== $reason ? YSRemoteErrors::make( 'unavailable', [ $reason ] ) : $target::configured();
			if ( $note( is_wp_error( $ready ) ? $ready : $target::connect() ) ) {
				$local = YSRemoteDayFile::temp();
				$back  = YSRemoteDayFile::temp();
				$text  = 'YS Admin Menu ' . gmdate( 'c' ) . ' ' . bin2hex( random_bytes( 8 ) ) . "\n";
				$made  = '' !== $back && '' !== $local && strlen( $text ) === file_put_contents( $local, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 自己的暫存檔
				$put   = $made ? $target::put( $local, 'ys-history-test-' . bin2hex( random_bytes( 4 ) ) . '.txt' ) : YSRemoteErrors::make( 'temp_failed' );
				if ( $note( $put ) ) {
					$got = $target::get( $put, $back );
					if ( true === $got && file_get_contents( $back ) !== $text ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 自己的暫存檔
						$got = YSRemoteErrors::make( 'mismatch' );
					}
					$note( $got );
					$note( $target::delete( $put ) );
				}
			}
		} finally {
			$target::close();
			YSRemoteDayFile::clear();
			if ( null !== $known && ! isset( YSRemoteSettings::state()['host_key'] ) ) {
				YSRemoteSettings::set_state( [ 'host_key' => $known ] ); // 沒有連成功：還是認原本那一台
			}
		}
		$ok = 4 === count( $steps ) && ! in_array( false, array_column( $steps, 'ok' ), true );
		while ( count( $steps ) < 4 ) {
			$steps[] = [ 'label' => $labels[ count( $steps ) ], 'ok' => null, 'text' => '' ];
		}
		// 修好了就把上一次的錯誤收掉，後台不再提醒。測試檔很小，空間與主機時間的問題測不出來，留給下一次上傳確認。
		$last = YSRemoteSettings::state()['error']['code'] ?? '';
		if ( $ok && '' !== $last && ! in_array( $last, self::NOT_TESTED, true ) ) {
			YSRemoteSettings::set_state( [ 'error' => null, 'fail_days' => null, 'mailed' => null, 'fixed_at' => time() ] );
		}
		return [ 'ok' => $ok, 'target' => $target::id(), 'at' => time(), 'steps' => $steps ];
	}

	/* ─────────────────────────── 成功與失敗的紀錄 ─────────────────────────── */

	/** 需要提醒店家的狀況；沒事回空字串。只讀執行狀態，不查上傳紀錄。 */
	public static function warning(): string {
		if ( ! YSRemoteSettings::enabled() ) {
			return '';
		}
		$state = YSRemoteSettings::state();
		$error = (array) ( $state['error'] ?? [] );
		if ( [] !== $error && (
			in_array( $error['code'] ?? '', YSRemoteErrors::URGENT, true )
			|| count( (array) ( $state['fail_days'] ?? [] ) ) >= self::WARN_DAYS
			// Google 說過密鑰不對，這次在忙、沒有問到：還不知道好了沒，提醒留著。
			|| ( 'google' === YSRemoteSettings::get()['target'] && YSGoogleAuth::is_client_refused() )
		) ) {
			return (string) ( $error['text'] ?? '' );
		}
		$seen = max( (int) ( $state['ok_at'] ?? 0 ), (int) ( $state['since'] ?? 0 ), (int) ( $state['fixed_at'] ?? 0 ) );
		if ( [] === $error && $seen > YSRemoteClock::soon( time() ) ) {
			return YSRemoteErrors::make( 'clock_jump', [ (string) YSRemoteClock::STEADY ] )->get_error_message(); // 下次執行時才會記成錯誤，先說
		}
		if ( [] === $error && $seen > 0 && time() - $seen > ( self::WARN_DAYS + 1 ) * DAY_IN_SECONDS ) {
			/* translators: %d: number of days */
			return sprintf( __( '已經 %d 天沒有自動上傳，網站的排程可能沒有執行。請先按「立即上傳」，並請主機商檢查 WP-Cron。', 'ys-admin-menu' ), intdiv( time() - $seen, DAY_IN_SECONDS ) );
		}
		return '';
	}

	private static function note_success(): void {
		YSRemoteSettings::set_state( [ 'ok_at' => time(), 'error' => null, 'fail_days' => null, 'mailed' => null, 'fixed_at' => null ] );
	}

	private static function note_failure( \WP_Error $error ): void {
		$state = YSRemoteSettings::state();
		$days  = array_values( array_filter( (array) ( $state['fail_days'] ?? [] ), 'is_string' ) );
		$today = self::today();
		if ( ! in_array( $today, $days, true ) ) {
			$days = array_slice( array_merge( $days, [ $today ] ), -10 );
		}
		$new = [
			'fail_days' => $days,
			'error'     => [ 'code' => $error->get_error_code(), 'text' => $error->get_error_message(), 'at' => time() ],
		];
		$urgent = in_array( $error->get_error_code(), YSRemoteErrors::URGENT, true );
		$mail   = empty( $state['mailed'] ) && ( $urgent || count( $days ) >= self::WARN_DAYS );
		if ( $mail ) {
			$new['mailed'] = time(); // 先記再寄：同一段失敗只寄一封
		}
		YSRemoteSettings::set_state( $new );
		if ( $mail ) {
			self::send_mail( $error->get_error_message() );
		}
	}

	private static function send_mail( string $reason ): void {
		$to = (string) get_option( 'admin_email', '' );
		if ( ! is_email( $to ) ) {
			return;
		}
		$site = wp_strip_all_tags( wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES ) );
		$site = '' !== $site ? $site : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		/* translators: 1: backup destination, 2: reason */
		$body = sprintf( __( '操作歷史沒有成功備份到「%1$s」。原因：%2$s', 'ys-admin-menu' ), self::target()::label(), $reason ) . "\n\n"
			. __( '還沒備份的紀錄先留在網站裡（最多 90 天），處理好之後會自動補傳。', 'ys-admin-menu' ) . "\n\n"
			. __( '到這裡處理：', 'ys-admin-menu' ) . "\n" . self::page_url() . "\n";
		wp_mail( $to, '[' . $site . '] ' . __( '操作歷史的遠端備份沒有成功', 'ys-admin-menu' ), $body, [ 'Content-Type: text/plain; charset=UTF-8' ] );
	}

	public static function page_url(): string {
		return admin_url( 'admin.php?page=ys-admin-menu-history&tab=remote' );
	}

	private static function lock_name(): string {
		return 'ys_am_remote_' . md5( DB_NAME . '|' . YSRemoteSchema::table() );
	}
}
