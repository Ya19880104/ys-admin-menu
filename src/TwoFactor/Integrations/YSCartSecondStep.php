<?php
/**
 * YS CART 的第二步提供者（v1.13.0）：登入介面的版本是 2 時，YS CART 在密碼（或社群、權杖）核對過之後來問。
 *
 * 只由 YSCartTwoFactor::provider() 載入，那裡先確認介面存在；別的地方不要直接用這個類別名稱。
 *
 * 交下來的 context 原樣保存、原樣交回：裡面有 YS CART 算的核對值，改一個字它就不收。
 *
 * @package YangSheep\AdminMenu\TwoFactor\Integrations
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor\Integrations;

use YangSheep\AdminMenu\TwoFactor\YSTwoFactorAssets;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorGate;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorLogin;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\Ecommerce\Contracts\Auth\YSLoginSecondStepProviderInterface;

defined( 'ABSPATH' ) || exit;

final class YSCartSecondStep implements YSLoginSecondStepProviderInterface {

	private static ?self $instance = null;

	/**
	 * 在我們自己的頁面已經通過的那一次，等 YS CART 用 resume() 來取。只活在這個請求裡、只能取一次。
	 *
	 * @var array<string,array{user_id:int,method:string,channel:string,context:array<string,mixed>}>
	 */
	private array $passed = [];

	private function __construct() {
	}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * 這次登入要不要第二步；不用就是 null。
	 *
	 * @param array<string,mixed> $context
	 * @return null|array{challenge:string,methods:string[],expires_in:int,message:string,redirect_to:string,remember_days:int}
	 *         remember_days：彈窗裡的「這台裝置 N 天內不用再驗證」是幾天；0＝不提供（換權杖沒有瀏覽器可以記）。
	 * @throws \RuntimeException 需要第二步卻存不進去：YS CART 收到例外會擋下這次登入，不會放行。
	 */
	public function begin( \WP_User $user, string $channel, array $context ): ?array {
		$now = YSCartLogin::current();
		if ( YSTwoFactorGate::is_vouched( (int) $user->ID, $channel, ! empty( $now['new_account'] ) || ! empty( $context['new_account'] ) ) ) {
			return null;
		}
		$ask = YSTwoFactorGate::ask( $user, in_array( $channel, [ 'social', 'token', 'phone' ], true ) ? $channel : 'password' );
		if ( '' === $ask ) {
			return null;
		}

		$token   = 'token' === ( $now['transport'] ?? '' ) || 'token' === $channel;
		$return  = is_string( $context['return_to'] ?? null ) ? $context['return_to'] : '';
		$return  = wp_validate_redirect( $return, YSCartTwoFactor::page( 'dashboard_url' ) );
		$started = YSTwoFactorLogin::begin(
			$user,
			[
				'purpose'     => 'setup' === $ask ? 'setup' : 'login',
				'transport'   => $token ? 'token' : 'cookie',
				'channel'     => $channel,
				'context'     => $context,
				'redirect_to' => $return,
				'cancel_to'   => $return,
				'remember'    => ! empty( $context['remember'] ),
				'shell'       => 'front',
			]
		);
		if ( null === $started || '' === (string) ( $started['challenge'] ?? '' ) ) {
			throw new \RuntimeException( 'The second step could not be started.' );
		}
		if ( $token ) {
			// 換權杖的程式沒有我們的 cookie，打不開第二步頁；要他本人用瀏覽器登入一次。
			$started['redirect_to'] = YSCartTwoFactor::page( 'login_url' );
		}
		$started['remember_days'] = $token || 'setup' === $ask ? 0 : YSTwoFactorPolicy::remember_days( $user );
		return $started;
	}

	/** 寄驗證碼、取通行密鑰選項。 @return array{method:string,client:array<string,mixed>}|\WP_Error */
	public function prepare( string $challenge, string $method ): array|\WP_Error {
		return YSTwoFactorLogin::prepare( $challenge, $method );
	}

	/**
	 * 核對。只收登入用的挑戰：設定流程要在第二步頁做，不能拿它的挑戰從這裡換到登入。
	 *
	 * @param array<string,mixed> $input
	 * @return array{user_id:int,channel:string,context:array<string,mixed>}|\WP_Error
	 */
	public function verify( string $challenge, array $input ): array|\WP_Error {
		$passed = $this->take( $challenge );
		if ( null === $passed ) {
			$passed = YSTwoFactorLogin::verify( $challenge, $input );
			if ( is_wp_error( $passed ) ) {
				return $passed;
			}
			if ( 'login' !== ( $passed['purpose'] ?? '' ) ) {
				return new \WP_Error( 'login_restart_required', __( '這次登入已經失效，請重新登入。', 'ys-admin-menu' ) );
			}
		}
		// YS CART 收尾時會再跑一次登入檢查、再發登入狀態，這個人這個請求要放行，並在登入狀態上留下標記。
		YSTwoFactorGate::grant( (int) $passed['user_id'], (string) $passed['method'] );
		return [
			'user_id' => (int) $passed['user_id'],
			'channel' => (string) $passed['channel'],
			'context' => (array) $passed['context'],
		];
	}

	/**
	 * 彈窗裡的第二步元件的檔案，給 GET /auth/bootstrap 用。
	 *
	 * @return array{script:string,style:string}
	 */
	public function assets(): array {
		return [ 'script' => YSTwoFactorAssets::url( 'js' ), 'style' => YSTwoFactorAssets::url( 'css' ) ];
	}

	/**
	 * 第二步頁已經核對過、挑戰也用掉了：換一個只在這個請求有效的字串，讓 YS CART 用同一個入口收尾。
	 *
	 * @param array<string,mixed> $data 見 YSTwoFactorLogin::verify()。
	 */
	public function pass( \WP_User $user, string $method, array $data ): string {
		$handle                  = 'ys2fa-' . bin2hex( random_bytes( 32 ) );
		$this->passed[ $handle ] = [
			'user_id' => (int) $user->ID,
			'method'  => $method,
			'channel' => (string) ( $data['channel'] ?? '' ),
			'context' => (array) ( $data['context'] ?? [] ),
		];
		return $handle;
	}

	/** @return null|array{user_id:int,method:string,channel:string,context:array<string,mixed>} */
	private function take( string $handle ): ?array {
		$passed = $this->passed[ $handle ] ?? null;
		unset( $this->passed[ $handle ] );
		return $passed;
	}
}
