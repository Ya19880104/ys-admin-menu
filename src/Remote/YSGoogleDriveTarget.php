<?php
/**
 * 遠端備份的目的地：Google 雲端硬碟（v1.13.0）。
 *
 * - 放在自己建的資料夾裡。店家把資料夾改名、搬到別處都沒關係，認的是編號；刪掉了就重建一個。
 * - Google 允許同一個資料夾放好幾個同名檔案，所以上傳前先找有沒有這個網站同名的檔案，有就更新那一份。
 * - 一塊一塊傳，斷線時先問 Google 收到哪裡再接著傳；傳完用 Google 算的 SHA-256 對一次。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSGoogleDriveTarget implements YSRemoteTarget {

	private const API    = 'https://www.googleapis.com/drive/v3/files';
	private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
	private const LABEL  = 'Google 雲端硬碟'; // 產品名稱，不翻譯

	/** 一塊多大：Google 規定要是 256 KB 的倍數。 */
	private const CHUNK = 4194304;

	/** 同一個檔案最多接幾次斷線。 */
	private const RESUMES = 4;

	private const FIELDS = 'id,name,size,trashed,md5Checksum,sha256Checksum';

	public static function id(): string {
		return 'google';
	}

	public static function label(): string {
		return self::LABEL;
	}

	public static function unavailable_reason(): string {
		return '';
	}

	public static function configured() {
		$status = YSGoogleAuth::status();
		if ( 'connected' === $status ) {
			return true;
		}
		if ( 'lost' === $status && 'google_client' === ( YSRemoteSettings::state()['google_lost'] ?? '' ) ) {
			return YSRemoteErrors::make( 'google_client' );
		}
		return YSRemoteErrors::make( in_array( $status, [ 'lost', 'unreadable' ], true ) ? 'reconnect' : 'google_none' );
	}

	/** 資料夾的編號：換了 Google 帳號，資料夾一定不一樣。還沒有資料夾時是空字串。 */
	public static function place(): string {
		$folder = (string) ( YSRemoteSettings::state()['google_folder'] ?? '' );
		return '' !== $folder ? hash( 'sha256', 'google|' . $folder ) : '';
	}

	public static function connect() {
		self::close();
		$token = YSGoogleAuth::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$known = (string) ( YSRemoteSettings::state()['google_folder'] ?? '' );
		if ( '' !== $known ) {
			$info = self::info( $known );
			if ( is_wp_error( $info ) ) {
				return $info;
			}
			if ( null !== $info ) {
				return true;
			}
		}
		$found = self::search( [ 'ys_site' => self::site(), 'ys_kind' => 'folder' ], '' );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$folder = $found[0]['id'] ?? '';
		if ( '' === $folder ) {
			$host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
			$reply = self::api(
				'POST',
				self::API . '?fields=id',
				(string) wp_json_encode(
					[
						'name'          => 'YS Admin Menu 備份 - ' . $host,
						'mimeType'      => 'application/vnd.google-apps.folder',
						'appProperties' => [ 'ys_site' => self::site(), 'ys_kind' => 'folder' ],
					]
				)
			);
			if ( is_wp_error( $reply ) ) {
				return $reply;
			}
			$folder = (string) ( $reply['data']['id'] ?? '' );
			if ( 200 !== $reply['code'] || '' === $folder ) {
				return self::problem( $reply, 'write' );
			}
		}
		YSRemoteSettings::set_state( [ 'google_folder' => $folder ] );
		return true;
	}

	public static function find( string $name ) {
		$found = self::named( $name );
		return is_wp_error( $found ) ? $found : ( $found[0]['id'] ?? null );
	}

	public static function put( string $local, string $name ) {
		$folder = (string) ( YSRemoteSettings::state()['google_folder'] ?? '' );
		$found  = self::named( $name );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		clearstatcache( true, $local );
		$size  = (int) filesize( $local );
		$old   = (string) ( $found[0]['id'] ?? '' );
		$reply = self::send_file( $local, $name, $size, $old, $folder );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		$id   = (string) ( $reply['id'] ?? '' );
		$same = '' !== $id && (int) ( $reply['size'] ?? -1 ) === $size && self::same_content( $local, $reply );
		return $same ? $id : YSRemoteErrors::make( 'mismatch' );
	}

	/**
	 * @return array<string,mixed>|\WP_Error Google 收完之後回的檔案資料。
	 */
	private static function send_file( string $local, string $name, int $size, string $old, string $folder ) {
		$type  = str_ends_with( $name, '.json' ) ? 'application/json' : ( str_ends_with( $name, '.csv' ) ? 'text/csv' : 'text/plain' );
		$about = [ 'name' => $name, 'mimeType' => $type, 'appProperties' => [ 'ys_site' => self::site(), 'ys_file' => md5( $name ) ] ];
		if ( '' === $old ) {
			$about['parents'] = [ $folder ];
		}
		$reply = self::api(
			'' === $old ? 'POST' : 'PATCH',
			self::UPLOAD . ( '' === $old ? '' : '/' . rawurlencode( $old ) ) . '?uploadType=resumable&fields=' . rawurlencode( self::FIELDS ),
			(string) wp_json_encode( $about ),
			[ 'X-Upload-Content-Type' => $type, 'X-Upload-Content-Length' => (string) $size ]
		);
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		$session = (string) ( $reply['headers']['location'] ?? '' );
		if ( 200 !== $reply['code'] || ! self::is_google( $session ) ) {
			return 200 === $reply['code'] ? YSRemoteErrors::make( 'bad_reply', [ self::LABEL ] ) : self::problem( $reply, 'write' );
		}

		$stream = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $stream ) {
			return YSRemoteErrors::make( 'temp_failed' );
		}
		$at      = 0;
		$resumes = 0;
		$result  = YSRemoteErrors::make( 'cut_off' );
		while ( $resumes <= self::RESUMES ) {
			fseek( $stream, $at );
			$body  = (string) stream_get_contents( $stream, self::CHUNK );
			$range = $size > 0 && '' !== $body ? 'bytes ' . $at . '-' . ( $at + strlen( $body ) - 1 ) . '/' . $size : 'bytes */' . $size;
			$reply = self::put_chunk( $session, $body, $range, $type );
			if ( is_wp_error( $reply ) || $reply['code'] >= 500 ) {
				// 斷線或 Google 暫時故障：等一下，問它收到哪裡，從那裡接著傳。
				++$resumes;
				sleep( min( 8, 2 ** ( $resumes - 1 ) ) );
				$result = is_wp_error( $reply ) ? $reply : YSRemoteErrors::make( 'server_busy', [ self::LABEL ] );
				$reply  = self::put_chunk( $session, '', 'bytes */' . $size, $type );
				if ( is_wp_error( $reply ) || $reply['code'] >= 500 ) {
					continue; // $at 不變，下一輪重送這一塊
				}
			}
			if ( 308 === $reply['code'] ) {
				$next = 1 === preg_match( '/^bytes=0-(\d+)$/D', trim( $reply['headers']['range'] ?? '' ), $m ) ? (int) $m[1] + 1 : 0;
				if ( $next <= $at ) {
					++$resumes; // 沒有前進也算一次，免得一直繞
				}
				$at = min( $next, $size );
				continue;
			}
			if ( 200 === $reply['code'] || 201 === $reply['code'] ) {
				$data   = json_decode( $reply['body'], true );
				$result = is_array( $data ) ? $data : YSRemoteErrors::make( 'bad_reply', [ self::LABEL ] );
			} else {
				$result = 404 === $reply['code'] || 410 === $reply['code'] ? YSRemoteErrors::make( 'cut_off' ) : self::problem( self::decode( $reply ), 'write' );
			}
			break;
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $result;
	}

	/** @return array{code:int,headers:array<string,string>,body:string}|\WP_Error */
	private static function put_chunk( string $session, string $body, string $range, string $type ) {
		return YSRemoteHttp::request(
			'PUT',
			$session,
			[ 'headers' => [ 'Content-Type' => $type, 'Content-Range' => $range ], 'body' => $body, 'timeout' => 120, 'label' => self::LABEL ]
		);
	}

	public static function get( string $remote, string $local ) {
		$reply = self::api( 'GET', self::API . '/' . rawurlencode( $remote ) . '?alt=media', '', [], $local );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		return 200 === $reply['code'] ? true : self::problem( $reply, 'read' );
	}

	public static function info( string $remote ) {
		$reply = self::api( 'GET', self::API . '/' . rawurlencode( $remote ) . '?fields=' . rawurlencode( self::FIELDS ) );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 404 === $reply['code'] || ( 200 === $reply['code'] && ! empty( $reply['data']['trashed'] ) ) ) {
			return null; // 店家丟進垃圾桶的，也當成不在了
		}
		if ( 200 !== $reply['code'] ) {
			return self::problem( $reply, 'read' );
		}
		return [
			'name' => (string) ( $reply['data']['name'] ?? '' ),
			'size' => (int) ( $reply['data']['size'] ?? -1 ),
			'tag'  => (string) ( $reply['data']['sha256Checksum'] ?? $reply['data']['md5Checksum'] ?? '' ),
		];
	}

	public static function delete( string $remote ) {
		$reply = self::api( 'DELETE', self::API . '/' . rawurlencode( $remote ) );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		return in_array( $reply['code'], [ 200, 204, 404 ], true ) ? true : self::problem( $reply, 'delete' );
	}

	public static function tidy( string $name, string $keep ): void {
		$found = self::named( $name );
		if ( is_wp_error( $found ) || count( $found ) < 2 || ! in_array( $keep, array_column( $found, 'id' ), true ) ) {
			return;
		}
		$mine = self::info( $keep );
		if ( ! is_array( $mine ) || '' === $mine['tag'] ) {
			return;
		}
		foreach ( $found as $file ) {
			// 內容也要一樣才收掉：同名但內容不同的，可能是還原資料庫之前那份完整的。
			if ( $file['id'] !== $keep && $file['name'] === $name && self::info( $file['id'] ) === $mine ) {
				self::delete( $file['id'] );
			}
		}
	}

	public static function close(): void {
		YSGoogleAuth::forget();
	}

	/** 這個網站的代號：同一個 Google 帳號連了兩個網站時，只認自己的檔案。 */
	private static function site(): string {
		return substr( hash( 'sha256', home_url( '/' ) ), 0, 32 );
	}

	/** @param array<string,mixed> $file */
	private static function same_content( string $local, array $file ): bool {
		foreach ( [ 'sha256' => 'sha256Checksum', 'md5' => 'md5Checksum' ] as $algo => $field ) {
			if ( is_string( $file[ $field ] ?? null ) && '' !== $file[ $field ] ) {
				return hash_equals( (string) hash_file( $algo, $local ), strtolower( $file[ $field ] ) );
			}
		}
		return false;
	}

	/** 備份資料夾裡，這個網站放的這個檔名的檔案，先放的在前面。 @return array<int,array{id:string,name:string}>|\WP_Error */
	private static function named( string $name ) {
		return self::search( [ 'ys_site' => self::site(), 'ys_file' => md5( $name ) ], (string) ( YSRemoteSettings::state()['google_folder'] ?? '' ) );
	}

	/**
	 * 找自己放的檔案（不含垃圾桶）。
	 *
	 * @param array<string,string> $marks 檔案上的記號，值只有英數字與底線。
	 * @return array<int,array{id:string,name:string}>|\WP_Error
	 */
	private static function search( array $marks, string $folder ) {
		$where = [ 'trashed = false' ];
		foreach ( $marks as $key => $value ) {
			$where[] = "appProperties has { key='" . $key . "' and value='" . $value . "' }";
		}
		if ( '' !== $folder ) {
			$where[] = "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $folder ) . "' in parents";
		}
		$query = [ 'q' => implode( ' and ', $where ), 'fields' => 'files(id,name)', 'orderBy' => 'createdTime', 'pageSize' => '20', 'spaces' => 'drive' ];
		$reply = self::api( 'GET', self::API . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 200 !== $reply['code'] || ! is_array( $reply['data']['files'] ?? null ) ) {
			return self::problem( $reply, 'read' );
		}
		$out = [];
		foreach ( $reply['data']['files'] as $file ) {
			if ( is_array( $file ) && is_string( $file['id'] ?? null ) ) {
				$out[] = [ 'id' => $file['id'], 'name' => (string) ( $file['name'] ?? '' ) ];
			}
		}
		return $out;
	}

	/** 上傳用的網址是 Google 給的，傳之前確認真的是 Google。 */
	private static function is_google( string $url ): bool {
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		return 'https' === ( $parts['scheme'] ?? '' ) && ( 'googleapis.com' === $host || str_ends_with( $host, '.googleapis.com' ) );
	}

	/**
	 * @param array<string,string> $headers
	 * @return array{code:int,headers:array<string,string>,body:string,data:array<string,mixed>}|\WP_Error
	 */
	private static function api( string $method, string $url, string $body = '', array $headers = [], string $file = '' ) {
		for ( $again = false; ; $again = true ) {
			$token = YSGoogleAuth::token( $again );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$reply = YSRemoteHttp::request(
				$method,
				$url,
				[
					'headers' => $headers + [ 'Authorization' => 'Bearer ' . $token ] + ( '' !== $body ? [ 'Content-Type' => 'application/json; charset=UTF-8' ] : [] ),
					'body'    => $body,
					'timeout' => '' !== $file ? 120 : 30,
					'file'    => $file,
					'tries'   => 3,
					'label'   => self::LABEL,
				]
			);
			if ( is_wp_error( $reply ) ) {
				return $reply;
			}
			if ( 401 !== $reply['code'] || $again ) {
				if ( '' !== $file && 200 !== $reply['code'] ) {
					$reply['body'] = (string) file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 錯誤說明寫在下載的檔案裡
				}
				return self::decode( $reply );
			}
		}
	}

	/**
	 * @param array{code:int,headers:array<string,string>,body:string} $reply
	 * @return array{code:int,headers:array<string,string>,body:string,data:array<string,mixed>}
	 */
	private static function decode( array $reply ): array {
		$data          = json_decode( $reply['body'], true );
		$reply['data'] = is_array( $data ) ? $data : [];
		return $reply;
	}

	/** @param array{code:int,headers:array<string,string>,body:string,data:array<string,mixed>} $reply */
	private static function problem( array $reply, string $doing ): \WP_Error {
		$reason = '';
		if ( is_array( $reply['data']['error'] ?? null ) ) {
			$reason = (string) ( $reply['data']['error']['errors'][0]['reason'] ?? $reply['data']['error']['status'] ?? '' );
		}
		$reason = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $reason );
		if ( in_array( $reason, [ 'storageQuotaExceeded', 'teamDriveFileLimitExceeded', 'numChildrenInNonRootLimitExceeded' ], true ) || 507 === $reply['code'] ) {
			return YSRemoteErrors::make( 'full', [ self::LABEL ] );
		}
		if ( 401 === $reply['code'] ) {
			return YSRemoteErrors::make( 'reconnect' );
		}
		if ( $reply['code'] >= 500 || 429 === $reply['code'] || in_array( $reason, [ 'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'sharingRateLimitExceeded' ], true ) ) {
			return YSRemoteErrors::make( 'server_busy', [ self::LABEL ] );
		}
		if ( 'accessNotConfigured' === $reason ) {
			return YSRemoteErrors::make( 'google_api' );
		}
		if ( 403 === $reply['code'] ) {
			$codes = [ 'delete' => 'no_delete', 'read' => 'no_read' ];
			return YSRemoteErrors::make( $codes[ $doing ] ?? 'google_scope', [], $reason );
		}
		return YSRemoteErrors::make( 'bad_reply', [ self::LABEL ], '' !== $reason ? $reason : 'HTTP ' . $reply['code'] );
	}
}
