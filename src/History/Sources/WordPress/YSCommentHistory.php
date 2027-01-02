<?php
/**
 * 留言（v1.13.0）：審核、修改、刪除、後台回覆。訪客自己留言不記，留言列表本來就看得到。
 *
 * 留言的人是顧客：名稱、Email、網址只記有沒有改，不存內容。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;

defined( 'ABSPATH' ) || exit;

final class YSCommentHistory {

	/** 真的是留言的類型。訂單備註、區塊註記、外掛拿留言表存的其他東西不算。 */
	private const TYPES = [ '', 'comment', 'review', 'pingback', 'trackback' ];

	/** 正在刪除的文章：連帶刪掉的留言不逐則記。 @var array<int,bool> */
	private static array $posts = [];

	/** 改之前的樣子。 @var array<int,array<string,string>> */
	private static array $old = [];

	/** 狀態已經寫在「修改留言」那一筆裡的。 @var array<int,bool> */
	private static array $told = [];

	/** 由 YSPostHistory 通知：這篇文章正在刪／刪完了。 */
	public static function post_deleting( int $id, bool $on ): void {
		if ( $on ) {
			self::$posts[ $id ] = true;
		} else {
			unset( self::$posts[ $id ] );
		}
	}

	/** 回覆的同時核准了那則留言。 */
	private static bool $approved = false;

	/** @param mixed $new @param mixed $old @param mixed $comment */
	public static function status_changed( $new, $old, $comment ): void {
		if ( ! self::tracks( $comment ) || 'delete' === $new ) {
			return;
		}
		if ( isset( self::$told[ (int) $comment->comment_ID ] ) ) {
			unset( self::$told[ (int) $comment->comment_ID ] );
			return;
		}
		$events = [
			'approved'   => 'comment_approved',
			'unapproved' => 'comment_unapproved',
			'spam'       => 'comment_spammed',
			'trash'      => 'comment_trashed',
		];
		$event = $events[ (string) $new ] ?? '';
		if ( 'comment_approved' === $event && 'replyto-comment' === YSHooks::ajax_action() ) {
			self::$approved = true; // 「核准並回覆」是按一次：併在回覆那一筆。
			return;
		}
		if ( in_array( $old, [ 'trash', 'spam' ], true ) && in_array( $new, [ 'approved', 'unapproved' ], true ) ) {
			$event = 'comment_restored';
		}
		if ( '' !== $event ) {
			self::tell( $comment, $event, [ 'changes' => [ 'comment_approved' => [ self::status_name( (string) $old ), self::status_name( (string) $new ) ] ] ] );
		}
	}

	/** @param mixed $data @param mixed $before */
	public static function before_update( $data, $before ): void {
		$id = is_array( $before ) ? (int) ( $before['comment_ID'] ?? 0 ) : 0;
		if ( $id > 0 && ! isset( self::$old[ $id ] ) ) {
			self::$old[ $id ] = array_map( 'strval', array_filter( $before, 'is_scalar' ) );
		}
	}

	/** @param mixed $id */
	public static function updated( $id ): void {
		$id      = (int) $id;
		$comment = get_comment( $id );
		$old     = self::$old[ $id ] ?? null;
		unset( self::$old[ $id ] );
		if ( null === $old || ! self::tracks( $comment ) ) {
			return;
		}
		$changes = [];
		$fields  = [];
		if ( wp_unslash( $old['comment_content'] ?? '' ) !== $comment->comment_content ) {
			if ( self::is_ours( $comment ) ) {
				$changes['comment_content'] = [ wp_unslash( $old['comment_content'] ?? '' ), $comment->comment_content ];
			} else {
				$fields[] = 'comment_content';
			}
		}
		if ( ( $old['comment_date'] ?? '' ) !== $comment->comment_date ) {
			$changes['comment_date'] = [ $old['comment_date'] ?? '', $comment->comment_date ];
		}
		foreach ( [ 'comment_author', 'comment_author_email', 'comment_author_url' ] as $field ) {
			if ( wp_unslash( $old[ $field ] ?? '' ) !== (string) $comment->$field ) {
				$fields[] = $field;
			}
		}
		if ( [] === $changes && [] === $fields ) {
			return; // 只改狀態：由 status_changed() 記成核准、待審……
		}
		if ( ( $old['comment_approved'] ?? '' ) !== (string) $comment->comment_approved ) {
			$changes['comment_approved'] = [ self::status_name( $old['comment_approved'] ?? '' ), self::status_name( (string) $comment->comment_approved ) ];
			self::$told[ $id ]           = true;
		}
		self::tell( $comment, 'comment_updated', [ 'changes' => $changes, 'fields' => $fields ] );
	}

	/** @param mixed $id @param mixed $comment */
	public static function deleted( $id, $comment = null ): void {
		if ( ! self::tracks( $comment ) ) {
			return;
		}
		if ( 'spam' === $comment->comment_approved ) {
			// 清空垃圾留言一次幾十則，合成一筆寫數量就好。
			YSHistory::record( [ 'source' => 'wordpress', 'event' => 'comment_spam_deleted', 'people' => 'none' ] );
			return;
		}
		self::tell( $comment, 'comment_deleted', [ 'level' => 'notice' ] );
	}

	/** 在後台按「回覆」。 @param mixed $id @param mixed $comment */
	public static function replied( $id, $comment = null ): void {
		if ( is_admin() && self::tracks( $comment ) && (int) $comment->user_id > 0 && (int) $comment->user_id === get_current_user_id() ) {
			self::tell( $comment, 'comment_replied', self::$approved ? [ 'args' => [ 'approved' => true ] ] : [] );
			self::$approved = false;
		}
	}

	/** @param mixed $comment */
	private static function tracks( $comment ): bool {
		if ( ! $comment instanceof \WP_Comment || isset( self::$posts[ (int) $comment->comment_post_ID ] ) ) {
			return false;
		}
		/**
		 * 這種留言要不要記進操作歷史。
		 *
		 * @param bool   $yes
		 * @param string $type 留言類型。
		 */
		return (bool) apply_filters( 'ys_admin_menu_history_comment_type', in_array( $comment->comment_type, self::TYPES, true ), $comment->comment_type );
	}

	/** 後台的人寫在公開內容底下的。顧客與訪客寫的只記有沒有改：裡面常有姓名、地址，店員改它常常就是為了拿掉那些。 */
	private static function is_ours( \WP_Comment $comment ): bool {
		$user = (int) $comment->user_id > 0 ? get_userdata( (int) $comment->user_id ) : false;
		$post = get_post( (int) $comment->comment_post_ID );
		return $user instanceof \WP_User && YSHistoryContext::is_staff( $user ) && ! ( $post instanceof \WP_Post && YSCustomerPost::is( $post ) );
	}

	private static function status_name( string $status ): string {
		$names = [
			'1'          => __( '已核准', 'ys-admin-menu' ),
			'approved'   => __( '已核准', 'ys-admin-menu' ),
			'0'          => __( '待審', 'ys-admin-menu' ),
			'unapproved' => __( '待審', 'ys-admin-menu' ),
			'spam'       => __( '垃圾留言', 'ys-admin-menu' ),
			'trash'      => __( '回收桶', 'ys-admin-menu' ),
		];
		return $names[ $status ] ?? $status;
	}

	/** @param array<string,mixed> $more */
	private static function tell( \WP_Comment $comment, string $event, array $more ): void {
		YSHistory::record(
			$more + [
				'source'       => 'wordpress',
				'event'        => $event,
				'object_type'  => 'comment',
				'object_id'    => (int) $comment->comment_ID,
				'object_label' => YSReadable::post_title( (int) $comment->comment_post_ID ),
				'long'         => [ 'comment_content' ],
				'people'       => 'customer',
			]
		);
	}
}
