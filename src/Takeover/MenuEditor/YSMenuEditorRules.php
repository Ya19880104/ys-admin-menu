<?php
/**
 * v1.15.0：照 Admin Menu Editor 的規則，算某個人現在看得到什麼、開得了什麼。純計算：不讀資料庫、不看目前帳號、不碰全域變數。
 *
 * 只給「搬之前先算一遍」用。不可以用設定轉換的程式：兩邊各寫一份，才抓得出對方的錯。
 *
 * $at_editor（YSTakeoverMenu::view() 的 at_editor）：它讀到選單那一刻的內容。
 *   menu、submenu；real_parent：WordPress 換過的上層；hooked：這個人真的掛上內容的外掛頁（「上層>代稱」，主選單是「>代稱」）；
 *   asked：target.id => { parent、hooked }，開那個網址時 WordPress 認得的上層、有沒有掛上內容；shut：這個人沒有權限的主選單；
 *   kept（有才有）：開網址時的 submenu。本外掛只藏選單的頁，側欄上沒有，開它自己的網址時選單裡有。
 *   late（有才有）：工具箱最後又加了幾項之後的 submenu。它那時已經讀完了，這幾項不會在它的側欄上。
 * $can：fn( string $cap, bool $direct = false ): bool，這個人加上借來的能力之後有沒有這個能力。$direct＝只算「直接給的」，不算選單項目借的。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorRules {

	private const DENY = 'do_not_allow';

	/** 它一律不列的頁：外掛的歡迎頁、設定精靈，外掛自己會在輸出側欄前拿掉。 */
	private const IGNORED = [
		'index.php'           => 'wprss-welcome affwp-getting-started affwp-what-is-new affwp-credits bp-about bp-credits dwqa-about dwqa-changelog dwqa-credits nf-about nf-changelog nf-getting-started nf-credits aioseop-about extended-widget-opts-getting-started snax-about job-manager-setup simple-calendar_about simple-calendar_credits simple-calendar_translators monsterinsights-getting-started wpforms-getting-started post-about post-credits',
		'admin.php'           => 'wpcw-course-classroom wpcw-student WPCW_showPage_ConvertPage WPCW_showPage_CourseOrdering WPCW_showPage_GradeBook WPCW_showPage_ModifyCourse WPCW_showPage_ModifyModule WPCW_showPage_ModifyQuestion WPCW_showPage_ModifyQuiz WPCW_showPage_UserCourseAccess WPCW_showPage_UserProgess WPCW_showPage_UserProgess_quizAnswers wpgb-card-builder wpgb-grid-settings wpgb-facet-settings edit_funnel email-builder mint-mail-automation-editor elementor-connect afrsm-pro-get-started afrsm-pro-edit-shipping afrsm-wc-shipping-zones afrsm-pro-import-export afrsm-page-general-settings afrsm-page-add-ons afrsm-pro-dashboard woocommerce-product-options-setup-wizard woocommerce-quantity-manager-setup-wizard',
		'options-general.php' => 'snax-pages-settings snax-lists-settings snax-quizzes-settings snax-polls-settings snax-stories-settings snax-memes-settings snax-audios-settings snax-videos-settings snax-images-settings snax-galleries-settings snax-embeds-settings snax-voting-settings snax-limits-settings snax-auth-settings snax-moderation-settings snax-embedly-settings snax-demo-settings snax-collections-settings snax-links-settings snax-extproduct-settings snax-slog-settings snax-slog-networks-settings snax-slog-locations-settings snax-slog-log-settings snax-slog-gdpr-settings snax-shares-settings snax-shares-positions-settings mace-image-bulk-settings mace-lazy_load-settings mace-watermarks-settings mace-hotlink-settings mace-gif-settings mace-auto-featured-image-settings mace-expiry-settings mace-video-settings mace-gallery-settings mace-general-settings wyr-fakes-settings',
		'upload.php'          => 'enable-media-replace/enable-media-replace.php',
	];

	/** 只有在子選單時不列。 */
	private const IGNORED_SUBS = [ 'admin.php?page=buddyboss-platform', 'admin.php?page=dots_store', 'wc_stripe' ];

	/** 借能力時，這些能力換成實際檢查的那一個。 */
	private const REAL_CAPS = [
		'customize'         => 'edit_theme_options',
		'delete_site'       => 'manage_options',
		'manage_post_tags'  => 'manage_categories',
		'edit_categories'   => 'manage_categories',
		'edit_post_tags'    => 'manage_categories',
		'delete_categories' => 'manage_categories',
		'delete_post_tags'  => 'manage_categories',
		'assign_categories' => 'edit_posts',
		'assign_post_tags'  => 'edit_posts',
	];

	/** 上一次算的人：rows() 與每一頁的 opens() 用同一份，不重算。 @var array{0:array,1:array,2:array,3:callable,4:array<string,self>}|null */
	private static ?array $kept = null;

	/** 整理好的設定（跟哪個人看沒有關係，每個人都用同一份）。 @var array{0:array,1:array<string,array<string,mixed>>}|null */
	private static ?array $tree = null;

	private bool $pro;

	/** @var callable */
	private $asks;

	/** @var array<string,bool> */
	private array $asked_caps = [];

	private string $user;

	/** @var string[] */
	private array $roles;

	/** @var array<string,bool> */
	private array $hooked;

	/** @var array<string,string> 新上層 => 原本的上層。 */
	private array $was_parent;

	/** @var array<string,array<string,mixed>> template => 現在登記的樣子。 */
	private array $now = [];

	/** @var array<string,array{0:string,1:bool}> template => [ 前一項, 中間有沒有分隔線 ]。 */
	private array $before = [];

	/** @var array<string,array<int,string>> 網址 => 先後 => 需要的能力。數字小的說了算。 */
	private array $ranked = [];

	/** @var array<string,array{item:array<string,mixed>,sub:bool,n:int}> 網址 => 開到的項目。 */
	private array $pages = [];

	/** @var array<string,array<int,array<string,mixed>>> 路徑|page => 候選。 */
	private array $by_path = [];

	/** @var array<int,array<string,mixed>> */
	private array $tops = [];

	/** @var array<string,array<int,array<string,mixed>>> */
	private array $subs = [];

	/** @var array<int,array{id:string,title:string,parent:string,kind:string,deep?:bool}> */
	private array $rows = [];

	private int $made = 0;

	/**
	 * 它借給這個人（true）或拿掉（false）的能力。這些能力在全站有效，它一停用就沒有了。
	 *
	 * @param array<string,mixed> $source
	 * @param array<string,mixed> $person YSTakeoverPeople::site() 的 people 其中一筆。
	 * @param bool                $direct 只要「直接給角色的」，不含選單項目借的。
	 * @return array<string,bool>
	 */
	public static function lent( array $source, array $person, bool $direct = false ): array {
		if ( 'free' === ( $source['edition'] ?? '' ) ) {
			return [];
		}
		// 設定裡有存檔時算好的清單就照它：真正在用的是那一份，跟重算的可能不同。
		$all  = is_array( $source['lent_saved'] ?? null ) ? (array) ( $source['lent_saved'][ $direct ? 'direct' : 'all' ] ?? [] ) : self::count_lent( $source, $direct );
		$lent = [];
		foreach ( self::actors( $person ) as $actor ) {
			foreach ( (array) ( $all[ $actor ] ?? [] ) as $cap => $ok ) {
				$lent[ (string) $cap ] = (bool) $ok; // 後面的角色蓋前面的。
			}
		}
		if ( ! $direct && '' !== (string) $person['login'] ) {
			$lent[ 'user:' . $person['login'] ] = true; // 「另外要有的能力」可以直接寫帳號。
		}
		return $lent;
	}

	/**
	 * 它畫出來的側欄，由上到下。
	 *
	 * @param array<string,mixed>                $source
	 * @param array{menu:array,submenu:array}    $at_editor
	 * @param array<string,mixed>                $person
	 * @return array<int,array{id:string,title:string,parent:string,kind:string}> 同 YSTakeoverMenu::view() 的 rows。
	 *   第三層的子選單它另外畫成一個主選單，那一列多一個 deep:true。
	 */
	public static function rows( array $source, array $at_editor, array $person, callable $can ): array {
		return self::solved( $source, $at_editor, $person, $can )->rows;
	}

	/** 工具箱最後才加的那幾項它要是讀得到，側欄會是什麼樣子：看它的設定給不給這個人看。參數同 rows()，$at_editor 要有 late。 */
	public static function rows_with_late( array $source, array $at_editor, array $person, callable $can ): array {
		return self::solved( $source, $at_editor, $person, $can, 'late' )->rows;
	}

	/**
	 * 直接開這個網址，它擋不擋（只看它；對不到任何一項＝不擋）。
	 *
	 * @param array<string,mixed>             $source
	 * @param array{menu:array,submenu:array} $at_editor
	 * @param array<string,mixed>             $person
	 * @param array<string,mixed>             $target YSTakeoverMenu::target() 的結果。
	 */
	public static function opens( array $source, array $at_editor, array $person, callable $can, array $target ): bool {
		if ( empty( $source['has_menu'] ) || $target['external'] ) {
			return true;
		}
		$rules = self::solved( $source, $at_editor, $person, $can, isset( $at_editor['kept'] ) ? 'kept' : 'submenu' );
		$item  = $rules->item_at( $target, (array) ( $at_editor['asked'][ $target['id'] ] ?? [] ) );
		return null === $item || $rules->can( $item['cap'] );
	}

	/** 這個人能不能用它的設定頁。 @param array<string,mixed> $source @param array<string,mixed> $person */
	public static function can_edit( array $source, array $person, callable $can ): bool {
		$limits = $source['limits'] ?? [];
		$mode   = $limits['mode'] ?? 'manage_options';
		if ( 'specific_user' === $mode ) {
			return (int) $person['user_id'] === (int) ( $limits['user_id'] ?? 0 );
		}
		return (bool) $can( self::edit_cap( $limits ) );
	}

	/** 這一頁它一律不列（跟誰看得到無關）。 */
	public static function ignores( string $id ): bool {
		static $ids = null;
		if ( null === $ids ) {
			$ids = [];
			foreach ( self::IGNORED as $slugs ) {
				foreach ( explode( ' ', $slugs ) as $slug ) {
					$ids[ YSTakeoverMenu::target( $slug )['id'] ] = true;
				}
			}
		}
		return isset( $ids[ $id ] );
	}

	/** @param array<string,mixed> $limits */
	private static function edit_cap( array $limits ): string {
		$mode = $limits['mode'] ?? 'manage_options';
		return 'super_admin' === $mode ? 'delete_users' : ( 'capability' === $mode ? (string) ( $limits['capability'] ?? '' ) : 'manage_options' ); // 單站的「超級管理員」就是有 delete_users。
	}

	/** @param array<string,mixed> $person @return string[] 先帳號、再各角色。 */
	private static function actors( array $person ): array {
		$out = '' === (string) $person['login'] ? [] : [ 'user:' . $person['login'] ];
		foreach ( (array) $person['roles'] as $role ) {
			$out[] = 'role:' . $role;
		}
		return $out;
	}

	/**
	 * 每個角色與帳號各借到什麼：直接給的，加上「允許某個項目」時借的那一項需要的能力（後者優先）。自訂連結不借。
	 *
	 * @param array<string,mixed> $source
	 * @return array<string,array<string,bool>>
	 */
	private static function count_lent( array $source, bool $direct ): array {
		$all = (array) ( $source['granted'] ?? [] );
		if ( $direct ) {
			return $all;
		}
		$walk = static function ( array $items ) use ( &$walk, &$all ): void {
			foreach ( $items as $item ) {
				if ( '' !== (string) $item['template'] ) {
					$cap = (string) ( $item['set']['access_level'] ?? $item['defaults']['access_level'] ?? '' );
					foreach ( (array) $item['grant_access'] as $actor => $ok ) {
						if ( $ok ) {
							$all[ $actor ][ self::REAL_CAPS[ $cap ] ?? $cap ] = true;
						}
					}
				}
				$walk( (array) ( $item['items'] ?? [] ) );
			}
		};
		$walk( (array) ( $source['tree'] ?? [] ) );
		return $all;
	}

	/** @param array<string,mixed> $source @param array<string,mixed> $at_editor @param array<string,mixed> $person */
	private static function solved( array $source, array $at_editor, array $person, callable $can, string $which = 'submenu' ): self {
		if ( null === self::$kept || self::$kept[3] !== $can || self::$kept[1] !== $at_editor || self::$kept[2] !== $person || self::$kept[0] !== $source ) {
			self::$kept = [ $source, $at_editor, $person, $can, [] ];
		}
		return self::$kept[4][ $which ] ??= new self( $source, [ 'submenu' => $at_editor[ $which ] ] + $at_editor, $person, $can );
	}

	/** @param array<string,mixed> $source @param array<string,mixed> $at_editor @param array<string,mixed> $person */
	private function __construct( array $source, array $at_editor, array $person, callable $can ) {
		$this->pro        = 'free' !== ( $source['edition'] ?? '' );
		$this->asks       = $can;
		$this->user       = 'user:' . $person['login'];
		$this->roles      = array_map( static fn( $role ): string => 'role:' . $role, (array) $person['roles'] );
		$this->hooked     = array_fill_keys( (array) ( $at_editor['hooked'] ?? [] ), true );
		$this->was_parent = array_flip( array_filter( (array) ( $at_editor['real_parent'] ?? [] ), 'is_string' ) );
		$this->learn( $at_editor );
		$this->build( $this->merge( $source, $person ), array_fill_keys( (array) ( $at_editor['shut'] ?? [] ), true ) );
	}

	// ───────── 能力

	private function can( string $cap ): bool {
		return $this->asked_caps[ $cap ] ??= $this->ask( $cap );
	}

	private function ask( string $cap ): bool {
		if ( self::DENY === $cap || 'exist' === $cap ) {
			return 'exist' === $cap;
		}
		if ( ! $this->pro ) {
			return (bool) ( $this->asks )( $cap );
		}
		if ( 1 === preg_match( '/,|\+|^not:/', $cap ) ) {
			return $this->works_out( $cap );
		}
		return '' === trim( $cap ) || (bool) ( $this->asks )( $cap );
	}

	/** 「另外要有的能力」的寫法：逗號是其中一個、加號是全部、not: 是沒有；空的當成有。 */
	private function works_out( string $cap ): bool {
		if ( str_contains( $cap, ',' ) ) {
			foreach ( explode( ',', $cap ) as $part ) {
				if ( $this->works_out( $part ) ) {
					return true;
				}
			}
			return false;
		}
		if ( str_contains( $cap, '+' ) ) {
			foreach ( explode( '+', $cap ) as $part ) {
				if ( ! $this->works_out( $part ) ) {
					return false;
				}
			}
			return true;
		}
		if ( str_starts_with( $cap, 'not:' ) ) {
			return ! $this->works_out( substr( $cap, 4 ) );
		}
		$cap = trim( $cap );
		return '' === $cap || (bool) ( $this->asks )( $cap );
	}

	/**
	 * 這一項准不准：點名這個帳號的優先；再看他有設定的角色，任何一個准就准；都沒設定才看原本需要的能力（不算選單項目借來的）。
	 *
	 * @param array<string,mixed> $item
	 */
	private function granted( array $item ): bool {
		if ( isset( $item['grant'][ $this->user ] ) ) {
			return (bool) $item['grant'][ $this->user ];
		}
		$any = null;
		foreach ( $this->roles as $role ) {
			if ( isset( $item['grant'][ $role ] ) ) {
				$any = $any || $item['grant'][ $role ];
			}
		}
		return $any ?? (bool) ( $this->asks )( $item['cap'], true );
	}

	/**
	 * 這個人要進這一項，最後看哪個能力；進不去的是 do_not_allow。
	 *
	 * @param array<string,mixed>      $item
	 * @param array<string,mixed>|null $up 上層（已經算好）。
	 */
	private function final_cap( array $item, ?array $up ): string {
		if ( null !== $up && self::DENY === $up['cap'] && $up['restrict'] ) {
			return self::DENY;
		}
		$ok  = $this->pro ? $this->granted( $item ) : ( '' === $item['cap'] || $this->can( $item['cap'] ) );
		$use = $item['cap'];
		if ( '' !== $item['extra'] ) {
			$ok  = $ok && $this->can( $item['extra'] );
			$use = $item['extra'];
		}
		return $ok ? $use : self::DENY;
	}

	/**
	 * 藏起來：點名這個帳號的優先；否則他每一個角色都設成藏才藏。只影響側欄，不擋網址。
	 *
	 * @param array<string,mixed> $item
	 */
	private function is_hidden( array $item ): bool {
		if ( $item['hidden'] || ! $this->pro || [] === $item['hide'] ) {
			return $item['hidden'];
		}
		if ( isset( $item['hide'][ $this->user ] ) ) {
			return (bool) $item['hide'][ $this->user ];
		}
		foreach ( $this->roles as $role ) {
			if ( empty( $item['hide'][ $role ] ) ) {
				return false;
			}
		}
		return [] !== $this->roles;
	}

	// ───────── 它讀到的選單

	/** @param array<string,mixed> $at_editor */
	private function learn( array $at_editor ): void {
		$menu    = (array) $at_editor['menu'];
		$submenu = array_filter( (array) $at_editor['submenu'] );
		if ( isset( $submenu['index.php'] ) ) {
			$submenu['index.php'] = array_filter( $submenu['index.php'], static fn( $row ): bool => ! in_array( $row[2] ?? '', [ 'bbp-about', 'bbp-credits' ], true ) );
		}
		if ( isset( $submenu['woocommerce'] ) ) { // WooCommerce 自己在輸出側欄前會拿掉的：空的「WooCommerce」、訂單的舊網址。
			$rows = $submenu['woocommerce'];
			if ( count( $rows ) > 1 && 'woocommerce' === ( reset( $rows )[2] ?? '' ) ) {
				unset( $rows[ array_key_first( $rows ) ] );
			}
			$slugs = array_column( $rows, 2 );
			foreach ( [ 'edit.php?post_type=shop_order' => 'wc-orders', 'edit.php?post_type=shop_subscription' => 'wc-orders--shop_subscription' ] as $old => $new ) {
				if ( in_array( $new, $slugs, true ) ) {
					$rows = array_filter( $rows, static fn( $row ): bool => $old !== ( $row[2] ?? '' ) );
				}
			}
			$submenu['woocommerce'] = $rows;
		}
		foreach ( $this->can( 'manage_links' ) ? [] : $menu as $key => $row ) { // 「連結」：WordPress 3.5 起預設不用。
			if ( 'manage_links' !== ( $row[1] ?? '' ) || 'menu-links' !== ( $row[5] ?? '' ) ) {
				continue;
			}
			$submenu[ $row[2] ] = array_filter( $submenu[ $row[2] ] ?? [], static fn( $sub ): bool => ! in_array( $sub[2] ?? '', [ 'link-manager.php', 'link-add.php', 'edit-tags.php?taxonomy=link_category' ], true ) );
			if ( [] === $submenu[ $row[2] ] ) {
				unset( $submenu[ $row[2] ], $menu[ $key ] );
			}
		}
		$known = $this->learn_list( $menu, null );
		foreach ( $submenu as $parent => $rows ) {
			if ( isset( $known[ $parent ] ) ) {
				$this->learn_list( $rows, (string) $parent );
			}
		}
	}

	/**
	 * @param array<int|string,mixed> $rows
	 * @return array<string,bool> 記下的代稱。
	 */
	private function learn_list( array $rows, ?string $parent ): array {
		ksort( $rows, SORT_NUMERIC );
		$last  = '';
		$cut   = false;
		$known = [];
		foreach ( $rows as $position => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( null === $parent && str_contains( self::text( $row[4] ?? '' ), 'wp-menu-separator' ) ) {
				$cut = true;
				continue;
			}
			$file   = self::text( $row[2] ?? '' );
			$plugin = isset( $this->hooked[ $parent . '>' . $file ] );
			$url    = self::url_of( $file, (string) $parent, $plugin );
			if ( self::is_ignored( $url, null !== $parent ) ) {
				continue;
			}
			$known[ $file ]       = true;
			$template             = $this->template_of( $file, $parent );
			$this->now[ $template ] = [
				'title'    => self::text( $row[0] ?? '' ),
				'cap'      => self::text( $row[1] ?? '' ),
				'file'     => $file,
				'parent'   => $parent,
				'url'      => $url,
				'plugin'   => $plugin,
				'position' => (float) $position,
			];
			$this->before[ $template ] = [ $last, $cut ];
			$last                      = $template;
			$cut                       = false;
		}
		return $known;
	}

	/** 有的外掛在這些欄位放陣列或別的東西，都當成空的。 @param mixed $value */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function is_ignored( string $url, bool $is_sub ): bool {
		static $all = null;
		if ( null === $all ) {
			$all = [ 'elementor-pro-notes-proxy' => true ];
			foreach ( self::IGNORED as $file => $slugs ) {
				foreach ( explode( ' ', $slugs ) as $slug ) {
					$all[ $file . '?page=' . $slug ] = true;
				}
			}
		}
		return isset( $all[ $url ] ) || ( $is_sub && in_array( $url, self::IGNORED_SUBS, true ) );
	}

	/** 「上層>自己」：管理員與一般人看到的上層不同時，換回同一個。 */
	private function template_of( string $file, ?string $parent ): string {
		if ( null !== $parent && isset( $this->was_parent[ $parent ] ) && 1 === preg_match( '#^(?:profile|import|post-new|edit-tags)\.php#', $parent ) ) {
			$parent = $this->was_parent[ $parent ];
		}
		if ( str_starts_with( $file, 'customize.php?' ) ) {
			$file = remove_query_arg( 'return', $file );
		}
		$site = str_contains( $file, '://' ) ? get_site_url() : '';
		if ( '' !== $site && str_starts_with( $file, $site ) && $file !== $site ) {
			$file = '/' . ltrim( substr( $file, strlen( $site ) ), '/' );
		}
		return ( '' === $parent ? '[ame-no-slug]' : $parent ) . '>' . ( '' === $file ? '[ame-no-slug]' : $file );
	}

	/** 這個代稱連到哪裡。外掛頁接在上層的檔案後面；上層不是後台的檔案就用 admin.php。 */
	private static function url_of( string $file, string $parent, bool $plugin ): string {
		$file = html_entity_decode( $file );
		if ( str_contains( $file, '://' ) ) {
			return $file;
		}
		$name = explode( '?', $file, 2 )[0];
		if ( ! $plugin && ( 1 !== preg_match( '#^[^:]*/.*\.php$#i', $name ) || self::is_admin_file( $name ) || ! defined( 'WP_PLUGIN_DIR' ) || ! is_file( WP_PLUGIN_DIR . '/' . $name ) ) ) {
			return $file;
		}
		$base = self::is_admin_file( explode( '?', $parent, 2 )[0] ) ? html_entity_decode( $parent ) : 'admin.php';
		return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . 'page=' . $file;
	}

	private static function is_admin_file( string $name ): bool {
		static $known = [];
		return $known[ $name ] ??= 1 === preg_match( '#^[a-z0-9_\-/]+\.php$#i', $name ) && is_file( ABSPATH . 'wp-admin/' . $name );
	}

	// ───────── 設定跟現在的選單合起來

	/**
	 * @param array<string,mixed> $raw 設定裡的一項。
	 * @return array<string,mixed>
	 */
	private static function item( array $raw ): array {
		$from     = static fn( string $field, $none = '' ) => $raw['set'][ $field ] ?? $raw['defaults'][ $field ] ?? $none;
		$template = (string) $raw['template'];
		$special  = (string) ( $raw['special'] ?? '' );
		return [
			'template' => $template,
			'own'      => '' === $template || str_starts_with( $template, '>special:' ) || '>logout' === $template || in_array( $special, [ 'unclickable', 'embedded' ], true ), // 店家自己加的：不用找原本那一項。
			'type'     => (string) $raw['type'],
			'bare'     => 'separator' === $raw['type'] && 'wp-menu-separator' === self::text( $from( 'css_class', 'wp-menu-separator' ) ), // 有另外的樣式名稱的分隔線，它不合併也不拿掉。
			'special'  => '>special:none' === $template ? 'unclickable' : $special,
			'title'    => self::text( $from( 'menu_title' ) ),
			'renamed'  => isset( $raw['set']['menu_title'] ),
			'cap'      => self::text( $from( 'access_level' ) ),
			'file'     => (string) $raw['file'],
			'parent'   => '' === (string) ( $raw['origin'] ?? '' ) ? null : (string) $raw['origin'],
			'url'      => self::text( $from( 'url' ) ),
			'plugin'   => false,
			'position' => isset( $raw['set']['position'] ) ? (float) $raw['set']['position'] : null,
			'grant'    => (array) $raw['grant_access'],
			'set_once' => ! empty( $raw['had_grants'] ), // 免費版：留著以前設的角色權限。不照它判斷，只影響先後。
			'hidden'   => ! empty( $raw['hidden'] ),
			'hide'     => (array) $raw['hidden_from_actor'],
			'extra'    => (string) $raw['extra_capability'],
			'restrict' => ! empty( $raw['restrict'] ),
			'missing'  => false,
			'items'    => array_map( [ self::class, 'item' ], array_values( (array) ( $raw['items'] ?? [] ) ) ),
		];
	}

	/** @param array<int,array<string,mixed>> $raw source.tree @return array<string,array<string,mixed>> */
	private static function tree( array $raw ): array {
		if ( null === self::$tree || self::$tree[0] !== $raw ) {
			$tree = [];
			foreach ( $raw as $item ) {
				$key = (string) ( $item['key'] ?? $item['file'] );
				while ( isset( $tree[ $key ] ) ) {
					$key .= ' ';
				}
				$tree[ $key ] = self::item( $item );
			}
			self::$tree = [ $raw, $tree ];
		}
		return self::$tree[1];
	}

	/**
	 * @param array<string,mixed> $source
	 * @param array<string,mixed> $person
	 * @return array<string,array<string,mixed>>
	 */
	private function merge( array $source, array $person ): array {
		$tree    = self::tree( (array) ( $source['tree'] ?? [] ) );
		$used    = [];
		$place   = []; // template => 位置。
		$line    = []; // template => 緊接在後面那條分隔線的位置。
		$orphans = [];
		$last    = null;
		foreach ( $tree as $key => $top ) {
			if ( 'separator' === $top['type'] && null !== $last ) {
				$line[ $last ] = (float) $top['position'];
			}
			$last         = null;
			$tree[ $key ] = $this->join( $top, null, $used, $place, $orphans );
			if ( isset( $used[ $top['template'] ] ) && ! $tree[ $key ]['missing'] ) {
				$last = $top['template'];
			}
		}
		$tree  = self::without_missing( $tree );
		$most  = [] === $place ? 100.0 : max( $place );
		$fresh = $this->access_for_new( $source, $person );
		$near  = 'relative' === ( $source['settings']['unused_position'] ?? 'relative' );
		foreach ( $this->now as $template => $now ) {
			if ( isset( $used[ $template ] ) ) {
				continue;
			}
			$item = array_merge(
				self::item( [ 'template' => $template, 'type' => 'item', 'file' => $now['file'], 'grant_access' => '>profile.php' === $template ? [] : $fresh, 'hidden_from_actor' => [], 'extra_capability' => '' ] ),
				$now
			);
			[ $previous, $was_cut ] = $this->before[ $template ];
			if ( ! $near ) {
				$item['position'] = ++$most;
			} elseif ( isset( $place[ $previous ] ) ) {
				$from = $place[ $previous ];
				if ( isset( $line[ $previous ] ) ) {
					if ( $was_cut ) {
						$from = $line[ $previous ];
					} else {
						$line[ $template ] = $line[ $previous ];
						unset( $line[ $previous ] );
					}
				}
				$item['position'] = $from + 0.01;
			} elseif ( '' === $previous ) {
				$item['position'] = -1.0;
			}
			$place[ $template ] = $item['position'];
			if ( null !== $now['parent'] && isset( $tree[ $now['parent'] ] ) ) {
				$tree[ $now['parent'] ]['items'][] = $item;
			} else {
				$tree[ $now['file'] ] = $item;
			}
		}
		foreach ( $orphans as $item ) {
			if ( null !== $item['parent'] && isset( $tree[ $item['parent'] ] ) ) {
				$tree[ $item['parent'] ]['items'][] = $item;
			} else {
				$tree[ $item['file'] ] = $item;
			}
		}
		uasort( $tree, [ self::class, 'by_position' ] );
		return $tree;
	}

	/**
	 * 站上還有的：換成現在登記的樣子。沒有了的：記下它的限制（同一個網址還有效），再拿掉。
	 *
	 * @param array<string,mixed>            $item
	 * @param array<string,mixed>|null       $up
	 * @param array<string,bool>             $used
	 * @param array<string,float>            $place
	 * @param array<int,array<string,mixed>> $orphans 上層不見了、自己還在的。
	 * @return array<string,mixed>
	 */
	private function join( array $item, ?array $up, array &$used, array &$place, array &$orphans ): array {
		if ( ! $item['own'] ) {
			$now = $this->now[ $item['template'] ] ?? null;
			if ( null !== $now ) {
				$item                       = array_merge( $item, [ 'cap' => $now['cap'], 'file' => $now['file'], 'parent' => $now['parent'], 'url' => $now['url'], 'plugin' => $now['plugin'], 'title' => $item['renamed'] ? $item['title'] : $now['title'], 'position' => $item['position'] ?? $now['position'] ] );
				$used[ $item['template'] ]  = true;
				$place[ $item['template'] ] = $item['position'];
				if ( null !== $up && $up['missing'] ) {
					$orphans[] = $item;
				}
			} elseif ( 'separator' !== $item['type'] ) {
				$item['missing'] = true;
				$this->rank( $item, $this->final_cap( $item, null ), null !== $up, true );
			}
		}
		foreach ( $item['items'] as $n => $sub ) {
			$item['items'][ $n ] = $this->join( $sub, $item, $used, $place, $orphans );
		}
		return $item;
	}

	/** @param array<int|string,array<string,mixed>> $items @return array<int|string,array<string,mixed>> */
	private static function without_missing( array $items ): array {
		$left = [];
		foreach ( $items as $key => $item ) {
			if ( ! $item['missing'] ) {
				$item['items'] = self::without_missing( $item['items'] );
				$left[ $key ]  = $item;
			}
		}
		return $left;
	}

	/** @param array<string,mixed> $a @param array<string,mixed> $b */
	private static function by_position( array $a, array $b ): int {
		return (float) $a['position'] <=> (float) $b['position'];
	}

	/**
	 * 存檔之後才出現的選單給誰：不管，或只給能用它的設定頁的人。
	 *
	 * @param array<string,mixed> $source
	 * @param array<string,mixed> $person
	 * @return array<string,bool>
	 */
	private function access_for_new( array $source, array $person ): array {
		if ( ! $this->pro || 'unchanged' === ( $source['settings']['new_items'] ?? 'unchanged' ) ) {
			return [];
		}
		$limits = $source['limits'] ?? [];
		if ( 'specific_user' !== ( $limits['mode'] ?? '' ) ) {
			$cap = self::edit_cap( $limits );
			return [ $this->user => ! empty( $person['caps'][ self::REAL_CAPS[ $cap ] ?? $cap ] ) || ! empty( $person['caps'][ $cap ] ) ]; // 看原本的能力，不算借來的。
		}
		$owner = (int) ( $limits['user_id'] ?? 0 );
		if ( 0 === $owner ) {
			return [];
		}
		return (int) $person['user_id'] === $owner ? [ $this->user => true ] : array_fill_keys( $this->roles, false );
	}

	/**
	 * 同一個網址有好幾項時，記下哪一項說了算：有自訂權限的優先，再來是站上已經沒有的，最後是沒設定的；同一級子選單優先。
	 *
	 * @param array<string,mixed> $item
	 */
	private function rank( array $item, string $cap, bool $is_sub, bool $missing = false ): void {
		$custom = [] !== $item['grant'] || '' !== $item['extra'] || $item['set_once'];
		if ( '' === $item['url'] || ( $missing && ! $custom ) ) {
			return;
		}
		$this->ranked[ $item['url'] ][ ( $missing ? 4 : ( $custom ? 2 : 6 ) ) - ( $is_sub ? 1 : 0 ) ] = $cap;
	}

	// ───────── 排出側欄

	/**
	 * @param array<string,array<string,mixed>> $tree
	 * @param array<string,bool>                $shut
	 */
	private function build( array $tree, array $shut ): void {
		$ready = [];
		foreach ( $tree as $top ) {
			if ( [] === $ready && 'separator' === $top['type'] ) {
				continue; // 開頭的分隔線不出現。
			}
			$ready[] = $this->ready( $top, null, false );
		}
		foreach ( $ready as $top ) {
			$this->put( $top );
		}
		$this->draw( $shut );
		foreach ( $this->pages as $url => $page ) {
			$this->index( (string) $url, $page );
		}
	}

	/**
	 * 一項要用的內容都算好，連同底下的。
	 *
	 * @param array<string,mixed>      $item
	 * @param array<string,mixed>|null $up
	 * @return array<string,mixed>
	 */
	private function ready( array $item, ?array $up, bool $deep ): array {
		$home = $item['parent'];
		if ( $item['plugin'] && ( $deep || ( $up['file'] ?? null ) !== $home ) ) {
			$item['file'] = $item['url']; // 外掛頁不在原本的上層底下：代稱換成完整網址。
		}
		if ( 'unclickable' === $item['special'] ) {
			$item['file'] = '#ame-unclickable-menu-item-' . ( ++$this->made );
			$item['url']  = $item['file'];
		}
		$item['still']  = 'item' !== $item['type'] || 'unclickable' === $item['special']; // 點了不會去哪裡。
		$item['hidden'] = $this->is_hidden( $item );
		if ( $this->pro && 'framed' === $item['special'] ) {
			$item['url']  = '' === $item['url'] ? self::url_of( $item['file'], $home ?? $up['file'] ?? '', $item['plugin'] ) : $item['url'];
			$item['file'] = ( null === $up ? 'framed-menu-' : 'framed-menu-item-' ) . md5( $item['file'] . '|' . ( $up['file'] ?? '' ) );
		} elseif ( $this->pro && 'embedded' === $item['special'] ) {
			$item['file'] = 'embedded-page-' . ( ++$this->made );
			$item['url']  = 'admin.php?page=' . $item['file'];
		} elseif ( $this->pro && null !== $up && 'separator' === $item['type'] ) {
			$item['file'] = '#submenu-separator-' . ( ++$this->made );
		}
		$item['cap'] = $this->final_cap( $item, $up );
		$this->rank( $item, $item['cap'], null !== $up );
		if ( '' === $item['url'] ) {
			$under       = $home ?? $up['file'] ?? '';
			$item['url'] = self::url_of( $item['file'], $under, isset( $this->hooked[ $under . '>' . $item['file'] ] ) || isset( $this->hooked[ '>' . $item['file'] ] ) );
		}
		if ( str_starts_with( $item['file'], 'index.php?' ) ) {
			$item['file'] = admin_url( $item['url'] );
		}
		$subs = $item['items'];
		usort( $subs, [ self::class, 'by_position' ] );
		foreach ( $subs as $n => $sub ) {
			$subs[ $n ] = $this->ready( $sub, $item, null !== $up );
		}
		$item['items'] = $subs;
		return $item;
	}

	/** 同一個網址有優先的一項不讓進，指到那裡的每一項都不讓進。 @param array<string,mixed> $item @return array<string,mixed> */
	private function overruled( array $item ): array {
		$rank = $this->ranked[ $item['url'] ] ?? [];
		if ( [] !== $rank && self::DENY === $rank[ min( array_keys( $rank ) ) ] ) {
			$item['cap'] = self::DENY;
		}
		return $item;
	}

	/** @param array<string,mixed> $top */
	private function put( array $top ): void {
		$top = $this->overruled( $top );
		if ( ! $top['still'] && ! isset( $this->pages[ $top['url'] ] ) ) {
			$this->pages[ $top['url'] ] = [ 'item' => $top, 'sub' => false, 'n' => count( $this->pages ) ];
		}
		foreach ( $top['items'] as $sub ) {
			$sub = $this->overruled( $sub );
			if ( ! $sub['still'] ) { // 開網址時子選單優先。
				$this->pages[ $sub['url'] ] = [ 'item' => $sub, 'sub' => true, 'n' => $this->pages[ $sub['url'] ]['n'] ?? count( $this->pages ) ];
			}
			if ( $sub['hidden'] ) {
				continue;
			}
			if ( [] !== $sub['items'] ) { // 第三層：另外排成一個主選單，排在這個主選單前面。
				$this->put( array_merge( $sub, [ 'file' => '#ame-uds-' . ( ++$this->made ), 'deep' => true ] ) );
			}
			$this->subs[ $top['file'] ][] = $sub;
		}
		if ( ! $top['hidden'] ) {
			$this->tops[] = $top;
		}
	}

	/** 拿掉這個人進不去的，剩下的就是側欄。 @param array<string,bool> $shut */
	private function draw( array $shut ): void {
		$subs = [];
		foreach ( $this->subs as $file => $list ) {
			$was_line = false;
			foreach ( $list as $sub ) {
				if ( ! $this->can( $sub['cap'] ) ) {
					continue;
				}
				$is_line = $this->pro && 'separator' === $sub['type'];
				if ( ! $is_line || ! $was_line ) {
					$subs[ $file ][] = $sub;
				}
				$was_line = $is_line;
			}
		}
		$tops     = [];
		$was_line = false;
		foreach ( $this->tops as $top ) {
			$file = $top['file'];
			if ( ! $this->can( $top['cap'] ) ) {
				$shut[ $file ] = true;
			}
			if ( 1 === count( $subs[ $file ] ?? [] ) && $subs[ $file ][0]['file'] === $file ) {
				unset( $subs[ $file ] );
			}
			if ( empty( $subs[ $file ] ) && isset( $shut[ $file ] ) ) {
				continue;
			}
			$is_line = $top['bare'];
			if ( ! $is_line || ! $was_line ) {
				$tops[] = $top;
			}
			$was_line = $is_line;
		}
		if ( [] !== $tops && end( $tops )['bare'] ) {
			array_pop( $tops );
		}
		foreach ( $tops as $top ) {
			$row          = self::row( $top, '' );
			$this->rows[] = empty( $top['deep'] ) ? $row : $row + [ 'deep' => true ];
			foreach ( $subs[ $top['file'] ] ?? [] as $sub ) {
				$this->rows[] = self::row( $sub, $row['id'] );
			}
		}
	}

	/** @param array<string,mixed> $item @return array{id:string,title:string,parent:string,kind:string} */
	private static function row( array $item, string $parent ): array {
		static $ids   = [];
		static $names = [];
		$kind = [ 'separator' => 'line', 'heading' => 'heading' ][ $item['type'] ] ?? 'item';
		$url  = $item['url'];
		$id   = 'item' !== $kind ? '' : ( $ids[ $url ] ??= str_starts_with( $url, '[' ) ? $url : YSTakeoverMenu::target( $url )['id'] );
		return [ 'id' => $id, 'title' => $names[ $item['title'] ] ??= YSMenuRouter::plain_title( $item['title'] ), 'parent' => $parent, 'kind' => $kind ];
	}

	// ───────── 直接開網址

	/** @param array{item:array<string,mixed>,sub:bool,n:int} $page */
	private function index( string $url, array $page ): void {
		$parts = self::parse( $url );
		if ( null === $parts ) {
			return;
		}
		if ( str_ends_with( $parts['path'], 'customize.php' ) ) {
			unset( $parts['args']['return'] );
		}
		$this->by_path[ $parts['where'] . '|' . ( is_scalar( $parts['args']['page'] ?? null ) ? $parts['args']['page'] : '' ) ][] = $page + [ 'args' => $parts['args'] ];
	}

	/** @return array{where:string,path:string,args:array<string,mixed>}|null where＝主機與路徑；「後台首頁」的兩種寫法當成同一個。 */
	private static function parse( string $url ): ?array {
		static $known = [];
		if ( ! array_key_exists( $url, $known ) ) {
			$known[ $url ] = self::parse_once( $url );
		}
		return $known[ $url ];
	}

	/** @return array{where:string,path:string,args:array<string,mixed>}|null */
	private static function parse_once( string $url ): ?array {
		if ( ! str_contains( $url, '://' ) ) {
			$url = str_starts_with( $url, '/' ) ? preg_replace( '#^(\w+://[^/]+).*$#s', '$1', get_site_url() ) . $url : admin_url() . ltrim( $url, '/' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		$path = (string) ( $parts['path'] ?? '' );
		$args = [];
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $args );
		if ( str_ends_with( $path, '/wp-admin/edit.php' ) || str_ends_with( $path, '/wp-admin/post-new.php' ) ) {
			$args += [ 'post_type' => 'post' ];
		}
		if ( str_ends_with( $path, '/wp-admin/' ) ) {
			$path .= 'index.php';
		}
		$host = '';
		foreach ( [ 'scheme', 'host', 'port', 'user', 'pass' ] as $part ) {
			$host .= ( $parts[ $part ] ?? '' ) . '|';
		}
		return [ 'where' => $host . $path, 'path' => $path, 'args' => $args ];
	}

	/**
	 * 這個網址是哪一項：那一項的參數都要有，多出來的參數越少越好，一樣多時子選單優先。
	 *
	 * @param array<string,mixed> $target
	 * @param array<string,mixed> $asked  { parent、hooked }。
	 * @return array<string,mixed>|null
	 */
	private function item_at( array $target, array $asked ): ?array {
		$here = self::parse( $target['url'] );
		if ( null === $here ) {
			return null;
		}
		$places = [ $here['where'] ];
		$parent = (string) ( $asked['parent'] ?? '' );
		if ( str_ends_with( $here['path'], '/admin.php' ) && '' !== $parent && 'admin.php' !== $parent ) {
			$places[] = substr( $here['where'], 0, -strlen( 'admin.php' ) ) . $parent;
		}
		$args = $here['args'];
		$page = is_scalar( $args['page'] ?? null ) ? (string) $args['page'] : '';
		$list = [];
		foreach ( $places as $place ) {
			// 這一頁有掛上內容時，只認 page 相同的項目。
			$list = array_merge( $list, $this->by_path[ $place . '|' . $page ] ?? [], '' === $page || ! empty( $asked['hooked'] ) ? [] : ( $this->by_path[ $place . '|' ] ?? [] ) );
		}
		usort( $list, static fn( array $a, array $b ): int => $a['n'] <=> $b['n'] );
		$best = null;
		$over = PHP_INT_MAX;
		foreach ( $list as $page ) {
			if ( [] !== self::not_in( $page['args'], $args ) ) {
				continue;
			}
			$more = count( self::not_in( $args, $page['args'] ) );
			if ( $more < $over || ( $more === $over && $page['sub'] && ! $best['sub'] ) ) {
				$best = $page;
				$over = $more;
			}
		}
		if ( null === $best && str_ends_with( $here['path'], '/wp-admin/post-new.php' ) && is_string( $args['post_type'] ) && '' !== $args['post_type'] ) {
			$best = $this->pages[ 'edit.php?post_type=' . $args['post_type'] ] ?? null; // 沒有「新增」那一項時，看清單那一項。
		}
		return $best['item'] ?? null;
	}

	/** $a 裡有、$b 沒有或不同的。 @param array<int|string,mixed> $a @param array<int|string,mixed> $b @return array<int|string,mixed> */
	private static function not_in( array $a, array $b ): array {
		$out = [];
		foreach ( $a as $key => $value ) {
			$other = $b[ $key ] ?? null;
			if ( null === $other || is_array( $value ) !== is_array( $other ) || ( is_array( $value ) ? [] !== self::not_in( $value, $other ) : (string) $value !== (string) $other ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
