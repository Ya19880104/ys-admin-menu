<?php
/**
 * v1.15.0：換掉 Simple History：打開我們的操作歷史，確認真的寫得進一筆，才停用它。
 *
 * 它的紀錄、資料表與設定都留著，不搬；要看舊紀錄就重新啟用它。我們只動操作歷史的開關，保留天數與其他設定照舊。
 * 它停用時不會清自己的排程，由這裡清；重新啟用時它會自己補回來。
 *
 * @package YangSheep\AdminMenu\Takeover\SimpleHistory
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\SimpleHistory;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistorySchema;
use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\History\YSHistoryStore;
use YangSheep\AdminMenu\History\YSHistoryText;
use YangSheep\AdminMenu\Takeover\YSTakeoverBackup;
use YangSheep\AdminMenu\Takeover\YSTakeoverJob;
use YangSheep\AdminMenu\Takeover\YSTakeoverPlugins;
use YangSheep\AdminMenu\Takeover\YSTakeoverState;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSSimpleHistoryJob implements YSTakeoverJob {

	/** 停用之後還會留在排程裡、每天或每週空轉的。一定先停用再清，它在跑時會自己補回去。 */
	public const LEFTOVER_CRONS = [ 'simple_history/maybe_purge_db', 'simple_history/core_files_integrity_check', 'simple_history/email_report' ];

	/** 它的設定裡，清單會看的那幾個。RSS 與記錄檔的密鑰不在這裡，不讀也不備份。 */
	private const THEIRS = [ 'simple_history_retention_days', 'simple_history_email_report_enabled', 'simple_history_enable_rss_feed', 'simple_history_channel_file', 'simple_history_show_on_dashboard', 'simple_history_show_in_admin_bar', 'simple_history_experimental_features_enabled' ];

	/** 它有專屬紀錄、我們沒有的外掛：資料夾 => 名稱。 */
	private const THEIR_LOGS = [ 'jetpack' => 'Jetpack', 'redirection' => 'Redirection', 'user-switching' => 'User Switching', 'wp-crontrol' => 'WP Crontrol' ];

	public function id(): string {
		return 'simple-history';
	}

	/** PHP 或 WordPress 太舊時它啟用了也不會跑，所以看它的常數。 */
	public function status(): array {
		$active = defined( 'SIMPLE_HISTORY_VERSION' );
		$needed = $active ? YSTakeoverPlugins::dependents( $this->id() ) : [];
		$blocks = [] === $needed ? [] : [ YSTakeoverText::line( 'history_needed', [], $needed ) ];
		if ( $active && ! self::keeps_any( self::ours() ) ) {
			$blocks[] = YSTakeoverText::line( 'history_all_off' );
		}
		return [
			'present'      => $active,
			'active'       => $active,
			'edition'      => 'free',
			'version'      => $active ? (string) SIMPLE_HISTORY_VERSION : '',
			'has_settings' => false, // 舊紀錄不搬，停用之後沒有東西可以接手。
			'blocks'       => $blocks,
			'notes'        => [],
		];
	}

	public function plan( array $context ): array {
		$ours   = self::ours();
		$days   = self::their_days();
		$moves  = [ YSTakeoverText::line( 'moved_history', [ 'n' => $ours['days'] ] ) ];
		$look   = [ YSTakeoverText::line( 'history_kept' ), YSTakeoverText::line( 'history_who' ) ];
		$lost   = array_map( static fn( string $what ): array => YSTakeoverText::line( 'history_feature', [ 'feature' => $what ] ), $this->features() );
		$logs   = array_intersect_key( self::THEIR_LOGS, array_flip( array_map( 'dirname', (array) get_option( 'active_plugins', [] ) ) ) );
		$addons = array_filter( YSTakeoverPlugins::find( $this->id() )['files'], static fn( array $file ): bool => $file['addon'] && $file['active'] );
		if ( 0 === $days ) {
			$moves[0] = YSTakeoverText::line( 'moved_history_all', [ 'n' => $ours['days'] ] );
		} else {
			$look[0] = YSTakeoverText::line( 'history_kept_days', [ 'n' => $days ] );
		}
		if ( $days > $ours['days'] ) {
			$moves[0] = YSTakeoverText::line( 'moved_history_less', [ 'old' => $days, 'n' => $ours['days'] ] );
		}
		if ( ! $ours['enabled'] ) {
			$moves[] = YSTakeoverText::line( 'history_opens' );
		}
		if ( [] !== $ours['off'] ) {
			$look[] = YSTakeoverText::line( 'history_partly', [], array_map( [ YSHistoryText::class, 'source_label' ], $ours['off'] ) );
		}
		if ( ! $ours['member_logins'] && ! in_array( 'security', $ours['off'], true ) ) {
			$look[] = YSTakeoverText::line( 'history_members' );
		}
		if ( [] !== $addons ) {
			$look[] = YSTakeoverText::line( 'history_addons', [], array_column( $addons, 'name' ) );
		}
		if ( [] !== $logs ) {
			$lost[] = YSTakeoverText::line( 'history_plugins', [], $logs );
		}
		return [
			'can'      => true,
			'hash'     => hash( 'sha256', (string) wp_json_encode( YSTakeoverBackup::hashes( array_merge( self::THEIRS, [ YSHistorySettings::OPTION ] ) ) ) ),
			'moves'    => $moves,
			'look'     => $look,
			'narrower' => [],
			'wider'    => [],
			'lost'     => $lost,
			'blocks'   => [], // 不能停的原因在 status()。
		];
	}

	public function snapshot(): array {
		return [
			'ours'   => [ YSHistorySettings::OPTION ],
			'theirs' => self::THEIRS,
			'extra'  => [],
		];
	}

	public function apply( array $context ): array {
		$on = self::is_on();
		if ( ! self::keeps_any( YSHistorySettings::get() ) ) { // 下面試寫的那一筆不看種類有沒有開，要先擋。
			return self::failed( 'history_all_off' );
		}
		if ( ! $on ) {
			YSHistory::configure( [ 'enabled' => true ] + self::saved() );
		}
		if ( ! self::is_on() ) {
			return self::failed( 'history_open' );
		}
		if ( ( true !== YSHistorySchema::exists() || ! YSHistorySchema::is_ready() ) && ! YSHistorySchema::ensure( true ) ) {
			return self::failed( 'history_table' );
		}
		if ( ! self::keeps( '操作紀錄改由這裡記，接著停用 Simple History', $context['by'] ) ) {
			return self::failed( 'history_write' );
		}
		return [
			'ok'    => true,
			'code'  => '',
			'after' => YSTakeoverBackup::hashes( [ YSHistorySettings::OPTION ] ),
			'seen'  => [],
		];
	}

	public function after_off( array $context ): void {
		foreach ( self::LEFTOVER_CRONS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/** 它已經不在了：我們的開著、有種類會記、再記一筆也讀得回來才算。 */
	public function verify( array $context ): array {
		$ok = self::is_on() && self::keeps_any( YSHistorySettings::get() ) && self::keeps( '已改用操作歷史，Simple History 已停用', $context['by'] );
		return [ 'result' => $ok ? 'ok' : 'failed', 'code' => $ok ? '' : 'history_lost', 'ask' => null ];
	}

	/** 只放回開關；店家後來改過的保留天數等留著，紀錄不刪。它啟用不回來時不關我們的：總要有一邊在記。 */
	public function undo( array $backup, array $context ): array {
		$turn = empty( $context['without_plugin'] ) ? $this->undo_switch( $backup ) : '';
		if ( '' === $turn ) {
			return [ 'ok' => true, 'code' => '' ];
		}
		$want = [ 'enabled' => 'on' === $turn ] + self::saved();
		self::reread();
		YSHistory::configure( $want );
		if ( '' !== $this->undo_switch( $backup ) ) { // 有程式改寫讀出來的值時，WordPress 會以為沒變而不寫。
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", serialize( $want ), YSHistorySettings::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions -- 跟 WordPress 存的寫法相同。
			self::reread();
		}
		$ok = '' === $this->undo_switch( $backup );
		return [ 'ok' => $ok, 'code' => $ok ? '' : 'write_failed' ];
	}

	/**
	 * 改回去時，操作歷史的開關會怎樣：on（會打開）、off（會關掉）、空字串（不變）。
	 *
	 * @param array<string,mixed> $backup
	 */
	public function undo_switch( array $backup ): string {
		$was = YSHistorySettings::sanitize( YSTakeoverBackup::ours_values( $backup )[ YSHistorySettings::OPTION ] ?? [] )['enabled'];
		$now = self::saved()['enabled'];
		return $was === $now ? '' : ( $was ? 'on' : 'off' );
	}

	/** 它另外開著、我們沒有的功能。 @return string[] */
	private function features(): array {
		$file = get_option( 'simple_history_channel_file', [] );
		return array_keys(
			array_filter(
				[
					'每週寄出操作報告'               => (bool) get_option( 'simple_history_email_report_enabled', false ),
					'提供操作紀錄的 RSS'             => '1' === (string) get_option( 'simple_history_enable_rss_feed', '' ),
					'把操作紀錄另外寫進檔案'         => is_array( $file ) && ! empty( $file['enabled'] ),
					'在控制台顯示最近的操作'         => (bool) get_option( 'simple_history_show_on_dashboard', 1 ), // 沒存過是開著。
					'在上方工具列顯示最近的操作'     => (bool) get_option( 'simple_history_show_in_admin_bar', 1 ),
					'每天檢查 WordPress 的核心檔案有沒有被改過' => true, // 一直開著，沒有開關。
					'寄信失敗的紀錄'                 => (bool) apply_filters( 'simple_history/experimental_features_enabled', get_option( 'simple_history_experimental_features_enabled', 0 ) ), // 它開了實驗功能才記。
				]
			)
		);
	}

	/** 它的紀錄留幾天，0＝不清。算法跟它自己的一樣；沒存過是 60 天。 */
	private static function their_days(): int {
		$days = (int) apply_filters( 'simple_history_db_purge_days_interval', (int) get_option( 'simple_history_retention_days', 60 ) );
		return max( 0, (int) apply_filters( 'simple_history/db_purge_days_interval', $days ) );
	}

	/** 「要記哪些」裡，這個網站用得到的種類至少有一種開著。 @param array<string,mixed> $ours */
	private static function keeps_any( array $ours ): bool {
		foreach ( YSHistory::sources() as $source ) {
			if ( $source::available() && ! in_array( $source::id(), $ours['off'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/** 看狀態、算清單時用的設定。被改成不自動載入時 YSHistorySettings::get() 先給預設值，要它重看會寫資料庫，所以直接讀選項。 @return array<string,mixed> */
	private static function ours(): array {
		return YSHistorySettings::sanitize( get_option( YSHistorySettings::OPTION, [] ) );
	}

	/** 操作歷史現在開著嗎，照網站實際讀到的。 */
	private static function is_on(): bool {
		self::reread();
		return YSHistorySettings::enabled();
	}

	/** 這個請求前面讀過的不算，下次重新看資料庫。 */
	private static function reread(): void {
		YSTakeoverState::forget( YSHistorySettings::OPTION );
		YSTakeoverState::forget( YSHistorySettings::OPTION_DB_VERSION );
		YSHistorySettings::reset();
		YSHistorySettings::recheck();
	}

	/** 資料庫裡存著的設定；沒存過是預設值。 @return array<string,mixed> */
	private static function saved(): array {
		$raw = YSTakeoverBackup::stored( [ YSHistorySettings::OPTION ] )[ YSHistorySettings::OPTION ]['raw'];
		return YSHistorySettings::sanitize( is_serialized( $raw ) ? @unserialize( $raw, [ 'allowed_classes' => false ] ) : [] ); // phpcs:ignore WordPress.PHP -- 讀不懂的當成沒存過。
	}

	/** 記一筆，再從資料庫讀回來：那一句的編號或次數有變，才是真的寫進去了。同一個人中斷後重做會併成同一筆；換了人另外記。 */
	private static function keeps( string $text, int $by ): bool {
		$before = self::last( $text );
		YSHistory::record( [ 'source' => 'security', 'event' => 'takeover', 'level' => 'notice', 'people' => 'none', 'text' => $text, 'merge' => $text . '|' . $by, 'merge_window' => YSHistory::MERGE_MAX, 'force' => true ] );
		YSHistory::flush();
		$after = self::last( $text );
		return null !== $after && $after !== $before;
	}

	/** 最近寫著這一句的那一列：編號與次數。 @return array{0:int,1:int}|null */
	private static function last( string $text ): ?array {
		foreach ( YSHistoryStore::query( [ 'source' => 'security', 'events' => [ 'takeover' ], 'from' => time() - YSHistory::MERGE_MAX ], 50 ) as $row ) {
			if ( $text === ( $row['data']['text'] ?? '' ) ) {
				return [ (int) $row['id'], (int) $row['hits'] ];
			}
		}
		return null;
	}

	/** @return array{ok:bool,code:string,after:array<string,string>,seen:array<string,mixed>} */
	private static function failed( string $code ): array {
		return [ 'ok' => false, 'code' => $code, 'after' => [], 'seen' => [] ];
	}
}
