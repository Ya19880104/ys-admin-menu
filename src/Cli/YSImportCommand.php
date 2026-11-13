<?php
/**
 * WP-CLI：其他外掛的權限規則合併匯入（v1.12.0）。只作用在目前這個站；多站網路用 --url 選站。
 *
 *   wp ys-admin-menu import merge <檔> [--dry-run] [--expect-sha256=<sha256>] [--source=<來源>] [--remove-fields=visibility] [--format=table|json]
 *   wp ys-admin-menu import sha256
 *   wp ys-admin-menu import backups [--format=table|json]
 *   wp ys-admin-menu import restore <n> --yes
 *
 * 合併只會變嚴（YangSheep\AdminMenu\Api\YSAdminMenuApi::merge_import() 同一套）；還原會放寬，要加 --yes。
 *
 * @package YangSheep\AdminMenu\Cli
 * @since   1.12.0
 */

namespace YangSheep\AdminMenu\Cli;

use YangSheep\AdminMenu\Menu\YSMenuConfigMerger;

defined( 'ABSPATH' ) || exit;

/**
 * 其他外掛的權限規則合併匯入、備份與還原。
 */
final class YSImportCommand {

	/** merge 讀的 JSON 檔最大幾個位元組（5 MB）。 */
	public const MAX_FILE_BYTES = 5242880;

