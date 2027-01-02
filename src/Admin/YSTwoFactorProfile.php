<?php
/**
 * 後台帳號自己的兩步驟頁、緩衝中的設定精靈、到期前的提醒信（v1.13.0）。
 *
 * - 自己的頁：掛在「個人資料」底下，看得到後台的帳號都開得到。側欄那一列被選單規則藏起來時，右上角的個人選單還有入口。
 * - 緩衝中：每次登入在後台跳出設定精靈。它是角落的一塊，不蓋住整頁、不擋正在做的事；按「稍後再設」之後這次登入不再跳，
 *   只在頁面上方留一行灰字。「按過」記在這一次的登入狀態上，換一台、重新登入就會再跳一次。
 * - 提醒信：每天早上看一次，到期前 3 天寄；同一個期限只寄一封，寄不出去的下一次再試。
 *
 * 對象一律是目前登入的人，網址與表單改不了。沒開功能時什麼都不掛。
 *
 * 這裡只決定顯示什麼。別的外掛掛在我們的 filter 上的程式出錯時，不放入口、不提醒，頁面照常；登入檢查照樣擋，那在 YSTwoFactorGate。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Security\YSStaff;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactor;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorAssets;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPanel;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorTrouble;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorProfile {

	/** 自己的兩步驟頁（掛在「個人資料」底下，看得到後台的人都有）。 */
	public const PAGE_SLUG = 'ys-admin-menu-my-two-factor';

	/** 每天寄提醒信的排程。 */
	public const CRON_HOOK = 'ys_admin_menu_2fa_remind';

	/** 「稍後再設」（admin-ajax 與 admin-post 共用），也是 nonce 的動作名稱。 */
	public const ACTION_LATER = 'ys_admin_menu_2fa_later';

	/** 登入狀態上「這次登入按過稍後再設」的記號。 */
	private const SESSION_LATER = 'ys2fa_later';

	/** 最後一次通過第二步的時間（使用者資料）。登出之後登入狀態就不在了，要另外記。 */
	public const META_LAST = YSTwoFactorUser::META_LAST;

	/** 到期前幾天寄信。 */
	private const REMIND_DAYS = 3;

	/** 排程一次最多寄幾封；還有剩的幾分鐘後接著寄，不會一次把主機的寄信額度用完。 */
	private const MAIL_BATCH = 50;

	/** 一次從資料庫拿幾個人來看（大部分已經寄過，不會每個都寄）。 */
	private const SCAN_BATCH = 500;

	public static function register(): void {
		add_action( self::CRON_HOOK, [ self::class, 'remind_due' ] );
		if ( ! YSTwoFactor::is_active() ) {
			return;
		}
		add_action( 'init', [ self::class, 'sync_schedule' ] );
		add_filter( 'attach_session_information', [ self::class, 'remember_pass' ], PHP_INT_MAX, 2 );
		// 選單規則會在 999 拿掉「不能看的選單」的連結；這一個入口不受選單規則影響，所以在那之後才加。
		add_action( 'wp_before_admin_bar_render', [ self::class, 'add_toolbar_link' ], 1001 );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', [ self::class, 'add_page' ] );
		add_action( 'admin_menu', [ self::class, 'keep_page_open' ], PHP_INT_MAX );
		add_filter( 'submenu_file', [ self::class, 'mark_current' ], 5 ); // 選單規則在 10 處理搬過家的項目，讓它有最後決定權
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
		add_action( 'all_admin_notices', [ self::class, 'print_line' ], 1 );
		add_action( 'admin_footer', [ self::class, 'print_dialog' ] );
		add_action( 'admin_post_' . self::ACTION_LATER, [ self::class, 'handle_later' ] );
		add_action( 'wp_ajax_' . self::ACTION_LATER, [ self::class, 'handle_later' ] );
	}

	/* ─────────────────────────── 自己的兩步驟頁 ─────────────────────────── */

	public static function url(): string {
		return add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'profile.php' ) );
	}

	public static function add_page(): void {
		add_submenu_page(
			'profile.php',
			__( '兩步驟登入', 'ys-admin-menu' ),
			__( '兩步驟登入', 'ys-admin-menu' ),
			'read',
			self::PAGE_SLUG,
			[ self::class, 'render' ]
		);
		if ( ! self::applies() ) {
			// 不適用的帳號不多一列選單；網址照樣開得到，頁面會說明不需要。
			remove_submenu_page( 'profile.php', self::PAGE_SLUG );
		}
	}

	/**
	 * 選單規則把「個人資料」藏起來、或搬到別的選單底下時，WordPress 會因為在側欄找不到這一頁而回「沒有權限」。
	 * 被要求設定的人一定要開得到，所以把找不到上層、和搬家之後的頁面代號也登記起來；權限仍然是 read。
	 */
	public static function keep_page_open(): void {
		global $plugin_page, $parent_file, $title, $_registered_pages;
		if ( self::PAGE_SLUG !== $plugin_page || ! current_user_can( 'read' ) ) {
			return;
		}
		$before = $parent_file; // 下面兩個函式都會改它
		$_registered_pages[ get_plugin_page_hookname( self::PAGE_SLUG, (string) get_admin_page_parent() ) ] = true;
		$parent_file = $before;
		// 找不到上層時核心用的代號。寫死是因為這時候上層可能還在，之後核心把只剩一項的子選單收掉才變成找不到。
		$_registered_pages[ 'admin_page_' . self::PAGE_SLUG ] = true;
		$title = __( '兩步驟登入', 'ys-admin-menu' ); // 側欄沒有這一列時，WordPress 查不到標題
	}

	/** 上方工具列右上角的個人選單，放在「登出」前面。 */
	public static function add_toolbar_link(): void {
		$bar = $GLOBALS['wp_admin_bar'] ?? null;
		if ( ! is_object( $bar ) || ! method_exists( $bar, 'add_node' ) || ! self::applies() || ! self::can_open_admin() ) {
			return;
		}
		$logout = $bar->get_node( 'logout' );
		if ( $logout ) {
			$bar->remove_node( 'logout' );
		}
		$bar->add_node(
			[
				'parent' => 'user-actions',
				'id'     => 'ys-admin-menu-2fa',
				'title'  => esc_html__( '兩步驟登入', 'ys-admin-menu' ),
				'href'   => self::url(),
			]
		);
		if ( $logout ) {
			$bar->add_node( $logout );
		}
	}

	public static function render(): void {
		[ $text, $panel ] = YSTwoFactorTrouble::attempt(
			static function (): array {
				$user   = wp_get_current_user();
				$status = YSTwoFactorPolicy::status( $user );
				return 'off' === $status['rule']
					? [ __( '你的帳號目前不需要兩步驟登入。', 'ys-admin-menu' ), '' ]
					: [ self::deadline_text( $status, true ), YSTwoFactorPanel::render( $user, 'admin' ) ];
			}
		) ?? [ YSTwoFactorTrouble::message(), '' ];
		include YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/two-factor-own.php';
	}

	/**
	 * 在自己的頁時，側欄亮起這一列。能管理使用者的人，這一列在「使用者」底下，網址卻是 profile.php，WordPress 自己對不起來。
	 *
	 * @param string|null $submenu_file 目前要亮的那一列。
	 * @return string|null
	 */
	public static function mark_current( $submenu_file ) {
		return self::PAGE_SLUG === ( $GLOBALS['plugin_page'] ?? null ) ? self::PAGE_SLUG : $submenu_file;
	}

	/**
	 * 沒有設定完成時的一句話；不用提醒就是空字串。
	 *
	 * @param array<string,mixed> $status YSTwoFactorPolicy::status() 的結果。
	 * @param bool                $own    在自己的頁：下面的面板已經寫了原因，這裡只講期限。
	 */
	public static function deadline_text( array $status, bool $own = false ): string {
		if ( YSTwoFactorPolicy::GRACE !== $status['state'] ) {
			return '';
		}
		if ( $status['weak'] && $own ) {
			/* translators: %d: days left */
			return sprintf( __( '還有 %d 天可以補上，之後要先補好才能登入。', 'ys-admin-menu' ), $status['days_left'] );
		}
		return $status['weak']
			/* translators: %d: days left */
			? sprintf( __( '只有 Email 驗證碼還不夠，請再加一種方式。還有 %d 天。', 'ys-admin-menu' ), $status['days_left'] )
			/* translators: %d: days left */
			: sprintf( __( '還有 %d 天可以設定，之後要先設定好才能登入。', 'ys-admin-menu' ), $status['days_left'] );
	}

	/* ─────────────────────────── 緩衝中的設定精靈 ─────────────────────────── */

	/**
	 * 這一頁要不要提醒目前的人。問不出來（別的外掛出錯）就不提醒：每一個後台頁面都會問。
	 *
	 * @return array{mode:string,status:array<string,mixed>} mode：''（不用）、dialog（跳出精靈）、line（只留一行灰字）。
	 */
	private static function prompt(): array {
		$none = [ 'mode' => '', 'status' => [] ];
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- 只看現在是哪一頁
		if ( self::PAGE_SLUG === $page || defined( 'IFRAME_REQUEST' ) || ! is_user_logged_in() ) {
			return $none;
		}
		return YSTwoFactorTrouble::attempt(
			static function () use ( $none ): array {
				$status = YSTwoFactorPolicy::status( wp_get_current_user() );
				if ( YSTwoFactorPolicy::GRACE !== $status['state'] ) {
					return $none;
				}
				$session = \WP_Session_Tokens::get_instance( get_current_user_id() )->get( wp_get_session_token() );
				$later   = ! is_array( $session ) || ! empty( $session[ self::SESSION_LATER ] );
				$screen  = get_current_screen();
				$editing = $screen && ( ! empty( $screen->is_block_editor ) || 'post' === ( $screen->base ?? '' ) );
				// 正在寫文章、改商品時不跳出來，換到別的頁面才跳。
				return [ 'mode' => $later || $editing ? 'line' : 'dialog', 'status' => $status ];
			},
			$none
		);
	}

	public static function enqueue(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- 只看現在是哪一頁
		if ( self::PAGE_SLUG === $page ) {
			YSTwoFactorAssets::enqueue( 'admin' );
			self::enqueue_own();
			return;
		}
		$mode = self::prompt()['mode'];
		if ( 'dialog' === $mode ) {
			YSTwoFactorAssets::enqueue( 'front' ); // 只差在不連帶載入中央樣式，見 enqueue_own()
		}
		if ( '' !== $mode ) {
			self::enqueue_own();
		}
	}

	/**
	 * 本頁與精靈外框的樣式與程式；設定頁也用同一份。
	 *
	 * 中央樣式只在自己的兩頁載入。精靈會出現在每一個後台頁面，在那些頁面載入的話，會改到 WooCommerce 這類頁面的分頁籤，
	 * 也會蓋掉 YS CART 頁面自帶的那一份；精靈要用的按鈕與欄位樣式另外寫在自己的範圍裡。
	 */
	public static function enqueue_own(): void {
		$page    = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- 只看現在是哪一頁
		$central = in_array( $page, [ self::PAGE_SLUG, YSTwoFactorAdmin::PAGE_SLUG ], true );
		wp_enqueue_style( 'ys-admin-menu-two-factor-admin', YS_ADMIN_MENU_PLUGIN_URL . 'assets/css/ys-admin-menu-two-factor-admin.css', $central ? [ 'ys-admin-ui' ] : [], YS_ADMIN_MENU_VERSION );
		wp_enqueue_script( 'ys-admin-menu-two-factor-admin', YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-two-factor-admin.js', [], YS_ADMIN_MENU_VERSION, true );
	}

	/** 按過「稍後再設」之後，頁面最上方的一行灰字。 */
	public static function print_line(): void {
		$prompt = self::prompt();
		if ( 'line' !== $prompt['mode'] || ! empty( get_current_screen()->is_block_editor ) ) {
			return;
		}
		printf(
			'<p class="ys-am-2fa-line">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html( self::deadline_text( $prompt['status'] ) ),
			esc_url( self::url() ),
			esc_html__( '現在設定兩步驟登入', 'ys-admin-menu' )
		);
	}

	public static function print_dialog(): void {
		$prompt = self::prompt();
		if ( 'dialog' !== $prompt['mode'] ) {
			return;
		}
		$text   = self::deadline_text( $prompt['status'] );
		$wizard = self::wizard( wp_get_current_user() );
		include YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/two-factor-dialog.php';
	}

	/** 設定精靈的內容（不含外框）。還有幾天、「稍後再設」由外框放，精靈裡不重複。畫不出來時是空字串，外框改放連結。 */
	public static function wizard( \WP_User $user ): string {
		return YSTwoFactorTrouble::attempt( static fn(): string => YSTwoFactorPanel::wizard( $user, 'admin', [ 'later' => false ] ), '' );
	}

	/** 「稍後再設」：在自己目前這一個登入狀態記一下。admin-ajax 回 JSON；沒有 JavaScript 時走 admin-post，回到原本的頁面。 */
	public static function handle_later(): void {
		check_admin_referer( self::ACTION_LATER );
		$sessions = \WP_Session_Tokens::get_instance( get_current_user_id() );
		$token    = wp_get_session_token();
		$session  = $sessions->get( $token );
		if ( is_array( $session ) ) {
			$session[ self::SESSION_LATER ] = 1;
			$sessions->update( $token, $session );
		}
		if ( wp_doing_ajax() ) {
			wp_send_json_success();
		}
		$back = wp_get_referer();
		wp_safe_redirect( is_string( $back ) && '' !== $back ? $back : admin_url() );
		exit;
	}

	/* ─────────────────────────── 最後通過時間 ─────────────────────────── */

	/**
	 * attach_session_information（最後）：這次登入帶著「第二步通過」的標記時，記下時間。內容原樣交回。
	 *
	 * @param mixed $info
	 * @param mixed $user_id
	 * @return mixed
	 */
	public static function remember_pass( $info, $user_id ) {
		$at = is_array( $info ) ? (int) ( $info[ YSTwoFactor::SESSION_KEY ]['t'] ?? 0 ) : 0;
		if ( $at > 0 ) {
			update_user_meta( (int) $user_id, self::META_LAST, $at );
		}
		return $info;
	}

	/** 最後一次通過第二步是什麼時候（UTC 秒）；沒有就是 0。 */
	public static function last_pass( int $user_id ): int {
		$last = (int) get_user_meta( $user_id, self::META_LAST, true );
		foreach ( \WP_Session_Tokens::get_instance( $user_id )->get_all() as $session ) {
			$last = max( $last, (int) ( $session[ YSTwoFactor::SESSION_KEY ]['t'] ?? 0 ) );
		}
		return $last;
	}

	/* ─────────────────────────── 提醒信 ─────────────────────────── */

	/** 功能開著就排每天早上九點（網站時區），關著就拿掉。 */
	public static function sync_schedule(): void {
		if ( ! YSTwoFactor::is_active() ) {
			wp_unschedule_hook( self::CRON_HOOK );
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$nine = current_datetime()->setTime( 9, 0 );
			if ( $nine->getTimestamp() <= time() ) {
				$nine = $nine->modify( '+1 day' );
			}
			wp_schedule_event( $nine->getTimestamp(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * 排程：寄給 3 天內到期、還沒設定完成的人。一次寄一批，還有剩就幾分鐘後接著寄。
	 *
	 * @param mixed $after 上一批寄到哪個使用者編號。
	 */
	public static function remind_due( $after = 0 ): void {
		if ( ! YSTwoFactor::is_active() ) {
			wp_unschedule_hook( self::CRON_HOOK );
			return;
		}
		$now   = time();
		$after = max( 0, (int) $after );
		$sent  = 0;
		do {
			$ids = YSTwoFactorUsers::due( $now, $now + self::REMIND_DAYS * DAY_IN_SECONDS, $after, self::SCAN_BATCH );
			if ( [] === $ids ) {
				return;
			}
			cache_users( $ids );
			foreach ( $ids as $id ) {
				$after = $id;
				$user  = get_userdata( $id );
				if ( $user instanceof \WP_User && self::remind_once( $user, $now ) && ++$sent >= self::MAIL_BATCH ) {
					wp_schedule_single_event( $now + 5 * MINUTE_IN_SECONDS, self::CRON_HOOK, [ $after ] );
					return;
				}
			}
		} while ( true );
	}

	/** 這個人到期前 3 天內、這個期限還沒寄過，就寄一封。 @return bool 有沒有寄出去。 */
	public static function remind_once( \WP_User $user, int $now ): bool {
		$status = YSTwoFactorPolicy::status( $user );
		if ( YSTwoFactorPolicy::GRACE !== $status['state'] || $status['deadline'] > $now + self::REMIND_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		if ( (int) get_user_meta( (int) $user->ID, YSTwoFactorUser::META_REMINDED, true ) === $status['deadline'] ) {
			return false;
		}
		return self::send_reminder( $user, $status );
	}

	/**
	 * 寄提醒信。先記下這個期限寄過，寄不出去再拿掉：同時跑兩個排程時不會寄兩封。
	 *
	 * @param array<string,mixed> $status YSTwoFactorPolicy::status() 的結果。
	 */
	public static function send_reminder( \WP_User $user, array $status ): bool {
		$id     = (int) $user->ID;
		$link   = self::setup_url( $user ); // 會問別的外掛，問不出來時不可以已經記成寄過
		$before = get_user_meta( $id, YSTwoFactorUser::META_REMINDED, true );
		update_user_meta( $id, YSTwoFactorUser::META_REMINDED, $status['deadline'] );
		$site = wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES );
		if ( YSTwoFactorPolicy::GRACE === $status['state'] ) {
			/* translators: 1: site name, 2: days left */
			$subject = sprintf( __( '[%1$s] 還有 %2$d 天，請設定兩步驟登入', 'ys-admin-menu' ), $site, $status['days_left'] );
			/* translators: %s: date and time */
			$when = sprintf( __( '請在 %s 之前設定好。之後登入時，要先設定完成才能進去。', 'ys-admin-menu' ), wp_date( 'Y-m-d H:i', $status['deadline'] ) );
		} else {
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] 請設定兩步驟登入', 'ys-admin-menu' ), $site );
			$when    = __( '設定的期限已經過了，下次登入時會先帶你設定。', 'ys-admin-menu' );
		}
		$body = implode(
			"\n\n",
			[
				/* translators: %s: user name */
				sprintf( __( '%s 你好：', 'ys-admin-menu' ), $user->display_name ),
				/* translators: 1: site name, 2: login name */
				sprintf( __( '「%1$s」要求你的帳號 %2$s 使用兩步驟登入：除了密碼，再確認一次是本人。', 'ys-admin-menu' ), $site, $user->user_login ),
				$when,
				__( '到這裡設定：', 'ys-admin-menu' ) . "\n" . $link,
			]
		);
		if ( wp_mail( $user->user_email, $subject, $body ) ) {
			return true;
		}
		if ( '' === $before ) {
			delete_user_meta( $id, YSTwoFactorUser::META_REMINDED );
		} else {
			update_user_meta( $id, YSTwoFactorUser::META_REMINDED, $before );
		}
		return false;
	}

	/** 這個人要去哪裡設定：後台帳號到自己的兩步驟頁，會員到會員中心（會員進不了後台，不給後台網址）。 */
	private static function setup_url( \WP_User $user ): string {
		$url = self::url();
		if ( ! YSStaff::is( $user ) ) {
			$url = YSTwoFactorSettings::get()['woocommerce'] && function_exists( 'wc_get_account_endpoint_url' )
				? (string) wc_get_account_endpoint_url( 'two-factor' )
				: home_url( '/' );
		}
		/**
		 * 提醒信裡的設定網址。
		 *
		 * @param string   $url
		 * @param \WP_User $user
		 */
		return (string) apply_filters( 'ys_admin_menu_2fa_setup_url', $url, $user );
	}

	/** 要不要給目前的人這個功能的入口；問不出來就不給。 */
	private static function applies(): bool {
		return YSTwoFactorTrouble::attempt( static fn(): bool => 'off' !== YSTwoFactorPolicy::rule( wp_get_current_user() ), false );
	}

	/** 這個人進不進得了後台（WooCommerce 會把一般顧客擋在外面，給了連結也開不了）；問不出來就當作進不了。 */
	private static function can_open_admin(): bool {
		return is_admin() || YSTwoFactorTrouble::attempt( static fn(): bool => YSStaff::is( wp_get_current_user() ), false );
	}
}
