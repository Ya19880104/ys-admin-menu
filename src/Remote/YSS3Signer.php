<?php
/**
 * S3 的請求簽章（v1.13.0）：AWS Signature Version 4，放在標頭裡的那一種。
 *
 * 照 AWS 文件「Authenticating Requests: Using the Authorization Header」做，四個官方範例都在測試裡逐字對過。
 * 只算簽章，不連線，也不記住金鑰。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSS3Signer {

	/**
	 * 算出要送的標頭（含 Authorization）。
	 *
	 * @param string                $method  GET、PUT…。
	 * @param string                $host    主機；連接埠不是預設時要帶。
	 * @param string                $path    已經編碼過一次的路徑（encode_path()），/ 開頭。
	 * @param array<string,string>  $query   還沒編碼的查詢參數；子資源（uploads）的值是空字串。
	 * @param array<string,string>  $headers 其他要送、也要一起簽的標頭。
	 * @param string                $hash    內容的 SHA-256（十六進位）。
	 * @param array{key:string,secret:string,region:string} $keys
	 * @return array<string,string> 不含 Host（連線程式自己會送）。
	 */
	public static function headers( string $method, string $host, string $path, array $query, array $headers, string $hash, #[\SensitiveParameter] array $keys, int $time ): array {
		$stamp = gmdate( 'Ymd\THis\Z', $time );
		$day   = substr( $stamp, 0, 8 );
		$sign  = [ 'host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $stamp ];
		foreach ( $headers as $name => $value ) {
			$sign[ strtolower( $name ) ] = trim( (string) preg_replace( '/\s+/', ' ', $value ) );
		}
		ksort( $sign, SORT_STRING );

		$lines = '';
		foreach ( $sign as $name => $value ) {
			$lines .= $name . ':' . $value . "\n";
		}
		$names   = implode( ';', array_keys( $sign ) );
		$request = implode( "\n", [ $method, $path, self::query( $query ), $lines, $names, $hash ] );
		$scope   = $day . '/' . $keys['region'] . '/s3/aws4_request';
		$text    = "AWS4-HMAC-SHA256\n" . $stamp . "\n" . $scope . "\n" . hash( 'sha256', $request );

		$key = hash_hmac( 'sha256', $day, 'AWS4' . $keys['secret'], true );
		$key = hash_hmac( 'sha256', $keys['region'], $key, true );
		$key = hash_hmac( 'sha256', 's3', $key, true );
		$key = hash_hmac( 'sha256', 'aws4_request', $key, true );

		$headers['x-amz-content-sha256'] = $hash;
		$headers['x-amz-date']           = $stamp;
		$headers['Authorization']        = 'AWS4-HMAC-SHA256 Credential=' . $keys['key'] . '/' . $scope
			. ',SignedHeaders=' . $names . ',Signature=' . hash_hmac( 'sha256', $text, $key );
		return $headers;
	}

	/** 查詢字串：名稱與值各編碼一次，照編碼後的名稱排序。送出去的網址也用這一份，跟簽的一字不差。 @param array<string,string> $query */
	public static function query( array $query ): string {
		$pairs = [];
		foreach ( $query as $name => $value ) {
			$pairs[ rawurlencode( (string) $name ) ] = rawurlencode( (string) $value );
		}
		ksort( $pairs, SORT_STRING );
		$out = [];
		foreach ( $pairs as $name => $value ) {
			$out[] = $name . '=' . $value;
		}
		return implode( '&', $out );
	}

	/** 路徑：每一段各編碼一次，斜線保留。 */
	public static function encode_path( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}
}
