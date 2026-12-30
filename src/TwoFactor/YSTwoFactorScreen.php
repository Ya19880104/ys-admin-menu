<?php
/**
 * 第二步頁的畫面（v1.13.0）：只負責顯示，流程在 YSTwoFactorLogin。
 *
 * 整頁只有一張表單、好幾顆送出鈕，沒有 JavaScript 也能用 App 碼、Email 碼、備援碼。「驗證」一定是第一顆：
 * 在輸入框按 Enter，瀏覽器送的是排最前面的那一顆。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Login\YSLoginPage;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorScreen {

	/** 按了哪一顆：verify、switch:<方式>、send、cancel。 */
	public const FIELD_DO = 'ys2fa_do';

	public const FIELD_CHALLENGE = 'ys2fa_challenge';

	public const FIELD_CSRF = 'ys2fa_csrf';

	public const FIELD_METHOD = 'ys2fa_method';

	public const FIELD_CODE = 'ys2fa_code';

	public const FIELD_PASSKEY = 'ys2fa_passkey';

	public const FIELD_REMEMBER = 'ys2fa_remember';

	/** 正在顯示的標題（自訂登入頁的卡片標題也用它）。 */
	private static string $title = '';

	/** 目前這一頁的標題；還沒開始印時是預設的。 */
	public static function title(): string {
		return '' !== self::$title ? self::$title : self::title_for( 'login' );
	}

	/** 各種用途的標題。 */
	public static function title_for( string $purpose ): string {
		$titles = [
			'setup'   => __( '先確認是你本人', 'ys-admin-menu' ),
			'confirm' => __( '再確認一次是你本人', 'ys-admin-menu' ),
			'wizard'  => __( '設定兩步驟登入', 'ys-admin-menu' ),
		];
		return $titles[ $purpose ] ?? __( '兩步驟驗證', 'ys-admin-menu' );
	}

	/**
	 * 印出整頁（含外殼）。呼叫的人先送好不快取的標頭，印完自己結束。
	 *
	 * @param string $shell login（wp-login.php 的樣子）／front（獨立的前台頁，不載入佈景與其他外掛的程式）。
	 * @param string $body  render() 或 YSTwoFactorWizard::render() 的結果。
	 * @param array{title?:string,interim?:bool} $args
	 */
	public static function page( string $shell, string $body, array $args = [] ): void {
		self::$title = (string) ( $args['title'] ?? '' );
		// wp-login.php 的外殼函式只有在那個檔案裡才有；別處叫到時用前台外殼，不會整頁壞掉。
		if ( 'login' === $shell && function_exists( 'login_header' ) && function_exists( 'login_footer' ) ) {
			self::login_page( $body, ! empty( $args['interim'] ) );
			return;
		}
		self::front_page( $body );
	}

	/**
	 * 第二步的表單（不含外殼）。
	 *
	 * @param array{
	 *     action:string, challenge:string, csrf:string, purpose:string,
	 *     methods:string[], method:string, client:array<string,mixed>,
	 *     error?:string, notice?:string, remember_days?:int, cancel_url?:string, cancel_to?:string, account?:string, interim?:bool,
	 *     hidden?:array<string,string>
	 * } $view methods 可以含 backup。method：現在顯示哪一種。client：該方式給瀏覽器的資料。account：遮過的帳號名稱。
	 *   hidden：表單要多帶的欄位（後台與會員中心的再確認用）。cancel_url：「取消」做成連結時去哪裡。
	 *   cancel_to：按「取消」送出之後會回到哪一頁（例如結帳頁），只用來決定文字，不放進頁面。
	 */
	public static function render( array $view, string $skin ): string {
		$skin    = YSTwoFactorParts::skin( $skin );
		$methods = array_values( array_filter( (array) ( $view['methods'] ?? [] ), 'is_string' ) );
		$method  = (string) ( $view['method'] ?? '' );
		$client  = (array) ( $view['client'] ?? [] );
		$purpose = (string) ( $view['purpose'] ?? 'login' );
		$hidden  = (array) ( $view['hidden'] ?? [] ) + [
			self::FIELD_CHALLENGE => (string) ( $view['challenge'] ?? '' ),
			self::FIELD_CSRF      => (string) ( $view['csrf'] ?? '' ),
			self::FIELD_METHOD    => $method,
		];
		if ( ! empty( $view['interim'] ) ) {
			$hidden['interim-login'] = '1';
		}
		$html  = '<form class="ys2fa ys2fa--' . esc_attr( $skin ) . '" method="post" action="' . esc_url( (string) ( $view['action'] ?? '' ) ) . '" autocomplete="off" data-ys2fa-form>';
		$html .= YSTwoFactorParts::hidden( $hidden );
		$html .= self::intro( $purpose, (string) ( $view['account'] ?? '' ) );
		$html .= YSTwoFactorParts::notice( (string) ( $view['notice'] ?? '' ) );
		$html .= YSTwoFactorParts::error( (string) ( $view['error'] ?? '' ) );
		$html .= self::method_body( $skin, $method, $client, $view, in_array( $purpose, [ 'login', 'session' ], true ) ? (int) ( $view['remember_days'] ?? 0 ) : 0 );
		$html .= self::others( $skin, $methods, $method );
		$html .= self::cancel( $skin, (string) ( $view['cancel_url'] ?? '' ), $purpose, '' !== (string) ( $view['cancel_to'] ?? '' ) );
		return $html . '</form>';
	}

	/**
	 * 把送出的表單整理成固定的樣子。
	 *
	 * @param array<string,mixed> $post wp_unslash() 過的 $_POST。
	 * @return array{do:string,to:string,method:string,code:string,passkey:string,remember:bool,challenge:string,csrf:string}
	 *         do：verify／switch／send／cancel。to：switch 時要換去的方式。
	 */
	public static function input( array $post ): array {
		$text = static function ( string $key, int $max ) use ( $post ): string {
			$value = $post[ $key ] ?? '';
			return is_string( $value ) && strlen( $value ) <= $max ? trim( $value ) : '';
		};
		$known  = array_merge( YSTwoFactorSettings::METHODS, [ 'backup' ] );
		$parts  = explode( ':', $text( self::FIELD_DO, 40 ), 2 );
		$to     = $parts[1] ?? '';
		$method = $text( self::FIELD_METHOD, 20 );
		$do     = in_array( $parts[0], [ 'verify', 'switch', 'send', 'cancel' ], true ) ? $parts[0] : 'verify';
		if ( 'switch' === $do && ! in_array( $to, $known, true ) ) {
			$do = 'verify';
		}
		return [
			'do'        => $do,
			'to'        => 'switch' === $do ? $to : '',
			'method'    => in_array( $method, $known, true ) ? $method : '',
			'code'      => $text( self::FIELD_CODE, 100 ),
			'passkey'   => $text( self::FIELD_PASSKEY, 65536 ),
			'remember'  => ! empty( $post[ self::FIELD_REMEMBER ] ),
			'challenge' => $text( self::FIELD_CHALLENGE, 200 ),
			'csrf'      => $text( self::FIELD_CSRF, 200 ),
		];
	}

	/* ─────────────────────────── 表單內容 ─────────────────────────── */

	private static function intro( string $purpose, string $account ): string {
		$texts = [
			'session' => __( '進後台之前，先完成兩步驟驗證。', 'ys-admin-menu' ),
			'setup'   => __( '這個帳號要設定兩步驟登入才能繼續。先用下面的方式確認是你本人，接著就能設定。', 'ys-admin-menu' ),
			'confirm' => __( '改兩步驟的設定之前，再驗證一次。', 'ys-admin-menu' ),
		];
		$html  = '' === $account ? '' : '<p class="ys2fa-account">' . esc_html( sprintf( /* translators: %s: masked account name */ __( '帳號：%s', 'ys-admin-menu' ), $account ) ) . '</p>';
		return $html . ( isset( $texts[ $purpose ] ) ? '<p class="ys2fa-lead">' . esc_html( $texts[ $purpose ] ) . '</p>' : '' );
	}

	private static function method_body( string $skin, string $method, array $client, array $view, int $remember_days ): string {
		$invalid  = '' !== (string) ( $view['error'] ?? '' );
		$remember = $remember_days < 1 ? '' : '<p class="ys2fa-check"><label><input type="checkbox" name="' . esc_attr( self::FIELD_REMEMBER ) . '" value="1"> <span>' . esc_html( sprintf( /* translators: %d: days */ __( '這台裝置 %d 天內不用再驗證', 'ys-admin-menu' ), $remember_days ) ) . '</span></label></p>';
		$verify   = '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', __( '驗證', 'ys-admin-menu' ), [ 'name' => self::FIELD_DO, 'value' => 'verify' ] ) . '</p>';
		switch ( $method ) {
			case 'totp':
				return YSTwoFactorParts::code( $skin, __( '打開手機的驗證器 App，輸入 6 位數字', 'ys-admin-menu' ), false, $invalid ) . $remember . $verify;
			case 'backup':
				return YSTwoFactorParts::code( $skin, __( '輸入一組備援碼', 'ys-admin-menu' ), true, $invalid ) . $remember . $verify
					. '<p class="ys2fa-hint">' . esc_html__( '每一組只能用一次。備援碼也找不到時，請網站管理員幫你重設。', 'ys-admin-menu' ) . '</p>';
			case 'email':
				$mail = YSTwoFactorParts::mail_line( $client );
				if ( '' === $mail ) {
					// 還沒寄、或沒寄成功：先給寄信的按鈕，不放一個永遠填不對的輸入框。
					return '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', $invalid ? __( '再寄一次', 'ys-admin-menu' ) : __( '寄驗證碼到我的 Email', 'ys-admin-menu' ), [ 'name' => self::FIELD_DO, 'value' => 'send' ] ) . '</p>';
				}
				return $mail . YSTwoFactorParts::code( $skin, __( '輸入信裡的 6 位數字', 'ys-admin-menu' ), false, $invalid ) . $remember . $verify . YSTwoFactorParts::resend( $skin, $client, self::FIELD_DO, 'send' );
			case 'passkey':
				if ( ! isset( $client['options'] ) ) {
					return '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', __( '再試一次', 'ys-admin-menu' ), [ 'name' => self::FIELD_DO, 'value' => 'switch:passkey' ] ) . '</p>';
				}
				return '<p class="ys2fa-lead">' . esc_html__( '用指紋、臉部或裝置的 PIN 確認是你本人。', 'ys-admin-menu' ) . '</p>' . $remember
					. YSTwoFactorParts::passkey( $skin, 'get', __( '用通行密鑰驗證', 'ys-admin-menu' ), $client, self::FIELD_DO, 'verify' );
		}
		return '<p class="ys2fa-lead">' . esc_html__( '現在沒有可以用的驗證方式，請聯絡網站管理員。', 'ys-admin-menu' ) . '</p>';
	}

	/** 其他方式。 @param string[] $methods */
	private static function others( string $skin, array $methods, string $current ): string {
		$texts = [
			'totp'    => __( '改用驗證器 App', 'ys-admin-menu' ),
			'passkey' => __( '改用通行密鑰', 'ys-admin-menu' ),
			'email'   => __( '改用 Email 驗證碼', 'ys-admin-menu' ),
			'backup'  => __( '改用備援碼', 'ys-admin-menu' ),
		];
		$html  = '';
		foreach ( $methods as $method ) {
			if ( $method !== $current && isset( $texts[ $method ] ) ) {
				$html .= '<li>' . YSTwoFactorParts::button( $skin, 'link', $texts[ $method ], [ 'name' => self::FIELD_DO, 'value' => 'switch:' . $method, 'formnovalidate' => true ] ) . '</li>';
			}
		}
		return '' === $html ? '' : '<ul class="ys2fa-others">' . $html . '</ul>';
	}

	/** @param bool $back 取消之後回到原本那一頁（結帳途中登入的人可以改用訪客結帳），不是回登入頁。 */
	private static function cancel( string $skin, string $url, string $purpose, bool $back ): string {
		$text = __( '取消', 'ys-admin-menu' );
		if ( ! in_array( $purpose, [ 'session', 'confirm' ], true ) ) {
			if ( $back ) {
				$text = __( '取消，回到上一頁', 'ys-admin-menu' );
			} elseif ( 'login' === $skin ) {
				$text = __( '取消，回到登入', 'ys-admin-menu' );
			}
		}
		return '<p class="ys2fa-cancel">' . ( '' !== $url
			? '<a class="ys2fa-link" href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>'
			: YSTwoFactorParts::button( $skin, 'link', $text, [ 'name' => self::FIELD_DO, 'value' => 'cancel', 'formnovalidate' => true ] ) ) . '</p>';
	}

	/* ─────────────────────────── 外殼 ─────────────────────────── */

	private static function login_page( string $body, bool $interim ): void {
		YSTwoFactorAssets::enqueue( 'login' );
		if ( $interim ) {
			$GLOBALS['interim_login'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 登入逾時的小視窗，跟核心自己的登入表單一樣
		}
		// 換語言會用 GET 重新整理，把進行中的驗證丟掉。
		add_filter( 'login_display_language_dropdown', '__return_false', 99 );
		// 自訂登入頁的卡片自己有標題。
		$head = YSLoginPage::is_enabled() ? '' : '<p class="ys2fa-login-title" aria-hidden="true">' . esc_html( self::title() ) . '</p>';
		login_header( esc_html( self::title() ), $head );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() 已跳脫
		login_footer( YSTwoFactorParts::CODE_ID );
	}

	/** 前台：不載入佈景與其他外掛的程式，也不出現任何後台網址。 */
	private static function front_page( string $body ): void {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php echo esc_attr( (string) get_bloginfo( 'charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="same-origin">
<title><?php echo esc_html( '' !== $site ? self::title() . ' - ' . $site : self::title() ); ?></title>
		<?php echo YSTwoFactorAssets::tags( 'front' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 標籤由 YSTwoFactorAssets 組好並跳脫 ?>
</head>
<body class="ys2fa-page">
<main class="ys2fa-page__card">
<p class="ys2fa-page__site"><?php echo esc_html( $site ); ?></p>
<h1 class="ys2fa-page__title"><?php echo esc_html( self::title() ); ?></h1>
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() 已跳脫 ?>
</main>
</body>
</html>
		<?php
	}
}
