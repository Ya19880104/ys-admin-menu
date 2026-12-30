<?php
/**
 * SFTP 的連線（v1.13.0）：要主機裝了 PHP 的 ssh2 擴充才能用，沒有時這個選項是灰的。
 *
 * 方法跟 YSFtpClient 一樣，YSFtpTarget 不用分兩套流程。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSSftpClient {

	private const TIMEOUT = 15;

	/** @var null|resource */
	private $ssh = null;

	/** @var null|resource */
	private $sftp = null;

	private string $folder = '';
	private string $said   = '';
	private string $print  = '';

	public static function available(): bool {
		return function_exists( 'ssh2_connect' ) && function_exists( 'ssh2_sftp' ) && function_exists( 'ssh2_fingerprint' );
	}

	public function said(): string {
		return $this->said;
	}

	/** 主機的識別碼（指紋）：下次連線時對照，不一樣表示可能連到別台。 */
	public function fingerprint(): string {
		return $this->print;
	}

	/**
	 * @param string[] $ips
	 * @param string   $known 上次記住的識別碼；空字串＝第一次連。不一樣時在送出密碼之前就停下來。
	 * @return string 空字串＝成功；不然是 YSRemoteErrors 的代碼。
	 */
	public function open( array $ips, int $port, string $user, #[\SensitiveParameter] string $password, string $known ): string {
		$start = microtime( true );
		foreach ( $ips as $ip ) {
			$ssh = $this->quiet( static fn() => ssh2_connect( $ip, $port ) );
			if ( $ssh ) {
				$this->ssh = $ssh;
				break;
			}
		}
		if ( null === $this->ssh ) {
			return microtime( true ) - $start >= self::TIMEOUT - 1 ? 'timeout' : 'connect_failed';
		}
		$this->print = strtolower( (string) $this->quiet( fn() => ssh2_fingerprint( $this->ssh, SSH2_FINGERPRINT_SHA1 | SSH2_FINGERPRINT_HEX ) ) );
		if ( '' === $this->print || ( '' !== $known && ! hash_equals( $known, $this->print ) ) ) {
			return 'host_key_changed';
		}
		if ( ! $this->quiet( fn() => ssh2_auth_password( $this->ssh, $user, $password ) ) ) {
			return 'login_failed';
		}
		$sftp = $this->quiet( fn() => ssh2_sftp( $this->ssh ) );
		if ( ! $sftp ) {
			return 'bad_reply';
		}
		$this->sftp   = $sftp;
		$this->folder = rtrim( (string) $this->quiet( fn() => ssh2_sftp_realpath( $this->sftp, '.' ) ), '/' );
		return '';
	}

	public function enter( string $folder ): bool {
		if ( '' === $folder ) {
			return true;
		}
		$path = str_starts_with( $folder, '/' ) ? '' : $this->folder;
		foreach ( explode( '/', trim( $folder, '/' ) ) as $part ) {
			$path .= '/' . $part;
			if ( ! is_array( $this->stat( $path ) ) ) {
				$this->quiet( fn() => ssh2_sftp_mkdir( $this->sftp, $path, 0750 ) );
				if ( ! is_array( $this->stat( $path ) ) ) {
					return false;
				}
			}
		}
		$this->folder = $path;
		return true;
	}

	public function upload( string $local, string $name ): bool {
		return $this->copy( $local, $this->url( $name ) );
	}

	public function download( string $name, string $local ): bool {
		return $this->copy( $this->url( $name ), $local );
	}

	public function size( string $name ): int {
		$stat = $this->stat( $this->path( $name ) );
		return is_array( $stat ) ? (int) ( $stat['size'] ?? -1 ) : -1;
	}

	public function exists( string $name ): ?bool {
		if ( is_array( $this->stat( $this->path( $name ) ) ) ) {
			return true;
		}
		return $this->alive() ? false : null;
	}

	public function rename( string $from, string $to ): bool {
		return (bool) $this->quiet( fn() => ssh2_sftp_rename( $this->sftp, $this->path( $from ), $this->path( $to ) ) );
	}

	public function delete( string $name ): bool {
		return (bool) $this->quiet( fn() => ssh2_sftp_unlink( $this->sftp, $this->path( $name ) ) );
	}

	/** SFTP 只有一條連線，能登入就能傳。 */
	public function can_transfer(): bool {
		return true;
	}

	public function alive(): bool {
		$said       = $this->said;
		$ok         = is_array( $this->stat( '' !== $this->folder ? $this->folder : '/' ) );
		$this->said = $said;
		return $ok;
	}

	public function close(): void {
		if ( null !== $this->ssh && function_exists( 'ssh2_disconnect' ) ) {
			$this->quiet( fn() => ssh2_disconnect( $this->ssh ) );
		}
		$this->sftp = null;
		$this->ssh  = null;
	}

	private function path( string $name ): string {
		return $this->folder . '/' . $name;
	}

	private function url( string $name ): string {
		return 'ssh2.sftp://' . (int) $this->sftp . $this->path( $name );
	}

	/** @return mixed */
	private function stat( string $path ) {
		return $this->quiet( fn() => ssh2_sftp_stat( $this->sftp, $path ) );
	}

	/** 一塊一塊搬，不整份放進記憶體；少一個字都算失敗。 */
	private function copy( string $from, string $to ): bool {
		return (bool) $this->quiet(
			static function () use ( $from, $to ): bool {
				$in  = fopen( $from, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$out = $in ? fopen( $to, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$ok  = $in && $out;
				while ( $ok && ! feof( $in ) ) {
					$chunk = fread( $in, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					$ok    = false !== $chunk;
					for ( $left = (string) $chunk; $ok && '' !== $left; ) {
						$sent = fwrite( $out, $left ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						$ok   = is_int( $sent ) && $sent > 0;
						$left = $ok ? substr( $left, $sent ) : '';
					}
				}
				if ( $in ) {
					fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				if ( $out ) {
					$ok = fclose( $out ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				return $ok;
			}
		);
	}

	/** @return mixed */
	private function quiet( callable $run ) {
		$this->said = '';
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- ssh2_* 失敗只印警告，接住轉成說明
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