	/**
	 * 把 JSON 檔裡的規則併進本外掛的設定（只會變嚴）。檔案格式跟 YSAdminMenuApi::merge_import() 的 $incoming 相同：
	 * { "wp_native": { "items": [ … ] }, "ys_cart": { "items": [ … ] } }。
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : JSON 檔的路徑（本機檔案，最大 5 MB；php://、phar:// 這類 scheme:// 寫法不收）。
	 *
	 * [--dry-run]
	 * : 只算結果，不寫入、不備份、不記事件。
	 *
	 * [--expect-sha256=<sha256>]
	 * : 設定原值的 sha256（`import sha256` 讀到的）；不符就不寫（conflict）。
	 *
	 * [--source=<source>]
	 * : 來源名稱（只收英數、- 與 _，最長 40 字），記在併入的規則與事件裡。
	 *
	 * [--remove-fields=<fields>]
	 * : 合併成功的列要拿掉的欄位，只收 visibility。
	 *
	 * [--format=<format>]
	 * : table 或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu import merge rules.json --dry-run --format=json
	 *
	 * @subcommand merge
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function merge( $args, $assoc_args ): void {
		$file = (string) ( $args[0] ?? '' );
		// 只收本機檔案：scheme:// 開頭（php://、phar://、http:// 等 stream wrapper）與 data: 不收，在 is_readable() 之前就擋。
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.\-]+://#i', $file ) || 1 === preg_match( '#^data:#i', $file ) ) {
			\WP_CLI::error( '只收本機檔案的路徑：' . self::clean( $file ) );
		}
		if ( '' === $file || ! is_readable( $file ) || ! is_file( $file ) ) {
			\WP_CLI::error( '讀不到檔案：' . self::clean( $file ) );
		}
		$size = filesize( $file );
		if ( false === $size || $size > self::MAX_FILE_BYTES ) {
			\WP_CLI::error( '檔案太大（最多 ' . self::MAX_FILE_BYTES . ' 位元組）：' . self::clean( $file ) );
		}
		$json = file_get_contents( $file, false, null, 0, self::MAX_FILE_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本機檔案。
		if ( false === $json || strlen( $json ) > self::MAX_FILE_BYTES ) {
			\WP_CLI::error( '檔案太大或讀不出來：' . self::clean( $file ) );
		}
		$incoming = json_decode( $json, true );
		if ( ! is_array( $incoming ) ) {
			\WP_CLI::error( '檔案不是 JSON 物件' );
		}
		$opts = [
			'dry_run'       => ! empty( $assoc_args['dry-run'] ),
			'source'        => (string) ( $assoc_args['source'] ?? 'wp-cli' ),
			'expect_sha256' => (string) ( $assoc_args['expect-sha256'] ?? '' ),
			'remove_fields' => array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['remove-fields'] ?? '' ) ) ) ) ),
		];
		$result = YSMenuConfigMerger::merge( $incoming, $opts );
		self::output( $result, (string) ( $assoc_args['format'] ?? 'table' ) );
	}

	/**
	 * 顯示設定原值的 sha256（給 merge 的 --expect-sha256；沒有設定時是空字串）。
	 *
	 * @subcommand sha256
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function sha256( $args, $assoc_args ): void {
		\WP_CLI::line( YSMenuConfigMerger::sha256() );
	}

	/**
	 * 列出合併匯入、還原寫入前的設定備份（最近 3 份）。
	 *
	 * [--format=<format>]
	 * : table 或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @subcommand backups
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function backups( $args, $assoc_args ): void {
		$rows = [];
		foreach ( YSMenuConfigMerger::backups() as $item ) {
			$rows[] = [ 'n' => $item['n'], 'at' => gmdate( 'Y-m-d H:i:s', $item['at'] ) . ' UTC', 'source' => $item['source'], 'sha256' => $item['sha256'] ];
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		if ( [] === $rows ) {
			\WP_CLI::line( '沒有備份' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'n', 'at', 'source', 'sha256' ] );
	}

	/**
	 * 把設定還原成第 n 份備份。還原會放寬（拿掉之後併進來的規則），要加 --yes；還原前先把現在的設定備份一份。
	 *
	 * <n>
	 * : 備份的序號（`import backups` 列出的 n）。
	 *
	 * [--yes]
	 * : 確定要還原。
	 *
	 * @subcommand restore
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function restore( $args, $assoc_args ): void {
		$n = isset( $args[0] ) && ctype_digit( (string) $args[0] ) ? (int) $args[0] : 0;
		if ( $n < 1 ) {
			\WP_CLI::error( '要給備份的序號（import backups 列出的 n）' );
		}
		if ( empty( $assoc_args['yes'] ) ) {
			\WP_CLI::error( '還原會把設定換回備份那時候的樣子（之後併進來與設定頁改過的都會不見）；確定的話加 --yes' );
		}
		$result = YSMenuConfigMerger::restore( $n );
		if ( 'unchanged' === $result['result'] ) {
			\WP_CLI::success( sprintf( '現在的設定跟第 %d 份備份一樣，什麼都沒寫。', $n ) );
			return;
		}
		if ( 'saved' !== $result['result'] ) {
			\WP_CLI::error( sprintf( '沒有還原（%s）：%s', $result['result'], (string) ( $result['error'] ?? '' ) ) );
		}
		\WP_CLI::success( sprintf( '已還原第 %d 份備份；還原前的設定備份成第 %d 份。sha256 %s → %s', $n, (int) $result['backup'], $result['sha256_before'], $result['sha256_after'] ) );
	}

	/**
	 * merge 的輸出：json 原樣印；table 印逐列結果與摘要。結果是 conflict、failed、invalid 時結束代碼 1。
	 *
	 * @param array<string,mixed> $result
	 */
	private static function output( array $result, string $format ): void {
		$bad = in_array( $result['result'], [ 'conflict', 'failed', 'invalid' ], true );
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $result ) );
			if ( $bad ) {
				\WP_CLI::halt( 1 );
			}
			return;
		}
		$rows = [];
		foreach ( $result['rows'] as $row ) {
			// slug 等字串來自檔案：印出前拿掉控制字元（終端機的控制序列）。
			$rows[] = [
				'tab'    => $row['tab'],
				'slug'   => self::clean( (string) $row['slug'] ) . ( '' !== (string) ( $row['parent_slug'] ?? '' ) ? '（上層 ' . self::clean( (string) $row['parent_slug'] ) . '）' : '' ),
				'level'  => $row['level'],
				'result' => $row['result'] . ( '' !== $row['reason'] ? ':' . $row['reason'] : '' ) . ( $row['kept_existing'] ? '（原本的照留）' : '' ),
				'note'   => implode( '、', array_merge(
					'' === (string) ( $row['stored_in'] ?? '' ) ? [] : [ '放進 ' . $row['stored_in'] ],
					[] === $row['dropped'] ? [] : [ '拿掉 ' . implode( '、', $row['dropped'] ) ],
					empty( $row['kept_core_rule'] ) ? [] : [ 'Core 的規則照留' ],
					empty( $row['unknown_users'] ) ? [] : [ '站上沒有的帳號 ' . implode( '、', $row['unknown_users'] ) ]
				) ),
			];
		}
		if ( [] !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'tab', 'slug', 'level', 'result', 'note' ] );
		}
		$summary = sprintf(
			'%s：新增 %d、併入 %d、沒變 %d、跳過 %d；sha256 %s → %s%s',
			$result['result'],
			$result['counts']['added'],
			$result['counts']['merged'],
			$result['counts']['unchanged'],
			$result['counts']['skipped'],
			$result['sha256_before'],
			$result['sha256_after'],
			null === $result['backup'] ? '' : '；寫入前的設定備份成第 ' . $result['backup'] . ' 份'
		);
		if ( $bad ) {
			\WP_CLI::error( $summary . ( isset( $result['error'] ) ? '（' . $result['error'] . '）' : '' ) );
		}
		\WP_CLI::success( $summary );
	}

	/**
	 * 印到終端機之前拿掉控制字元（C0、C1、DEL）與雙向文字控制字元，最長 300 字（跟其他 WP-CLI 指令同一個做法）。
	 */
	private static function clean( string $value, int $max = 300 ): string {
		if ( 1 !== preg_match( '//u', $value ) ) {
			$value = function_exists( 'mb_scrub' ) ? (string) mb_scrub( $value, 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', '', $value );
		}
		$value = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
