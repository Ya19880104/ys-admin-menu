<?php
/**
 * 連線前先確認對方是外部主機（v1.13.0）。
 *
 * 主機名稱是人填的，不檢查的話，可以拿備份功能去碰網站主機自己的內部服務（資料庫、雲端主機的管理位址…）。
 * 做法：先把名稱查成 IP，每一個都要是外部位址；之後連線只用這次查到的 IP，不再查第二次，
 * 所以「檢查時給外部位址、連線時換成內部位址」也沒有用。轉址一律不跟（YSRemoteHttp）。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

use YangSheep\AdminMenu\Security\YSClientIp;

defined( 'ABSPATH' ) || exit;

final class YSRemoteHost {

	/** YSClientIp 的表是給訪客 IP 用的，沒有這幾段：Azure 主機的內部服務、會把內部 IPv4 包在裡面或只在內部使用的 IPv6。 */
	private const EXTRA_BLOCKED = [ '168.63.129.16/32', '192.88.99.0/24', '2002::/16', '2001::/32', '64:ff9b:1::/48', '::/96' ];

	/**
	 * 清理主機名稱：去掉網址的開頭、帳號密碼與路徑，只留主機。不合法回空字串。
	 * 主機商常給一整段「ftp://帳號:密碼@主機/資料夾」。@ 出現在第一個 / ? # 後面時，可能是密碼裡有這些字，分不出哪一段是主機，不猜。
	 */
	public static function clean( string $host ): string {
		$host = strtolower( trim( $host ) );
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host );
		$size = strcspn( $host, '/?#' );
		if ( str_contains( $host, '\\' ) || str_contains( substr( $host, $size ), '@' ) ) {
			return '';
		}
		$host = substr( $host, 0, $size );
		$at   = strrpos( $host, '@' );
		$host = false !== $at ? substr( $host, $at + 1 ) : $host;
		$bare = (string) preg_replace( '/^\[(.*)\](:\d{1,5})?$/D', '$1', $host ); // [IPv6]:連接埠
		if ( false !== filter_var( $bare, FILTER_VALIDATE_IP ) ) {
			return $bare;
		}
		$host = rtrim( (string) preg_replace( '/:\d{1,5}$/', '', $host ), '.' );
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			if ( 1 !== preg_match( '/^[\p{L}\p{M}\p{N}._。．-]+$/uD', $host ) ) {
				return ''; // 「主機、帳號、密碼」用頓號隔開也轉得成網域名稱
			}
			$host = (string) idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		}
		return 1 === preg_match( '/^(?=.{1,253}$)[a-z0-9_]([a-z0-9_-]{0,62})(\.[a-z0-9_]([a-z0-9_-]{0,62}))*$/D', $host ) ? $host : '';
	}

	/**
	 * 查出主機的 IP，並確認都是外部位址。
	 *
	 * @return string[]|\WP_Error 可以連的 IP（至少一個）。
	 */
	public static function resolve( string $host ) {
		$clean = self::clean( $host );
		if ( '' === $clean ) {
			return YSRemoteErrors::make( 'host_invalid' ); // 不寫填了什麼：裡面可能有密碼，這句會寄到信箱
		}
		$ips = false !== filter_var( $clean, FILTER_VALIDATE_IP ) ? [ $clean ] : self::lookup( $clean );
		if ( [] === $ips ) {
			return YSRemoteErrors::make( 'host_not_found', [ $clean ] );
		}
		if ( ! self::private_allowed( $clean ) ) {
			foreach ( $ips as $ip ) {
				if ( self::is_blocked( $ip ) ) {
					return YSRemoteErrors::make( 'host_blocked', [ $clean ] );
				}
			}
		}
		return $ips;
	}

	/** 這台主機是不是允許用內部位址（預設不允許；同一個機房裡的備份主機可以用 filter 放行）。 */
	public static function private_allowed( string $host ): bool {
		/**
		 * 放行內部網路的備份主機。
		 *
		 * @since 1.13.0
		 * @param bool   $allow 預設 false。
		 * @param string $host  要連的主機名稱。
		 */
		return true === apply_filters( 'ys_admin_menu_remote_allow_private_hosts', false, $host );
	}

	/** 內部或保留位址；看不懂的也擋。 */
	public static function is_blocked( string $ip ): bool {
		$plain = YSClientIp::normalize( $ip );
		if ( '' === $plain || YSClientIp::is_internal( $plain ) ) {
			return true;
		}
		static $extra = null;
		if ( null === $extra ) {
			$extra = array_values( array_filter( array_map( [ YSClientIp::class, 'parse_cidr' ], self::EXTRA_BLOCKED ) ) );
		}
		return YSClientIp::in_any( $plain, $extra );
	}

	/** @return string[] */
	private static function lookup( string $host ): array {
		$found = gethostbynamel( $host );
		$ips   = is_array( $found ) ? array_values( array_unique( $found ) ) : [];
		if ( [] === $ips && function_exists( 'dns_get_record' ) ) {
			$rows = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 查不到時 PHP 會印警告，這裡會回錯誤說明
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( isset( $row['ipv6'] ) ) {
					$ips[] = (string) $row['ipv6'];
				}
			}
		}
		return $ips;
	}
}
