<?php
/**
 * 做出某一天要上傳的兩個檔案（v1.13.0）：CSV 與驗證檔（JSON）。
 *
 * 驗證檔記著 CSV 的 SHA-256、前一天的雜湊、串起來的雜湊：檔案被改過、或中間少了哪一天，事後都算得出來。
 * 檔案先放在主機的暫存資料夾，檔名猜不到、只有網站自己讀得到，用完就刪。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

use YangSheep\AdminMenu\History\YSHistoryExport;

defined( 'ABSPATH' ) || exit;

final class YSRemoteDayFile {

	private const TEMP_PREFIX = 'ys-am-';

	/** 暫存檔放多久算是上次中斷留下來的（秒）。 */
	private const TEMP_MAX_AGE = 86400;

	/** 這個請求做出來、還沒刪的。 @var array<string,true> */
	private static array $temp = [];

	/**
	 * @param string               $day  網站時區的日期。
	 * @param int                  $from 起點（UTC 秒，含）。
	 * @param int                  $to   終點（UTC 秒，不含）。
	 * @param null|array<string,mixed> $previous 前一個備份好的日子（YSRemoteUploads::last()）。
	 * @param callable             $pick 收 (原本的檔名, chain)，回這次要用的檔名或 WP_Error。內容做出來才知道能不能用原本的檔名。
	 * @return array{csv:string,json:string,file:string,total:int,bytes:int,sha256:string,chain:string}|\WP_Error
	 */
	public static function make( string $day, int $from, int $to, ?array $previous, callable $pick ) {
		$csv  = self::temp();
		$json = self::temp();
		if ( '' === $csv || '' === $json ) {
			return YSRemoteErrors::make( 'temp_failed' );
		}
		$stream = fopen( $csv, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 自己的暫存檔，一列一列寫
		if ( false === $stream ) {
			return YSRemoteErrors::make( 'temp_failed' );
		}
		$total = YSHistoryExport::write( $stream, [ 'created_from' => $from, 'created_to' => $to ] );
		$ok    = fflush( $stream );
		$ok    = fclose( $stream ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $total < 0 || ! $ok ) {
			return YSRemoteErrors::make( $ok ? 'read_failed' : 'temp_failed' );
		}
		clearstatcache( true, $csv );
		$bytes = (int) filesize( $csv );
		$hash  = (string) hash_file( 'sha256', $csv );
		$last  = [
			'date'   => (string) ( $previous['day'] ?? '' ),
			'sha256' => (string) ( $previous['sha256'] ?? '' ),
			'chain'  => (string) ( $previous['chain'] ?? '' ),
		];
		$chain = self::chain( $last['chain'], $day, $total, $hash );
		$file  = $pick( self::name( $day ), $chain );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$body = (string) wp_json_encode(
			[
				'format'         => 'ys-admin-menu-history/1',
				'site'           => home_url( '/' ),
				'date'           => $day,
				'timezone'       => wp_timezone_string(),
				'from'           => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
				'to'             => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
				'file'           => $file . '.csv',
				'rows'           => $total,
				'bytes'          => $bytes,
				'sha256'         => $hash,
				'previous'       => '' !== $last['chain'] ? $last : null,
				'chain'          => $chain,
				'chain_formula'  => 'sha256(previous.chain + "\n" + date + "\n" + rows + "\n" + sha256)',
				'plugin_version' => defined( 'YS_ADMIN_MENU_VERSION' ) ? YS_ADMIN_MENU_VERSION : '',
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		if ( strlen( $body ) !== file_put_contents( $json, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 自己的暫存檔
			return YSRemoteErrors::make( 'temp_failed' );
		}
		return [ 'csv' => $csv, 'json' => $json, 'file' => $file, 'total' => $total, 'bytes' => $bytes, 'sha256' => $hash, 'chain' => $chain ];
	}

	public static function chain( string $previous, string $day, int $total, string $hash ): string {
		return hash( 'sha256', $previous . "\n" . $day . "\n" . $total . "\n" . $hash );
	}

	/**
	 * 檔名（不含副檔名）。好幾個網站可能放同一個資料夾，檔名不能一樣：網址只有英數字的網域時直接用；
	 * 有子目錄、連接埠、中文的，換成檔名能用的字之後可能會撞在一起，所以再加上網址的 8 碼雜湊。
	 * 雜湊不含 http／https：同一個網站兩種都可能出現。
	 */
	public static function name( string $day ): string {
		$parts = wp_parse_url( home_url( '/' ) );
		$path  = trim( (string) ( $parts['path'] ?? '' ), '/' );
		$site  = strtolower( (string) ( $parts['host'] ?? 'site' ) ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( '' !== $path ? '/' . $path : '' );
		if ( strlen( $site ) > 100 || 1 !== preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)*$/D', $site ) ) {
			$clean = (string) preg_replace( '/[^a-z0-9._-]+/', '-', strtolower( rawurldecode( $site ) ) );
			$site  = ltrim( trim( substr( $clean, 0, 90 ), '-.' ) . '-' . substr( hash( 'sha256', $site ), 0, 8 ), '-' );
		}
		return 'ys-history-' . $site . '-' . $day;
	}

	/** 建一個空的暫存檔；不能寫回空字串。 */
	public static function temp(): string {
		$path = trailingslashit( get_temp_dir() ) . self::TEMP_PREFIX . self::site_mark() . bin2hex( random_bytes( 12 ) ) . '.tmp';
		$made = @fopen( $path, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 不能寫時回錯誤說明，不印警告
		if ( false === $made ) {
			return '';
		}
		fclose( $made ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		@chmod( $path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- 共用主機的暫存資料夾別人看得到
		if ( [] === self::$temp ) {
			register_shutdown_function( [ self::class, 'clear' ] );
		}
		self::$temp[ $path ] = true;
		return $path;
	}

	/** 刪掉這個請求做出來的暫存檔。 */
	public static function clear(): void {
		foreach ( array_keys( self::$temp ) as $path ) {
			if ( is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		self::$temp = [];
	}

	/** 檔名開頭的網站代號（8 碼）：共用主機的暫存資料夾裡還有別的網站的檔案。uninstall.php 用同樣的算法，要一起改。 */
	private static function site_mark(): string {
		return substr( hash( 'sha256', ABSPATH . '|' . $GLOBALS['wpdb']->prefix ), 0, 8 );
	}

	/** 關掉遠端備份、停用外掛時：這個網站留下的全部清掉，裡面是操作歷史。 */
	public static function sweep_mine(): void {
		$found = glob( trailingslashit( get_temp_dir() ) . self::TEMP_PREFIX . self::site_mark() . '*.tmp' );
		foreach ( is_array( $found ) ? $found : [] as $path ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		self::sweep();
	}

	/** 主機中途當掉時來不及刪的：超過一天就清掉。 */
	public static function sweep(): void {
		$found = glob( trailingslashit( get_temp_dir() ) . self::TEMP_PREFIX . '*.tmp' );
		foreach ( is_array( $found ) ? $found : [] as $path ) {
			if ( 1 === preg_match( '/^' . self::TEMP_PREFIX . '[0-9a-f]{32}\.tmp$/D', basename( $path ) ) && time() - (int) @filemtime( $path ) > self::TEMP_MAX_AGE ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}
}
