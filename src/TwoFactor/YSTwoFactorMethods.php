<?php
/**
 * 三種驗證方式的名單（v1.13.0）。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\TwoFactor\Methods\YSEmailCode;
use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskey;
use YangSheep\AdminMenu\TwoFactor\Methods\YSTotp;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorMethods {

	/** @var array<string,class-string<YSTwoFactorMethod>> */
	private const CLASSES = [
		'totp'    => YSTotp::class,
		'passkey' => YSPasskey::class,
		'email'   => YSEmailCode::class,
	];

	/** @return array<string,class-string<YSTwoFactorMethod>> */
	public static function all(): array {
		return self::CLASSES;
	}

	/** @return null|class-string<YSTwoFactorMethod> */
	public static function get( string $id ): ?string {
		return self::CLASSES[ $id ] ?? null;
	}

	/** 顯示名稱；backup＝備援碼、device＝信任的裝置。 */
	public static function label( string $id ): string {
		if ( isset( self::CLASSES[ $id ] ) ) {
			return ( self::CLASSES[ $id ] )::label();
		}
		$others = [
			'backup' => __( '備援碼', 'ys-admin-menu' ),
			'device' => __( '信任的裝置', 'ys-admin-menu' ),
			'allow'  => __( '一次放行', 'ys-admin-menu' ),
		];
		return $others[ $id ] ?? $id;
	}
}
