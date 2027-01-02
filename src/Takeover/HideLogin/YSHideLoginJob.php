<?php
/**
 * v1.15.0：接手 WPS Hide Login。登入網址照搬，舊書籤繼續用。
 *
 * 它還在作用時本外掛自己讓開，所以先存我們的、再停用它，中間登入網址不會斷。
 *
 * @package YangSheep\AdminMenu\Takeover\HideLogin
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\HideLogin;

use YangSheep\AdminMenu\Login\YSLoginUrl;
use YangSheep\AdminMenu\Takeover\YSLoginCheck;
use YangSheep\AdminMenu\Takeover\YSTakeoverBackup;
use YangSheep\AdminMenu\Takeover\YSTakeoverJob;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSHideLoginJob implements YSTakeoverJob {

	/** 它的設定：登入代稱、沒登入的人打開後台時轉去哪裡。 */
	private const THEIRS = [ 'whl_page', 'whl_redirect_admin' ];

	/** 轉去這幾個等於它的預設：不存在的頁面，或又繞回登入。我們用空白（404）。 */
	private const AS_404 = [ '', '404', 'login', 'admin', 'dashboard' ];

	public function id(): string {
		return 'hide-login';
	}

	public function status(): array {
		$active = YSLoginUrl::other_plugin_active();
		$stored = YSTakeoverBackup::stored( self::THEIRS );
		$has    = $stored['whl_page']['exists'];
		$notes  = [];
		if ( ! $active && $has ) {
			$notes[] = YSTakeoverText::line( 'leftover' );
		}
		return [
			'present'      => $active || $has,
			'active'       => $active,
			'edition'      => 'free',
			'version'      => defined( 'WPS_HIDE_LOGIN_VERSION' ) ? (string) WPS_HIDE_LOGIN_VERSION : '',
			'has_settings' => $has,
			'blocks'       => [],
			'notes'        => $notes,
		];
	}

	/** 搬完又被啟用時，兩邊的登入網址是不是不同了。 */
	public function differs(): bool {
		$ours = YSLoginUrl::get()['slug'];
		return '' !== $ours && $ours !== $this->wanted()['slug'];
	}

	public function plan( array $context ): array {
		$want   = $this->wanted();
		$ours   = YSLoginUrl::get()['slug'];
		$blocks = $this->blocks( $want );
		$look   = [];
		if ( '' !== $ours && $ours !== $want['slug'] ) {
			$look[] = YSTakeoverText::line( 'login_replaced', [ 'old' => $ours ] );
		}
		if ( [] === $blocks && '' !== YSLoginUrl::slug_problem( $want['slug'] ) ) {
			$look[] = YSTakeoverText::line( 'login_weak' );
		}
		return [
			'can'      => [] === $blocks,
			'hash'     => hash( 'sha256', (string) wp_json_encode( [ YSTakeoverBackup::hashes( array_merge( self::THEIRS, [ YSLoginUrl::OPTION ] ) ), $want, array_column( $blocks, 'code' ) ] ) ),
			'moves'    => [] === $blocks ? [ YSTakeoverText::line( 'moved_login', [ 'url' => YSLoginUrl::login_url( 'login', $want['slug'] ) ] ) ] : [],
			'look'     => $look,
			'narrower' => [],
			'wider'    => [],
			'lost'     => [],
			'blocks'   => $blocks,
		];
	}

	public function snapshot(): array {
		return [
			'ours'   => [ YSLoginUrl::OPTION ],
			'theirs' => self::THEIRS,
			'extra'  => [],
		];
	}

	public function apply( array $context ): array {
		$want    = $this->wanted();
		$problem = YSLoginUrl::adopt( $want['slug'], $want['redirect'] );
		if ( '' !== $problem ) {
			return [ 'ok' => false, 'code' => 'redirect' === $problem ? 'login_redirect' : 'login_slug', 'after' => [], 'seen' => [] ];
		}
		$raw = YSTakeoverBackup::stored( [ YSLoginUrl::OPTION ] )[ YSLoginUrl::OPTION ]['raw'];
		$ok  = serialize( $want ) === $raw; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 跟 WordPress 存的原字串比。
		return [
			'ok'    => $ok,
			'code'  => $ok ? '' : 'write_failed',
			'after' => $ok ? YSTakeoverBackup::hashes( [ YSLoginUrl::OPTION ] ) : [],
			'seen'  => [],
		];
	}

	public function after_off( array $context ): void {
	}

	/** 舊外掛已經沒載入，我們的登入網址該在作用了；再請人（或網站自己）真的打開一次。 */
	public function verify( array $context ): array {
		if ( 'active' !== YSLoginUrl::status()['state'] ) {
			return [ 'result' => 'failed', 'code' => 'login_failed', 'ask' => null ];
		}
		if ( [] === $context['check'] ) {
			return [ 'result' => 'ask', 'code' => '', 'ask' => YSLoginCheck::issue() ];
		}
		$result = YSLoginCheck::from_browser( $context['check'], (string) ( $context['row']['check'] ?? '' ) );
		return [ 'result' => $result, 'code' => 'failed' === $result ? 'login_failed' : '', 'ask' => null ];
	}

	public function undo( array $backup, array $context ): array {
		if ( ! empty( $context['without_plugin'] ) ) {
			// 它啟用不了、我們的又打不開：登入回到 wp-login.php。寧可沒有隱藏，也不可以進不去。
			delete_option( YSLoginUrl::OPTION );
			$ok = ! YSTakeoverBackup::stored( [ YSLoginUrl::OPTION ] )[ YSLoginUrl::OPTION ]['exists'];
		} else {
			$ok = YSTakeoverBackup::restore_ours( $backup );
		}
		return [ 'ok' => $ok, 'code' => $ok ? '' : 'write_failed' ];
	}

	/** 它的設定換成我們的寫法。沒存過代稱時它用 login。 @return array{slug:string,redirect:string} */
	private function wanted(): array {
		$stored = YSTakeoverBackup::stored( self::THEIRS );
		$slug   = '' === $stored['whl_page']['raw'] || '0' === $stored['whl_page']['raw'] ? 'login' : strtolower( $stored['whl_page']['raw'] );
		$to     = strtolower( $stored['whl_redirect_admin']['raw'] );
		if ( '0' === $to || in_array( $to, self::AS_404, true ) ) {
			return [ 'slug' => $slug, 'redirect' => '' ];
		}
		$pretty = (string) get_option( 'permalink_structure', '' );
		return [ 'slug' => $slug, 'redirect' => '' === $pretty ? '/?' . $to : '/' . $to . ( '/' === substr( $pretty, -1 ) ? '/' : '' ) ];
	}

	/**
	 * @param array{slug:string,redirect:string} $want
	 * @return array<int,array<string,mixed>> 不能搬的原因（line）。
	 */
	private function blocks( array $want ): array {
		$out = [];
		if ( YSLoginUrl::disabled_by_constant() ) {
			$out[] = YSTakeoverText::line( 'login_constant' );
		}
		$problem = YSLoginUrl::adopt( $want['slug'], $want['redirect'], true );
		if ( 'redirect' === $problem ) {
			$out[] = YSTakeoverText::line( 'login_redirect', [ 'path' => $want['redirect'] ] );
		} elseif ( '' !== $problem ) {
			$out[] = YSTakeoverText::line( 'login_slug', [], [ $want['slug'] ] );
		}
		if ( defined( 'SG_Security\VERSION' ) && '1' === (string) get_option( 'sg_security_sg2fa', '' ) ) {
			$out[] = YSTakeoverText::line( 'login_sg_2fa' );
		}
		$rivals = YSLoginRivals::names();
		if ( [] !== $rivals ) {
			$out[] = YSTakeoverText::line( 'login_second', [ 'plugin' => implode( '、', $rivals ) ] );
		}
		if ( YSLoginRivals::custom_code() ) {
			$out[] = YSTakeoverText::line( 'login_custom' );
		}
		return $out;
	}
}
