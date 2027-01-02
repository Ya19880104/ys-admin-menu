<?php
/**
 * 自訂登入網址（v1.9.0）：登入頁換到「網站網址/代稱」，沒登入的人打開 wp-login.php、wp-admin 看到 404（或轉到指定的頁面）。
 * 參考 WPS Hide Login 的做法，程式自己寫。
 *
 * 設定 ys_admin_menu_login_url（自動載入）＝{ slug, redirect }。沒存過（大多數站）＝關：
 *   - 外掛主檔載入時呼叫 bootstrap()。關著時只看一眼已經載入的 alloptions（不查資料庫），一個 hook 都不掛，跟 1.8.0 完全一樣。
 *   - wp-config.php 把 YS_ADMIN_MENU_LOGIN_URL_DISABLED 定義成 true、多站網路、WPS Hide Login 也在作用、存的代稱不合法時一律不作用
 *     （登入回到 wp-login.php）。
 *   - 存檔時驗新填的代稱：小寫英文、數字、連字號與底線，3～200 個字；不能是 WordPress 保留的路徑或查詢變數，也不能跟現有的頁面、
 *     文章、文章類型或分類的網址一樣。沒有改的不重驗。
 *   - 已經存著的、從別的登入網址外掛搬過來的（adopt()）只擋真的會壞的（見 usable_problem()），好猜的照用：換掉等於大家的書籤失效。
 *     每個請求也驗這一種；用別的工具直接改成會壞的值時當成關。
 *
 * 作用中：
 *   - 新網址（/代稱/，結尾斜線照固定網址設定；沒用固定網址時是 /?代稱）載入 wp-login.php：登入、登出、忘記密碼、重設密碼、註冊、
 *     文章密碼、隱私請求確認、管理員信箱確認、後台逾時跳出的登入小視窗（interim-login），都照 WordPress 原本的流程。
 *     固定網址是 /index.php/… 時新網址是 /index.php/代稱/；沒有 /index.php 的 /代稱/（WPS Hide Login 給的是這一種）也認得，會轉過去。
 *     wp-login.php 的最上層變數照原樣宣告成全域；$pagenow＝wp-login.php、SCRIPT_NAME 換成新網址的路徑（is_login() 為真），
 *     本外掛的自訂登入頁、Turnstile、登入次數限制與其他外掛掛在登入頁的功能照常作用。
 *   - site_url、network_site_url、login_url、logout_url、lostpassword_url、register_url 與 wp_redirect 裡指向本站 wp-login.php 的網址
 *     改成新網址（查詢字串原樣保留），寄出的信（重設密碼、新帳號、隱私請求確認）也帶新網址。
 *     例外：文章密碼表單（action=postpass）留在 wp-login.php，前台的密碼表單才不會公開新網址；復原模式的信也留在 wp-login.php
 *     （核心在外掛載入之前就處理那個連結）。
 *   - 沒登入的人：wp-login.php、單站的 wp-signup.php、wp-register.php 顯示佈景主題的 404（或轉到指定的頁面）；wp-admin 轉到 wp-login.php
 *     （或指定的頁面），不在後台的環境裡載入佈景主題（有些佈景主題在 is_admin() 時不載入前台的程式）。wp-activate.php 那裡
 *     WordPress 不載入外掛（WP_INSTALLING），它轉去的 wp-login.php 一樣是 404。已登入的人照常。
 *     不看：admin-ajax.php、admin-post.php、WP-Cron、WP-CLI、REST、XML-RPC。放行：wp-login.php 的文章密碼送出（POST、action=postpass）、
 *     復原模式中、`ys_admin_menu_login_url_allow_request` filter 回 true 的請求（例如落在 wp-login.php 的單一登入）。
 *   - 核心的 /login、/admin、/dashboard 捷徑（wp_redirect_admin_locations）改成只對已登入的人轉址：沒登入的人從那裡會被帶到新網址。
 *   - 轉址（v1.14.0，見 filter_redirect()）：沒登入、也看不出已經知道新網址的人，
 *       後台範圍（wp-admin 底下全部，含 admin-ajax.php、admin-post.php）要求登入 → 轉到 wp-login.php，看到的跟直接打開它一樣；
 *       目的地是訪客自己帶進來的 wp-login.php → 不換；
 *       其他前台的登入轉址 → 照樣換成新網址。前台要不要先登入才能看是店家自己開的（會員專區、整站要登入），那裡的人本來就該到得了
 *       登入頁；從請求分不出是哪一支外掛要求的，所以只認前台網址上的後台工具（BACKEND_QUERY）與訪客自己帶進來的目的地。
 *     只看轉址與「強制重新登入」的網址；印在頁面、回應與信件裡的登入連結照舊（前台的登入彈窗、重設密碼信常從 admin-ajax.php 送出）。
 *
 * 不在匯出檔裡（匯入也不會改它）：登入網址是每個站自己的入口，跟著設定檔搬到別的站或交給別人，等於把新網址交出去。
 *
 * @package YangSheep\AdminMenu\Login
 * @since   1.9.0
 */

namespace YangSheep\AdminMenu\Login;

use YangSheep\AdminMenu\Access\YSAccess;

defined( 'ABSPATH' ) || exit;

final class YSLoginUrl {

	/** wp_options key — { slug, redirect }（自動載入；不存在＝關）。 */
	public const OPTION = 'ys_admin_menu_login_url';

	/** wp-config.php 定義成 true 時整個功能不作用（登入回到 wp-login.php）。 */
	public const DISABLE_CONSTANT = 'YS_ADMIN_MENU_LOGIN_URL_DISABLED';

	/** 讓信任的流程進得了 wp-login.php（或 wp-admin）：回傳 true 才放行，第二個參數是這次請求的資訊。 */
	public const FILTER_ALLOW = 'ys_admin_menu_login_url_allow_request';

	public const SLUG_MIN     = 3;
	public const SLUG_MAX     = 200;
	public const REDIRECT_MAX = 200;

	/** 存檔被擋下時帶回設定頁的代碼。 */
	public const ERROR_CODES = [ 'login_url_format', 'login_url_reserved', 'login_url_exists', 'login_url_redirect' ];

	/** 真的會壞的代稱：WordPress 自己的資料夾、檔案與網址（訂閱、內嵌的網址印在每一頁或別人的網站上，放登入頁等於公開它）。 */
	private const BROKEN = [
		'wp-admin', 'wp-content', 'wp-includes', 'wp-login', 'wp-signup', 'wp-activate', 'wp-register',
		'feed', 'rss', 'rss2', 'rdf', 'atom', 'embed',
	];

	/** 新填的代稱另外不能用的字：好猜的、WordPress 的捷徑（查詢變數、wp- 開頭另外比）。 */
	private const RESERVED = [
		'wp', 'admin', 'login', 'logout', 'dashboard', 'register', 'signup', 'activate', 'feed', 'rss', 'rss2', 'rdf', 'atom',
		'comments', 'trackback', 'embed', 'page', 'search', 'author', 'category', 'tag', 'type', 'attachment', 'index',
		'xmlrpc', 'sitemap', 'cgi-bin',
	];

