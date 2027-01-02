<?php
/**
 * v1.15.0：換掉登入網址之後，確認登入頁真的打得開。
 *
 * 帶一次性的通行碼打開登入頁，由本外掛回一個算出來的標頭，才知道看到的是現在這一頁，不是快取的舊頁。
 * 通行碼不對時什麼都不送，頁面照常，沒登入的人問不出任何事。通行碼不寫進任何紀錄，資料庫只存它的 sha256。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\Login\YSLoginUrl;

defined( 'ABSPATH' ) || exit;

final class YSLoginCheck {

	public const QUERY_ARG = 'ys_takeover_check';

	public const HEADER = 'X-YS-Takeover';

	/** 通行碼有效幾秒。 */
	public const LIFETIME = 600;

	/** 登入頁現在的網址：有自訂登入網址用它，沒有就是 wp-login.php。 */
	public static function login_url(): string {
		$own = YSLoginUrl::effective()['slug'];
		return '' === $own ? site_url( 'wp-login.php', 'login' ) : YSLoginUrl::login_url( 'login', $own );
	}

	/** 發一個通行碼。資料庫只存 key 的 sha256（由 YSTakeover 存）。 @return array{url:string,key:string} */
	public static function issue(): array {
		$key = bin2hex( random_bytes( 16 ) );
		return [ 'url' => self::url_for( $key ), 'key' => $key ];
	}

	/** 帶著這個通行碼的登入頁。沒用固定網址時登入頁是 /?代稱，後面要接 &。 */
	public static function url_for( string $key ): string {
		$url = self::login_url();
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . self::QUERY_ARG . '=' . $key;
	}

	/** login_init：網址上的通行碼對得上才送標頭。 */
	public static function answer(): void {
		$key = isset( $_GET[ self::QUERY_ARG ] ) ? wp_unslash( $_GET[ self::QUERY_ARG ] ) : ''; // phpcs:ignore WordPress.Security -- 格式在下一行就驗，只拿來比雜湊。
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $key ) || headers_sent() ) {
			return;
		}
		$sum = hash( 'sha256', $key );
		foreach ( YSTakeoverState::get()['jobs'] ?? [] as $row ) {
			$stored = (string) ( $row['check'] ?? '' );
			if ( '' !== $stored && hash_equals( $stored, $sum ) && time() - (int) ( $row['check_at'] ?? 0 ) <= self::LIFETIME ) {
				header( self::HEADER . ': ' . self::proof( $key ) );
				return;
			}
		}
	}

	/**
	 * 管理員的瀏覽器在背景打開的結果。標頭由這裡重算，不信瀏覽器說的「成功」。
	 *
	 * @param array<string,mixed> $report {key:string,status:int,form:bool,proof:string}
	 * @param string              $stored 記錄裡那個通行碼的 sha256。
	 * @return string ok、failed、unknown。
	 */
	public static function from_browser( array $report, string $stored ): string {
		$key = is_string( $report['key'] ?? null ) ? $report['key'] : '';
		if ( '' === $stored || ! hash_equals( $stored, hash( 'sha256', $key ) ) ) {
			return 'unknown';
		}
		return self::judge( (int) ( $report['status'] ?? 0 ), true === ( $report['form'] ?? false ), is_string( $report['proof'] ?? null ) ? $report['proof'] : '', $key );
	}

	/** 網站自己打開一次。連不到是 unknown，不算失敗。 @return string ok、failed、unknown。 */
	public static function from_server( string $url, string $key ): string {
		[ $status, $body, $proof ] = self::fetch( $url );
		$result                    = self::judge( $status, false !== strpos( $body, 'id="loginform"' ), $proof, $key );
		if ( 'failed' === $result && 200 !== self::fetch( includes_url( 'js/jquery/jquery.min.js' ) )[0] ) {
			return 'unknown'; // 主機從裡面連到的不是這個網站，不能當成登入頁壞了。
		}
		return $result;
	}

	/** 404、500、或打得開但沒有登入表單才算失敗；連不到、被防火牆攔、轉址、快取都是沒辦法判斷。 */
	private static function judge( int $status, bool $form, string $proof, string $key ): string {
		if ( 200 === $status ) {
			if ( ! $form ) {
				return 'failed';
			}
			return hash_equals( self::proof( $key ), $proof ) ? 'ok' : 'unknown';
		}
		return 404 === $status || 410 === $status || ( $status >= 500 && 503 !== $status ) ? 'failed' : 'unknown';
	}

	private static function proof( string $key ): string {
		return hash_hmac( 'sha256', 'login', $key );
	}

	/** @return array{0:int,1:string,2:string} 狀態碼（連不到是 0）、內容、標頭。 */
	private static function fetch( string $url ): array {
		$answer = wp_remote_get(
			$url,
			[
				'timeout'     => 15,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // 連自己：憑證可能只對外有效。
				'headers'     => [ 'Cache-Control' => 'no-cache' ],
			]
		);
		if ( is_wp_error( $answer ) ) {
			return [ 0, '', '' ];
		}
		$proof = wp_remote_retrieve_header( $answer, self::HEADER );
		return [ (int) wp_remote_retrieve_response_code( $answer ), (string) wp_remote_retrieve_body( $answer ), is_string( $proof ) ? $proof : '' ];
	}
}
