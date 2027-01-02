<?php
/**
 * 顧客與訪客的資料（v1.13.0）：線上諮詢、預約、客服單、投稿。很多外掛把它存成一篇文章，標題就是姓名電話。
 * 這種不管之後是誰動的，都只記誰做了什麼、是哪一筆、改了哪些欄位；標題、內容、檔名不存。
 *
 * 怎麼認：網站上看不到的類型一律算。看得到的類型看是誰新增的，新增的當下在那一篇留一個記號；
 * 之後看作者會認錯：店員在後台一按儲存，WordPress 就把作者改成店員；店員離職後帳號改成顧客，他寫的文章看起來像顧客送的。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistoryContext;
use YangSheep\AdminMenu\History\YSHistoryDiff;
use YangSheep\AdminMenu\History\YSHistoryStore;

defined( 'ABSPATH' ) || exit;

final class YSCustomerPost {

	/** 記號：'1'＝訪客或顧客送的；'0'＝店家的。刪除外掛時一起清（uninstall.php）。 */
	public const META = '_ys_admin_menu_from_visitor';

	/** 只寫有沒有改的欄位。網址代稱是從標題來的。 */
	private const WORDS = [ 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_password', 'alt', 'file' ];

	/** 只有店家會新增的類型：標題照存，才知道改的是哪一個。匯入工具、進銷存新增的商品常常沒有作者，不要因此當成訪客送的。 */
	private const OURS = [ 'page', 'product', 'product_variation', 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' ];

	/** 這個請求裡已經知道的：true＝他們送的，false＝店家的。多站網路裡每個站的編號會重複，要連站一起記。 @var array<string,null|bool> */
	private static array $known = [];

	/** 這個請求裡當成店家新增的，還沒寫進資料庫：編號 => 類型。 @var array<string,string> */
	private static array $made = [];

	/** 剛新增的：是誰送的，這時候最清楚。店家的檔案不留記號，匯入的圖片可能很多。 */
	public static function added( \WP_Post $post ): void {
		self::$known[ self::key( $post ) ] = ! self::by_staff();
		$theirs                            = self::is( $post );
		if ( $theirs || 'attachment' !== $post->post_type ) {
			self::keep( $post, $theirs );
		}
		if ( ! $theirs && ! self::is_ours( $post->post_type ) ) {
			self::$made[ self::key( $post ) ] = $post->post_type;
		}
	}

	/**
	 * 寫進資料庫之前再看一次。店員複製訪客送的文章時，複製的外掛先新增、再把自訂欄位（連記號）一起搬過來，新增那一刻還看不出來。
	 *
	 * @param array<int,array<string,mixed>> $rows YSHistory 收下的。
	 * @return array<int,array<string,mixed>>
	 */
	public static function last_look( array $rows ): array {
		$at = [];
		foreach ( $rows as $i => $row ) {
			$key = $row['blog'] . '|' . $row['object_id'];
			if ( isset( self::$made[ $key ] ) && self::$made[ $key ] === $row['object_type'] ) {
				$at[ (int) $row['blog'] ][ (int) $row['object_id'] ][] = $i;
			}
		}
		foreach ( $at as $blog => $posts ) {
			$theirs = array_filter( array_keys( $posts ), static fn( int $id ): bool => true === ( self::$known[ $blog . '|' . $id ] ?? null ) );
			foreach ( array_unique( array_merge( $theirs, YSHistoryStore::posts_with( $blog, array_keys( $posts ), self::META, '1' ) ) ) as $id ) {
				self::$known[ $blog . '|' . $id ] = true;
				try {
					$post = get_current_blog_id() === $blog ? get_post( $id ) : null;
					if ( $post instanceof \WP_Post && ! self::is( $post ) ) {
						continue; // 網站自己說不是顧客資料
					}
				} catch ( \Throwable $e ) {
					unset( $e ); // 網站自己的程式壞了：當成是他們的，不要讓這個請求的紀錄整批不見
				}
				foreach ( $posts[ $id ] as $i ) {
					$rows[ $i ] = self::without_words( $rows[ $i ] );
				}
			}
			foreach ( $posts as $id => $places ) {
				unset( self::$made[ $blog . '|' . $id ] );
			}
		}
		return $rows;
	}

	/** 只留狀態的前後，其他改過的只寫欄位名稱。 @param array<string,mixed> $row @return array<string,mixed> */
	private static function without_words( array $row ): array {
		$status              = [ 'post_status' => true ];
		$changed             = array_filter( array_diff_key( $row['changes'], $status ), static fn( array $pair ): bool => null !== $pair[0] );
		$row['object_label'] = '';
		$row['fields']       = array_values( array_unique( array_merge( $row['fields'], array_map( 'strval', array_keys( $changed ) ) ) ) );
		$row['changes']      = array_intersect_key( $row['changes'], $status );
		$row['marks']        = array_diff_key( $row['marks'], array_flip( self::WORDS ) );
		$row['args']         = array_diff_key( $row['args'], array_flip( self::WORDS ) );
		return $row;
	}

	/** 改好了。沒有記號的，這一存之後看起來可能就不一樣（店員接手了、公開的改成草稿）：留下原本的答案。 */
	public static function updated( \WP_Post $post, \WP_Post $before ): void {
		$own    = ! self::by_staff() && (int) $before->post_author > 0 && get_current_user_id() === (int) $before->post_author;
		$theirs = $own || self::is( $before );
		if ( self::is( $post ) !== $theirs ) {
			self::keep( $post, $theirs );
		}
	}

	/** 要從回收桶救回來了：回來之後一律是草稿，看不出原本是公開的。 */
	public static function restoring( \WP_Post $post ): void {
		self::keep( $post, self::is( $post ) );
	}

	/** 要刪掉了：WordPress 會先刪掉記號，再通知那一篇刪掉了。 */
	public static function deleting( \WP_Post $post ): void {
		$key = self::key( $post );
		if ( isset( self::$made[ $key ] ) && [] !== YSHistoryStore::posts_with( get_current_blog_id(), [ $post->ID ], self::META, '1' ) ) {
			self::$known[ $key ] = true; // 剛複製好就刪掉：等到寫進資料庫的時候，記號已經不在了
		}
		self::$known[ $key ] = self::mark( $post ) ?? self::is_from_them( $post );
	}

	/** 這一篇的標題與內容是不是顧客或訪客的資料。 */
	public static function is( \WP_Post $post ): bool {
		if ( self::is_ours( $post->post_type ) ) {
			$theirs = false;
		} else {
			$theirs = self::is_hidden( $post->post_type ) || ( self::mark( $post ) ?? self::is_from_them( $post ) );
		}
		return self::ask( $post, $theirs );
	}

	/**
	 * 把要記的一筆換成可以存的樣子。
	 *
	 * @param array<string,mixed> $event  YSHistory::record() 要的事件。
	 * @param null|\WP_Post       $before 改之前的樣子。
	 * @return array<string,mixed>
	 */
	public static function clean( \WP_Post $post, array $event, ?\WP_Post $before = null ): array {
		$ours = self::is_ours( $post->post_type );
		// 沒有作者的，丟掉以後才看得出來不是公開的；店員一存檔，作者就變成店員。改之前、改之後有一個認得出來就算。
		$theirs = self::is( $post ) || ( null !== $before && self::is( $before ) );
		// 不是他們的，但這次是他們動的：改進去的字可能是他們打的，一樣不存。
		if ( ! $theirs && ( $ours || self::by_staff() || ! self::ask( $post, true ) ) ) {
			// 網站自己說不是顧客資料的：裡面的電話還是一起遮。
			return [ 'people' => $ours || ! self::is_hidden( $post->post_type ) ? 'staff' : 'customer' ] + $event;
		}
		$event['object_label'] = '';
		$changes               = (array) ( $event['changes'] ?? [] );
		$fields                = [];
		foreach ( self::WORDS as $field ) {
			$pair = $changes[ $field ] ?? null;
			unset( $changes[ $field ], $event['args'][ $field ] );
			if ( is_array( $pair ) && null !== $pair[0] && ! YSHistoryDiff::same( $pair[0], $pair[1] ) ) { // null：剛新增的，沒有改之前
				$fields[] = $field;
			}
		}
		if ( isset( $event['changes'] ) ) { // 沒有給前後值的（上傳、刪除）不要補空的，那會被當成沒有改到東西
			$event['changes'] = $changes;
			$event['fields']  = array_merge( $fields, (array) ( $event['fields'] ?? [] ) );
		}
		return [ 'people' => 'customer' ] + $event;
	}

	/** 讓網站自己的程式決定。 */
	private static function ask( \WP_Post $post, bool $theirs ): bool {
		/**
		 * 這一篇是不是顧客或訪客的資料。是的話，操作歷史只記編號與改了哪些欄位，不存標題與內容。
		 *
		 * @param bool     $theirs 預設：網站上看不到的文章類型，以及訪客與顧客送出的內容與檔案。
		 * @param \WP_Post $post
		 */
		return (bool) apply_filters( 'ys_admin_menu_history_customer_post', $theirs, $post );
	}

	/** 看類型就知道的不用留。 */
	private static function keep( \WP_Post $post, bool $theirs ): void {
		if ( ! self::is_ours( $post->post_type ) && ! self::is_hidden( $post->post_type ) ) {
			self::$known[ self::key( $post ) ] = $theirs;
			add_post_meta( $post->ID, self::META, $theirs ? '1' : '0', true );
		}
	}

	/** null＝沒有留記號，不知道。複製文章的外掛會連記號一起複製，那時候有兩個：有一個是他們的就算。 */
	private static function mark( \WP_Post $post ): ?bool {
		$key = self::key( $post );
		if ( ! isset( self::$known[ $key ] ) ) {
			$marks               = (array) get_post_meta( $post->ID, self::META );
			self::$known[ $key ] = [] === $marks ? null : in_array( '1', $marks, true );
		}
		return self::$known[ $key ];
	}

	private static function key( \WP_Post $post ): string {
		return get_current_blog_id() . '|' . $post->ID;
	}

	/** 沒有記號的（裝這個外掛之前就有的）：看作者。 */
	private static function is_from_them( \WP_Post $post ): bool {
		$author = (int) $post->post_author > 0 ? get_userdata( (int) $post->post_author ) : false;
		if ( $author instanceof \WP_User && YSHistoryContext::is_staff( $author, true ) ) {
			return false;
		}
		if ( 'attachment' !== $post->post_type ) {
			// 公開過的，跟匯入的文章、離職員工寫的文章分不出來：算店家的。
			return ! is_post_status_viewable( 'trash' === $post->post_status ? (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true ) : $post->post_status );
		}
		if ( $author instanceof \WP_User ) {
			return true;
		}
		// 沒有作者的檔案：匯入的圖會附加在商品或文章上，其他的當成訪客傳的。
		$parent = (int) $post->post_parent > 0 ? get_post( (int) $post->post_parent ) : null;
		return ! $parent instanceof \WP_Post || ( 'post' !== $parent->post_type && ! self::is_ours( $parent->post_type ) ) || self::is( $parent );
	}

	/** 上面列的，和 WordPress 自己的區塊、樣板、導覽（訪客打開網頁時它會自動建立，但不是訪客的東西）。 */
	private static function is_ours( string $type ): bool {
		$object = get_post_type_object( $type );
		return in_array( $type, self::OURS, true ) || ( $object && ! empty( $object->_builtin ) && ! $object->public );
	}

	/** 網站上看不到的類型：不管誰動都算他們的，店員也常拿來記客人的事。 */
	private static function is_hidden( string $type ): bool {
		return 'attachment' !== $type && ! is_post_type_viewable( $type );
	}

	/** 現在做事的是後台的人，或是排程、命令列。 */
	private static function by_staff(): bool {
		return YSHistoryContext::is_background() || YSHistoryContext::is_cli() || YSHistoryContext::is_staff( wp_get_current_user(), true );
	}
}
