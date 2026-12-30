<?php
/**
 * 遠端備份的目的地：S3 與相容服務（v1.13.0）——AWS、Cloudflare R2、Wasabi、MinIO…。
 *
 * - 8 MB 以下一次傳完：對方回成功時整個檔案已經存好，不會有半份。更大的分塊傳，最後一步完成前對方不會顯示檔案。
 * - 內容的 SHA-256 一起簽在請求裡，傳錯一個字對方就會拒收；傳完再問一次大小。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSS3Target implements YSRemoteTarget {

	/** 一塊多大。S3 規定除了最後一塊都要 5 MB 以上。 */
	private const CHUNK = 8388608;

	/** @var null|array{base:string,host:string,prefix:string,ips:string[],keys:array{key:string,secret:string,region:string}} */
	private static ?array $link = null;

	public static function id(): string {
		return 's3';
	}

	public static function label(): string {
		return __( 'S3 儲存空間', 'ys-admin-menu' );
	}

	public static function unavailable_reason(): string {
		return YSRemoteHttp::can_pin() ? '' : __( '這台主機的 PHP 沒有開啟 cURL，請主機商開啟後就能使用。', 'ys-admin-menu' );
	}

	public static function configured() {
		$s3      = YSRemoteSettings::get()['s3'];
		$missing = [];
		if ( in_array( $s3['service'], [ 'aws', 'wasabi' ], true ) && '' === $s3['region'] ) {
			$missing[] = __( '區域', 'ys-admin-menu' );
		}
		if ( in_array( $s3['service'], [ 'r2', 'custom' ], true ) && '' === $s3['endpoint'] ) {
			$missing[] = __( '服務網址', 'ys-admin-menu' );
		}
		foreach ( [ 'bucket' => __( '儲存桶', 'ys-admin-menu' ), 'key' => __( '存取金鑰 ID', 'ys-admin-menu' ) ] as $name => $label ) {
			if ( '' === $s3[ $name ] ) {
				$missing[] = $label;
			}
		}
		if ( ! YSRemoteSettings::has_secret( 's3_secret' ) ) {
			$missing[] = __( '私密金鑰', 'ys-admin-menu' );
		}
		if ( [] !== $missing ) {
			return YSRemoteErrors::make( 'not_ready', [ implode( '、', $missing ) ] );
		}
		return null === YSRemoteSettings::secret( 's3_secret' ) ? YSRemoteErrors::make( 'unreadable', [ __( '私密金鑰', 'ys-admin-menu' ) ] ) : true;
	}

	public static function place(): string {
		$s3 = YSRemoteSettings::get()['s3'];
		return hash( 'sha256', implode( '|', [ 's3', self::endpoint( $s3 ), $s3['bucket'], $s3['folder'] ] ) );
	}

	/** 服務網址：AWS 與 Wasabi 用區域就組得出來。 @param array<string,string> $s3 */
	private static function endpoint( array $s3 ): string {
		if ( 'aws' === $s3['service'] ) {
			return 'https://s3.' . $s3['region'] . '.amazonaws.com' . ( str_starts_with( $s3['region'], 'cn-' ) ? '.cn' : '' );
		}
		return 'wasabi' === $s3['service'] ? 'https://s3.' . $s3['region'] . '.wasabisys.com' : $s3['endpoint'];
	}

	/** 簽章用的區域。R2 只有 auto，畫面上也沒有區域欄：以前選 AWS 時填的還存著，不能拿來用。 @param array<string,string> $s3 */
	private static function region( array $s3 ): string {
		if ( 'r2' === $s3['service'] ) {
			return 'auto';
		}
		return '' !== $s3['region'] ? $s3['region'] : 'us-east-1';
	}

	public static function connect() {
		self::close();
		$s3    = YSRemoteSettings::get()['s3'];
		$parts = wp_parse_url( self::endpoint( $s3 ) );
		$name  = YSRemoteHost::clean( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $name ) {
			return YSRemoteErrors::make( 'endpoint_invalid' );
		}
		if ( 'https' !== ( $parts['scheme'] ?? '' ) && ! YSRemoteHost::private_allowed( $name ) ) {
			return YSRemoteErrors::make( 'need_https' );
		}
		// 儲存桶放在主機名稱前面、還是放在路徑裡。名稱有點的放前面時憑證對不上，只能放路徑。
		$own  = in_array( $s3['service'], [ 'aws', 'wasabi' ], true ) || ( 'custom' === $s3['service'] && 'host' === $s3['style'] );
		$own  = $own && ! str_contains( $s3['bucket'], '.' ) && 1 === preg_match( '/^[a-z0-9-]+$/D', $s3['bucket'] );
		$host = $own ? $s3['bucket'] . '.' . $name : $name;
		$ips  = YSRemoteHost::resolve( $host );
		if ( is_wp_error( $ips ) ) {
			return $own && 'host_not_found' === $ips->get_error_code() ? YSRemoteErrors::make( 'host_not_found', [ $host ] ) : $ips;
		}
		$plain = str_contains( $host, ':' ) ? '[' . $host . ']' : $host;
		$port  = isset( $parts['port'] ) && ( 'https' === $parts['scheme'] ? 443 : 80 ) !== (int) $parts['port'] ? ':' . (int) $parts['port'] : '';

		self::$link = [
			'base'   => $parts['scheme'] . '://' . $plain . $port,
			'host'   => $plain . $port,
			'prefix' => $own ? '/' : '/' . YSS3Signer::encode_path( $s3['bucket'] ) . '/',
			'ips'    => $ips,
			'keys'   => [ 'key' => $s3['key'], 'secret' => (string) YSRemoteSettings::secret( 's3_secret' ), 'region' => self::region( $s3 ) ],
		];

		// 先列一次資料夾：金鑰、區域、儲存桶名稱錯在這裡就看得出來。沒有「列出」權限不算錯，下一步寫入時自然知道。
		$reply = self::send( 'GET', '', [ 'list-type' => '2', 'max-keys' => '1', 'prefix' => self::key( '' ) ] );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 200 !== $reply['code'] ) {
			$error = self::problem( $reply, 'list' );
			if ( 's3_no_write' !== $error->get_error_code() ) {
				return $error;
			}
		} elseif ( ! str_contains( $reply['body'], '<ListBucketResult' ) ) {
			return YSRemoteErrors::make( 'bad_reply', [ $name ] );
		}
		self::clear_leftover();
		return true;
	}

	public static function find( string $name ) {
		$reply = self::send( 'HEAD', self::key( $name ) );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 200 === $reply['code'] ) {
			return self::key( $name );
		}
		if ( 403 === $reply['code'] ) {
			return ''; // 金鑰沒有「列出」權限時，不存在的檔案也回 403
		}
		return 404 === $reply['code'] ? null : self::problem( $reply, 'read' );
	}

	public static function put( string $local, string $name ) {
		clearstatcache( true, $local );
		$size  = (int) filesize( $local );
		$key   = self::key( $name );
		$error = $size <= self::CHUNK ? self::put_once( $local, $key ) : self::put_parts( $local, $key, $size );
		if ( null !== $error ) {
			return $error;
		}
		$info = self::info( $key );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		return null === $info || $info['size'] !== $size ? YSRemoteErrors::make( 'mismatch' ) : $key;
	}

	private static function put_once( string $local, string $key ): ?\WP_Error {
		$body = file_get_contents( $local ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 自己的暫存檔，最多 8 MB
		if ( false === $body ) {
			return YSRemoteErrors::make( 'temp_failed' );
		}
		$reply = self::send( 'PUT', $key, [], $body, [ 'content-type' => self::type( $key ) ] );
		return is_wp_error( $reply ) ? $reply : ( 200 === $reply['code'] ? null : self::problem( $reply, 'write' ) );
	}

	/** 分塊上傳：開始 → 一塊一塊傳 → 完成。中途失敗就叫對方把已經收到的塊丟掉，不然會一直算容量。 */
	private static function put_parts( string $local, string $key, int $size ): ?\WP_Error {
		$reply = self::send( 'POST', $key, [ 'uploads' => '' ], '', [ 'content-type' => self::type( $key ) ] );
		if ( is_wp_error( $reply ) || 200 !== $reply['code'] ) {
			return is_wp_error( $reply ) ? $reply : self::problem( $reply, 'write' );
		}
		$upload = self::tag( $reply['body'], 'UploadId' );
		if ( '' === $upload ) {
			return YSRemoteErrors::make( 'bad_reply', [ self::$link['host'] ] );
		}
		YSRemoteSettings::set_state( [ 's3_upload' => [ 'place' => self::place(), 'key' => $key, 'id' => $upload ] ] );

		$error  = null;
		$list   = '';
		$sent   = 0;
		$stream = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		for ( $number = 1; null === $error && $sent < $size; $number++ ) {
			$body = false !== $stream ? stream_get_contents( $stream, self::CHUNK ) : false;
			if ( false === $body || '' === $body ) {
				$error = YSRemoteErrors::make( 'temp_failed' );
				break;
			}
			$sent += strlen( $body );
			$reply = self::send( 'PUT', $key, [ 'partNumber' => (string) $number, 'uploadId' => $upload ], $body );
			if ( is_wp_error( $reply ) ) {
				$error = $reply;
			} elseif ( 200 !== $reply['code'] || '' === ( $reply['headers']['etag'] ?? '' ) ) {
				$error = self::problem( $reply, 'write' );
			} else {
				$list .= '<Part><PartNumber>' . $number . '</PartNumber><ETag>' . esc_html( $reply['headers']['etag'] ) . '</ETag></Part>';
			}
		}
		if ( false !== $stream ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( null === $error ) {
			$body  = '<CompleteMultipartUpload xmlns="http://s3.amazonaws.com/doc/2006-03-01/">' . $list . '</CompleteMultipartUpload>';
			$reply = self::send( 'POST', $key, [ 'uploadId' => $upload ], $body, [ 'content-type' => 'application/xml' ] );
			// 這一步很特別：回 200 之後內容仍然可能是錯誤。
			if ( is_wp_error( $reply ) ) {
				$error = $reply;
			} elseif ( 200 !== $reply['code'] || str_contains( $reply['body'], '<Error>' ) ) {
				$error = self::problem( $reply, 'write' );
			}
		}
		if ( null !== $error ) {
			self::clear_leftover();
			return $error;
		}
		YSRemoteSettings::set_state( [ 's3_upload' => null ] );
		return null;
	}

	public static function get( string $remote, string $local ) {
		$reply = self::send( 'GET', $remote, [], '', [], $local );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 200 === $reply['code'] ) {
			return true;
		}
		$reply['body'] = (string) file_get_contents( $local, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 錯誤說明寫在下載的檔案裡
		return self::problem( $reply, 'read' );
	}

	public static function info( string $remote ) {
		$reply = self::send( 'HEAD', $remote );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 404 === $reply['code'] ) {
			return null;
		}
		if ( 200 !== $reply['code'] ) {
			return self::problem( $reply, 'read' );
		}
		return [
			'name' => basename( $remote ),
			'size' => (int) ( $reply['headers']['content-length'] ?? -1 ),
			'tag'  => trim( $reply['headers']['etag'] ?? '', '"' ),
		];
	}

	public static function delete( string $remote ) {
		$reply = self::send( 'DELETE', $remote );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		return in_array( $reply['code'], [ 200, 204, 404 ], true ) ? true : self::problem( $reply, 'delete' );
	}

	/** 同名的檔案本來就只會有一份。 */
	public static function tidy( string $name, string $keep ): void {
	}

	public static function close(): void {
		self::$link = null;
	}

	/** 上次中斷、對方還留著的塊。 */
	private static function clear_leftover(): void {
		$left = YSRemoteSettings::state()['s3_upload'] ?? null;
		if ( ! is_array( $left ) || self::place() !== ( $left['place'] ?? '' ) ) {
			return;
		}
		$reply = self::send( 'DELETE', (string) ( $left['key'] ?? '' ), [ 'uploadId' => (string) ( $left['id'] ?? '' ) ] );
		if ( ! is_wp_error( $reply ) && in_array( $reply['code'], [ 200, 204, 404 ], true ) ) {
			YSRemoteSettings::set_state( [ 's3_upload' => null ] );
		}
	}

	private static function key( string $name ): string {
		$folder = YSRemoteSettings::get()['s3']['folder'];
		return ( '' !== $folder ? $folder . '/' : '' ) . $name;
	}

	private static function type( string $key ): string {
		return str_ends_with( $key, '.json' ) ? 'application/json' : ( str_ends_with( $key, '.csv' ) ? 'text/csv; charset=utf-8' : 'text/plain' );
	}

	/**
	 * @param array<string,string> $query
	 * @param array<string,string> $headers
	 * @return array{code:int,headers:array<string,string>,body:string}|\WP_Error
	 */
	private static function send( string $method, string $key, array $query = [], string $body = '', array $headers = [], string $file = '' ) {
		$link = self::$link;
		if ( null === $link ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		$path   = $link['prefix'] . YSS3Signer::encode_path( $key );
		$path   = '' === $key && '/' !== $path ? rtrim( $path, '/' ) : $path;
		$string = YSS3Signer::query( $query );
		if ( '' !== $body && ! isset( $headers['content-type'] ) ) {
			$headers['content-type'] = 'application/octet-stream';
		}
		return YSRemoteHttp::request(
			$method,
			$link['base'] . $path . ( '' !== $string ? '?' . $string : '' ),
			[
				'headers' => YSS3Signer::headers( $method, $link['host'], $path, $query, $headers, hash( 'sha256', $body ), $link['keys'], time() ),
				'body'    => $body,
				'timeout' => '' !== $body || '' !== $file ? 120 : 30,
				'ips'     => $link['ips'],
				'file'    => $file,
				'tries'   => 3,
				'label'   => (string) preg_replace( '/:\d+$/', '', $link['host'] ),
			]
		);
	}

	private static function tag( string $xml, string $name ): string {
		return 1 === preg_match( '#<' . $name . '>([^<]*)</' . $name . '>#', $xml, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) : '';
	}

	/**
	 * 對方回的錯誤轉成說明。
	 *
	 * @param array{code:int,headers:array<string,string>,body:string} $reply
	 * @param string $doing list／write／read／delete：同樣是「不准」，要開的權限不一樣。
	 */
	private static function problem( array $reply, string $doing ): \WP_Error {
		$s3     = YSRemoteSettings::get()['s3'];
		$code   = (string) preg_replace( '/[^A-Za-z0-9]/', '', self::tag( $reply['body'], 'Code' ) );
		$host   = (string) preg_replace( '/:\d+$/', '', (string) ( self::$link['host'] ?? '' ) );
		$region = (string) preg_replace( '/[^a-z0-9-]/', '', $reply['headers']['x-amz-bucket-region'] ?? self::tag( $reply['body'], 'Region' ) );

		if ( 507 === $reply['code'] || 1 === preg_match( '/quota|full|insufficient|capexceeded|storagelimit/i', $code . ' ' . self::tag( $reply['body'], 'Message' ) ) ) {
			return YSRemoteErrors::make( 'full', [ __( 'S3 儲存空間', 'ys-admin-menu' ) ], $code );
		}
		switch ( $code ) {
			case 'InvalidAccessKeyId':
			case 'InvalidAccessKey':
			case 'Unauthorized':
				return YSRemoteErrors::make( 'bad_key', [ __( '找不到這組金鑰 ID', 'ys-admin-menu' ) ] );
			case 'SignatureDoesNotMatch':
				return YSRemoteErrors::make( 'bad_key', [ __( '私密金鑰對不起來', 'ys-admin-menu' ) ] );
			case 'RequestTimeTooSkewed':
			case 'RequestExpired':
				return YSRemoteErrors::make( 'clock' );
			case 'NoSuchBucket':
			case 'InvalidBucketName':
				return YSRemoteErrors::make( 'bucket_missing', [ $s3['bucket'] ] );
			case 'PermanentRedirect':
			case 'TemporaryRedirect':
			case 'AuthorizationHeaderMalformed':
			case 'IllegalLocationConstraintException':
				return '' !== $region && $region !== self::region( $s3 )
					? YSRemoteErrors::make( 'wrong_region_is', [ $region ] )
					: YSRemoteErrors::make( 'wrong_region' );
			case 'InternalError':
			case 'ServiceUnavailable':
			case 'SlowDown':
				return YSRemoteErrors::make( 'server_busy', [ $host ], $code ); // 分塊上傳的最後一步會用 200 回這幾種
		}
		if ( $reply['code'] >= 300 && $reply['code'] < 400 ) {
			return '' !== $region ? YSRemoteErrors::make( 'wrong_region_is', [ $region ] ) : YSRemoteErrors::make( 'redirected', [ $host ] );
		}
		if ( 401 === $reply['code'] || 403 === $reply['code'] ) {
			if ( 'read' === $doing ) {
				return YSRemoteErrors::make( 'no_read', [], $code );
			}
			return 'delete' === $doing ? YSRemoteErrors::make( 'no_delete', [], $code ) : YSRemoteErrors::make( 's3_no_write', [ $s3['bucket'] ], $code );
		}
		if ( $reply['code'] >= 500 || 429 === $reply['code'] ) {
			return YSRemoteErrors::make( 'server_busy', [ $host ], $code );
		}
		if ( in_array( $code, [ 'BadDigest', 'IncompleteBody', 'XAmzContentSHA256Mismatch', 'RequestTimeout' ], true ) ) {
			return YSRemoteErrors::make( 'cut_off' );
		}
		return YSRemoteErrors::make( 'bad_reply', [ $host ], '' !== $code ? $code : 'HTTP ' . $reply['code'] );
	}
}
