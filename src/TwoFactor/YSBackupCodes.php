<?php
/**
 * 備援碼（v1.13.0）：每個人 10 組，用一次就失效；雜湊後才存，產生的當下看得到，之後看不到。
 *
 * 不用網站金鑰：搬站或換過金鑰之後，備援碼是少數還能用的東西。
 * 所以用很慢的雜湊（bcrypt）：每組 10 個字、30 種字元，換成一般的雜湊，只拿到資料庫的人用一張顯示卡幾小時就算得出一組。
 * 十組共用一個鹽，核對時只要算一次。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSBackupCodes {

	public const COUNT = 10;

	/** 剩幾組以下提醒。 */
	public const LOW = 2;

	private const LENGTH = 10;

	/** bcrypt 的成本：在一般主機上算一次大約 50 毫秒。跟鹽存在一起，之後要調高，舊的照樣核對得了。 */
	private const COST = 10;

	/** 沒有 0、1、I、L、O、U：抄在紙上容易看錯。 */
	private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

	/** 重新產生一整組，舊的全部作廢。 @return string[] 給人看的樣子（中間有連字號）。 */
	public static function generate( int $user_id ): array {
		if ( $user_id < 1 ) {
			return [];
		}
		$salt   = sprintf( '$2y$%02d$%s', self::COST, substr( strtr( base64_encode( random_bytes( 18 ) ), '+', '.' ), 0, 22 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- bcrypt 的鹽要這種字元
		$codes  = [];
		$hashes = [];
		while ( count( $codes ) < self::COUNT ) {
			$code = '';
			for ( $i = 0; $i < self::LENGTH; ++$i ) {
				$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}
			$shown = substr( $code, 0, 5 ) . '-' . substr( $code, 5 );
			if ( ! in_array( $shown, $codes, true ) ) {
				$codes[]  = $shown;
				$hashes[] = crypt( $code, $salt );
			}
		}
		update_user_meta( $user_id, YSTwoFactorUser::META_BACKUP, [ 'salt' => $salt, 'codes' => $hashes, 'at' => time() ] );
		return $codes;
	}

	/** 核對並用掉。大小寫、空白、連字號不影響。同一組同時送兩次只有一次會過。 */
	public static function check( int $user_id, #[\SensitiveParameter] string $code ): bool {
		$code = self::clean( $code );
		if ( self::LENGTH !== strlen( $code ) ) {
			return false;
		}
		$stored = self::get( $user_id );
		if ( null === $stored ) {
			return false;
		}
		$hash  = crypt( $code, $stored['salt'] );
		$found = -1;
		if ( 60 !== strlen( $hash ) ) {
			return false; // 存的東西壞了：crypt() 給的是 *0。
		}
		foreach ( $stored['codes'] as $i => $known ) {
			if ( hash_equals( (string) $known, $hash ) ) {
				$found = $i;
			}
		}
		if ( $found < 0 ) {
			return false;
		}
		$left = $stored;
		unset( $left['codes'][ $found ] );
		$left['codes'] = array_values( $left['codes'] );
		// 帶著原值更新：另一個請求已經用掉任何一組時改不到，這次不算過。
		return (bool) update_user_meta( $user_id, YSTwoFactorUser::META_BACKUP, $left, $stored );
	}

	/** 看起來像不像備援碼（長度對）。空的或打到一半的不要算成輸錯。 */
	public static function looks_like( #[\SensitiveParameter] string $code ): bool {
		return self::LENGTH === strlen( self::clean( $code ) );
	}

	/** 還剩幾組。 */
	public static function left( int $user_id ): int {
		$stored = self::get( $user_id );
		return null === $stored ? 0 : count( $stored['codes'] );
	}

	public static function clear( int $user_id ): void {
		delete_user_meta( $user_id, YSTwoFactorUser::META_BACKUP );
	}

	private static function clean( #[\SensitiveParameter] string $code ): string {
		return (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( $code ) );
	}

	/** @return null|array{salt:string,codes:string[],at:int} */
	private static function get( int $user_id ): ?array {
		if ( $user_id < 1 ) {
			return null;
		}
		wp_cache_delete( $user_id, 'user_meta' ); // 另一個請求可能剛用掉一組。
		$raw = get_user_meta( $user_id, YSTwoFactorUser::META_BACKUP, true );
		if ( ! is_array( $raw ) || ! is_string( $raw['salt'] ?? null ) || '' === $raw['salt'] || ! is_array( $raw['codes'] ?? null ) ) {
			return null;
		}
		return $raw;
	}
}
