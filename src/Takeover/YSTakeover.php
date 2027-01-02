<?php
/**
 * v1.15.0：把 Admin Menu Editor、WPS Hide Login、LoginPress 的設定搬過來，並停用它們；Simple History 換成我們的操作歷史。
 *
 * 設定頁與 WP-CLI 都走這裡。更新本外掛不會自己開始；平常也不載入。每個請求只推進一步，中斷了可以接著做。
 *
 * 每個工作的步驟：waiting → saved（備份好）→ written（我們的設定寫好、讀回相同）→ off（舊外掛停了）→ done（下一個請求核對過）。
 * 另有 blocked（條件不符，什麼都沒動）、failed（出錯，已經退回）、undo_on（改回去：舊外掛已啟用）、undone（已改回去）。
 * 先做事、讀回成功，才記下新的步驟；所以記錄只會比實際慢，每一步都可以重做一次。
 *
 * 每一步怎麼做在 YSTakeoverSteps；這裡管「誰先誰後、什麼時候算結束」與回應的樣子。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\Takeover\HideLogin\YSHideLoginJob;
use YangSheep\AdminMenu\Takeover\LoginPress\YSLoginPressJob;
use YangSheep\AdminMenu\Takeover\MenuEditor\YSMenuEditorJob;
use YangSheep\AdminMenu\Takeover\SimpleHistory\YSSimpleHistoryJob;
use YangSheep\AdminMenu\YSErrorLog;

defined( 'ABSPATH' ) || exit;

final class YSTakeover {

	/** 執行順序；改回去時相反。沒有指定時四個都看，站上有的才做。 */
	public const ORDER = [ 'hide-login', 'menu-editor', 'loginpress', 'simple-history' ];

	/** 做到這幾步就不用再推進了。 */
	private const RUN_ENDS  = [ 'done', 'blocked' ];
	private const UNDO_FROM = [ 'saved', 'written', 'off', 'done', 'undo_on' ];

	/**
	 * 站上有哪幾支、能不能搬、上次搬到哪裡。不寫入。
	 *
	 * @param string[] $only 空的＝全部。
	 * @return array<string,mixed> 固定的鍵：version、action、result、code、text、hash、run、more、jobs、overlap、login、ask、undo、last。
	 *   result：nothing、ready、running、done、partial、unfinished、undone、failed。more：還要再叫 next()。
	 */
	public static function status( array $only = [] ): array {
		if ( is_multisite() ) {
			return self::refused( 'multisite', 'status', 'nothing' );
		}
		$state = YSTakeoverState::get();
		$facts = self::facts( $only, $state );
		$out   = self::answer( 'status', $state, $facts );
		if ( self::is_open( $state ) && self::touched( $state ) ) {
			$out['result'] = 'unfinished';
			$out['hash']   = self::resume_code( $state );
			$out['text']   = self::where( $state );
			return $out;
		}
		$able = array_filter( $facts, static fn( array $fact ): bool => $fact['active'] && [] === $fact['blocks'] );
		if ( [] !== $able ) {
			$out['result'] = 'ready';
		} elseif ( [] !== array_filter( array_column( $facts, 'active' ) ) ) {
			$out['result'] = 'partial';
			[ $out['code'], $out['text'] ] = self::first_block( $facts );
		} elseif ( in_array( 'back_failed', array_column( $state['jobs'] ?? [], 'code' ), true ) ) {
			$out['result'] = 'failed';
			[ $out['code'], $out['text'] ] = [ 'back_failed', YSTakeoverText::say( 'back_failed' ) ];
		} elseif ( 'run' === ( $state['action'] ?? '' ) && in_array( 'done', array_column( $state['jobs'] ?? [], 'step' ), true ) ) {
			$out['result'] = 'done';
		} else {
			$out['result'] = 'nothing';
		}
		return $out;
	}

	/**
	 * 會搬過去的、會不見的、誰會少看到、不能搬的原因。不寫入。要有原始選單（YSTakeoverMenu::raw()）。
	 *
	 * @param string[] $only
	 * @return array<string,mixed> 同 status()，hash 是整份清單的雜湊。
	 */
	public static function plan( array $only = [], bool $cli = false ): array {
		return is_multisite() ? self::refused( 'multisite', 'plan' ) : self::plan_with_hashes( $only, $cli )[0];
	}

	/**
	 * @param string[] $only
	 * @return array{0:array<string,mixed>,1:array<string,string>} 清單、每個工作各自的雜湊。
	 */
	private static function plan_with_hashes( array $only, bool $cli ): array {
		$state = YSTakeoverState::get();
		$facts = self::facts( $only );
		$facts = array_filter( $facts, static fn( array $fact ): bool => $fact['active'] || ( [] !== $only && $fact['has_settings'] ) );
		$hash  = [];
		$todo  = array_keys( $facts );
		$last  = array_intersect( $todo, [ 'menu-editor' ] ); // 最後才算：要知道哪幾支會一起停用，它們自己的頁不用列。
		foreach ( array_merge( array_diff( $todo, $last ), $last ) as $id ) {
			$along        = array_keys( array_filter( $facts, static fn( array $fact ): bool => ! empty( $fact['can'] ) ) );
			$facts[ $id ] = array_merge( $facts[ $id ], YSTakeoverSteps::plan( $id, $facts[ $id ], [ 'along' => $along ] + YSTakeoverSteps::context_of( $state, $id, $cli ) ) );
		}
		foreach ( $facts as $id => $fact ) {
			$hash[ $id ] = $fact['hash'];
		}
		$out         = self::answer( 'plan', $state, $facts, true );
		$out['hash'] = [] === $hash ? '' : hash( 'sha256', (string) wp_json_encode( $hash ) );
		if ( [] === $facts ) {
			$out['result'] = 'nothing';
		} elseif ( [] !== array_filter( array_column( $facts, 'can' ) ) ) {
			$out['result'] = 'ready';
		} else {
			$out['result'] = 'partial';
			[ $out['code'], $out['text'] ] = self::first_block( $facts );
		}
		return [ $out, $hash ];
	}

	/**
	 * 開始搬：記下這一輪，還沒動任何設定。上一輪沒做完的，內容沒變就接著做。
	 *
	 * @param string[] $only
	 * @param string   $hash 看過的那份清單的雜湊；跟現在算出來的不同就停（changed）。上次沒做完時也可以是 status() 給的接續碼。
	 * @param int      $by   按的人；指令是 0。
	 * @return array<string,mixed> 同 status()，run 是這一輪的代號。
	 */
	public static function start( array $only, string $hash, int $by, bool $cli ): array {
		return self::locked(
			'run',
			static function () use ( $only, $hash, $by, $cli ): array {
				$state = YSTakeoverState::get();
				$was   = 'run' === ( $state['action'] ?? '' ) && self::is_open( $state ) ? array_intersect_key( $state['jobs'], array_flip( $state['order'] ) ) : [];
				$half  = array_keys( array_filter( $was, static fn( array $row ): bool => in_array( $row['step'], [ 'saved', 'written', 'off' ], true ) || ( 'waiting' === $row['step'] && $row['held'] ) ) );
				if ( [] !== $only && [] !== array_diff( $half, $only ) ) { // 點名別的：做到一半的那一支不可以放著不管，也不可以沒說就替他做完。
					return array_merge( self::stopped( $state, 'finish_first' ), [ 'text' => YSTakeoverText::say( 'finish_first', [ 'plugins' => YSTakeoverText::names( array_diff( $half, $only ) ) ] ) ] );
				}
				if ( [] !== $was && hash_equals( self::resume_code( $state ), $hash ) ) {
					$state['run']   = self::new_run();
					$state['by']    = $by;
					$state['order'] = array_values( array_filter( $state['order'], static fn( string $id ): bool => [] === $only || in_array( $id, $only, true ) || 'waiting' !== $was[ $id ]['step'] ) );
					return self::begin( $state );
				}
				[ $plan, $hashes ] = self::plan_with_hashes( $only, $cli );
				$stopped           = array_filter( $was, static fn( array $row, string $id ): bool => 'off' === $row['step'] || ( 'written' === $row['step'] && ! isset( $hashes[ $id ] ) ), ARRAY_FILTER_USE_BOTH ); // 舊外掛已經停了，只差核對。
				if ( [] === $hashes && [] === $stopped ) {
					return array_merge( $plan, [ 'action' => 'run' ] );
				}
				if ( ! hash_equals( $plan['hash'], $hash ) ) {
					return array_merge( $plan, self::reason( 'changed' ), [ 'action' => 'run', 'result' => 'unfinished' ] );
				}
				$state = array_merge( YSTakeoverState::blank(), $state, [ 'action' => 'run', 'run' => self::new_run(), 'by' => $by, 'dismissed' => [] ] );
				$order = [];
				foreach ( self::ORDER as $id ) {
					$new  = $hashes[ $id ] ?? null;
					$left = $was[ $id ] ?? [];
					if ( isset( $stopped[ $id ] ) || ( null !== $new && in_array( $left['step'] ?? '', [ 'saved', 'written' ], true ) && ( $left['hash'] ?? '' ) === $new ) ) {
						$order[] = $id; // 上次做到一半、內容沒變：從原本那一步接著做。
						continue;
					}
					if ( null === $new ) {
						continue;
					}
					$order[]              = $id;
					$state['jobs'][ $id ] = array_merge( YSTakeoverSteps::blank_row(), YSTakeoverSteps::carry( $id, $state['jobs'][ $id ] ?? [] ), [ 'hash' => $new, 'base' => YSTakeoverSteps::base( $id ) ] );
				}
				$state['order'] = $order;
				return self::begin( $state );
			}
		);
	}

	/**
	 * 推進一步。
	 *
	 * @param string              $run   start()、start_undo() 給的代號；不是這一輪的回 busy。
	 * @param array<string,mixed> $check 瀏覽器回報的登入頁結果：{key:string,status:int,form:bool,proof:string}，沒有是 []。
	 * @param bool                $cli   指令：登入頁由網站自己打開確認，不回 ask。
	 * @return array<string,mixed> 同 status()。
	 */
	public static function next( string $run, array $check = [], bool $cli = false ): array {
		return self::locked(
			'run',
			static function () use ( $run, $check, $cli ): array {
				$state = YSTakeoverState::get();
				if ( '' === $run || ( $state['run'] ?? '' ) !== $run ) {
					return self::stopped( $state, 'busy' );
				}
				$id = self::next_job( $state );
				if ( ! self::is_open( $state ) || '' === $id ) {
					return self::finish( $state ); // 上一個回應沒收到，又問了一次。
				}
				$steps = new YSTakeoverSteps( $state, $id, $check, $cli );
				$sign  = 'undo' === $state['action'] ? $steps->back() : $steps->forward();
				$state = $steps->state();
				if ( 'lost' === $sign ) {
					return self::stopped( $state, YSTakeoverState::hold() ? 'write_failed' : 'busy' );
				}
				if ( 'wait' === $sign ) {
					return self::stopped( $state, $steps->reason() );
				}
				if ( 'end' === $sign || '' === self::next_job( $state ) ) {
					return self::finish( $state );
				}
				return self::going( $state, $steps->ask() );
			}
		);
	}

	/**
	 * 改回去之前先看：會做什麼（text）、哪幾個能改回、搬完後又改過的哪些會不見。不寫入。
	 *
	 * @param string[] $only
	 * @return array<string,mixed> 同 status()，看 undo.can、undo.jobs、undo.changed。
	 */
	public static function undo_plan( array $only = [] ): array {
		if ( is_multisite() ) {
			return self::refused( 'multisite', 'undo' );
		}
		$state = YSTakeoverState::get();
		$ids   = self::undoable( $state, $only );
		$facts = self::facts( $ids, [ 'order' => $ids ] + $state );
		foreach ( $ids as $id ) {
			$gone = YSTakeoverPlugins::missing( (array) ( $state['jobs'][ $id ]['files'] ?? [] ) );
			if ( [] !== YSTakeoverPlugins::main( $gone ) ) {
				$facts[ $id ]['blocks'] = [ YSTakeoverText::line( 'files_missing', [], $gone ) ];
			} elseif ( [] !== $gone ) {
				$facts[ $id ]['look'][] = YSTakeoverText::line( 'addons_gone', [], $gone );
			}
		}
		if ( in_array( 'simple-history', $ids, true ) && 'off' === ( new YSSimpleHistoryJob() )->undo_switch( YSTakeoverBackup::read( 'simple-history' ) ) ) {
			$facts['simple-history']['look'][] = YSTakeoverText::line( 'history_closes' );
		}
		$out           = self::answer( 'undo', $state, $facts );
		$out['undo']   = self::undo_view( $state, $ids );
		$out['result'] = [] === $ids ? 'nothing' : 'ready';
		$out['text']   = self::undo_text( $state, $ids );
		return $out;
	}

	/**
	 * 開始改回去；之後一樣用 next() 推進。
	 *
	 * @param string[] $only
	 * @param bool     $accept_loss 搬完後改過的會不見，已經說好了。
	 * @return array<string,mixed> 同 status()。
	 */
	public static function start_undo( array $only, bool $accept_loss, int $by, bool $cli ): array {
		return self::locked(
			'undo',
			static function () use ( $only, $accept_loss, $by ): array {
				$state = YSTakeoverState::get();
				$plan  = self::undo_plan( $only );
				if ( 'ready' !== $plan['result'] ) {
					return $plan;
				}
				if ( [] !== $plan['undo']['changed'] && ! $accept_loss ) {
					return array_merge( $plan, self::reason( 'undo_loss' ) );
				}
				$again = 'undo' === $state['action'] && self::is_open( $state ); // 接著上次的：試過幾次照算，不然一直讓請求當掉的外掛會沒完沒了。
				$state = array_merge( $state, [ 'action' => 'undo', 'run' => self::new_run(), 'by' => $by, 'dismissed' => [] ] );
				foreach ( $plan['undo']['jobs'] as $id ) {
					$state['jobs'][ $id ] = array_merge( $state['jobs'][ $id ], [ 'code' => '', 'kept' => false ], $again ? [] : [ 'tries' => 0 ] );
				}
				$state['order'] = $plan['undo']['jobs'];
				return self::begin( $state );
			}
		);
	}

	/** 「知道了」「先不用」：這一行說明不再出現。只收固定的幾種寫法。 @return array<string,mixed> 同 status()。 */
	public static function dismiss( string $what ): array {
		if ( 1 !== preg_match( '/^(?:done:[a-f0-9]{16}|offer:[a-z,-]{1,60})$/D', $what ) ) {
			return self::status();
		}
		return self::locked(
			'status',
			static function () use ( $what ): array {
				$state                = array_merge( YSTakeoverState::blank(), YSTakeoverState::get() );
				$state['dismissed'][] = $what;
				$state['dismissed']   = array_slice( array_values( array_unique( $state['dismissed'] ) ), -10 );
				return YSTakeoverState::save( $state ) ? self::status() : self::stopped( $state, 'write_failed' );
			}
		);
	}

	/** 某一個工作；不認得的代號回 null。 */
	public static function job( string $id ): ?YSTakeoverJob {
		switch ( $id ) {
			case 'hide-login':
				return new YSHideLoginJob();
			case 'menu-editor':
				return new YSMenuEditorJob();
			case 'loginpress':
				return new YSLoginPressJob();
			case 'simple-history':
				return new YSSimpleHistoryJob();
		}
		return null;
	}

	/** 要不要原始選單：只有接手 Admin Menu Editor 才要。沒有它的站不用為了這個拿掉別人的步驟、多跑一次選單。 */
	public static function needs_menu(): bool {
		return YSTakeoverSteps::facts( 'menu-editor' )['present'];
	}

	/** 不能做時的回應：什麼都不透露，只有原因。 @return array<string,mixed> */
	public static function refused( string $code, string $action = 'status', string $result = 'failed' ): array {
		return array_merge( self::shape(), [ 'action' => $action, 'result' => $result ], self::reason( $code ) );
	}

	/* ─────────────────────────── 一輪的開始與結束 ─────────────────────────── */

	/** 拿著鎖做；搶不到、寫不進去、出錯都回一份看得懂的回應。 @return array<string,mixed> */
	private static function locked( string $action, callable $work ): array {
		if ( is_multisite() ) {
			return self::refused( 'multisite', $action );
		}
		try {
			$out = YSTakeoverState::with_lock( $work );
		} catch ( \Throwable $e ) {
			$known = in_array( $e->getMessage(), [ 'write_failed', 'no_menu' ], true );
			if ( ! $known ) {
				YSErrorLog::write( 'YS Admin Menu takeover: ' . get_class( $e ) . ' ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ); // 給工程師看原因。
			}
			$out = self::stopped( YSTakeoverState::get(), $known ? $e->getMessage() : 'step_failed' );
		}
		return null === $out ? self::stopped( YSTakeoverState::get(), 'busy' ) : $out;
	}

	/** @param array<string,mixed> $state @return array<string,mixed> */
	private static function begin( array $state ): array {
		$state['started_at']  = time();
		$state['finished_at'] = 0;
		if ( ! YSTakeoverState::save( $state ) ) {
			return self::stopped( YSTakeoverState::get(), YSTakeoverState::hold() ? 'write_failed' : 'busy' );
		}
		return self::going( $state, null );
	}

	/**
	 * 還有下一步。text 是接下來要做什麼，進行中直接顯示。
	 *
	 * @param array<string,mixed>                 $state
	 * @param array{url:string,key:string}|null $ask
	 * @return array<string,mixed>
	 */
	private static function going( array $state, ?array $ask ): array {
		$id   = self::next_job( $state );
		$all  = count( $state['order'] );
		$text = '' === $id ? '' : YSTakeoverSteps::doing( $state['action'], $id, $state['jobs'][ $id ] );
		if ( '' !== $id && $all > 1 ) {
			$text .= YSTakeoverText::say( 'doing_count', [ 'n' => 1 + (int) array_search( $id, $state['order'], true ), 'all' => $all ] );
		}
		return array_merge(
			self::answer( $state['action'], $state, self::facts( $state['order'], $state ) ),
			[ 'result' => 'running', 'run' => $state['run'], 'more' => true, 'ask' => $ask, 'text' => $text ]
		);
	}

	/** 這一輪到這裡結束：記下時間、寫操作歷史。 @param array<string,mixed> $state @return array<string,mixed> */
	private static function finish( array $state ): array {
		$undo   = 'undo' === $state['action'];
		$rows   = [];
		foreach ( $state['order'] as $id ) {
			$rows[ $id ] = $state['jobs'][ $id ];
		}
		$steps  = array_column( $rows, 'step' );
		$good   = array_keys( array_filter( $rows, static fn( array $row ): bool => ( $undo ? 'undone' : 'done' ) === $row['step'] ) );
		$bad    = array_keys( array_filter( $rows, static fn( array $row ): bool => 'failed' === $row['step'] || 'on_failed' === $row['code'] || 'back_failed' === $row['code'] ) );
		$result = [] !== $bad ? 'failed' : ( count( $good ) === count( $rows ) ? ( $undo ? 'undone' : 'done' ) : ( in_array( 'waiting', $steps, true ) && ! $undo ? 'unfinished' : 'partial' ) );
		if ( 0 === $state['finished_at'] ) {
			$state['finished_at'] = time();
			if ( ! YSTakeoverState::save( $state ) ) {
				return self::stopped( $state, YSTakeoverState::hold() ? 'write_failed' : 'busy' );
			}
			self::log( $undo, $good, $bad, $state );
		}
		$out           = self::answer( $state['action'], $state, self::facts( $state['order'], $state ) );
		$out['result'] = $result;
		$out['run']    = $state['run'];
		foreach ( $rows as $id => $row ) {
			if ( ! in_array( $id, $good, true ) && '' !== $row['code'] ) {
				$out['code'] = $row['code'];
				$out['text'] = $row['why'];
				break;
			}
		}
		return $out;
	}

	/** 這個請求沒有做成，但這一輪還在（或根本不是這一輪）。 @param array<string,mixed> $state @return array<string,mixed> */
	private static function stopped( array $state, string $code ): array {
		$state = array_merge( YSTakeoverState::blank(), $state );
		$facts = self::facts( $state['order'], $state );
		return array_merge( self::answer( $state['action'], $state, $facts ), self::reason( $code ), [ 'result' => 'unfinished', 'hash' => self::is_open( $state ) ? self::resume_code( $state ) : '' ] );
	}

	/** @param string[] $good @param string[] $bad @param array<string,mixed> $state */
	private static function log( bool $undo, array $good, array $bad, array $state ): void {
		$say  = [];
		$good = $undo ? $good : array_diff( $good, [ 'simple-history' ] ); // 它核對的時候已經自己記了一筆。
		if ( [] !== $good ) {
			$say[] = YSTakeoverText::say( $undo ? 'log_undone' : 'log_done', [ 'plugins' => YSTakeoverText::names( $good ) ] );
		}
		foreach ( $bad as $id ) {
			$say[] = YSTakeoverText::step( $id, $undo ? 'log_undo_failed' : 'log_failed', [ 'plugins' => YSTakeoverText::names( [ $id ] ), 'reason' => $state['jobs'][ $id ]['why'] ] );
		}
		foreach ( $say as $text ) {
			YSHistory::record( [ 'source' => 'security', 'event' => 'takeover', 'level' => 'notice', 'people' => 'none', 'merge' => false, 'text' => $text ] );
		}
	}

	/** 這一輪下一個要動的工作；都做完或停住了是空字串。 @param array<string,mixed> $state */
	private static function next_job( array $state ): string {
		foreach ( $state['order'] as $id ) {
			$row = $state['jobs'][ $id ] ?? [];
			if ( 'undo' === $state['action'] ) {
				if ( 'undone' !== ( $row['step'] ?? '' ) && empty( $row['kept'] ) ) {
					return $id;
				}
				continue;
			}
			if ( 'failed' === ( $row['step'] ?? '' ) ) {
				return '';
			}
			if ( ! in_array( $row['step'] ?? '', self::RUN_ENDS, true ) ) {
				return $id;
			}
		}
		return '';
	}

	/** 上一輪還沒做完。最後一步做好、只差記下結束時間就斷了的，算做完。 @param array<string,mixed> $state */
	private static function is_open( array $state ): bool {
		return '' !== ( $state['run'] ?? '' ) && 0 === ( $state['finished_at'] ?? 0 ) && '' !== self::next_job( $state );
	}

	/** 這一輪真的做過事，或我們的設定還是上一次搬來的。只記下這一輪就斷掉的，跟還沒開始一樣。 @param array<string,mixed> $state */
	private static function touched( array $state ): bool {
		return 'undo' === $state['action'] || [] !== array_filter( $state['order'], static fn( string $id ): bool => 'waiting' !== ( $state['jobs'][ $id ]['step'] ?? 'waiting' ) || ! empty( $state['jobs'][ $id ]['held'] ) );
	}

	/** 接續碼：認這一輪，不認做到哪裡（離開那一頁之前送出的那一步，可能在新的一頁印好之後才做完）。 @param array<string,mixed> $state */
	private static function resume_code( array $state ): string {
		return hash( 'sha256', 'resume ' . $state['run'] );
	}

	private static function new_run(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/* ─────────────────────────── 站上的樣子與回應 ─────────────────────────── */

	/** 點名的（照固定順序）；沒點名是全部。 @param string[] $only @return string[] */
	private static function choose( array $only ): array {
		return [] === $only ? self::ORDER : array_values( array_intersect( self::ORDER, $only ) );
	}

	/**
	 * 站上有的那幾支現在怎樣；沒有的不在裡面。
	 *
	 * @param string[]            $ids   空的＝全部。
	 * @param array<string,mixed> $state 給了就連這一輪做過的也列，停用之後認不出來的也看得到結果。
	 * @return array<string,array<string,mixed>>
	 */
	private static function facts( array $ids, array $state = [] ): array {
		$out = [];
		foreach ( self::choose( $ids ) as $id ) {
			$fact = YSTakeoverSteps::facts( $id );
			if ( $fact['present'] || ( in_array( $id, $state['order'] ?? [], true ) && 'waiting' !== ( $state['jobs'][ $id ]['step'] ?? 'waiting' ) ) ) {
				$out[ $id ] = $fact;
			}
		}
		return $out;
	}

	/** @return array<string,mixed> 每一個鍵都在的空回應。 */
	private static function shape(): array {
		return [
			'version' => YS_ADMIN_MENU_VERSION,
			'action'  => 'status',
			'result'  => 'nothing',
			'code'    => '',
			'text'    => '',
			'hash'    => '',
			'run'     => '',
			'more'    => false,
			'jobs'    => [],
			'overlap' => [], // 一律是空的；讀這份 JSON 的程式找得到這個鍵。
			'login'   => null,
			'ask'     => null,
			'undo'    => [ 'can' => false, 'jobs' => [], 'changed' => [] ],
			'last'    => null,
		];
	}

	/**
	 * @param array<string,mixed>               $state
	 * @param array<string,array<string,mixed>> $facts
	 * @param bool                              $planned 剛算過清單：步驟看清單，不看上一次的記錄。
	 * @return array<string,mixed>
	 */
	private static function answer( string $action, array $state, array $facts, bool $planned = false ): array {
		$state         = array_merge( YSTakeoverState::blank(), $state );
		$out           = self::shape();
		$out['action'] = $action;
		foreach ( $facts as $id => $fact ) {
			$row = $state['jobs'][ $id ] ?? YSTakeoverSteps::blank_row();
			$job = [
				'id'       => $id,
				'label'    => YSTakeoverText::LABELS[ $id ],
				'present'  => $fact['present'],
				'active'   => $fact['on_now'],
				'edition'  => $fact['edition'],
				'version'  => $fact['version'],
				'can'      => [] === $fact['blocks'],
				'step'     => $row['step'],
				'code'     => $row['code'],
				'why'      => $row['why'],
				'moves'    => $fact['moves'] ?? [],
				'look'     => $fact['look'] ?? [],
				'narrower' => $fact['narrower'] ?? [],
				'wider'    => $fact['wider'] ?? [],
				'lost'     => $fact['lost'] ?? [],
				'blocks'   => [] === $fact['blocks'] && 'blocked' === $row['step'] && ! $planned ? $row['blocks'] : $fact['blocks'],
				'notes'    => self::notes( $id, $row, $fact ),
				'checked'  => $fact['checked'] ?? null,
			];
			if ( $planned ) {
				$job['step'] = $job['can'] ? 'waiting' : 'blocked';
				$job['code'] = $job['blocks'][0]['code'] ?? '';
				$job['why']  = $job['blocks'][0]['text'] ?? '';
			}
			$out['jobs'][] = $job;
		}
		foreach ( [ 'hide-login', 'loginpress' ] as $id ) {
			$row = $state['jobs'][ $id ] ?? [];
			if ( 'done' === ( $row['step'] ?? '' ) && '' !== ( $row['login'] ?? '' ) ) {
				$out['login'] = [ 'url' => YSLoginCheck::login_url(), 'check' => $row['login'] ];
			}
		}
		$out['undo'] = self::undo_view( $state, self::undoable( $state, [] ) );
		if ( '' !== $state['run'] ) {
			$out['last'] = [ 'action' => $state['action'], 'at' => $state['finished_at'] ?: $state['updated_at'], 'by' => $state['by'] ];
		}
		return $out;
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $fact @return array<int,array<string,mixed>> */
	private static function notes( string $id, array $row, array $fact ): array {
		$out = in_array( $row['step'], [ 'off', 'done' ], true ) ? array_values( array_filter( $fact['notes'], static fn( array $line ): bool => 'leftover' !== $line['code'] ) ) : $fact['notes']; // 剛停用、剛搬完的，它的設定本來就還在。
		if ( 'done' === $row['step'] && $fact['on_now'] ) {
			$out[] = YSTakeoverText::line( 'came_back' );
			if ( 'hide-login' === $id && $fact['active'] && ( new YSHideLoginJob() )->differs() ) {
				$out[] = YSTakeoverText::line( 'login_two_slugs' );
			}
		}
		if ( 'done' === $row['step'] && 'unknown' === $row['login'] ) {
			$out[] = YSTakeoverText::line( 'login_not_checked' );
		}
		if ( 'access_kept' === $row['code'] ) {
			$out[] = YSTakeoverText::line( 'access_kept' );
		}
		if ( ! empty( $row['held'] ) && in_array( $row['step'], [ 'waiting', 'failed' ], true ) ) {
			$out[] = YSTakeoverText::line( 'still_ours' );
		}
		$left = 'undone' === $row['step'] ? array_diff_key( $row['left'] ?? [], array_flip( (array) get_option( 'active_plugins', [] ) ) ) : []; // 後來自己啟用了的不再提。
		if ( [] !== $left ) {
			$out[] = YSTakeoverPlugins::left( $left );
		}
		return $out;
	}

	/** 改得回去的工作，照改回去的先後。 @param array<string,mixed> $state @param string[] $only @return string[] */
	private static function undoable( array $state, array $only ): array {
		$out = [];
		foreach ( array_reverse( self::choose( $only ) ) as $id ) {
			$row = $state['jobs'][ $id ] ?? [];
			if ( ( in_array( $row['step'] ?? '', self::UNDO_FROM, true ) || ! empty( $row['held'] ) ) && null !== YSTakeoverBackup::read( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $state @param string[] $ids @return array{can:bool,jobs:string[],changed:string[]} */
	private static function undo_view( array $state, array $ids ): array {
		$changed = [];
		foreach ( $ids as $id ) {
			if ( 'simple-history' === $id ) { // 只放回開關：改過保留天數不會不見。
				if ( 'on' === ( new YSSimpleHistoryJob() )->undo_switch( YSTakeoverBackup::read( $id ) ) ) {
					$changed[] = YSTakeoverText::OPTIONS[ YSHistorySettings::OPTION ];
				}
				continue;
			}
			foreach ( YSTakeoverSteps::edited( $id, $state['jobs'][ $id ] ?? [] ) as $name ) {
				$changed[] = YSTakeoverText::OPTIONS[ $name ] ?? $name;
			}
		}
		return [ 'can' => [] !== $ids, 'jobs' => $ids, 'changed' => $changed ];
	}

	/** 改回去會做什麼。搬之前就停用的，不會啟用它。 @param array<string,mixed> $state @param string[] $ids */
	private static function undo_text( array $state, array $ids ): string {
		$ids  = array_values( array_intersect( self::ORDER, $ids ) );
		$off  = array_values( array_filter( $ids, static fn( string $id ): bool => [] === ( $state['jobs'][ $id ]['files'] ?? [] ) ) );
		$on   = array_values( array_diff( $ids, $off ) );
		$text = '';
		if ( [] !== $ids ) {
			$text = YSTakeoverText::say( [] === $on ? 'undo_settings' : ( [ 'simple-history' ] === $ids ? 'undo_on_history' : 'undo_on' ), [ 'plugins' => YSTakeoverText::names( $on ) ] );
		}
		return $text . ( [] === $off ? '' : YSTakeoverText::say( 'undo_not_on', [ 'plugins' => YSTakeoverText::names( $off ) ] ) );
	}

	/** 做到哪裡的一句話：第一個還沒做完的工作。 @param array<string,mixed> $state */
	private static function where( array $state ): string {
		$id  = self::next_job( $state );
		$row = $state['jobs'][ $id ] ?? [];
		return '' === $id ? '' : YSTakeoverSteps::describe( $id, $row );
	}

	/** @param array<string,array<string,mixed>> $facts @return array{0:string,1:string} */
	private static function first_block( array $facts ): array {
		foreach ( $facts as $fact ) {
			if ( [] !== $fact['blocks'] ) {
				return [ $fact['blocks'][0]['code'], $fact['blocks'][0]['text'] ];
			}
		}
		return [ '', '' ];
	}

	/** @return array{code:string,text:string} */
	private static function reason( string $code ): array {
		return [ 'code' => $code, 'text' => YSTakeoverText::say( $code ) ];
	}
}
