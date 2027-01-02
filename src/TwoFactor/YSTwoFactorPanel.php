<?php
/**
 * 自己的兩步驟設定（v1.13.0）：已經設定的方式、通行密鑰清單、備援碼、信任的裝置。後台與會員中心共用。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\TwoFactor\Methods\YSEmailCode;
use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskey;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorPanel {

	/**
	 * 整塊內容。只給本人看；動作由 YSTwoFactorAjax 處理。
	 *
	 * @param string $skin admin／front。
	 */
	public static function render( \WP_User $user, string $skin ): string {
		YSTwoFactorAssets::enqueue( $skin );
		return self::draw( $user, [ 'skin' => $skin, 'scope' => 'panel', 'back' => self::here(), 'later' => false, 'days' => 0 ] );
	}

	/**
	 * 只有設定精靈那一塊（後台彈出來的那個用）。完成時在 document 上發 ys2fa:done，按「稍後再設」發 ys2fa:later。
	 *
	 * @param array{later?:bool,days_left?:int} $args
	 */
	public static function wizard( \WP_User $user, string $skin, array $args = [] ): string {
		YSTwoFactorAssets::enqueue( $skin );
		return self::draw( $user, [ 'skin' => $skin, 'scope' => 'wizard', 'back' => self::here(), 'later' => ! empty( $args['later'] ), 'days' => (int) ( $args['days_left'] ?? 0 ) ] );
	}

	/** 畫面的樣子從表單帶回來時清理一次；只影響長相與轉回哪一頁。 @param mixed $raw */
	public static function read_view( $raw ): array {
		$view = is_string( $raw ) && strlen( $raw ) < 65536 ? json_decode( $raw, true ) : null;
		$view = is_array( $view ) ? $view : [];
		return [
			'skin'  => 'admin' === ( $view['skin'] ?? '' ) ? 'admin' : 'front',
			'scope' => 'wizard' === ( $view['scope'] ?? '' ) ? 'wizard' : 'panel',
			'back'  => is_string( $view['back'] ?? null ) ? $view['back'] : '',
			'later' => ! empty( $view['later'] ),
			'days'  => max( 0, min( 365, (int) ( $view['days'] ?? 0 ) ) ),
		];
	}

	/**
	 * 照目前的狀態畫一次。
	 *
	 * @param array{skin:string,scope:string,back:string,later:bool,days:int} $view
	 */
	public static function draw( \WP_User $user, array $view ): string {
		$view['skin'] = 'admin' === $view['skin'] ? 'admin' : 'front';
		$draft        = YSTwoFactorDraft::get( (int) $user->ID );
		$flash        = (array) ( $draft['flash'] ?? [] );
		if ( [] !== $flash ) {
			unset( $draft['flash'] );
			YSTwoFactorDraft::set( (int) $user->ID, $draft ); // 訊息只顯示一次
		}
		$html = '<div class="ys2fa-panel ys2fa-panel--' . esc_attr( $view['skin'] ) . '" id="ys2fa" data-ys2fa-panel="' . esc_attr( $view['scope'] ) . '">' . self::flash( $flash );
		if ( 'off' === YSTwoFactorPolicy::rule( $user ) ) {
			return $html . '<p class="' . esc_attr( YSTwoFactorParts::css( $view['skin'], 'hint' ) ) . '">' . esc_html__( '網站沒有開放這個帳號設定兩步驟登入。', 'ys-admin-menu' ) . '</p></div>';
		}
		if ( isset( $draft['confirm'] ) ) {
			$html .= self::card( $view, YSTwoFactorScreen::title_for( 'confirm' ), YSTwoFactorConfirm::render( $user, $draft['confirm'], self::form( $view ), $view['skin'] ) );
		} elseif ( isset( $draft['wizard'] ) ) {
			$html .= self::wizard_card( $user, $view, $draft['wizard'] );
		} elseif ( ! YSTwoFactorUser::is_configured( (int) $user->ID ) ) {
			$html .= self::wizard_card( $user, $view, YSTwoFactorWizard::start( $user ) );
		} elseif ( 'panel' === $view['scope'] ) {
			$html .= self::methods( $user, $view ) . self::backup( $user, $view ) . self::devices( $user, $view );
		}
		return $html . '</div>';
	}

	/* ─────────────────────────── 區塊 ─────────────────────────── */

	private static function wizard_card( \WP_User $user, array $view, array $state ): string {
		$codes = 'backup' === ( $state['step'] ?? '' ) && '' === ( $state['method'] ?? '' );
		$form  = self::form( $view ) + [ 'later_url' => $view['later'] ? '#ys2fa-later' : '', 'days_left' => $view['days'] ];
		if ( YSTwoFactorUser::is_configured( (int) $user->ID ) ) {
			$form['cancel'] = [ YSTwoFactorAjax::FIELD_ACT, 'cancel' ]; // 只是要多加一種：可以直接回到清單
		}
		$html  = YSTwoFactorWizard::render( $user, $state, $form, $view['skin'] );
		// 彈出來的精靈外框由放它的頁面負責。
		return 'wizard' === $view['scope'] ? $html : self::card( $view, $codes ? __( '新的備援碼', 'ys-admin-menu' ) : YSTwoFactorScreen::title_for( 'wizard' ), $html );
	}

	private static function methods( \WP_User $user, array $view ): string {
		$user_id = (int) $user->ID;
		$set     = YSTwoFactorUser::get( $user_id )['methods'];
		$usable  = YSTwoFactorPolicy::usable_methods( $user, true );
		$allowed = YSTwoFactorPolicy::allowed_methods( $user );
		$rows    = '';
		foreach ( YSTwoFactorSettings::METHODS as $method ) {
			$has = isset( $set[ $method ] );
			if ( ! $has && ! in_array( $method, $allowed, true ) ) {
				continue;
			}
			$class = YSTwoFactorMethods::get( $method );
			$works = $has && $class::available() && $class::usable( $user_id );
			$side  = '';
			if ( in_array( $method, $allowed, true ) ) {
				$text  = [ 'totp' => __( '換一支手機', 'ys-admin-menu' ), 'passkey' => __( '新增一支', 'ys-admin-menu' ), 'email' => '' ][ $method ];
				$text  = $works ? $text : ( $has ? __( '重新設定', 'ys-admin-menu' ) : __( '設定', 'ys-admin-menu' ) );
				$side .= '' === $text ? '' : self::act( $view, $text, 'start:' . $method );
			}
			if ( $has && ( 'passkey' !== $method || ! $works ) ) {
				$side .= self::removal( $user, $view, $method, 'remove:' . $method, $usable );
			}
			$rows .= self::row( YSTwoFactorMethods::label( $method ), self::method_status( $user, $method, $has, $works, (int) ( $set[ $method ] ?? 0 ) ), $side );
			$rows .= 'passkey' === $method && $has ? self::keys( $user, $view, $usable ) : '';
		}
		$note = '';
		if ( 'required' === YSTwoFactorPolicy::rule( $user ) && 1 === count( $usable ) ) {
			$note = '<p class="' . esc_attr( YSTwoFactorParts::css( $view['skin'], 'hint' ) ) . '">' . esc_html__( '這個帳號一定要有兩步驟登入。要移除目前這一種，請先加另一種。', 'ys-admin-menu' ) . '</p>';
		}
		return self::card( $view, __( '驗證方式', 'ys-admin-menu' ), self::wrap( $view, '<ul class="ys2fa-list">' . $rows . '</ul>' . $note ) );
	}

	private static function method_status( \WP_User $user, string $method, bool $has, bool $works, int $since ): string {
		if ( ! $has ) {
			return __( '未設定', 'ys-admin-menu' );
		}
		if ( ! $works ) {
			return __( '不能用了（網站換過網域或金鑰），請重新設定', 'ys-admin-menu' );
		}
		if ( 'email' === $method && ! YSTwoFactorTrouble::attempt( static fn(): bool => YSTwoFactorPolicy::email_alone_ok( $user ), false ) ) {
			return __( '後台帳號不能只靠 Email，請再加上面的一種', 'ys-admin-menu' );
		}
		/* translators: %s: date */
		$text = sprintf( __( '已啟用，%s 設定', 'ys-admin-menu' ), wp_date( 'Y-m-d', $since ) );
		return 'email' === $method ? $text . __( '，寄到 ', 'ys-admin-menu' ) . YSEmailCode::masked( $user ) : $text;
	}

	/** @param string[] $usable */
	private static function keys( \WP_User $user, array $view, array $usable ): string {
		$keys    = YSPasskey::all( (int) $user->ID );
		$current = count( array_filter( $keys, static fn( array $key ): bool => $key['current'] ) );
		$html    = '';
		foreach ( $keys as $key ) {
			$parts = [ sprintf( /* translators: %s: date */ __( '%s 建立', 'ys-admin-menu' ), wp_date( 'Y-m-d', $key['created_at'] ) ) ];
			if ( ! $key['current'] ) {
				$parts[] = __( '屬於舊的網域，這裡不能用', 'ys-admin-menu' );
			} elseif ( $key['last_used_at'] > 0 ) {
				$parts[] = sprintf( /* translators: %s: date and time */ __( '最後使用 %s', 'ys-admin-menu' ), wp_date( 'Y-m-d H:i', $key['last_used_at'] ) );
			} else {
				$parts[] = __( '還沒用過', 'ys-admin-menu' );
			}
			$last  = $key['current'] && 1 === $current;
			$html .= self::row( $key['name'], implode( '，', $parts ), self::removal( $user, $view, $last ? 'passkey' : '', 'key:' . $key['id'], $usable ) );
		}
		return '' === $html ? '' : '<li class="ys2fa-sub"><ul class="ys2fa-list">' . $html . '</ul></li>';
	}

	private static function backup( \WP_User $user, array $view ): string {
		$left = YSBackupCodes::left( (int) $user->ID );
		$text = $left > 0
			? sprintf( /* translators: %d: number of codes */ __( '還有 %d 組沒用過', 'ys-admin-menu' ), $left ) . ( $left <= YSBackupCodes::LOW ? __( '，快用完了，請產生新的', 'ys-admin-menu' ) : '' )
			: __( '沒有可以用的備援碼。手機不見時會登不進來，請產生一組', 'ys-admin-menu' );
		$side = $left > 0
			? self::ask( $view, __( '重新產生', 'ys-admin-menu' ), __( '舊的備援碼會全部失效。', 'ys-admin-menu' ), __( '產生新的', 'ys-admin-menu' ), 'codes', 'small' )
			: self::act( $view, __( '產生備援碼', 'ys-admin-menu' ), 'codes' );
		return self::card( $view, __( '備援碼', 'ys-admin-menu' ), self::wrap( $view, '<ul class="ys2fa-list">' . self::row( __( '手機不在身邊時用', 'ys-admin-menu' ), $text, $side ) . '</ul>' ) );
	}

	private static function devices( \WP_User $user, array $view ): string {
		$devices = YSTwoFactorDevices::all( (int) $user->ID );
		if ( [] === $devices ) {
			return '';
		}
		$rows = '';
		foreach ( $devices as $device ) {
			/* translators: 1: IP address, 2: date and time, 3: date */
			$text  = sprintf( __( '%1$s，最後使用 %2$s，到 %3$s 為止不用再驗證', 'ys-admin-menu' ), $device['ip'], wp_date( 'Y-m-d H:i', $device['last_used_at'] ), wp_date( 'Y-m-d', $device['expires_at'] ) );
			$rows .= self::row( $device['name'] . ( $device['current'] ? __( '（這一台）', 'ys-admin-menu' ) : '' ), $text, self::act( $view, __( '撤銷', 'ys-admin-menu' ), 'device:' . $device['id'] ) );
		}
		$all = count( $devices ) > 1 ? '<p class="ys2fa-tools">' . self::act( $view, __( '全部撤銷', 'ys-admin-menu' ), 'devices' ) . '</p>' : '';
		return self::card( $view, __( '信任的裝置', 'ys-admin-menu' ), self::wrap( $view, '<ul class="ys2fa-list">' . $rows . '</ul>' . $all ) );
	}

	/* ─────────────────────────── 零件 ─────────────────────────── */

	/** @param string $method 移除後會少掉的方式；空字串＝還有別支，不影響。 @param string[] $usable */
	private static function removal( \WP_User $user, array $view, string $method, string $act, array $usable ): string {
		if ( '' !== $method && ! YSTwoFactorAjax::can_remove( $user, $method ) ) {
			return '';
		}
		$last = '' !== $method && [] === array_diff( YSTwoFactorUser::methods( (int) $user->ID ), [ $method ] );
		return self::ask( $view, __( '移除', 'ys-admin-menu' ), $last ? __( '這是最後一種，移除後登入只要密碼。', 'ys-admin-menu' ) : __( '移除後就不能再用它登入。', 'ys-admin-menu' ), __( '確定移除', 'ys-admin-menu' ), $act, 'danger' );
	}

	/** 先展開一句說明再按一次，不跳視窗，沒有 JavaScript 也一樣。 */
	private static function ask( array $view, string $open, string $text, string $button, string $act, string $look ): string {
		return '<details class="ys2fa-ask"><summary>' . esc_html( $open ) . '</summary><span class="ys2fa-ask__body"><span>' . esc_html( $text ) . '</span>'
			. YSTwoFactorParts::button( $view['skin'], $look, $button, [ 'name' => YSTwoFactorAjax::FIELD_ACT, 'value' => $act ] ) . '</span></details>';
	}

	private static function act( array $view, string $text, string $act ): string {
		return YSTwoFactorParts::button( $view['skin'], 'small', $text, [ 'name' => YSTwoFactorAjax::FIELD_ACT, 'value' => $act ] );
	}

	private static function row( string $title, string $text, string $side ): string {
		return '<li class="ys2fa-row"><div class="ys2fa-row__main"><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $text ) . '</span></div><div class="ys2fa-row__side">' . $side . '</div></li>';
	}

	private static function wrap( array $view, string $html ): string {
		$form = self::form( $view );
		return '<form method="post" action="' . esc_url( $form['action'] ) . '" data-ys2fa-form>' . YSTwoFactorParts::hidden( $form['hidden'] ) . $html . '</form>';
	}

	private static function card( array $view, string $title, string $body ): string {
		if ( 'admin' === $view['skin'] && 'panel' === $view['scope'] ) {
			return '<div class="ysca-card"><div class="ysca-card__head"><h3 class="ysca-card__title">' . esc_html( $title ) . '</h3></div><div class="ysca-card__body">' . $body . '</div></div>';
		}
		return '<section class="ys2fa-box"><h3 class="ys2fa-box__title">' . esc_html( $title ) . '</h3>' . $body . '</section>';
	}

	/** @param array<int,string> $flash */
	private static function flash( array $flash ): string {
		if ( 2 !== count( $flash ) ) {
			return '';
		}
		return 'error' === $flash[0]
			? '<p class="ys2fa-error" role="alert" data-ys2fa-flash="error">' . esc_html( $flash[1] ) . '</p>'
			: '<p class="ys2fa-notice" role="status" data-ys2fa-flash="ok">' . esc_html( $flash[1] ) . '</p>';
	}

	/** @return array{action:string,hidden:array<string,string>} */
	private static function form( array $view ): array {
		return [
			'action' => admin_url( 'admin-ajax.php', 'relative' ),
			'hidden' => [
				'action'                      => YSTwoFactorAjax::ACTION,
				YSTwoFactorAjax::FIELD_NONCE => wp_create_nonce( YSTwoFactorAjax::ACTION ),
				YSTwoFactorAjax::FIELD_VIEW  => (string) wp_json_encode( $view, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_AMP ), // 網址裡的 & 不留原樣：esc_attr() 遇到像 &lt; 的字不會再跳脫，回來就變了
			],
		];
	}

	/** 目前這一頁（沒有 JavaScript 時處理完要回來）。 */
	private static function here(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 轉址前用 wp_validate_redirect() 檢查，輸出時跳脫
		return wp_sanitize_redirect( $uri ); // 跟 wp_safe_redirect() 用同一套；esc_url_raw() 會改掉 [ ] 這些字
	}
}
