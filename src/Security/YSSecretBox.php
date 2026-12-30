<?php
/**
 * 加密後才存進資料庫的秘密（v1.13.0）：遠端備份的密碼與權杖、驗證器 App 的秘鑰共用。
 *
 * - 金鑰由 wp-config.php 的網站金鑰推導，不存進資料庫：只拿到資料庫的人解不開。
 * - 用途（purpose）綁在金鑰裡，寫成「種類:擁有者」（例如 totp:5、remote:ftp）：把別人的那一段搬過來也解不開。
 * - 搬站或換過網站金鑰之後，以前存的一律解不開，open() 回 null。呼叫的地方要把它當成「需要重新填寫」，不能當成沒設定。
 *
 * @package YangSheep\AdminMenu\Security
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Security;

defined( 'ABSPATH' ) || exit;

final class YSSecretBox {

	/** 存進資料庫的格式版本。換演算法時加新的前綴，舊的照樣讀得懂。 */
	private const PREFIX = 'ysb1:';

	/**
	 * 加密。空字串照樣加密（分得出「存過空值」與「沒存過」）。
	 *
	 * @throws \RuntimeException 這個環境沒有可用的加密函式，或取不到亂數。
	 */
	public static function seal( #[\SensitiveParameter] string $plain, string $purpose ): string {
		if ( ! self::available() ) {
			throw new \RuntimeException( 'secretbox unavailable' );
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, self::key( $purpose ) );
		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- 二進位資料轉成可存的文字
	}

	/**
	 * 解密。格式不對、用途不對、網站金鑰換過都回 null，不丟例外。
	 *
	 * @param mixed $sealed 資料庫讀出來的值。
	 */
	public static function open( $sealed, string $purpose ): ?string {
		if ( ! is_string( $sealed ) || ! str_starts_with( $sealed, self::PREFIX ) || ! self::available() ) {
			return null;
		}
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 對應 seal()
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key( $purpose )
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $plain ) ? $plain : null;
	}

	/** 是不是本類別存的格式（不代表解得開）。 */
	public static function is_sealed( $value ): bool {
		return is_string( $value ) && str_starts_with( $value, self::PREFIX );
	}

	/** WordPress 自己帶了一份純 PHP 的 sodium，正常一定有；兩種都沒有時才是 false。 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' );
	}

	/** 每種用途各自一把 32 bytes 的金鑰。 */
	private static function key( string $purpose ): string {
		return hash_hkdf( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ), SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'ys-admin-menu|' . $purpose );
	}
}
