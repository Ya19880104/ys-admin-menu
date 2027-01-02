<?php
/**
 * 操作歷史的入口（v1.13.0）：各來源把發生的事交給 record()，其餘的事都在這裡。
 *
 * record() 做的事：看有沒有開 → 補上是誰、從哪裡 → 遮蔽 → 放進這個請求的暫存 → 請求結束時一起寫。
 * - 任何錯都不影響原本的操作：record() 不丟例外、不回傳結果。
 * - 同一個請求裡對同一個對象做的同一種修改合成一筆（商品按一次儲存，外掛常常存好幾次）；改了又改回來就不記。
 * - 同一個請求裡同一種事件太多時（匯入、批次），前面逐筆記，其餘合成一筆，寫出筆數。
 *
 * 其他外掛要寫自己的紀錄：do_action( 'ys_admin_menu_history_record', [ 'source' => 'my-plugin', 'event' => 'refund', 'text' => '退款 100 元', … ] )；
 * 沒裝本外掛時這行沒有作用，不用先檢查。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

use YangSheep\AdminMenu\History\Sources\YSCartHistory;
use YangSheep\AdminMenu\History\Sources\YSSecurityHistory;
use YangSheep\AdminMenu\History\Sources\YSWooCommerceHistory;
use YangSheep\AdminMenu\History\Sources\YSWordPressHistory;
use YangSheep\AdminMenu\History\Sources\WordPress\YSCustomerPost;
use YangSheep\AdminMenu\Remote\YSRemoteBackup;
use YangSheep\AdminMenu\YSErrorLog;

defined( 'ABSPATH' ) || exit;

final class YSHistory {

	/** 合併的時間上限（秒）：同一件事最多併一小時，同一列的第一次與最後一次不會差超過這麼多。 */
	public const MERGE_MAX = 3600;

	/** 沒有前後值的事件，多久內重複算同一件（秒）。 */
	private const MERGE_DEFAULT = 600;

	/** 暫存到幾筆先寫一次。 */
	private const FLUSH_AT = 50;

	/** 同一個請求裡，同一種事件逐筆記到幾筆；之後的合成一筆。 */
	private const BULK_AFTER = 300;

	/** 暫存滿了先寫的時候，留下最近動過的幾筆：同一個對象常常還沒存完，太早寫會變成兩列。 */
	private const KEEP_BACK = 10;

	/** 內建來源。 @var array<int,class-string<YSHistorySource>> */
	private const SOURCES = [ YSWordPressHistory::class, YSSecurityHistory::class, YSWooCommerceHistory::class, YSCartHistory::class ];

	/** 這個請求還沒寫的。 @var array<string,array<string,mixed>> */
	private static array $buffer = [];

	/** 這個請求裡每一種事件已經記了幾筆。 @var array<string,int> */
	private static array $seen = [];

	/** 太多筆時合成的那一筆。 @var array<string,array<string,mixed>> */
	private static array $bulk = [];

	/** 合成的那一筆裡已經算過的對象：同一個對象存好幾次只算一筆（最多記兩萬個，不佔太多記憶體）。 @var array<string,true> */
	private static array $counted = [];

	/** 這個請求寫過錯誤紀錄的地方（檔案:行號）。 @var array<string,true> */
	private static array $noted = [];

	private static bool $registered = false;
	private static bool $busy       = false;
	private static int $paused      = 0;
	private static int $serial      = 0;

	/** plugins_loaded 之後呼叫；更早就有人登入時，由 wp_login 先呼叫。沒開時不掛任何記錄用的 hook。 */
	public static function register(): void {
		if ( is_admin() ) {
			add_action( 'admin_init', [ YSHistorySchema::class, 'maybe_ensure' ] );
		}
		if ( self::$registered || ! YSHistorySettings::enabled() ) {
			return;
		}
		self::$registered = true;
		YSHistoryContext::register();
		add_action( 'ys_admin_menu_history_record', [ self::class, 'record_external' ] );
		// 先寫一次（有外掛會在 shutdown 裡結束請求），最後再寫一次（在 shutdown 才發生的事）。
		add_action( 'shutdown', [ self::class, 'flush' ], 0 );
		add_action( 'shutdown', [ self::class, 'flush' ], PHP_INT_MAX );
		foreach ( self::sources() as $source ) {
			if ( ! YSHistorySettings::source_enabled( $source::id() ) || ! $source::available() ) {
				continue;
			}
			try {
				$source::register();
			} catch ( \Throwable $e ) {
				continue; // 一個來源掛不上去，不影響其他來源與網站。
			}
		}
	}

	/** 外掛啟用時：開著就先建表，第一件事才記得到。 */
	public static function activate(): void {
		if ( YSHistorySettings::enabled() ) {
			YSHistorySchema::ensure( true );
		}
	}

	/** 外掛停用時：拿掉清理與上傳的排程。紀錄與設定留著。 */
	public static function deactivate(): void {
		self::flush();
		YSHistoryRetention::unschedule();
		YSRemoteBackup::unschedule();
	}

	/** @return array<int,class-string<YSHistorySource>> 內建的來源。 */
	public static function sources(): array {
		return self::SOURCES;
	}

	/**
	 * 記一筆。
	 *
	 * @param array{
	 *     source:string, event:string,
	 *     level?:string,
	 *     object_type?:string, object_id?:int|string, object_label?:string,
	 *     changes?:array<string,array{0:mixed,1:mixed}>, fields?:string[], long?:string[],
	 *     args?:array<string,mixed>, text?:string, people?:string,
	 *     count?:int, actor?:mixed, origin?:array{type:string,label:string}, via?:bool,
	 *     merge?:bool|string, merge_window?:int, merge_list?:array<string,mixed>, chain?:string, follow?:bool, force?:bool
	 * } $event
	 *   source／event：來源與事件代碼（小寫英數、底線、連字號）。
	 *   level：info（預設）、notice（要注意）、warning（高風險或失敗）。
	 *   object_*：對象。object_label 給人看的名稱；顧客不要放姓名，寫「顧客 #123」。
	 *   changes：欄位 => [ 舊, 新 ]。有給 changes 又沒有任何欄位真的變，就不記（按了儲存但什麼都沒改）。
	 *   fields：只記「變了」、不存內容的欄位。long：內容可以存長一點的欄位。
	 *   args：顯示用的其他資料。text：現成的一句話（沒有自己的 describe() 的來源用）。
	 *   people：customer（預設，最嚴）、staff（後台帳號）、none（跟人無關：商品、外掛、網站設定）。
	 *   count：一次做了幾筆（匯入）。
	 *   actor：不給＝自動判斷；登入成功那一刻目前使用者還沒換過來，要自己給。
	 *   via：true＝記下是哪個外掛造成的。
	 *   merge：不給＝沒有前後值、而且內容（text、args）一樣的 10 分鐘內合併；false＝不合併；
	 *     文字＝自訂的合併依據，內容不同也合併，留最後一次的內容。merge_window：秒，最多 3600。
	 *   merge_list：合併時累加的清單，例如 [ 'ips' => '203.0.113.5' ]。
	 *   chain：這次操作的代號，給「按一次儲存、瀏覽器分兩個請求送」的用。後面的請求給同一個代號加上 follow＝true，
	 *     內容併進前一筆、不加次數；找不到前一筆才自己成為一筆。
	 *   force：操作歷史正要被關掉時，記下「誰關掉的」用。
	 */
	public static function record( array $event ): void {
		if ( self::$busy || ( self::$paused > 0 && empty( $event['force'] ) ) ) {
			return;
		}
		try {
			self::accept( $event );
		} catch ( \Throwable $e ) {
			self::note_trouble( $e ); // 記錄失敗不可以影響使用者正在做的事。
		}
	}

	/** 記錄途中出錯：寫一行到網站的錯誤紀錄，站長才知道少了什麼。同一個地方一個請求只寫一次；不寫例外的訊息，裡面可能有個人資料。 */
	public static function note_trouble( \Throwable $e ): void {
		$where = $e->getFile() . ':' . $e->getLine();
		if ( ! isset( self::$noted[ $where ] ) ) {
			self::$noted[ $where ] = true;
			YSErrorLog::write( sprintf( '[YS Admin Menu] 操作歷史記錄時出錯：%1$s（%2$s）', (string) strtok( get_class( $e ), "\0" ), $where ) );
		}
	}

	/** 其他外掛寫進來的：不能用 force，來源不能冒用內建的。 @param mixed $event */
	public static function record_external( $event ): void {
		if ( ! is_array( $event ) ) {
			return;
		}
		unset( $event['force'] );
		foreach ( self::sources() as $source ) {
			if ( ( $event['source'] ?? '' ) === $source::id() ) {
				return;
			}
		}
		self::record( $event );
	}

	/** 先暫停（例如匯入時改記一筆總數）。要跟 resume() 成對，可以巢狀。 */
	public static function pause(): void {
		++self::$paused;
	}

	public static function resume(): void {
		self::$paused = max( 0, self::$paused - 1 );
	}

	/** 這個請求還沒寫進資料庫的（測試與除錯用）。 @return array<int,array<string,mixed>> */
	public static function pending(): array {
		return array_values( array_merge( self::$buffer, self::$bulk ) );
	}

	/** 寫進資料庫。請求結束時、暫存滿了時呼叫。 */
	public static function flush(): void {
		self::write_out( true );
	}

	/**
	 * 改操作歷史自己的設定：存檔、需要時建表、記下是誰改的、天數變少時馬上清掉過期的。後台與命令列都走這裡。
	 *
	 * @param array<string,mixed> $raw 完整的設定，見 YSHistorySettings::defaults()。
	 * @return array{saved:bool,ready:bool,settings:array<string,mixed>,deleted:int,done:bool,later?:true}
	 *         ready：資料表能不能用；deleted、done、later：見 YSHistoryRetention::run()。
	 */
	public static function configure( array $raw ): array {
		$old   = YSHistorySettings::get();
		$new   = YSHistorySettings::save( $raw );
		$saved = YSHistorySettings::sanitize( $raw ) === $new;
		$ready = $new['enabled'] ? YSHistorySchema::ensure( true ) : YSHistorySchema::is_ready();
		if ( $saved && $old !== $new ) {
			$text = __( '改了操作歷史的設定', 'ys-admin-menu' );
			if ( $old['enabled'] !== $new['enabled'] ) {
				$text = $new['enabled'] ? __( '開啟操作歷史', 'ys-admin-menu' ) : __( '關閉操作歷史', 'ys-admin-menu' );
			}
			self::record(
				[
					'source'      => 'security',
					'event'       => 'history_settings',
					'level'       => $old['enabled'] && ! $new['enabled'] ? 'warning' : 'notice',
					'object_type' => 'option',
					'object_id'   => YSHistorySettings::OPTION,
					'people'      => 'none',
					'text'        => $text,
					'changes'     => self::settings_changes( $old, $new ),
					'merge'       => false,
					'force'       => true, // 剛關掉的時候也要留下是誰關的
				]
			);
			self::flush();
		}
		$cleaned = [ 'deleted' => 0, 'done' => true ];
		if ( $saved && ( $new['days'] < $old['days'] || $new['max_rows'] < $old['max_rows'] ) ) {
			$cleaned = YSHistoryRetention::run( 5.0 );
		}
		return [ 'saved' => $saved, 'ready' => $ready, 'settings' => $new ] + $cleaned;
	}

	/**
	 * 清空操作歷史，沒寫成功的筆數也歸零，再記一筆是誰清空的。後台與命令列都走這裡；權限、密碼、確認由各自的入口先做。
	 *
	 * @param bool $always_note 操作歷史關著時也記那一筆。後台用；命令列不用，關掉再清空要真的一筆都不剩。
	 * @return int 清掉幾筆；-1＝沒清完。
	 */
	public static function clear( bool $always_note = false ): int {
		self::flush(); // 這個請求還沒寫進去的先寫，不然清完才冒出來
		$rows = YSHistoryStore::totals()['rows'];
		if ( ! YSHistoryStore::clear() ) {
			return -1;
		}
		YSHistoryStore::forget_lost();
		if ( $always_note || YSHistorySettings::enabled() ) {
			self::record( [ 'source' => 'security', 'event' => 'history_cleared', 'level' => 'warning', 'people' => 'none', 'text' => __( '清空操作歷史', 'ys-admin-menu' ), 'args' => [ 'rows' => $rows ], 'merge' => false, 'force' => true ] );
			self::flush();
		}
		return $rows;
	}

	/**
	 * 設定的前後值，直接用看得懂的名稱當欄位。
	 *
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 * @return array<string,array{0:mixed,1:mixed}>
	 */
	private static function settings_changes( array $old, array $new ): array {
		$state = static function ( bool $on ): string {
			return $on ? __( '開啟', 'ys-admin-menu' ) : __( '關閉', 'ys-admin-menu' );
		};
		$out   = [
			__( '操作歷史', 'ys-admin-menu' )   => [ $state( $old['enabled'] ), $state( $new['enabled'] ) ],
			__( '會員登入', 'ys-admin-menu' )   => [ $state( $old['member_logins'] ), $state( $new['member_logins'] ) ],
			__( '保留天數', 'ys-admin-menu' )   => [ $old['days'], $new['days'] ],
			__( '最多幾筆', 'ys-admin-menu' )   => [ $old['max_rows'], $new['max_rows'] ],
		];
		foreach ( array_unique( array_merge( $old['off'], $new['off'] ) ) as $id ) {
			$out[ YSHistoryText::source_label( $id ) ] = [ $state( ! in_array( $id, $old['off'], true ) ), $state( ! in_array( $id, $new['off'], true ) ) ];
		}
		return $out;
	}

	/** 清掉這個請求的狀態（測試用）。 */
	public static function reset(): void {
		self::$buffer     = [];
		self::$seen       = [];
		self::$bulk       = [];
		self::$counted    = [];
		self::$noted      = [];
		self::$registered = false;
		self::$busy       = false;
		self::$paused     = 0;
		self::$serial     = 0;
	}

	/** @param array<string,mixed> $event */
	private static function accept( array $event ): void {
		$source = self::code( $event['source'] ?? '', 32 );
		$name   = self::code( $event['event'] ?? '', 64 );
		if ( '' === $source || '' === $name ) {
			return;
		}
		if ( empty( $event['force'] ) && ( ! YSHistorySettings::enabled() || ! YSHistorySettings::source_enabled( $source ) ) ) {
			return;
		}
		$clean = YSHistoryMask::apply( $event );
		if ( array_key_exists( 'changes', $event ) && [] === $clean['changes'] && [] === $clean['fields'] ) {
			return;
		}

		$now    = time();
		$hits   = max( 1, min( 1000000000, (int) ( $event['count'] ?? 1 ) ) );
		$origin = isset( $event['origin'] ) && is_array( $event['origin'] ) && in_array( $event['origin']['type'] ?? '', YSHistoryContext::ORIGINS, true )
			? [ 'type' => (string) $event['origin']['type'], 'label' => YSHistoryContext::cut( (string) ( $event['origin']['label'] ?? '' ), 64 ) ]
			: YSHistoryContext::origin();
		$row    = [
			'blog'         => get_current_blog_id(),
			'created_at'   => $now,
			'last_at'      => $now,
			'hits'         => $hits,
			'source'       => $source,
			'event'        => $name,
			'level'        => in_array( $event['level'] ?? '', [ 'notice', 'warning' ], true ) ? (string) $event['level'] : 'info',
			'actor'        => YSHistoryContext::actor( $event['actor'] ?? null ),
			'origin'       => $origin['type'],
			'origin_label' => $origin['label'],
			'object_type'  => self::code( $event['object_type'] ?? '', 40 ),
			'object_id'    => YSHistoryContext::cut( is_scalar( $event['object_id'] ?? '' ) ? (string) ( $event['object_id'] ?? '' ) : '', 64 ),
			'object_label' => $clean['label'],
			'ip'           => YSHistoryContext::ip(),
			'ua'           => YSHistoryContext::user_agent(),
			'changes'      => $clean['changes'],
			'fields'       => $clean['fields'],
			'marks'        => $clean['marks'],
			'args'         => $clean['args'],
			'text'         => $clean['text'],
			'more'         => $clean['more'],
			'merge'        => $event['merge'] ?? null,
			'merge_window' => max( 1, min( self::MERGE_MAX, (int) ( $event['merge_window'] ?? self::MERGE_DEFAULT ) ) ),
			'merge_list'   => is_array( $event['merge_list'] ?? null ) ? $event['merge_list'] : [],
			'joined'       => ! empty( $event['joined'] ),
			'chain'        => is_string( $event['chain'] ?? null ) ? $event['chain'] : '',
			'follow'       => ! empty( $event['follow'] ),
		];
		if ( isset( $event['count'] ) ) {
			$row['args']['counted'] = true; // 次數是「幾筆」，不是「幾次」
		}
		if ( ! empty( $event['via'] ) ) {
			$via = YSHistoryContext::via_plugin();
			if ( '' !== $via ) {
				$row['args']['via'] = $via;
			}
		}

		$key = self::same_thing( $row );
		if ( isset( self::$buffer[ $key ] ) ) {
			$row = self::combine( self::$buffer[ $key ], $row );
			unset( self::$buffer[ $key ] ); // 移到最後面：暫存滿了先寫的是最久沒動過的
			self::$buffer[ $key ] = $row;
			return;
		}
		if ( isset( self::$counted[ $key ] ) ) {
			return;
		}
		$kind                 = $row['blog'] . '|' . $source . '|' . $name;
		self::$seen[ $kind ] = ( self::$seen[ $kind ] ?? 0 ) + 1;
		if ( self::$seen[ $kind ] > self::BULK_AFTER ) {
			if ( count( self::$counted ) < 20000 ) {
				self::$counted[ $key ] = true;
			}
			if ( isset( self::$bulk[ $kind ] ) ) {
				self::$bulk[ $kind ]['hits']   += $hits;
				self::$bulk[ $kind ]['last_at'] = $now;
				self::$bulk[ $kind ]['level']   = self::higher( self::$bulk[ $kind ]['level'], $row['level'] );
				return;
			}
			self::$bulk[ $kind ] = array_merge(
				$row,
				[ 'object_type' => '', 'object_id' => '', 'object_label' => '', 'changes' => [], 'fields' => [], 'marks' => [], 'args' => [ 'bulk' => true ] + array_intersect_key( $row['args'], [ 'via' => 1 ] ), 'text' => '', 'more' => 0, 'merge' => false, 'merge_list' => [], 'chain' => '' ]
			);
			return;
		}
		self::$buffer[ $key ] = $row;
		// 別人的資料庫交易途中不寫：我們那一句出錯會連累整個交易（結帳、匯入），它回復時紀錄也會跟著不見。留到下一批再看。
		if ( 0 === count( self::$buffer ) % self::FLUSH_AT && ! YSHistoryStore::in_transaction() ) {
			self::write_out( false );
		}
	}

	/** 同一個請求裡算不算同一件事。 @param array<string,mixed> $row */
	private static function same_thing( array $row ): string {
		if ( false === $row['merge'] ) {
			return 'x' . ( ++self::$serial );
		}
		return md5( implode( '|', [ $row['blog'], $row['source'], $row['event'], self::merge_basis( $row ) ] ) );
	}

	/** 合併的依據。 @param array<string,mixed> $row */
	private static function merge_basis( array $row ): string {
		if ( is_string( $row['merge'] ) && '' !== $row['merge'] ) {
			return 'k|' . $row['merge'];
		}
		$actor = $row['actor'] ?? [ 'type' => '?', 'id' => 0 ];
		// 沒有前後值的，內容不一樣就是兩件事（退款 100 元、退款 200 元），合在一起會少掉一件。
		$about = [] === $row['changes'] && [] === $row['fields'] ? md5( (string) wp_json_encode( [ $row['text'], array_diff_key( $row['args'], $row['merge_list'] ) ] ) ) : '';
		$from  = 'mcp' === $row['origin'] ? 'mcp:' . $row['origin_label'] : $row['origin']; // 兩個代理用同一個帳號，各做各的
		return implode( '|', [ 'a', $actor['type'], $actor['id'], $from, $row['object_type'], $row['object_id'], '' === $row['object_id'] ? $row['object_label'] : '', $about ] );
	}

	/** 兩個等級裡比較嚴重的那個。 */
	private static function higher( string $a, string $b ): string {
		$rank = [ 'info' => 0, 'notice' => 1, 'warning' => 2 ];
		return ( $rank[ $b ] ?? 0 ) > ( $rank[ $a ] ?? 0 ) ? $b : $a;
	}

	/**
	 * 同一個請求裡的兩筆合成一筆：前後值取最早的舊值與最後的新值。
	 *
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>
	 */
	private static function combine( array $a, array $b ): array {
		$had_values = [] !== $a['changes'] || [] !== $a['fields'];
		$before     = array_fill_keys( array_merge( array_keys( $a['changes'] ), $a['fields'] ), true );
		foreach ( array_merge( array_keys( $b['changes'] ), $b['fields'] ) as $field ) {
			$mark = $b['marks'][ $field ] ?? null;
			if ( isset( $before[ $field ] ) ) { // 有一邊沒給前後值的，就不知道有沒有改回來
				$mark = null !== $mark && isset( $a['marks'][ $field ] ) ? [ $a['marks'][ $field ][0], $mark[1] ] : null;
			}
			unset( $a['marks'][ $field ] );
			if ( null !== $mark ) {
				$a['marks'][ $field ] = $mark;
			}
		}
		foreach ( $b['changes'] as $field => $pair ) {
			$a['changes'][ $field ] = isset( $a['changes'][ $field ] ) ? [ $a['changes'][ $field ][0], $pair[1] ] : $pair;
		}
		$a['fields'] = array_values( array_unique( array_merge( $a['fields'], $b['fields'] ) ) );
		foreach ( $a['fields'] as $field ) {
			unset( $a['changes'][ $field ] );
		}
		$a['args'] = array_merge( $a['args'], $b['args'] );
		foreach ( [ 'object_label', 'text' ] as $text ) {
			$a[ $text ] = '' !== $b[ $text ] ? $b[ $text ] : $a[ $text ];
		}
		if ( ! $had_values && [] === $b['changes'] && [] === $b['fields'] ) {
			$a['hits'] += $b['hits'];
		}
		$a['level']   = self::higher( $a['level'], $b['level'] );
		$a['last_at'] = $b['last_at'];
		if ( ! $a['follow'] && '' !== $b['chain'] ) {
			$a['chain'] = $b['chain']; // 存檔途中又存了一次：後面的請求看到的是最後那一次。
		}
		$a['more']    = max( $a['more'], $b['more'] );
		foreach ( $b['merge_list'] as $name => $items ) {
			$a['merge_list'][ $name ] = array_merge( (array) ( $a['merge_list'][ $name ] ?? [] ), (array) $items );
		}
		return $a;
	}

	/** @param bool $all 請求結束時連合成的那幾筆一起寫。 */
	private static function write_out( bool $all ): void {
		if ( self::$busy ) {
			return;
		}
		$rows         = $all ? self::$buffer : array_slice( self::$buffer, 0, -self::KEEP_BACK, true );
		self::$buffer = array_diff_key( self::$buffer, $rows );
		$rows         = array_values( $rows );
		if ( $all ) {
			$rows       = array_merge( $rows, array_values( self::$bulk ) );
			self::$bulk = [];
		}
		if ( [] === $rows ) {
			return;
		}
		self::$busy = true; // 寫入時觸發的 hook（查使用者、寫 option）不要再記一次。
		$commit     = false;
		try {
			$commit  = YSHistoryStore::must_commit();
			$by_site = [];
			foreach ( YSCustomerPost::last_look( $rows ) as $row ) {
				$ready = self::to_store( $row );
				if ( null !== $ready ) {
					$by_site[ (int) $row['blog'] ][] = $ready;
				}
			}
			foreach ( $by_site as $blog => $list ) {
				$switch = is_multisite() && get_current_blog_id() !== $blog;
				if ( $switch ) {
					switch_to_blog( $blog );
				}
				if ( YSHistorySettings::recheck() ) { // 其實關著，或關掉了其中幾種
					$list = array_values( array_filter( $list, static fn( array $row ): bool => YSHistorySettings::enabled() && YSHistorySettings::source_enabled( $row['source'] ) ) );
				}
				YSHistoryStore::write( $list );
				if ( $switch ) {
					restore_current_blog();
				}
			}
		} catch ( \Throwable $e ) {
			self::note_trouble( $e ); // 同 record()：不影響使用者的操作。
		} finally {
			if ( $commit ) {
				YSHistoryStore::commit();
			}
			self::$busy = false;
		}
	}

	/**
	 * 換成資料表的一列。改了又改回來的不寫。
	 *
	 * @param array<string,mixed> $row
	 * @return null|array<string,mixed>
	 */
	private static function to_store( array $row ): ?array {
		$had_values = [] !== $row['changes'] || [] !== $row['fields'];
		$names      = array_fill_keys( $row['fields'], true );
		foreach ( $row['marks'] as $field => $mark ) {
			if ( $mark[0] === $mark[1] ) { // 原值真的改回去了。只留名稱的欄位也看得出來。
				unset( $row['changes'][ $field ], $names[ $field ] );
			}
		}
		foreach ( $row['changes'] as $field => $pair ) {
			if ( count( $row['changes'] ) > YSHistoryMask::FIELDS_MAX || YSHistoryDiff::same( $pair[0], $pair[1] ) ) {
				unset( $row['changes'][ $field ] );
				$names[ $field ] = true;
			}
		}
		if ( $had_values && [] === $row['changes'] && [] === $names ) {
			return null;
		}
		$names         = array_map( 'strval', array_keys( $names ) );
		$row['fields'] = array_slice( $names, 0, YSHistoryMask::NAMES_MAX );
		$row['more']   = max( $row['more'], count( $names ) - YSHistoryMask::NAMES_MAX, 0 );
		$actor = $row['actor'] ?? YSHistoryContext::actor() ?? [ 'type' => 'guest', 'id' => 0, 'label' => '', 'role' => '' ];
		$data  = array_filter(
			[
				'changes' => $row['changes'],
				'fields'  => $row['fields'],
				'args'    => $row['args'],
				'text'    => $row['text'],
				'more'    => $row['more'],
			],
			static function ( $value ): bool {
				return [] !== $value && '' !== $value && 0 !== $value;
			}
		);
		if ( [] !== $row['merge_list'] ) {
			$data = YSHistoryStore::add_lists( $data, $row['merge_list'] );
		}
		// 有前後值的不跨請求合併（每次改成什麼都要看得到），除非來源自己給了合併依據。
		$merge = false !== $row['merge'] && ( is_string( $row['merge'] ) || ( [] === $row['changes'] && [] === $row['fields'] ) );
		$row['actor'] = $actor;
		$out          = [
			'created_at'   => $row['created_at'],
			'last_at'      => $row['last_at'],
			'hits'         => $row['hits'],
			'source'       => $row['source'],
			'event'        => $row['event'],
			'level'        => $row['level'],
			'actor_type'   => $actor['type'],
			'actor_id'     => $actor['id'],
			'actor_label'  => $actor['label'],
			'actor_role'   => $actor['role'],
			'origin'       => $row['origin'],
			'origin_label' => $row['origin_label'],
			'object_type'  => $row['object_type'],
			'object_id'    => $row['object_id'],
			'object_label' => $row['object_label'],
			'ip'           => $row['ip'],
			'ua'           => $row['ua'],
			'data'         => YSHistoryStore::fit( $data ),
			'merge_key'    => $merge ? md5( implode( '|', [ $row['source'], $row['event'], self::merge_basis( $row ) ] ) ) : null,
			'merge_since'  => $row['last_at'] - $row['merge_window'],
			'merge_list'   => $row['merge_list'],
			'merge_lock'   => $merge && is_string( $row['merge'] ),
			'merge_joined' => $row['joined'],
		];
		if ( '' !== $row['chain'] ) {
			$out['merge_key']  = md5( implode( '|', [ 'chain', $row['source'], $row['chain'] ] ) );
			$out['merge_lock'] = false;
			$out['chain']      = $row['follow'] ? 'follow' : 'first';
		}
		return $out;
	}

	/** @param mixed $value */
	private static function code( $value, int $max ): string {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9_-]{1,' . $max . '}$/D', $value ) ? $value : '';
	}
}