	/** 前台網址上、其實是後台工具的查詢參數（Gravity Forms 的預覽與列印）：要求登入時比照後台。 */
	private const BACKEND_QUERY = [ 'gf_page' ];

	/** admin-post.php 上「先登入再回來」的授權頁：YS MCP 的連線授權。 */
	private const WAITING_ACTIONS = [ 'ys_mcp_authorize' ];

	/** 沒登入的人打開時不能轉去的路徑第一段（會繞回登入或後台）。 */
	private const REDIRECT_DENY = [ 'wp-login.php', 'wp-admin', 'wp-signup.php', 'wp-activate.php', 'login', 'admin', 'dashboard' ];

	/** 這個請求有沒有在作用（bootstrap() 決定）。 */
	private static bool $active = false;

	private static string $slug = '';

	/** 被擋下時要轉去的本站路徑（空白＝404）。 */
	private static string $redirect = '';

	/** 這個請求是：slug（新網址）、slug_alias（新網址的其他寫法：大小寫、結尾斜線）、空字串（其他）。 */
	private static string $kind = '';

	/** bootstrap() 時 vars.php 算出來的 $pagenow（本外掛改掉之前），用來判斷進來的是哪一支檔案。 */
	private static string $entry = '';

	/** 這個請求的人證明過自己是誰：本來登入著（後來登出也算）、剛登入成功、密碼已經對了正要去做第二步。 */
	private static bool $vouched = false;

	/** FILTER_ALLOW 或復原模式放行了這個請求。只問一次：整合的程式可能是用一次性的驗證。 */
	private static bool $trusted = false;

	/** 正在問 FILTER_ALLOW：回呼自己轉到登入頁時會再走到這裡，不能再問一次。 */
	private static bool $asking = false;

	/** 載入 wp-login.php 之前的 error_reporting（wp-login.php 會重跑 wp-load.php，把它改回預設）。 */
	private static int $error_level = 0;

	/* ─────────────────────────── 啟動 ─────────────────────────── */

	/**
	 * 外掛主檔載入時呼叫（在 WP::init()、wp_magic_quotes() 與 load_default_textdomain() 之前）。關著時什麼都不掛。
	 */
	public static function bootstrap(): void {
		self::$active   = false;
		self::$slug     = '';
		self::$redirect = '';
		self::$kind     = '';
		self::$entry    = '';
		self::$vouched  = false;
		self::$trusted  = false;
		self::$asking   = false;

		$cfg = self::effective();
		if ( '' === $cfg['slug'] ) {
			return;
		}
		self::$active   = true;
		self::$slug     = $cfg['slug'];
		self::$redirect = $cfg['redirect'];
		self::register();
	}

	private static function register(): void {
		// 網址：任何環境都換（WP-CLI、WP-Cron、REST 寄出的信也要帶新網址）。晚一點跑，其他外掛改過的網址也接得到。
		add_filter( 'site_url', [ self::class, 'filter_url' ], 9999 );
		add_filter( 'network_site_url', [ self::class, 'filter_url' ], 9999 );
		foreach ( [ 'logout_url', 'lostpassword_url', 'register_url' ] as $hook ) {
			add_filter( $hook, [ self::class, 'filter_url' ], 9999 );
		}
		add_filter( 'login_url', [ self::class, 'filter_login_url' ], 9999, 3 );
		add_filter( 'wp_redirect', [ self::class, 'filter_redirect' ], 9999 );
		add_action( 'wp_login', [ self::class, 'vouch' ], 10, 0 );
		add_action( 'wp_logout', [ self::class, 'note_logout' ] );
		add_filter( 'recovery_mode_begin_url', [ self::class, 'filter_recovery_begin_url' ], 9999, 3 );
		// 不把新網址加進推測式載入（speculation rules）的排除清單：那份清單印在每個前台頁面的 <head>，等於公開新網址。

		// 核心的 /login、/admin 捷徑：沒登入的人不轉（轉了就把新網址告訴他）。
		remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		add_action( 'template_redirect', [ self::class, 'redirect_admin_locations' ], 1000 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		self::$entry = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		self::$kind  = self::match_url( self::request_path(), self::request_part( PHP_URL_QUERY ) );
		if ( '' !== self::$kind ) {
			// 跟真的打開 wp-login.php 一樣：語言（wp_lang）、復原模式的保護、工具列、is_login() 都照登入頁判斷。
			$GLOBALS['pagenow'] = 'wp-login.php';
			if ( self::pretty() ) {
				$_SERVER['SCRIPT_NAME'] = self::login_path();
			}
		}
		// 最後才跑：其他外掛在 init、wp_loaded 對這個請求做的事（例如單一登入）先做完，跟真的打開 wp-login.php 一樣。
		add_action( 'wp_loaded', [ self::class, 'route' ], PHP_INT_MAX );
	}

	/* ─────────────────────────── 設定讀取 ─────────────────────────── */

	public static function disabled_by_constant(): bool {
		return defined( self::DISABLE_CONSTANT ) && true === constant( self::DISABLE_CONSTANT );
	}

	/** WPS Hide Login 也在作用時不作用（兩個一起改登入網址會互相蓋）。 */
	public static function other_plugin_active(): bool {
		return defined( 'WPS_HIDE_LOGIN_BASENAME' ) || class_exists( '\WPS\WPS_Hide_Login\Plugin', false );
	}

	/**
	 * 已存的設定（沒清理過）。沒存過的站不為不存在的 option 查資料庫：這個 option 一律自動載入，不在 alloptions 裡＝沒存過。
	 *
	 * @return array{slug:string,redirect:string}
	 */
	public static function get(): array {
		$out = [
			'slug'     => '',
			'redirect' => '',
		];
		if ( self::shortcut() ) {
			return $out;
		}
		$raw = get_option( self::OPTION, [] );
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		$out['slug']     = is_string( $raw['slug'] ?? null ) ? $raw['slug'] : '';
		$out['redirect'] = is_string( $raw['redirect'] ?? null ) ? $raw['redirect'] : '';
		return $out;
	}

	/**
	 * 可以不查資料庫、直接當成沒存過嗎（同 YSLoginGuardSettings::shortcut()）：有持久物件快取、有人掛了 pre_option／default_option
	 * filter 時照常 get_option()；這個鍵不在 alloptions 裡才走捷徑。被別的工具改成不自動載入時讀成「關」，打開設定頁或執行
	 * `wp ys-admin-menu login-url get` 會改回自動載入。
	 */
	private static function shortcut(): bool {
		if ( ! function_exists( 'wp_load_alloptions' ) || ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) ) {
			return false;
		}
		if ( false !== has_filter( 'pre_option_' . self::OPTION ) || false !== has_filter( 'pre_option' ) || false !== has_filter( 'default_option_' . self::OPTION ) ) {
			return false;
		}
		$all = wp_load_alloptions();
		return is_array( $all ) && ! array_key_exists( self::OPTION, $all );
	}

