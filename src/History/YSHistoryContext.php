<?php
/**
 * 一筆操作「是誰、從哪裡」做的（v1.13.0）。
 *
 * - 排程與背景工作一律算系統，不會掛在剛好登入的人名下：有人打開網頁時順便觸發的排程，不是那個人做的。
 * - 一般會員只存編號，不存帳號名稱：很多站的會員帳號就是 Email。後台帳號存帳號名稱，刪除之後仍看得到是誰。
 *   分不出是哪一種時（別的外掛出錯）當成會員，這一筆照樣記。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

use YangSheep\AdminMenu\Security\YSClientIp;
use YangSheep\AdminMenu\Security\YSStaff;

defined( 'ABSPATH' ) || exit;

final class YSHistoryContext {

	/** 從哪裡操作。admin 後台、front 前台、login 登入頁、rest 其他程式（REST）、cron 排程、cli 命令列、xmlrpc、mcp（YS MCP）。 */
	public const ORIGINS = [ 'admin', 'front', 'login', 'rest', 'cron', 'cli', 'xmlrpc', 'mcp' ];

	/** 正在執行的背景工作（Action Scheduler 的編號；可能一個裡面又跑一個）。 @var int[] */
	private static array $tasks = [];

	/** 掛 hook：只記「現在有沒有背景工作在跑」，不查資料。 */
	public static function register(): void {
		add_action( 'action_scheduler_before_execute', [ self::class, 'task_begin' ], 0 );
		// ignored：開始之後發現別的程序已經做過了，直接跳過，不會再有「做完」的通知。
		foreach ( [ 'action_scheduler_after_execute', 'action_scheduler_failed_execution', 'action_scheduler_failed_validation', 'action_scheduler_execution_ignored' ] as $hook ) {
			add_action( $hook, [ self::class, 'task_end' ], PHP_INT_MAX );
		}
	}

	/** @param mixed $id */
	public static function task_begin( $id = 0 ): void {
		self::$tasks[] = is_numeric( $id ) ? (int) $id : 0;
	}

	/**
	 * 一件背景工作結束。照編號收，不是收最後一個：同一件可能先通知做完、又在收尾時通知失敗，收兩次會把外面那一件也收掉，
	 * 之後它做的事就會算到登入的人頭上。
	 *
	 * @param mixed $id
	 */
	public static function task_end( $id = 0 ): void {
		$at = array_keys( self::$tasks, is_numeric( $id ) ? (int) $id : 0, true );
		if ( [] !== $at ) {
			self::$tasks = array_slice( self::$tasks, 0, end( $at ) );
		}
	}

	/** 清掉這個請求的狀態（測試用）。 */
	public static function reset(): void {
		self::$tasks = [];
	}

	/** 是不是排程或背景工作在做事。 */
	public static function is_background(): bool {
		return [] !== self::$tasks || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );
	}

	/**
	 * 是誰做的。
	 *
	 * @param mixed $given null＝自動判斷；使用者編號或 WP_User＝指定那個人；'system'／'guest'；
	 *                     或已經組好的 [ type, id, label, role ]。
	 * @return null|array{type:string,id:int,label:string,role:string}
	 *         type：user／guest／system。null＝太早了還不知道（WordPress 還沒決定目前使用者），寫入前再問一次。
	 */
	public static function actor( $given = null ): ?array {
		if ( $given instanceof \WP_User ) {
			return self::person( $given );
		}
		if ( is_int( $given ) && $given > 0 ) {
			$user = get_userdata( $given );
			return $user instanceof \WP_User ? self::person( $user ) : [ 'type' => 'user', 'id' => $given, 'label' => '', 'role' => '' ];
		}
		if ( 'system' === $given || 'guest' === $given ) {
			return [ 'type' => $given, 'id' => 0, 'label' => '', 'role' => '' ];
		}
		if ( is_array( $given ) && isset( $given['type'] ) && in_array( $given['type'], [ 'user', 'guest', 'system' ], true ) ) {
			return [
				'type'  => $given['type'],
				'id'    => max( 0, (int) ( $given['id'] ?? 0 ) ),
				'label' => self::cut( (string) ( $given['label'] ?? '' ), 100 ),
				'role'  => self::cut( (string) ( $given['role'] ?? '' ), 64 ),
			];
		}
		if ( self::is_background() ) {
			return [ 'type' => 'system', 'id' => 0, 'label' => '', 'role' => '' ];
		}
		// WordPress 還沒決定目前使用者時不要去問，問了會提早觸發登入判斷，影響其他外掛。
		if ( ! function_exists( 'wp_get_current_user' ) || ! self::is_user_decided() ) {
			return null;
		}
		$user = wp_get_current_user();
		if ( $user instanceof \WP_User && $user->ID > 0 ) {
			return self::person( $user );
		}
		return [ 'type' => self::is_cli() ? 'system' : 'guest', 'id' => 0, 'label' => '', 'role' => '' ];
	}

	/**
	 * 這個人算不算後台帳號；每一個來源都問這裡。分不出來時（別的外掛出錯）記一行，這一筆照樣記得到。
	 *
	 * @param bool $by_caps 分不出來時怎麼算。false 當成會員，用在名字：只寫編號。true 看內建的權限清單，用在要不要記、
	 *                      內容是誰的：都當成會員的話，後台帳號的登入不會記，店家寫的文章會一直被當成顧客送的。
	 */
	public static function is_staff( \WP_User $user, bool $by_caps = false ): bool {
		try {
			return YSStaff::is( $user );
		} catch ( \Throwable $e ) {
			YSHistory::note_trouble( $e );
			return $by_caps && YSStaff::has_default_caps( $user );
		}
	}

	/** @return array{type:string,id:int,label:string,role:string} */
	private static function person( \WP_User $user ): array {
		$staff = self::is_staff( $user );
		$roles = array_values( array_filter( (array) $user->roles, 'is_string' ) );
		return [
			'type'  => 'user',
			'id'    => (int) $user->ID,
			'label' => $staff ? self::cut( (string) $user->user_login, 100 ) : '',
			'role'  => self::cut( $roles[0] ?? '', 64 ),
		];
	}

	/**
	 * 從哪裡做的。
	 *
	 * @return array{type:string,label:string} label：哪一頁、哪個排程、哪個指令（不含參數，參數可能有密碼）。
	 */
	public static function origin(): array {
		$origin = self::detect_origin();
		/**
		 * 這次操作從哪裡來。代替人操作的工具可以標上自己的名稱：type 是 ai、label 還是空的時候，填上是哪一個代理。
		 * 名稱用純文字，超過 64 字會截掉。
		 *
		 * @param array{type:string,label:string} $origin type：ai 或 ORIGINS 裡的代碼。
		 */
		$given = apply_filters( 'ys_admin_menu_history_origin', $origin );
		if ( is_array( $given ) && in_array( $given['type'] ?? null, array_merge( self::ORIGINS, [ 'ai' ] ), true ) ) {
			$origin = [ 'type' => $given['type'], 'label' => is_scalar( $given['label'] ?? '' ) ? (string) ( $given['label'] ?? '' ) : '' ];
		}
		return [
			'type'  => 'ai' === $origin['type'] ? 'mcp' : $origin['type'], // 存的代碼是 mcp
			'label' => self::cut( $origin['label'], 64 ),
		];
	}

	/** @return array{type:string,label:string} */
	private static function detect_origin(): array {
		if ( [] !== self::$tasks ) {
			return [ 'type' => 'cron', 'label' => self::task_hook( (int) end( self::$tasks ) ) ];
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			$running = $GLOBALS['wp_current_filter'] ?? [];
			return [ 'type' => 'cron', 'label' => is_array( $running ) && isset( $running[0] ) ? (string) $running[0] : '' ];
		}
		if ( self::is_cli() ) {
			return [ 'type' => 'cli', 'label' => self::cli_command() ];
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return [ 'type' => 'xmlrpc', 'label' => '' ];
		}
		$rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$path = $rest ? self::rest_route() : '';
		if ( self::is_mcp_session() ) {
			return [ 'type' => 'ai', 'label' => self::mcp_agent() ];
		}
		// 同一個命名空間底下還有連線授權用的路由（註冊、換權杖），那些照一般 REST 記。
		if ( 0 === strcasecmp( '/ys-mcp/v1/mcp', rtrim( $path, '/' ) ) ) {
			return [ 'type' => 'ai', 'label' => '' ];
		}
		if ( $rest ) {
			// 區塊編輯器、WooCommerce 的新版後台都是用 REST 存檔：從後台頁面送出來的算後台。
			return [ 'type' => self::sent_from_admin() ? 'admin' : 'rest', 'label' => $path ];
		}
		if ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			return [ 'type' => 'login', 'label' => '' ];
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return [ 'type' => self::sent_from_admin() ? 'admin' : 'front', 'label' => self::request_key( 'action' ) ];
		}
		if ( is_admin() ) {
			$page = self::request_key( 'page' );
			return [ 'type' => 'admin', 'label' => '' !== $page ? $page : (string) ( $GLOBALS['pagenow'] ?? '' ) ];
		}
		return [ 'type' => 'front', 'label' => '' ];
	}

	/** 目前請求的 IP（跟登入次數限制用同一套判斷）。排程與命令列沒有訪客，不記。 */
	public static function ip(): string {
		if ( self::is_background() || self::is_cli() ) {
			return '';
		}
		$found = YSClientIp::resolve();
		return self::cut( (string) ( $found['ip'] ?? '' ), 45 );
	}

	/** 瀏覽器字串。 */
	public static function user_agent(): string {
		if ( self::is_background() || self::is_cli() || ! isset( $_SERVER['HTTP_USER_AGENT'] ) || ! is_string( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return '';
		}
		return self::cut( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 191 );
	}

	/**
	 * 是哪個外掛造成的：往回找第一個不是本外掛的外掛資料夾名稱。找不到（WordPress 自己、佈景）回空字串。
	 * 只在真的要記一筆時才呼叫，沒有事件時不花這個時間。
	 *
	 * @param string $host 這個外掛排在最後：付款外掛存設定是透過 WooCommerce 存的，要寫的是那個付款外掛。
	 */
	public static function via_plugin( string $host = '' ): string {
		$bases = [];
		$last  = '';
		foreach ( [ 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ] as $name ) { // 必用外掛也算：偷偷加管理員的程式常放在那裡
			if ( defined( $name ) ) {
				$bases[] = rtrim( wp_normalize_path( (string) constant( $name ) ), '/' ) . '/';
			}
		}
		$own = dirname( YS_ADMIN_MENU_BASENAME );
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- 要知道是哪個外掛改的，不是除錯
			$file = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			foreach ( $bases as $base ) {
				if ( ! str_starts_with( $file, $base ) ) {
					continue;
				}
				$folder = strtok( substr( $file, strlen( $base ) ), '/' );
				if ( ! is_string( $folder ) || '' === $folder || $folder === $own ) {
					continue;
				}
				if ( $folder !== $host ) {
					return self::cut( preg_replace( '/\.php$/', '', $folder ) ?? '', 64 );
				}
				$last = $host;
			}
		}
		return $last;
	}

	public static function is_cli(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/** 截到指定的字數（不會把中文字切成一半）。 */
	public static function cut( string $text, int $max ): string {
		$text = self::utf8( $text );
		return strlen( $text ) <= $max ? $text : mb_substr( $text, 0, $max, 'UTF-8' ); // WordPress 自己補了 mb_substr()
	}

	/** 壞掉的字元換成 ?。不用 wp_check_invalid_utf8()：較舊的 WordPress 遇到壞字元會丟 PHP 警告，而且整段變成空的。 */
	public static function utf8( string $text ): string {
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		return function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', '?', $text );
	}

	/**
	 * 現在可不可以問「目前是誰」。應用程式密碼打錯時，WordPress 正在判斷是誰；這時候再問，會再驗證一次密碼、再失敗一次，沒完沒了。
	 */
	private static function is_user_decided(): bool {
		return ! ( function_exists( 'doing_filter' ) && doing_filter( 'determine_current_user' ) ) && ( did_action( 'set_current_user' ) || did_action( 'init' ) );
	}

	/** 這次請求是不是 YS MCP 代替人操作後台時建的登入狀態（標記只有伺服器端加得上去）。 */
	private static function is_mcp_session(): bool {
		if ( ! function_exists( 'wp_get_session_token' ) || ! self::is_user_decided() ) {
			return false;
		}
		$user_id = get_current_user_id();
		$token   = $user_id > 0 ? wp_get_session_token() : '';
		if ( '' === $token ) {
			return false;
		}
		$session = \WP_Session_Tokens::get_instance( $user_id )->get( $token );
		return is_array( $session ) && ! empty( $session['ys_mcp_loopback'] );
	}

	/** 上面那種登入狀態寫的代理名稱；較舊的 YS MCP 沒有寫，回空字串。 */
	private static function mcp_agent(): string {
		$name = \WP_Session_Tokens::get_instance( get_current_user_id() )->get( wp_get_session_token() )['ys_mcp_agent_name'] ?? '';
		return is_string( $name ) ? $name : '';
	}

	/** 送出這個請求的頁面是不是後台。只用來顯示「從哪裡操作」，不當成權限判斷。 */
	private static function sent_from_admin(): bool {
		$referer = function_exists( 'wp_get_raw_referer' ) ? wp_get_raw_referer() : false;
		if ( ! is_string( $referer ) || '' === $referer ) {
			return false;
		}
		$from  = wp_parse_url( $referer );
		$admin = wp_parse_url( admin_url() );
		if ( ! is_array( $from ) || ! is_array( $admin ) ) {
			return false;
		}
		// WordPress 的表單自己帶的來源頁只有路徑，沒有網站名稱：那就是同一個網站。
		$host = (string) ( $from['host'] ?? '' );
		return ( '' === $host || 0 === strcasecmp( $host, (string) ( $admin['host'] ?? '' ) ) )
			&& str_starts_with( (string) ( $from['path'] ?? '' ), (string) ( $admin['path'] ?? '/wp-admin/' ) );
	}

	/** REST 的路徑。有些端點把權杖或 Email 放在路徑裡，那一段不留。 */
	private static function rest_route(): string {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( ! is_string( $route ) ) {
			return '';
		}
		$parts = explode( '/', $route );
		foreach ( $parts as $i => $part ) {
			if ( str_contains( $part, '@' ) || str_contains( $part, '%' ) || YSHistoryMask::looks_secret( $part ) || 1 === preg_match( '/^(?=.*\d)(?=.*[a-z])[a-z0-9_-]{16,}$/iD', $part ) ) {
				$parts[ $i ] = '***';
			}
		}
		return implode( '/', $parts );
	}

	/** 網址或表單上的代號（只留英數、底線、連字號）。 */
	private static function request_key( string $name ): string {
		$value = $_REQUEST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只拿來顯示是哪一頁
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	/** 背景工作的名稱。只在要記一筆時才查。 */
	private static function task_hook( int $id ): string {
		if ( $id < 1 || ! class_exists( '\ActionScheduler' ) ) {
			return '';
		}
		try {
			$action = \ActionScheduler::store()->fetch_action( (string) $id );
			return is_object( $action ) && method_exists( $action, 'get_hook' ) ? (string) $action->get_hook() : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** 命令列的指令名稱（只取前兩段：第三段開始就可能是參數，參數可能有密碼）。 */
	private static function cli_command(): string {
		if ( ! class_exists( '\WP_CLI' ) || ! method_exists( '\WP_CLI', 'get_runner' ) ) {
			return '';
		}
		try {
			$words = \WP_CLI::get_runner()->arguments; // 不能先用 isset() 問：WP-CLI 是用 __get() 給的，isset() 一律說沒有
		} catch ( \Throwable $e ) {
			$words = [];
		}
		$out = [];
		foreach ( array_slice( is_array( $words ) ? $words : [], 0, 2 ) as $word ) {
			if ( ! is_string( $word ) || 1 !== preg_match( '/^[a-z][a-z-]{1,30}$/D', $word ) ) {
				break;
			}
			$out[] = $word;
		}
		return implode( ' ', $out );
	}
}
