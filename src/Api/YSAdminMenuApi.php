<?php
/**
 * v1.11.0：給其他外掛用的對外介面（例如 YS CART）。
 *
 * 其他外掛要問本外掛「這個帳號直接開網址進不進得去、側欄看不看得到、能不能使用 YS 選單管理、自訂登入頁有沒有開」，
 * 請用這裡的方法，不要直接叫內部類別，也不要讀寫本外掛的 option。使用前先確認：
 *   class_exists( '\YangSheep\AdminMenu\Api\YSAdminMenuApi' )，再看 API_VERSION。
 *
 * 承諾（API_VERSION 1 起；2 是 v1.12.0，加了 activation_log()、config_sha256()、merge_import()；3 是 v1.13.0，加了 top_order_saved()；
 * 4 是 v1.14.0，加了 top_order_applied()）：
 *   - 方法名稱、參數、回傳型別與意思不改；要改就加新方法、升 API_VERSION，舊方法留著。
 *   - 每個方法自己接住例外，出錯時回比較嚴的答案（false：進不去、看不到、不能管、沒開），不讓呼叫端 fatal。
 *     參數型別不對（例如傳 null 給 string）時 PHP 在進方法之前就拋 TypeError，方法接不到。
 *   - url_allows()、sidebar_allows()：空字串、帳號 0 或認不得的寫法一律回 false（fail closed，比舊方法嚴）。
 *   - 授權「目前這個請求」請用 can_manage()（不帶參數）；帶帳號 ID 的問法只用來顯示或試算，不要拿請求裡的 ID 來授權。
 *   - 除了 merge_import() 之外只讀：不寫設定、不掛 hook。merge_import() 會寫設定、寫入前的備份與遷移紀錄的事件（見它的說明）。
 *   - 列上「誰看得到」（access）的格式版本是 ACCESS_FORMAT_VERSION，認得的規則是 ACCESS_FEATURES；格式改版時升版本，
 *     舊格式照樣讀得懂。
 *   - 停用本外掛時，選單設定原樣鏡像到 ys_ec_menu_config（YS CART 在沒有本外掛時讀那一份）；每次存檔也同步一份。
 *
 * 供 YS CART 直接呼叫的五個方法與一個常數照舊可用、簽章不改：YSMenuRouter::url_allows()、YSMenuRouter::get_config()、
 * YSMenuRouter::current_user_can_access_admin_slug()、YSAccess::can_manage()、YSLoginPage::is_enabled()（YS CART 3.0.1 起就在呼叫）、
 * YS_ADMIN_MENU_OWNS_MENU_ROUTING。
 *
 * @package YangSheep\AdminMenu\Api
 * @since   1.11.0
 */

namespace YangSheep\AdminMenu\Api;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Login\YSLoginPage;
use YangSheep\AdminMenu\Menu\YSMenuConfigMerger;
use YangSheep\AdminMenu\Menu\YSMenuMovesMigrator;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;

defined( 'ABSPATH' ) || exit;

final class YSAdminMenuApi {

	/** 介面版本：1（1.11.0）；2（1.12.0，加 activation_log()、config_sha256()、merge_import()）；3（1.13.0，加 top_order_saved()）；
	 *  4（1.14.0，加 top_order_applied()）。 */
	public const API_VERSION = 4;

	/** 列上 access 欄位的格式版本（＝YSMenuRouter::ACCESS_FORMAT_VERSION，YSMenuRouter::sanitize_access() 寫的 v）。 */
	public const ACCESS_FORMAT_VERSION = YSMenuRouter::ACCESS_FORMAT_VERSION;

