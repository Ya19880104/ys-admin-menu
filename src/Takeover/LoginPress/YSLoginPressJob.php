<?php
/**
 * v1.15.0：接手 LoginPress 免費版：打開 YS 登入頁、停用它、清掉它留下的排程。外觀不搬。
 * 它自己建的那一頁只有它在跑時才會藏起來，停用後改成草稿；改回去、它真的在跑了才再公開。
 *
 * Pro 有我們沒有的功能（例如整站要登入才能看），不停用，只列出原因。
 *
 * @package YangSheep\AdminMenu\Takeover\LoginPress
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\LoginPress;

use YangSheep\AdminMenu\Login\YSLoginPage;
use YangSheep\AdminMenu\Takeover\YSLoginCheck;
use YangSheep\AdminMenu\Takeover\YSTakeoverBackup;
use YangSheep\AdminMenu\Takeover\YSTakeoverJob;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSLoginPressJob implements YSTakeoverJob {

	/** 停用之後還會留在排程裡的。一定先停用再清，它在作用時會自己補回去。 */
	public const LEFTOVER_CRONS = [ 'wpb_data_sync_loginpress', 'loginpress_cleanup_error_logs', 'wpb_logger_cron_loginpress', 'wpb_daily_sync_cron_loginpress' ];

	private const THEIRS = [ 'loginpress_setting', 'loginpress_customization' ];

	/** 它建的那一頁用的範本。 */
	private const PAGE_TEMPLATE = 'template-loginpress.php';

	/** 免費版：設定裡這一格有值而且不是 off，就是開著。 */
	private const SWITCHES = [
		'enable_pass_strength'  => '檢查密碼夠不夠強',
		'enable_reg_pass_field' => '讓人在註冊時自己設密碼',
		'enable_privacy_policy' => '在註冊時要求勾選隱私權同意',
		'enable_pci_compliance' => '關閉瀏覽器自動填入',
	];

	/** 免費版：這一格是 on 才是開著。 */
	private const ON_ONLY = [
		'auto_remember_me'         => '自動勾選「記住我」',
		'register_with_email_only' => '只用 Email 註冊',
	];

	/** Pro 的附加功能。 */
	private const PRO_ADDONS = [
		'limit-login-attempts' => '限制登入次數',
		'hide-login'           => '改登入網址',
		'social-login'         => '社群登入',
		'login-redirects'      => '登入後轉址',
		'auto-login'           => '自動登入連結',
		'login-widget'         => '登入小工具',
		'registration-fields'  => '註冊欄位',
	];

	public function id(): string {
		return 'loginpress';
	}

	public function status(): array {
		$active = class_exists( 'LoginPress', false ) || defined( 'LOGINPRESS_VERSION' );
		return [
			'present'      => $active,
			'active'       => $active,
			'edition'      => self::is_pro() ? 'pro' : 'free',
			'version'      => defined( 'LOGINPRESS_VERSION' ) ? (string) LOGINPRESS_VERSION : '',
			'has_settings' => false, // 外觀不搬，停用之後沒有東西可以接手。
			'blocks'       => $active && self::is_pro() ? [ $this->pro_line() ] : [],
			'notes'        => [],
		];
	}

	public function plan( array $context ): array {
		$blocks = self::is_pro() ? [ $this->pro_line() ] : [];
		$lost   = [];
		foreach ( [] === $blocks ? $this->features() : [] as $feature ) {
			$lost[] = YSTakeoverText::line( 'loginpress_feature', [ 'feature' => $feature ] );
		}
		if ( [] === $blocks && function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) { // WordPress：區塊佈景主題要有外掛用到「自訂」才放那個連結。
			$lost[] = YSTakeoverText::line( 'loginpress_custom' );
		}
		$page = self::page();
		$look = [] === $blocks ? [ YSTakeoverText::line( 'loginpress_look' ) ] : [];
		if ( [] === $blocks && $page > 0 ) {
			$look[] = YSTakeoverText::line( 'loginpress_page', [ 'title' => get_post( $page )->post_title ] );
		}
		return [
			'can'      => [] === $blocks,
			'hash'     => hash( 'sha256', (string) wp_json_encode( [ YSTakeoverBackup::hashes( array_merge( self::THEIRS, [ YSLoginPage::OPTION_ENABLED ] ) ), array_column( $blocks, 'code' ), $page ] ) ),
			'moves'    => [] === $blocks ? [ YSTakeoverText::line( 'moved_login_page' ) ] : [],
			'look'     => $look,
			'narrower' => [],
			'wider'    => [],
			'lost'     => $lost,
			'blocks'   => $blocks,
		];
	}

	public function snapshot(): array {
		return [
			'ours'   => [ YSLoginPage::OPTION_ENABLED ],
			'theirs' => self::THEIRS,
			'extra'  => array_filter( [ 'page' => self::page() ] ), // 會改成草稿的那一頁。
		];
	}

	/** 只開登入頁的開關；其他登入頁設定不動。 */
	public function apply( array $context ): array {
		update_option( YSLoginPage::OPTION_ENABLED, 'yes', true );
		$ok = 'yes' === YSTakeoverBackup::stored( [ YSLoginPage::OPTION_ENABLED ] )[ YSLoginPage::OPTION_ENABLED ]['raw'];
		return [
			'ok'    => $ok,
			'code'  => $ok ? '' : 'write_failed',
			'after' => $ok ? YSTakeoverBackup::hashes( [ YSLoginPage::OPTION_ENABLED ] ) : [],
			'seen'  => [],
		];
	}

	public function after_off( array $context ): void {
		foreach ( self::LEFTOVER_CRONS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		$page = self::page();
		if ( $page > 0 && $page === self::page_in( YSTakeoverBackup::read( $this->id() ) ) ) { // 備份裡有，改回去才還原得了。
			self::set_page( $page, 'draft' );
		}
	}

	public function verify( array $context ): array {
		if ( ! YSLoginPage::is_enabled() ) {
			return [ 'result' => 'failed', 'code' => 'login_failed', 'ask' => null ];
		}
		if ( [] === $context['check'] ) {
			return [ 'result' => 'ask', 'code' => '', 'ask' => YSLoginCheck::issue() ];
		}
		$result = YSLoginCheck::from_browser( $context['check'], (string) ( $context['row']['check'] ?? '' ) );
		return [ 'result' => $result, 'code' => 'failed' === $result ? 'login_failed' : '', 'ask' => null ];
	}

	public function undo( array $backup, array $context ): array {
		$page = self::page_in( $backup );
		if ( $page > 0 && empty( $context['without_plugin'] ) && 'draft' === ( get_post( $page )->post_status ?? '' ) ) {
			self::set_page( $page, 'publish' );
		}
		$ok = YSTakeoverBackup::restore_ours( $backup );
		return [ 'ok' => $ok, 'code' => $ok ? '' : 'write_failed' ];
	}

	/** 它建的那一頁，還公開著、還用它的範本；沒有是 0。店家拿來當首頁或文章頁的不算。 */
	private static function page(): int {
		$all  = get_option( 'loginpress_setting', [] );
		$id   = is_array( $all ) && is_scalar( $all['loginpress_page'] ?? null ) ? (int) $all['loginpress_page'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( null === $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || self::PAGE_TEMPLATE !== get_post_meta( $id, '_wp_page_template', true ) ) {
			return 0;
		}
		return in_array( $id, [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ], true ) ? 0 : $id;
	}

	/** 只換公開或草稿。page_template 要給空的：不給的話，WordPress 看不到它的範本（它已經停了）就改成預設範本，改回去後它認不得那一頁。 */
	private static function set_page( int $page, string $status ): void {
		wp_update_post( [ 'ID' => $page, 'post_status' => $status, 'page_template' => '' ] );
	}

	/** 備份裡記的那一頁。 @param array<string,mixed>|null $backup */
	private static function page_in( ?array $backup ): int {
		return (int) ( $backup['extra']['page'] ?? 0 );
	}

	private static function is_pro(): bool {
		return class_exists( 'LoginPress_Pro', false ) || defined( 'LOGINPRESS_PRO_VERSION' );
	}

	/** @return array<string,mixed> */
	private function pro_line(): array {
		$on     = [];
		$addons = get_option( 'loginpress_pro_addons', [] );
		foreach ( is_array( $addons ) ? $addons : [] as $slug => $addon ) {
			if ( is_array( $addon ) && ! empty( $addon['is_active'] ) ) {
				$on[] = self::PRO_ADDONS[ $slug ] ?? (string) $slug;
			}
		}
		if ( 'on' === $this->setting( 'force_login' ) ) {
			array_unshift( $on, '整個網站要登入才能看' );
		}
		$captcha = get_option( 'loginpress_captcha_settings', [] );
		if ( is_array( $captcha ) && 'on' === ( $captcha['enable_captchas'] ?? '' ) ) {
			$on[] = '登入驗證碼';
		}
		return YSTakeoverText::line( 'loginpress_pro', [], $on );
	}

	/** 免費版開著的、外觀以外的功能。 @return string[] */
	private function features(): array {
		$out = [];
		if ( ! in_array( $this->setting( 'enable_password_reset' ), [ '', 'off' ], true ) && ! in_array( $this->setting( 'loginpress_password_reset_time_limit' ), [ '', '0' ], true ) ) {
			$out[] = '定期要求換密碼';
		}
		if ( (int) $this->setting( 'session_expiration' ) > 0 ) {
			$out[] = '用自己的時間讓人登出（改回 WordPress 的 2 天，勾「記住我」14 天）';
		}
		if ( ! in_array( $this->setting( 'login_order' ), [ '', 'default' ], true ) ) {
			$out[] = '限制只能用帳號或只能用 Email 登入';
		}
		foreach ( self::SWITCHES as $key => $what ) {
			if ( ! in_array( $this->setting( $key ), [ '', 'off' ], true ) ) {
				$out[] = $what;
			}
		}
		foreach ( self::ON_ONLY as $key => $what ) {
			if ( 'on' === $this->setting( $key ) ) {
				$out[] = $what;
			}
		}
		if ( in_array( $this->setting( 'restrict_domains_radio' ), [ 'allow', 'disallow' ], true ) && $this->has_list( 'restrict_domains_textarea' ) ) { // 欄位名稱像文字，存的是陣列。
			$out[] = '限制可以註冊的 Email 網域';
		}
		if ( 'on' === $this->setting( 'enable_special_chars' ) && $this->has_list( 'allowed_username_characters' ) ) {
			$out[] = '讓帳號用特殊字元';
		}
		if ( ! in_array( $this->setting( 'lostpassword_url' ), [ '', 'off' ], true ) ) {
			$out[] = '把 WooCommerce 的忘記密碼改走 WordPress 的頁面';
		}
		foreach ( [ 'loginpress_custom_js' => '載入自訂的 JavaScript', 'loginpress_custom_css' => '載入自訂的 CSS' ] as $key => $what ) {
			if ( '' !== trim( $this->text( 'loginpress_customization', $key ) ) ) {
				$out[] = $what;
			}
		}
		return $out;
	}

	/** 這一格是陣列，而且不是空的。 */
	private function has_list( string $key ): bool {
		$all  = get_option( 'loginpress_setting', [] );
		$list = is_array( $all ) ? ( $all[ $key ] ?? null ) : null;
		return is_array( $list ) && [] !== array_filter( $list, static fn( $one ): bool => is_scalar( $one ) && '' !== trim( (string) $one ) );
	}

	private function setting( string $key ): string {
		return $this->text( 'loginpress_setting', $key );
	}

	private function text( string $option, string $key ): string {
		$all   = get_option( $option, [] );
		$value = is_array( $all ) ? ( $all[ $key ] ?? '' ) : '';
		if ( true === $value ) {
			return 'on';
		}
		return is_scalar( $value ) ? (string) $value : '';
	}
}
