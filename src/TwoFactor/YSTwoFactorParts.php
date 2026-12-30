<?php
/**
 * 兩步驟畫面共用的零件（v1.13.0）：第二步頁、設定精靈、自己的設定三處的按鈕、輸入框、寄信說明長得一樣。
 *
 * 三種外觀：admin 用後台中央樣式的元件、login 用 WordPress 登入頁的 class（自訂登入頁也吃得到）、front 用自己的
 * 中性樣式，不假設佈景。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorParts {

	/** 驗證碼輸入框的 id；同一頁只會有一個在用。 */
	public const CODE_ID = 'ys2fa-code';

	private const CLASSES = [
		'admin' => [
			'primary' => 'ysca-btn ysca-btn--primary',
			'button'  => 'ysca-btn',
			'small'   => 'ysca-btn ysca-btn--sm',
			'danger'  => 'ysca-btn ysca-btn--sm ysca-btn--danger',
			'link'    => 'ys2fa-link',
			'input'   => 'ysca-input',
			'label'   => 'ysca-field__label',
			'hint'    => 'ysca-field__hint',
		],
		'login' => [
			'primary' => 'button button-primary button-large',
			'button'  => 'button button-large',
			'small'   => 'button',
			'danger'  => 'button',
			'link'    => 'ys2fa-link',
			'input'   => 'input',
			'label'   => 'ys2fa-label',
			'hint'    => 'ys2fa-hint',
		],
		'front' => [
			'primary' => 'ys2fa-btn ys2fa-btn--primary',
			'button'  => 'ys2fa-btn',
			'small'   => 'ys2fa-btn ys2fa-btn--small',
			'danger'  => 'ys2fa-btn ys2fa-btn--small ys2fa-btn--danger',
			'link'    => 'ys2fa-link',
			'input'   => 'ys2fa-input',
			'label'   => 'ys2fa-label',
			'hint'    => 'ys2fa-hint',
		],
	];

	public static function skin( string $skin ): string {
		return isset( self::CLASSES[ $skin ] ) ? $skin : 'front';
	}

	public static function css( string $skin, string $part ): string {
		return self::CLASSES[ self::skin( $skin ) ][ $part ] ?? '';
	}

	/** @param array<string,string|bool> $attrs true＝只寫名稱；false＝不寫。 */
	public static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			if ( false !== $value ) {
				$out .= ' ' . $name . ( true === $value ? '' : '="' . esc_attr( $value ) . '"' );
			}
		}
		return $out;
	}

	/** @param array<string,string> $fields */
	public static function hidden( array $fields ): string {
		$out = '';
		foreach ( $fields as $name => $value ) {
			$out .= '<input type="hidden"' . self::attrs( [ 'name' => (string) $name, 'value' => (string) $value ] ) . '>';
		}
		return $out;
	}

	/** @param string $look primary／button／small／danger／link。 @param array<string,string|bool> $attrs */
	public static function button( string $skin, string $look, string $text, array $attrs = [] ): string {
		return '<button' . self::attrs( $attrs + [ 'type' => 'submit', 'class' => self::css( $skin, $look ) ] ) . '>' . esc_html( $text ) . '</button>';
	}

	/** 錯誤。沒有錯誤時也留著空的位置，通行密鑰在瀏覽器裡失敗時寫在同一個地方。 */
	public static function error( string $text ): string {
		return '<p class="ys2fa-error" id="ys2fa-error" role="alert" data-ys2fa-error' . ( '' === $text ? ' hidden' : '' ) . '>' . esc_html( $text ) . '</p>';
	}

	public static function notice( string $text ): string {
		return '' === $text ? '' : '<p class="ys2fa-notice" role="status">' . esc_html( $text ) . '</p>';
	}

	/** 6 位數驗證碼，或備援碼。不會把上一次打的值帶回來。 */
	public static function code( string $skin, string $label, bool $backup = false, bool $invalid = false ): string {
		$attrs = [
			'type'             => 'text',
			'id'               => self::CODE_ID,
			'name'             => YSTwoFactorScreen::FIELD_CODE,
			'class'            => self::css( $skin, 'input' ) . ' ys2fa-code' . ( $backup ? ' ys2fa-code--backup' : '' ),
			'value'            => '',
			'autocomplete'     => $backup ? 'off' : 'one-time-code',
			'inputmode'        => $backup ? 'text' : 'numeric',
			'maxlength'        => $backup ? '24' : '12',
			'spellcheck'       => 'false',
			'autocapitalize'   => $backup ? 'characters' : 'off',
			'required'         => true,
			'aria-describedby' => 'ys2fa-error',
			'aria-invalid'     => $invalid ? 'true' : false,
		];
		return '<div class="ys2fa-field"><label class="' . esc_attr( self::css( $skin, 'label' ) ) . '" for="' . esc_attr( self::CODE_ID ) . '">' . esc_html( $label ) . '</label><input' . self::attrs( $attrs ) . '></div>';
	}

	/** 信寄到哪裡、什麼時候寄的。 @param array<string,mixed> $client YSEmailCode 給的。 */
	public static function mail_line( array $client ): string {
		if ( empty( $client['to'] ) || empty( $client['sent_at'] ) ) {
			return '';
		}
		return '<p class="ys2fa-lead">' . esc_html( sprintf( /* translators: 1: masked email address, 2: time */ __( '驗證碼已經寄到 %1$s（%2$s 寄出，10 分鐘內有效）。沒看到的話，也找一下垃圾信件。', 'ys-admin-menu' ), (string) $client['to'], wp_date( 'H:i', (int) $client['sent_at'] ) ) ) . '</p>';
	}

	/** 重寄。剩幾秒由伺服器算，不受訪客電腦時間不準的影響；沒有 JavaScript 時按鈕照樣能按，太早按不會再寄。 */
	public static function resend( string $skin, array $client, string $name, string $value ): string {
		$wait = max( 0, min( 60, (int) ( $client['resend_at'] ?? 0 ) - time() ) );
		return '<p class="ys2fa-resend">' . self::button(
			$skin,
			'link',
			__( '重寄驗證碼', 'ys-admin-menu' ),
			[ 'name' => $name, 'value' => $value, 'formnovalidate' => true, 'data-ys2fa-wait' => $wait > 0 ? (string) $wait : false ]
		) . '<span class="ys2fa-hint" data-ys2fa-wait-text>' . ( $wait > 0 ? esc_html__( '寄出 60 秒後才能重寄', 'ys-admin-menu' ) : '' ) . '</span></p>';
	}

	/** 通行密鑰按鈕：瀏覽器問完之後把結果放進隱藏欄位、送出表單。 @param string $mode get（驗證）／create（建立）。 */
	public static function passkey( string $skin, string $mode, string $text, array $client, string $submit_name, string $submit_value ): string {
		$options = $client['options'] ?? null;
		$html    = '<input type="hidden" name="' . esc_attr( YSTwoFactorScreen::FIELD_PASSKEY ) . '" value="">';
		if ( is_array( $options ) ) {
			$html .= '<p class="ys2fa-submit" data-ys2fa-js hidden>' . self::button(
				$skin,
				'primary',
				$text,
				[
					'type'                => 'button',
					'data-ys2fa-passkey'  => $mode,
					'data-ys2fa-options'  => (string) wp_json_encode( $options ),
					'data-ys2fa-do-name'  => $submit_name,
					'data-ys2fa-do-value' => $submit_value,
				]
			) . '</p>';
		}
		return $html . '<noscript><p class="ys2fa-lead">' . esc_html__( '通行密鑰要開啟 JavaScript 才能用，請換一種方式。', 'ys-admin-menu' ) . '</p></noscript>';
	}
}