	/**
	 * 這個版本認得的規則。前 10 個是 access 裡的規則（YSMenuRouter::sanitize_access() 會保留，判斷時都會用到）；
	 * 之後加的是列上的欄位（不在 access 裡）：
	 *   - allow.roles、allow.users：「只有」這些角色、帳號（others 是 deny）。
	 *   - deny.roles、deny.users：「除了」這些角色、帳號。
	 *   - others:inherit｜others:deny：名單以外的人照一般規則，或一律擋。
	 *   - super_admin:exempt｜super_admin:apply：管理員不受這一列限制，或也套用（帳號被指定時一律照指定的）。
	 *   - scope:block｜scope:menu_only：側欄、工具列與直接網址都擋，或只藏選單（網址照樣進得去）。
	 *   - cascade（v1.12.0）：頂層列的 access_cascade＝true（列上的欄位，不在 access 裡）：沒有自己規則（access，或「只有這些角色」
	 *     存成的 roles；移轉來的限制 access_also 不算）的子選單跟著這一列判斷。子選單是「某一頁＋參數」的連結時，直接開那一頁、而且
	 *     帶著連結上全部的參數也算（v1.14.0）；連結自己有規則、但也擋這個帳號時一樣照這一列擋。
	 *   - url_match:subset（v1.12.0）：<檔名>.php?page=X&k=v… 的列上 url_match＝'subset'（列上的欄位，不在 access 裡）：直接開 X 那一頁、
	 *     而且帶著這一列全部的參數時，也照這一列的 access（block）擋。
	 * 之後的版本加新的規則時，往後加，不改既有的字。
	 */
	public const ACCESS_FEATURES = [
		'allow.roles',
		'allow.users',
		'deny.roles',
		'deny.users',
		'others:inherit',
		'others:deny',
		'super_admin:exempt',
		'super_admin:apply',
		'scope:block',
		'scope:menu_only',
		'cascade',
		'url_match:subset',
	];

	private function __construct() {}

	/** 本外掛的版本（YS_ADMIN_MENU_VERSION）。 */
	public static function version(): string {
		return defined( 'YS_ADMIN_MENU_VERSION' ) ? (string) YS_ADMIN_MENU_VERSION : '';
	}

