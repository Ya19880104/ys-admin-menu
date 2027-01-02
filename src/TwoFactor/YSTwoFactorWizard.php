<?php
/**
 * 設定精靈（v1.13.0）：選方式 → 驗一次 → 收好備援碼。登入頁、後台、會員中心共用同一份流程。
 *
 * 對象只看呼叫的人傳進來的使用者（目前登入的人、或挑戰裡的人），表單裡不收使用者編號。
 *
 * 第一種方式設定成功的那一刻就登出其他裝置：在這之前登入的裝置都沒有驗過第二步。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSSecretBox;
use YangSheep\AdminMenu\TwoFactor\Methods\YSEmailCode;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorWizard {

	/** 精靈的送出鈕。表單裡有這個欄位就是精靈的一步。 */
	public const FIELD = 'ys2fa_wizard';

	/** 通行密鑰的名稱。 */
	public const FIELD_NAME = 'ys2fa_name';

	/** 「我已經存好」。 */
	public const FIELD_SAVED = 'ys2fa_saved';

	/** 同一組設定碼最多錯幾次；超過要重寄。 */
	private const MAX_TRIES = 5;

	/**
	 * 開始。
	 *
	 * @param array{method?:string,forced?:bool} $args method：直接從某一種開始；forced：必須設定完才能繼續（不顯示「稍後再設」）。
	 * @return array<string,mixed> 狀態，呼叫的人保管（登入中放在挑戰裡，已登入放在使用者資料）。裡面有還沒存檔的秘鑰，不可以送到瀏覽器。
	 */
	public static function start( \WP_User $user, array $args = [] ): array {
		$state  = [ 'step' => 'choose', 'forced' => ! empty( $args['forced'] ), 'method' => '', 'error' => '' ];
		$method = (string) ( $args['method'] ?? '' );
		return '' !== $method ? self::pick( $user, $state, $method ) : $state;
	}

	/**
	 * 處理送出的這一步。呼叫的人先驗過防偽代碼與身分。
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $post  wp_unslash() 過的表單內容。
	 * @return array{state:array<string,mixed>,done:bool,method:string} done：備援碼也收好了，整個完成；method：剛設定好的方式。
	 */
	public static function handle( \WP_User $user, array $state, array $post ): array {
		$action         = is_string( $post[ self::FIELD ] ?? null ) ? $post[ self::FIELD ] : '';
		$state['error'] = '';
		$step           = (string) ( $state['step'] ?? 'choose' );
		if ( 'backup' === $step ) {
			if ( 'finish' !== $action ) {
				return self::result( $state );
			}
			if ( empty( $post[ self::FIELD_SAVED ] ) ) {
				$state['error'] = __( '請先把備援碼存起來，再勾選「我已經存好」。', 'ys-admin-menu' );
				return self::result( $state );
			}
			return self::result( [ 'step' => 'done', 'method' => $state['method'], 'forced' => ! empty( $state['forced'] ) ], true );
		}
		if ( str_starts_with( $action, 'pick:' ) ) {
			return self::result( self::pick( $user, $state, substr( $action, 5 ) ) );
		}
		if ( 'setup' !== $step || 'back' === $action ) {
			return self::result( [ 'step' => 'choose', 'method' => '', 'm' => [], 'client' => [] ] + $state );
		}
		if ( 'resend' === $action ) {
			return self::result( self::prepare( $user, $state, (string) $state['method'] ) );
		}
		return self::verify( $user, $state, $post );
	}

	/**
	 * 目前這一步的畫面（不含外殼）。
	 *
	 * @param array<string,mixed> $state
	 * @param array{action:string,hidden:array<string,string>,later_url?:string,days_left?:int,cancel?:array{0:string,1:string}} $form 表單送去哪裡、要帶的隱藏欄位。
	 *        later_url：「稍後再設」去哪裡；沒給就不顯示。days_left：緩衝還剩幾天。cancel：「取消」送出鈕的名稱與值（已經有別的方式的人用）。
	 */
	public static function render( \WP_User $user, array $state, array $form, string $skin ): string {
		$skin  = YSTwoFactorParts::skin( $skin );
		$step  = in_array( $state['step'] ?? '', [ 'setup', 'backup' ], true ) ? (string) $state['step'] : 'choose';
		$html  = '<form class="ys2fa ys2fa--' . esc_attr( $skin ) . ' ys2fa-wizard" method="post" action="' . esc_url( (string) ( $form['action'] ?? '' ) ) . '" autocomplete="off" data-ys2fa-form data-ys2fa-step="' . esc_attr( $step ) . '">';
		$html .= YSTwoFactorParts::hidden( (array) ( $form['hidden'] ?? [] ) );
		if ( 'backup' !== $step || '' !== (string) ( $state['method'] ?? '' ) ) { // 只是重新產生備援碼時沒有前兩步
			$html .= self::steps( $step, YSBackupCodes::left( (int) $user->ID ) < 1 );
		}
		if ( 'backup' !== $step && (int) ( $form['days_left'] ?? 0 ) > 0 ) {
			$html .= '<p class="ys2fa-hint">' . esc_html( sprintf( /* translators: %d: days */ __( '還有 %d 天可以設定，過了之後要先設好才能登入。', 'ys-admin-menu' ), (int) $form['days_left'] ) ) . '</p>';
		}
		$html .= YSTwoFactorParts::error( (string) ( $state['error'] ?? '' ) );
		if ( 'setup' === $step ) {
			$html .= self::setup_body( $user, $state, $skin, ! isset( $form['cancel'] ) );
		} elseif ( 'backup' === $step ) {
			$html .= self::backup_body( $user, $state, $skin );
		} else {
			$html .= self::choose_body( $user, $skin );
		}
		if ( isset( $form['cancel'] ) && 'backup' !== $step ) {
			$html .= '<p class="ys2fa-cancel">' . YSTwoFactorParts::button( $skin, 'link', __( '取消', 'ys-admin-menu' ), [ 'name' => $form['cancel'][0], 'value' => $form['cancel'][1], 'formnovalidate' => true ] ) . '</p>';
		}
		$later = (string) ( $form['later_url'] ?? '' );
		if ( '' !== $later && 'backup' !== $step && empty( $state['forced'] ) ) {
			$html .= '<p class="ys2fa-cancel"><a class="ys2fa-link" href="' . esc_url( $later ) . '" data-ys2fa-later>' . esc_html__( '稍後再設', 'ys-admin-menu' ) . '</a></p>';
		}
		return $html . '</form>';
	}

	/* ─────────────────────────── 每一步 ─────────────────────────── */

	private static function pick( \WP_User $user, array $state, string $method ): array {
		if ( ! in_array( $method, YSTwoFactorPolicy::allowed_methods( $user ), true ) ) {
			return [ 'step' => 'choose', 'method' => '', 'error' => __( '這種方式現在不能設定，請選其他的。', 'ys-admin-menu' ) ] + $state;
		}
		// 選了別種再選回來時不沿用上一次的秘鑰。Email 例外：剛寄過的那封還能用，換來換去不會一直寄信。
		$same = 'email' === $method ? (array) ( $state['mail'] ?? [] ) : ( $method === ( $state['method'] ?? '' ) ? (array) ( $state['m'] ?? [] ) : [] );
		return self::prepare( $user, [ 'm' => $same, 'client' => [] ] + $state, $method );
	}

	private static function prepare( \WP_User $user, array $state, string $method ): array {
		$class  = YSTwoFactorMethods::get( $method );
		$ready  = null === $class ? new \WP_Error( 'ys_2fa_unavailable', __( '這種方式現在不能設定，請選其他的。', 'ys-admin-menu' ) ) : $class::enroll( $user, (array) ( $state['m'] ?? [] ) );
		if ( is_wp_error( $ready ) ) {
			$state['error'] = $ready->get_error_message();
			// 正在輸入驗證碼時重寄失敗：留在原地，之前那封可能還能用。
			return 'setup' === ( $state['step'] ?? '' ) && $method === ( $state['method'] ?? '' ) ? $state : [ 'step' => 'choose', 'method' => '', 'm' => [], 'client' => [] ] + $state;
		}
		return [
			'step'   => 'setup',
			'method' => $method,
			'm'      => $ready['state'],
			// 秘鑰要顯示的時候再從加密的狀態算，不另外存一份看得懂的。
			'client' => 'totp' === $method ? [] : $ready['client'],
			'mail'   => 'email' === $method ? $ready['state'] : ( $state['mail'] ?? [] ),
			'tries'  => 'email' === $method && $ready['state'] === ( $state['mail'] ?? null ) ? (int) ( $state['tries'] ?? 0 ) : 0,
		] + $state;
	}

	private static function verify( \WP_User $user, array $state, array $post ): array {
		$user_id = (int) $user->ID;
		$method  = (string) $state['method'];
		$class   = YSTwoFactorMethods::get( $method );
		if ( null === $class || ! in_array( $method, YSTwoFactorPolicy::allowed_methods( $user ), true ) ) {
			return self::result( self::pick( $user, $state, '' ) );
		}
		if ( (int) ( $state['tries'] ?? 0 ) >= self::MAX_TRIES ) {
			$state['error'] = __( '錯太多次了，請重寄驗證碼再試。', 'ys-admin-menu' );
			return self::result( $state );
		}
		$first = [] === YSTwoFactorPolicy::usable_methods( $user, true ); // 原本的全部失效、重新設定的也算
		$input = YSTwoFactorScreen::input( $post );
		$check = $class::enroll_check( $user, (array) ( $state['m'] ?? [] ), [ 'code' => $input['code'], 'passkey' => $input['passkey'], 'name' => $post[ self::FIELD_NAME ] ?? '' ] );
		if ( is_wp_error( $check ) ) {
			// 只有 Email 需要限制：秘鑰與通行密鑰本來就在他手上，猜對也沒有多得到什麼。
			if ( 'email' === $method && 'ys_2fa_wrong' === $check->get_error_code() ) {
				$state['tries'] = (int) ( $state['tries'] ?? 0 ) + 1;
			}
			if ( 'passkey' === $method ) {
				$state = self::prepare( $user, [ 'm' => [] ] + $state, $method ); // 同一個挑戰不給第二次
			}
			$state['error'] = $check->get_error_message();
			return self::result( $state );
		}
		// 精靈只有本人用得到；登入到一半設定的，目前使用者還是訪客。
		YSTwoFactor::log( '2fa_method_added', $user, [ 'actor' => $user, 'args' => [ 'method' => $method ] ] );
		/* translators: %s: name of the method */
		YSTwoFactorMail::changed( $user, sprintf( __( '設定了%s。', 'ys-admin-menu' ), $class::label() ) );
		if ( $first ) {
			self::sign_out_others( $user );
		}
		$state = [ 'step' => 'done', 'method' => $method, 'forced' => ! empty( $state['forced'] ), 'error' => '' ];
		if ( YSBackupCodes::left( $user_id ) > 0 ) {
			return self::result( $state, true );
		}
		return self::result( self::with_backup_codes( $user, $state ) );
	}

	/** 產生備援碼並換到「收好備援碼」這一步（重新產生備援碼也用）。舊的全部作廢。 */
	public static function with_backup_codes( \WP_User $user, array $state ): array {
		$codes = YSBackupCodes::generate( (int) $user->ID );
		YSTwoFactor::log( '2fa_backup_generated', $user, [ 'actor' => $user, 'args' => [ 'left' => count( $codes ) ] ] );
		return [ 'step' => 'backup', 'codes' => YSSecretBox::seal( (string) wp_json_encode( $codes ), self::codes_purpose( $user ) ), 'error' => '' ] + $state;
	}

	private static function sign_out_others( \WP_User $user ): void {
		$user_id  = (int) $user->ID;
		$sessions = \WP_Session_Tokens::get_instance( $user_id );
		$token    = get_current_user_id() === $user_id ? wp_get_session_token() : '';
		if ( '' !== $token ) {
			$sessions->destroy_others( $token );
		} else {
			$sessions->destroy_all();
		}
		/** 見 YSTwoFactor::reset_user()。 */
		do_action( 'ys_admin_menu_2fa_sessions_revoked', $user_id );
	}

	/** @return array{state:array<string,mixed>,done:bool,method:string} */
	private static function result( array $state, bool $done = false ): array {
		return [ 'state' => $state, 'done' => $done, 'method' => in_array( $state['step'], [ 'backup', 'done' ], true ) ? (string) $state['method'] : '' ];
	}

	private static function codes_purpose( \WP_User $user ): string {
		return 'backup-show:' . (int) $user->ID;
	}

	/* ─────────────────────────── 畫面 ─────────────────────────── */

	/** @param bool $codes 這次會不會產生備援碼；已經有的人不會。 */
	private static function steps( string $step, bool $codes ): string {
		$names = [ 'choose' => __( '選方式', 'ys-admin-menu' ), 'setup' => __( '驗證一次', 'ys-admin-menu' ), 'backup' => __( '存備援碼', 'ys-admin-menu' ) ];
		if ( ! $codes && 'backup' !== $step ) {
			unset( $names['backup'] );
		}
		$html = '';
		foreach ( $names as $key => $name ) {
			$html .= '<li' . ( $key === $step ? ' aria-current="step"' : '' ) . '>' . esc_html( $name ) . '</li>';
		}
		return '<ol class="ys2fa-steps">' . $html . '</ol>';
	}

	private static function choose_body( \WP_User $user, string $skin ): string {
		$texts = [
			'totp'    => __( '用手機的 Google 或 Microsoft Authenticator 掃一次，之後登入時輸入 App 上的 6 位數字。', 'ys-admin-menu' ),
			'passkey' => __( '用指紋、臉部或裝置的 PIN，不用打字。', 'ys-admin-menu' ),
			/* translators: %s: masked email address */
			'email'   => sprintf( __( '登入時寄 6 位數字到 %s。信箱被盜時擋不住，能用上面的方式就優先用。', 'ys-admin-menu' ), YSEmailCode::masked( $user ) ),
		];
		$html = '';
		foreach ( YSTwoFactorPolicy::allowed_methods( $user ) as $method ) {
			$html .= '<li' . ( 'passkey' === $method ? ' data-ys2fa-needs-passkey' : '' ) . '><button type="submit" class="ys2fa-choice" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( 'pick:' . $method ) . '">'
				. '<strong>' . esc_html( YSTwoFactorMethods::label( $method ) ) . '</strong><span>' . esc_html( $texts[ $method ] ?? '' ) . '</span></button></li>';
		}
		if ( '' === $html ) {
			return '<p class="ys2fa-lead">' . esc_html__( '網站現在沒有開放可以設定的方式，請聯絡網站管理員。', 'ys-admin-menu' ) . '</p>';
		}
		return '<ul class="ys2fa-choices">' . $html . '</ul>';
	}

	private static function setup_body( \WP_User $user, array $state, string $skin, bool $can_go_back ): string {
		$method = (string) $state['method'];
		$client = (array) ( $state['client'] ?? [] );
		$bad    = '' !== (string) ( $state['error'] ?? '' );
		$enable = '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', __( '驗證並啟用', 'ys-admin-menu' ), [ 'name' => self::FIELD, 'value' => 'verify' ] ) . '</p>';
		$back   = ! $can_go_back ? '' : '<p class="ys2fa-cancel">' . YSTwoFactorParts::button( $skin, 'link', __( '選其他方式', 'ys-admin-menu' ), [ 'name' => self::FIELD, 'value' => 'back', 'formnovalidate' => true ] ) . '</p>';
		if ( 'totp' === $method ) {
			$ready = YSTwoFactorMethods::get( 'totp' )::enroll( $user, (array) ( $state['m'] ?? [] ) );
			if ( is_wp_error( $ready ) ) {
				return YSTwoFactorParts::notice( $ready->get_error_message() ) . $back;
			}
			return self::qr( $skin, $ready['client'] ) . YSTwoFactorParts::code( $skin, __( '掃完後，輸入 App 顯示的 6 位數字', 'ys-admin-menu' ), false, $bad ) . $enable . $back;
		}
		if ( 'email' === $method ) {
			return YSTwoFactorParts::mail_line( $client ) . YSTwoFactorParts::code( $skin, __( '輸入信裡的 6 位數字', 'ys-admin-menu' ), false, $bad ) . $enable
				. YSTwoFactorParts::resend( $skin, $client, self::FIELD, 'resend' ) . $back;
		}
		return '<p class="ys2fa-lead">' . esc_html__( '按下面的按鈕，再照裝置的指示用指紋、臉部或 PIN 確認。', 'ys-admin-menu' ) . '</p>'
			. '<div class="ys2fa-field"><label class="' . esc_attr( YSTwoFactorParts::css( $skin, 'label' ) ) . '" for="ys2fa-name">' . esc_html__( '取個名字（可以不填）', 'ys-admin-menu' ) . '</label><input'
			. YSTwoFactorParts::attrs( [ 'type' => 'text', 'id' => 'ys2fa-name', 'name' => self::FIELD_NAME, 'class' => YSTwoFactorParts::css( $skin, 'input' ), 'maxlength' => '40', 'placeholder' => __( '例如：我的手機', 'ys-admin-menu' ) ] ) . '></div>'
			. YSTwoFactorParts::passkey( $skin, 'create', __( '建立通行密鑰', 'ys-admin-menu' ), $client, self::FIELD, 'verify' ) . $back;
	}

	/** QR code 在瀏覽器裡畫，秘鑰不會送到別的地方；旁邊一定有可以手動輸入的。 */
	private static function qr( string $skin, array $client ): string {
		$uri = (string) $client['uri'];
		return '<p class="ys2fa-lead">' . esc_html__( '打開驗證器 App，按「＋」掃這個 QR code。', 'ys-admin-menu' ) . '</p>'
			. '<div class="ys2fa-qr" data-ys2fa-qr' . YSTwoFactorParts::attrs( [ 'data-uri' => $uri, 'data-src' => YSTwoFactorAssets::url( 'qr' ), 'data-label' => __( '設定驗證器 App 的 QR code', 'ys-admin-menu' ) ] ) . ' hidden></div>'
			. '<p class="ys2fa-open"><a class="ys2fa-link" href="' . esc_url( $uri, [ 'otpauth' ] ) . '">' . esc_html__( '驗證器 App 就在這支手機上：直接打開', 'ys-admin-menu' ) . '</a></p>'
			. '<div class="ys2fa-secret"><span class="ys2fa-hint">' . esc_html__( '不能掃的話，在 App 裡選「輸入設定金鑰」，貼上：', 'ys-admin-menu' ) . '</span>'
			. '<code data-ys2fa-copy-source>' . esc_html( (string) $client['secret'] ) . '</code>'
			. YSTwoFactorParts::button( $skin, 'link', __( '複製', 'ys-admin-menu' ), [ 'type' => 'button', 'data-ys2fa-copy' => true, 'hidden' => true ] ) . '</div>';
	}

	private static function backup_body( \WP_User $user, array $state, string $skin ): string {
		$codes = json_decode( (string) YSSecretBox::open( $state['codes'] ?? null, self::codes_purpose( $user ) ), true );
		$items = '';
		foreach ( is_array( $codes ) ? $codes : [] as $code ) {
			$items .= '<li><code>' . esc_html( (string) $code ) . '</code></li>';
		}
		if ( '' === $items ) {
			return '<p class="ys2fa-lead">' . esc_html__( '備援碼沒有顯示成功。兩步驟已經啟用，請按完成，再到自己的兩步驟設定重新產生一組。', 'ys-admin-menu' ) . '</p>'
				. YSTwoFactorParts::hidden( [ self::FIELD_SAVED => '1' ] )
				. '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', __( '完成', 'ys-admin-menu' ), [ 'name' => self::FIELD, 'value' => 'finish' ] ) . '</p>';
		}
		$tools = '';
		foreach ( [ 'download' => __( '下載', 'ys-admin-menu' ), 'copy' => __( '複製', 'ys-admin-menu' ), 'print' => __( '列印', 'ys-admin-menu' ) ] as $tool => $text ) {
			$tools .= YSTwoFactorParts::button( $skin, 'small', $text, [ 'type' => 'button', 'data-ys2fa-backup' => $tool ] );
		}
		$site = YSTwoFactorSettings::issuer();
		return '<p class="ys2fa-lead">' . esc_html__( '手機不見、收不到驗證碼時，用其中一組登入。每組只能用一次，按完成之後就不會再顯示。', 'ys-admin-menu' ) . '</p>'
			. '<div class="ys2fa-print" data-ys2fa-codes' . YSTwoFactorParts::attrs( [ 'data-title' => sprintf( /* translators: 1: site name, 2: account */ __( '%1$s 的兩步驟備援碼（帳號：%2$s）', 'ys-admin-menu' ), $site, (string) $user->user_login ), 'data-file' => 'backup-codes.txt' ] ) . '>'
			. '<p class="ys2fa-print__title">' . esc_html( sprintf( /* translators: 1: site name, 2: account */ __( '%1$s 的兩步驟備援碼（帳號：%2$s）', 'ys-admin-menu' ), $site, (string) $user->user_login ) ) . '</p>'
			. '<ul class="ys2fa-codes">' . $items . '</ul></div>'
			. '<p class="ys2fa-tools" data-ys2fa-js hidden>' . $tools . '<span class="ys2fa-hint" role="status" data-ys2fa-tool-status></span></p>'
			. '<p class="ys2fa-check"><label><input type="checkbox" name="' . esc_attr( self::FIELD_SAVED ) . '" value="1" required data-ys2fa-saved> <span>' . esc_html__( '我已經存好', 'ys-admin-menu' ) . '</span></label></p>'
			. '<p class="ys2fa-submit">' . YSTwoFactorParts::button( $skin, 'primary', __( '完成', 'ys-admin-menu' ), [ 'name' => self::FIELD, 'value' => 'finish', 'data-ys2fa-finish' => true ] ) . '</p>';
	}
}