	/**
	 * 狀態：active（作用中）、off（沒設定）、constant（wp-config 停用）、multisite、conflict（WPS Hide Login）、invalid（存的代稱不合法）。
	 *
	 * @return array{slug:string,redirect:string,state:string}
	 */
	public static function status(): array {
		$saved = self::get();
		if ( '' === $saved['slug'] ) {
			$state = 'off';
		} elseif ( self::disabled_by_constant() ) {
			$state = 'constant';
		} elseif ( is_multisite() ) {
			$state = 'multisite';
		} elseif ( self::other_plugin_active() ) {
			$state = 'conflict';
		} elseif ( '' !== self::usable_problem( $saved['slug'] ) ) {
			$state = 'invalid';
		} else {
			$state = 'active';
		}
		return [
			'slug'     => $saved['slug'],
			'redirect' => '' === self::redirect_problem( $saved['redirect'], $saved['slug'] ) ? $saved['redirect'] : '',
			'state'    => $state,
		];
	}

	/**
	 * 這個請求實際用的設定（不作用時 slug 是空字串）。
	 *
	 * @return array{slug:string,redirect:string}
	 */
	public static function effective(): array {
		$status = self::status();
		if ( 'active' !== $status['state'] ) {
			return [
				'slug'     => '',
				'redirect' => '',
			];
		}
		return [
			'slug'     => $status['slug'],
			'redirect' => $status['redirect'],
		];
	}

	/** 這個請求有沒有在作用。 */
	public static function is_active(): bool {
		return self::$active;
	}

	/* ─────────────────────────── 驗證 ─────────────────────────── */

	/**
	 * 設定頁、WP-CLI 收到的代稱：去掉前後空白與斜線、轉小寫（貼上整段網址的最後一段也接受）。
	 *
	 * @param mixed $value
	 */
	public static function normalize_slug_input( $value ): string {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( 1 === preg_match( '#^https?://#', $value ) ) {
			$path  = (string) wp_parse_url( $value, PHP_URL_PATH );
			$parts = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
			$value = (string) end( $parts );
		}
		return trim( $value, "/ \t\n\r\0\x0B" );
	}

	/**
	 * 已經存著的代稱能不能用（不查資料庫，每個請求也會跑）：只擋真的會壞的。空字串＝可以用；否則 format、reserved。
	 */
	public static function usable_problem( string $slug ): string {
		if ( strlen( $slug ) > self::SLUG_MAX || 1 !== preg_match( '/^[a-z0-9_-]+$/D', $slug ) ) {
			return 'format';
		}
		if ( in_array( $slug, self::BROKEN, true ) || ( function_exists( 'rest_get_url_prefix' ) && strtolower( (string) rest_get_url_prefix() ) === $slug ) ) {
			return 'reserved';
		}
		// 沒用固定網址時代稱是網址參數：wp-login.php 看到這兩個就換成別的畫面，沒有登入表單。
		return ! self::pretty() && in_array( $slug, [ 'key', 'checkemail' ], true ) ? 'reserved' : '';
	}

	/**
	 * 店家新填的代稱的格式與保留字（不查資料庫）。空字串＝可以用；否則 format、reserved。
	 */
	public static function slug_problem( string $slug ): string {
		if ( strlen( $slug ) < self::SLUG_MIN || strlen( $slug ) > self::SLUG_MAX || 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?$/D', $slug ) ) {
			return 'format';
		}
		if ( 0 === strpos( $slug, 'wp-' ) || false !== strpos( $slug, 'wp-login' ) || false !== strpos( $slug, 'wp-admin' ) || in_array( $slug, self::RESERVED, true ) ) {
			return 'reserved';
		}
		return in_array( $slug, self::query_vars(), true ) ? 'reserved' : self::usable_problem( $slug );
	}

	/**
	 * 設定頁、WP-CLI 收到的代稱：跟存著的一樣就照用，換新的才照新規則查。空字串＝可以存；否則 format、reserved、exists。
	 */
	public static function change_problem( string $slug ): string {
		if ( self::get()['slug'] === $slug ) {
			return self::usable_problem( $slug );
		}
		$problem = self::slug_problem( $slug );
		return '' !== $problem ? $problem : self::conflict_problem( $slug );
	}

	/**
	 * WordPress 的查詢變數（沒用固定網址時新網址是 /?代稱，跟查詢變數撞名會被當成查詢）。
	 *
	 * @return string[]
	 */
	private static function query_vars(): array {
		$vars = [];
		if ( class_exists( '\WP', false ) ) {
			$wp   = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP ? $GLOBALS['wp'] : new \WP();
			$vars = array_merge( (array) $wp->public_query_vars, (array) $wp->private_query_vars );
		}
		return array_values( array_filter( array_map( 'strval', $vars ) ) );
	}

