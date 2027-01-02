<?php
/**
 * 已登入的人設定自己的兩步驟（v1.13.0）：精靈與管理畫面共用的端點。只能動自己的，管理員改別人的走後台的使用者狀態頁。
 *
 * 對象一律是目前登入的人，表單裡沒有、也不收使用者編號。
 *
 * 同一個端點收兩種送法：有 JavaScript 時背景送出、只換那一塊畫面；沒有時整頁送出，處理完轉回原本那一頁。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskey;
use YangSheep\AdminMenu\TwoFactor\Methods\YSPasskeyLogin;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorAjax {

	/** admin-ajax 的動作名稱，也是 nonce 的動作名稱。 */
	public const ACTION = 'ys_admin_menu_2fa';

	public const FIELD_NONCE = 'ys2fa_nonce';

	/** 管理畫面上的按鈕：start、start:<方式>、remove:<方式>、key:<編號>、codes、device:<編號>、devices、cancel。 */
	public const FIELD_ACT = 'ys2fa_act';

	/** 背景送出的記號。 */
	public const FIELD_AJAX = 'ys2fa_ajax';

	/** 畫面的樣子（外觀、整塊或只有精靈、要回哪一頁），重畫時照原樣。 */
	public const FIELD_VIEW = 'ys2fa_view';

	/** 掛端點。 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle' ] );
		YSPasskeyLogin::register();
	}

	public static function handle(): void {
		nocache_headers();
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 下面就驗
		$ajax = ! empty( $post[ self::FIELD_AJAX ] );
		$user = wp_get_current_user();
		$view = YSTwoFactorPanel::read_view( $post[ self::FIELD_VIEW ] ?? '' );
		if ( $user->ID < 1 || ! is_string( $post[ self::FIELD_NONCE ] ?? null ) || ! wp_verify_nonce( $post[ self::FIELD_NONCE ], self::ACTION ) ) {
			self::refuse( $ajax, __( '這一頁開太久了，請重新整理再試一次。', 'ys-admin-menu' ) );
		}
		$rule = YSTwoFactorTrouble::attempt( static fn(): string => YSTwoFactorPolicy::rule( $user ), '' );
		if ( '' === $rule ) {
			self::refuse( $ajax, YSTwoFactorTrouble::message(), 503 );
		}
		if ( 'off' === $rule ) {
			self::refuse( $ajax, __( '網站沒有開放這個帳號設定兩步驟登入。', 'ys-admin-menu' ) );
		}
		$result = self::process( $user, $post );
		if ( ! $ajax ) {
			wp_safe_redirect( wp_validate_redirect( $view['back'], home_url( '/' ) ) . '#ys2fa', 303 );
			exit;
		}
		wp_send_json_success(
			[
				'html'   => YSTwoFactorPanel::draw( $user, $view ),
				'done'   => $result['done'],
				'method' => $result['method'],
			]
		);
	}

	/**
	 * 處理一次送出，結果寫進 YSTwoFactorDraft。
	 *
	 * @param array<string,mixed> $post wp_unslash() 過。
	 * @return array{done:bool,method:string} done：精靈整個走完了。
	 */
	public static function process( \WP_User $user, array $post ): array {
		$user_id = (int) $user->ID;
		$draft   = YSTwoFactorDraft::get( $user_id );
		unset( $draft['flash'] );
		if ( is_string( $post[ self::FIELD_ACT ] ?? null ) ) {
			return self::act( $user, $draft, $post[ self::FIELD_ACT ] );
		}
		if ( isset( $post[ YSTwoFactorWizard::FIELD ] ) ) {
			if ( isset( $draft['wizard'] ) ) {
				return self::wizard( $user, $draft, $post );
			}
			// 畫面上的精靈還沒存過（剛打開、或放太久）：只接受「選方式」，當成從頭開始。
			$pick = is_string( $post[ YSTwoFactorWizard::FIELD ] ) ? $post[ YSTwoFactorWizard::FIELD ] : '';
			return self::act( $user, $draft, str_starts_with( $pick, 'pick:' ) ? 'start:' . substr( $pick, 5 ) : 'start' );
		}
		if ( isset( $draft['confirm'] ) ) {
			$result = YSTwoFactorConfirm::handle( $user, $draft['confirm'], $post );
			$next   = (string) ( $draft['next'] ?? '' );
			if ( $result['ok'] ) {
				unset( $draft['confirm'], $draft['next'] );
				return self::act( $user, $draft, $next );
			}
			$draft['confirm'] = $result['state'];
			if ( [] === $result['state'] ) {
				unset( $draft['next'] );
			}
			YSTwoFactorDraft::set( $user_id, $draft );
		}
		return [ 'done' => false, 'method' => '' ];
	}

	/** 規則是「必須」的人，不可以拿到一種能用的都不剩。 */
	public static function can_remove( \WP_User $user, string $method ): bool {
		if ( 'required' !== YSTwoFactorPolicy::rule( $user ) ) {
			return true;
		}
		return [] !== array_diff( YSTwoFactorPolicy::usable_methods( $user, true ), [ $method ] );
	}

	/** @return array{done:bool,method:string} */
	private static function act( \WP_User $user, array $draft, string $act ): array {
		$user_id            = (int) $user->ID;
		$none               = [ 'done' => false, 'method' => '' ];
		[ $name, $target ]  = array_pad( explode( ':', $act, 2 ), 2, '' );
		unset( $draft['confirm'], $draft['next'], $draft['wizard'] );
		if ( ! in_array( $name, [ 'start', 'remove', 'key', 'codes', 'device', 'devices' ], true ) ) {
			YSTwoFactorDraft::set( $user_id, $draft );
			return $none;
		}
		// 撤銷信任的裝置只會更嚴，不用再確認；其他的都要。
		if ( ! in_array( $name, [ 'device', 'devices' ], true ) && ! YSTwoFactorConfirm::fresh( $user ) ) {
			YSTwoFactorDraft::set( $user_id, [ 'confirm' => YSTwoFactorConfirm::begin( $user ), 'next' => $act ] + $draft );
			return $none;
		}
		switch ( $name ) {
			case 'start':
				$draft['wizard'] = YSTwoFactorWizard::start( $user, [ 'method' => $target ] );
				break;
			case 'remove':
				$draft['flash'] = self::remove( $user, $target );
				break;
			case 'key':
				$draft['flash'] = self::remove_key( $user, (int) $target );
				break;
			case 'codes':
				if ( [] !== YSTwoFactorPolicy::usable_methods( $user, true ) ) {
					$draft['wizard'] = YSTwoFactorWizard::with_backup_codes( $user, [ 'method' => '', 'forced' => false ] );
					YSTwoFactorMail::changed( $user, __( '重新產生了備援碼，舊的都不能再用。', 'ys-admin-menu' ) );
				}
				break;
			case 'device':
				$draft['flash'] = YSTwoFactorDevices::revoke( $user_id, (int) $target ) ? [ 'ok', __( '已經撤銷，那台裝置下次登入要再驗證。', 'ys-admin-menu' ) ] : [ 'error', __( '找不到這台裝置，可能已經撤銷了。', 'ys-admin-menu' ) ];
				break;
			case 'devices':
				YSTwoFactorDevices::revoke_all( $user_id );
				$draft['flash'] = [ 'ok', __( '信任的裝置全部撤銷了。', 'ys-admin-menu' ) ];
				break;
		}
		YSTwoFactorDraft::set( $user_id, $draft );
		return $none;
	}

	/** @return array{done:bool,method:string} */
	private static function wizard( \WP_User $user, array $draft, array $post ): array {
		$user_id = (int) $user->ID;
		$before  = (string) ( $draft['wizard']['step'] ?? '' );
		$result  = YSTwoFactorWizard::handle( $user, (array) $draft['wizard'], $post );
		if ( 'setup' === $before && '' !== $result['method'] ) {
			// 剛驗過一次：這個登入狀態算通過，下一個後台請求才不會又被要求第二步。
			YSTwoFactor::mark_session( $user_id, wp_get_session_token(), $result['method'] );
		}
		if ( $result['done'] ) {
			unset( $draft['wizard'] );
			$draft['flash'] = [ 'ok', '' === $result['method'] ? __( '備援碼換成新的了，舊的都不能再用。', 'ys-admin-menu' ) : __( '設定好了，下次登入會用到。', 'ys-admin-menu' ) ];
		} else {
			$draft['wizard'] = $result['state'];
		}
		YSTwoFactorDraft::set( $user_id, $draft );
		return [ 'done' => $result['done'], 'method' => $result['method'] ];
	}

	/** @return array{0:string,1:string} */
	private static function remove( \WP_User $user, string $method ): array {
		$user_id = (int) $user->ID;
		$class   = YSTwoFactorMethods::get( $method );
		if ( null === $class || ! in_array( $method, YSTwoFactorUser::methods( $user_id ), true ) ) {
			return [ 'error', __( '這種方式本來就沒有設定。', 'ys-admin-menu' ) ];
		}
		if ( ! self::can_remove( $user, $method ) ) {
			return self::last_one();
		}
		$class::remove( $user_id );
		return self::removed( $user, $method );
	}

	/** @return array{0:string,1:string} */
	private static function remove_key( \WP_User $user, int $id ): array {
		$user_id = (int) $user->ID;
		$keys    = YSPasskey::all( $user_id );
		$current = array_filter( $keys, static fn( array $key ): bool => $key['current'] );
		$target  = array_filter( $keys, static fn( array $key ): bool => $key['id'] === $id );
		if ( [] === $target ) {
			return [ 'error', __( '找不到這支通行密鑰，可能已經刪掉了。', 'ys-admin-menu' ) ];
		}
		if ( 1 === count( $current ) && reset( $current )['id'] === $id && ! self::can_remove( $user, 'passkey' ) ) {
			return self::last_one();
		}
		if ( ! YSPasskey::remove_one( $user_id, $id ) ) {
			return [ 'error', __( '沒有刪除成功，請再試一次。', 'ys-admin-menu' ) ];
		}
		return self::removed( $user, 'passkey' );
	}

	/** @return array{0:string,1:string} */
	private static function removed( \WP_User $user, string $method ): array {
		$user_id = (int) $user->ID;
		YSTwoFactor::log( '2fa_method_removed', $user, [ 'args' => [ 'method' => $method ] ] );
		$left = YSTwoFactorUser::is_configured( $user_id );
		/* translators: %s: name of the method */
		YSTwoFactorMail::changed( $user, sprintf( $left ? __( '拿掉了%s。', 'ys-admin-menu' ) : __( '拿掉了%s。兩步驟登入已經關閉，之後登入只要密碼。', 'ys-admin-menu' ), YSTwoFactorMethods::get( $method )::label() ) );
		if ( $left ) {
			return [ 'ok', __( '已經移除。', 'ys-admin-menu' ) ];
		}
		// 一種都不剩：備援碼與信任的裝置留著沒有意義，之後重新設定時也不該還能用。
		YSBackupCodes::clear( $user_id );
		YSTwoFactorDevices::revoke_all( $user_id );
		return [ 'ok', __( '兩步驟登入已經關閉，之後登入只要密碼。', 'ys-admin-menu' ) ];
	}

	/** @return array{0:string,1:string} */
	private static function last_one(): array {
		return [ 'error', __( '這個帳號一定要有兩步驟登入，請先加另一種方式，再移除這一種。', 'ys-admin-menu' ) ];
	}

	/** @return never */
	private static function refuse( bool $ajax, string $message, int $status = 403 ) {
		if ( $ajax ) {
			wp_send_json_error( [ 'message' => $message ], $status );
		}
		wp_die( esc_html( $message ), '', [ 'response' => $status, 'back_link' => true ] );
	}
}
