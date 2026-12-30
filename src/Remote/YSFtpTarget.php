<?php
/**
 * 遠端備份的目的地：FTP、FTPS、SFTP（v1.13.0）。
 *
 * 先傳成「檔名.亂數.part」，確認對方收到的一字不差才改成正式檔名：傳到一半斷線時，留下的不會是看起來正常的半份檔案。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSFtpTarget implements YSRemoteTarget {

	/** 這個大小以下整份讀回來比對；更大的只比大小（讀回來要花一樣久的時間）。 */
	private const READ_BACK_MAX = 20971520;

	/** @var null|YSFtpClient|YSSftpClient */
	private static $client = null;

	public static function id(): string {
		return 'ftp';
	}

	public static function label(): string {
		return __( 'FTP 主機', 'ys-admin-menu' );
	}

	public static function unavailable_reason(): string {
		return YSFtpClient::available( 'ftp' ) || YSSftpClient::available() ? '' : __( '這台主機的 PHP 沒有開啟 FTP 功能，請主機商開啟後就能使用。', 'ys-admin-menu' );
	}

	/** 某一種連線方式不能用的原因。 */
	public static function protocol_reason( string $protocol ): string {
		if ( 'sftp' === $protocol ) {
			return YSSftpClient::available() ? '' : __( '這台主機沒有支援', 'ys-admin-menu' );
		}
		return YSFtpClient::available( $protocol ) ? '' : __( '這台主機沒有支援', 'ys-admin-menu' );
	}

	public static function configured() {
		$ftp     = YSRemoteSettings::get()['ftp'];
		$missing = [];
		foreach ( [ 'host' => __( '主機', 'ys-admin-menu' ), 'user' => __( '帳號', 'ys-admin-menu' ) ] as $name => $label ) {
			if ( '' === $ftp[ $name ] ) {
				$missing[] = $label;
			}
		}
		if ( ! YSRemoteSettings::has_secret( 'ftp_password' ) ) {
			$missing[] = __( '密碼', 'ys-admin-menu' );
		}
		if ( [] !== $missing ) {
			return YSRemoteErrors::make( 'not_ready', [ implode( '、', $missing ) ] );
		}
		return null === YSRemoteSettings::secret( 'ftp_password' ) ? YSRemoteErrors::make( 'unreadable', [ __( ' FTP 密碼', 'ys-admin-menu' ) ] ) : true;
	}

	/** 連線方式與連接埠不算：從 FTPS 換成 SFTP，放的還是同一個地方。 */
	public static function place(): string {
		$ftp = YSRemoteSettings::get()['ftp'];
		return hash( 'sha256', implode( '|', [ 'ftp', $ftp['host'], $ftp['user'], $ftp['folder'] ] ) );
	}

	public static function connect() {
		self::close();
		$ftp = YSRemoteSettings::get()['ftp'];
		if ( '' !== self::protocol_reason( $ftp['protocol'] ) ) {
			return YSRemoteErrors::make( 'unavailable', [ sprintf( /* translators: %s: FTP, FTPS or SFTP */ __( '這台主機不能用 %s，請改選其他連線方式。', 'ys-admin-menu' ), strtoupper( $ftp['protocol'] ) ) ] );
		}
		$ips = YSRemoteHost::resolve( $ftp['host'] );
		if ( is_wp_error( $ips ) ) {
			return $ips;
		}
		$password = (string) YSRemoteSettings::secret( 'ftp_password' );
		$sftp     = 'sftp' === $ftp['protocol'];
		$port     = $ftp['port'] > 0 ? $ftp['port'] : ( $sftp ? 22 : 21 );
		if ( $sftp ) {
			$client = new YSSftpClient();
			$spot   = $ftp['host'] . ':' . $port;
			$known  = (array) ( YSRemoteSettings::state()['host_key'] ?? [] );
			$code   = $client->open( $ips, $port, $ftp['user'], $password, $spot === ( $known['host'] ?? '' ) ? (string) ( $known['print'] ?? '' ) : '' );
			if ( '' === $code ) {
				YSRemoteSettings::set_state( [ 'host_key' => [ 'host' => $spot, 'print' => $client->fingerprint() ] ] );
			}
		} else {
			$client = new YSFtpClient();
			$code   = $client->open( $ftp['protocol'], $ips, $port, $ftp['user'], $password );
		}
		self::$client = $client;
		if ( '' !== $code ) {
			$error = YSRemoteErrors::make( $code, [ $ftp['host'] ], 'login_failed' === $code ? self::reply() : '' );
			self::close();
			return $error;
		}
		if ( ! $client->enter( $ftp['folder'] ) ) {
			$error = YSRemoteErrors::make( $client->alive() ? 'folder_missing' : 'cut_off', [ $ftp['folder'] ], $client->alive() ? self::reply() : '' );
			self::close();
			return $error;
		}
		self::clear_leftover();
		return true;
	}

	public static function find( string $name ) {
		if ( null === self::$client ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		$exists = self::$client->exists( $name );
		if ( null !== $exists ) {
			return $exists ? $name : null;
		}
		return self::$client->alive() ? '' : YSRemoteErrors::make( 'cut_off' ); // 有些主機的資料夾是空的時候，列檔案會回錯誤
	}

	public static function put( string $local, string $name ) {
		$client = self::$client;
		if ( null === $client ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		$part = $name . '.' . bin2hex( random_bytes( 4 ) ) . '.part';
		// 先記下來：程式中途被主機砍掉時，下次連線會把這份半成品清掉。
		YSRemoteSettings::set_state( [ 'ftp_part' => [ 'place' => self::place(), 'name' => $part ] ] );
		$error = null;
		if ( ! $client->upload( $local, $part ) ) {
			$error = self::problem( 'no_write' );
		}
		$error = $error ?? self::verify( $local, $part );
		if ( null === $error && ! $client->rename( $part, $name ) ) {
			// 有些主機不准改成已經存在的檔名（同一天重傳）：先刪掉舊的那份再改。
			$client->delete( $name );
			if ( ! $client->rename( $part, $name ) ) {
				$error = self::problem( 'no_write' );
			}
		}
		if ( null !== $error ) {
			self::clear_leftover();
			return $error;
		}
		YSRemoteSettings::set_state( [ 'ftp_part' => null ] );
		return $name;
	}

	public static function get( string $remote, string $local ) {
		if ( null === self::$client ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		return self::$client->download( $remote, $local ) ? true : self::problem( 'no_read' );
	}

	public static function info( string $remote ) {
		if ( null === self::$client ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		$size   = self::$client->size( $remote );
		$exists = $size >= 0 ? true : self::$client->exists( $remote );
		if ( null === $exists ) {
			return self::problem( 'no_read' );
		}
		return $exists ? [ 'name' => $remote, 'size' => $size, 'tag' => '' ] : null;
	}

	public static function delete( string $remote ) {
		if ( null === self::$client ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		if ( self::$client->delete( $remote ) ) {
			return true;
		}
		$error = self::problem( 'no_delete' );
		return false === self::$client->exists( $remote ) ? true : $error;
	}

	/** 同名的檔案本來就只會有一份。 */
	public static function tidy( string $name, string $keep ): void {
	}

	public static function close(): void {
		if ( null !== self::$client ) {
			self::$client->close();
			self::$client = null;
		}
	}

	private static function verify( string $local, string $part ): ?\WP_Error {
		clearstatcache( true, $local );
		$want = (int) filesize( $local );
		$size = self::$client->size( $part );
		if ( $size >= 0 && $size !== $want ) {
			return YSRemoteErrors::make( self::$client->alive() ? 'mismatch' : 'cut_off' );
		}
		if ( $size >= 0 && $want > self::READ_BACK_MAX ) {
			return null;
		}
		$back = YSRemoteDayFile::temp();
		if ( '' === $back ) {
			return YSRemoteErrors::make( 'temp_failed' );
		}
		if ( ! self::$client->download( $part, $back ) ) {
			return self::problem( 'no_read' );
		}
		$same = hash_equals( (string) hash_file( 'sha256', $local ), (string) hash_file( 'sha256', $back ) );
		wp_delete_file( $back );
		return $same ? null : YSRemoteErrors::make( 'mismatch' );
	}

	/** 上次中斷留下的半成品（只刪自己記著的那一個名字）。 */
	private static function clear_leftover(): void {
		$left = YSRemoteSettings::state()['ftp_part'] ?? null;
		if ( ! is_array( $left ) || self::place() !== ( $left['place'] ?? '' ) || 1 !== preg_match( '/^ys-history-.+\.[0-9a-f]{8}\.part$/D', (string) ( $left['name'] ?? '' ) ) ) {
			return;
		}
		$name = (string) $left['name'];
		if ( self::$client->delete( $name ) || false === self::$client->exists( $name ) ) {
			YSRemoteSettings::set_state( [ 'ftp_part' => null ] );
		}
	}

	/**
	 * 看對方的回覆判斷是哪一種失敗；看不出來就用 $default。
	 */
	private static function problem( string $default ): \WP_Error {
		$said   = self::$client->said();
		$folder = (string) YSRemoteSettings::get()['ftp']['folder'];
		$folder = '' !== $folder ? $folder : '/';
		if ( 1 === preg_match( '/quota|disk (is )?full|no space|not enough (disk )?space|insufficient (storage|space)|out of space|exceed(ed|s)? .*(storage|space|limit)|storage allocation/i', $said ) ) {
			return YSRemoteErrors::make( 'full', [ __( 'FTP 主機', 'ys-admin-menu' ) ], self::reply() );
		}
		if ( ! self::$client->alive() ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		$reply = self::reply();
		if ( 1 === preg_match( '/denied|permission|not allowed|not permitted|read.?only|forbidden|no such/i', $said ) ) {
			return YSRemoteErrors::make( $default, [ $folder ], $reply );
		}
		// 傳檔案用的是另一條連線，常被防火牆擋住。對方不會說是這個原因，所以列一次資料夾看看：也不行就是這條連線不通。
		return self::$client->can_transfer() ? YSRemoteErrors::make( $default, [ $folder ], $reply ) : YSRemoteErrors::make( 'ftp_data_blocked' );
	}

	/** 對方的原話，先把帳號密碼換掉。 */
	private static function reply(): string {
		$text = null !== self::$client ? self::$client->said() : '';
		return YSRemoteErrors::hide( $text, [ (string) YSRemoteSettings::secret( 'ftp_password' ) ] );
	}
}
