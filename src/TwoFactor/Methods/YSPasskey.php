<?php
/**
 * 通行密鑰：指紋、臉部、裝置 PIN（v1.13.0）。
 *
 * - 綁網域（RP ID＝首頁網域去掉 www.）。換網域後舊的不能用，要重新登錄，所以清單會標出不屬於目前網域的。
 * - 一律要求裝置確認是本人（指紋、臉部、PIN）：不要求的話，撿到手機的人按一下就過了。
 * - 使用次數比上次小，代表可能有人複製了這支密鑰：拒絕並寫進操作歷史。
 * - 只核對簽章，不核對裝置廠牌（attestation 是 none）：這裡不限制能用哪些裝置，不需要多收一份裝置資料。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Methods
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Methods;

use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactor;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethod;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSchema;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;
use YangSheep\AdminMenu\Vendor\WebAuthn\WebAuthn;
use YangSheep\AdminMenu\Vendor\WebAuthn\WebAuthnException;

defined( 'ABSPATH' ) || exit;

final class YSPasskey implements YSTwoFactorMethod {

	/** 每個人最多幾支。 */
	public const MAX = 20;

	/** 一次挑戰有效多久（秒），跟第二步頁一樣長。 */
	private const TTL = 600;

	/** 裝置等多久（毫秒）。 */
	private const TIMEOUT = 120000;

	/** 瀏覽器回傳的整包最大多少：正常的不到 4 KB。 */
	private const MAX_INPUT = 65536;

	/** ES256 與 RS256：手機、電腦、實體金鑰都支援其中一種。 */
	private const ALGORITHMS = [ -7, -257 ];

	/** @var array<int,array<int,array<string,mixed>>> 這個請求查過的：使用者 => 密鑰。 */
	private static array $rows = [];

	public static function id(): string {
		return 'passkey';
	}

	public static function label(): string {
		return __( '通行密鑰', 'ys-admin-menu' );
	}

	public static function available(): bool {
		return '' === self::obstacle();
	}

	public static function unavailable_reason(): string {
		return match ( self::obstacle() ) {
			''        => '',
			'openssl' => __( '主機的 PHP 缺少 OpenSSL，不能用通行密鑰。', 'ys-admin-menu' ),
			'ip'      => __( '通行密鑰要有網域名稱，用 IP 位址開的網站不能用。', 'ys-admin-menu' ),
			'idn'     => __( '網站網址是中文網域時，請先在「設定 › 一般」改成 xn-- 開頭的寫法，才能用通行密鑰。', 'ys-admin-menu' ),
			'https'   => __( '網站網址要是 https 開頭，才能用通行密鑰。', 'ys-admin-menu' ),
			default   => __( 'WordPress 網址和網站網址是不同的網域，不能用通行密鑰。', 'ys-admin-menu' ),
		};
	}

	/** 不能用的原因（代號）；空的＝可以用。主檔載入時就會問，那時還不能翻譯。 */
	private static function obstacle(): string {
		$home = self::host( home_url() );
		$site = self::host( site_url() );
		if ( '' === $home || ! function_exists( 'openssl_verify' ) ) {
			return 'openssl';
		}
		if ( false !== filter_var( trim( $home, '[]' ), FILTER_VALIDATE_IP ) ) {
			return 'ip';
		}
		if ( 1 === preg_match( '/[^\x21-\x7e]/', $home ) ) {
			return 'idn';
		}
		$local = 'localhost' === $home || str_ends_with( $home, '.localhost' );
		if ( ! $local && 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			return 'https';
		}
		$rp_id = self::rp_id();
		if ( $site !== $rp_id && ! str_ends_with( $site, '.' . $rp_id ) ) {
			return 'domain';
		}
		return '';
	}

	public static function usable( int $user_id ): bool {
		return isset( YSTwoFactorUser::get( $user_id )['methods'][ self::id() ] ) && [] !== self::current_rows( $user_id );
	}

	public static function prepare( \WP_User $user, array $state ) {
		$rows = self::current_rows( (int) $user->ID );
		if ( [] === $rows || ! self::available() ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '這個帳號在這個網域沒有可以用的通行密鑰，請換一種方式。', 'ys-admin-menu' ) );
		}
		$challenge = self::random();
		return [
			'state'  => [ 'op' => 'get', 'c' => $challenge, 'exp' => time() + self::TTL ],
			'client' => [ 'options' => self::request_options( $challenge, $rows ) ],
		];
	}

	public static function check( \WP_User $user, array $state, array $input ) {
		$user_id = (int) $user->ID;
		$answer  = self::read_input( $input );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$challenge = self::live_challenge( $state, 'get' );
		if ( null === $challenge ) {
			return new \WP_Error( 'ys_2fa_expired', __( '等太久了，請再按一次「用通行密鑰驗證」。', 'ys-admin-menu' ) );
		}
		$row = self::find( $answer['id'] );
		// 別人的密鑰、舊網域的密鑰，跟不存在的一樣回答。
		if ( null === $row || (int) $row['user_id'] !== $user_id ) {
			return self::wrong();
		}
		return self::verify( $row, $answer, $challenge );
	}

	public static function enroll( \WP_User $user, array $state ) {
		$user_id = (int) $user->ID;
		if ( ! self::available() ) {
			return new \WP_Error( 'ys_2fa_unavailable', self::unavailable_reason() );
		}
		if ( ! YSTwoFactorSchema::is_ready() ) {
			return new \WP_Error( 'ys_2fa_unavailable', __( '通行密鑰現在不能設定（網站的資料表還沒建好），請先用其他方式。', 'ys-admin-menu' ) );
		}
		$rows = self::rows( $user_id );
		if ( count( $rows ) >= self::MAX ) {
			return new \WP_Error( 'ys_2fa_too_many', sprintf( /* translators: %d: number of passkeys */ __( '最多 %d 支通行密鑰，請先刪掉不用的。', 'ys-admin-menu' ), self::MAX ) );
		}
		$challenge = self::random();
		$name      = '' === (string) $user->user_email || YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::is( $user ), true ) ? (string) $user->user_login : (string) $user->user_email;
		return [
			'state'  => [ 'op' => 'create', 'c' => $challenge, 'exp' => time() + self::TTL ],
			'client' => [
				'options' => [
					'challenge'              => $challenge,
					'rp'                     => [ 'id' => self::rp_id(), 'name' => YSTwoFactorSettings::issuer() ],
					'user'                   => [ 'id' => self::handle( $user_id ), 'name' => $name, 'displayName' => '' !== (string) $user->display_name ? (string) $user->display_name : $name ],
					'pubKeyCredParams'       => array_map( static fn( int $alg ): array => [ 'type' => 'public-key', 'alg' => $alg ], self::ALGORITHMS ),
					'timeout'                => self::TIMEOUT,
					'excludeCredentials'     => self::descriptors( self::current_rows( $user_id ) ),
					'authenticatorSelection' => [ 'residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required' ],
					'attestation'            => 'none',
				],
			],
		];
	}

	public static function enroll_check( \WP_User $user, array $state, array $input ) {
		global $wpdb;
		$user_id = (int) $user->ID;
		$answer  = self::read_input( $input );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$challenge = self::live_challenge( $state, 'create' );
		if ( null === $challenge ) {
			return new \WP_Error( 'ys_2fa_expired', __( '等太久了，請再按一次「建立通行密鑰」。', 'ys-admin-menu' ) );
		}
		try {
			$data = self::library()->processCreate( $answer['clientDataJSON'], $answer['attestationObject'] ?? '', $challenge, true, true );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'ys_2fa_wrong', self::enroll_message( $e ) );
		}
		$raw_id = (string) $data->credentialId;
		if ( ! hash_equals( $answer['id'], $raw_id ) || strlen( $raw_id ) < 16 || strlen( $raw_id ) > 1023 ) {
			return new \WP_Error( 'ys_2fa_wrong', self::enroll_message() );
		}
		// 公鑰現在就要讀得起來（例如點不在曲線上）：存了一把驗不了的，本人以為設定好了，下次就登不進來。
		if ( false === openssl_pkey_get_public( (string) $data->credentialPublicKey ) ) {
			return new \WP_Error( 'ys_2fa_wrong', self::enroll_message() );
		}
		$duplicate = new \WP_Error( 'ys_2fa_duplicate', __( '這支通行密鑰已經登錄過了，不用再加一次。', 'ys-admin-menu' ) );
		if ( null !== self::find( $raw_id ) ) {
			return $duplicate;
		}
		$quiet = $wpdb->suppress_errors( true );
		$saved = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			YSTwoFactorSchema::tables()['passkeys'],
			[
				'user_id'       => $user_id,
				'cred_hash'     => hash( 'sha256', $raw_id ),
				'credential_id' => self::encode( $raw_id ),
				'public_key'    => (string) $data->credentialPublicKey,
				'sign_count'    => (int) $data->signatureCounter,
				'rp_id'         => self::rp_id(),
				'aaguid'        => bin2hex( (string) $data->AAGUID ),
				'transports'    => implode( ',', $answer['transports'] ),
				'synced'        => $data->isBackedUp ? 1 : 0,
				'name'          => self::clean_name( $input['name'] ?? '' ),
				'created_at'    => time(),
				'last_used_at'  => 0,
			],
			[ '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%d' ]
		);
		$wpdb->suppress_errors( $quiet );
		unset( self::$rows[ $user_id ] );
		if ( 1 !== $saved ) {
			// 同時送兩次時，後到的會撞到唯一索引。
			return null !== self::find( $raw_id ) ? $duplicate : new \WP_Error( 'ys_2fa_unavailable', __( '沒有存成功，請再試一次；還是不行的話，請先用其他方式。', 'ys-admin-menu' ) );
		}
		YSTwoFactorUser::set_method( $user_id, self::id(), true );
		return true;
	}

	/** 全部拿掉，包含舊網域的。隨機識別碼留著：之後重新登錄時，手機上會換掉舊的那一筆，不會多出一筆。 */
	public static function remove( int $user_id ): void {
		global $wpdb;
		if ( YSTwoFactorSchema::is_ready() ) {
			$quiet = $wpdb->suppress_errors( true );
			$wpdb->delete( YSTwoFactorSchema::tables()['passkeys'], [ 'user_id' => $user_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->suppress_errors( $quiet );
		}
		unset( self::$rows[ $user_id ] );
		YSTwoFactorUser::set_method( $user_id, self::id(), false );
	}

	/* ─────────────────────────── 清單 ─────────────────────────── */

	/**
	 * 這個人的通行密鑰，新的在前。
	 *
	 * @return array<int,array{id:int,name:string,created_at:int,last_used_at:int,synced:bool,current:bool}> current：屬於目前的網域。
	 */
	public static function all( int $user_id ): array {
		$out = [];
		foreach ( self::rows( $user_id ) as $row ) {
			$out[] = [
				'id'           => (int) $row['id'],
				'name'         => (string) $row['name'],
				'created_at'   => (int) $row['created_at'],
				'last_used_at' => (int) $row['last_used_at'],
				'synced'       => (bool) (int) $row['synced'],
				'current'      => self::rp_id() === (string) $row['rp_id'],
			];
		}
		return $out;
	}

	/** 刪掉自己的一支。目前網域的最後一支刪掉時，這種方式也一起拿掉，不會留下「設定過但不能用」的帳號。 */
	public static function remove_one( int $user_id, int $id ): bool {
		global $wpdb;
		if ( ! YSTwoFactorSchema::is_ready() ) {
			return false;
		}
		$quiet   = $wpdb->suppress_errors( true );
		$deleted = $wpdb->delete( YSTwoFactorSchema::tables()['passkeys'], [ 'id' => $id, 'user_id' => $user_id ], [ '%d', '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );
		unset( self::$rows[ $user_id ] );
		if ( 1 !== $deleted ) {
			return false;
		}
		if ( [] === self::current_rows( $user_id ) ) {
			self::remove( $user_id );
		}
		return true;
	}

	/** 列表頁先一次查好，之後每個人都不用再查。 @param int[] $user_ids */
	public static function prime( array $user_ids ): void {
		$user_ids = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ), array_keys( self::$rows ) ) );
		if ( [] === $user_ids ) {
			return;
		}
		self::$rows += array_fill_keys( $user_ids, [] );
		foreach ( self::query( 'user_id IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ') ORDER BY id DESC', $user_ids ) as $row ) {
			self::$rows[ (int) $row['user_id'] ][] = $row;
		}
	}

	/** 清掉這個請求記住的（測試用）。 */
	public static function reset(): void {
		self::$rows = [];
	}

	/* ─────────────────────────── 免密碼登入共用 ─────────────────────────── */

	/** 給瀏覽器的「請證明是你」選項。$rows 是空的：不指定哪一支，由使用者在裝置上選帳號。 */
	public static function request_options( string $challenge, array $rows = [] ): array {
		return [
			'challenge'        => $challenge,
			'rpId'             => self::rp_id(),
			'timeout'          => self::TIMEOUT,
			'userVerification' => 'required',
			'allowCredentials' => self::descriptors( $rows ),
		];
	}

	/**
	 * 免密碼登入：從回應裡的密鑰找到人，再核對。
	 *
	 * @param string $challenge 發給這個瀏覽器的挑戰（base64url）。呼叫的人確認過是自己發的、還沒過期、還沒用過。
	 * @return int|\WP_Error 使用者編號。
	 * @throws \RuntimeException 使用者資料讀不到、通行密鑰的資料表讀寫失敗：不是通行密鑰不對。
	 */
	public static function identify( string $challenge, string $passkey ) {
		$answer = self::read_input( [ 'passkey' => $passkey ] );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$row = self::find( $answer['id'], true );
		// 沒有指定哪一支時，裝置一定會帶識別碼；沒帶的不收。
		if ( null === $row || '' === $answer['userHandle'] ) {
			return new \WP_Error( 'ys_2fa_wrong', __( '這支通行密鑰沒有登錄在這個網站，請改用帳號密碼登入。', 'ys-admin-menu' ) );
		}
		$user = get_userdata( (int) $row['user_id'] );
		if ( $user instanceof \WP_User ) {
			YSTwoFactorUser::ensure_loaded( $user );
		}
		$result = self::verify( $row, $answer, (string) self::decode( $challenge ), true );
		return is_wp_error( $result ) ? $result : (int) $row['user_id'];
	}

	/** 32 bytes 亂數（base64url）。 */
	public static function random(): string {
		return self::encode( random_bytes( 32 ) );
	}

	public static function encode( string $binary ): string {
		return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- 瀏覽器的通行密鑰介面用這個格式
	}

	/** 解不開回 null。 @param mixed $text */
	public static function decode( $text ): ?string {
		if ( ! is_string( $text ) || 1 !== preg_match( '/^[A-Za-z0-9_-]*$/D', $text ) ) {
			return null;
		}
		$binary = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 同上
		return false === $binary ? null : $binary;
	}

	/** 首頁網域去掉 www.，有沒有 www 都能用同一支。 */
	public static function rp_id(): string {
		$host = self::host( home_url() );
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/** 只認這些來源：首頁與 WordPress 網址，各自加上有沒有 www 的寫法。 @return string[] */
	public static function origins(): array {
		$origins = [];
		foreach ( [ home_url(), site_url() ] as $url ) {
			$parts = wp_parse_url( $url );
			$host  = self::host( $url );
			if ( '' === $host || ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
				continue;
			}
			$scheme = strtolower( (string) $parts['scheme'] );
			$port   = (int) ( $parts['port'] ?? 0 );
			$tail   = 0 === $port || ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ? '' : ':' . $port;
			$bare   = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
			array_push( $origins, $scheme . '://' . $host . $tail, $scheme . '://' . $bare . $tail, $scheme . '://www.' . $bare . $tail );
		}
		$origins = array_values( array_unique( $origins ) );
		/**
		 * 可以用通行密鑰的來源（scheme://主機[:埠]，一字不差才算）。同一個網域底下另有子網域要用時加進來。
		 * 掛在這裡的程式出錯時，只認網站自己的。
		 *
		 * @param string[] $origins
		 */
		$filtered = YSTwoFactorTrouble::attempt( static fn() => apply_filters( 'ys_admin_menu_2fa_origins', $origins ), $origins );
		return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : [];
	}

	/* ─────────────────────────── 核對 ─────────────────────────── */

	/**
	 * @param array<string,mixed> $row    資料庫裡的那一支。
	 * @param array<string,mixed> $answer read_input() 的結果。
	 * @param bool                $strict 次數存不進去時丟例外，不說是通行密鑰不對。
	 * @return true|\WP_Error
	 * @throws \RuntimeException
	 */
	private static function verify( array $row, array $answer, string $challenge, bool $strict = false ) {
		global $wpdb;
		$user_id = (int) $row['user_id'];
		if ( '' === $challenge || self::rp_id() !== (string) $row['rp_id'] ) {
			return self::wrong();
		}
		$handle = (string) get_user_meta( $user_id, YSTwoFactorUser::META_HANDLE, true );
		if ( '' !== $answer['userHandle'] && ( '' === $handle || ! hash_equals( $handle, self::encode( $answer['userHandle'] ) ) ) ) {
			return self::wrong();
		}
		$old     = (int) $row['sign_count'];
		$library = self::library();
		try {
			$library->processGet( $answer['clientDataJSON'], $answer['authenticatorData'] ?? '', $answer['signature'] ?? '', (string) $row['public_key'], $challenge, $old, true, true );
		} catch ( WebAuthnException $e ) {
			if ( WebAuthnException::SIGNATURE_COUNTER === $e->getCode() ) {
				self::report_copy( $row );
				return self::copied();
			}
			return self::wrong();
		} catch ( \Throwable $e ) {
			return self::wrong();
		}
		$count   = (int) $library->getSignatureCounter();
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE ' . YSTwoFactorSchema::tables()['passkeys'] . ' SET sign_count = %d, last_used_at = %d WHERE id = %d AND sign_count = %d', $count, time(), (int) $row['id'], $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名是固定的
		unset( self::$rows[ $user_id ] );
		// 會計數的裝置：同一個回應同時送兩次時，後到的改不到。不計數的（次數一直是 0）靠挑戰只能用一次擋。
		if ( $count > 0 && 1 !== $updated ) {
			if ( $strict && false === $updated ) {
				throw new \RuntimeException( '通行密鑰的次數存不進去' );
			}
			return self::wrong();
		}
		return true;
	}

	/**
	 * 瀏覽器送回來的 JSON 拆開。
	 *
	 * @param array<string,mixed> $input
	 * @return array{id:string,clientDataJSON:string,userHandle:string,transports:string[],attestationObject?:string,authenticatorData?:string,signature?:string}|\WP_Error
	 */
	private static function read_input( array $input ) {
		$text = $input['passkey'] ?? '';
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return new \WP_Error( 'ys_2fa_empty', __( '沒有收到通行密鑰的結果，請再按一次按鈕。', 'ys-admin-menu' ) );
		}
		$data = strlen( $text ) <= self::MAX_INPUT ? json_decode( $text, true, 6 ) : null;
		$part = is_array( $data ) && is_array( $data['response'] ?? null ) ? $data['response'] : [];
		$id   = is_array( $data ) ? self::decode( $data['id'] ?? null ) : null;
		$json = self::decode( $part['clientDataJSON'] ?? null );
		if ( null === $id || '' === $id || null === $json || '' === $json ) {
			return self::wrong();
		}
		$out = [ 'id' => $id, 'clientDataJSON' => $json, 'userHandle' => '', 'transports' => [] ];
		foreach ( [ 'attestationObject', 'authenticatorData', 'signature', 'userHandle' ] as $key ) {
			if ( isset( $part[ $key ] ) ) {
				$value = self::decode( $part[ $key ] );
				if ( null === $value ) {
					return self::wrong();
				}
				$out[ $key ] = $value;
			}
		}
		if ( is_array( $part['transports'] ?? null ) ) {
			$out['transports'] = array_values( array_intersect( [ 'usb', 'nfc', 'ble', 'hybrid', 'internal', 'smart-card' ], $part['transports'] ) );
		}
		return $out;
	}

	/** 還沒過期的挑戰（二進位）；登錄和登入的不能互換。 */
	private static function live_challenge( array $state, string $op ): ?string {
		if ( $op !== ( $state['op'] ?? '' ) || time() >= (int) ( $state['exp'] ?? 0 ) ) {
			return null;
		}
		$challenge = self::decode( $state['c'] ?? null );
		return null !== $challenge && strlen( $challenge ) >= 16 ? $challenge : null;
	}

	private static function library(): WebAuthn {
		return new WebAuthn( self::rp_id(), self::origins() );
	}

	private static function wrong(): \WP_Error {
		return new \WP_Error( 'ys_2fa_wrong', __( '通行密鑰沒有通過，請再試一次，或換一種方式。', 'ys-admin-menu' ) );
	}

	private static function copied(): \WP_Error {
		return new \WP_Error( 'ys_2fa_wrong', __( '這支通行密鑰的使用紀錄對不起來，為了安全先不接受。請換一種方式，登入後把它刪掉再重新建立。', 'ys-admin-menu' ) );
	}

	private static function enroll_message( ?\Throwable $e = null ): string {
		if ( $e instanceof WebAuthnException && WebAuthnException::USER_VERIFICATED === $e->getCode() ) {
			return __( '這支裝置沒有確認是你本人（指紋、臉部或 PIN），請先在裝置上設定好再試。', 'ys-admin-menu' );
		}
		return __( '這支裝置沒有建立成功，請再試一次，或換一支裝置。', 'ys-admin-menu' );
	}

	private static function report_copy( array $row ): void {
		$user = get_userdata( (int) $row['user_id'] );
		if ( $user instanceof \WP_User ) {
			YSTwoFactor::log( '2fa_failed', $user, [ 'level' => 'warning', 'merge' => false, 'args' => [ 'method' => self::id(), 'reason' => 'counter', 'name' => (string) $row['name'] ] ] );
		}
	}

	/* ─────────────────────────── 資料 ─────────────────────────── */

	/** @return array<int,array<string,mixed>> */
	private static function rows( int $user_id ): array {
		self::prime( [ $user_id ] );
		return self::$rows[ $user_id ] ?? [];
	}

	/** 屬於目前網域的。 @return array<int,array<string,mixed>> */
	private static function current_rows( int $user_id ): array {
		$rp_id = self::rp_id();
		return array_values( array_filter( self::rows( $user_id ), static fn( array $row ): bool => $rp_id === (string) $row['rp_id'] ) );
	}

	/**
	 * @param bool $strict 讀取失敗時丟例外，不當成沒有這一支。
	 * @return null|array<string,mixed>
	 * @throws \RuntimeException
	 */
	private static function find( string $raw_id, bool $strict = false ): ?array {
		return self::query( 'cred_hash = %s', [ hash( 'sha256', $raw_id ) ], $strict )[0] ?? null;
	}

	/**
	 * 表不見時回空的，不印資料庫錯誤：這個人會變成「要用備援碼或重新確認身分」，不是整頁壞掉。
	 *
	 * @param array<int,int|string> $values
	 * @param bool                  $strict 讀取失敗時丟例外。
	 * @return array<int,array<string,mixed>>
	 * @throws \RuntimeException
	 */
	private static function query( string $where, array $values, bool $strict = false ): array {
		global $wpdb;
		if ( ! YSTwoFactorSchema::is_ready() ) {
			return [];
		}
		$quiet = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . YSTwoFactorSchema::tables()['passkeys'] . ' WHERE ' . $where, $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 條件是這個類別自己寫死的
		$wpdb->suppress_errors( $quiet );
		if ( $strict && '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( '通行密鑰讀不到' );
		}
		return is_array( $rows ) ? $rows : [];
	}

	/** @param array<int,array<string,mixed>> $rows */
	private static function descriptors( array $rows ): array {
		return array_map(
			static function ( array $row ): array {
				$out = [ 'type' => 'public-key', 'id' => (string) $row['credential_id'] ];
				if ( '' !== (string) $row['transports'] ) {
					$out['transports'] = explode( ',', (string) $row['transports'] );
				}
				return $out;
			},
			$rows
		);
	}

	/** 這個人的隨機識別碼（base64url），沒有就產生。同時兩個請求只有一個寫得進去，另一個用已經寫好的。 */
	private static function handle( int $user_id ): string {
		$handle = (string) get_user_meta( $user_id, YSTwoFactorUser::META_HANDLE, true );
		if ( '' === $handle ) {
			add_user_meta( $user_id, YSTwoFactorUser::META_HANDLE, self::random(), true );
			$handle = (string) get_user_meta( $user_id, YSTwoFactorUser::META_HANDLE, true );
		}
		return $handle;
	}

	private static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/** 沒取名就用裝置的種類，之後在清單裡才分得出來。 @param mixed $name */
	private static function clean_name( $name ): string {
		$name = is_string( $name ) ? sanitize_text_field( $name ) : '';
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 40 ) : substr( $name, 0, 40 );
		if ( '' !== $name ) {
			return $name;
		}
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 只拿來比對固定的字
		foreach ( [ 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => __( 'Android 手機', 'ys-admin-menu' ), 'Macintosh' => 'Mac', 'Windows' => __( 'Windows 電腦', 'ys-admin-menu' ), 'Linux' => __( 'Linux 電腦', 'ys-admin-menu' ) ] as $needle => $label ) {
			if ( str_contains( $agent, $needle ) ) {
				return $label;
			}
		}
		return self::label();
	}
}
