<?php
/**
 * v1.15.0：「選單與權限」表格上方那一行：側欄、登入頁、操作紀錄現在由哪支外掛負責，旁邊一個按鈕可以換過來。
 *
 * 有話要說時由它印，建議排序那一行（YSSuggestedOrderBar）就不印，不疊兩條。清單長在這一行下面，由 ys-admin-menu-takeover.js 畫。
 * 站上沒有這幾支、也沒搬過時，不載入搬家的程式。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Menu\YSSettingsInUse;
use YangSheep\AdminMenu\Takeover\YSTakeover;
use YangSheep\AdminMenu\Takeover\YSTakeoverGate;
use YangSheep\AdminMenu\Takeover\YSTakeoverState;
use YangSheep\AdminMenu\Takeover\YSTakeoverSteps;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverBar {

	/** 沒在跑也要看的：搬過的記錄、Admin Menu Editor 留下的設定。 */
	private const OPTIONS = [ 'ys_admin_menu_takeover', 'ws_menu_editor_pro', 'ws_menu_editor' ];

	/**
	 * 目前的帳號不能用（YSTakeoverGate::problem()）時什麼都不印，也不提別的外掛。
	 *
	 * @return bool true＝已經印了一行。
	 */
	public static function render(): bool {
		if ( ! self::anything() ) {
			return false;
		}
		$problem = YSTakeoverGate::problem();
		if ( in_array( $problem, [ 'runner_not_admin', 'no_people' ], true ) && class_exists( 'WPMenuEditor', false ) ) {
			echo '<div class="ys-admin-actions"><span>' . esc_html( YSTakeoverText::say( 'bar_editor', [ 'plugins' => YSTakeoverText::names( [ 'menu-editor' ] ) ] ) . YSTakeoverText::say( $problem ) ) . '</span></div>';
			return true;
		}
		if ( '' !== $problem ) {
			return false;
		}
		$status = YSTakeover::status();
		$line   = self::line( $status, YSTakeoverState::get(), YSTakeoverSteps::facts( 'menu-editor' )['has_settings'] );
		if ( null === $line ) {
			return false;
		}
		self::enqueue();
		$data = [
			'url'   => admin_url( 'admin.php?page=ys-admin-menu' ),
			'nonce' => wp_create_nonce( YSTakeoverGate::NONCE ),
			'state' => $status,
		];
		echo '<div id="ys-ec-takeover" data-takeover="' . esc_attr( (string) wp_json_encode( $data ) ) . '"><div class="ys-admin-actions"><span>' . esc_html( $line['text'] ) . '</span>';
		foreach ( $line['buttons'] as $button ) {
			echo '<button type="button" class="ysca-btn ysca-btn--sm' . ( 'dismiss' === $button['action'] ? ' ysca-btn--ghost' : '' ) . '" data-takeover-action="' . esc_attr( $button['action'] ) . '" data-takeover-value="' . esc_attr( $button['value'] ?? '' ) . '">' . esc_html( $button['text'] ) . '</button>';
		}
		echo '</div>';
		foreach ( $line['more'] as $text ) {
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
		echo '<div class="ys-ec-takeover__panel" hidden></div></div>';
		return true;
	}

	/**
	 * 這時候要說哪一句、放哪幾個按鈕；沒有話要說是 null。
	 *
	 * @param array<string,mixed> $status       YSTakeover::status()。
	 * @param array<string,mixed> $state        YSTakeoverState::get()。
	 * @param bool                $has_settings Admin Menu Editor 的設定還在。
	 * @return array{text:string,more:string[],buttons:array<int,array{action:string,text:string,value?:string}>}|null
	 */
	public static function line( array $status, array $state, bool $has_settings ): ?array {
		$jobs    = array_column( $status['jobs'], null, 'id' );
		$running = array_keys( array_filter( $jobs, static fn( array $job ): bool => $job['active'] ) );
		$said    = $state['dismissed'] ?? [];

		if ( 'unfinished' === $status['result'] ) {
			$undoing = 'undo' === $status['last']['action'];
			$undo    = self::undo( $status, $state['order'] );
			$buttons = [ [ 'action' => 'resume', 'text' => '接著做完', 'value' => $undoing ? implode( ',', $state['order'] ) : '' ] ];
			if ( ! $undoing && '' !== $undo['value'] ) {
				$buttons[] = $undo;
			}
			return self::out( YSTakeoverText::say( $undoing ? 'bar_undoing' : 'bar_unfinished', [ 'step' => $status['text'] ] ), $buttons );
		}
		if ( 'back_failed' === $status['code'] ) {
			$stuck = array_keys( array_filter( $state['jobs'], static fn( array $row ): bool => 'back_failed' === $row['code'] ) );
			return self::out( $status['text'], [ self::undo( $status, array_merge( $state['order'], $stuck ) ) ] );
		}

		$again = array_values( array_filter( $running, static fn( string $id ): bool => 'done' === $jobs[ $id ]['step'] ) );
		if ( [ 'simple-history' ] === $again ) { // 可能只是要看舊紀錄：可以先收起來。
			return in_array( self::offer( $running ), $said, true ) ? null : self::out( YSTakeoverText::say( 'bar_back_history' ) . self::who( array_diff( $running, $again ) ), self::choices( $running ) );
		}
		if ( [] !== $again ) {
			$others = array_values( array_diff( $again, [ 'simple-history' ] ) );
			$code   = in_array( 'menu-editor', $again, true ) ? ( YSSettingsInUse::no_backup() ? 'bar_back_lost' : 'bar_back' ) : 'bar_back_login';
			$text   = YSTakeoverText::say( $code, [ 'plugins' => YSTakeoverText::names( $others ) ] );
			return self::out( $text . ( $others === $again ? '' : YSTakeoverText::say( 'bar_back_history' ) ) . self::who( array_diff( $running, $again ) ), [ self::take( $running ) ], self::notes( $jobs, $running ) );
		}

		$round = 'run' === ( $state['action'] ?? '' ) ? array_intersect_key( $state['jobs'] ?? [], array_flip( $state['order'] ?? [] ) ) : [];
		$done  = array_keys( array_filter( $round, static fn( array $row ): bool => 'done' === $row['step'] ) );
		$seen  = 'done:' . ( $state['run'] ?? '' );
		if ( [] !== $done && ! in_array( $seen, $said, true ) ) {
			$left    = array_keys( array_filter( $round, static fn( array $row ): bool => 'waiting' === $row['step'] ) ); // 中途停下來，還沒搬的。
			$was_on  = [] !== array_filter( $done, static fn( string $id ): bool => [] !== ( $round[ $id ]['files'] ?? [] ) ); // 搬之前就停用的，改回去不會啟用它。
			$buttons = [ [ 'action' => 'undo', 'text' => $was_on ? '改回用 ' . YSTakeoverText::names( $done ) : '改回去', 'value' => implode( ',', $done ) ], [ 'action' => 'dismiss', 'text' => '知道了', 'value' => $seen ] ];
			if ( [] !== $left ) {
				$undo    = self::undo( $status, array_filter( $left, static fn( string $id ): bool => ! empty( $round[ $id ]['held'] ) ) );
				$buttons = array_merge( [] === $running ? [] : [ self::take( $running ) ], '' === $undo['value'] ? [] : [ [ 'text' => '改回去（' . YSTakeoverText::names( explode( ',', $undo['value'] ) ) . '）' ] + $undo ], $buttons );
			}
			return self::out(
				YSTakeoverText::say( [ 'simple-history' ] === $done ? 'bar_done_history' : 'bar_done', [ 'plugins' => YSTakeoverText::names( $done ) ] ),
				$buttons,
				array_merge( self::login( $status['login'] ), self::not_done( $round, $left ) )
			);
		}

		if ( [] !== $running ) {
			if ( ! in_array( 'menu-editor', $running, true ) && in_array( self::offer( $running ), $said, true ) ) {
				return null;
			}
			return self::out( self::who( $running ), self::with_undo( self::choices( $running ), $status, $state, $running ), array_merge( self::not_done( $round ), self::notes( $jobs, $running ) ) );
		}

		if ( $has_settings && 'done' !== ( $jobs['menu-editor']['step'] ?? 'done' ) && ! in_array( 'offer:menu-editor', $said, true ) ) {
			$buttons = [ [ 'action' => 'plan', 'text' => '搬過來', 'value' => 'menu-editor' ], [ 'action' => 'dismiss', 'text' => '先不用', 'value' => 'offer:menu-editor' ] ];
			return self::out( YSTakeoverText::say( 'bar_leftover' ), self::with_undo( $buttons, $status, $state, [ 'menu-editor' ] ), self::notes( $jobs, [ 'menu-editor' ] ) );
		}
		return null;
	}

	/** @param array<int,array<string,string>> $buttons @param string[] $more @return array<string,mixed> */
	private static function out( string $text, array $buttons, array $more = [] ): array {
		return [ 'text' => $text, 'more' => $more, 'buttons' => $buttons ];
	}

	/**
	 * 「改回去」：只改回這幾個裡改得回的，以前換過的不動。一個都沒有時 value 是空的。
	 *
	 * @param array<string,mixed> $status
	 * @param string[]            $ids
	 * @return array{action:string,text:string,value:string}
	 */
	private static function undo( array $status, array $ids ): array {
		return [ 'action' => 'undo', 'text' => '改回去', 'value' => implode( ',', array_intersect( YSTakeover::ORDER, $ids, $status['undo']['jobs'] ) ) ];
	}

	/**
	 * 上次停下來、我們的設定還是搬來的內容時，第一個鈕後面多放「改回去」。
	 *
	 * @param array<int,array<string,string>> $buttons
	 * @param array<string,mixed>             $status
	 * @param array<string,mixed>             $state
	 * @param string[]                        $ids
	 * @return array<int,array<string,string>>
	 */
	private static function with_undo( array $buttons, array $status, array $state, array $ids ): array {
		$undo = self::undo( $status, array_filter( $ids, static fn( string $id ): bool => ! empty( $state['jobs'][ $id ]['held'] ) ) );
		if ( '' !== $undo['value'] ) {
			array_splice( $buttons, 1, 0, [ $undo ] );
		}
		return $buttons;
	}

	/** 現在由誰負責；Simple History 自己一句，接在別的後面。 @param string[] $running */
	private static function who( array $running ): string {
		$others = array_values( array_diff( $running, [ 'simple-history' ] ) );
		$also   = in_array( 'simple-history', $running, true ) ? YSTakeoverText::say( 'bar_history' ) : '';
		if ( [] === $others ) {
			return $also;
		}
		if ( [ 'hide-login' ] === $others || [ 'loginpress' ] === $others ) {
			return YSTakeoverText::say( [ 'hide-login' ] === $others ? 'bar_login_url' : 'bar_login_page' ) . $also;
		}
		$code = [ 'menu-editor' ] === $others ? 'bar_editor' : ( in_array( 'menu-editor', $others, true ) ? 'bar_many' : 'bar_login_both' );
		return YSTakeoverText::say( $code, [ 'plugins' => YSTakeoverText::names( $others ) ] ) . $also;
	}

	/** @param string[] $running @return array{action:string,text:string,value:string} */
	private static function take( array $running ): array {
		$only = [ 'loginpress' => '換成 YS 登入頁並停用它', 'simple-history' => '改用操作歷史並停用它' ];
		return [ 'action' => 'plan', 'text' => 1 === count( $running ) ? $only[ $running[0] ] ?? '搬過來並停用它' : '搬過來並停用它們', 'value' => '' ];
	}

	/** 不影響側欄的可以「先不用」，不然看不到建議排序那一行。 @param string[] $running @return array<int,array<string,string>> */
	private static function choices( array $running ): array {
		$out = [ self::take( $running ) ];
		if ( ! in_array( 'menu-editor', $running, true ) ) {
			$out[] = [ 'action' => 'dismiss', 'text' => '先不用', 'value' => self::offer( $running ) ];
		}
		return $out;
	}

	/** 「先不用」記下的代碼：哪幾支在跑。多了一支會再問一次。 @param string[] $running */
	private static function offer( array $running ): string {
		return 'offer:' . implode( ',', $running );
	}

	/** 換過登入網址或登入頁：寫出網址；沒辦法自動確認的，請人看一次。 @param array{url:string,check:string}|null $login @return string[] */
	private static function login( ?array $login ): array {
		return null === $login ? [] : [ YSTakeoverText::say( 'unknown' === $login['check'] ? 'bar_look_login' : 'moved_login', [ 'url' => $login['url'] ] ) ];
	}

	/** 上一輪沒有搬、或出錯退回的，說原因；$left：還沒搬的也要說。 @param array<string,array<string,mixed>> $round @param string[] $left @return string[] */
	private static function not_done( array $round, array $left = [] ): array {
		$out = [];
		foreach ( $round as $id => $row ) {
			if ( in_array( $row['step'], [ 'blocked', 'failed' ], true ) ) {
				$out[] = YSTakeoverText::LABELS[ $id ] . '：' . YSTakeoverSteps::describe( $id, $row );
			} elseif ( in_array( $id, $left, true ) ) {
				$out[] = YSTakeoverText::LABELS[ $id ] . '：' . $row['why'] . YSTakeoverText::say( empty( $row['held'] ) ? 'not_yet' : 'still_ours' );
			}
		}
		return $out;
	}

	/** 又啟用了的，兩邊登入網址不同時要說；改回去之後，附加外掛沒有跟著啟用的要說；我們的設定還是搬來的也要說。 @param array<string,array<string,mixed>> $jobs @param string[] $ids @return string[] */
	private static function notes( array $jobs, array $ids ): array {
		$out = [];
		foreach ( $ids as $id ) {
			foreach ( $jobs[ $id ]['notes'] as $note ) {
				if ( in_array( $note['code'], [ 'login_two_slugs', 'addons_off' ], true ) ) {
					$out[] = YSTakeoverText::full( $note );
				} elseif ( 'still_ours' === $note['code'] ) {
					$out[] = YSTakeoverText::LABELS[ $id ] . '：' . $note['text'];
				}
			}
		}
		return $out;
	}

	/** 有沒有任何一支在跑、搬過、或留著設定。不載入搬家的程式。 */
	private static function anything(): bool {
		if ( class_exists( 'WPMenuEditor', false ) || defined( 'WPS_HIDE_LOGIN_VERSION' ) || class_exists( 'LoginPress', false ) || defined( 'LOGINPRESS_VERSION' ) || defined( 'SIMPLE_HISTORY_VERSION' ) ) {
			return true;
		}
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( self::OPTIONS ); // 一次查完。
		}
		foreach ( self::OPTIONS as $name ) {
			if ( false !== get_option( $name ) ) {
				return true;
			}
		}
		return false;
	}

	private static function enqueue(): void {
		YSAdminUi::enqueue_toast();
		wp_enqueue_script( 'ys-admin-menu-takeover', YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-takeover.js', [ 'ys-admin-menu-toast' ], YS_ADMIN_MENU_VERSION, true );
	}
}
