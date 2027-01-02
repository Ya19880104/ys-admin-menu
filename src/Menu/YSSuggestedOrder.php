<?php
/**
 * v1.14.0：內建的建議排序——左側選單的頂層分成哪幾組、照什麼先後。
 *
 * 店家還沒存過頂層順序的站，左側選單、設定頁的兩個分頁、按「儲存設定」時的底都照這一份。每次執行當下算出來，不寫進設定；
 * 店家存過一次之後就照店家存的，這裡不再介入。
 *
 * 有兩套（YSSuggestedGroups）：有 YS CART 的站，跟沒有 YS CART 的站（主要是 WooCommerce 站，另外給選單四個字左右的名稱）。
 *
 * 只決定先後、分組標籤與名稱。誰看得到、隱藏、僅限本人、新出現的選單這些規則一律讀真正存下的設定，不讀這一份。
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Menu;

defined( 'ABSPATH' ) || exit;

final class YSSuggestedOrder {

	/**
	 * 店家的選擇：不存在＝自動（什麼站會用見 applies()）、on＝要用、off＝不用。
	 * 獨立一個 option，不放在選單設定的 defaults：主選單分頁存檔會整個換掉 defaults。
	 */
	public const OPTION = 'ys_admin_menu_suggested_order';

	/** 兩套建議排序：有 YS CART 的站、沒有 YS CART 的站。 */
	public const YS_CART     = 'ys_cart';
	public const WOOCOMMERCE = 'woocommerce';

	/**
	 * 選單設定裡的記號（wp_native 底下）：這個站自己的順序是從哪一套建議排序存下來的。
	 *
	 * 名稱與「不留別的外掛的分隔線」都不寫進設定；存了順序之後照這個記號繼續算，按「儲存設定」的前後左側選單才會一樣。沒有這個記號的站
	 * （1.14.0 之前就存過順序的、從原本的順序存的）名稱與分隔線照舊。還原成建議排序時一起拿掉。
	 */
	public const FROM = 'from_suggested';

	/** WordPress 核心的頂層檔名：代稱是這些檔案再帶參數的，跟著那個核心選單。 */
	private const CORE_FILES = [ 'index.php', 'edit.php', 'upload.php', 'link-manager.php', 'edit-comments.php', 'themes.php', 'site-editor.php', 'plugins.php', 'users.php', 'profile.php', 'tools.php', 'options-general.php' ];

	/** 只有賣東西的外掛才用的權限。 */
	private const SHOP_CAPS = [ 'manage_woocommerce', 'edit_others_shop_orders', 'view_woocommerce_reports', 'edit_products' ];

	/**
	 * 這個站現在用不用建議排序。店家沒選過時：有 YS CART 的站用；沒有 YS CART 的，有 WooCommerce、沒有別的原因（left_to()）才用。
	 *
	 * @param array<string, mixed> $config 真正存下的選單設定。
	 */
	public static function applies( array $config ): bool {
		if ( YSMenuRouter::has_saved_top_order( $config ) || '' !== self::blocked_by() ) {
			return false;
		}
		// v1.15.0：這個選項一律自動載入，不在那一份裡就是沒選過，不另外查（每個後台頁面都會來這裡）。被別的工具改成不自動載入的，見 YSSuggestedOrderChoice::source()。
		$choice = function_exists( 'wp_load_alloptions' ) && ! array_key_exists( self::OPTION, (array) wp_load_alloptions() ) ? false : get_option( self::OPTION );
		if ( 'on' === $choice || 'off' === $choice ) {
			return 'on' === $choice;
		}
		return self::YS_CART === self::set() || ( class_exists( 'WooCommerce', false ) && '' === self::left_to() );
	}

	/** 這個站用哪一套。 */
	public static function set(): string {
		return defined( 'YS_ECOMMERCE_VERSION' ) ? self::YS_CART : self::WOOCOMMERCE;
	}

	/**
	 * 這個站自己的順序是從哪一套建議排序存下來的（FROM）；不是就是空字串。
	 *
	 * @param array<string, mixed> $config
	 */
	public static function fixed_set( array $config ): string {
		$from = $config['wp_native'][ self::FROM ] ?? null;
		return in_array( $from, [ self::YS_CART, self::WOOCOMMERCE ], true ) && YSMenuRouter::has_saved_top_order( $config ) ? $from : '';
	}

	/**
	 * 沒有 YS CART 的站，不自動換成建議排序的原因；沒有就是空字串。只是不自動換，店家自己按「套用建議排序」照樣可以。
	 *   - admin-site-enhancements：店家用 Admin Site Enhancements 的選單整理排過左側選單。它用 menu_order 排，先後存在 custom_menu_order。
	 *     開了那個功能、還沒動過先後的不算。
	 *   - site-language：網站語言不是繁體中文，分組標籤只有中文。
	 */
	public static function left_to(): string {
		if ( self::YS_CART === self::set() ) {
			return '';
		}
		$on    = defined( 'ASENHA_VERSION' ) ? get_option( 'admin_site_enhancements' ) : [];
		$extra = is_array( $on ) && ! empty( $on['customize_admin_menu'] ) ? get_option( 'admin_site_enhancements_extra' ) : [];
		$order = is_array( $extra ) && is_array( $extra['admin_menu'] ?? null ) ? $extra['admin_menu']['custom_menu_order'] ?? '' : '';
		if ( is_string( $order ) && '' !== trim( $order ) ) {
			return 'admin-site-enhancements';
		}
		return YSSuggestedGroups::is_chinese_site() ? '' : 'site-language';
	}

	/**
	 * 這個站為什麼不能用建議排序；可以用時是空字串。
	 *   - old_cart：YS CART 3.0.0 以前的版本自己再排一次側欄，分組標籤會變成點得到的連結。
	 *   - other_editor：Admin Menu Editor 有自訂選單。它在本外掛之後換掉整份選單，不認得的分組標籤會變成多出來的項目。
	 */
	public static function blocked_by(): string {
		if ( defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, '3', '<' ) ) {
			return 'old_cart';
		}
		return self::has_other_editor() ? 'other_editor' : '';
	}

	/**
	 * Admin Menu Editor 啟用中，而且有自訂選單。設定存在哪裡、是不是壓縮過，只有它自己知道，所以問它；問不到的當成有。
	 * 多站網路選了各站分開設定時，自訂選單在這個站自己的選項裡，它的 get_plugin_option() 讀的是整個網路共用的那一份。
	 */
	public static function has_other_editor(): bool {
		if ( ! class_exists( 'WPMenuEditor', false ) ) {
			return false;
		}
		$editor = $GLOBALS['wp_menu_editor'] ?? null;
		if ( ! $editor instanceof \WPMenuEditor || ! is_callable( [ $editor, 'get_plugin_option' ] ) ) {
			return true;
		}
		if ( is_multisite() && 'site' === $editor->get_plugin_option( 'menu_config_scope' ) ) {
			$saved = get_option( (string) $editor->option_name );
			return is_array( $saved ) && ! empty( $saved['custom_menu'] );
		}
		return ! empty( $editor->get_plugin_option( 'custom_menu' ) );
	}

	/**
	 * 分組、先後與名稱。格式見 YSSuggestedGroups。
	 *
	 * @param string|null $set 哪一套；null＝這個站現在用的那一套。
	 * @return array<int, array{title:string,items:array<int,string>,names?:array<string,string>}>
	 */
	public static function groups( ?string $set = null ): array {
		$set  ??= self::set();
		$groups = self::YS_CART === $set ? YSSuggestedGroups::ys_cart() : YSSuggestedGroups::woocommerce();

		/**
		 * 調整內建的建議排序：改標籤、換先後、增減分組、改名稱。格式見 YSSuggestedGroups。沒列到的選單放在 *other 的位置；
		 * 連 *other 都沒有時放在最後一組的最後面。
		 *
		 * @since 1.14.0
		 * @param array<int, array{title:string,items:array<int,string>,names?:array<string,string>}> $groups
		 * @param string $set 現在是哪一套：ys_cart（有 YS CART 的站）或 woocommerce（沒有 YS CART 的站）。
		 */
		$asked = apply_filters( 'ys_admin_menu_suggested_order', $groups, $set );
		$out   = [];
		foreach ( is_array( $asked ) ? $asked : [] as $group ) {
			if ( ! is_array( $group ) || ! is_array( $group['items'] ?? null ) ) {
				continue;
			}
			$names = [];
			foreach ( is_array( $group['names'] ?? null ) ? $group['names'] : [] as $slug => $name ) {
				$name = is_string( $name ) ? trim( wp_strip_all_tags( $name ) ) : '';
				if ( is_string( $slug ) && '' !== $name ) {
					$names[ $slug ] = $name;
				}
			}
			$out[] = [
				'title' => is_string( $group['title'] ?? null ) ? wp_strip_all_tags( $group['title'] ) : '',
				'items' => array_values( array_filter( $group['items'], 'is_string' ) ),
			] + ( [] === $names ? [] : [ 'names' => $names ] );
		}
		return [] === $out ? $groups : $out;
	}

	/**
	 * 這一套給每個頂層的名稱：$tops 的第幾個 => 名稱。沒有名稱、或名稱已經有人用了的不列（照原名）。
	 *
	 * 同一個名稱只用一次，照表的先後，先到先得：兩個 SEO 外掛都叫「SEO設定」時分不出來。店家取的名稱、沒有建議名稱的選單現在的名稱都算用掉了。
	 * 店家取過名稱的也列出來（清空之後會用的名稱），但不佔用，由呼叫的人跳過。「個人資料」是每個帳號自己的頁、自訂連結是店家自己取的，都照原樣。
	 *
	 * @param array<int, array<string, mixed>> $tops 同 rows()，另外帶 now（左側選單上實際的代稱）、name（現在的名稱）、own（名稱是店家取的）。
	 * @return array<int, string>
	 */
	public static function names( array $tops, string $set ): array {
		$table = []; // 代稱 => 名稱，照表的先後。
		foreach ( self::groups( $set ) as $group ) {
			$names = [];
			foreach ( $group['names'] ?? [] as $slug => $name ) {
				$names[ YSMenuRouter::slug_key( $slug ) ] = $name;
			}
			foreach ( array_map( [ YSMenuRouter::class, 'slug_key' ], $group['items'] ) as $key ) {
				if ( isset( $names[ $key ] ) ) {
					$table[ $key ] ??= $names[ $key ];
				}
			}
			$table += $names; // 名稱給了、但不在這一組的選單。
		}

		$who  = []; // 代稱 => 第幾個頂層。
		$used = []; // 已經有人用的名稱。
		foreach ( $tops as $i => $top ) {
			$key   = 'profile.php' === $top['now'] ? '' : self::listed( $top, $table, $set );
			$first = '' !== $key && ! isset( $who[ $key ] ); // 複製「全部文章」時代稱跟「文章」一樣，名稱是給「文章」的。
			if ( $first ) {
				$who[ $key ] = $i;
			}
			if ( ! $first || $top['own'] ) {
				$used[ $top['name'] ] = true;
			}
		}
		$out = [];
		foreach ( array_intersect_key( $table, $who ) as $key => $name ) {
			$top = $tops[ $who[ $key ] ];
			if ( ! isset( $used[ $name ] ) || ( $top['own'] && $name === $top['name'] ) ) {
				$out[ $who[ $key ] ] = $name;
			}
			if ( ! $top['own'] ) {
				$used[ $out[ $who[ $key ] ] ?? $top['name'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * 這次左側選單的頂層列（跟 wp_native.items 同一種樣子）：這次登記的每一個頂層都有順序值，加上分組標籤。
	 *
	 * 只列 $tops 與已存的列，不加站上沒有的選單：存過的選單就算「已知的選單」，加進來的話，之後才裝的外掛會繞過
	 * 「新出現的頂層選單先只給能使用本外掛的帳號看」。
	 *
	 * @param array<int|string, mixed> $stored 真正存下的 wp_native.items[]（沒有順序值：規則列、指定了位置的複製／移到主選單的項目）。
	 * @param array<int, string|array{slug:string,is?:string,cap?:string,parent?:string,link?:bool}> $tops 這次登記的頂層，由上到下。
	 *        slug＝列上用的代稱；is＝拿來分組的代稱（WordPress 換過代稱的，是原本那一個）；cap＝權限；parent＝複製／移到主選單的項目的
	 *        原父選單；link＝自訂連結。只有代稱時可以直接給字串。
	 * @param string|null $set 哪一套；null＝這個站現在用的那一套。
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $stored, array $tops, ?string $set = null ): array {
		$set  ??= self::set();
		$pinned = [];
		foreach ( $stored as $row ) {
			if ( self::is_pinned( $row ) ) {
				$pinned[ YSMenuRouter::slug_key( $row['slug'] ) ] = true;
			}
		}
		$list  = []; // 要排的頂層：鍵 => 那一項。
		$roots = []; // 可以讓複製／移到主選單的項目跟著的選單（用原本的代稱認）。
		foreach ( $tops as $top ) {
			$top = is_string( $top ) ? [ 'slug' => $top ] : $top;
			$key = YSMenuRouter::slug_key( (string) ( $top['slug'] ?? '' ) );
			if ( '' === $key || isset( $list[ $key ] ) || isset( $pinned[ $key ] ) ) {
				continue;
			}
			$top         += [ 'is' => $top['slug'], 'cap' => '', 'parent' => '', 'link' => false ];
			$list[ $key ] = $top;
			if ( '' === $top['parent'] ) {
				$roots[ YSMenuRouter::slug_key( $top['is'] ) ] = true;
			}
		}

		$groups = self::groups( $set );
		$seats  = self::seats( $groups );
		$taken  = []; // 第幾組 => 組內的位置 => 坐在那裡的選單。
		$behind = []; // 原父選單 => 跟在它後面的項目。
		foreach ( $list as $top ) {
			$parent = YSMenuRouter::slug_key( $top['parent'] );
			$listed = self::listed( $top, $seats, $set );
			// 沒有 YS CART 的那一套：表上有它自己的位置時照表（訂單、快取外掛常常是從別的選單底下移上來的），沒有的才接在原父選單後面。
			if ( '' !== $parent && isset( $roots[ $parent ] ) && ( self::YS_CART === $set || '' === $listed ) ) {
				$behind[ $parent ][] = $top['slug'];
				continue;
			}
			[ $group, $seat ]           = '' !== $listed ? $seats[ $listed ] : self::seat_of( $top, $seats );
			$taken[ $group ][ $seat ][] = $top;
		}

		$plan = [];
		$add  = static function ( array $row ) use ( &$plan ): void {
			$plan[] = $row + [ 'order' => ( count( $plan ) + 1 ) * 10 ];
		};
		foreach ( $groups as $g => $group ) {
			if ( empty( $taken[ $g ] ) ) {
				continue; // 這個站沒有這一組的選單。
			}
			if ( '' !== $group['title'] ) {
				$add( [ 'separator' => true, 'title' => $group['title'] ] );
			}
			ksort( $taken[ $g ] );
			foreach ( array_merge( ...$taken[ $g ] ) as $top ) {
				$add( [ 'slug' => $top['slug'] ] );
				foreach ( '' === $top['parent'] ? $behind[ YSMenuRouter::slug_key( $top['is'] ) ] ?? [] : [] as $slug ) {
					$add( [ 'slug' => $slug ] );
				}
			}
		}
		return self::lay( $stored, $plan );
	}

	/**
	 * 把已存的規則併到一份先後上：同一個選單只有一列（規則照已存的，順序值照 $plan）。指定了位置的列、$plan 裡沒有的規則列原樣接在最後。
	 * 已存的分組標籤不留：沒存過順序的站，左側選單本來就不出現它們。
	 *
	 * @param array<int|string, mixed>         $stored wp_native.items[]
	 * @param array<int, array<string, mixed>> $plan   由上到下：標籤 { separator, title, order } 或選單 { slug, order, … }。
	 * @return array<int, array<string, mixed>>
	 */
	public static function lay( array $stored, array $plan ): array {
		$rules = []; // 選單 => 只有規則的列。
		$rest  = [];
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['separator'] ) || ! is_string( $row['slug'] ?? null ) ) {
				continue;
			}
			if ( self::is_pinned( $row ) ) {
				$rest[ YSMenuRouter::slug_key( $row['slug'] ) ] ??= $row;
			} else {
				$rules[ YSMenuRouter::slug_key( $row['slug'] ) ] = $row;
			}
		}
		$out = [];
		foreach ( $plan as $row ) {
			if ( empty( $row['separator'] ) ) {
				$key = YSMenuRouter::slug_key( (string) $row['slug'] );
				if ( isset( $rest[ $key ] ) ) {
					continue; // 已經指定了位置。
				}
				$row = array_merge( $row, $rules[ $key ] ?? [], [ 'order' => $row['order'] ] );
				unset( $rules[ $key ] );
			}
			$out[] = $row;
		}
		return array_merge( $out, array_values( $rest ), array_values( $rules ) );
	}

	/**
	 * 指定了位置（after）的列：複製、移到主選單的項目，在「全部選單」分頁拖過的。
	 *
	 * @param mixed $row
	 */
	private static function is_pinned( $row ): bool {
		return is_array( $row ) && empty( $row['separator'] ) && is_string( $row['slug'] ?? null ) && is_string( $row['after'] ?? null );
	}

	/**
	 * 每個代稱（與 * 開頭的類別）坐在第幾組、組內第幾個位置。位置隔一個留給跟在它後面的（代稱是核心檔名再帶參數的）。
	 *
	 * @param array<int, array{title:string,items:array<int,string>}> $groups
	 * @return array<string, array{0:int,1:int}>
	 */
	private static function seats( array $groups ): array {
		$out = [];
		foreach ( $groups as $g => $group ) {
			foreach ( $group['items'] as $i => $item ) {
				$out[ YSMenuRouter::slug_key( $item ) ] ??= [ $g, $i * 2 ];
			}
		}
		$out['*other'] ??= [ count( $groups ) - 1, PHP_INT_MAX ];
		return $out;
	}

	/**
	 * 這個頂層是表上的哪一個代稱；表上沒有就是空字串。自訂連結不算。
	 *
	 * 沒有 YS CART 的那一套，移到主選單、複製到主選單的項目也認得：代稱是「./」加網址，或「某個檔案.php?page=外掛自己的代稱」。
	 *
	 * @param array<string, mixed> $top   rows() 的一項。
	 * @param array<string, mixed> $known 表上的代稱（slug_key()）=> 任何值。
	 */
	private static function listed( array $top, array $known, string $set ): string {
		$slug = YSMenuRouter::slug_key( wp_specialchars_decode( $top['is'] ) );
		if ( $top['link'] ) {
			return '';
		}
		if ( isset( $known[ $slug ] ) || self::YS_CART === $set ) {
			return isset( $known[ $slug ] ) ? $slug : '';
		}
		$slug = str_starts_with( $slug, './' ) ? substr( $slug, 2 ) : $slug;
		if ( ! isset( $known[ $slug ] ) && 1 === preg_match( '/^[a-z-]+\.php\?page=([^&]+)$/', $slug, $page ) ) {
			$slug = $page[1];
		}
		return isset( $known[ $slug ] ) ? $slug : '';
	}

	/**
	 * 一個頂層坐在哪裡（表上沒有它自己的位置時；listed()）。依序比對，中了就停。
	 *
	 * @param array{slug:string,is:string,cap:string,parent:string,link:bool} $top
	 * @param array<string, array{0:int,1:int}>                               $seats seats()。
	 * @return array{0:int,1:int}
	 */
	private static function seat_of( array $top, array $seats ): array {
		$slug = YSMenuRouter::slug_key( wp_specialchars_decode( $top['is'] ) );
		if ( $top['link'] ) {
			return $seats['*other'];
		}

		$kind = '';
		$type = '';
		if ( str_starts_with( $slug, 'ys-' ) && 1 === preg_match( '/-(?:guide|manual)$/', $slug ) ) {
			$kind = '*guide';
		} elseif ( str_starts_with( $slug, 'ys-ec-' ) ) {
			$kind = '*ys-ec';
		} elseif ( str_starts_with( $slug, 'edit.php?post_type=' ) ) {
			parse_str( substr( $slug, strlen( 'edit.php?' ) ), $query );
			$type = (string) $query['post_type'];
			$seat = $seats[ 'edit.php?post_type=' . $type ] ?? null;
			if ( null !== $seat ) {
				return [ $seat[0], $seat[1] + 1 ];
			}
		} elseif ( str_contains( $slug, '?' ) && in_array( strstr( $slug, '?', true ), self::CORE_FILES, true ) ) {
			$seat = $seats[ strstr( $slug, '?', true ) ] ?? null;
			if ( null !== $seat ) {
				return [ $seat[0], $seat[1] + 1 ];
			}
		}

		if ( '' !== $type ) {
			$object = get_post_type_object( $type );
			$kind   = 'product' === $type || str_starts_with( $type, 'shop_' ) ? '*shop' : ( null !== $object && ! $object->public ? '*hidden-types' : '*post-types' );
		} elseif ( '' === $kind && in_array( $top['cap'], self::SHOP_CAPS, true ) ) {
			$kind = '*shop';
		} elseif ( '' === $kind && str_starts_with( $slug, 'ys-' ) ) {
			$kind = '*ys';
		}
		return $seats[ $kind ] ?? $seats['*other'];
	}
}
