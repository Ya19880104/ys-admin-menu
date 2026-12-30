<?php
/**
 * 遠端備份的設定、密碼與執行狀態（v1.13.0）。
 *
 * 分成三個 option：
 * - 設定（自動載入，沒有秘密）：每個後台頁面都要知道有沒有開，沒存過就不多查一次資料庫。
 * - 密碼與權杖（不自動載入）：每個值各自加密，用途綁在金鑰裡。
 * - 執行狀態（不自動載入）：資料表版本、上次成功與失敗、Google 的資料夾編號。
 *
 * 密碼跟主機綁在一起：換了主機或帳號就要重新輸入，存著的密碼不會被送到另一台主機。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

use YangSheep\AdminMenu\Security\YSSecretBox;

defined( 'ABSPATH' ) || exit;

final class YSRemoteSettings {

	public const OPTION        = 'ys_admin_menu_history_remote';
	public const OPTION_SECRET = 'ys_admin_menu_history_remote_secret';
	public const OPTION_STATE  = 'ys_admin_menu_history_remote_state';

	public const TARGETS = [ 'ftp', 's3', 'google' ];

	/** 遠端保留天數的現成選項；0＝不刪。 */
	public const KEEP_CHOICES = [ 90, 180, 365, 0 ];
	public const KEEP_MAX     = 3650;

	public const FTP_PROTOCOLS = [ 'ftps', 'ftp', 'sftp' ];
	public const S3_SERVICES   = [ 'aws', 'r2', 'wasabi', 'custom' ];

	/** 秘密的名稱 => 加密用途。 */
	private const SECRETS = [
		'ftp_password'         => 'remote:ftp',
		's3_secret'            => 'remote:s3',
		'google_client_secret' => 'remote:google',
		'google_refresh'       => 'remote:google',
		'google_device'        => 'remote:google',
	];

	/** 這個請求讀過的設定。 */
	private static ?array $cache = null;

	/** @return array{enabled:bool,target:string,keep:int,ftp:array<string,mixed>,s3:array<string,string>,google:array{client:string}} */
	public static function defaults(): array {
		return [
			'enabled' => false,
			'target'  => 'ftp',
			'keep'    => 365,
			'ftp'     => [ 'protocol' => 'ftps', 'host' => '', 'port' => 0, 'user' => '', 'folder' => '' ],
			's3'      => [ 'service' => 'aws', 'endpoint' => '', 'region' => '', 'bucket' => '', 'folder' => '', 'key' => '', 'style' => 'path' ],
			'google'  => [ 'client' => '' ],
		];
	}

	/** @return array{enabled:bool,target:string,keep:int,ftp:array<string,mixed>,s3:array<string,string>,google:array{client:string}} */
	public static function get(): array {
		if ( null === self::$cache ) {
			$stored      = self::stored();
			self::$cache = is_array( $stored ) && [] !== $stored ? self::sanitize( $stored ) : self::defaults(); // 沒設定過的網站每個後台頁面都會走到這裡，不用清理一份空的
		}
		return self::$cache;
	}

	/** @return array<string,string> 連線方式的代碼 => 顯示名稱。 */
	public static function protocol_names(): array {
		return [ 'ftps' => __( 'FTPS（加密）', 'ys-admin-menu' ), 'ftp' => __( 'FTP（不加密）', 'ys-admin-menu' ), 'sftp' => __( 'SFTP（加密）', 'ys-admin-menu' ) ];
	}

	/** @return array<string,string> S3 服務的代碼 => 顯示名稱。 */
	public static function service_names(): array {
		return [ 'aws' => 'AWS S3', 'r2' => 'Cloudflare R2', 'wasabi' => 'Wasabi', 'custom' => __( '其他（MinIO 等）', 'ys-admin-menu' ) ];
	}

	/** @return array<string,string> S3 網址格式的代碼 => 顯示名稱。 */
	public static function style_names(): array {
		return [ 'path' => __( '儲存桶放在路徑（多數適用）', 'ys-admin-menu' ), 'host' => __( '儲存桶放在主機名稱前面', 'ys-admin-menu' ) ];
	}

	public static function enabled(): bool {
		return self::get()['enabled'];
	}

	/**
	 * 清理。任何來源的值都經過這裡。
	 *
	 * @param mixed $raw
	 * @return array{enabled:bool,target:string,keep:int,ftp:array<string,mixed>,s3:array<string,string>,google:array{client:string}}
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : [];
		$out = self::defaults();

		$out['enabled'] = ! empty( $raw['enabled'] );
		if ( in_array( $raw['target'] ?? null, self::TARGETS, true ) ) {
			$out['target'] = $raw['target'];
		}
		if ( isset( $raw['keep'] ) && is_numeric( $raw['keep'] ) ) {
			$out['keep'] = max( 0, min( self::KEEP_MAX, (int) $raw['keep'] ) );
		}

		$ftp = is_array( $raw['ftp'] ?? null ) ? $raw['ftp'] : [];
		if ( in_array( $ftp['protocol'] ?? null, self::FTP_PROTOCOLS, true ) ) {
			$out['ftp']['protocol'] = $ftp['protocol'];
		}
		$out['ftp']['host']   = self::host( $ftp['host'] ?? '' );
		$out['ftp']['port']   = max( 0, min( 65535, (int) ( is_numeric( $ftp['port'] ?? null ) ? $ftp['port'] : 0 ) ) );
		$out['ftp']['user']   = self::line( self::first( $ftp['user'] ?? '', '^\x00-\x1F\x7F:：,，;；' ), 191 );
		$out['ftp']['folder'] = self::folder( $ftp['folder'] ?? '', true );

		$s3 = is_array( $raw['s3'] ?? null ) ? $raw['s3'] : [];
		if ( in_array( $s3['service'] ?? null, self::S3_SERVICES, true ) ) {
			$out['s3']['service'] = $s3['service'];
		}
		$out['s3']['endpoint'] = self::endpoint( $s3['endpoint'] ?? '' );
		$out['s3']['region']   = strtolower( self::word( $s3['region'] ?? '', 64, 'A-Za-z0-9-' ) );
		$out['s3']['bucket']   = self::word( $s3['bucket'] ?? '', 255, 'A-Za-z0-9._-' );
		$out['s3']['folder']   = self::folder( $s3['folder'] ?? '', false );
		$out['s3']['key']      = self::line( self::first( $s3['key'] ?? '', '!-+\--9<-~' ), 191 ); // 看得見的半形字，不含 , : ;
		$out['s3']['style']    = 'host' === ( $s3['style'] ?? '' ) ? 'host' : 'path';

		// 不是用戶端 ID 的樣子就不存：這一欄會顯示在畫面上，貼錯成密鑰時不能留著。
		$out['google']['client'] = self::client_id( is_array( $raw['google'] ?? null ) ? $raw['google']['client'] ?? '' : '' );
		return $out;
	}

	/** Google 用戶端 ID：前後多複製到的引號、逗號、看不見的字先去掉；不是「數字-英數字.apps.googleusercontent.com」就回空字串。 @param mixed $value */
	public static function client_id( $value ): string {
		$line = self::line( $value, 255 );
		return 1 === preg_match( '#^[\s"\',;\x{00A0}\x{200B}-\x{200D}\x{FEFF}]*(\d+(?:-[a-z0-9]+)?\.apps\.googleusercontent\.com)[\s"\',;/\x{00A0}\x{200B}-\x{200D}\x{FEFF}]*$#iuD', $line, $m ) ? $m[1] : '';
	}

	/**
	 * 存檔（呼叫的人先驗權限與 nonce）。
	 *
	 * @param array<string,mixed>  $raw
	 * @param array<string,string> $secrets 新輸入的密碼（ftp_password、s3_secret、google_client_secret）；空字串＝沿用原本的。
	 * @return array{before:array<string,mixed>,after:array<string,mixed>,secrets:string[]} secrets：這次換掉的。
	 */
	public static function save( array $raw, #[\SensitiveParameter] array $secrets = [] ): array {
		$before = self::get();
		$after  = self::sanitize( $raw );
		$new    = [];
		foreach ( [ 'ftp_password', 's3_secret', 'google_client_secret' ] as $name ) {
			$value = $secrets[ $name ] ?? '';
			if ( '' !== $value ) {
				$new[ $name ] = $value;
			}
		}
		// 換了主機或帳號、又沒有輸入新密碼：舊密碼拿掉，不送到別的地方。
		if ( ! isset( $new['ftp_password'] ) && ( $before['ftp']['host'] !== $after['ftp']['host'] || $before['ftp']['user'] !== $after['ftp']['user'] ) ) {
			$new['ftp_password'] = null;
		}
		if ( ! isset( $new['s3_secret'] ) && $before['s3']['key'] !== $after['s3']['key'] ) {
			$new['s3_secret'] = null;
		}
		// 換了用戶端 ID：授權跟著那個 ID，舊的不能用了；備份資料夾也要重建，新的 ID 看不到舊的。
		if ( $before['google']['client'] !== $after['google']['client'] ) {
			$new += [ 'google_client_secret' => null, 'google_refresh' => null, 'google_device' => null ];
			self::set_state( [ 'google_lost' => null, 'google_folder' => null, 'google_since' => null ] );
		}
		update_option( self::OPTION, $after, true );
		self::$cache = null;
		self::set_secrets( $new );
		return [ 'before' => $before, 'after' => self::get(), 'secrets' => array_keys( array_filter( $new, 'is_string' ) ) ];
	}

	/* ─────────────────────────── 密碼與權杖 ─────────────────────────── */

	/** 有沒有存過（不管解不解得開）。 */
	public static function has_secret( string $name ): bool {
		return isset( self::secrets()[ $name ] );
	}

	/** 解密。沒存過、或解不開（搬過站、換過金鑰）都回 null；要分清楚是哪一種，先問 has_secret()。 */
	public static function secret( string $name ): ?string {
		$all = self::secrets();
		return isset( $all[ $name ], self::SECRETS[ $name ] ) ? YSSecretBox::open( $all[ $name ], self::SECRETS[ $name ] ) : null;
	}

	/**
	 * 改幾個。先重讀一次：等 Google 回答的時候，別的請求可能改過。
	 *
	 * @param array<string,?string> $values 名稱 => 新值；null＝刪掉。
	 * @throws \RuntimeException 這台主機沒有加密功能。
	 */
	public static function set_secrets( #[\SensitiveParameter] array $values ): void {
		if ( [] === $values ) {
			return;
		}
		wp_cache_delete( self::OPTION_SECRET, 'options' );
		$all = self::secrets();
		$old = $all;
		foreach ( $values as $name => $value ) {
			if ( null === $value ) {
				unset( $all[ $name ] );
			} elseif ( isset( self::SECRETS[ $name ] ) ) {
				$all[ $name ] = YSSecretBox::seal( $value, self::SECRETS[ $name ] );
			}
		}
		if ( [] === $all ) {
			delete_option( self::OPTION_SECRET );
		} elseif ( $all !== $old ) {
			update_option( self::OPTION_SECRET, $all, false );
		}
	}

	/** @return array<string,string> 都還是加密的。 */
	private static function secrets(): array {
		$all = get_option( self::OPTION_SECRET, [] );
		return is_array( $all ) ? array_filter( $all, 'is_string' ) : [];
	}

	/* ─────────────────────────── 執行狀態 ─────────────────────────── */

	/** @return array<string,mixed> */
	public static function state(): array {
		$state = get_option( self::OPTION_STATE, [] );
		return is_array( $state ) ? $state : [];
	}

	/**
	 * 改幾個欄位。先重讀一次：上傳要好幾分鐘，這中間別的請求可能改過。
	 *
	 * @param array<string,mixed> $changes 值是 null＝拿掉。
	 */
	public static function set_state( array $changes ): void {
		wp_cache_delete( self::OPTION_STATE, 'options' );
		$state = self::state();
		$new   = $state;
		foreach ( $changes as $name => $value ) {
			if ( null === $value ) {
				unset( $new[ $name ] );
			} else {
				$new[ $name ] = $value;
			}
		}
		if ( $new !== $state ) {
			update_option( self::OPTION_STATE, $new, false );
		}
	}

	/** 清掉這個請求記住的值。 */
	public static function reset(): void {
		self::$cache = null;
	}

	/* ─────────────────────────── 清理用 ─────────────────────────── */

	/** 收成一行。換行與 tab 換成空白，不直接拿掉：從表格一次貼好幾格時，密碼會接在別的字後面。 @param mixed $value */
	private static function line( $value, int $max ): string {
		$value = is_scalar( $value ) ? wp_check_invalid_utf8( (string) $value ) : '';
		$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value ) );
		return trim( function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max ) );
	}

	/**
	 * 連密碼一起貼進來時（整段網址、「帳號:密碼」、表格的兩格）只留第一段。
	 *
	 * @param mixed  $value
	 * @param string $chars 這一欄可以有的字（正規式的 [ ] 裡面）。
	 */
	private static function first( $value, string $chars ): string {
		return is_scalar( $value ) && 1 === preg_match( '#^[\s\x{FEFF}\x{200B}]*(?:[a-z][a-z0-9+.-]*://)?([' . $chars . ']*)#iu', (string) $value, $m ) ? $m[1] : '';
	}

	/** 只能有某些字的欄位：有別的字就整個不要。只拿掉那些字的話，剩下的會跟密碼接在一起。 @param mixed $value */
	private static function word( $value, int $max, string $chars ): string {
		return 1 === preg_match( '#^([' . $chars . ']+)/?$#D', self::line( $value, $max ), $m ) ? $m[1] : '';
	}

	/** 主機。連線前會再檢查。 @param mixed $value */
	private static function host( $value ): string {
		$line  = self::line( $value, 253 );
		$clean = YSRemoteHost::clean( $line );
		return '' !== $clean ? $clean : self::unclear( $line );
	}

	/** 看不懂、但只有一段的照樣存著，畫面才看得到自己打了什麼；有空白或標點的可能連密碼一起貼進來，不存。 */
	private static function unclear( string $line ): string {
		return 1 === preg_match( '/^[\p{L}\p{M}\p{N}._-]+$/uD', $line ) ? $line : '';
	}

	/** 服務網址：只留協定、主機、連接埠。 @param mixed $value */
	private static function endpoint( $value ): string {
		$line = self::line( $value, 253 );
		if ( '' === $line ) {
			return '';
		}
		$host = YSRemoteHost::clean( $line );
		if ( '' === $host ) {
			return self::unclear( $line );
		}
		$part = wp_parse_url( 'https://' . preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $line ) );
		$host = str_contains( $host, ':' ) ? '[' . $host . ']' : $host;
		return ( 0 === stripos( $line, 'http://' ) ? 'http' : 'https' ) . '://' . $host . ( isset( $part['port'] ) ? ':' . (int) $part['port'] : '' );
	}

	/** 資料夾欄貼了整段網址：只留主機後面的路徑。密碼裡可能有 / 或 @，所以從最後一個 @ 找起；分不出來的不留。 */
	private static function path( string $line ): string {
		if ( 1 !== preg_match( '#^[a-z][a-z0-9+.-]*://|^[^/]*:.*@#i', $line ) ) {
			return $line;
		}
		return 1 === preg_match( '#^(?:.*@[^/]*|[^/]+//[^/:]*(?::\d*)?)(/.*)?$#D', $line, $m ) ? $m[1] ?? '' : '';
	}

	/** 資料夾：不准往上層走。FTP 可以用 / 開頭（從主機的最上層算）。 @param mixed $value */
	private static function folder( $value, bool $absolute ): string {
		$line  = self::line( self::path( str_replace( '\\', '/', self::line( $value, 2000 ) ) ), 191 ); // 先找路徑再剪短：先剪的話會剪掉 @
		$parts = array_values(
			array_filter(
				array_map( 'trim', explode( '/', $line ) ),
				static function ( string $part ): bool {
					return '' !== $part && '.' !== $part && '..' !== $part;
				}
			)
		);
		return ( $absolute && str_starts_with( $line, '/' ) ? '/' : '' ) . implode( '/', $parts );
	}

	/**
	 * 存著的原始值。這個鍵一律自動載入，不在自動載入裡＝沒存過，不多查一次資料庫（跟 YSHistorySettings 同一個做法）。
	 *
	 * @return mixed
	 */
	private static function stored() {
		$plain = function_exists( 'wp_load_alloptions' )
			&& ! ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() )
			&& false === has_filter( 'pre_option_' . self::OPTION )
			&& false === has_filter( 'pre_option' )
			&& false === has_filter( 'default_option_' . self::OPTION );
		if ( $plain ) {
			$all = wp_load_alloptions();
			if ( is_array( $all ) && ! array_key_exists( self::OPTION, $all ) ) {
				return [];
			}
		}
		return get_option( self::OPTION, [] );
	}
}
