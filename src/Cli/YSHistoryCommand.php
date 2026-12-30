<?php
/**
 * WP-CLI：操作歷史（v1.13.0）。
 *
 *   wp ys-admin-menu history status [--format=table|json]
 *   wp ys-admin-menu history list [--search=<字>] [--since=<時間>] [--source=<來源>] [--actor=<帳號或編號>] [--object=<類型:編號>] [--level=<等級>] [--limit=<筆數>] [--format=table|json|csv]
 *   wp ys-admin-menu history export <檔案> [--since=<時間>] [--source=<來源>] [--actor=…] [--object=…] [--level=…] [--force]
 *   wp ys-admin-menu history cleanup
 *   wp ys-admin-menu history clear [--yes]
 *   wp ys-admin-menu history enable | disable
 *
 * 用 --actor 不用 --user：--user 是 WP-CLI 自己的全域參數（用誰的身分執行）。
 * 輸出裡從資料庫來的字串都先清掉控制字元。--format=json 用英文鍵、時間是 UNIX 秒，STDOUT 只有 JSON。
 *
 * @package YangSheep\AdminMenu\Cli
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Cli;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryExport;
use YangSheep\AdminMenu\History\YSHistoryRetention;
use YangSheep\AdminMenu\History\YSHistorySchema;
use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\History\YSHistoryStore;
use YangSheep\AdminMenu\History\YSHistoryText;

defined( 'ABSPATH' ) || exit;

/**
 * 操作歷史：狀態、查詢、匯出、清理、開關。
 */
final class YSHistoryCommand {

	public const JSON_FIELDS = [ 'id', 'created_at', 'last_at', 'hits', 'level', 'source', 'event', 'text', 'object_type', 'object_id', 'object_label', 'actor_type', 'actor_id', 'actor', 'role', 'origin', 'origin_label', 'ip', 'data' ];

