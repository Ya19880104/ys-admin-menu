<?php
/**
 * v1.15.0：搬之前的備份。一個工作一個選項，不自動載入。
 *
 * 內容：v、job、run、at、ours（改回去時放回的）、base（轉換時當底的；跟 ours 相同時是 null）、theirs、files（要停用的外掛檔與先後）、
 *   extra（改回去還要的，例如 LoginPress 那一頁的編號；再搬一次時留著第一次的）。
 *   ours、theirs：選項名 => { exists:bool、raw:string（資料庫原字串）、autoload:string、cut:string[]（拿掉的鍵） }。
 * 不存對方的授權資料與金鑰。存成「YSTB1:」＋base64( gz( serialize() ) )（主機沒有 zlib 時是「YSTB0:」，不壓縮），讀回時不還原物件。
 * 改回去之後留著，下一次搬同一個工作才換掉。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverBackup {

	/** 後面接工作代號，連字號換成底線。 */
	public const PREFIX = 'ys_admin_menu_takeover_backup_';

	/** 原字串合計的上限；壓縮後另外不可以超過資料庫一次能收的八成。 */
	public const MAX_BYTES = 8 * 1024 * 1024;

	/** 名稱含這些字的鍵不備份。 */
	public const SECRET_WORDS = [ 'license', 'token', 'secret', 'api_key', 'site_key' ];

	/**
	 * 選項在資料庫裡的原字串，不經過快取與過濾。
	 *
	 * @param string[] $names
	 * @return array<string,array{exists:bool,raw:string,autoload:string}> 每個名稱都有一格。
	 */
	public static function stored( array $names ): array {
		global $wpdb;
		$out = [];
		foreach ( $names as $name ) {
			$out[ (string) $name ] = [ 'exists' => false, 'raw' => '', 'autoload' => '' ];
		}
		if ( [] === $out ) {
			return [];
		}
		$marks = implode( ', ', array_fill( 0, count( $out ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name IN ($marks)", array_keys( $out ) ), ARRAY_A ); // phpcs:ignore WordPress.DB -- 要資料庫裡的原值；$marks 只有 %s。
		foreach ( (array) $rows as $row ) {
			if ( isset( $out[ $row['option_name'] ] ) ) {
				$out[ $row['option_name'] ] = [ 'exists' => true, 'raw' => (string) $row['option_value'], 'autoload' => (string) $row['autoload'] ];
			}
		}
		return $out;
	}

	/**
	 * 每個選項原字串的 sha256；不存在的是空字串。
	 *
	 * @param string[] $names
	 * @return array<string,string>
	 */
	public static function hashes( array $names ): array {
		return array_map( static fn( array $row ): string => $row['exists'] ? hash( 'sha256', $row['raw'] ) : '', self::stored( $names ) );
	}

	/**
	 * 寫一份並讀回比對。
	 *
	 * @param array{ours:string[],theirs:string[],extra:array<string,mixed>} $what      YSTakeoverJob::snapshot() 的內容。
	 * @param string[]                                                       $files
	 * @param bool                                                           $keep_ours 我們現在的設定是搬來的內容：ours 留著上一份的，那才是搬之前。
	 * @param bool                                                           $keep_base 搬來之後沒有人改過：轉換用的底也沿用上一份的；改過就用現在的當底。
	 * @return string 空字串＝成功；否則 backup_too_big、backup_failed。
	 */
	public static function write( string $job, string $run, array $what, array $files, bool $keep_ours, bool $keep_base = true ): string {
		global $wpdb;
		$ours   = self::stored( $what['ours'] );
		$theirs = self::stored( $what['theirs'] );
		if ( array_sum( array_map( static fn( array $row ): int => strlen( $row['raw'] ), array_merge( array_values( $ours ), array_values( $theirs ) ) ) ) > self::MAX_BYTES ) {
			return 'backup_too_big';
		}
		$last = $keep_ours ? self::read( $job ) : null;
		$body = serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 只給自己讀，讀回時不還原物件。
			[
				'v'      => 1,
				'job'    => $job,
				'run'    => $run,
				'at'     => time(),
				'ours'   => null === $last ? $ours : $last['ours'],
				'base'   => null === $last ? null : ( $keep_base ? $last['base'] ?? null : $ours ),
				'theirs' => array_map( [ self::class, 'without_secrets' ], $theirs ),
				'files'  => array_values( $files ),
				'extra'  => ( null === $last ? [] : $last['extra'] ?? [] ) + $what['extra'],
			]
		);
		$raw  = function_exists( 'gzcompress' ) ? 'YSTB1:' . base64_encode( (string) gzcompress( $body, 6 ) ) : 'YSTB0:' . base64_encode( $body ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 二進位內容放進文字欄位。
		$most = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $most > 0 && strlen( $raw ) > $most * 0.8 ) {
			return 'backup_too_big';
		}
		$name = self::name( $job );
		YSTakeoverState::forget( $name );
		update_option( $name, $raw, false );
		return self::stored( [ $name ] )[ $name ]['raw'] === $raw && null !== self::read( $job ) ? '' : 'backup_failed';
	}

	/** @return array<string,mixed>|null 沒有或壞掉時是 null。 */
	public static function read( string $job ): ?array {
		$raw  = self::stored( [ self::name( $job ) ] )[ self::name( $job ) ]['raw'];
		$body = base64_decode( substr( $raw, 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( 0 === strpos( $raw, 'YSTB1:' ) && is_string( $body ) && function_exists( 'gzuncompress' ) ) {
			$body = @gzuncompress( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- 壞掉的備份當成沒有。
		} elseif ( 0 !== strpos( $raw, 'YSTB0:' ) ) {
			return null;
		}
		$data = is_string( $body ) ? @unserialize( $body, [ 'allowed_classes' => false ] ) : null; // phpcs:ignore WordPress.PHP -- 同上。
		return is_array( $data ) && 1 === ( $data['v'] ?? 0 ) && ( $data['job'] ?? '' ) === $job && is_array( $data['ours'] ?? null ) && is_array( $data['theirs'] ?? null ) ? $data : null;
	}

	public static function name( string $job ): string {
		return self::PREFIX . str_replace( '-', '_', $job );
	}

	/**
	 * 備份裡我們原本的設定：選項名 => 內容；原本沒有的不放。
	 *
	 * @param array<string,mixed> $backup
	 * @return array<string,mixed>
	 */
	public static function ours_values( array $backup ): array {
		$out = [];
		foreach ( $backup['ours'] as $name => $row ) {
			if ( $row['exists'] ) {
				$out[ $name ] = is_serialized( $row['raw'] ) ? unserialize( trim( $row['raw'] ), [ 'allowed_classes' => false ] ) : $row['raw']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 不還原物件。
			}
		}
		return $out;
	}

	/** 補回對方不見的選項；已經存在的不蓋。 @param array<string,mixed> $backup */
	public static function restore_theirs( array $backup ): bool {
		global $wpdb;
		$want = array_filter( $backup['theirs'], static fn( array $row ): bool => $row['exists'] );
		foreach ( self::stored( array_keys( $want ) ) as $name => $now ) {
			if ( ! $now['exists'] ) {
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, $want[ $name ]['raw'], $want[ $name ]['autoload'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 原字串原樣放回。
				YSTakeoverState::forget( $name );
			}
		}
		foreach ( self::stored( array_keys( $want ) ) as $now ) {
			if ( ! $now['exists'] ) {
				return false;
			}
		}
		return true;
	}

	/** 把我們的選項放回備份的原字串（原本沒有的刪掉），並讀回。 @param array<string,mixed> $backup @param string[] $skip 不放回的選項名 */
	public static function restore_ours( array $backup, array $skip = [] ): bool {
		global $wpdb;
		$want   = array_diff_key( $backup['ours'], array_flip( $skip ) );
		$values = self::ours_values( $backup );
		foreach ( self::stored( array_keys( $want ) ) as $name => $now ) {
			$old = $want[ $name ];
			if ( $now['exists'] === $old['exists'] && $now['raw'] === $old['raw'] ) {
				continue;
			}
			YSTakeoverState::forget( $name );
			if ( ! $old['exists'] ) {
				delete_option( $name );
				continue;
			}
			update_option( $name, $values[ $name ] ); // 先照一般的寫法：其他外掛與我們自己看著這個選項的程式都收得到。
			if ( self::stored( [ $name ] )[ $name ]['raw'] !== $old['raw'] ) { // 再補成跟備份一字不差。
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $old['raw'], $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			if ( '' !== $old['autoload'] ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = %s WHERE option_name = %s", $old['autoload'], $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			YSTakeoverState::forget( $name );
		}
		foreach ( self::stored( array_keys( $want ) ) as $name => $now ) {
			if ( $now['exists'] !== $want[ $name ]['exists'] || $now['raw'] !== $want[ $name ]['raw'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 拿掉名稱像授權、金鑰的鍵。只看最上面兩層：再往下是選單代稱之類的內容，不是設定的名稱。
	 *
	 * @param array{exists:bool,raw:string,autoload:string} $row
	 * @return array{exists:bool,raw:string,autoload:string,cut:string[]}
	 */
	private static function without_secrets( array $row ): array {
		$row['cut'] = [];
		$data       = is_serialized( $row['raw'] ) ? @unserialize( trim( $row['raw'] ), [ 'allowed_classes' => false ] ) : null; // phpcs:ignore WordPress.PHP -- 讀不懂的照原樣存。
		if ( ! is_array( $data ) ) {
			return $row;
		}
		foreach ( $data as $key => $value ) {
			if ( self::is_secret( (string) $key ) ) {
				unset( $data[ $key ] );
				$row['cut'][] = (string) $key;
				continue;
			}
			foreach ( is_array( $value ) ? array_keys( $value ) : [] as $inner ) {
				if ( self::is_secret( (string) $inner ) ) {
					unset( $data[ $key ][ $inner ] );
					$row['cut'][] = $key . '.' . $inner;
				}
			}
		}
		if ( [] !== $row['cut'] ) {
			$row['raw'] = serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 跟原本的存法相同。
		}
		return $row;
	}

	private static function is_secret( string $key ): bool {
		foreach ( self::SECRET_WORDS as $word ) {
			if ( false !== stripos( $key, $word ) ) {
				return true;
			}
		}
		return false;
	}
}
