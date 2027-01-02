<?php
/**
 * 文章、頁面與其他內容（v1.13.0）。
 *
 * 一次儲存只記一筆：WordPress 存一篇文章會分好幾步（文章本身、分類、自訂欄位、置頂），外掛常在途中再存一次，
 * 區塊編輯器還會多送一個請求存自訂欄位。所以先記下動手之前的樣子，全部做完再跟現在比。
 *
 * 自動儲存不記。但草稿的自動儲存會直接改掉文章本身，按下儲存時就看不出改了什麼，
 * 所以第一次自動儲存時把原本的樣子留著，等真的按下儲存再拿出來比。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;
use YangSheep\AdminMenu\History\YSHistoryDiff;

defined( 'ABSPATH' ) || exit;

final class YSPostHistory {

	/** 不記的類型：程式自己用的，或另外有來源在記的（商品、訂單、優惠券、選單項目）。 */
	private const SKIP = [
		'revision',
		'attachment',
		'nav_menu_item',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'scheduled-action',
		'product',
		'product_variation',
		'shop_order',
		'shop_order_refund',
		'shop_order_placehold',
		'shop_coupon',
		'shop_subscription',
		'shop_webhook',
	];

	/** 沒有自己的後台頁，但是使用者會改的：全站樣式、附加的 CSS。 */
	private const ALSO = [ 'wp_global_styles', 'custom_css' ];

	/** 程式自己寫的自訂欄位。結尾是 * 的比開頭。 */
	private const META_SKIP = [
		'_edit_lock',
		'_edit_last',
		'_encloseme',
		'_pingme',
		'_wp_old_*',
		'_wp_trash_*',
		'_wp_desired_post_slug',
		'_wp_suggested_privacy_policy_content',
		'_oembed_*',
		'_elementor_css',
		'_elementor_version',
		'_elementor_pro_version',
		'_elementor_controls_usage',
		'_elementor_page_assets',
		'_elementor_element_cache',
		'_elementor_screenshot*',
		'rank_math_seo_score',
		'rank_math_internal_links_processed',
		'rank_math_analytic_*',
		'_yoast_wpseo_linkdex',
		'_yoast_wpseo_content_score',
		'_yoast_wpseo_inclusive_language_score',
		'_yoast_wpseo_estimated-reading-time-minutes',
		'_yoast_wpseo_wordproof_timestamp',
		'_yoast_indexnow_last_ping',
		'_aioseo_*',
		'_uag_*',
		'_gspb_post_css',
		'_et_pb_*_modules_count',
		YSCustomerPost::META,
	];

	/** 自動儲存前的樣子留幾天。 */
	private const KEEP = 604800;

	/** @var array<string,bool> */
	private static array $types = [];

	/** 正在存的：fresh＝這次才新增；post＝動手之前的樣子。 @var array<int,array{fresh:bool,post:?\WP_Post}> */
	private static array $open = [];

	/** 這個請求已經記過的。 @var array<int,string> */
	private static array $said = [];

	/** 分類的變動。 @var array<int,array<string,array{added:array<int,int>,removed:array<int,int>}>> */
	private static array $terms = [];

	/** 置頂的變動。 @var array<int,array{0:bool,1:bool}> */
	private static array $sticky = [];

	/** @var array<int,bool> */
	private static array $deleting = [];

	private static bool $term_deleting = false;

	/** 這種類型要不要記。 */
	public static function tracks( string $type ): bool {
		if ( ! isset( self::$types[ $type ] ) ) {
			$object = get_post_type_object( $type );
			$yes    = ! in_array( $type, self::SKIP, true )
				&& ( in_array( $type, self::ALSO, true ) || ( $object && ( $object->public || $object->show_ui ) ) );
			/**
			 * 這種內容要不要記進操作歷史。
			 *
			 * @param bool   $yes  預設：公開的、或有後台頁的才記。
			 * @param string $type 文章類型。
			 */
			self::$types[ $type ] = (bool) apply_filters( 'ys_admin_menu_history_post_type', $yes, $type );
		}
		return self::$types[ $type ];
	}

	/** 是不是正在存某一篇文章。 */
	public static function is_saving(): bool {
		return [] !== self::$open;
	}

	/** @param mixed $id */
	public static function before_update( $id ): void {
		$id = (int) $id;
		if ( isset( self::$open[ $id ] ) ) {
			return; // 存檔途中外掛又存一次：以最早的樣子為準。
		}
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && self::tracks( $post->post_type ) ) {
			self::$open[ $id ] = [ 'fresh' => 'auto-draft' === $post->post_status, 'post' => $post ];
		}
	}

	/** 剛新增的那一刻：之後外掛在存檔途中再存，也算同一次新增。 @param mixed $new @param mixed $old @param mixed $post */
	public static function inserted( $new, $old, $post ): void {
		if ( 'new' === $old && $post instanceof \WP_Post && ! isset( self::$open[ $post->ID ] ) && self::tracks( $post->post_type ) ) {
			self::$open[ $post->ID ] = [ 'fresh' => true, 'post' => null ];
		}
	}

	/** @param mixed $id @param mixed $post @param mixed $update @param mixed $before */
	public static function saved( $id, $post, $update, $before = null ): void {
		$id  = (int) $id;
		$now = get_post( $id ); // 傳進來的那一份可能是分類、自訂欄位寫入之前的。
		if ( ! $now instanceof \WP_Post || ! self::tracks( $now->post_type ) ) {
			return;
		}
		$open = self::$open[ $id ] ?? [ 'fresh' => ! $update, 'post' => $before instanceof \WP_Post ? $before : null ];
		// 最外層做完了才收掉。比內容，不比是不是同一個物件：WordPress 每次都給新的一份。
		if ( ! $update || ( $before instanceof \WP_Post && $open['post'] instanceof \WP_Post && get_object_vars( $before ) == get_object_vars( $open['post'] ) ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
			unset( self::$open[ $id ] );
		}
		if ( 'auto-draft' === $now->post_status ) {
			self::forget( $id );
			return;
		}

		$fresh = $open['fresh'];
		$old   = $open['post'] instanceof \WP_Post ? self::snapshot( $open['post'] ) : [];
		if ( self::is_autosave() ) {
			self::keep_before_autosave( $id, $fresh, $old, self::snapshot( $now ) );
			self::forget( $id );
			return;
		}
		if ( [] !== $old && in_array( $old['post_status'], [ 'draft', 'auto-draft' ], true ) ) {
			$kept = self::take_before_autosave( $id );
			if ( null !== $kept ) {
				$fresh = $kept['fresh'];
				$old   = $kept['post'] + $old;
			}
		}
		if ( $fresh && YSHooks::is_just_viewing() && in_array( $now->post_type, [ 'wp_global_styles', 'wp_navigation' ], true ) ) {
			self::forget( $id ); // 打開網站編輯器時 WordPress 自己建的。
			return;
		}

		if ( $fresh ) {
			YSCustomerPost::added( $now );
		} elseif ( $open['post'] instanceof \WP_Post ) {
			YSCustomerPost::updated( $now, $open['post'] );
		}
		$event   = self::event_code( $fresh ? 'new' : $old['post_status'], $now->post_status, $fresh );
		$changes = [];
		$fields  = [];
		if ( $fresh && in_array( $now->post_type, self::ALSO, true ) ) {
			$event   = 'post_updated'; // 第一次改樣式時才建立這一篇，對使用者來說就是改了樣式。
			$changes = [ 'post_content' => [ '', $now->post_content ] ];
			self::forget( $id );
		} elseif ( $fresh ) {
			$changes = [
				'post_title'  => [ null, $now->post_title ],
				'post_status' => [ null, self::status_name( $now->post_status ) ],
			];
			self::forget( $id );
		} else {
			[ $changes, $fields ] = self::diff( $old, self::snapshot( $now ), $event );
		}
		self::tell( $now, $event, $changes, $fields, $open['post'] instanceof \WP_Post ? $open['post'] : null );
	}

	/**
	 * 記一筆（同一個請求裡同一篇只有一筆：之後的都併進去）。
	 *
	 * @param array<string,array{0:mixed,1:mixed}> $changes
	 * @param string[]                             $fields
	 */
	private static function tell( \WP_Post $post, string $event, array $changes, array $fields, ?\WP_Post $before ): void {
		$said = self::$said[ $post->ID ] ?? '';
		if ( '' !== $said && ( 'post_updated' === $event || ( 'post_published' === $event && 'post_created' === $said ) ) ) {
			$event = $said;
		}
		self::$said[ $post->ID ] = $event;
		if ( '' === $said ) {
			YSDeferred::once( 'posts', [ self::class, 'leftovers' ] );
		}
		$record = self::row( $post, $event, $changes + self::take_terms( $post->ID ) + self::take_sticky( $post->ID ), array_merge( $fields, self::take_meta( $post->ID ) ), $before );
		if ( self::is_second_request() ) {
			$record = [ 'chain' => $post->ID . '|' . ( $before->post_modified_gmt ?? '' ), 'follow' => true ] + $record;
		}
		YSHistory::record( $record );
	}

	/** 沒跟著存檔一起發生的：直接改分類、置頂，或存完之後外掛才補寫的欄位。 @return array<int,array<string,mixed>> */
	public static function leftovers(): array {
		$out = [];
		foreach ( array_keys( self::$said + self::$terms + self::$sticky ) as $id ) {
			$post   = get_post( (int) $id );
			$change = self::take_terms( (int) $id ) + self::take_sticky( (int) $id );
			$fields = self::take_meta( (int) $id );
			if ( [] === $change && [] === $fields ) {
				continue;
			}
			if ( $post instanceof \WP_Post && ! in_array( $post->post_status, [ 'auto-draft', 'inherit' ], true ) && self::tracks( $post->post_type ) ) {
				$out[] = self::row( $post, self::$said[ $id ] ?? 'post_updated', $change, $fields );
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $changes @param string[] $fields @return array<string,mixed> */
	private static function row( \WP_Post $post, string $event, array $changes, array $fields, ?\WP_Post $before = null ): array {
		return YSCustomerPost::clean(
			$post,
			[
				'source'       => 'wordpress',
				'event'        => $event,
				'object_type'  => $post->post_type,
				'object_id'    => $post->ID,
				'object_label' => self::title( $post ),
				'changes'      => $changes,
				'fields'       => $fields,
				'long'         => [ 'post_content', 'post_excerpt' ],
				'merge'        => 'post|' . $post->ID,
				'chain'        => $post->ID . '|' . $post->post_modified_gmt,
			],
			$before
		);
	}

	/* ---------- 自訂欄位、分類、置頂 ---------- */

	/** @param mixed $id @param mixed $key */
	public static function meta_added( $id, $key ): void {
		self::meta_changed( 0, $id, $key );
	}

	/** @param mixed $ignored @param mixed $id @param mixed $key */
	public static function meta_changed( $ignored, $id, $key ): void {
		$id  = (int) $id;
		$key = (string) $key;
		if ( $id < 1 || self::skips_meta( $key ) ) {
			return;
		}
		if ( ! isset( self::$open[ $id ] ) && ! isset( self::$said[ $id ] ) && ! YSHooks::is_editing() ) {
			return;
		}
		if ( self::tracks( (string) get_post_type( $id ) ) ) {
			YSMetaWatch::note( 'post', $id, $key );
			// 自訂欄位區塊的「新增」「更新」「刪除」按鈕當下就存，沒有跟著存文章。
			if ( in_array( YSHooks::ajax_action(), [ 'add-meta', 'delete-meta' ], true ) && ! isset( self::$said[ $id ] ) ) {
				self::$said[ $id ] = 'post_updated';
				YSDeferred::once( 'posts', [ self::class, 'leftovers' ] );
			}
		}
	}

	private static function skips_meta( string $key ): bool {
		foreach ( self::META_SKIP as $skip ) {
			if ( $key === $skip || ( str_contains( $skip, '*' ) && fnmatch( $skip, $key ) ) ) {
				return true;
			}
		}
		/**
		 * 這個自訂欄位要不要略過（程式自己寫的、跟使用者的修改無關）。
		 *
		 * @param bool   $skip
		 * @param string $key 自訂欄位名稱。
		 */
		return (bool) apply_filters( 'ys_admin_menu_history_skip_post_meta', false, $key );
	}

	/** @return string[] 只給名稱，內容不存。 */
	private static function take_meta( int $id ): array {
		return array_map( 'strval', array_keys( YSMetaWatch::take( 'post', $id ) ) );
	}

	/** @param mixed $id @param mixed $tt_id @param mixed $taxonomy */
	public static function term_added( $id, $tt_id, $taxonomy ): void {
		self::term_changed( (int) $id, [ (int) $tt_id ], (string) $taxonomy, 'added', 'removed' );
	}

	/** @param mixed $id @param mixed $tt_ids @param mixed $taxonomy */
	public static function terms_removed( $id, $tt_ids, $taxonomy ): void {
		self::term_changed( (int) $id, array_map( 'intval', (array) $tt_ids ), (string) $taxonomy, 'removed', 'added' );
	}

	/** @param int[] $tt_ids */
	private static function term_changed( int $id, array $tt_ids, string $taxonomy, string $to, string $undo ): void {
		if ( self::$term_deleting || isset( self::$deleting[ $id ] ) || ! YSTermHistory::tracks( $taxonomy ) ) {
			return;
		}
		$type = (string) get_post_type( $id );
		if ( ! is_object_in_taxonomy( $type, $taxonomy ) || ! self::tracks( $type ) ) {
			return;
		}
		$moved = self::$terms[ $id ][ $taxonomy ] ?? [ 'added' => [], 'removed' => [] ];
		foreach ( $tt_ids as $tt_id ) {
			if ( isset( $moved[ $undo ][ $tt_id ] ) ) {
				unset( $moved[ $undo ][ $tt_id ] ); // 拿掉又加回來，等於沒動。
			} else {
				$moved[ $to ][ $tt_id ] = $tt_id;
			}
		}
		self::$terms[ $id ][ $taxonomy ] = $moved;
		YSDeferred::once( 'posts', [ self::class, 'leftovers' ] );
	}

	public static function term_delete_begin(): void {
		self::$term_deleting = true; // 刪掉一個分類，用到它的文章會全部換成預設分類，不算逐篇修改。
	}

	public static function term_delete_end(): void {
		self::$term_deleting = false;
	}

	/** @return array<string,array{0:string,1:string}> */
	private static function take_terms( int $id ): array {
		$out = [];
		foreach ( self::$terms[ $id ] ?? [] as $taxonomy => $moved ) {
			if ( [] === $moved['added'] && [] === $moved['removed'] ) {
				continue;
			}
			$now   = get_the_terms( $id, $taxonomy );
			$names = [];
			foreach ( is_array( $now ) ? $now : [] as $term ) {
				$names[ (int) $term->term_taxonomy_id ] = (string) $term->name;
			}
			$before = array_diff_key( $names, $moved['added'] );
			foreach ( $moved['removed'] as $tt_id ) {
				$term = get_term_by( 'term_taxonomy_id', $tt_id );
				if ( $term instanceof \WP_Term ) {
					$before[ $tt_id ] = (string) $term->name;
				}
			}
			$out[ 'tax:' . $taxonomy ] = [ implode( '、', $before ), implode( '、', $names ) ];
		}
		unset( self::$terms[ $id ] );
		return $out;
	}

	/** @param mixed $id */
	public static function stuck( $id ): void {
		self::pin( (int) $id, true );
	}

	/** @param mixed $id */
	public static function unstuck( $id ): void {
		self::pin( (int) $id, false );
	}

	private static function pin( int $id, bool $on ): void {
		if ( ! isset( self::$deleting[ $id ] ) ) {
			self::$sticky[ $id ] = [ self::$sticky[ $id ][0] ?? ! $on, $on ];
			YSDeferred::once( 'posts', [ self::class, 'leftovers' ] );
		}
	}

	/** @return array<string,array{0:string,1:string}> */
	private static function take_sticky( int $id ): array {
		$pin = self::$sticky[ $id ] ?? null;
		unset( self::$sticky[ $id ] );
		return null === $pin || $pin[0] === $pin[1] ? [] : [ 'sticky' => [ YSReadable::yes_no( $pin[0] ), YSReadable::yes_no( $pin[1] ) ] ];
	}

	private static function forget( int $id ): void {
		YSMetaWatch::take( 'post', $id );
		unset( self::$terms[ $id ], self::$sticky[ $id ] );
	}

	/* ---------- 從回收桶救回來、刪除、還原版本 ---------- */

	/** @param mixed $id */
	public static function restore_begin( $id ): void {
		$post = get_post( (int) $id );
		if ( $post instanceof \WP_Post && self::tracks( $post->post_type ) ) {
			YSCustomerPost::restoring( $post );
		}
	}

	/** @param mixed $id @param mixed $post */
	public static function delete_begin( $id, $post = null ): void {
		self::$deleting[ (int) $id ] = true;
		if ( $post instanceof \WP_Post && 'nav_menu_item' !== $post->post_type ) {
			YSCommentHistory::post_deleting( (int) $id, true );
			if ( self::tracks( $post->post_type ) ) {
				YSCustomerPost::deleting( $post );
			}
		}
	}

	/** @param mixed $id @param mixed $post */
	public static function deleted( $id, $post = null ): void {
		$id = (int) $id;
		YSCommentHistory::post_deleting( $id, false );
		unset( self::$deleting[ $id ], self::$open[ $id ], self::$said[ $id ] );
		self::forget( $id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'attachment' === $post->post_type ) {
			YSMediaHistory::deleted( $post );
			return;
		}
		if ( 'auto-draft' === $post->post_status || ! self::tracks( $post->post_type ) ) {
			return;
		}
		delete_transient( self::kept_name( $id ) );
		$row = self::row( $post, 'post_deleted', [], [] );
		unset( $row['changes'], $row['fields'] );
		YSHistory::record( $row + [ 'level' => 'notice' ] );
	}

	/** 還原成舊版本：內容的差異已經記了，補上是哪一版。 @param mixed $id @param mixed $revision_id */
	public static function revision_restored( $id, $revision_id ): void {
		$post     = get_post( (int) $id );
		$revision = get_post( (int) $revision_id );
		if ( ! $post instanceof \WP_Post || ! $revision instanceof \WP_Post || ! isset( self::$said[ $post->ID ] ) ) {
			return;
		}
		$row = self::row( $post, self::$said[ $post->ID ], [], [] );
		unset( $row['changes'], $row['fields'] );
		YSHistory::record( $row + [ 'args' => [ 'revision' => $revision->post_modified ] ] );
	}

	/* ---------- 差異 ---------- */

	private static function event_code( string $from, string $to, bool $fresh ): string {
		if ( 'trash' === $to && 'trash' !== $from ) {
			return 'post_trashed';
		}
		if ( 'trash' === $from && 'trash' !== $to ) {
			return 'post_restored';
		}
		if ( 'publish' === $to && 'publish' !== $from ) {
			return 'post_published';
		}
		return $fresh ? 'post_created' : 'post_updated';
	}

	/** @return array<string,mixed> */
	private static function snapshot( \WP_Post $post ): array {
		return [
			'post_title'     => (string) $post->post_title,
			'post_content'   => (string) $post->post_content,
			'post_excerpt'   => (string) $post->post_excerpt,
			'post_status'    => (string) $post->post_status,
			'post_name'      => (string) $post->post_name,
			'post_author'    => (int) $post->post_author,
			'post_parent'    => (int) $post->post_parent,
			'menu_order'     => (int) $post->menu_order,
			'comment_status' => (string) $post->comment_status,
			'ping_status'    => (string) $post->ping_status,
			'post_password'  => (string) $post->post_password,
			'post_type'      => (string) $post->post_type,
			// 草稿沒有指定日期時，每次存檔都會跟著變，不算修改。
			'post_date'      => '0000-00-00 00:00:00' === $post->post_date_gmt ? '' : (string) $post->post_date,
		];
	}

	/**
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 * @return array{0:array<string,array{0:mixed,1:mixed}>,1:string[]} [ 前後值, 只給名稱的 ]
	 */
	private static function diff( array $old, array $new, string $event ): array {
		$changes = [];
		$fields  = [];
		foreach ( $new as $field => $value ) {
			$was = $old[ $field ] ?? '';
			if ( $was === $value ) {
				continue;
			}
			switch ( $field ) {
				case 'post_content':
				case 'post_excerpt':
					$pair = YSHistoryDiff::text( (string) $was, (string) $value );
					if ( 'wp_global_styles' === $new['post_type'] || ( $pair[0] === $pair[1] && '' !== $pair[0] ) ) {
						$fields[] = $field; // 變動在很後面、截短之後看不出來的，至少寫出這一欄變了。
					} else {
						$changes[ $field ] = $pair;
					}
					break;
				case 'post_name':
					// 第一次產生的網址代稱、移到回收桶時加上的字尾，都是自動的。
					if ( '' !== $was && ! in_array( $event, [ 'post_trashed', 'post_restored' ], true ) ) {
						$changes[ $field ] = [ urldecode( (string) $was ), urldecode( (string) $value ) ];
					}
					break;
				case 'post_date':
					if ( '' !== $was || 'future' === $new['post_status'] ) {
						$changes[ $field ] = [ $was, $value ];
					}
					break;
				case 'post_status':
					$changes[ $field ] = [ self::status_name( (string) $was ), self::status_name( (string) $value ) ];
					break;
				case 'post_author':
					$changes[ $field ] = [ self::author_name( (int) $was ), self::author_name( (int) $value ) ];
					break;
				case 'post_parent':
					$changes[ $field ] = [ YSReadable::post_title( (int) $was ), YSReadable::post_title( (int) $value ) ];
					break;
				case 'comment_status':
				case 'ping_status':
					$changes[ $field ] = [ YSReadable::on_off( 'open' === $was ), YSReadable::on_off( 'open' === $value ) ];
					break;
				default:
					$changes[ $field ] = [ $was, $value ];
			}
		}
		return [ $changes, $fields ];
	}

	private static function status_name( string $status ): string {
		$object = get_post_status_object( $status );
		return $object && is_string( $object->label ?? null ) && '' !== $object->label ? $object->label : $status;
	}

	/** 後台帳號寫帳號名稱；顧客只寫編號，很多站的會員帳號就是 Email 或電話。 */
	private static function author_name( int $id ): string {
		$user = $id > 0 ? get_userdata( $id ) : false;
		return $user instanceof \WP_User && YSHistoryContext::is_staff( $user ) ? (string) $user->user_login : ( $id > 0 ? '#' . $id : '' );
	}

	private static function title( \WP_Post $post ): string {
		if ( 'wp_global_styles' === $post->post_type || 'custom_css' === $post->post_type ) {
			return ''; // 標題是程式給的，不是人看的。
		}
		return (string) $post->post_title;
	}

	/* ---------- 自動儲存、區塊編輯器的第二個請求 ---------- */

	private static function is_autosave(): bool {
		return ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| ( is_admin() && 'dopreview' === ( $_POST['wp-preview'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 按預覽時 WordPress 會順便存草稿，不是使用者按儲存
	}

	/** 區塊編輯器存完文章後，舊式的自訂欄位區塊會再送一個請求。 */
	private static function is_second_request(): bool {
		return is_admin() && isset( $_GET['meta-box-loader'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷是不是第二個請求
	}

	private static function kept_name( int $id ): string {
		return 'ys_admin_menu_autosaved_' . $id;
	}

	/** @param array<string,mixed> $old @param array<string,mixed> $new */
	private static function keep_before_autosave( int $id, bool $fresh, array $old, array $new ): void {
		if ( [] === $old || $old === $new || false !== get_transient( self::kept_name( $id ) ) ) {
			return;
		}
		set_transient( self::kept_name( $id ), [ 'fresh' => $fresh, 'post' => $old ], self::KEEP );
	}

	/** @return null|array{fresh:bool,post:array<string,mixed>} */
	private static function take_before_autosave( int $id ): ?array {
		$kept = get_transient( self::kept_name( $id ) );
		if ( ! is_array( $kept ) || ! is_array( $kept['post'] ?? null ) ) {
			return null;
		}
		delete_transient( self::kept_name( $id ) );
		return [ 'fresh' => ! empty( $kept['fresh'] ), 'post' => $kept['post'] ];
	}
}