	/**
	 * 開關、資料表、保留天數、筆數、最舊一筆、沒寫成功的筆數、下次清理時間。
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : 輸出格式。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history status
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function status( $args, $assoc_args ): void {
		if ( YSAccess::heal_autoload( YSHistorySettings::OPTION ) ) {
			YSHistorySettings::reset();
		}
		$settings = YSHistorySettings::get();
		$totals   = YSHistoryStore::totals();
		$health   = YSHistoryStore::health();
		$next     = (int) wp_next_scheduled( YSHistoryRetention::CRON_HOOK );
		$sources  = [];
		foreach ( YSHistory::sources() as $source ) {
			$sources[ $source::id() ] = ! $source::available() ? 'unavailable' : ( YSHistorySettings::source_enabled( $source::id() ) ? 'on' : 'off' );
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line(
				(string) wp_json_encode(
					[ 'enabled' => $settings['enabled'], 'table_ready' => YSHistorySchema::is_ready(), 'days' => $settings['days'], 'max_rows' => $settings['max_rows'], 'member_logins' => $settings['member_logins'], 'sources' => $sources, 'rows' => $totals['rows'], 'oldest' => $totals['oldest'], 'lost' => $health['lost'], 'last_lost_at' => $health['last_lost_at'], 'next_cleanup' => $next ]
				)
			);
			return;
		}
		$state = [ 'on' => '開啟', 'off' => '關閉', 'unavailable' => '沒有安裝' ];
		$rows  = [
			[ '項目' => '操作歷史', '值' => $settings['enabled'] ? '開啟' : '關閉' ],
			[ '項目' => '資料表', '值' => YSHistorySchema::is_ready() ? '正常' : '還沒建好（用 enable 重新建立）' ],
			[ '項目' => '保留天數', '值' => (string) $settings['days'] ],
			[ '項目' => '最多幾筆', '值' => (string) $settings['max_rows'] ],
			[ '項目' => '會員登入', '值' => $settings['member_logins'] ? '開啟' : '關閉' ],
		];
		foreach ( $sources as $id => $code ) {
			$rows[] = [ '項目' => YSHistoryText::source_label( $id ), '值' => $state[ $code ] ];
		}
		$rows[] = [ '項目' => '目前筆數', '值' => (string) $totals['rows'] ];
		$rows[] = [ '項目' => '最舊一筆', '值' => $totals['oldest'] > 0 ? YSHistoryText::time( $totals['oldest'] ) : '—' ];
		$rows[] = [ '項目' => '沒寫成功', '值' => $health['lost'] > 0 ? $health['lost'] . ' 筆，最近一次 ' . YSHistoryText::time( $health['last_lost_at'] ) : '0' ];
		$rows[] = [ '項目' => '下次清理', '值' => $next > 0 ? YSHistoryText::time( $next ) : '還沒排（有管理員打開後台時會排）' ];
		\WP_CLI\Utils\format_items( 'table', $rows, [ '項目', '值' ] );
	}

	/**
	 * 列出紀錄，最近的在前。
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : 找對象、操作者、動作、內容或 IP，跟後台頁的搜尋一樣。
	 *
	 * [--since=<since>]
	 * : 多久以內，例如 30m、24h、7d。
	 *
	 * [--source=<source>]
	 * : 來源代碼，例如 wordpress、woocommerce、ys-cart、security。
	 *
	 * [--actor=<actor>]
	 * : 操作者的帳號或編號。
	 *
	 * [--object=<object>]
	 * : 某個對象的歷史，寫成 類型:編號，例如 post:12。
	 *
	 * [--level=<level>]
	 * : info、notice 或 warning。
	 *
	 * [--limit=<limit>]
	 * : 最多幾筆（1～500）。
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : 輸出格式。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history list --since=24h --level=warning
	 *     wp ys-admin-menu history list --object=post:12
	 *
	 * @subcommand list
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function list_( $args, $assoc_args ): void {
		self::require_ready();
		$format = in_array( $assoc_args['format'] ?? '', [ 'json', 'csv' ], true ) ? (string) $assoc_args['format'] : 'table';
		$rows   = YSHistoryStore::query( self::filters( $assoc_args ), max( 1, min( 500, (int) ( $assoc_args['limit'] ?? 50 ) ) ) );
		$out    = [];
		YSHistoryText::prime( $rows );
		foreach ( $rows as $row ) {
			$what  = YSHistoryText::describe( $row );
			$times = YSHistoryText::times( $row, $what['text'] );
			if ( 'json' === $format ) {
				$out[] = [
					'id'           => $row['id'],
					'created_at'   => $row['created_at'],
					'last_at'      => $row['last_at'],
					'hits'         => $row['hits'],
					'level'        => $row['level'],
					'source'       => $row['source'],
					'event'        => $row['event'],
					'text'         => self::clean( $what['text'] ),
					'object_type'  => $row['object_type'],
					'object_id'    => self::clean( $row['object_id'] ),
					'object_label' => self::clean( $row['object_label'] ),
					'actor_type'   => $row['actor_type'],
					'actor_id'     => $row['actor_id'],
					'actor'        => self::clean( YSHistoryText::actor( $row ) ),
					'role'         => $row['actor_role'],
					'origin'       => $row['origin'],
					'origin_label' => self::clean( $row['origin_label'] ),
					'ip'           => $row['ip'],
					'data'         => $row['data'],
				];
				continue;
			}
			$out[] = [
				'時間'   => YSHistoryText::time( $row['last_at'] ),
				'操作者' => self::clean( YSHistoryText::actor( $row ) ),
				'來源'   => self::clean( YSHistoryText::source_label( $row['source'] ) ),
				'做了什麼' => self::clean( $what['text'] . ( '' !== $times ? '（' . $times . '）' : '' ) ),
				'對象'   => self::clean( $row['object_label'] ),
				'從哪裡' => self::clean( YSHistoryText::origin_detail( $row ) ),
			];
		}
		if ( [] === $out && 'table' === $format ) {
			\WP_CLI::line( '沒有符合的紀錄。' );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $out, 'json' === $format ? self::JSON_FIELDS : [ '時間', '操作者', '來源', '做了什麼', '對象', '從哪裡' ] );
	}

	/**
	 * 匯出成 CSV 檔。
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : 要寫到哪個檔案。請放在網站以外的資料夾，裡面有 IP 與帳號。
	 *
	 * [--since=<since>]
	 * : 多久以內，例如 24h、7d。
	 *
	 * [--search=<text>]
	 * : 同 list。
	 *
	 * [--source=<source>]
	 * : 同 list。
	 *
	 * [--actor=<actor>]
	 * : 同 list。
	 *
	 * [--object=<object>]
	 * : 同 list。
	 *
	 * [--level=<level>]
	 * : 同 list。
	 *
	 * [--force]
	 * : 檔案已經在時蓋過去。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history export /tmp/history.csv --since=7d
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function export( $args, $assoc_args ): void {
		self::require_ready();
		$file    = (string) ( $args[0] ?? '' );
		$filters = self::filters( $assoc_args );
		if ( '' === $file || is_dir( $file ) ) {
			\WP_CLI::error( '請給要寫到哪個檔案。' );
		}
		if ( file_exists( $file ) && ! isset( $assoc_args['force'] ) ) {
			\WP_CLI::error( '檔案已經在了：' . $file . '。換一個名稱，或加 --force 蓋過去。' );
		}
		$part   = $file . '.part';
		$stream = @fopen( $part, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- 開不了時下面會說明
		if ( false === $stream ) {
			\WP_CLI::error( '寫不進去：' . $file . '。請確認資料夾在，而且有寫入權限。' );
		}
		$rows = YSHistoryExport::write( $stream, $filters );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $rows < 0 || ! rename( $part, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			@unlink( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			\WP_CLI::error( '匯出到一半失敗，沒有留下檔案。請再試一次。' );
		}
		YSHistory::record( [ 'source' => 'security', 'event' => 'history_exported', 'level' => 'notice', 'people' => 'none', 'text' => '匯出操作歷史', 'args' => [ 'rows' => $rows ], 'merge' => false, 'force' => true ] );
		YSHistory::flush();
		\WP_CLI::success( sprintf( '匯出 %d 筆：%s', $rows, $file ) );
	}

	/**
	 * 立刻清掉過期的（平常每天自動清一次）。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history cleanup
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function cleanup( $args, $assoc_args ): void {
		self::require_ready();
		$deleted = 0;
		do {
			$one      = YSHistoryRetention::run();
			$deleted += $one['deleted'];
		} while ( ! $one['done'] && $one['deleted'] > 0 );
		if ( ! $one['done'] ) {
			\WP_CLI::error( sprintf( '刪了 %d 筆之後資料庫沒有回應，過幾分鐘再試。', $deleted ) );
		}
		$later = empty( $one['later'] ) ? '' : '還不確定主機的時間對不對，所以過期的先留著，會在幾天內自動清掉。';
		\WP_CLI::success( sprintf( '清理完成，刪掉 %d 筆。', $deleted ) . $later );
	}

	/**
	 * 清空全部紀錄，不能復原。
	 *
	 * 操作歷史開著時，清完會留一筆「清空操作歷史」；要一筆都不剩，先執行 disable 再清空。
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : 不問，直接清空。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history clear
	 *     wp ys-admin-menu history disable && wp ys-admin-menu history clear --yes
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function clear( $args, $assoc_args ): void {
		$table = YSHistorySchema::exists();
		if ( false === $table ) {
			YSHistoryStore::forget_lost();
			\WP_CLI::success( '沒有紀錄。' );
			return;
		}
		if ( null === $table || ! ( YSHistorySchema::is_ready() || YSHistorySchema::ensure( true ) ) ) {
			\WP_CLI::error( '資料庫沒有回應，還沒清空。請過幾分鐘再執行一次。' );
		}
		$rows = YSHistoryStore::totals()['rows'];
		if ( $rows > 0 ) {
			\WP_CLI::confirm( sprintf( '會刪掉全部 %d 筆操作歷史，不能復原。確定要清空嗎？', $rows ), $assoc_args );
		}
		$gone = YSHistory::clear();
		if ( $gone < 0 ) {
			\WP_CLI::error( '資料庫沒有回應或正在忙，還沒清完。請過幾分鐘再執行一次。' );
		}
		\WP_CLI::success( $gone > 0 ? sprintf( '清空完成，刪掉 %d 筆。', $gone ) : '沒有紀錄。' );
	}

	/**
	 * 開啟操作歷史（沒有資料表時一併建立）。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history enable
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function enable( $args, $assoc_args ): void {
		$done = YSHistory::configure( array_merge( YSHistorySettings::get(), [ 'enabled' => true ] ) );
		if ( ! $done['saved'] ) {
			\WP_CLI::error( '設定存不進資料庫。' );
		}
		if ( ! $done['ready'] ) {
			\WP_CLI::error( '已經開啟，但資料表建不起來，目前不會記錄。請確認資料庫帳號有建立資料表的權限，再執行一次。' );
		}
		\WP_CLI::success( '操作歷史已經開啟。' );
	}

	/**
	 * 關閉操作歷史（留著的紀錄照保留天數清掉）。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu history disable
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function disable( $args, $assoc_args ): void {
		$done = YSHistory::configure( array_merge( YSHistorySettings::get(), [ 'enabled' => false ] ) );
		if ( ! $done['saved'] ) {
			\WP_CLI::error( '設定存不進資料庫。' );
		}
		\WP_CLI::success( '操作歷史已經關閉。' );
	}

	private static function require_ready(): void {
		if ( ! YSHistorySchema::is_ready() ) {
			\WP_CLI::error( '資料表還沒建好。用 wp ys-admin-menu history enable 建立。' );
		}
	}

	/** @param array<string,string> $assoc_args @return array<string,mixed> */
	private static function filters( array $assoc_args ): array {
		$out = array_filter(
			[
				'search' => (string) ( $assoc_args['search'] ?? '' ),
				'source' => (string) ( $assoc_args['source'] ?? '' ),
				'level'  => (string) ( $assoc_args['level'] ?? '' ),
			]
		);
		foreach ( YSHistoryStore::terms( $out['search'] ?? '' ) as $term ) { // 跟後台頁的搜尋一樣：打「登入失敗」也找得到
			$out['search_events'][ $term ] = YSHistoryText::events_like( $term );
		}
		if ( isset( $assoc_args['since'] ) ) {
			if ( 1 !== preg_match( '/^(\d{1,5})([mhd])$/D', (string) $assoc_args['since'], $m ) ) {
				\WP_CLI::error( '--since 要寫成數字加 m、h 或 d，例如 24h。' );
			}
			$out['from'] = time() - (int) $m[1] * [ 'm' => 60, 'h' => 3600, 'd' => 86400 ][ $m[2] ];
		}
		if ( isset( $assoc_args['actor'] ) ) {
			$user = is_numeric( $assoc_args['actor'] ) ? (int) $assoc_args['actor'] : (int) ( get_user_by( 'login', (string) $assoc_args['actor'] )->ID ?? 0 );
			if ( $user < 1 ) {
				\WP_CLI::error( '找不到這個帳號：' . self::clean( (string) $assoc_args['actor'] ) . '。帳號已經刪除的話請改用編號。' );
			}
			$out['actor_id'] = $user;
		}
		if ( isset( $assoc_args['object'] ) ) {
			$parts = explode( ':', (string) $assoc_args['object'], 2 );
			if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
				\WP_CLI::error( '--object 要寫成 類型:編號，例如 post:12。' );
			}
			$out['object_type'] = $parts[0];
			$out['object_id']   = $parts[1];
		}
		return $out;
	}

	/** 拿掉控制字元：資料庫裡的字串不可以變成終端機的控制序列。 */
	private static function clean( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]|\x{009B}/u', ' ', $text );
	}
}
