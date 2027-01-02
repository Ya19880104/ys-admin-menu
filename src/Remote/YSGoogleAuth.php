<?php
/**
 * Google 雲端硬碟的授權（v1.13.0）：在 Google 的頁面輸入代碼的那一種（OAuth 2.0 裝置流程）。
 *
 * - 只申請 drive.file：只碰得到這個功能自己放上去的檔案，看不到店家雲端硬碟裡的其他東西。
 * - 用戶端 ID 與密鑰由店家在自己的 Google 專案申請；授權與備份檔只在這個網站和 Google 之間傳，不經過別人的主機。
 * - 授權加密後才存。「解除連線」只刪這個網站自己存的，不叫 Google 撤銷：撤銷會讓同一個 Google 帳號的其他網站一起斷線。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSGoogleAuth {

	/** 等一下再試也不會好的錯誤：直接告訴店家，不換成「連不上」。 */
	private const SAY_AS_IS = [ 'site_blocks', 'clock_off' ];

	/** Google 說用戶端 ID 或密鑰不對、類型選錯、或已經被刪掉。 */
	private const BAD_CLIENT = [ 'invalid_client', 'unauthorized_client', 'deleted_client', 'disabled_client' ];

	public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

	private const DEVICE_URL = 'https://oauth2.googleapis.com/device/code';
	private const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	private const LABEL      = 'Google';

	/** 這個請求拿到的存取權杖（一小時有效，不存）。 */
	private static string $token = '';

	/** none 還沒連線／waiting 等店家輸入代碼／connected／lost 授權失效／unreadable 存著的解不開。 */
	public static function status(): string {
		if ( YSRemoteSettings::has_secret( 'google_refresh' ) ) {
			if ( null === YSRemoteSettings::secret( 'google_refresh' ) ) {
				return 'unreadable';
			}
			return empty( YSRemoteSettings::state()['google_lost'] ) ? 'connected' : 'lost';
		}
		return null !== self::waiting() ? 'waiting' : 'none';
	}

	/** 正在等店家輸入的代碼；沒有或過期回 null。 @return null|array{code:string,url:string,expires:int,interval:int} */
	public static function waiting(): ?array {
		$device = self::device();
		if ( null === $device || $device['expires'] <= time() ) {
			return null;
		}
		return [ 'code' => $device['user_code'], 'url' => $device['url'], 'expires' => $device['expires'], 'interval' => $device['interval'] ];
	}

	/** 按「連線」：向 Google 要一組代碼。原本已經連線的先留著，新的成功了才換掉。 @return true|\WP_Error */
	public static function start() {
		YSRemoteSettings::set_secrets( [ 'google_device' => null ] );
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$reply = self::post( self::DEVICE_URL, [ 'client_id' => $client['id'], 'scope' => self::SCOPE ] );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		$data = $reply['data'];
		$url  = (string) ( $data['verification_url'] ?? $data['verification_uri'] ?? '' );
		if ( 200 !== $reply['code'] || ! is_string( $data['device_code'] ?? null ) || ! is_string( $data['user_code'] ?? null ) || ! self::is_google_page( $url ) ) {
			if ( 'rate_limit_exceeded' === ( $data['error_code'] ?? $data['error'] ?? '' ) || 429 === $reply['code'] ) {
				return YSRemoteErrors::make( 'google_busy', [ '10' ] );
			}
			if ( in_array( $data['error'] ?? '', self::BAD_CLIENT, true ) ) {
				return YSRemoteErrors::make( 'google_client' );
			}
			$error = is_string( $data['error'] ?? null ) ? $data['error'] : '';
			return $reply['code'] >= 500 ? YSRemoteErrors::make( 'google_down' ) : YSRemoteErrors::make( 'google_odd', [], trim( $reply['code'] . ' ' . $error ) );
		}
		YSRemoteSettings::set_secrets(
			[
				'google_device' => (string) wp_json_encode(
					[
						'device_code' => $data['device_code'],
						'user_code'   => $data['user_code'],
						'url'         => $url,
						'expires'     => time() + max( 60, min( 3600, (int) ( $data['expires_in'] ?? 1800 ) ) ),
						'interval'    => max( 5, min( 60, (int) ( $data['interval'] ?? 5 ) ) ),
						'next'        => time(),
						'client'      => $client,
					]
				),
			]
		);
		return true;
	}

	/**
	 * 問 Google 店家輸入好了沒。照 Google 說的間隔問；問太快這裡直接回還沒好，不真的送出去。
	 *
	 * @return string|\WP_Error pending、connected；moved＝等 Google 回答的時候，別的分頁取消了或換了一組代碼。
	 */
	public static function poll() {
		$device = self::device();
		if ( null === $device ) {
			return 'connected' === self::status() ? 'connected' : YSRemoteErrors::make( 'google_none' ); // 存著的授權已經失效的，不算連好
		}
		// 代碼是用另一個用戶端 ID 要的（兩個分頁同時按連線）：拿到的授權配不上現在的 ID。
		if ( $device['expires'] <= time() || YSRemoteSettings::get()['google']['client'] !== $device['client']['id'] ) {
			YSRemoteSettings::set_secrets( [ 'google_device' => null ] );
			return YSRemoteErrors::make( 'google_expired' );
		}
		if ( time() < $device['next'] ) {
			return 'pending';
		}
		$reply = self::post(
			self::TOKEN_URL,
			[
				'client_id'     => $device['client']['id'],
				'client_secret' => $device['client']['secret'],
				'device_code'   => $device['device_code'],
				'grant_type'    => 'urn:ietf:params:oauth:grant-type:device_code',
			]
		);
		if ( is_wp_error( $reply ) ) {
			return in_array( $reply->get_error_code(), self::SAY_AS_IS, true ) ? $reply : 'pending'; // 一次連不上不算失敗，下一次再問
		}
		wp_cache_delete( YSRemoteSettings::OPTION_SECRET, 'options' );
		if ( ( self::device()['device_code'] ?? '' ) !== $device['device_code'] ) {
			return 'moved';
		}
		$data = $reply['data'];
		if ( 200 === $reply['code'] && is_string( $data['refresh_token'] ?? null ) && '' !== $data['refresh_token'] ) {
			YSRemoteSettings::set_secrets( [ 'google_device' => null ] );
			if ( ! in_array( self::SCOPE, explode( ' ', (string) ( $data['scope'] ?? '' ) ), true ) ) {
				return YSRemoteErrors::make( 'google_scope' );
			}
			self::accept( $data );
			return 'connected';
		}
		$error = is_string( $data['error'] ?? null ) ? $data['error'] : '';
		$often = 429 === $reply['code'] || in_array( $error, [ 'slow_down', 'rate_limit_exceeded' ], true );
		if ( 'authorization_pending' === $error || $often || $reply['code'] >= 500 ) {
			if ( $often ) {
				$device['interval'] += 5;
			}
			$device['next'] = time() + $device['interval'] - 1;
			YSRemoteSettings::set_secrets( [ 'google_device' => (string) wp_json_encode( $device ) ] );
			return 'pending';
		}
		YSRemoteSettings::set_secrets( [ 'google_device' => null ] );
		$codes = [
			'access_denied'         => 'google_denied',
			'expired_token'         => 'google_expired',
			'invalid_grant'         => 'google_expired',
			'admin_policy_enforced' => 'google_policy',
			'org_internal'          => 'google_internal',
		];
		if ( isset( $codes[ $error ] ) || in_array( $error, self::BAD_CLIENT, true ) ) {
			return YSRemoteErrors::make( $codes[ $error ] ?? 'google_client' );
		}
		return YSRemoteErrors::make( 'google_odd', [], trim( $reply['code'] . ' ' . $error ) );
	}

	/**
	 * 連線成功。可能換了另一個 Google 帳號，所以記著的資料夾重新找。
	 *
	 * @param array<string,mixed> $data
	 */
	private static function accept( #[\SensitiveParameter] array $data ): void {
		YSRemoteSettings::set_secrets( [ 'google_refresh' => (string) $data['refresh_token'] ] );
		YSRemoteSettings::set_state( [ 'google_lost' => null, 'google_folder' => null, 'google_since' => time() ] );
		self::$token = is_string( $data['access_token'] ?? null ) ? $data['access_token'] : '';
	}

	/** 解除連線：刪掉這個網站存的授權。用戶端 ID 與密鑰留著，下次不用重填；把 ID 清空再儲存就會一起刪掉。 */
	public static function disconnect(): void {
		self::$token = '';
		YSRemoteSettings::set_secrets( [ 'google_refresh' => null, 'google_device' => null ] );
		YSRemoteSettings::set_state( [ 'google_lost' => null, 'google_folder' => null, 'google_since' => null ] );
	}

	public static function cancel(): void {
		YSRemoteSettings::set_secrets( [ 'google_device' => null ] );
	}

	/** 用更新權杖換這一次用的存取權杖。 @return string|\WP_Error */
	public static function token( bool $fresh = false ) {
		if ( ! $fresh && '' !== self::$token ) {
			return self::$token;
		}
		self::$token = '';
		if ( ! YSRemoteSettings::has_secret( 'google_refresh' ) ) {
			return YSRemoteErrors::make( 'google_none' );
		}
		$refresh = YSRemoteSettings::secret( 'google_refresh' );
		if ( null === $refresh ) {
			return YSRemoteErrors::make( 'reconnect' );
		}
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$reply = self::refresh( $client, $refresh );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		if ( 200 === $reply['code'] && is_string( $reply['data']['access_token'] ?? null ) ) {
			self::$token = $reply['data']['access_token'];
			if ( is_string( $reply['data']['refresh_token'] ?? null ) && '' !== $reply['data']['refresh_token'] ) {
				YSRemoteSettings::set_secrets( [ 'google_refresh' => $reply['data']['refresh_token'] ] );
			}
			YSRemoteSettings::set_state( [ 'google_lost' => null ] );
			return self::$token;
		}
		$error = (string) ( $reply['data']['error'] ?? '' );
		if ( 'invalid_grant' === $error || in_array( $error, self::BAD_CLIENT, true ) ) {
			$why = 'invalid_grant' === $error ? 'reconnect' : 'google_client';
			YSRemoteSettings::set_state( [ 'google_lost' => $why ] ); // 記原因：之後每一次都說同一個
			return YSRemoteErrors::make( $why );
		}
		if ( in_array( $error, [ 'admin_policy_enforced', 'org_internal' ], true ) ) {
			return YSRemoteErrors::make( 'org_internal' === $error ? 'google_internal' : 'google_policy' );
		}
		return YSRemoteErrors::make( 'server_busy', [ self::LABEL ] );
	}

	/** Google 說過用戶端 ID 或密鑰不對，之後還沒有問成功過。 */
	public static function is_client_refused(): bool {
		return 'lost' === self::status() && 'google_client' === ( YSRemoteSettings::state()['google_lost'] ?? '' );
	}

	/**
	 * 要上傳之前：上次 Google 說用戶端 ID 或密鑰不對的，再問一次。店家可能已經換好，只是存的那一刻 Google 正在忙，沒有問到。
	 *
	 * @return null|\WP_Error 好了、或本來就不用問是 null。
	 */
	public static function recheck(): ?\WP_Error {
		if ( ! self::is_client_refused() ) {
			return null;
		}
		$token = self::token( true );
		return is_wp_error( $token ) ? $token : null;
	}

	/** 忘掉這個請求記住的存取權杖。 */
	public static function forget(): void {
		self::$token = '';
	}

	/** 不能出現在任何文字裡的。 @return string[] */
	public static function secrets(): array {
		return array_filter( [ self::$token, (string) YSRemoteSettings::secret( 'google_refresh' ), (string) YSRemoteSettings::secret( 'google_client_secret' ) ] );
	}

	/**
	 * @param array{id:string,secret:string} $client
	 * @return array{code:int,data:array<string,mixed>}|\WP_Error
	 */
	private static function refresh( #[\SensitiveParameter] array $client, #[\SensitiveParameter] string $refresh ) {
		return self::post(
			self::TOKEN_URL,
			[ 'client_id' => $client['id'], 'client_secret' => $client['secret'], 'refresh_token' => $refresh, 'grant_type' => 'refresh_token' ],
			3
		);
	}

	/** @return null|array{device_code:string,user_code:string,url:string,expires:int,interval:int,next:int,client:array{id:string,secret:string}} */
	private static function device(): ?array {
		$data = json_decode( (string) YSRemoteSettings::secret( 'google_device' ), true );
		if ( ! is_array( $data ) || ! is_string( $data['device_code'] ?? null ) || ! is_string( $data['client']['id'] ?? null ) ) {
			return null;
		}
		return $data;
	}

	/** 店家填的用戶端 ID 與密鑰。 @return array{id:string,secret:string}|\WP_Error */
	private static function client() {
		$id = YSRemoteSettings::get()['google']['client'];
		if ( '' === $id || ! YSRemoteSettings::has_secret( 'google_client_secret' ) ) {
			return YSRemoteErrors::make( 'google_client_none' );
		}
		$secret = YSRemoteSettings::secret( 'google_client_secret' );
		return null === $secret ? YSRemoteErrors::make( 'google_unreadable' ) : [ 'id' => $id, 'secret' => $secret ];
	}

	/** 給店家開的頁面一定要是 Google 的。 */
	private static function is_google_page( string $url ): bool {
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		return 'https' === ( $parts['scheme'] ?? '' ) && ( 'google.com' === $host || str_ends_with( $host, '.google.com' ) );
	}

	/**
	 * @param array<string,string> $fields
	 * @return array{code:int,data:array<string,mixed>}|\WP_Error
	 */
	private static function post( string $url, #[\SensitiveParameter] array $fields, int $tries = 1 ) {
		$reply = YSRemoteHttp::request(
			'POST',
			$url,
			[
				'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'    => http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 ),
				'timeout' => 20,
				'tries'   => $tries,
				'label'   => self::LABEL,
			]
		);
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		$data = json_decode( $reply['body'], true );
		return [ 'code' => $reply['code'], 'data' => is_array( $data ) ? $data : [] ];
	}
}
