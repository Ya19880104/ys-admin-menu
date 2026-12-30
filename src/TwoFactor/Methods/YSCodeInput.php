<?php
/**
 * 使用者打進來的 6 位數驗證碼（v1.13.0）：驗證器 App 與 Email 共用。
 *
 * 手機複製貼上常帶空白或連字號，中文輸入法會打出全形數字，這些都算打對。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Methods
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Methods;

defined( 'ABSPATH' ) || exit;

final class YSCodeInput {

	public const DIGITS = 6;

	private const FULL_WIDTH = [
		'０' => '0',
		'１' => '1',
		'２' => '2',
		'３' => '3',
		'４' => '4',
		'５' => '5',
		'６' => '6',
		'７' => '7',
		'８' => '8',
		'９' => '9',
	];

	/** 整理成 6 個數字；湊不成就回空字串。 @param mixed $value */
	public static function digits( #[\SensitiveParameter] $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 100 ) {
			return '';
		}
		$value = (string) preg_replace( '/[\s\-\x{00A0}\x{2010}-\x{2015}\x{3000}\x{FF0D}]+/u', '', strtr( $value, self::FULL_WIDTH ) );
		return 1 === preg_match( '/^[0-9]{' . self::DIGITS . '}$/D', $value ) ? $value : '';
	}

	/** 沒填、或不是 6 個數字：不算輸錯，不扣次數。 */
	public static function empty_error(): \WP_Error {
		return new \WP_Error( 'ys_2fa_empty', __( '請輸入 6 位數的驗證碼。', 'ys-admin-menu' ) );
	}
}
