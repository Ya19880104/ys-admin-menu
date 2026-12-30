<?php
/**
 * 一次進行中的第二步（v1.13.0）：密碼對了、還沒通過第二步的這段時間，伺服器記著是誰、原本要去哪裡。
 *
 * - 分成編號與秘密兩半。編號可以給前端；秘密放在 HttpOnly cookie，資料庫只存它的雜湊。兩邊對得上才有效。
 *   換權杖的登入（前端可能在別的網域，沒有 cookie）把兩半接成一串交給前端。
 * - 10 分鐘有效、最多錯 5 次、只能用一次；期間改過密碼就失效。
 * - 資料表讀不到時改用 WordPress 內建的暫存，不可以因此放行。
 * - 內容（要去哪裡、寄出的驗證碼雜湊、還沒存檔的秘鑰）加密後才存。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSSecretBox;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorChallenge {

	/** 有效時間（秒）。 */
	public const TTL = 600;

	/** 確認過身分、正在設定的人有比較多時間（秒）：要裝 App、找手機。每完成一步重新算，最多到 SETUP_MAX。 */
	public const SETUP_TTL = 1800;
	public const SETUP_MAX = 7200;

	/** 最多錯幾次。 */
	public const MAX_ATTEMPTS = 5;

	private const PURPOSES = [ 'login', 'session', 'setup', 'confirm' ];

	private const TRANSIENT = 'ys_am_2fa_c_';

	/** 目前這個瀏覽器的那一次；同一個請求只讀一次資料庫。 */
	private static ?self $current = null;
	private static string $current_cookie = '';

	private string $selector;
	private string $secret;

	/** @var array<string,mixed> 資料列（data 已經解開放在 $data）。 */
	private array $row;

	/** @var array<string,mixed> */
	private array $data;

	/** 存在哪裡：table／transient。 */
	private string $store;

	/** @param array<string,mixed> $row @param array<string,mixed> $data */
	private function __construct( string $selector, #[\SensitiveParameter] string $secret, array $row, array $data, string $store ) {
		$this->selector = $selector;
		$this->secret   = $secret;
		$this->row      = $row;
		$this->data     = $data;
		$this->store    = $store;
	}

	/**
	 * 開始一次。同一個瀏覽器原本那一次作廢。
	 *
	 * @param array{purpose?:string,transport?:string,channel?:string,context?:array<string,mixed>,redirect_to?:string,cancel_to?:string,remember?:bool,interim?:bool,shell?:string,next?:string,pending?:bool} $args
	 *        purpose：login 登入、session 已登入補驗、setup 確認身分後設定、confirm 改設定前再確認一次。
	 *        transport：cookie／token。context：YS CART 交下來的資料，原樣保存、原樣交回。
	 *        redirect_to：通過之後去哪裡（已經驗過是同站）。cancel_to：按取消回哪裡。shell：login（wp-login.php）／front（前台）。
	 *        next：setup 做完之後是 login（發登入狀態）還是 session（補標記）。pending：登入被打斷，下一次換頁要帶去第二步頁。
	 *        of：補驗的是哪一把登入狀態（雜湊）。
	 * @return null|self 存不進去（資料庫與暫存都不能用）時是 null，呼叫的人要擋下登入，不可以放行。
	 */
	public static function start( \WP_User $user, array $args ): ?self {
		$user_id   = (int) $user->ID;
		$check     = self::pass_check( $user_id );
		$transport = 'token' === ( $args['transport'] ?? '' ) ? 'token' : 'cookie';
		if ( '' === $check || ( 'cookie' === $transport && headers_sent() ) ) {
			return null;
		}
		if ( 'cookie' === $transport ) {
			$old = self::from_cookie();
			if ( null !== $old ) {
				$old->consume();
			}
		}

		$now  = time();
		$data = [
			'channel'     => (string) ( $args['channel'] ?? 'password' ),
			'context'     => is_array( $args['context'] ?? null ) ? $args['context'] : [],
			'redirect_to' => (string) ( $args['redirect_to'] ?? '' ),
			'cancel_to'   => (string) ( $args['cancel_to'] ?? '' ),
			'remember'    => ! empty( $args['remember'] ),
			'interim'     => ! empty( $args['interim'] ),
			'customize'   => ! empty( $args['customize'] ),
			'shell'       => 'login' === ( $args['shell'] ?? '' ) ? 'login' : 'front',
			'next'        => 'session' === ( $args['next'] ?? '' ) ? 'session' : 'login',
			'pending'     => ! empty( $args['pending'] ),
			'of'          => (string) ( $args['of'] ?? '' ),
		];
		try {
			$selector = bin2hex( random_bytes( 16 ) );
			$secret   = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		$sealed = self::seal( $selector, $data );
		if ( null === $sealed ) {
			return null;
		}
		$row = [
			'selector'    => $selector,
			'secret_hash' => hash( 'sha256', $secret ),
			'user_id'     => $user_id,
			'purpose'     => in_array( $args['purpose'] ?? '', self::PURPOSES, true ) ? (string) $args['purpose'] : 'login',
			'transport'   => $transport,
			'attempts'    => 0,
			'pass_check'  => $check,
			'created_at'  => $now,
			'expires_at'  => $now + self::TTL,
			'data'        => $sealed,
		];
		$store = self::insert( $row );
		if ( '' === $store ) {
			return null;
		}
		$self = new self( $selector, $secret, $row, $data, $store );
		if ( 'cookie' === $transport ) {
			$self->send_cookie();
			self::$current        = $self;
			self::$current_cookie = $selector . '.' . $secret;
		}
		return $self;
	}

	/** 目前這個瀏覽器進行中的那一次；沒有、過期、改過密碼都是 null。 */
	public static function from_cookie(): ?self {
		$value = YSTwoFactorRequest::cookie( self::cookie_name() );
		if ( $value !== self::$current_cookie ) {
			self::$current_cookie = $value;
			$found                = self::from_pair( $value );
			self::$current        = null !== $found && 'cookie' === $found->row['transport'] ? $found : null;
		}
		return self::$current;
	}

	/** 前端交回來的字串：cookie 型的是編號（還要跟 cookie 對得上），token 型的是整串。 */
	public static function from_public( #[\SensitiveParameter] string $value ): ?self {
		if ( str_contains( $value, '.' ) ) {
			$found = self::from_pair( $value );
			return null !== $found && 'token' === $found->row['transport'] ? $found : null;
		}
		$current = self::from_cookie();
		return null !== $current && hash_equals( $current->selector, $value ) ? $current : null;
	}

	/** 有沒有帶著挑戰的 cookie（不查資料庫）。 */
	public static function has_cookie(): bool {
		return '' !== YSTwoFactorRequest::cookie( self::cookie_name() );
	}

	/** 重新讀一次：拿到鎖之後、核對之前用，前一個請求可能剛用掉它或把次數用完。 */
	public function fresh(): ?self {
		$found = self::load( $this->selector, $this->secret );
		if ( self::$current === $this ) {
			self::$current = $found;
		}
		return $found;
	}

	public function user(): ?\WP_User {
		$user = get_userdata( (int) $this->row['user_id'] );
		return $user instanceof \WP_User ? $user : null;
	}

	public function purpose(): string {
		return (string) $this->row['purpose'];
	}

	public function transport(): string {
		return (string) $this->row['transport'];
	}

	/** 還有幾秒。 */
	public function expires_in(): int {
		return max( 0, (int) $this->row['expires_at'] - time() );
	}

	/** 給前端的字串。 */
	public function public_id(): string {
		return 'token' === $this->row['transport'] ? $this->selector . '.' . $this->secret : $this->selector;
	}

	/** @param mixed $fallback @return mixed */
	public function get( string $key, $fallback = null ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $fallback;
	}

	/** 存回進行中的狀態（例如寄出的驗證碼雜湊）。 @param array<string,mixed> $values */
	public function set( array $values ): void {
		$this->data = array_merge( $this->data, $values );
		$sealed     = self::seal( $this->selector, $this->data );
		if ( null !== $sealed ) {
			$this->save( [ 'data' => $sealed ] );
		}
	}

	/** 從現在起再給一段時間（正在設定的人）。 */
	public function extend( int $seconds ): void {
		$this->save( [ 'expires_at' => max( (int) $this->row['expires_at'], min( time() + $seconds, (int) $this->row['created_at'] + self::SETUP_MAX ) ) ] );
		if ( 'cookie' === $this->row['transport'] ) {
			$this->send_cookie();
		}
	}

	/** 表單防偽代碼（綁這一次挑戰，不靠登入狀態）。 */
	public function csrf(): string {
		return hash_hmac( 'sha256', 'ys2fa-form', $this->secret );
	}

	public function csrf_ok( #[\SensitiveParameter] string $value ): bool {
		return hash_equals( $this->csrf(), $value );
	}

	/** 記一次錯誤。 @return int 還剩幾次；0＝這次作廢，要從密碼重來。 */
	public function fail(): int {
		global $wpdb;
		if ( 'table' === $this->store ) {
			$table = YSTwoFactorSchema::tables()['challenges'];
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET attempts = attempts + 1 WHERE selector = %s", $this->selector ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT attempts FROM {$table} WHERE selector = %s", $this->selector ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
			// 讀不到（資料庫剛好出錯、或已經被別的請求用掉）就當作次數用完，不可以當成沒錯過。
			$this->row['attempts'] = null === $count ? self::MAX_ATTEMPTS : (int) $count;
		} else {
			$this->save( [ 'attempts' => (int) $this->row['attempts'] + 1 ] );
		}
		$left = max( 0, self::MAX_ATTEMPTS - (int) $this->row['attempts'] );
		if ( 0 === $left ) {
			$this->consume();
		}
		return $left;
	}

	/** 用掉。同時兩個請求只有一個拿到 true。 */
	public function consume(): bool {
		global $wpdb;
		if ( 'table' === $this->store ) {
			$gone = 1 === (int) $wpdb->delete( YSTwoFactorSchema::tables()['challenges'], [ 'selector' => $this->selector ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$gone = (bool) delete_transient( self::TRANSIENT . $this->selector );
		}
		if ( 'cookie' === $this->row['transport'] && str_starts_with( YSTwoFactorRequest::cookie( self::cookie_name() ), $this->selector . '.' ) ) {
			YSTwoFactorRequest::clear_cookie( self::cookie_name() );
			self::$current        = null;
			self::$current_cookie = '';
		}
		return $gone;
	}

	/** 清掉過期的（每天的清理排程呼叫）。 */
	public static function cleanup(): void {
		global $wpdb;
		if ( YSTwoFactorSchema::is_ready() ) {
			$table = YSTwoFactorSchema::tables()['challenges'];
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d", time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		}
	}

	/**
	 * 目前密碼的指紋：改過密碼就不一樣。直接讀資料庫，不用快取裡可能是舊的那份
	 * （WordPress 會在登入時順手把舊格式的密碼雜湊換新，同一個請求裡的使用者物件還是舊的）。
	 */
	public static function pass_check( int $user_id ): string {
		global $wpdb;
		$hash = $user_id > 0 ? $wpdb->get_var( $wpdb->prepare( "SELECT user_pass FROM {$wpdb->users} WHERE ID = %d", $user_id ) ) : null;
		return is_string( $hash ) && '' !== $hash ? hash( 'sha256', 'ys2fa|' . $user_id . '|' . $hash ) : '';
	}

	/** 清掉這個請求記住的（測試與常駐行程用）。 */
	public static function reset(): void {
		self::$current        = null;
		self::$current_cookie = '';
	}

	private static function cookie_name(): string {
		return YSTwoFactorRequest::cookie_name( 'step' );
	}

	private function send_cookie(): void {
		YSTwoFactorRequest::set_cookie( self::cookie_name(), $this->selector . '.' . $this->secret, (int) $this->row['expires_at'] );
	}

	private static function from_pair( #[\SensitiveParameter] string $value ): ?self {
		return 1 === preg_match( '/^([a-f0-9]{32})\.([a-f0-9]{64})$/D', $value, $m ) ? self::load( $m[1], $m[2] ) : null;
	}

	/** 讀出來並檢查：秘密對、沒過期、次數還沒用完、密碼沒改過。 */
	private static function load( string $selector, #[\SensitiveParameter] string $secret ): ?self {
		$store = 'table';
		$row   = self::read( $selector );
		if ( null === $row ) {
			$store = 'transient';
			$row   = YSTwoFactorMutex::read_transient( self::TRANSIENT . $selector );
		}
		if ( ! is_array( $row ) || ! hash_equals( (string) ( $row['secret_hash'] ?? '' ), hash( 'sha256', $secret ) ) ) {
			return null;
		}
		if ( (int) $row['expires_at'] <= time() || (int) $row['attempts'] >= self::MAX_ATTEMPTS ) {
			return null;
		}
		$check = self::pass_check( (int) $row['user_id'] );
		if ( '' === $check || ! hash_equals( (string) $row['pass_check'], $check ) ) {
			return null;
		}
		$data = self::open( $selector, (string) $row['data'] );
		return null === $data ? null : new self( $selector, $secret, $row, $data, $store );
	}

	/** @return null|array<string,mixed> */
	private static function read( string $selector ): ?array {
		global $wpdb;
		if ( ! YSTwoFactorSchema::is_ready() ) {
			return null;
		}
		$table  = YSTwoFactorSchema::tables()['challenges'];
		$silent = $wpdb->suppress_errors( true ); // 表不見時改用暫存，不要在頁面上印錯誤。
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE selector = %s", $selector ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		$wpdb->suppress_errors( $silent );
		return is_array( $row ) ? $row : null;
	}

	/** 存進資料表；不行就用暫存。 @param array<string,mixed> $row @return string table／transient；空字串＝兩邊都不行。 */
	private static function insert( array $row ): string {
		global $wpdb;
		if ( YSTwoFactorSchema::is_ready() ) {
			$silent = $wpdb->suppress_errors( true );
			$done   = $wpdb->insert( YSTwoFactorSchema::tables()['challenges'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->suppress_errors( $silent );
			if ( 1 === (int) $done ) {
				return 'table';
			}
			YSTwoFactorSchema::recheck();
		}
		return set_transient( self::TRANSIENT . $row['selector'], $row, self::TTL ) ? 'transient' : '';
	}

	/** @param array<string,mixed> $values */
	private function save( array $values ): void {
		global $wpdb;
		$this->row = array_merge( $this->row, $values );
		if ( 'table' === $this->store ) {
			$wpdb->update( YSTwoFactorSchema::tables()['challenges'], $values, [ 'selector' => $this->selector ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		// 已經被用掉的不可以因為存回去又活過來。
		if ( false !== YSTwoFactorMutex::read_transient( self::TRANSIENT . $this->selector ) ) {
			set_transient( self::TRANSIENT . $this->selector, $this->row, max( 1, $this->expires_in() ) );
		}
	}

	/** @param array<string,mixed> $data */
	private static function seal( string $selector, array $data ): ?string {
		// 不用 wp_json_encode()：遇到壞掉的字它會悄悄改掉內容，YS CART 交下來的資料要一字不差交回去。
		$json = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		if ( ! is_string( $json ) ) {
			return null;
		}
		try {
			return YSSecretBox::available() ? YSSecretBox::seal( $json, 'challenge:' . $selector ) : $json;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** @return null|array<string,mixed> */
	private static function open( string $selector, string $stored ): ?array {
		$json = YSSecretBox::is_sealed( $stored ) ? YSSecretBox::open( $stored, 'challenge:' . $selector ) : $stored;
		$data = null === $json ? null : json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}
}
