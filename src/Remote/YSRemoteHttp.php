<?php
/**
 * 遠端備份的 HTTP 連線（v1.13.0）：S3 與 Google 共用。走 WordPress 自己的 wp_remote_request。
 *
 * - 不跟轉址：備份的目的地不應該轉址，跟過去等於讓對方決定網站要連到哪裡。
 * - 可以指定只連哪幾個 IP（YSRemoteHost 檢查過的），cURL 不會再查一次名稱。
 * - 一定檢查對方的憑證，站上關掉檢查也一樣：這裡送的是金鑰。
 * - 不送網站網址：WordPress 預設的瀏覽器字串會帶上網站網址，這裡換掉。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSRemoteHttp {

	/** 回應內容最多收多少（下載到檔案的不算）。 */
	private const BODY_MAX = 1048576;

	/** 對方暫時忙或斷線時，再試一次前等幾秒。 */
	private const RETRY_WAIT = 1;

	/**
	 * 固定 IP 要 cURL 才做得到；沒有就不能連店家自己填的主機。
	 * cURL 沒有加密功能時，WordPress 連 https 會改走別的方式，一樣固定不了，也當成沒有。
	 */
	public static function can_pin(): bool {
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return false;
		}
		$version = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version -- 只看有沒有加密功能
		return 0 !== ( (int) ( $version['features'] ?? 0 ) & CURL_VERSION_SSL );
	}

	/**
	 * @param array{headers?:array<string,string>,body?:string,timeout?:int,ips?:string[],file?:string,tries?:int,label?:string} $args
	 *        ips：只准連這幾個 IP；file：回應存到這個檔案；tries：對方忙或斷線時最多試幾次；label：錯誤說明裡用的名稱。
	 * @return array{code:int,headers:array<string,string>,body:string}|\WP_Error 只要對方有回應就不是 WP_Error（主機時間跟對方差太多時例外）。
	 */
	public static function request( string $method, string $url, #[\SensitiveParameter] array $args = [] ) {
		$tries = max( 1, (int) ( $args['tries'] ?? 1 ) );
		for ( $i = 1; ; $i++ ) {
			$reply = self::once( $method, $url, $args );
			$again = is_wp_error( $reply )
				? in_array( $reply->get_error_code(), [ 'cut_off', 'connect_failed' ], true )
				: ( $reply['code'] >= 500 && 507 !== $reply['code'] ); // 507＝空間不足，再試也一樣
			if ( ! $again || $i >= $tries ) {
				return $reply;
			}
			sleep( self::RETRY_WAIT * $i );
		}
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array{code:int,headers:array<string,string>,body:string}|\WP_Error
	 */
	private static function once( string $method, string $url, #[\SensitiveParameter] array $args ) {
		$parts = wp_parse_url( $url );
		$host  = (string) ( $parts['host'] ?? '' );
		$label = (string) ( $args['label'] ?? $host );
		$send  = [
			'method'             => $method,
			'timeout'            => (int) ( $args['timeout'] ?? 30 ),
			'redirection'        => 0,
			'httpversion'        => '1.1',
			'user-agent'         => 'YS-Admin-Menu/' . ( defined( 'YS_ADMIN_MENU_VERSION' ) ? YS_ADMIN_MENU_VERSION : '1' ),
			'headers'            => (array) ( $args['headers'] ?? [] ) + [ 'Accept-Encoding' => 'identity' ],
			'body'               => (string) ( $args['body'] ?? '' ),
			'sslverify'          => true,
			'decompress'         => false,
			'reject_unsafe_urls' => false, // 自己檢查過 IP 了；WordPress 的檢查會再查一次名稱，也擋掉 80、443、8080 以外的連接埠
		];
		if ( '' !== (string) ( $args['file'] ?? '' ) ) {
			$send['stream']   = true;
			$send['filename'] = (string) $args['file'];
		} else {
			$send['limit_response_size'] = self::BODY_MAX;
		}

		$pin = null;
		if ( ! empty( $args['ips'] ) ) {
			$port = (int) ( $parts['port'] ?? ( 'http' === ( $parts['scheme'] ?? '' ) ? 80 : 443 ) );
			$pin  = self::pin( $host, $port, (array) $args['ips'], $url );
			add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );
		}
		$check = self::check_certificate( $url );
		add_filter( 'http_request_args', $check, PHP_INT_MAX, 2 );
		add_filter( 'https_ssl_verify', $check, PHP_INT_MAX, 2 );
		try {
			$reply = wp_remote_request( $url, $send );
		} finally {
			remove_filter( 'http_request_args', $check, PHP_INT_MAX );
			remove_filter( 'https_ssl_verify', $check, PHP_INT_MAX );
			if ( null !== $pin ) {
				remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
			}
		}
		if ( is_wp_error( $reply ) ) {
			return self::transport_error( $reply, $label );
		}
		$headers = [];
		foreach ( wp_remote_retrieve_headers( $reply ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) end( $value ) : (string) $value;
		}
		$off = YSRemoteClock::hours_off( $headers['date'] ?? '', time() );
		if ( $off > 0 ) { // 時間不準時，哪一天到期、哪一天還沒過完都會算錯
			/* translators: %d: number of days or hours */
			return YSRemoteErrors::make( 'clock_off', [ $off >= 48 ? sprintf( __( '%d 天', 'ys-admin-menu' ), intdiv( $off, 24 ) ) : sprintf( __( '%d 小時', 'ys-admin-menu' ), $off ) ] );
		}
		return [
			'code'    => (int) wp_remote_retrieve_response_code( $reply ),
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $reply ),
		];
	}

	/**
	 * 讓 cURL 直接用檢查過的 IP，不再查名稱。只對這一個網址有效，其他外掛同時發的請求不受影響。
	 *
	 * @param string[] $ips
	 */
	private static function pin( string $host, int $port, array $ips, string $url ): \Closure {
		return static function ( $handle, $args, $target ) use ( $host, $port, $ips, $url ): void {
			if ( $target !== $url ) {
				return;
			}
			// 一次給好幾個 IP 要 cURL 7.59 以上；舊版只給第一個。
			$version = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version -- 只能在 cURL 的設定裡固定 IP
			$many    = (int) ( $version['version_number'] ?? 0 ) >= 0x073B00;
			$list    = array_map(
				static function ( string $ip ): string {
					return str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip;
				},
				$many ? $ips : array_slice( $ips, 0, 1 )
			);
			curl_setopt( $handle, CURLOPT_RESOLVE, [ $host . ':' . $port . ':' . implode( ',', $list ) ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};
	}

	/**
	 * 站上常有「關掉憑證檢查」的程式片段，會讓全站的請求都不檢查。只把這一個網址改回要檢查。
	 * http_request_args 收到的是整組參數；https_ssl_verify 收到的是憑證檔的位置，false＝不檢查。
	 */
	private static function check_certificate( string $url ): \Closure {
		return static function ( $value, $target = '' ) use ( $url ) {
			if ( $target !== $url ) {
				return $value;
			}
			if ( is_array( $value ) ) {
				return [ 'sslverify' => true ] + $value;
			}
			return is_string( $value ) && '' !== $value ? $value : ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		};
	}

	/** 連線本身失敗的原因。原文可能帶完整網址，所以只看代碼，不顯示原文。 */
	private static function transport_error( \WP_Error $error, string $label ): \WP_Error {
		$text = $error->get_error_message();
		if ( 'http_request_not_executed' === $error->get_error_code() ) {
			return YSRemoteErrors::make( 'site_blocks', [ $label ] );
		}
		$number = 1 === preg_match( '/cURL error (\d+)/', $text, $m ) ? (int) $m[1] : 0;
		if ( 0 === $number && 1 === preg_match( '/not writable/i', $text ) ) {
			return YSRemoteErrors::make( 'temp_failed' ); // 下載要存到暫存檔，暫存資料夾不能寫
		}
		switch ( $number ) {
			case 5:
			case 6:
				return YSRemoteErrors::make( 'host_not_found', [ $label ] );
			case 23:
				return YSRemoteErrors::make( 'temp_failed' );
			case 28:
				return YSRemoteErrors::make( 'timeout', [ $label ] );
			case 35:
			case 51:
			case 53:
			case 54:
			case 58:
			case 59:
			case 60:
			case 66:
			case 77:
			case 80:
			case 83:
			case 90:
			case 91:
				return YSRemoteErrors::make( 'tls_failed', [ $label ] );
			case 18:
			case 52:
			case 55:
			case 56:
			case 92:
				return YSRemoteErrors::make( 'cut_off' );
		}
		return YSRemoteErrors::make( 1 === preg_match( '/timed? ?out/i', $text ) ? 'timeout' : 'connect_failed', [ $label ] );
	}
}