	/**
	 * 跟站上現有的網址撞名（只在存檔時查）：頁面、文章、附件（任何公開的文章類型，最上層），文章類型與分類的網址前綴、彙整，
	 * 分類與標籤的網址前綴。空字串＝沒有；否則 exists。
	 */
	public static function conflict_problem( string $slug ): string {
		if ( function_exists( 'get_post_types' ) && function_exists( 'get_page_by_path' ) ) {
			$types = array_values( array_map( 'strval', (array) get_post_types( [ 'public' => true ] ) ) );
			if ( [] !== $types && null !== get_page_by_path( $slug, OBJECT, $types ) ) {
				return 'exists';
			}
		}
		$taken = [];
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( (array) get_post_types( [], 'objects' ) as $type ) {
				if ( ! is_object( $type ) ) {
					continue;
				}
				if ( is_array( $type->rewrite ?? null ) && is_string( $type->rewrite['slug'] ?? null ) ) {
					$taken[] = $type->rewrite['slug'];
				}
				if ( is_string( $type->has_archive ?? null ) ) {
					$taken[] = $type->has_archive;
				}
			}
		}
		if ( function_exists( 'get_taxonomies' ) ) {
			foreach ( (array) get_taxonomies( [], 'objects' ) as $tax ) {
				if ( is_object( $tax ) && is_array( $tax->rewrite ?? null ) && is_string( $tax->rewrite['slug'] ?? null ) ) {
					$taken[] = $tax->rewrite['slug'];
				}
			}
		}
		$taken[] = (string) get_option( 'category_base', '' );
		$taken[] = (string) get_option( 'tag_base', '' );
		foreach ( $taken as $path ) {
			$parts = array_values( array_filter( explode( '/', strtolower( trim( (string) $path ) ) ), 'strlen' ) );
			if ( isset( $parts[0] ) && $parts[0] === $slug ) {
				return 'exists';
			}
		}
		return '';
	}

	/**
	 * @param mixed $value
	 */
	public static function normalize_redirect_input( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * 被擋下時轉去的本站路徑：空白＝404；要 / 開頭、200 字以內、沒有空白、引號、角括號、反斜線與控制字元，
	 * 不能是別的網站（//），也不能轉回登入、後台或新網址。空字串＝可以用；否則 redirect。
	 */
	public static function redirect_problem( string $path, string $slug ): string {
		if ( '' === $path ) {
			return '';
		}
		if ( strlen( $path ) > self::REDIRECT_MAX || '/' !== $path[0] || 0 === strpos( $path, '//' ) || 1 === preg_match( '/[\s\\\\<>"\'\x00-\x1f\x7f]/', $path ) ) {
			return 'redirect';
		}
		$lower = strtolower( $path );
		$first = (string) strtok( ltrim( $lower, '/' ), '/?#' );
		if ( false !== strpos( $lower, 'wp-login' ) || in_array( $first, self::REDIRECT_DENY, true ) || ( '' !== $slug && $first === $slug ) ) {
			return 'redirect';
		}
		return '';
	}

	/* ─────────────────────────── 網址 ─────────────────────────── */

	private static function pretty(): bool {
		return '' !== (string) get_option( 'permalink_structure', '' );
	}

	/** 網站網址（home）的路徑，沒有結尾斜線（裝在根目錄時是空字串）。不經過 home_url filter：多語外掛會在第二語言的頁面加語言代碼。 */
	private static function home_path(): string {
		$path = wp_parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH );
		return is_string( $path ) ? untrailingslashit( $path ) : '';
	}

	/**
	 * 新網址的路徑（用固定網址時），例如 /adminlogin/、/blog/adminlogin；固定網址是 /index.php/… 時加 /index.php。
	 */
	public static function login_path( string $slug = '' ): string {
		$slug      = '' !== $slug ? $slug : self::$slug;
		$structure = (string) get_option( 'permalink_structure', '' );
		$index     = 0 === strpos( $structure, '/index.php' ) ? '/index.php' : '';
		return self::home_path() . $index . '/' . $slug . ( '/' === substr( $structure, -1 ) ? '/' : '' );
	}

	/**
	 * 新網址。$scheme 同 set_url_scheme()（'relative' 只給路徑）；$slug 不給就用這個請求作用中的代稱。
	 */
	public static function login_url( ?string $scheme = 'login', string $slug = '' ): string {
		$slug = '' !== $slug ? $slug : self::$slug;
		if ( '' === $slug ) {
			return '';
		}
		if ( ! self::pretty() ) {
			$base = 'relative' === $scheme ? self::home_path() : set_url_scheme( untrailingslashit( (string) get_option( 'home', '' ) ), $scheme );
			return $base . '/?' . $slug;
		}
		if ( 'relative' === $scheme ) {
			return self::login_path( $slug );
		}
		return self::origin( $scheme ) . self::login_path( $slug );
	}

	/** 網站網址的 scheme://host[:port]。 */
	private static function origin( ?string $scheme ): string {
		$parts = wp_parse_url( set_url_scheme( untrailingslashit( (string) get_option( 'home', '' ) ), $scheme ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return ( $parts['scheme'] ?? 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/** 原本的 wp-login.php（不經過本外掛的換網址）：復原模式的信、沒登入的人打開 wp-admin 時轉去那裡顯示 404。 */
	public static function raw_wp_login_url( ?string $scheme = 'login' ): string {
		return set_url_scheme( untrailingslashit( (string) get_option( 'siteurl', '' ) ), $scheme ) . '/wp-login.php';
	}

	/** 本站的主機名稱（home、siteurl），小寫。 */
	private static function own_hosts(): array {
		$hosts = [];
		foreach ( [ 'home', 'siteurl' ] as $key ) {
			$host = wp_parse_url( (string) get_option( $key, '' ), PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host );
			}
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * 指向本站 wp-login.php 的網址換成新網址；其他網址原樣回傳。查詢字串與 #片段原樣接在後面（不解碼再編碼）。
	 * 認得：完整網址（本站的主機）、// 開頭、/ 開頭、相對路徑（wp-login.php?…，wp-login.php 自己轉址時用）；路徑最後一段要是 wp-login.php。
	 * 文章密碼（action=postpass）留在 wp-login.php。
	 *
	 * @param mixed $url
	 * @return mixed
	 */
	public static function filter_url( $url ) {
		if ( ! self::$active || ! is_string( $url ) || false === strpos( $url, 'wp-login.php' ) ) {
			return $url;
		}
		$fragment = '';
		$hash     = strpos( $url, '#' );
		$rest     = $url;
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$rest     = substr( $url, 0, $hash );
		}
		$query    = '';
		$question = strpos( $rest, '?' );
		$base     = $rest;
		if ( false !== $question ) {
			$query = substr( $rest, $question + 1 );
			$base  = substr( $rest, 0, $question );
		}
		$slash = strrpos( $base, '/' );
		if ( 'wp-login.php' !== ( false === $slash ? $base : substr( $base, $slash + 1 ) ) ) {
			return $url;
		}

		if ( 1 === preg_match( '#^([a-z][a-z0-9+.-]*):#i', $base, $m ) ) {
			$scheme = strtolower( $m[1] );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return $url;
			}
			$host = wp_parse_url( $base, PHP_URL_HOST );
			if ( ! is_string( $host ) || ! in_array( strtolower( $host ), self::own_hosts(), true ) ) {
				return $url;
			}
			$target = self::login_url( $scheme );
		} elseif ( 0 === strpos( $base, '//' ) ) {
			$host = wp_parse_url( 'http:' . $base, PHP_URL_HOST );
			if ( ! is_string( $host ) || ! in_array( strtolower( $host ), self::own_hosts(), true ) ) {
				return $url;
			}
			$target = (string) preg_replace( '#^https?:#i', '', self::login_url( null ) );
		} elseif ( 0 === strpos( $base, '/' ) ) {
			$target = self::login_url( 'relative' );
		} else {
			$target = self::login_url( null );
		}

		if ( self::stays_on_wp_login( $query ) || '' === $target ) {
			return $url;
		}
		if ( '' !== $query ) {
			$target .= ( false === strpos( $target, '?' ) ? '?' : '&' ) . $query;
		}
		return $target . $fragment;
	}

	/** 文章密碼表單（action=postpass）：前台的密碼表單送到 wp-login.php，才不會在公開的頁面上出現新網址。 */
	private static function stays_on_wp_login( string $query ): bool {
		if ( '' === $query ) {
			return false;
		}
		parse_str( $query, $args );
		return isset( $args['action'] ) && 'postpass' === $args['action'] && ! isset( $args['key'] ) && ! isset( $args['checkemail'] );
	}

	/**
	 * 復原模式的信：核心在外掛載入之前（$pagenow 是 wp-login.php 時）處理這個連結，所以留在 wp-login.php。
	 * 進入復原模式之後，核心把人轉到 wp-login.php?action=entered_recovery_mode：復原模式中的請求放行（見 allowed()）。
	 *
	 * @param mixed  $url
	 * @param string $token
	 * @param string $key
	 * @return mixed
	 */
	public static function filter_recovery_begin_url( $url, #[\SensitiveParameter] $token = '', #[\SensitiveParameter] $key = '' ) {
		if ( ! self::$active || ! is_string( $token ) || ! is_string( $key ) || '' === $token || '' === $key ) {
			return $url;
		}
		$action = class_exists( '\WP_Recovery_Mode_Link_Service', false ) ? \WP_Recovery_Mode_Link_Service::LOGIN_ACTION_ENTER : 'enter_recovery_mode';
		return add_query_arg(
			[
				'action'   => $action,
				'rm_token' => $token,
				'rm_key'   => $key,
			],
			self::raw_wp_login_url()
		);
	}

	/** template_redirect 1000（取代核心的 wp_redirect_admin_locations）：只對已登入的人轉 /admin、/login 這些捷徑。 */
	public static function redirect_admin_locations(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		if ( function_exists( 'wp_redirect_admin_locations' ) ) {
			wp_redirect_admin_locations();
		}
	}

	/* ─────────────────────────── 請求 ─────────────────────────── */

	/** 這個請求網址的一段（PHP_URL_PATH、PHP_URL_QUERY），原樣。 */
	private static function request_part( int $part ): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 只拿來比對
		if ( '' === $uri ) {
			return '';
		}
		$text = wp_parse_url( 1 === preg_match( '#^https?://#i', $uri ) ? $uri : 'http://placeholder' . ( '/' === $uri[0] ? '' : '/' ) . $uri, $part );
		return is_string( $text ) ? $text : '';
	}

	/** 這個請求的路徑（解碼後）。 */
	private static function request_path(): string {
		return rawurldecode( self::request_part( PHP_URL_PATH ) );
	}

	/**
	 * 這個路徑（解碼後）與查詢字串是不是新網址：slug、slug_alias（其他寫法：大小寫、結尾斜線、/index.php 或 ? 換成 /代稱/）、空字串。
	 */
	private static function match_url( string $path, string $query ): string {
		if ( '' === $path ) {
			return '';
		}
		// 路徑已經解碼，網站網址的路徑也解碼再比（裝在中文名稱的子目錄時）。
		$home      = rawurldecode( self::home_path() );
		$canonical = rawurldecode( self::login_path() );
		if ( self::pretty() && $path === $canonical ) {
			return 'slug';
		}
		if ( ! self::pretty() && in_array( $path, [ $home, $home . '/', $home . '/index.php' ], true ) ) {
			return self::match_query( $query );
		}
		$path = strtolower( untrailingslashit( $path ) );
		return strtolower( untrailingslashit( $canonical ) ) === $path || strtolower( $home . '/' . self::$slug ) === $path ? 'slug_alias' : '';
	}

	/**
	 * 沒用固定網址時（/?代稱）：查詢字串是不是新網址。只看第一個參數，不然一個網址就能試一大串。代稱剛好是 WordPress 的查詢變數時
	 * 不可以有等號（代稱是 s 的站，/?s= 是空的搜尋）。
	 */
	private static function match_query( string $query ): string {
		$first = urldecode( explode( '&', $query, 2 )[0] );
		if ( '=' === substr( $first, -1 ) && ! in_array( self::$slug, self::query_vars(), true ) ) {
			$first = substr( $first, 0, -1 );
		}
		if ( $first === self::$slug ) {
			return 'slug';
		}
		return strtolower( $first ) === self::$slug ? 'slug_alias' : '';
	}

	private static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 只跟固定字串比
	}

	/**
	 * wp-login.php 實際會用的 action：跟 wp-login.php 一樣讀 $_REQUEST（POST 蓋過 GET），key、checkemail 會蓋過 action。
	 * 原字串，不清理、不 unslash（wp-login.php 也是拿這個值去比）。
	 */
	private static function login_action(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 照 wp-login.php 原樣判斷
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : 'login';
		if ( isset( $_GET['key'] ) ) {
			$action = 'resetpass';
		}
		if ( isset( $_GET['checkemail'] ) ) {
			$action = 'checkemail';
		}
		// phpcs:enable
		return (string) $action;
	}

	/**
	 * wp_loaded（最後）：新網址載入 wp-login.php；沒登入的人打開 wp-login.php、wp-signup.php、wp-activate.php、wp-register.php、wp-admin 時擋下。
	 */
	public static function route(): void {
		if ( ! self::$active ) {
			return;
		}
		if ( 'slug_alias' === self::$kind && in_array( self::method(), [ 'GET', 'HEAD' ], true ) ) {
			self::redirect_to_canonical();
			return;
		}
		if ( 'slug' === self::$kind || 'slug_alias' === self::$kind ) {
			self::serve_login();
			return;
		}
		if ( is_user_logged_in() ) {
			self::vouch(); // 接下來登出、轉去登入頁也照舊。
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有要求重新登入
			$back = 'wp-login.php' === self::$entry && empty( $_REQUEST['reauth'] ) ? self::waiting_url() : '';
			if ( '' !== $back ) { // 核心對已登入的人只會再顯示一次登入表單。
				nocache_headers();
				wp_safe_redirect( $back );
				exit;
			}
			return;
		}
		$where = self::blocked_entry();
		if ( '' === $where || self::allowed( $where ) ) {
			return;
		}
		self::block( $where );
	}

	/** wp-login、signup、admin，或空字串（不擋）。 */
	private static function blocked_entry(): string {
		if ( 'wp-login.php' === self::$entry ) {
			return 'wp-login';
		}
		if ( 'wp-signup.php' === self::$entry || 'wp-activate.php' === self::$entry ) {
			return 'signup';
		}
		if ( str_contains( self::request_path(), '/wp-register.php' ) ) { // 舊的註冊網址：沒有這個檔案，核心認得它，會轉到註冊頁。
			return 'signup';
		}
		if ( is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && 'admin-post.php' !== self::$entry ) {
			return 'admin';
		}
		return '';
	}

	private static function allowed( string $where ): bool {
		// 文章密碼的送出進得了 wp-login.php，但不是信任的流程：表單帶來的目的地一樣是訪客自己給的。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 文章密碼表單本來就沒有 nonce
		if ( 'wp-login' === $where && 'POST' === self::method() && 'postpass' === self::login_action() && isset( $_POST['post_password'] ) && is_string( $_POST['post_password'] ) ) {
			return true;
		}
		return self::trusted( $where );
	}

	/** 復原模式中（wp-login.php），或整合用的 filter 放行。 */
	private static function trusted( string $where ): bool {
		if ( self::$trusted ) {
			return true;
		}
		if ( 'wp-login' === $where && function_exists( 'wp_is_recovery_mode' ) && wp_is_recovery_mode() ) {
			self::$trusted = true;
			return true;
		}
		if ( self::$asking ) {
			return false; // 還沒說要放行。
		}
		$context = [
			'where'  => $where,
			'action' => 'wp-login' === $where ? self::login_action() : '',
			'method' => self::method(),
		];
		/**
		 * 讓信任的流程進得了 wp-login.php、wp-signup.php／wp-activate.php 或 wp-admin（沒登入的人）。回傳 true 才放行。
		 * v1.14.0 起，後台範圍的請求（含 admin-ajax.php、admin-post.php）要轉去登入頁時也問：放行的照樣轉到新網址。
		 *
		 * @param bool  $allow   預設 false。
		 * @param array $context where（wp-login、signup、admin）、action（wp-login.php 實際會用的 action，原字串、來自請求）、method。
		 */
		self::$asking = true;
		try {
			self::$trusted = true === apply_filters( self::FILTER_ALLOW, false, $context );
		} finally {
			self::$asking = false;
		}
		return self::$trusted;
	}

	/* ─────────────────────────── 轉址（v1.14.0） ─────────────────────────── */

	/** 這個請求的人證明過自己是誰，接下來的轉址照舊換成新網址（wp_login 時、轉去兩步驟登入的第二步之前也呼叫）。 */
	public static function vouch(): void {
		self::$vouched = true;
	}

	/**
	 * wp_logout：剛才登入著的人登出。沒登入的人觸發的登出（編號 0）不算。
	 *
	 * @param mixed $user_id
	 */
	public static function note_logout( $user_id = 0 ): void {
		if ( is_numeric( $user_id ) && (int) $user_id > 0 ) {
			self::vouch();
		}
	}

	/**
	 * login_url：同 filter_url()；「強制重新登入」的網址（auth_redirect() 用的那一種）在後台範圍不給沒登入的人新網址。
	 *
	 * @param mixed $url
	 * @param mixed $redirect
	 * @param mixed $force_reauth
	 * @return mixed
	 */
	public static function filter_login_url( $url, $redirect = '', $force_reauth = false ) {
		$url = self::filter_url( $url );
		// 還不知道現在是誰時不問（問了會提早決定，其他外掛的登入方式還沒掛上）；真的轉址時 filter_redirect() 會再看一次。
		if ( true !== $force_reauth || ! isset( $GLOBALS['current_user'] ) || ! self::is_new_url( $url ) || ! self::must_hide() ) {
			return $url;
		}
		return self::to_wp_login( $url );
	}

	/**
	 * wp_redirect：指向 wp-login.php 的換成新網址；不能讓這個人看到新網址時反過來，換回 wp-login.php（那裡會擋下）。
	 *
	 * @param mixed $location
	 * @return mixed
	 */
	public static function filter_redirect( $location ) {
		// 代稱是 login 又沒用固定網址：重設密碼那一步，wp-login.php 拿掉網址上的帳號（login）與金鑰時會連代稱一起拿掉，補回去。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有
		if ( 'login' === self::$slug && 'slug' === self::$kind && ! self::pretty() && isset( $_GET['key'] ) && remove_query_arg( [ 'key', 'login' ] ) === $location ) {
			return self::login_url( 'relative' ) . '&' . (string) wp_parse_url( $location, PHP_URL_QUERY );
		}
		$new = self::filter_url( $location );
		$raw = $new !== $location; // 目的地寫的是 wp-login.php
		if ( ! $raw && ! self::is_new_url( $location ) ) {
			return $location;
		}
		if ( self::must_hide() ) {
			if ( $raw && ! self::$asking ) { // FILTER_ALLOW 的回呼自己轉的不原樣放：到了 wp-login.php 又會問它，會繞圈。
				return $location;
			}
			$where = self::blocked_entry();
			if ( 'wp-login' === $where || 'signup' === $where ) {
				self::block( $where, did_action( 'wp_loaded' ) > 0 ); // 已經在會被擋下的網址上：換回 wp-login.php 會繞圈，直接擋。
			}
			return self::to_wp_login( $location );
		}
		return $raw && self::is_outsider() && self::brought_by_visitor() ? $location : $new;
	}

	/** 沒登入、不在新網址上，也看不出已經知道新網址的人。還不知道現在是誰時當成沒登入：已登入的人轉到 wp-login.php 一樣打得開。 */
	private static function is_outsider(): bool {
		return '' === self::$kind && ! self::$vouched && ! self::$trusted
			&& ! ( isset( $GLOBALS['current_user'] ) && is_user_logged_in() ) && ! self::came_from_new_url();
	}

	/** 這個請求要求登入時，不能把新網址告訴這個人：後台範圍與會被擋下的網址。 */
	private static function must_hide(): bool {
		if ( ! self::is_outsider() ) {
			return false;
		}
		$where = self::blocked_entry();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看有沒有
		if ( '' === $where && ( is_admin() || [] !== array_intersect_key( array_flip( self::BACKEND_QUERY ), $_GET ) ) ) {
			$where = 'admin'; // admin-ajax.php、admin-post.php、前台網址上的後台工具
		}
		return '' !== $where && ! self::trusted( $where );
	}

	/**
	 * 來源頁或表單欄位就是新網址：這個人已經知道了（例如別的外掛放在登入頁上、送到 admin-post.php 的表單）。
	 * 欄位裡的網址只看前 5 個：全部都看的話，一個請求帶一長串猜的網址就試得出來。
	 */
	private static function came_from_new_url(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- 只拿來比對
		$given = array_filter( array_merge( array_values( $_GET ), array_values( $_POST ) ), static fn( $value ): bool => is_string( $value ) && 1 === preg_match( '#^(?:https?:/)?/#i', $value ) );
		foreach ( array_merge( [ $_SERVER['HTTP_REFERER'] ?? '' ], array_slice( $given, 0, 5 ) ) as $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 只拿來比對
			if ( self::is_new_url( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 目的地的 wp-login.php 是不是訪客自己帶進來的：查詢參數、表單欄位、網址、來源頁裡提到它，或 cookie 的值就是它。
	 * 寧可多認：多認的結果只是跟直接打開 wp-login.php 一樣。
	 */
	private static function brought_by_visitor(): bool {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- 只拿來比對
		$given = [ $_GET, $_POST, $_SERVER['REQUEST_URI'] ?? '', $_SERVER['HTTP_REFERER'] ?? '' ];
		foreach ( $_COOKIE as $value ) {
			$value = is_string( $value ) ? stripslashes( $value ) : '';
			// 統計用的 cookie 會記下到過的網址，只是提到的不算；中間夾了別的字、整理過才看得出來的算。
			if ( self::filter_url( $value ) !== $value || self::mentions_wp_login( str_ireplace( 'wp-login.php', '', $value ) ) ) {
				return true;
			}
		}
		// phpcs:enable
		$found = false;
		array_walk_recursive(
			$given,
			static function ( $value ) use ( &$found ): void {
				$found = $found || ( is_string( $value ) && self::mentions_wp_login( $value ) );
			}
		);
		return $found;
	}

	/** 這段文字裡有沒有 wp-login.php。轉址之前，核心與外掛可能會先解碼（網址編碼、HTML 編碼，最多當成兩次），每一種都看。 */
	private static function mentions_wp_login( string $text ): bool {
		$texts = [ $text ];
		for ( $i = 0; $i < 3; $i++ ) {
			$next = [];
			foreach ( $texts as $text ) {
				if ( self::spells_wp_login( $text ) ) {
					return true;
				}
				array_push( $next, rawurldecode( $text ), html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
			$texts = array_unique( array_diff( $next, $texts ) );
		}
		return false;
	}

	/**
	 * 拿掉標籤與不合法的字之後，會不會剛好拼成 wp-login.php。每個外掛拿掉標籤的寫法不同（連不連內容、認不認得引號裡的 >），
	 * 所以不照某一種寫法：「<」到後面任何一個「>」都當成可能被拿掉。從頭到尾只看一遍，文字很長也不會變慢。
	 */
	private static function spells_wp_login( string $text ): bool {
		$name = 'wp-login.php';
		// 名稱裡沒有 0～9、a～f：% 編碼與空字元的殘留連同這些字一起拿掉，不影響比對。
		$text = strtolower( (string) preg_replace( '/[^g-z.\-<>]/i', '', $text ) );
		if ( false === strpos( $text, '<' ) ) {
			return str_contains( str_replace( '>', '', $text ), $name );
		}
		$at = []; // 每個字出現在名稱的哪幾個位置（用位元表示）。
		foreach ( str_split( $name ) as $i => $char ) {
			$at[ $char ] = ( $at[ $char ] ?? 0 ) | ( 1 << $i );
		}
		$done    = 1 << strlen( $name );
		$matched = 1; // 第 n 個位元＝到這裡剛好對上名稱的前 n 個字。
		$opened  = 0; // 遇到「<」時對到哪裡：之後的每個「>」都可以從那裡接下去。
		for ( $i = 0, $length = strlen( $text ); $i < $length; $i++ ) {
			$char = $text[ $i ];
			if ( '<' === $char ) {
				$opened |= $matched;
			} elseif ( '>' === $char ) {
				$matched |= $opened;
			} else {
				$matched = 1 | ( ( $matched & ( $at[ $char ] ?? 0 ) ) << 1 );
				if ( 0 !== ( $matched & $done ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 這是不是本站的新網址（完整網址、// 開頭、/ 開頭；查詢字串不拘）。
	 *
	 * @param mixed $url
	 */
	private static function is_new_url( $url ): bool {
		if ( ! self::$active || ! is_string( $url ) || false === stripos( $url, self::$slug ) ) {
			return false;
		}
		$parts = wp_parse_url( 0 === strpos( $url, '//' ) ? 'http:' . $url : $url );
		if ( ! is_array( $parts ) || ( isset( $parts['host'] ) && ! in_array( strtolower( $parts['host'] ), self::own_hosts(), true ) ) ) {
			return false;
		}
		return '' !== self::match_url( rawurldecode( $parts['path'] ?? '' ), $parts['query'] ?? '' );
	}

	/** 新網址換回 wp-login.php，其他參數與 #片段原樣。 */
	private static function to_wp_login( string $url ): string {
		$hash     = strpos( $url, '#' );
		$fragment = false === $hash ? '' : substr( $url, $hash );
		$url      = false === $hash ? $url : substr( $url, 0, $hash );
		$question = strpos( $url, '?' );
		$query    = false === $question ? [] : explode( '&', substr( $url, $question + 1 ) );
		if ( ! self::pretty() && [] !== $query && '' !== self::match_query( $query[0] ) ) { // 沒用固定網址時第一個參數就是代稱
			array_shift( $query );
		}
		return self::raw_wp_login_url() . ( [] !== $query ? '?' . implode( '&', $query ) : '' ) . $fragment;
	}

	/**
	 * 授權連線的頁面（WAITING_ACTIONS）把沒登入的人送來 wp-login.php 時，要回去的授權頁網址；不是這種情況回空字串。
	 * block() 用它寫清楚要先登入（不讓人以為壞了，也不寫出新網址）；登入後重新整理，route() 帶回授權頁。
	 */
	private static function waiting_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- 只拿來比對
		$to = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? wp_unslash( $_GET['redirect_to'] ) : '';
		if ( '' === $to || ! in_array( self::method(), [ 'GET', 'HEAD' ], true ) || 0 !== strpos( $to, admin_url( 'admin-post.php' ) . '?' ) ) {
			return '';
		}
		parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $query );
		$action = $query['action'] ?? '';
		return is_string( $action ) && in_array( $action, self::WAITING_ACTIONS, true ) && false !== has_action( 'admin_post_nopriv_' . $action ) ? $to : '';
	}

	/** @param bool $ready 佈景主題能不能用了（wp_loaded 之前還有外掛沒準備好，只顯示一句話）。 */
	private static function block( string $where, bool $ready = true ): void {
		// 轉址不能再經過本外掛換網址（會把 wp-login.php 換成新網址）。
		remove_filter( 'wp_redirect', [ self::class, 'filter_redirect' ], 9999 );
		if ( $ready && 'wp-login' === $where && '' !== self::waiting_url() ) {
			nocache_headers();
			wp_die(
				esc_html__( '請先在同一個瀏覽器登入這個網站的後台，再回到這一頁重新整理，就會繼續連線。', 'ys-admin-menu' ),
				esc_html__( '請先登入後台', 'ys-admin-menu' ),
				[ 'response' => 403 ]
			);
		}
		if ( '' !== self::$redirect ) {
			wp_safe_redirect( home_url( self::$redirect ), 302 );
			exit;
		}
		if ( 'admin' === $where ) {
			// 本站的 wp-login.php（siteurl 的主機；跟 home 不同主機時 wp_safe_redirect 會改轉到 wp-admin，變成繞圈）。
			wp_redirect( self::raw_wp_login_url(), 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- 自己的網址
			exit;
		}
		if ( $ready ) {
			self::render_404();
		}
		nocache_headers();
		wp_die( '找不到這個頁面。', '', [ 'response' => 404 ] ); // 可能還在載入外掛，這時候不能翻譯。
	}

	/** 佈景主題的 404（跟一般找不到的網址一樣），HEAD 只回狀態。 */
	private static function render_404(): void {
		$GLOBALS['pagenow'] = 'index.php';
		status_header( 404 );
		nocache_headers();
		if ( 'HEAD' === self::method() ) {
			exit;
		}
		if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof \WP_Query ) {
			$GLOBALS['wp_query']->set_404();
		}
		$template = get_404_template();
		if ( '' === $template ) {
			$template = get_index_template();
		}
		if ( '' !== $template && is_file( $template ) ) {
			include $template;
			exit;
		}
		wp_die( esc_html__( '找不到這個頁面。', 'ys-admin-menu' ), '', [ 'response' => 404 ] );
	}

	/** 新網址的其他寫法（見 match_url()）轉到正式的寫法，查詢字串照帶（重設密碼的 cookie 綁在網址的路徑上，寫法要一致）。 */
	private static function redirect_to_canonical(): void {
		$query = isset( $_SERVER['QUERY_STRING'] ) && is_string( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- wp_safe_redirect 會清理
		wp_safe_redirect( self::login_url( null ) . ( '' !== $query ? ( self::pretty() ? '?' : '&' ) . $query : '' ), 302 );
		exit;
	}

	/**
	 * 載入 wp-login.php（跟真的打開它一樣），然後結束這個請求。
	 * 快取外掛與 CDN 認得 wp-login.php、不認得新網址，所以這一頁自己說不可以快取。不快取的標頭 wp-login.php 會送，這裡不重複送。
	 */
	private static function serve_login(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- 快取外掛共用的常數
		}
		add_filter( 'nocache_headers', [ self::class, 'no_store' ], PHP_INT_MAX );
		self::$error_level = error_reporting();
		add_action( 'login_init', [ self::class, 'restore_error_level' ], PHP_INT_MIN );
		self::require_login_screen();
		exit;
	}

	/**
	 * 在函式裡 require wp-login.php：它最上層的變數在真的打開 wp-login.php 時都是全域變數，這裡先宣告成全域，
	 * login_header()、login_footer() 與其他外掛的 hook 才讀得到（清單照 WordPress 7.1 的 wp-login.php；舊版用到的是其中一部分）。
	 */
	private static function require_login_screen(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride -- 跟真的打開 wp-login.php 一樣，這些本來就是全域變數
		global $error, $interim_login, $action, $user_login, $errors, $default_actions, $secure, $http_post, $login_link_separator,
			$redirect_to, $requested_redirect_to, $user, $user_name, $user_email, $secure_cookie, $customize_login, $reauth,
			$rp_cookie, $rp_path, $rp_login, $rp_key, $value, $key, $result, $message, $request_id, $hasher, $expire,
			$lostpassword_redirect, $registration_redirect, $registration_url, $remind_me_link, $remind_interval, $admin_email,
			$admin_email_lifespan, $admin_email_check_interval, $admin_email_help_url, $accessibility_text, $change_link,
			$html_link, $query, $query_component, $rememberme, $rememberme_help_text, $aria_describedby, $has_errors,
			$login_script, $url;
		require ABSPATH . 'wp-login.php';
	}

	/**
	 * wp-login.php 送的不快取標頭：WordPress 6.7 以前，沒登入的人少了 no-store 與 private，補成一樣的。
	 *
	 * @param mixed $headers
	 * @return array<string, mixed>
	 */
	public static function no_store( $headers ): array {
		$headers                  = is_array( $headers ) ? $headers : [];
		$headers['Cache-Control'] = 'no-cache, must-revalidate, max-age=0, no-store, private';
		return $headers;
	}

	/** login_init（最前面）：wp-login.php 重跑 wp-load.php 時改掉的 error_reporting 改回來（WP_DEBUG 的站）。 */
	public static function restore_error_level(): void {
		error_reporting( self::$error_level );
	}

	/* ─────────────────────────── 設定頁 ─────────────────────────── */

	/**
	 * 儲存（由 YSWhiteLabelAdmin::handle_save_settings 在驗過權限與 nonce 之後呼叫）。表單沒有這張卡片的欄位就不動。
	 * 不合法的欄位不存、保留原本的值，回傳錯誤代碼。
	 *
	 * @param array<string, mixed> $post 已 wp_unslash 的 $_POST。
	 * @return string[]
	 */
	public static function save_settings( array $post ): array {
		if ( ! YSAccess::can_manage() || ! array_key_exists( 'login_url_slug', $post ) ) {
			return [];
		}
		$current  = self::get();
		$errors   = [];
		$slug     = self::normalize_slug_input( $post['login_url_slug'] );
		$redirect = 'redirect' === ( $post['login_url_blocked'] ?? '' ) ? self::normalize_redirect_input( $post['login_url_redirect'] ?? '' ) : '';

		if ( '' !== $slug ) {
			$problem = self::change_problem( $slug );
			if ( '' !== $problem ) {
				$errors[] = 'login_url_' . $problem;
				$slug     = $current['slug'];
			}
		}
		if ( '' !== self::redirect_problem( $redirect, $slug ) ) {
			$errors[] = 'login_url_redirect';
			$redirect = '' === self::redirect_problem( $current['redirect'], $slug ) ? $current['redirect'] : '';
		}
		self::store( $slug, $redirect );
		return $errors;
	}

	/**
	 * 從別的登入網址外掛搬過來：代稱照原樣存（只轉成小寫），原本的書籤才能繼續用。好猜的、跟頁面撞名的也收（原本那支外掛一樣會蓋住
	 * 那一頁），只擋真的會壞的（見 usable_problem()）。原本那支還在作用時可以先存：YS 這邊不作用，等它停用才接手。
	 *
	 * @param mixed  $slug     對方存的代稱。
	 * @param string $redirect 被擋下時轉去的本站路徑（空白＝404）。
	 * @param bool   $dry_run  只檢查，不寫入。
	 * @return string 空字串＝可以（已經寫入）；否則 format、reserved、redirect，什麼都沒寫。有沒有真的寫進資料庫請呼叫端自己讀回來看。
	 */
	public static function adopt( $slug, string $redirect = '', bool $dry_run = false ): string {
		$slug    = is_string( $slug ) ? strtolower( $slug ) : '';
		$problem = self::usable_problem( $slug );
		if ( '' === $problem ) {
			$problem = self::redirect_problem( $redirect, $slug );
		}
		if ( '' === $problem && ! $dry_run ) {
			self::store( $slug, $redirect );
			YSAccess::heal_autoload( self::OPTION ); // 內容相同、但被改成不自動載入的，存了也讀不到。
		}
		return $problem;
	}

	/** 存起來（空白代稱＝刪掉，回到 wp-login.php）。 */
	public static function store( string $slug, string $redirect ): void {
		if ( '' === $slug ) {
			delete_option( self::OPTION );
			return;
		}
		update_option(
			self::OPTION,
			[
				'slug'     => $slug,
				'redirect' => $redirect,
			],
			true
		);
	}

	/**
	 * 設定頁需要的值（打開設定頁時順便把被改成不自動載入的設定改回來）。
	 *
	 * @return array<string, mixed>
	 */
	public static function settings_view(): array {
		$healed = YSAccess::heal_autoload( self::OPTION );
		$status = self::status();
		$active = 'active' === $status['state'];
		$usable = '' === self::usable_problem( $status['slug'] );
		$new    = '[a-z0-9][a-z0-9_\\-]{' . ( self::SLUG_MIN - 2 ) . ',' . ( self::SLUG_MAX - 2 ) . '}[a-z0-9]';
		return [
			'slug'     => $status['slug'],
			'redirect' => $status['redirect'],
			'state'    => $status['state'],
			'url'      => $usable ? self::login_url( 'login', $status['slug'] ) : '',
			'weak'     => $usable && '' !== self::slug_problem( $status['slug'] ),
			'max'      => self::SLUG_MAX,
			'pattern'  => $usable ? $new . '|' . $status['slug'] : $new, // 存著的照新規則不合格時，瀏覽器也不可以擋住送出
			'prefix'   => self::url_prefix(),
			'conflict' => $active ? self::conflict_problem( $status['slug'] ) : '',
			'healed'   => $healed,
			'constant' => self::DISABLE_CONSTANT,
		];
	}

	/** 設定頁欄位前面那一段（新網址去掉代稱），例如 https://example.com/、https://example.com/index.php/、https://example.com/?。 */
	public static function url_prefix(): string {
		if ( ! self::pretty() ) {
			return set_url_scheme( untrailingslashit( (string) get_option( 'home', '' ) ), 'login' ) . '/?';
		}
		$structure = (string) get_option( 'permalink_structure', '' );
		return self::origin( 'login' ) . self::home_path() . ( 0 === strpos( $structure, '/index.php' ) ? '/index.php' : '' ) . '/';
	}
}