	/**
	 * 本外掛是不是負責後台選單的路由（側欄與直接網址的規則）。外掛主檔載入時就宣告 YS_ADMIN_MENU_OWNS_MENU_ROUTING；
	 * 這個方法讀它，結果跟直接看常數一樣。
	 */
	public static function owns_menu_routing(): bool {
		try {
			return defined( 'YS_ADMIN_MENU_OWNS_MENU_ROUTING' ) && true === constant( 'YS_ADMIN_MENU_OWNS_MENU_ROUTING' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 某個帳號直接開這一頁的網址，本外掛會不會放行（跟本外掛擋網址用同一個判斷，照目前已存的設定）。
	 *
	 * v1.11.0：先換成擋網址用的頁面寫法（guard_pages_of()），所以這些寫法都可以：外掛頁的代稱 X、admin.php?page=X、
	 * wp-admin 底下的檔名（可帶參數，例如 edit.php?post_type=X）、edit-tags.php?…（參數順序不拘；不帶 taxonomy 是標籤），前面帶網站網址、
	 * /wp-admin/ 或 ./ 也可以，&amp; 先還原。空字串、帳號 0 或認不得的寫法一律回 false。
	 * v1.12.0：admin.php?page=X&k=v… 這種帶參數的寫法，參數一起帶進判斷（帶參數網址的子集規則），跟本外掛擋網址一樣；
	 * 1.11.0 只判斷 X。不帶參數的寫法結果不變。
	 * v1.14.0：設定裡有勾「底下的子選單也照這個設定」的列時，其他帶參數的寫法（X&k=v、<檔名>.php?k=v）的參數也帶進判斷。
	 * v1.14.0：名稱相同的外掛頁不只一頁時（guard_pages_of()）：網址帶檔名的看從那裡開會載入的那一頁；只給代稱的，每一頁都進得去才回 true。
	 *
	 * @param string $page    頁面的寫法（見上）。
	 * @param int    $user_id 帳號 ID；0 或負數回 false。
	 * @return bool true＝進得去；出錯時回 false。
	 */
	public static function url_allows( string $page, int $user_id ): bool {
		try {
			$params = self::request_params_of( $page );
			$config = YSMenuRouter::get_config();
			// 更新外掛後的一兩秒，YSMenuRouter 可能還是舊的，沒有 link_request()：照以前不帶參數判斷。
			if ( [] === $params && method_exists( YSMenuRouter::class, 'link_request' ) && YSMenuRouter::has_cascade_rows( $config ) ) {
				$params = YSMenuRouter::link_request( $page )['params'] ?? [];
			}
			$pages = self::guard_pages_of( $page, $config );
			if ( [] === $pages || in_array( '', $pages, true ) || $user_id <= 0 ) {
				return false;
			}
			foreach ( $pages as $one ) {
				if ( ! ( [] === $params ? YSMenuRouter::url_allows( $one, $config, $user_id ) : YSMenuRouter::url_allows_with_params( $one, $params, $config, $user_id ) ) ) {
					return false;
				}
			}
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * v1.12.0：url_allows() 收到 <檔名>.php?page=X&k=v… 時，page 以外的參數（跟 guard_pages_of() 同一套前處理）；不是這種寫法回 []。
	 *
	 * @internal v1.15.0 起本外掛的搬家試算也用，不是給其他外掛的介面。
	 * @return array<string,mixed>
	 */
	public static function request_params_of( string $page ): array {
		$page = trim( function_exists( 'wp_specialchars_decode' ) ? (string) wp_specialchars_decode( $page ) : str_replace( '&amp;', '&', $page ) );
		$page = (string) preg_replace( '#^https?://[^/?\#]*#i', '', $page );
		$page = (string) preg_replace( '/#.*$/s', '', $page );
		if ( 1 === preg_match( '#^(?:[^?]*/)?wp-admin/+(.*)$#is', $page, $m ) ) {
			$page = $m[1];
		}
		$page  = (string) preg_replace( '#^/*(?:\./)?#', '', $page );
		$parts = explode( '?', $page, 2 );
		if ( 1 !== preg_match( '/^[a-z0-9_\-]+\.php$/i', $parts[0] ) || '' === ( $parts[1] ?? '' ) ) {
			return [];
		}
		$args = [];
		wp_parse_str( $parts[1], $args );
		if ( ! array_key_exists( 'page', $args ) ) {
			return [];
		}
		unset( $args['page'] );
		return $args;
	}

	/**
	 * 某個帳號在側欄看不看得到這個選單（本外掛的規則：隱藏、角色、僅限本人、使用者覆寫、誰看得到；只藏選單也算看不到）。
	 *
	 * @param string      $slug    選單的 slug（$menu[2]／$submenu[…][2] 的寫法）；空字串回 false。
	 * @param int         $user_id 帳號 ID；0 或負數回 false。
	 * @param string|null $parent  子選單在側欄上的上層；頂層給 null。
	 * @return bool true＝看得到；出錯時回 false。
	 */
	public static function sidebar_allows( string $slug, int $user_id, ?string $parent = null ): bool {
		try {
			if ( '' === trim( $slug ) || $user_id <= 0 ) {
				return false;
			}
			return YSMenuRouter::current_user_can_access_admin_slug( $slug, $user_id, $parent );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * v1.11.0：url_allows() 收到的頁面寫法 → 擋網址用的寫法（YSMenuRouter::url_allows() 認的那一種，跟真的請求算出來的一樣）。
	 *
	 *   - 前面的網站網址、/wp-admin/、./ 拿掉，&amp; 先還原，# 後面不看。
	 *   - wp-admin 底下的檔名（tools.php、ADMIN.PHP 這種大寫也算）：帶 page= 的是外掛頁 X（照 WordPress 找頁面的方式
	 *     換回登記的代稱）；edit-tags.php 照 taxonomy（不帶是標籤）與 post_type 換成 YSMenuRouter::taxonomy_page_key()；
	 *     edit.php、post-new.php 帶 post_type（post 以外）時加上 ?post_type=；其他參數不看，跟擋網址時一樣。
	 *   - 沒有 .php 檔名的是外掛頁的代稱 X（選單的 slug；帶 & 的照 WordPress 組網址的方式取 page 的值）。
	 *   - 認不得（空字串、只有參數、wp-admin 以外的路徑帶參數、javascript: 這種其他通訊協定）回 []；page 是空的回 [ '' ]，也是進不去。
	 *   - v1.14.0：外掛頁可能不只一個（登記了名稱相同的兩頁）：網址帶檔名時只給從那裡開會載入的，只有代稱時不知道從哪裡開，全部都給。
	 *
	 * @param array<string,mixed>|null $config null＝照網址上寫的那一個代稱，不找名稱相同的頁（見 guard_page_of()）。
	 * @return array<int,string>
	 */
	private static function guard_pages_of( string $page, ?array $config ): array {
		$page = trim( function_exists( 'wp_specialchars_decode' ) ? (string) wp_specialchars_decode( $page ) : str_replace( '&amp;', '&', $page ) );
		$page = (string) preg_replace( '#^https?://[^/?\#]*#i', '', $page );
		if ( '' === $page || 1 === preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $page ) ) {
			return [];
		}
		$page = (string) preg_replace( '/#.*$/s', '', $page );
		// 網站裝在子目錄（/blog/wp-admin/…）也一樣：取 wp-admin/ 後面的部分（只看 ? 之前的路徑）。
		if ( 1 === preg_match( '#^(?:[^?]*/)?wp-admin/+(.*)$#is', $page, $m ) ) {
			$page = $m[1];
		}
		$page = (string) preg_replace( '#^/*(?:\./)?#', '', $page );
		if ( '' === $page ) {
			return [];
		}
		$parts = explode( '?', $page, 2 );
		$file  = $parts[0];
		$query = $parts[1] ?? '';

		$plugin = static function ( $name, string $from = '', $type = '' ) use ( $config ): array {
			if ( ! is_string( $name ) ) {
				return [];
			}
			$name = trim( str_replace( '\\', '/', $name ), '/' );
			if ( null === $config || ! method_exists( YSMenuRouter::class, 'loaded_pages_at' ) ) {
				return [ $name ]; // 見 url_allows()；舊的照名稱本身判斷。
			}
			return '' === $from ? YSMenuRouter::loaded_pages( $name, $config ) : YSMenuRouter::loaded_pages_at( $name, $config, $from, is_string( $type ) && '' !== $type && post_type_exists( $type ) ? $type : '' );
		};
		if ( 1 === preg_match( '/^[a-z0-9_\-]+\.php$/i', $file ) ) {
			$file = strtolower( $file );
			$args = [];
			if ( '' !== $query ) {
				wp_parse_str( $query, $args );
			}
			if ( array_key_exists( 'page', $args ) ) {
				return $plugin( $args['page'], $file, $args['post_type'] ?? '' );
			}
			$post_type = is_string( $args['post_type'] ?? null ) ? sanitize_key( $args['post_type'] ) : '';
			if ( 'edit-tags.php' === $file ) {
				return [ YSMenuRouter::taxonomy_page_key( ( is_string( $args['taxonomy'] ?? null ) ? $args['taxonomy'] : '' ) ?: 'post_tag', $post_type ) ];
			}
			if ( '' !== $post_type && 'post' !== $post_type && in_array( $file, [ 'edit.php', 'post-new.php' ], true ) ) {
				return [ $file . '?post_type=' . $post_type ];
			}
			return [ $file ];
		}
		if ( '' !== $query ) {
			return [];
		}
		if ( 1 === preg_match( '#^[A-Za-z0-9_\-./]+$#', $file ) ) {
			return $plugin( $file );
		}
		$args = [];
		wp_parse_str( 'page=' . $file, $args );
		return $plugin( $args['page'] ?? null );
	}

	/**
	 * v1.15.0：這個網址寫的是哪一頁（跟 guard_pages_of() 同一套寫法，不找名稱相同的頁）；認不得回空字串。
	 *
	 * @internal 本外掛的搬家試算用，不是給其他外掛的介面。
	 */
	public static function guard_page_of( string $page ): string {
		return self::guard_pages_of( $page, null )[0] ?? '';
	}

	/**
	 * 能不能使用 YS 選單管理（設定頁、設定 API；照「外掛使用權限」）。
	 *
	 * @param int|null $user_id null＝目前登入的人。
	 * @return bool 出錯時回 false。
	 */
	public static function can_manage( ?int $user_id = null ): bool {
		try {
			return null === $user_id ? YSAccess::can_manage() : YSAccess::user_can_manage( $user_id );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 本外掛的自訂登入頁有沒有開（開著時 wp-login.php 的外觀由本外掛負責）。
	 *
	 * @return bool 出錯時回 false。
	 */
	public static function login_page_enabled(): bool {
		try {
			return YSLoginPage::is_enabled();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * v1.13.0：店家有沒有存過頂層選單的先後。給會用 menu_order 自己排一組選單的外掛（例如 YS CART）決定要不要排：
	 *   - true：側欄照存下的先後，不要再排。沒存過位置的選單（例如存過順序之後才裝的外掛）照 WordPress 原本的相對位置插進去。
	 *   - false：店家沒有存過，照自己的預設排就好；店家指定接在某個選單後面的項目（複製、移到主選單的）會跟著那個選單走。
	 *     只有分組標籤、只有這種項目的也是 false。
	 * 照目前已存的設定，每個帳號的答案一樣。
	 * v1.14.0：意思不變，沒存過、用內建建議排序的站仍然是 false。這時自己先排也沒關係，本外掛在最後（menu_order 最後一個）會把建議的先後
	 * 放回去。要知道「這次會不會由本外掛排」請問 top_order_applied()。
	 *
	 * @return bool 出錯時回 false（側欄在讀不到設定時也不重排）。
	 */
	public static function top_order_saved(): bool {
		try {
			return YSMenuRouter::has_saved_top_order( YSMenuRouter::get_config() );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * v1.14.0：頂層選單的先後這次是不是由本外掛決定：店家存過順序，或正在用內建的建議排序。
	 * true 時其他外掛排的頂層先後最後會被放回去，自己排的那一段可以不用跑。
	 *
	 * @return bool 出錯時回 false。
	 */
	public static function top_order_applied(): bool {
		try {
			$config = YSMenuRouter::get_config();
			return YSMenuRouter::has_saved_top_order( $config ) || YSSuggestedOrder::applies( $config );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * v1.12.0：啟用本外掛時記的事件（最多 10 筆，舊的在前），例如在背景替店家啟用之後，確認那次啟用沒有出提醒。
	 *
	 * 每筆都有 at（UNIX 秒）、type、silent（bool）：
	 *   - type：activated（filter ys_admin_menu_activation_notices 回 false 的那次啟用）、core_backup、core_copy_v2（啟用時沿用
	 *     YS CART 那份設定的方式）。
	 *   - silent：那次啟用 filter 回 false 為 true。靜默的另有 source（啟用時的請求種類：wp-cli、cron、ajax、rest、admin、other）；
	 *     activated 在有 YS CART 搬家對照時另有 moves（version、sha256）。其他欄位照事件。
	 * 只讀。
	 *
	 * @return array<int,array<string,mixed>> 讀不懂或出錯時回 []。
	 */
	public static function activation_log(): array {
		try {
			return YSMenuMovesMigrator::activation_events();
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * v1.12.0：資料庫裡本外掛設定原值的 sha256（沒有設定或出錯時回空字串）。先讀它，再當 merge_import() 的 expect_sha256 帶進去：
	 * 中間有人存過設定，就不會蓋掉。
	 */
	public static function config_sha256(): string {
		try {
			return YSMenuConfigMerger::sha256();
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * v1.12.0：把其他外掛翻好的權限規則併進本外掛的設定（只會變嚴；只作用在目前這個站）。會寫設定（這個類別唯一會寫的方法）。
	 *
	 * - $incoming：[ 'wp_native' => [ 'items' => [ … ] ], 'ys_cart' => [ 'items' => [ … ] ] ]。每列 slug、access 必填（access 是
	 *   ACCESS_FORMAT_VERSION 的格式）；全部選單分頁另看 level（top／sub）與 parent_slug；可以帶 access_cascade（true）與
	 *   url_match（'subset'），送之前先確認 ACCESS_FEATURES 有 cascade、url_match:subset。其他欄位不收。兩個清單合起來最多
	 *   YSPermissionController::MAX_ROWS 的兩倍列，超過回 invalid。
	 * - 每列：送來的規則一律放進本外掛那一列的 access_also（移轉來的限制，也要過；結果的 stored_in 是 'access_also'）。那一列
	 *   自己的「誰看得到」（access）照留；kept_existing＝那一列原本有自己的 access。access_also 不算那一頁自己的規則：上層勾了
	 *   「底下的子選單也照這個設定」的子頁照樣跟著上層擋，兩邊都要過。同一條規則（名單不看順序、旗標一樣）已經在了（access 或
	 *   access_also）是 unchanged，同一份再送一次不會重複堆。對不到的在「全部選單」分頁新增只帶 access_also 的列（同一頁在那個分頁
	 *   已經有別的層級的列時併進那一列，不另外加）。跳過的原因：no_access、own_page、link_only（./ 開頭的複製項、外部網址、主選單
	 *   分頁的複製項／已移到主選單的連結／自訂連結）、bad_slug、too_many（一列已有 YSMenuRouter::ACCESS_ALSO_MAX 條 access_also，
	 *   既有的一條都不拿掉）、limit（分頁會超過 YSPermissionController::MAX_ROWS 列）。旗標不符串聯、子集規則的條件時拿掉，逐列結果的
	 *   dropped 註明。
	 * - $opts：dry_run（只算不寫）、source（記在 access_also 與事件裡，只收 key 字元、最長 40 字）、expect_sha256（config_sha256()
	 *   讀到的值；不符回 conflict；有帶但不是 64 位十六進位回 invalid）、remove_fields（只收 [ 'visibility' ]，只從有對到、沒跳過、
	 *   而且 dropped 是空的列拿掉；旗標被拿掉的列照留，結果標 kept_core_rule）。
	 * - 回傳：result（dry_run、saved、unchanged、conflict、failed、invalid）、sha256_before、sha256_after、backup（寫入前備份的序號，
	 *   沒寫時是 null）、counts（added、merged、unchanged、skipped）、rows（逐列：tab、slug、level、parent_slug、result、reason、
	 *   kept_existing、dropped、stored_in、kept_core_rule，帳號不在站上時另有 unknown_users）；conflict、failed、invalid 另有 error。
	 * - 寫入前備份一份（最近 3 份；最新一份跟現在的設定一樣時不再存；寫入沒成功時撤回；備份存不進去回 failed、不寫設定），比對原值
	 *   再寫、讀回確認；遷移紀錄記一筆 import_merge；不出後台提醒。設定的原值讀不出來（不是陣列也不是 JSON）時回 failed、不寫。
	 *   出錯時回 failed，不丟例外。
	 *
	 * @param array<string,mixed> $incoming
	 * @param array<string,mixed> $opts
	 * @return array<string,mixed>
	 */
	public static function merge_import( array $incoming, array $opts = [] ): array {
		try {
			return YSMenuConfigMerger::merge( $incoming, $opts );
		} catch ( \Throwable $e ) {
			return [
				'result'        => 'failed',
				'sha256_before' => '',
				'sha256_after'  => '',
				'backup'        => null,
				'counts'        => [ 'added' => 0, 'merged' => 0, 'unchanged' => 0, 'skipped' => 0 ],
				'rows'          => [],
				'error'         => '合併時出錯',
			];
		}
	}
}
