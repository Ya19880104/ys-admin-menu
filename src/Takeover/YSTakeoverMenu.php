<?php
/**
 * v1.15.0：原始的後台選單，以及「套用某一份設定之後，某個人看得到什麼」。
 *
 * raw（一個請求只擷取一次）：
 *   v:1、core／early／late：{ menu、submenu }（WordPress 的 $menu、$submenu）、real_parent:array<string,string>、hooks:string[]、late_only:string[]。
 *   core：只有 WordPress 自己的。early：外掛加完、本外掛套用之前。late：晚加的也在。late_only：只有 late 才有的頁，側欄規則管不到。
 *   swaps：WordPress 替擷取的人換過代稱的上層（舊 => 新）；dropped：他沒有權限、WordPress 先拿掉的核心子選單（上層 => 代稱）；
 *   page_hooks：WordPress 的 $admin_page_hooks；hooked：hooks 裡真的有掛上內容的。
 *   parents：用 add_menu_page()、add_submenu_page() 登記過的頁（代稱 => 上層）；crowded：代稱只差 .php 的幾頁裡，掛上的內容跟頁數對不起來的（去掉 .php 的名稱）。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Api\YSAdminMenuApi;
use YangSheep\AdminMenu\Menu\YSMenuRouter;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverMenu {

	/** 內附的工具箱程式在 admin_menu 最後整理選單的類別（本外掛有設定時由 YSMenuRouter 先接手）。 */
	private const TOOLBOX_STEPS = 'YangSheep\\PluginHubClient\\Admin\\';

	private const TOOLBOX = 'ys-toolbox';

	/** WooCommerce 的「首頁」：選單上寫的能力是 read，實際只給管商店的人看。 */
	private const SHOP_HOME = 'woocommerce>wc-admin';

	/** WooCommerce 的訂單頁（一種訂單一頁）。 */
	private const SHOP_ORDERS = '/^wc-orders(?:--(.+))?$/';

	/** YS CART 在輸出側欄之前，把「商店設定」底下的這幾項收進設定頁裡（掛在 admin_head）。 */
	private const SHOP_FOLDS = [ 'YangSheep\\Ecommerce\\Admin\\YSAdminMenu', 'remove_collected_settings_rows' ];

	/** WordPress 自己準備後台選單的檔案。 */
	private const MENU_FILES = [ 'wp-admin/includes/admin.php', 'wp-admin/menu.php' ];

	/** @var array<string,mixed> */
	private static array $raw = [];

	/** 整理過的原始選單。替很多人重建時同一份只整理一次。 @var array{0:array,1:array}|null */
	private static ?array $sorted = null;

	/** @var array<string,array<string,array<string,mixed>>> target() 的結果：上層 => 代稱 => 結果。 */
	private static array $targets = [];

	/** @var array<string,callable> 每一頁自己的內容（什麼都不做）：YSMenuRouter 會數一個名稱上掛了幾份。 */
	private static array $bodies = [];

	/** @var array<string,array<int,mixed>> visit() 要擺的值：網址 => [ GET、REQUEST_URI、PHP_SELF、檔案、page、post_type ]。 */
	private static array $visits = [];

	/**
	 * 掛上擷取。要在 admin_menu 之前叫，而且這個請求之後不可以再輸出一般的後台頁面：
	 * Admin Menu Editor 與本外掛自己的 admin_menu 步驟都會拿掉。
	 *
	 * @param bool $keep_moves true＝留著選單搬家那一步（會寫入，只在真的要搬時）。
	 */
	public static function arm( bool $keep_moves = false ): void {
		self::$raw = [];
		$quiet     = static function () use ( $keep_moves ): void {
			$away = self::editor_dirs();
			$own  = [ dirname( __DIR__ ) . '/Menu' ];
			YSTakeoverPeople::drop(
				'admin_menu',
				static fn( string $file ): bool => YSTakeoverPeople::is_in( $file, $away )
					|| ( YSTakeoverPeople::is_in( $file, $own ) && ! ( $keep_moves && 'YSMenuMovesMigrator.php' === basename( $file ) ) )
			);
		};
		$quiet();
		add_action(
			'_admin_menu',
			static function () use ( $quiet ): void {
				$quiet(); // 這中間才掛上來的也拿掉。
				self::shoot( 'core' );
			},
			PHP_INT_MAX
		);
		add_action( 'admin_menu', static fn() => self::shoot( 'early' ), 9998 );
		add_action( 'admin_menu', static fn() => self::shoot( 'late' ), PHP_INT_MAX - 12 );
	}

	/**
	 * WP-CLI 用：載入 WordPress 的後台選單。同一個行程只能叫一次。
	 *
	 * @throws \RuntimeException 已經載入過，而且沒有擷取到。
	 */
	public static function load_admin_menu(): void {
		// 這兩個檔案平常在最外層載入，裡面直接用全域變數（最後兩個是排序那一段用的）。
		global $menu, $submenu, $_wp_last_object_menu, $_wp_last_utility_menu, $_registered_pages, $_parent_pages, $_wp_menu_nopriv, $_wp_submenu_nopriv,
			$_wp_real_parent_file, $admin_page_hooks, $compat, $wp_filter, $pagenow, $typenow, $plugin_page, $parent_file, $submenu_file, $self, $wpdb, $wp_version,
			$menu_order, $default_menu_order;
		if ( function_exists( 'add_menu_classes' ) ) {
			self::raw();
			return;
		}
		foreach ( self::MENU_FILES as $file ) {
			require_once ABSPATH . $file;
		}
	}

	/**
	 * 擷取到的原始選單。
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException 還沒擷取到（訊息是 no_menu）。
	 */
	public static function raw(): array {
		if ( ! isset( self::$raw['core'], self::$raw['early'], self::$raw['late'] ) ) {
			throw new \RuntimeException( 'no_menu' );
		}
		return self::$raw;
	}

	/** Admin Menu Editor 載入的是哪個資料夾；沒有載入是空的。 @return string[] */
	public static function editor_dirs(): array {
		return class_exists( 'WPMenuEditor', false ) ? [ dirname( (string) ( new \ReflectionClass( 'WPMenuEditor' ) )->getFileName(), 2 ) ] : [];
	}

	/**
	 * 套用這份設定之後，這個人看得到什麼、開得了什麼。用 YSMenuRouter 本身算；全域變數做完還原。
	 *
	 * @param array<string,mixed>                    $raw
	 * @param array{config:array,access:array}       $ours
	 * @param array<int,array<string,mixed>>         $targets target() 的結果。
	 * @param bool                                   $asked   要不要算 at_editor 的 asked（只有要接著算 Admin Menu Editor 的規則時才用得到）。
	 * @return array{
	 *     at_editor:array<string,mixed>,
	 *     rows:array<int,array{id:string,title:string,parent:string,kind:string}>,
	 *     opens:array<string,bool>,
	 *     unsure:array<string,string[]>,
	 *     folded:array<string,string>,
	 *     manage:bool
	 * }
	 *   at_editor：Admin Menu Editor 讀選單那一刻的內容（鍵見 YSMenuEditorRules 的檔頭）。rows：側欄，由上到下，子選單緊跟上層，沒能力的子選單不列；
	 *   kind：item、heading、line；parent：上層的 id，主選單是空字串。opens：target.id => 開不開得了。manage：能不能用本外掛的設定頁。
	 *   unsure：代稱只差 .php、規則不一樣、又分不出 WordPress 會載入哪一頁的：去掉 .php 的名稱 => 那幾頁的代稱。這幾頁的 opens 不準。
	 *   folded：別的外掛在輸出側欄之前自己收起來的子選單：target.id => 主選單的名稱。
	 */
	public static function view( array $raw, \WP_User $user, array $ours, array $targets, bool $asked = true ): array {
		$request = [ $_GET, $_REQUEST, $_POST, $_SERVER ]; // phpcs:ignore WordPress.Security.NonceVerification -- 只是先收起來，做完放回。
		try {
			return YSMenuRouter::with_preview( (array) ( $ours['config'] ?? [] ), (array) ( $ours['access'] ?? [] ), $user, static fn(): array => self::look( self::sort_out( $raw ), $targets, $asked ) );
		} finally {
			[ $_GET, $_REQUEST, $_POST, $_SERVER ] = $request;
		}
	}

	/**
	 * 這份選單的每一頁（分隔線不算）：target.id => target。
	 *
	 * @param array{menu:array,submenu:array} $list
	 * @return array<string,array<string,mixed>>
	 */
	public static function pages( array $list ): array {
		$out = [];
		foreach ( [ [ '', $list['menu'] ], ...array_map( null, array_keys( $list['submenu'] ), array_values( $list['submenu'] ) ) ] as [ $parent, $rows ] ) {
			foreach ( $rows as $row ) {
				if ( self::is_page( $row ) ) {
					$at               = self::at( (string) $row[2], (string) $parent );
					$out[ $at['id'] ] ??= $at;
				}
			}
		}
		return $out;
	}

	/** target()，同一個代稱只算一次。 @return array<string,mixed> */
	private static function at( string $slug, string $parent ): array {
		return self::$targets[ $parent ][ $slug ] ??= self::target( $slug, $parent );
	}

	/** @param mixed $row */
	private static function is_page( $row ): bool {
		return is_array( $row ) && '' !== (string) ( $row[2] ?? '' ) && ! str_contains( (string) ( $row[4] ?? '' ), 'wp-menu-separator' );
	}

	// ───────── 擷取

	private static function shoot( string $when ): void {
		global $menu, $submenu, $_wp_real_parent_file, $_wp_submenu_nopriv, $_registered_pages, $_parent_pages, $admin_page_hooks;
		self::$raw[ $when ] = [ 'menu' => (array) $menu, 'submenu' => (array) $submenu ];
		if ( 'core' === $when ) {
			self::$raw = [ 'v' => 1 ] + self::$raw + [ 'real_parent' => (array) $_wp_real_parent_file ];
			return;
		}
		if ( ! isset( self::$raw['core'] ) ) {
			return;
		}
		$core = self::$raw['core'];
		if ( 'early' === $when ) {
			$now                  = array_filter( (array) $_wp_real_parent_file, 'is_string' );
			self::$raw['swaps']   = array_intersect_key( array_diff_assoc( $now, self::$raw['real_parent'] ), array_flip( array_column( $core['menu'], 2 ) ) );
			self::$raw['dropped'] = [];
			foreach ( $core['submenu'] as $parent => $rows ) {
				$gone = array_values( array_filter( array_column( $rows, 2 ), static fn( $slug ): bool => isset( $_wp_submenu_nopriv[ $parent ][ $slug ] ) ) );
				if ( [] !== $gone ) {
					self::$raw['dropped'][ $parent ] = $gone;
				}
			}
			return;
		}
		self::$raw['hooks']      = array_map( 'strval', array_keys( (array) $_registered_pages ) );
		self::$raw['hooked']     = array_values( array_filter( self::$raw['hooks'], static fn( string $hook ): bool => (bool) has_action( $hook ) ) );
		self::$raw['page_hooks'] = (array) $admin_page_hooks;
		self::$raw['parents']    = (array) $_parent_pages;
		self::$raw['crowded']    = self::crowded( self::$raw['parents'] );
		self::$raw['late_only']  = array_map( 'strval', array_keys( array_diff_key( self::pages( self::$raw['late'] ), self::pages( self::$raw['early'] ) ) ) );
	}

	/** 代稱只差 .php 的頁：去掉 .php 的名稱 => 那幾頁的代稱。 @param array<int|string,mixed> $parents @return array<string,string[]> */
	private static function twins( array $parents ): array {
		$out = [];
		foreach ( array_keys( $parents ) as $slug ) {
			$out[ self::bare( (string) $slug ) ][] = (string) $slug;
		}
		return array_filter( $out, static fn( array $slugs ): bool => count( $slugs ) > 1 );
	}

	/** twins() 裡，同一個掛勾上的內容不是一頁一份的。 @param array<int|string,mixed> $parents @return string[] */
	private static function crowded( array $parents ): array {
		global $wp_filter, $parent_file;
		$was = $parent_file;
		$out = [];
		foreach ( self::twins( $parents ) as $name => $slugs ) {
			$hooks = [];
			foreach ( $slugs as $slug ) {
				$parent_file = null;
				$hooks[]     = get_plugin_page_hookname( $slug, (string) $parents[ $slug ] );
			}
			foreach ( array_count_values( $hooks ) as $hook => $pages ) {
				if ( array_sum( array_map( 'count', ( $wp_filter[ $hook ] ?? null )->callbacks ?? [] ) ) !== $pages ) {
					$out[ $name ] = (string) $name;
				}
			}
		}
		$parent_file = $was;
		return array_values( $out );
	}

	/**
	 * 把原始選單整理成「WordPress 換代稱之前」的寫法，分出哪些是外掛加的、拿掉的、改過的。跟哪個人看沒有關係。
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	private static function sort_out( array $raw ): array {
		if ( null !== self::$sorted && self::$sorted[0] === $raw ) {
			return self::$sorted[1];
		}
		$tops = array_column( $raw['core']['menu'], 2 );
		$swap = (array) ( $raw['swaps'] ?? [] );
		if ( ! in_array( 'users.php', $tops, true ) && in_array( 'profile.php', $tops, true ) ) {
			$swap['users.php'] = 'profile.php'; // 擷取的人不能列出使用者：同一個位置是「個人資料」。
		}
		$was     = array_map( 'strval', array_flip( $swap ) );
		$core    = self::by_slug( $raw['core'], $was );
		$early   = self::by_slug( $raw['early'], $was );
		$late    = self::by_slug( $raw['late'], $was );
		$gone    = [];
		$changed = [];
		foreach ( $core as $parent => $rows ) {
			foreach ( $rows as $slug => [ , $row ] ) {
				if ( isset( $early[ $parent ][ $slug ] ) ) {
					$changed[ $parent ][ $slug ] = self::changes( $row, $early[ $parent ][ $slug ][1] );
				} elseif ( ! in_array( (string) $slug, array_map( 'strval', (array) ( $raw['dropped'][ $parent ] ?? $raw['dropped'][ $swap[ $parent ] ?? '' ] ?? [] ) ), true ) ) {
					$gone[ $parent ][ $slug ] = true;
				}
			}
		}
		$pages  = [];
		$called = [];
		foreach ( (array) ( $raw['hooks'] ?? [] ) as $hook ) {
			foreach ( self::pages_of_hook( (string) $hook ) as $page ) {
				$pages[ $page ] = true;
			}
		}
		foreach ( (array) ( $raw['hooked'] ?? $raw['hooks'] ?? [] ) as $hook ) {
			foreach ( self::pages_of_hook( (string) $hook ) as $page ) {
				$called[ $page ] = true;
			}
		}
		// 核心頁自己會檢查的能力（有一個就可以）。寫死的幾頁：選單上寫的能力依人而異。
		$needs = [
			'users.php'       => [ 'list_users' ],
			'user-new.php'    => is_multisite() ? [ 'create_users', 'promote_users' ] : [ 'create_users' ],
			'themes.php'      => [ 'switch_themes', 'edit_theme_options' ],
			'update-core.php' => [ 'update_core', 'update_plugins', 'update_themes', 'update_languages' ],
		];
		foreach ( [ 'core', 'early', 'late' ] as $when ) {
			foreach ( [ ...array_values( $raw[ $when ]['submenu'] ), $raw[ $when ]['menu'] ] as $rows ) {
				foreach ( $rows as $row ) {
					if ( self::is_page( $row ) && 1 === preg_match( '/^[a-z0-9_\-]+\.php(?:\?|$)/i', (string) $row[2] ) ) {
						$needs[ self::at( (string) $row[2], '' )['id'] ] ??= [ (string) $row[1] ];
					}
				}
			}
		}
		$known  = [];
		$listed = [];
		foreach ( [ $early, $late ] as $list ) {
			foreach ( $list as $rows ) {
				foreach ( array_keys( $rows ) as $slug ) {
					foreach ( self::names_of( (string) $slug ) as $name ) {
						$known[ self::bare( $name ) ] = true;
						$listed[ $name ]              = true;
					}
				}
			}
		}
		$off   = array_diff_key( (array) ( $raw['parents'] ?? [] ), $listed );
		$vague = array_flip( (array) ( $raw['crowded'] ?? [] ) );
		self::$sorted = [
			$raw,
			[
				'core'        => $raw['core'],
				'real_parent' => (array) ( $raw['real_parent'] ?? [] ),
				'page_hooks'  => (array) ( $raw['page_hooks'] ?? $GLOBALS['admin_page_hooks'] ?? [] ),
				'swap'        => $swap,
				'was'         => $was,
				'had'         => $core,
				'early'       => $early,
				'gone'        => $gone,
				'changed'     => $changed,
				'late'        => self::later( $early, $late ),
				'api'         => $pages,  // 用 add_menu_page()、add_submenu_page() 登記的頁；不在這裡的子選單是直接寫進 $submenu 的，WordPress 不看能力就留著。
				'called'      => $called, // 有掛上內容的頁。
				'hooked'      => array_fill_keys( array_map( 'strval', (array) ( $raw['hooked'] ?? $raw['hooks'] ?? [] ) ), true ),
				'needs'       => $needs,
				'spare'       => array_values( array_filter( array_map( 'strval', (array) ( $raw['hooks'] ?? [] ) ), static fn( string $hook ): bool => [] === array_intersect_key( array_flip( self::pages_of_hook( $hook ) ), $known ) ) ), // 登記過、選單上已經沒有的頁：不知道要什麼能力，當成人人都有。
				'off'         => $off, // 同上，代稱 => 上層。
				'vague'       => array_filter( self::twins( (array) ( $raw['parents'] ?? [] ) ), static fn( array $slugs, $name ): bool => isset( $vague[ $name ] ) || [] !== array_intersect_key( $off, array_flip( $slugs ) ), ARRAY_FILTER_USE_BOTH ), // 代稱只差 .php，分不出 WordPress 會載入哪幾頁的。
			],
		];
		return self::$sorted[1];
	}

	/**
	 * 選單改成照代稱查：[ '' => 主選單, 上層 => 子選單 ]，每一項是 [ 鍵, 列, 是不是 WordPress 自動補的上層連結 ]。上層與主選單的代稱換回原本的。
	 *
	 * @param array{menu:array,submenu:array} $shot
	 * @param array<string,string>            $was 新代稱 => 舊代稱。
	 * @return array<string,array<string,array{0:int|string,1:array,2:bool}>>
	 */
	private static function by_slug( array $shot, array $was ): array {
		$out  = [ '' => [] ];
		$tops = [];
		foreach ( $shot['menu'] as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$slug = (string) ( $row[2] ?? '' );
			$tops[ $slug ] ??= array_slice( $row, 0, 4 );
			$slug            = $was[ $slug ] ?? $slug;
			$out[''][ isset( $out[''][ $slug ] ) ? $slug . ' ' . $key : $slug ] = [ $key, $row, false ];
		}
		foreach ( $shot['submenu'] as $parent => $rows ) {
			$at = $was[ $parent ] ?? (string) $parent;
			$at = '' === $at ? "\0" : $at; // 沒有上層的隱藏頁。
			foreach ( (array) $rows as $key => $row ) {
				if ( is_array( $row ) ) {
					$slug = (string) ( $row[2] ?? '' );
					$out[ $at ][ isset( $out[ $at ][ $slug ] ) ? $slug . ' ' . $key : $slug ] = [ $key, $row, (string) $parent === $slug && ( $tops[ $slug ] ?? null ) === array_slice( $row, 0, 4 ) ];
				}
			}
		}
		return $out;
	}

	/** 哪幾格被改過。代稱（第三格）不算。 @param array<int,mixed> $from @param array<int,mixed> $to @return array<int,mixed> */
	private static function changes( array $from, array $to ): array {
		$out = [];
		foreach ( $to as $cell => $value ) {
			if ( 2 !== $cell && ( ! array_key_exists( $cell, $from ) || $from[ $cell ] !== $value ) ) {
				$out[ $cell ] = $value;
			}
		}
		return $out;
	}

	/**
	 * 本外掛套用之後，其他外掛才加的、拿掉的、改過的。
	 *
	 * @param array<string,array<string,array>> $early
	 * @param array<string,array<string,array>> $late
	 * @return array{added:array,gone:array,changed:array}
	 */
	private static function later( array $early, array $late ): array {
		$out = [ 'added' => [], 'gone' => [], 'changed' => [] ];
		foreach ( $late as $parent => $rows ) {
			foreach ( $rows as $slug => $at ) {
				$from = $early[ $parent ][ $slug ] ?? null;
				if ( null === $from ) {
					$out['added'][ $parent ][ $slug ] = $at;
				} elseif ( [] !== self::changes( $from[1], $at[1] ) ) {
					$out['changed'][ $parent ][ $slug ] = self::changes( $from[1], $at[1] );
				}
			}
		}
		foreach ( $early as $parent => $rows ) {
			foreach ( array_keys( array_diff_key( $rows, $late[ $parent ] ?? [] ) ) as $slug ) {
				$out['gone'][ $parent ][ (string) $slug ] = true;
			}
		}
		return $out;
	}

	/** WordPress 替外掛頁取的名稱是「類型_page_代稱」，類型裡也可能有 _page_。 @return string[] */
	private static function pages_of_hook( string $hook ): array {
		$out = [];
		$at  = 0;
		while ( false !== ( $at = strpos( $hook, '_page_', $at ) ) ) {
			$at   += strlen( '_page_' );
			$out[] = substr( $hook, $at );
		}
		return $out;
	}

	/** 代稱在那個名稱裡的寫法。 */
	private static function bare( string $slug ): string {
		return str_replace( '.php', '', $slug );
	}

	/** 這一列登記時可能叫什麼：有的外掛登記之後才把代稱改成完整網址（admin.php?page=x&path=/y）。 @return string[] */
	private static function names_of( string $slug ): array {
		return str_starts_with( $slug, 'admin.php?page=' ) ? [ $slug, substr( $slug, strlen( 'admin.php?page=' ) ) ] : [ $slug ];
	}

	/** 這一列當初用哪個代稱登記；沒有登記過（直接寫進 $submenu 的）是 null。 @param array<string,mixed> $raw */
	private static function enrolled_as( array $raw, string $slug ): ?string {
		foreach ( self::names_of( $slug ) as $name ) {
			if ( isset( $raw['api'][ self::bare( $name ) ] ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * 哪幾個主選單底下有直接寫進 $submenu 的子選單：WordPress 不看能力就留著，主選單也跟著留給每一個人。
	 *
	 * @param array<string,mixed> $raw raw()。
	 * @return array<string,true> 主選單現在的代稱。
	 */
	public static function pushed( array $raw ): array {
		$raw = self::sort_out( $raw );
		$out = [];
		foreach ( [ $raw['early'], $raw['late']['added'] ] as $list ) {
			unset( $list[''] );
			foreach ( $list as $parent => $rows ) {
				foreach ( $rows as [ , $row ] ) {
					if ( ! isset( $raw['had'][ $parent ][ $row[2] ] ) && null === self::enrolled_as( $raw, (string) $row[2] ) ) {
						$out[ (string) ( $raw['swap'][ $parent ] ?? $parent ) ] = true;
					}
				}
			}
		}
		return $out;
	}

	// ───────── 替一個人重建

	/**
	 * 在 YSMenuRouter::with_preview() 裡做：全域變數、過濾都會還原。
	 *
	 * @param array<string,mixed>            $raw     sort_out() 的結果。
	 * @param array<int,array<string,mixed>> $targets
	 * @return array<string,mixed>
	 */
	private static function look( array $raw, array $targets, bool $asked ): array {
		global $menu, $submenu, $_wp_real_parent_file, $_wp_menu_nopriv;
		self::visit( 'admin.php' );
		foreach ( array_keys( $raw['hooked'] ) as $hook ) {
			remove_all_actions( $hook ); // 擷取的人掛上的，換成這個人自己掛得上的。
		}
		$caps = [];
		$can  = static function ( string $cap ) use ( &$caps ): bool {
			return $caps[ $cap ] ??= current_user_can( $cap );
		};
		self::register( $raw, $can );
		YSMenuRouter::apply_config();
		$held = [];
		foreach ( YSMenuRouter::access_hidden_items()['sub'] as $parent => $rows ) {
			foreach ( $rows as $row ) { // 只藏選單的頁，在它自己的那個請求裡 YSMenuRouter 會留著那一列，WordPress 才找得到上層。
				$at = self::at( (string) $row[2], (string) $parent );
				self::visit( $at['external'] ? 'admin.php' : $at['url'] );
				if ( ! $at['external'] && YSMenuRouter::copy_matches_request( (string) $row[2] ) ) { // 代稱帶著其他參數的外掛頁，它認不出來，不留。
					$held[ (string) ( $GLOBALS['plugin_page'] ?? $GLOBALS['pagenow'] ) ][] = [ (string) $parent, $row ];
				}
			}
		}
		$hidden = array_merge( [], ...array_values( $held ) );
		self::visit( 'admin.php' );
		self::register_late( $raw, $can );

		$listed    = [ [ '', $menu ], ...array_map( null, array_keys( $submenu ), array_values( $submenu ) ), ...array_map( static fn( array $at ): array => [ $at[0], [ $at[1] ] ], $hidden ) ];
		$at_editor = [ 'menu' => $menu, 'submenu' => $submenu, 'real_parent' => $_wp_real_parent_file, 'hooked' => self::hooked( $listed ), 'asked' => [], 'shut' => [] ];
		$groups    = $asked ? self::groups() : [];
		foreach ( $asked ? $targets : [] as $target ) {
			if ( ! $target['external'] && '' !== $target['page'] && str_contains( $target['url'], 'page=' ) ) {
				$at_editor['asked'][ $target['id'] ] = self::at_url( $target['url'], $groups, $held, [ self::class, 'asked' ] );
			}
		}
		foreach ( $hidden as [ $parent, $row ] ) {
			$at_editor['kept'] ??= $submenu;
			$at_editor['kept'][ $parent ][] = $row;
		}

		self::visit( 'admin.php' );
		self::toolbox_steps();
		if ( $asked && $submenu !== $at_editor['submenu'] ) {
			$at_editor['late']   = $submenu;
			$at_editor['hooked'] = array_values( array_unique( array_merge( $at_editor['hooked'], self::hooked( [ [ self::TOOLBOX, $submenu[ self::TOOLBOX ] ?? [] ] ] ) ) ) );
		}
		self::settle( $can );
		$at_editor['shut'] = array_map( 'strval', array_keys( (array) $_wp_menu_nopriv ) );
		$user              = get_current_user_id();
		$config            = YSMenuRouter::get_config();
		$opens             = [];
		$unsure            = [];
		$groups            = [] === $targets ? [] : self::groups();
		$lets_in           = static fn( string $url ): bool => self::lets_in( $url, $raw['needs'], $can );
		foreach ( $targets as $target ) {
			if ( $target['external'] ) {
				continue;
			}
			$in                     = self::at_url( $target['url'], $groups, $held, $lets_in );
			$opens[ $target['id'] ] = $in && null === YSMenuRouter::denied_page( $config ); // 網址還擺著、選單是完整的：跟真的請求問同一支。
			$page                   = (string) $GLOBALS['plugin_page'];
			$twins                  = $in ? $raw['vague'][ self::bare( $page ) ] ?? [] : [];
			$allows                 = static fn( string $slug ): bool => YSMenuRouter::url_allows_with_params( $slug, $target['params'], $config, $user );
			if ( [] !== $twins && $allows( $page ) && in_array( false, array_map( $allows, $twins ), true ) ) {
				$unsure[ self::bare( $page ) ] = $twins;
			}
		}
		ksort( $unsure );
		self::visit( 'admin.php' );
		$full = $submenu;
		self::shop_tidies( $raw );
		$folded = $full === $submenu ? [] : self::folded( $full );
		YSMenuRouter::prepare_menu_for_render( '' );
		return [ 'at_editor' => $at_editor, 'rows' => self::rows( $can ), 'opens' => $opens, 'unsure' => $unsure, 'folded' => $folded, 'manage' => YSAccess::can_manage() ];
	}

	/**
	 * 這個人在 admin_menu 做完時的選單：WordPress 自己的（含依人而異的地方），再加外掛登記的。
	 *
	 * @param array<string,mixed> $raw
	 */
	private static function register( array $raw, callable $can ): void {
		global $menu, $submenu, $_wp_real_parent_file, $_wp_menu_nopriv, $_wp_submenu_nopriv, $_registered_pages, $_parent_pages, $admin_page_hooks;
		$_wp_menu_nopriv    = [];
		$_wp_submenu_nopriv = [];
		$_registered_pages  = array_fill_keys( $raw['spare'], true );
		$_parent_pages      = $raw['off'];
		foreach ( $raw['spare'] as $hook ) {
			if ( isset( $raw['hooked'][ $hook ] ) ) {
				add_action( $hook, '__return_null' );
			}
		}
		$menu                 = $raw['core']['menu'];
		$submenu              = $raw['core']['submenu'];
		$_wp_real_parent_file = $raw['real_parent'];
		$admin_page_hooks     = $raw['page_hooks'];
		if ( ! $can( 'edit_others_shop_orders' ) ) {
			$raw = self::orders_apart( $raw );
		}
		self::core_for_person( $can );
		$tops = array_map( static fn( $row ): string => 'profile.php' === $row[2] ? 'users.php' : (string) $row[2], $menu ); // 換代稱之前叫什麼。
		$swap = self::first_pass( $can ) + ( $can( 'list_users' ) ? [] : [ 'users.php' => 'profile.php' ] );

		// 主選單：照外掛登記完的先後，這個人自己的核心選單換進去。
		$mine = [];
		foreach ( $menu as $key => $row ) {
			$mine[ $tops[ $key ] ] = [ $key, $row ];
		}
		$new = [];
		foreach ( $raw['early'][''] as $slug => [ $key, $row ] ) {
			if ( isset( $raw['had'][''][ $slug ] ) ) {
				if ( isset( $mine[ $slug ] ) ) {
					$new[ $key ] = self::same_name( $raw, $swap, $slug ) ? array_replace( $mine[ $slug ][1], $raw['changed'][''][ $slug ] ) : $mine[ $slug ][1];
					unset( $mine[ $slug ] );
				}
			} elseif ( self::is_open_page( (string) $row[2] ) ) {
				$new[ $key ] = $row;
				self::enroll_top( $raw, $row, $can );
			}
		}
		foreach ( $mine as $slug => [ $key, $row ] ) {
			if ( ! isset( $raw['gone'][''][ $slug ] ) || ! self::same_name( $raw, $swap, $slug ) ) {
				$new[ self::free_key( $new, $key ) ] = $row;
			}
		}
		$menu = $new;

		// 子選單：同樣先放核心的，再照登記的先後加外掛的。
		$own     = $submenu;
		$submenu = [];
		$was     = array_map( 'strval', array_flip( $swap ) );
		$parents = [];
		foreach ( array_keys( $own ) as $now ) {
			$parents[ $was[ $now ] ?? (string) $now ] = true;
		}
		unset( $raw['early'][''] );
		foreach ( array_keys( $parents + $raw['early'] ) as $parent ) {
			$parent = (string) $parent;
			$now    = "\0" === $parent ? '' : ( $swap[ $parent ] ?? $_wp_real_parent_file[ $parent ] ?? $parent );
			$same   = self::same_name( $raw, $swap, $parent );
			$rows   = [];
			foreach ( $own[ $now ] ?? [] as $key => $row ) {
				$slug = (string) $row[2];
				if ( $same && isset( $raw['gone'][ $parent ][ $slug ] ) ) {
					continue;
				}
				$rows[] = [ (float) ( $same ? $raw['early'][ $parent ][ $slug ][0] ?? $key : $key ), $same ? array_replace( $row, $raw['changed'][ $parent ][ $slug ] ?? [] ) : $row ];
			}
			$added = [];
			$link  = isset( $raw['had'][''][ $parent ] ) ? -1.0 : null; // WordPress 自動補的上層連結排在哪裡；null＝外掛後來拿掉了，不補。
			$first = (string) array_key_first( $raw['early'][ $parent ] ?? [] );
			foreach ( $raw['early'][ $parent ] ?? [] as $slug => [ $key, $row, $auto ] ) {
				if ( self::SHOP_HOME === $parent . '>' . $slug && ! $can( 'edit_others_shop_orders' ) && ! $can( 'manage_woocommerce' ) ) {
					self::enroll( (string) $slug, '', isset( $raw['called'][ $slug ] ) && $can( (string) $row[1] ) ); // WooCommerce 替不能管商店的人另外登記：網址開得了，選單上不放。
					continue;
				}
				$link = (string) $slug === $parent && ( $auto || $first === $parent ) ? $key - 0.5 : $link; // 不是第一個的那一列，是外掛拿掉自動補的之後自己登記的。
				if ( ! $auto && ! isset( $raw['had'][ $parent ][ $slug ] ) ) {
					$added[] = [ (float) $key, $row ];
				}
			}
			$rows = self::join( $raw, $now, $rows, $added, $link, $can );
			if ( [] !== $rows ) {
				$submenu[ $now ] = self::in_order( $rows );
			}
		}
	}

	/**
	 * WooCommerce 替不能管訂單的人另外擺：「訂單」自成一個主選單，底下連到訂單頁；訂單頁本身登記在別處，網址開得了。
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	private static function orders_apart( array $raw ): array {
		global $menu, $submenu;
		foreach ( $raw['early']['woocommerce'] ?? [] as $slug => $entry ) {
			if ( 1 !== preg_match( self::SHOP_ORDERS, (string) $slug, $type ) ) {
				continue;
			}
			[ $title, $cap ] = $entry[1];
			$type            = $type[1] ?? 'shop_order';
			$list            = 'edit.php?post_type=' . $type;
			unset( $raw['early']['woocommerce'][ $slug ], $raw['early']['woocommerce'][ $list ] );
			$raw['early']['admin.php'][ $slug ]  = $entry;
			$menu[ self::free_key( $menu, 27 ) ] = [ $title, $cap, $list, '', 'menu-top menu-icon-' . $type, 'menu-posts-' . $type, 'dashicons-admin-post' ];
			$submenu[ $list ][5]                 = [ $title, $cap, $list ];
			$raw['changed'][ $list ][ $list ]    = [ 2 => admin_url( 'admin.php?page=' . $slug ) ];
		}
		return $raw;
	}

	/** wp-admin/menu.php 依「目前這個人」決定的地方。 */
	private static function core_for_person( callable $can ): void {
		global $menu, $submenu, $_wp_real_parent_file, $admin_page_hooks;
		$look  = $can( 'switch_themes' ) ? 'switch_themes' : 'edit_theme_options';
		$lists = $can( 'list_users' );
		foreach ( $menu as $key => $row ) {
			if ( 'themes.php' === $row[2] ) {
				$menu[ $key ][1] = $look;
			} elseif ( 'edit-comments.php' === $row[2] && ! $can( 'edit_posts' ) ) {
				unset( $menu[ $key ] );
			} elseif ( ( $lists ? 'profile.php' : 'users.php' ) === $row[2] ) {
				$menu[ $key ] = array_replace( $row, $lists ? [ __( 'Users' ), 'list_users', 'users.php' ] : [ __( 'Profile' ), 'read', 'profile.php' ] ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress 自己的文字。
			}
		}
		foreach ( [ 5, 15, 20 ] as $key ) {
			if ( isset( $submenu['themes.php'][ $key ] ) ) {
				$submenu['themes.php'][ $key ][1] = $look;
				if ( $key > 5 && ! $can( 'customize' ) ) {
					unset( $submenu['themes.php'][ $key ] );
				}
			}
		}
		if ( 'update-core.php' === ( $submenu['index.php'][10][2] ?? '' ) ) {
			$submenu['index.php'][10][1] = 'update_languages';
			foreach ( [ 'update_core', 'update_plugins', 'update_themes' ] as $cap ) {
				if ( $can( $cap ) ) {
					$submenu['index.php'][10][1] = $cap;
					break;
				}
			}
		}
		$from = isset( $submenu['users.php'] ) ? 'users.php' : 'profile.php';
		if ( isset( $submenu[ $from ] ) ) {
			// phpcs:disable WordPress.WP.I18n.MissingArgDomain -- WordPress 自己的文字。
			$me   = [ __( 'Profile' ), 'read', 'profile.php' ];
			$rows = $lists ? [ 5 => [ __( 'All Users' ), 'list_users', 'users.php' ], 15 => $me ] : [ 5 => $me ];
			$add  = $can( 'create_users' ) ? 'create_users' : ( is_multisite() ? 'promote_users' : '' );
			if ( '' !== $add ) {
				$rows[10] = [ __( 'Add User' ), $add, 'user-new.php' ];
				ksort( $rows );
			}
			// phpcs:enable
			$new = [];
			foreach ( $submenu as $parent => $list ) {
				if ( $parent === $from ) {
					$new[ $lists ? 'users.php' : 'profile.php' ] = $rows;
				} else {
					$new[ $parent ] = $list;
				}
			}
			$submenu = $new;
		}
		unset( $_wp_real_parent_file['users.php'], $_wp_real_parent_file['profile.php'], $admin_page_hooks['users.php'], $admin_page_hooks['profile.php'] );
		$_wp_real_parent_file[ $lists ? 'profile.php' : 'users.php' ] = $lists ? 'users.php' : 'profile.php';
		$admin_page_hooks[ $lists ? 'users.php' : 'profile.php' ]     = $lists ? 'users' : 'profile';
	}

	/**
	 * 照 wp-admin/includes/menu.php：admin_menu 之前先拿掉沒有權限的子選單，再把上層的代稱換成第一個留下的子選單。
	 *
	 * @return array<string,string> 換了哪些：舊代稱 => 新代稱。
	 */
	private static function first_pass( callable $can ): array {
		global $menu, $submenu, $_wp_real_parent_file, $_wp_submenu_nopriv;
		foreach ( $submenu as $parent => $rows ) {
			foreach ( $rows as $key => $row ) {
				if ( ! $can( (string) $row[1] ) ) {
					unset( $submenu[ $parent ][ $key ] );
					$_wp_submenu_nopriv[ $parent ][ $row[2] ] = true;
				}
			}
			if ( empty( $submenu[ $parent ] ) ) {
				unset( $submenu[ $parent ] );
			}
		}
		$swap = [];
		foreach ( $menu as $key => $row ) {
			$old  = (string) $row[2];
			$rows = $submenu[ $old ] ?? [];
			$new  = [] === $rows ? $old : (string) reset( $rows )[2];
			if ( $new === $old ) {
				continue;
			}
			$swap[ $old ]                 = $new;
			$_wp_real_parent_file[ $old ] = $new;
			$menu[ $key ][2]              = $new;
			$submenu[ $new ]              = array_replace( $submenu[ $new ] ?? [], $rows );
			unset( $submenu[ $old ] );
			if ( isset( $_wp_submenu_nopriv[ $old ] ) ) {
				$_wp_submenu_nopriv[ $new ] = $_wp_submenu_nopriv[ $old ];
			}
		}
		return $swap;
	}

	/** 這個上層對這個人、對擷取的人是不是同一個代稱：外掛照代稱拿掉、改掉的，才算在他身上。 @param array<string,mixed> $raw @param array<string,string> $swap */
	private static function same_name( array $raw, array $swap, string $slug ): bool {
		return ( $swap[ $slug ] ?? $slug ) === ( $raw['swap'][ $slug ] ?? $slug );
	}

	/** 本外掛自己的頁只替能用設定頁的人登記。 */
	private static function is_open_page( string $slug ): bool {
		return ! in_array( $slug, YSAccess::OWN_PAGES, true ) || YSAccess::can_manage();
	}

	/**
	 * add_menu_page() 做的事（列已經放好）：沒有權限也登記，只是不掛上內容。
	 *
	 * @param array<string,mixed> $raw
	 * @param array<int,mixed>    $row
	 */
	private static function enroll_top( array $raw, array $row, callable $can ): void {
		$name = self::enrolled_as( $raw, (string) $row[2] );
		if ( null !== $name ) {
			self::enroll( $name, '', isset( $raw['called'][ self::bare( $name ) ] ) && $can( (string) $row[1] ) );
		}
	}

	private static function enroll( string $slug, string $parent, bool $called ): void {
		global $_registered_pages, $_parent_pages, $parent_file;
		$parent_file                = null;
		$hook                       = get_plugin_page_hookname( $slug, $parent );
		$_registered_pages[ $hook ] = true;
		$_parent_pages[ $slug ]     = '' === $parent ? false : $parent;
		if ( 'tools.php' === $parent ) {
			$_registered_pages[ get_plugin_page_hookname( $slug, 'edit.php' ) ] = true;
		}
		if ( $called ) {
			add_action( $hook, self::$bodies[ $slug ] ??= static fn() => null );
		}
	}

	/**
	 * 照 add_submenu_page()：沒有權限的不登記、記下來；這一組還沒有子選單時先補上層連結。直接寫進 $submenu 的不看權限。
	 *
	 * @param array<string,mixed>              $raw
	 * @param array<int,array{0:float,1:array}> $rows  已經有的：[ 位置, 列 ]。
	 * @param array<int,array{0:float,1:array}> $added 要加的。
	 * @param float|null                       $link  上層連結補在哪裡；null＝不補。
	 * @return array<int,array{0:float,1:array}>
	 */
	private static function join( array $raw, string $parent, array $rows, array $added, ?float $link, callable $can ): array {
		global $menu, $_wp_submenu_nopriv;
		foreach ( $added as [ $key, $row ] ) {
			$slug = (string) $row[2];
			$name = self::enrolled_as( $raw, $slug );
			$api  = null !== $name;
			if ( ! self::is_open_page( $slug ) ) {
				continue;
			}
			if ( $api && ! $can( (string) $row[1] ) ) {
				$_wp_submenu_nopriv[ $parent ][ $name ] = true;
				continue;
			}
			if ( $api && [] === $rows && $slug !== $parent && null !== $link ) {
				foreach ( $menu as $top ) {
					if ( $top[2] === $parent && $can( (string) $top[1] ) ) {
						$rows[] = [ $link, array_slice( $top, 0, 4 ) ];
					}
				}
			}
			$rows[] = [ $key, $row ];
			if ( $api ) {
				self::enroll( $name, $parent, isset( $raw['called'][ self::bare( $name ) ] ) );
			}
		}
		return $rows;
	}

	/** @param array<int,array{0:float,1:array}> $rows @return array<int,array> 原本的鍵能用就用；補過連結、鍵重複時重新編號。 */
	private static function in_order( array $rows ): array {
		usort( $rows, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$keys = array_column( $rows, 0 );
		$list = array_column( $rows, 1 );
		$keep = $keys[0] >= 0 && count( array_unique( $keys ) ) === count( $keys ) && $keys === array_map( 'floor', $keys );
		return $keep ? array_combine( array_map( 'intval', $keys ), $list ) : $list;
	}

	/** @param array<int|string,mixed> $list @param int|string $key @return int|string */
	private static function free_key( array $list, $key ) {
		$n = 0;
		$k = $key;
		while ( isset( $list[ $k ] ) ) {
			$k = (string) ( (float) $key + 0.00001 * ( ++$n ) );
		}
		return $k;
	}

	/** 本外掛套用之後，其他外掛才做的。 @param array<string,mixed> $raw */
	private static function register_late( array $raw, callable $can ): void {
		global $menu, $submenu, $_wp_real_parent_file;
		$late = $raw['late'];
		foreach ( $late['added'][''] ?? [] as [ $key, $row ] ) {
			if ( self::is_open_page( (string) $row[2] ) ) {
				$menu[ self::free_key( $menu, $key ) ] = $row;
				self::enroll_top( $raw, $row, $can );
			}
		}
		foreach ( $menu as $key => $row ) {
			$slug = $raw['was'][ $row[2] ] ?? (string) $row[2];
			if ( isset( $late['gone'][''][ $slug ] ) ) {
				unset( $menu[ $key ] );
			} elseif ( isset( $late['changed'][''][ $slug ] ) ) {
				$menu[ $key ] = array_replace( $row, $late['changed'][''][ $slug ] );
			}
		}
		foreach ( $late['added'] as $parent => $rows ) {
			if ( '' === $parent ) {
				continue;
			}
			$now  = "\0" === $parent ? '' : ( $_wp_real_parent_file[ $parent ] ?? $parent );
			$had  = $submenu[ $now ] ?? [];
			$next = [] === $had ? 0 : 1 + (int) max( array_keys( $had ) );
			$new  = [];
			foreach ( $rows as $slug => [ , $row ] ) {
				if ( ! in_array( (string) $slug, array_column( $had, 2 ), true ) ) {
					$new[] = [ (float) $next++, $row ];
				}
			}
			$list = self::join( $raw, $now, array_map( null, array_map( 'floatval', array_keys( $had ) ), array_values( $had ) ), $new, -1.0, $can );
			if ( [] !== $list ) {
				$submenu[ $now ] = self::in_order( $list );
			}
		}
		foreach ( array_keys( $late['gone'] + $late['changed'] ) as $parent ) {
			$now = "\0" === $parent ? '' : ( $_wp_real_parent_file[ $parent ] ?? $parent );
			foreach ( '' === $parent ? [] : ( $submenu[ $now ] ?? [] ) as $key => $row ) {
				if ( isset( $late['gone'][ $parent ][ $row[2] ] ) ) {
					unset( $submenu[ $now ][ $key ] );
				} elseif ( isset( $late['changed'][ $parent ][ $row[2] ] ) ) {
					$submenu[ $now ][ $key ] = array_replace( $row, $late['changed'][ $parent ][ $row[2] ] );
				}
			}
		}
	}

	/** 真的掛上內容的外掛頁：「上層>代稱」。 @param array<int,array{0:int|string,1:array}> $lists @return string[] */
	private static function hooked( array $lists ): array {
		$out = [];
		foreach ( $lists as [ $parent, $rows ] ) {
			foreach ( $rows as $row ) {
				if ( self::is_page( $row ) && get_plugin_page_hook( $row[2], (string) $parent ) ) {
					$out[] = $parent . '>' . $row[2];
				}
			}
		}
		return $out;
	}

	/** 本外掛沒有設定時，內附的工具箱程式照原本的時間（最後）整理它自己的選單。有設定時 YSMenuRouter 已經接手拿掉了。 */
	private static function toolbox_steps(): void {
		$hook = $GLOBALS['wp_filter']['admin_menu'] ?? null;
		foreach ( $hook instanceof \WP_Hook ? ( $hook->callbacks[ PHP_INT_MAX ] ?? [] ) : [] as $entry ) {
			$step  = $entry['function'];
			$class = is_array( $step ) ? ( is_object( $step[0] ) ? get_class( $step[0] ) : (string) $step[0] ) : ( is_string( $step ) ? $step : '' );
			if ( str_starts_with( ltrim( $class, '\\' ), self::TOOLBOX_STEPS ) && is_callable( $step ) ) {
				call_user_func( $step );
			}
		}
	}

	/**
	 * 商店外掛在輸出側欄之前才拿掉的（那時還在原本的位置才拿）。WooCommerce：訂單的舊網址、商品的匯入與匯出，舊版還有那個空的「WooCommerce」；
	 * YS CART：「商店設定」底下改由設定頁的分頁進去的那幾項，由它自己的那一步拿掉。
	 *
	 * @param array<string,mixed> $raw
	 */
	private static function shop_tidies( array $raw ): void {
		global $submenu;
		if ( false !== has_action( 'admin_head', self::SHOP_FOLDS ) ) {
			call_user_func( self::SHOP_FOLDS );
		}
		if ( self::shop_drops_first() ) {
			unset( $submenu['woocommerce'][0] );
		}
		foreach ( $submenu['woocommerce'] ?? [] as $key => $row ) {
			$type = str_starts_with( (string) $row[2], 'edit.php?post_type=' ) ? substr( (string) $row[2], strlen( 'edit.php?post_type=' ) ) : '';
			if ( '' !== $type && isset( $raw['api'][ 'wc-orders' . ( 'shop_order' === $type ? '' : '--' . $type ) ] ) ) {
				unset( $submenu['woocommerce'][ $key ] );
			}
		}
		foreach ( $submenu['edit.php?post_type=product'] ?? [] as $key => $row ) {
			if ( in_array( $row[2], [ 'product_importer', 'product_exporter' ], true ) ) {
				unset( $submenu['edit.php?post_type=product'][ $key ] );
			}
		}
	}

	/** shop_tidies() 拿掉了哪些：頁 => 主選單的名稱。 @param array<string,array<int,array>> $full 拿掉之前的 $submenu。 @return array<string,string> */
	private static function folded( array $full ): array {
		global $menu, $submenu;
		$names = array_column( $menu, 0, 2 );
		$out   = [];
		foreach ( $full as $parent => $rows ) {
			foreach ( array_diff_key( $rows, $submenu[ $parent ] ?? [] ) as $row ) {
				$out[ self::at( (string) $row[2], (string) $parent )['id'] ] = YSMenuRouter::plain_title( $names[ $parent ] ?? '' );
			}
		}
		return $out;
	}

	/** 舊版 WooCommerce 在輸出側欄前才拿掉第一個子選單；新版在 admin_menu 就做完了。 */
	private static function shop_drops_first(): bool {
		$hook = $GLOBALS['wp_filter']['admin_head'] ?? null;
		foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : [] as $entries ) {
			foreach ( $entries as $entry ) {
				if ( is_array( $entry['function'] ) && 'menu_order_count' === $entry['function'][1] ) {
					return true;
				}
			}
		}
		return false;
	}

	/** 照 wp-admin/includes/menu.php：admin_menu 之後的收尾與排序。 */
	private static function settle( callable $can ): void {
		global $menu, $submenu, $_wp_menu_nopriv;
		foreach ( $menu as $key => $row ) {
			$slug = $row[2];
			if ( ! $can( (string) $row[1] ) ) {
				$_wp_menu_nopriv[ $slug ] = true;
			}
			if ( 1 === count( $submenu[ $slug ] ?? [] ) && reset( $submenu[ $slug ] )[2] === $slug ) {
				unset( $submenu[ $slug ] );
			}
			if ( empty( $submenu[ $slug ] ) && isset( $_wp_menu_nopriv[ $slug ] ) ) {
				unset( $menu[ $key ] );
			}
		}
		uksort( $menu, 'strnatcasecmp' );
		if ( apply_filters( 'custom_menu_order', false ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress 的過濾：照真的側欄排。
			$plain = array_flip( array_column( $menu, 2 ) );
			$asked = array_flip( array_filter( (array) apply_filters( 'menu_order', array_column( $menu, 2 ) ), 'is_scalar' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 同上。
			usort(
				$menu,
				static fn( array $a, array $b ): int => isset( $asked[ $a[2] ] ) !== isset( $asked[ $b[2] ] )
					? ( isset( $asked[ $a[2] ] ) ? -1 : 1 )
					: ( ( $asked[ $a[2] ] ?? $plain[ $a[2] ] ) <=> ( $asked[ $b[2] ] ?? $plain[ $b[2] ] ) )
			);
		}
		$was_line = false;
		foreach ( $menu as $key => $row ) {
			$is_line = false !== stripos( (string) ( $row[4] ?? '' ), 'wp-menu-separator' );
			if ( $is_line && $was_line ) {
				unset( $menu[ $key ] );
			}
			$was_line = $is_line;
		}
		$last = array_key_last( $menu );
		if ( null !== $last && 'wp-menu-separator' === ( $menu[ $last ][4] ?? '' ) ) {
			unset( $menu[ $last ] );
		}
	}

	// ───────── 開網址

	/** 擺成正在開這個網址的樣子（WordPress 在 admin_menu 之前就準備好的變數）。 */
	private static function visit( string $url ): void {
		global $pagenow, $plugin_page, $typenow, $parent_file, $submenu_file, $self;
		if ( ! isset( self::$visits[ $url ] ) ) {
			[ $file, $query ] = array_pad( explode( '?', $url, 2 ), 2, '' );
			$args             = [];
			wp_parse_str( explode( '#', $query, 2 )[0], $args );
			$path                 = (string) wp_parse_url( admin_url( $file ), PHP_URL_PATH );
			self::$visits[ $url ] = [
				wp_slash( $args ), // WordPress 收到的 $_GET 就是這樣。
				$path . ( '' === $query ? '' : '?' . $query ),
				$path,
				$file,
				is_string( $args['page'] ?? null ) ? plugin_basename( $args['page'] ) : null,
				is_string( $args['post_type'] ?? null ) && post_type_exists( $args['post_type'] ) ? $args['post_type'] : '',
			];
		}
		[ $_GET, $_SERVER['REQUEST_URI'], $_SERVER['PHP_SELF'], $pagenow, $plugin_page, $typenow ] = self::$visits[ $url ];
		$_REQUEST     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- 自己擺的值。
		$_POST        = [];
		$self         = $pagenow;
		$parent_file  = null;
		$submenu_file = null;
	}

	/** Admin Menu Editor 找「現在是哪一項」時會問 WordPress 的兩件事（at_url() 裡用）。 @return array{parent:string,hooked:bool} */
	private static function asked(): array {
		global $pagenow, $plugin_page;
		return [
			'parent' => 'admin.php' === $pagenow ? (string) get_admin_page_parent( 'admin.php' ) : '',
			'hooked' => ! empty( $plugin_page ) && has_action( get_plugin_page_hookname( $plugin_page, get_admin_page_parent() ) ),
		];
	}

	/** 每個子選單代稱在哪幾組：代稱 => [ 上層 => true ]。 @return array<string,array<string,bool>> */
	private static function groups(): array {
		global $submenu;
		$out = [];
		foreach ( $submenu as $parent => $rows ) {
			foreach ( $rows as $row ) {
				$out[ (string) $row[2] ][ $parent ] = true;
			}
		}
		return $out;
	}

	/**
	 * 擺成正在開這個網址的樣子再做一件事，做完還原選單。
	 *
	 * WordPress 找「這一頁的上層」時會把全部子選單看過一遍，頁多的站很慢：只留有這一頁的那幾組，結果一樣。
	 * 我們只藏選單的頁，開它的時候（網址多帶參數也是）那一列還在：先放回去。
	 *
	 * @param array<string,array<string,bool>>                         $groups groups() 的結果。
	 * @param array<string,array<int,array{0:string,1:array}>>         $held   只藏選單的列：頁或檔案 => [ 上層, 列 ]。
	 * @param callable                                                 $work   fn( string $url )。
	 * @return mixed $work 的結果。
	 */
	private static function at_url( string $url, array $groups, array $held, callable $work ) {
		global $submenu, $pagenow, $plugin_page, $typenow;
		self::visit( $url );
		$was  = $submenu;
		$keep = ( $groups[ $pagenow ] ?? [] ) + ( $groups[ (string) $plugin_page ] ?? [] ) + ( $groups[ $pagenow . '?post_type=' . $typenow ] ?? [] );
		$back = array_filter( $held[ (string) ( $plugin_page ?? $pagenow ) ] ?? [], static fn( array $at ): bool => YSMenuRouter::copy_matches_request( (string) $at[1][2] ) );
		foreach ( $back as [ $parent ] ) {
			$keep[ $parent ] = true;
		}
		$submenu = array_intersect_key( $submenu, $keep );
		foreach ( $back as [ $parent, $row ] ) {
			$submenu[ $parent ][] = $row;
		}
		$out     = $work( $url );
		$submenu = $was;
		return $out;
	}

	/**
	 * WordPress 自己讓不讓進（at_url() 裡用）：選單那一關，外掛頁要真的掛上了內容，核心頁再看那一頁自己檢查的能力。
	 *
	 * @param array<string,string[]> $needs
	 */
	private static function lets_in( string $url, array $needs, callable $can ): bool {
		global $pagenow, $plugin_page, $typenow;
		if ( ! user_can_access_admin_page() ) {
			return false;
		}
		if ( null !== $plugin_page ) {
			$from = '' === $typenow ? $pagenow : $pagenow . '?post_type=' . $typenow;
			return get_plugin_page_hook( $plugin_page, $from ) || get_plugin_page_hook( $plugin_page, $plugin_page ) || ( str_contains( $plugin_page, '/' ) && is_file( WP_PLUGIN_DIR . '/' . $plugin_page ) );
		}
		$own = self::own_caps( $url );
		if ( [] !== $own ) {
			return ! in_array( false, array_map( $can, $own ), true );
		}
		if ( 'erase-personal-data.php' === $pagenow && ! $can( 'delete_users' ) ) {
			return false; // 選單上寫的能力之外，這一頁還要能刪使用者。
		}
		foreach ( $needs[ self::at( $url, '' )['id'] ] ?? $needs[ $pagenow ] ?? [ 'read' ] as $cap ) {
			if ( $can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 文章列表、新增、分類頁自己檢查的能力（要全部都有），跟選單上寫的能力無關；別的頁是空的。
	 *
	 * @param string $url target() 的 url。
	 * @return string[]
	 */
	public static function own_caps( string $url ): array {
		[ $file, $query ] = array_pad( explode( '?', explode( '#', $url, 2 )[0], 2 ), 2, '' );
		$args             = [];
		wp_parse_str( $query, $args );
		if ( isset( $args['page'] ) ) {
			return [];
		}
		if ( in_array( $file, [ 'edit.php', 'post-new.php' ], true ) ) {
			$type = is_string( $args['post_type'] ?? null ) && post_type_exists( $args['post_type'] ) ? $args['post_type'] : 'post';
			$caps = get_post_type_object( $type )->cap ?? null;
			return null === $caps ? [] : ( 'edit.php' === $file ? [ $caps->edit_posts ] : [ $caps->edit_posts, $caps->create_posts ] );
		}
		$tax = 'edit-tags.php' === $file ? get_taxonomy( is_string( $args['taxonomy'] ?? null ) ? $args['taxonomy'] : 'post_tag' ) : false;
		return $tax ? [ $tax->cap->manage_terms ] : [];
	}

	/** 照 wp-admin/menu-header.php：沒有權限的子選單不畫；主選單有登記過子選單、或這個人有權限才畫。 @return array<int,array{id:string,title:string,parent:string,kind:string}> */
	private static function rows( callable $can ): array {
		global $menu, $submenu;
		$out = [];
		foreach ( $menu as $row ) {
			$slug  = (string) ( $row[2] ?? '' );
			$class = (string) ( $row[4] ?? '' );
			$subs  = $submenu[ $slug ] ?? [];
			if ( str_contains( $class, 'wp-menu-separator' ) || str_contains( $class, 'ys-am-section-label' ) ) {
				$heading = str_contains( $class, 'ys-am-section-label' );
				$out[]   = [ 'id' => '', 'title' => $heading ? YSMenuRouter::plain_title( $row[0] ) : '', 'parent' => '', 'kind' => $heading ? 'heading' : 'line' ];
				continue;
			}
			if ( '' === $slug || ( [] === $subs && ! $can( (string) $row[1] ) ) ) {
				continue;
			}
			$id    = self::at( $slug, '' )['id'];
			$out[] = [ 'id' => $id, 'title' => YSMenuRouter::plain_title( $row[0] ), 'parent' => '', 'kind' => 'item' ];
			foreach ( $subs as $sub ) {
				if ( $can( (string) $sub[1] ) ) {
					$heading = str_contains( (string) ( $sub[4] ?? '' ), 'ys-am-subhead' );
					$out[]   = [ 'id' => $heading ? '' : self::at( (string) $sub[2], $slug )['id'], 'title' => YSMenuRouter::plain_title( $sub[0] ), 'parent' => $id, 'kind' => $heading ? 'heading' : 'item' ];
				}
			}
		}
		return $out;
	}

	/**
	 * 選單代稱指到哪一頁。要判斷「同一頁」只能比 id：外掛頁不看檔名、參數排序、customize.php 的 return 不算。
	 *
	 * @param string $slug   $menu[2]、$submenu[…][2] 的寫法，或網址。
	 * @param string $parent 子選單的上層代稱；主選單是空字串。
	 * @return array{id:string,page:string,params:array<string,mixed>,url:string,external:bool}
	 *   page：本外掛擋網址時看的頁面，外部網址是空字串。params：帶 page= 的網址，其餘的參數。url：實際要開的網址。
	 */
	public static function target( string $slug, string $parent = '' ): array {
		$link  = trim( wp_specialchars_decode( $slug ) );
		$admin = (string) preg_replace( '#^https?:#i', '', admin_url() );
		$bare  = (string) preg_replace( '#^https?:#i', '', $link );
		$path  = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
		if ( $bare . '/' === $admin ) {
			$link = '';
		} elseif ( 0 === stripos( $bare, $admin ) ) {
			$link = substr( $bare, strlen( $admin ) );
		} elseif ( '' !== $path && 0 === strpos( $link, $path ) ) {
			$link = substr( $link, strlen( $path ) );
		} elseif ( 1 === preg_match( '#^(?:[a-z][a-z0-9+.\-]*:|/|\#)#i', $link ) ) {
			return [ 'id' => $link, 'page' => '', 'params' => [], 'url' => $link, 'external' => true ];
		}
		$link = (string) preg_replace( '#^\./#', '', $link );
		$link = '' === $link ? 'index.php' : $link;

		[ $link, $hash ] = array_pad( explode( '#', $link, 2 ), 2, '' );
		if ( 1 !== preg_match( '/^[a-z0-9_\-]+\.php(\?|$)/i', $link, $m ) || ( '' === $m[1] && ! is_file( ABSPATH . 'wp-admin/' . strtolower( $link ) ) ) ) { // 外掛頁的代稱也可能是「外掛自己的檔名.php」。
			$link = YSMenuRouter::promoted_menu_url( '', $parent ) . $link; // 外掛頁的代稱：接成 WordPress 會連過去的網址。
		}
		[ $file, $query ] = array_pad( explode( '?', $link, 2 ), 2, '' );
		$file             = strtolower( $file );
		$args             = [];
		wp_parse_str( $query, $args );
		if ( 'customize.php' === $file ) {
			unset( $args['return'] );
		}
		if ( in_array( $file, [ 'edit.php', 'post-new.php', 'edit-tags.php' ], true ) && 'post' === ( $args['post_type'] ?? '' ) ) {
			unset( $args['post_type'] );
		}
		$url = $file . ( [] === $args ? '' : '?' . http_build_query( $args ) );
		if ( 'edit.php' === $file && isset( $args['page'] ) ) {
			unset( $args['post_type'] ); // 掛在文章類型底下的外掛頁：網址帶著上層的文章類型，頁面還是同一個。
		}
		ksort( $args );
		$id = ( isset( $args['page'] ) ? '' : $file ) . ( [] === $args ? '' : '?' . http_build_query( $args ) );
		return [
			'id'       => $id . ( '' === $hash ? '' : '#' . $hash ),
			'page'     => YSAdminMenuApi::guard_page_of( $url ),
			'params'   => YSAdminMenuApi::request_params_of( $url ),
			'url'      => $url . ( '' === $hash ? '' : '#' . $hash ),
			'external' => false,
		];
	}
}
