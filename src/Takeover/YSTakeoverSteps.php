<?php
/**
 * v1.15.0：一個工作的一步。YSTakeover 每個請求叫一次 forward()（搬過來）或 back()（改回去）。
 *
 * 規則：先做事、從資料庫讀回成功，才存新的步驟。中途斷掉時記錄停在原本那一步，再叫一次會接著做，結果相同。
 * 出錯時先把我們的設定放回去；舊外掛已經停了就先重新啟用它。
 *
 * forward()、back() 回：ok（這一步好了）、end（這一輪到這裡停）、wait（現在做不了，留在原地，原因看 reason()）、lost（記錄沒有寫成）。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\Menu\YSSettingsInUse;
use YangSheep\AdminMenu\YSErrorLog;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverSteps {

	/** 同一步連續幾次沒有回來就不再試。 */
	private const MOST_TRIES = 2;

	/** @var array<string,true> 這個請求剛停用的：它的程式還載入著，不可以當成「還在跑」。 */
	private static array $stopped = [];

	/** @var array<string,mixed> */
	private array $state;

	private string $id;

	/** @var array<string,mixed> */
	private array $check;

	private bool $cli;

	/** @var array{url:string,key:string}|null */
	private ?array $ask = null;

	private string $reason = '';

	/**
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $check 瀏覽器回報的登入頁結果。
	 */
	public function __construct( array $state, string $id, array $check, bool $cli ) {
		$this->state = $state;
		$this->id    = $id;
		$this->check = $check;
		$this->cli   = $cli;
	}

	/** @return array<string,mixed> */
	public function state(): array {
		return $this->state;
	}

	/** 要瀏覽器打開哪一頁再回報；不用是 null。 @return array{url:string,key:string}|null */
	public function ask(): ?array {
		return $this->ask;
	}

	/** wait 的原因代碼。 */
	public function reason(): string {
		return $this->reason;
	}

	/** @return array<string,mixed> 一個工作在記錄裡的那一格，什麼都還沒做。 */
	public static function blank_row(): array {
		return [
			'step'     => 'waiting',
			'hash'     => '',
			'base'     => '',
			'at'       => 0,
			'files'    => [],
			'left'     => [],
			'after'    => [],
			'theirs'   => '',
			'seen'     => [],
			'code'     => '',
			'why'      => '',
			'blocks'   => [],
			'tries'    => 0,
			'kept'     => false,
			'check'    => '',
			'check_at' => 0,
			'login'    => '',
			'held'     => false, // 我們的設定是（或可能已經是）搬來的內容，還沒放回。
			'from'     => '',    // 從它的哪一版搬來：pro、free。
			'again'    => false, // 搬完之後又從頭搬。
			'edited'   => [],    // 從頭搬之前，店家改過搬來的內容的選項。
		];
	}

	/**
	 * 從頭搬一次時，上一次那一格要留下來的。我們的設定還是搬來的內容時，備份與停用過哪些都沿用第一次的，改回去才回得到搬之前。
	 *
	 * @param array<string,mixed> $old
	 * @return array<string,mixed>
	 */
	public static function carry( string $id, array $old ): array {
		$old = array_merge( self::blank_row(), $old );
		$out = [ 'after' => $old['after'], 'files' => $old['files'], 'held' => $old['held'], 'from' => $old['from'], 'again' => $old['again'] || 'done' === $old['step'], 'edited' => $old['held'] ? self::edited( $id, $old ) : [] ];
		if ( 'simple-history' === $id && $out['again'] ) {
			$out['after'] = []; // 只有一個開關，不會疊兩次：換過又再換的，重新備份，改回去才是這一次按下去之前的樣子。
		}
		return $out;
	}

	/** 改回去會不見的：搬好之後又被改過，而且跟原本的不同。 @param array<string,mixed> $row @return string[] 選項名 */
	public static function edited( string $id, array $row ): array {
		$names = (array) ( $row['edited'] ?? [] );
		$after = (array) ( $row['after'] ?? [] );
		foreach ( YSTakeoverBackup::hashes( array_keys( $after ) ) as $name => $now ) {
			if ( $now !== $after[ $name ] ) {
				$names[] = $name;
			}
		}
		return [] === $names ? [] : array_values( array_intersect( array_unique( $names ), self::not_original( $id ) ) );
	}

	/** 現在跟備份裡原本的不同的。 @return string[] 選項名 */
	private static function not_original( string $id ): array {
		$was = YSTakeoverBackup::read( $id )['ours'] ?? [];
		$now = YSTakeoverBackup::stored( array_keys( $was ) );
		return array_keys( array_filter( $was, static fn( array $row, string $name ): bool => $row['exists'] !== $now[ $name ]['exists'] || $row['raw'] !== $now[ $name ]['raw'], ARRAY_FILTER_USE_BOTH ) );
	}

	/* ─────────────────────────── 站上現在怎樣 ─────────────────────────── */

	/**
	 * YSTakeoverJob::status() 加上外掛檔：files（要停用的，照啟用清單的先後）、on_now（啟用清單裡有沒有它）。
	 *
	 * @return array<string,mixed>
	 */
	public static function facts( string $id ): array {
		$found = [];
		try {
			$fact = YSTakeover::job( $id )->status();
		} catch ( \Throwable $e ) {
			self::note( $id, $e );
			$found = YSTakeoverPlugins::find( $id )['files'];
			$on    = [] !== array_filter( array_column( $found, 'active' ) );
			$fact  = [ 'present' => [] !== $found, 'active' => $on, 'edition' => $found[0]['edition'] ?? 'free', 'version' => $found[0]['version'] ?? '', 'has_settings' => false, 'blocks' => [ YSTakeoverText::line( 'plan_failed' ) ], 'notes' => [] ];
		}
		$fact += [ 'files' => [], 'on_now' => false ];
		if ( ! $fact['present'] ) {
			return $fact;
		}
		$found          = YSTakeoverPlugins::find( $id )['files'];
		$active         = array_filter( $found, static fn( array $file ): bool => $file['active'] );
		$fact['files']  = array_values( array_column( array_filter( $active, static fn( array $file ): bool => ! $file['mu'] ), 'file' ) );
		$fact['on_now'] = [] !== $active;
		if ( isset( self::$stopped[ $id ] ) ) {
			$fact['active'] = $fact['on_now'];
		} elseif ( $fact['active'] && [] !== array_filter( array_column( $active, 'mu' ) ) ) {
			$fact['blocks'][] = YSTakeoverText::line( 'mu_plugin' );
		} elseif ( $fact['active'] && [] === array_filter( $active, static fn( array $file ): bool => ! $file['addon'] ) ) {
			$fact['blocks'][] = YSTakeoverText::line( 'no_file' );
			$fact['on_now']   = true;
		}
		return $fact;
	}

	/**
	 * 算一遍清單。出錯當成不能搬，不讓一支的問題擋住其他的。
	 *
	 * @param array<string,mixed> $fact    facts() 的結果。
	 * @param array<string,mixed> $context
	 * @return array<string,mixed> YSTakeoverJob::plan() 的內容；blocks 併好 facts() 的。
	 */
	public static function plan( string $id, array $fact, array $context ): array {
		$empty = [ 'can' => false, 'hash' => '', 'moves' => [], 'look' => [], 'narrower' => [], 'wider' => [], 'lost' => [], 'blocks' => [] ];
		try {
			$plan = array_merge( $empty, YSTakeover::job( $id )->plan( $context ) );
		} catch ( \Throwable $e ) {
			$no_menu = 'no_menu' === $e->getMessage();
			if ( ! $no_menu ) {
				self::note( $id, $e );
			}
			$plan = array_merge( $empty, [ 'blocks' => [ YSTakeoverText::line( $no_menu ? 'no_menu' : 'plan_failed' ) ] ] );
		}
		if ( ! empty( $context['row']['held'] ) && null === YSTakeoverBackup::read( $id ) ) { // 再搬一次會把搬來的當成搬之前的，改回去就變成兩邊都不擋。
			$plan['blocks'][] = YSTakeoverText::line( 'backup_lost' );
		}
		$own            = array_column( $plan['blocks'], 'code' );
		$plan['blocks'] = array_merge( array_filter( $fact['blocks'], static fn( array $line ): bool => ! in_array( $line['code'], $own, true ) ), $plan['blocks'] );
		$plan['can']    = [] === $plan['blocks'];
		$plan['hash']   = hash( 'sha256', $plan['hash'] . '|' . implode( ',', array_column( $plan['blocks'], 'code' ) ) . '|' . implode( ',', $fact['files'] ) );
		return $plan;
	}

	/**
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $check
	 * @return array<string,mixed> 見 YSTakeoverJob::plan()。
	 */
	public static function context_of( array $state, string $id, bool $cli, array $check = [] ): array {
		$row    = array_merge( self::blank_row(), $state['jobs'][ $id ] ?? [] );
		$before = null;
		$half   = $row['held'] && ! $row['again'] && [] === $row['after'] && [] === $row['edited']; // 寫到一半斷掉，寫了什麼沒記下來。
		if ( $half || in_array( $row['step'], [ 'saved', 'written' ], true ) || ( [] !== $row['after'] && YSTakeoverBackup::hashes( array_keys( $row['after'] ) ) === $row['after'] ) ) {
			$backup = YSTakeoverBackup::read( $id );
			$before = null === $backup ? null : YSTakeoverBackup::ours_values( [ 'ours' => $backup['base'] ?? $backup['ours'] ] );
		}
		return [
			'at'          => (int) ( $state['started_at'] ?? 0 ) ?: time(),
			'by'          => (int) ( $state['by'] ?? 0 ),
			'cli'         => $cli,
			'row'         => $row,
			'ours_before' => $before,
			'check'       => $check,
		];
	}

	/** 對方與我們現在的選項原字串，合起來的雜湊。 */
	public static function base( string $id ): string {
		try {
			$what = YSTakeover::job( $id )->snapshot();
		} catch ( \Throwable $e ) {
			self::note( $id, $e );
			return '';
		}
		return self::sum( array_merge( $what['ours'], $what['theirs'] ) );
	}

	/** 要寫哪一步的話：記錄停在一半時，舊外掛可能被人停用、或又啟用了。 */
	public static function shown( string $step, bool $on ): string {
		if ( 'written' === $step && ! $on ) {
			return 'off';
		}
		if ( 'off' === $step && $on ) {
			return 'on_again';
		}
		return $step;
	}

	/** 做到哪裡的一句話。 @param array<string,mixed> $row */
	public static function describe( string $id, array $row ): string {
		$step = 'off' === $row['step'] && 'back_failed' === $row['code'] ? 'back_failed' : self::shown( $row['step'], [] !== YSTakeoverPlugins::active_in_db( $row['files'] ?? [] ) );
		if ( ! empty( $row['held'] ) ) { // 我們的設定還是搬來的內容。
			$step = [ 'waiting' => 'again', 'failed' => 'back_failed' ][ $step ] ?? $step;
			if ( 'menu-editor' === $id && YSSettingsInUse::no_backup() ) {
				$step = 'no_backup';
			}
		}
		return YSTakeoverText::step( $id, 'at_' . $step, [ 'plugin' => YSTakeoverText::LABELS[ $id ], 'reason' => $row['why'] ] );
	}

	/** 接下來要做什麼的一句話（進行中顯示）。 @param array<string,mixed> $row */
	public static function doing( string $action, string $id, array $row ): string {
		$row = array_merge( self::blank_row(), $row );
		if ( 'undo' === $action ) {
			$code = 'undo_on' === $row['step'] || [] === array_diff( $row['files'], YSTakeoverPlugins::active_in_db( $row['files'] ) ) ? 'doing_put_back' : 'doing_turn_on';
		} else {
			$step = 'written' === $row['step'] && [] === $row['files'] ? 'off' : $row['step']; // 本來就沒啟用：沒有東西要停。
			$code = 'off' === $step && in_array( $id, [ 'hide-login', 'loginpress' ], true ) ? 'doing_login' : 'doing_' . $step;
		}
		return YSTakeoverText::step( $id, $code, [ 'plugin' => YSTakeoverText::LABELS[ $id ] ] );
	}

	/* ─────────────────────────── 搬過來 ─────────────────────────── */

	public function forward(): string {
		$step = $this->row()['step'];
		try {
			switch ( $step ) {
				case 'saved':
					return $this->write();
				case 'written':
					return $this->turn_off();
				case 'off':
					return $this->confirm();
				default:
					return $this->prepare();
			}
		} catch ( \Throwable $e ) {
			self::note( $this->id, $e );
			if ( 'off' === $step ) {
				return $this->back_out( 'step_failed' );
			}
			return in_array( $step, [ 'saved', 'written' ], true ) && ! $this->put_back() ? $this->wait( 'write_failed' ) : $this->fail( 'step_failed' );
		}
	}

	/** waiting → saved：再算一次，跟看過的清單一樣才備份。 */
	private function prepare(): string {
		$row  = $this->row();
		$fact = self::facts( $this->id );
		if ( ! $fact['present'] || ( ! $fact['active'] && ! $fact['has_settings'] ) ) {
			return $this->changed();
		}
		$context = $this->context();
		$plan    = self::plan( $this->id, $fact, $context );
		if ( ! $plan['can'] ) {
			return $this->block( $plan['blocks'] );
		}
		// 前一個工作剛停掉的外掛會少一頁選單，算出來的內容可能跟著變；兩邊的設定都沒動過就還是同一份。
		if ( $plan['hash'] !== $row['hash'] && ! ( $this->earlier_done() && '' !== $row['base'] && self::base( $this->id ) === $row['base'] ) ) {
			return $this->changed();
		}
		$what    = YSTakeover::job( $this->id )->snapshot();
		$same    = null !== $context['ours_before'];
		$first   = $row['held'] && ( ! ( $row['again'] && [] !== $fact['files'] ) || $this->shows_before() ); // 店家自己又啟用它再搬的，才從現在的樣子重新備份。
		$keep    = $first || $same;
		$files   = $first ? array_values( array_unique( array_merge( $row['files'], $fact['files'] ) ) ) : $fact['files'];
		$problem = YSTakeoverBackup::write( $this->id, $this->state['run'], $what, $files, $keep, $same );
		if ( 'backup_too_big' === $problem ) {
			return $this->block( [ YSTakeoverText::line( $problem ) ] );
		}
		if ( '' !== $problem ) {
			return $this->fail( $problem );
		}
		$held = $row['held'] && $keep;
		return $this->go( 'saved', [ 'hash' => $plan['hash'], 'files' => $files, 'theirs' => self::sum( $what['theirs'] ), 'tries' => 0, 'held' => $held, 'from' => $held && '' !== $row['from'] ? $row['from'] : $fact['edition'], 'again' => false, 'edited' => $keep ? $row['edited'] : [] ] );
	}

	/** 網站現在照的就是第一次搬之前的那一份（YSSettingsInUse）：改回去還是回到那時候。 */
	private function shows_before(): bool {
		return 'menu-editor' === $this->id && null !== YSSettingsInUse::before();
	}

	/** saved → written：寫我們的設定。 */
	private function write(): string {
		$fresh = ! $this->row()['held'];
		if ( $this->theirs_changed() ) { // 店家改過搬來的內容時留著，請他重新看清單。
			return [] !== self::edited( $this->id, $this->row() ) || $this->put_back() ? $this->changed() : $this->wait( 'write_failed' );
		}
		if ( $fresh && 'ok' !== $this->go( 'saved', [ 'held' => true ] ) ) { // 先記下來：寫到一半就斷的，也要知道我們的設定可能已經換了。
			return 'lost';
		}
		$done = YSTakeover::job( $this->id )->apply( $this->context() );
		if ( $done['ok'] ) {
			return $this->go( 'written', [ 'after' => $done['after'], 'seen' => $done['seen'], 'tries' => 0 ] );
		}
		if ( in_array( $done['code'], [ 'busy', 'write_conflict' ], true ) ) { // 這一次什麼都沒寫。
			$this->set( $fresh ? [ 'held' => false ] : [ 'edited' => 'busy' === $done['code'] ? $this->row()['edited'] : self::not_original( $this->id ) ] );
			if ( 'busy' === $done['code'] ) {
				return $this->save() ? $this->wait( 'busy' ) : 'lost';
			}
			return $this->fail( 'write_conflict' ); // 有人剛改過選單設定：不放回備份，不然會蓋掉他存的。
		}
		return $this->put_back() ? $this->fail( $done['code'] ) : $this->wait( 'write_failed' );
	}

	/** written → off：停用舊外掛。 */
	private function turn_off(): string {
		$row = $this->row();
		if ( [] === $row['files'] ) {
			return $this->go( 'off', [ 'tries' => 0 ] ); // 本來就沒啟用，只搬設定。
		}
		if ( [] === YSTakeoverPlugins::active_in_db( $row['files'] ) ) {
			return $this->off(); // 上一個請求停用成功、還沒記下來就斷了。
		}
		if ( YSTakeoverBackup::hashes( array_keys( $row['after'] ) ) !== $row['after'] ) {
			return $this->changed(); // 寫好之後有人又存過我們的設定：留著他存的，請人重新看清單。
		}
		if ( $this->theirs_changed() ) {
			return $this->put_back() ? $this->changed() : $this->wait( 'write_failed' );
		}
		if ( $row['tries'] >= self::MOST_TRIES ) {
			return $this->put_back() ? $this->fail( 'off_failed' ) : $this->wait( 'write_failed' );
		}
		if ( 'ok' !== $this->go( 'written', [ 'tries' => $row['tries'] + 1 ] ) ) { // 先記次數：停用時整個請求可能就結束了。
			return 'lost';
		}
		$done = YSTakeoverPlugins::deactivate( $row['files'] );
		if ( $done['ok'] ) {
			return $this->off();
		}
		return $this->put_back() ? $this->fail( $done['code'] ) : $this->wait( 'write_failed' );
	}

	private function off(): string {
		self::$stopped[ $this->id ] = true;
		try {
			YSTakeover::job( $this->id )->after_off( $this->context() );
		} catch ( \Throwable $e ) {
			self::note( $this->id, $e ); // 收拾不乾淨不影響結果。
		}
		return $this->go( 'off', [ 'tries' => 0 ] );
	}

	/** off → done：舊外掛已經沒載入，看結果對不對。 */
	private function confirm(): string {
		$row     = $this->row();
		$back    = YSTakeoverPlugins::active_in_db( $row['files'] );
		$running = [] !== $row['files'] && self::facts( $this->id )['active'];
		if ( [] !== $back || $running ) {
			// 全部回來而且在跑，或有程式不經過啟用清單直接載入它：只放回我們的設定。只回來一部分：先把整組重新啟用。
			if ( ! $running || ! in_array( count( $back ), [ 0, count( $row['files'] ) ], true ) ) {
				return $this->back_out( 'off_forced' );
			}
			return $this->put_back() ? $this->fail( 'off_forced' ) : $this->wait( 'write_failed' );
		}
		$key = is_string( $this->check['key'] ?? null ) ? $this->check['key'] : '';
		if ( '' === $row['check'] || ! hash_equals( (string) $row['check'], hash( 'sha256', $key ) ) || time() - (int) $row['check_at'] > YSLoginCheck::LIFETIME ) {
			$this->check = []; // 不是這一次發的通行碼，或過期了：不算數，重新請他打開一次。
		}
		$seen   = YSTakeover::job( $this->id )->verify( $this->context() );
		$result = $seen['result'];
		if ( 'ask' === $result ) {
			// 先存通行碼的雜湊，登入頁才認得。
			if ( 'ok' !== $this->go( 'off', [ 'check' => hash( 'sha256', $seen['ask']['key'] ), 'check_at' => time() ] ) ) {
				return 'lost';
			}
			if ( ! $this->cli ) {
				$this->ask = $seen['ask'];
				return 'ok';
			}
			$result = YSLoginCheck::from_server( $seen['ask']['url'], $seen['ask']['key'] );
		} elseif ( 'unknown' === $result && [] !== $this->check ) {
			$result = YSLoginCheck::from_server( YSLoginCheck::url_for( $key ), $key ); // 瀏覽器讀不到：網站自己試一次。
		}
		if ( 'failed' === $result ) {
			return $this->back_out( '' === $seen['code'] ? 'login_failed' : $seen['code'], $seen['args'] ?? [] );
		}
		$login = 'ask' === $seen['result'] || [] !== $this->check ? $result : '';
		return $this->go( 'done', [ 'code' => '', 'why' => '', 'seen' => [], 'check' => '', 'check_at' => 0, 'login' => $login ] );
	}

	/** 停用之後才發現不對：重新啟用舊外掛、放回我們的設定。 @param array<string,string|int> $args 原因那一句要填的值。 */
	private function back_out( string $code, array $args = [] ): string {
		$row = $this->row();
		$on  = [] === $row['files'] ? [ 'ok' => true, 'left' => [] ] : YSTakeoverPlugins::activate( $row['files'] );
		if ( $on['ok'] ) {
			unset( self::$stopped[ $this->id ] );
			return $this->put_back() ? $this->fail( $code, $args, [] === $on['left'] ? '' : YSTakeoverText::full( YSTakeoverPlugins::left( $on['left'] ) ) ) : $this->wait( 'write_failed' );
		}
		// 啟用不了。選單的限制留著（放回去會全部消失）；登入網址與登入頁則要讓人進得來；操作歷史留著開，總要有一邊在記。
		if ( 'menu-editor' !== $this->id ) {
			$this->put_back( true );
		}
		$this->set( [ 'code' => 'back_failed', 'why' => YSTakeoverText::say( $code, $args ) . YSTakeoverText::say( 'back_failed' ), 'check' => '' ] );
		return $this->save() ? 'end' : 'lost';
	}

	/* ─────────────────────────── 改回去 ─────────────────────────── */

	public function back(): string {
		$row = $this->row();
		try {
			$main = YSTakeoverPlugins::main( $row['files'] );
			$off  = array_diff( $row['files'], YSTakeoverPlugins::active_in_db( $row['files'] ) );
			$gave = 'undo_on' === $row['step'] || $row['tries'] >= self::MOST_TRIES; // 附加外掛試過了，不再等它。
			if ( [] === $row['files'] || ( self::facts( $this->id )['active'] && [] === ( $gave ? array_intersect( $main, $off ) : $off ) ) ) {
				return $this->restore( array_intersect_key( $row['left'], array_flip( $off ) ) + array_fill_keys( $off, '' ) );
			}
			if ( [] !== YSTakeoverPlugins::missing( $main ) ) {
				$this->set( [ 'code' => 'files_missing', 'why' => YSTakeoverText::say( 'files_missing' ), 'kept' => true ] );
				return $this->save() ? 'ok' : 'lost';
			}
			if ( $row['tries'] >= self::MOST_TRIES ) {
				return $this->not_on( YSTakeoverText::LABELS[ $this->id ], '' );
			}
			if ( 'ok' !== $this->go( $row['step'], [ 'tries' => $row['tries'] + 1 ] ) ) { // 先記次數：啟用時可能整個請求就結束了。
				return 'lost';
			}
			$backup = YSTakeoverBackup::read( $this->id );
			if ( null === $backup || ! YSTakeoverBackup::restore_theirs( $backup ) ) {
				return $this->wait( 'write_failed' );
			}
			$on = YSTakeoverPlugins::activate( $row['files'] );
			if ( ! $on['ok'] ) {
				return $this->not_on( $on['plugin'], $on['error'] );
			}
			unset( self::$stopped[ $this->id ] );
			return $this->go( 'undo_on', [ 'left' => $on['left'] ] + ( 'undo_on' === $row['step'] ? [] : [ 'tries' => 0 ] ) ); // 下一個請求它才真的在跑，那時再放回我們的。
		} catch ( \Throwable $e ) {
			self::note( $this->id, $e );
			return $this->wait( 'step_failed' );
		}
	}

	/** 放回我們的設定。 @param array<string,string> $left 沒有跟著啟用的附加外掛，檔案 => 原因。 */
	private function restore( array $left ): string {
		$done = [ 'ok' => true, 'code' => '' ];
		if ( $this->row()['held'] ) { // 只備份好、還沒寫過的，我們的設定不動：中間存過的才不會不見。
			$backup = YSTakeoverBackup::read( $this->id );
			$done   = null === $backup ? [ 'ok' => false, 'code' => 'write_failed' ] : YSTakeover::job( $this->id )->undo( $backup, $this->context() );
		}
		if ( ! $done['ok'] ) {
			return $this->wait( 'busy' === $done['code'] ? 'busy' : 'write_failed' );
		}
		return $this->go( 'undone', [ 'code' => $done['code'], 'why' => '', 'left' => $left, 'after' => [], 'seen' => [], 'login' => '', 'check' => '', 'tries' => 0, 'held' => false, 'again' => false, 'edited' => [] ] );
	}

	/** 舊外掛啟用不了：我們的設定不動，停在這裡。 */
	private function not_on( string $plugin, string $message ): string {
		$this->set( [ 'code' => 'on_failed', 'why' => YSTakeoverText::say( 'on_failed', [ 'plugin' => $plugin, 'message' => '' === $message ? '它沒有跑起來。' : $message ] ) ] );
		return $this->save() ? 'end' : 'lost';
	}

	/* ─────────────────────────── 記錄 ─────────────────────────── */

	/** @return array<string,mixed> */
	private function row(): array {
		return array_merge( self::blank_row(), $this->state['jobs'][ $this->id ] ?? [] );
	}

	/** @param array<string,mixed> $more */
	private function set( array $more ): void {
		$this->state['jobs'][ $this->id ] = array_merge( $this->row(), $more, [ 'at' => time() ] );
	}

	/** @param array<string,mixed> $more */
	private function go( string $step, array $more ): string {
		$this->set( [ 'step' => $step ] + $more );
		return $this->save() ? 'ok' : 'lost';
	}

	private function save(): bool {
		return YSTakeoverState::save( $this->state );
	}

	private function wait( string $code ): string {
		$this->reason = $code;
		return 'wait';
	}

	/** 已經退回了，停住整輪。$args：那一句要填的值；$also：後面要多說的一句。 @param array<string,string|int> $args */
	private function fail( string $code, array $args = [], string $also = '' ): string {
		$this->set( [ 'step' => 'failed', 'code' => $code, 'why' => YSTakeoverText::say( $code, $args ) . $also, 'after' => [], 'seen' => [], 'check' => '', 'tries' => 0 ] );
		return $this->save() ? 'end' : 'lost';
	}

	/** 跟看過的清單不同了：什麼都還沒停用，回到最前面，請人重新看一次。 */
	private function changed(): string {
		$this->set( [ 'step' => 'waiting', 'code' => 'changed', 'why' => YSTakeoverText::say( 'changed' ), 'seen' => [], 'tries' => 0 ] );
		return $this->save() ? 'end' : 'lost';
	}

	/** 條件不符：什麼都沒動，跳過它，後面的照做。 @param array<int,array<string,mixed>> $blocks */
	private function block( array $blocks ): string {
		$blocks = array_values( $blocks );
		return $this->go( 'blocked', [ 'code' => $blocks[0]['code'], 'why' => $blocks[0]['text'], 'blocks' => $blocks ] );
	}

	/** 把我們的設定放回備份那時候。還沒寫過的不用動。 */
	private function put_back( bool $without_plugin = false ): bool {
		if ( ! $this->row()['held'] ) {
			return true;
		}
		$backup = YSTakeoverBackup::read( $this->id );
		if ( null === $backup ) {
			return false;
		}
		try {
			$ok = (bool) YSTakeover::job( $this->id )->undo( $backup, $this->context() + [ 'without_plugin' => $without_plugin ] )['ok'];
		} catch ( \Throwable $e ) {
			self::note( $this->id, $e );
			return false;
		}
		if ( $ok && ! $without_plugin ) {
			$this->set( [ 'held' => false, 'again' => false, 'edited' => [], 'after' => [] ] );
		}
		return $ok;
	}

	/** @return array<string,mixed> */
	private function context(): array {
		return self::context_of( $this->state, $this->id, $this->cli, $this->check );
	}

	private function theirs_changed(): bool {
		return self::sum( YSTakeover::job( $this->id )->snapshot()['theirs'] ) !== $this->row()['theirs'];
	}

	/** 這一輪前面有工作已經完成。 */
	private function earlier_done(): bool {
		foreach ( $this->state['order'] as $id ) {
			if ( $id === $this->id ) {
				return false;
			}
			if ( 'done' === ( $this->state['jobs'][ $id ]['step'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param string[] $names */
	private static function sum( array $names ): string {
		$hashes = YSTakeoverBackup::hashes( $names );
		ksort( $hashes );
		return hash( 'sha256', (string) wp_json_encode( $hashes ) );
	}

	/** 給工程師看的原因；不含設定內容。 */
	private static function note( string $id, \Throwable $e ): void {
		YSErrorLog::write( 'YS Admin Menu takeover (' . $id . '): ' . get_class( $e ) . ' ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
}
