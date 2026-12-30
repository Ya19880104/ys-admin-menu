<?php
/**
 * FTP 與 FTPS 的連線（v1.13.0）：包住 PHP 的 ftp_* 函式。
 *
 * PHP 的 ftp_* 失敗時只印警告，對方說了什麼寫在警告裡；這裡接住警告留給 YSFtpTarget 轉成說明，不讓它印到畫面或日誌。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSFtpClient {

	private const CONNECT_TIMEOUT = 15;
	private const DATA_TIMEOUT    = 30;

	/** @var null|\FTP\Connection|resource PHP 8.1 起是物件，8.0 是資源。 */
	private $link = null;

	/** 最近一次失敗時對方說的話。 */
	private string $said = '';

	public static function available( string $protocol ): bool {
		return function_exists( 'ftp_connect' ) && ( 'ftps' !== $protocol || function_exists( 'ftp_ssl_connect' ) );
	}

	public function said(): string {
		return $this->said;
	}

	/**
	 * 連線並登入。連的是檢查過的 IP，不是主機名稱：名稱再查一次可能變成別的地方。
	 *
	 * @param string[] $ips
	 * @return string 空字串＝成功；不然是 YSRemoteErrors 的代碼。
	 */
	public function open( string $protocol, array $ips, int $port, string $user, #[\SensitiveParameter] string $password ): string {
		$tls   = 'ftps' === $protocol;
		$start = microtime( true );
		$ip    = '';
		foreach ( $ips as $ip ) {
			$link = $this->quiet( static fn() => $tls ? ftp_ssl_connect( $ip, $port, self::CONNECT_TIMEOUT ) : ftp_connect( $ip, $port, self::CONNECT_TIMEOUT ) );
			if ( $link ) {
				$this->link = $link;
				break;
			}
		}
		if ( null === $this->link ) {
			return microtime( true ) - $start >= self::CONNECT_TIMEOUT - 1 ? 'timeout' : 'connect_failed';
		}
		$start = microtime( true );
		if ( ! $this->quiet( fn() => ftp_login( $this->link, $user, $password ) ) ) {
			return $this->login_problem( $tls, $ip, $port, microtime( true ) - $start );
		}
		// 對方不肯加密檔案內容時，PHP 會直接用沒加密的連線傳，所以自己再確認一次。
		if ( $tls && '2' !== $this->raw( 'PROT P' )[0] ) {
			return 'ftp_tls_data';
		}
		ftp_set_option( $this->link, FTP_TIMEOUT_SEC, self::DATA_TIMEOUT );
		// 被動模式時對方會說「連這個 IP」：不聽，一律連回同一台，免得被帶去內部網路（也順便解決對方在路由器後面的情況）。
		if ( defined( 'FTP_USEPASVADDRESS' ) ) {
			ftp_set_option( $this->link, FTP_USEPASVADDRESS, false );
		}
		$this->quiet( fn() => ftp_pasv( $this->link, true ) );
		return '';
	}

	/** 進到資料夾；沒有就試著建。 */
	public function enter( string $folder ): bool {
		if ( '' === $folder || $this->quiet( fn() => ftp_chdir( $this->link, $folder ) ) ) {
			return true;
		}
		if ( str_starts_with( $folder, '/' ) && ! $this->quiet( fn() => ftp_chdir( $this->link, '/' ) ) ) {
			return false;
		}
		foreach ( explode( '/', trim( $folder, '/' ) ) as $part ) {
			if ( $this->quiet( fn() => ftp_chdir( $this->link, $part ) ) ) {
				continue;
			}
			$this->quiet( fn() => ftp_mkdir( $this->link, $part ) );
			if ( ! $this->quiet( fn() => ftp_chdir( $this->link, $part ) ) ) {
				return false;
			}
		}
		return true;
	}

	public function upload( string $local, string $name ): bool {
		return (bool) $this->quiet( fn() => ftp_put( $this->link, $name, $local, FTP_BINARY ) );
	}

	public function download( string $name, string $local ): bool {
		return (bool) $this->quiet( fn() => ftp_get( $this->link, $local, $name, FTP_BINARY ) );
	}

	/** 檔案大小；對方不支援、或檔案不在，回 -1。 */
	public function size( string $name ): int {
		return (int) $this->quiet( fn() => ftp_size( $this->link, $name ) );
	}

	/** 檔案在不在；問不出來回 null。 */
	public function exists( string $name ): ?bool {
		if ( $this->size( $name ) >= 0 ) {
			return true;
		}
		$list = $this->quiet( fn() => ftp_nlist( $this->link, '.' ) );
		if ( ! is_array( $list ) ) {
			return null;
		}
		return in_array( $name, array_map( static fn( $path ) => basename( str_replace( '\\', '/', (string) $path ) ), $list ), true );
	}

	public function rename( string $from, string $to ): bool {
		return (bool) $this->quiet( fn() => ftp_rename( $this->link, $from, $to ) );
	}

	public function delete( string $name ): bool {
		return (bool) $this->quiet( fn() => ftp_delete( $this->link, $name ) );
	}

	/** 傳檔案用的那條連線通不通。 */
	public function can_transfer(): bool {
		return is_array( $this->quiet( fn() => ftp_nlist( $this->link, '.' ) ) );
	}

	/** 連線還在不在。 */
	public function alive(): bool {
		$said       = $this->said;
		$ok         = '2' === $this->raw( 'NOOP' )[0];
		$this->said = $said;
		return $ok;
	}

	public function close(): void {
		if ( null !== $this->link ) {
			$this->quiet( fn() => ftp_close( $this->link ) );
			$this->link = null;
		}
	}

	/** @param float $seconds 登入花了幾秒。 */
	private function login_problem( bool $tls, string $ip, int $port, float $seconds ): string {
		$said = $this->said;
		if ( $tls && 1 === preg_match( '/handshake|SSL\/TLS|SSL_/i', $said ) ) {
			return 'tls_failed';
		}
		if ( $tls && ! $this->offers_tls( $ip, $port ) ) {
			$this->said = $said;
			return 'ftp_no_tls';
		}
		$this->said = $said;
		if ( ! $tls && 1 === preg_match( '/\b(TLS|SSL|encrypt|secure)/i', $said ) ) {
			return 'ftp_need_tls';
		}
		if ( 1 === preg_match( '/too many|maximum|try again later|busy/i', $said ) ) {
			return 'server_busy';
		}
		if ( '' !== $said ) {
			return 'login_failed';
		}
		// 對方沒有拒絕，是 PHP 等不到回應就放棄了：帳號密碼可能還沒送出去，不能說密碼不對。
		return $seconds >= 2 || $this->alive() ? 'timeout' : 'cut_off';
	}

	/** 另外開一條連線問對方支不支援加密（不送帳號密碼）。 */
	private function offers_tls( string $ip, int $port ): bool {
		$probe = $this->quiet( static fn() => ftp_connect( $ip, $port, self::CONNECT_TIMEOUT ) );
		if ( ! $probe ) {
			return true; // 問不出來就不亂猜，當成帳號密碼的問題
		}
		$reply = $this->quiet( static fn() => ftp_raw( $probe, 'AUTH TLS' ) );
		$this->quiet( static fn() => ftp_close( $probe ) );
		return is_array( $reply ) && 1 === preg_match( '/^[23]34/', (string) ( $reply[0] ?? '' ) );
	}

	/** 送一個指令，回對方的第一行（至少一個字元）。 */
	private function raw( string $command ): string {
		$reply = $this->quiet( fn() => ftp_raw( $this->link, $command ) );
		$line  = is_array( $reply ) ? (string) ( $reply[0] ?? '' ) : '';
		return '' !== $line ? $line : '-';
	}

	/** 跑一個 ftp_* 函式，把警告收進 $said。 @return mixed */
	private function quiet( callable $run ) {
		$this->said = '';
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- 見檔頭
			function ( int $level, string $text ): bool {
				$this->said = trim( (string) preg_replace( '/^\w+\(\):\s*/', '', $text ) );
				return true;
			}
		);
		try {
			return $run();
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			restore_error_handler();
		}
	}
}
