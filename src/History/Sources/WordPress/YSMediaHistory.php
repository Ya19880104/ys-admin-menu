<?php
/**
 * 媒體庫（v1.13.0）：上傳、改標題與說明、換掉或編輯圖片、刪除。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSMediaHistory {

	/** 這個請求剛上傳的：之後補寫的縮圖、說明都算同一次上傳。 @var array<int,bool> */
	private static array $fresh = [];

	/** 刪掉之前先記下檔名與用途，刪完就讀不到了。 @var array<int,array{file:string,context:string}> */
	private static array $files = [];

	/** @param mixed $id */
	public static function added( $id ): void {
		$id                 = (int) $id;
		self::$fresh[ $id ] = true;
		$post               = get_post( $id );
		// 更新外掛時上傳的壓縮檔、內容匯入時帶進來的檔案，另外有紀錄。
		if ( ! $post instanceof \WP_Post || in_array( get_post_meta( $id, '_wp_attachment_context', true ), [ 'upgrader', 'import' ], true ) ) {
			return;
		}
		YSCustomerPost::added( $post );
		self::tell( $post, 'media_added', [ 'args' => [ 'file' => self::file( $id ) ] ] );
	}

	/** @param mixed $id @param mixed $now @param mixed $before */
	public static function updated( $id, $now, $before ): void {
		if ( isset( self::$fresh[ (int) $id ] ) || ! $now instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		YSCustomerPost::updated( $now, $before );
		if ( $now->post_status !== $before->post_status && in_array( 'trash', [ $now->post_status, $before->post_status ], true ) ) {
			self::tell( $now, 'trash' === $now->post_status ? 'media_trashed' : 'media_restored', [ 'args' => [ 'file' => self::file( $now->ID ) ] ], $before );
			return;
		}
		$changes = [
			'post_title'   => [ $before->post_title, $now->post_title ],
			'post_excerpt' => [ $before->post_excerpt, $now->post_excerpt ],
			'post_content' => [ $before->post_content, $now->post_content ],
			'post_parent'  => [ YSReadable::post_title( (int) $before->post_parent ), YSReadable::post_title( (int) $now->post_parent ) ],
		];
		if ( '' !== $before->post_name ) {
			$changes['post_name'] = [ urldecode( $before->post_name ), urldecode( $now->post_name ) ];
		}
		self::tell( $now, 'media_updated', [ 'changes' => $changes ], $before );
	}

	/** @param mixed $id @param mixed $key @param mixed $value */
	public static function meta_added( $id, $key, $value ): void {
		self::meta( (int) $id, (string) $key, $value );
	}

	/** @param mixed $ignored @param mixed $id @param mixed $key @param mixed $value */
	public static function meta_updated( $ignored, $id, $key, $value ): void {
		self::meta( (int) $id, (string) $key, $value );
	}

	/** @param mixed $ignored @param mixed $id @param mixed $key */
	public static function meta_deleted( $ignored, $id, $key ): void {
		self::meta( (int) $id, (string) $key, '' );
	}

	/** 寫入之前：這時候讀到的還是原值。 @param mixed $value */
	private static function meta( int $id, string $key, $value ): void {
		if ( ! in_array( $key, [ '_wp_attachment_image_alt', '_wp_attached_file' ], true ) || ! is_string( $value ) || $id < 1 || isset( self::$fresh[ $id ] ) || isset( self::$files[ $id ] ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}
		$old = (string) get_post_meta( $id, $key, true );
		if ( '_wp_attachment_image_alt' === $key ) {
			self::tell( $post, 'media_updated', [ 'changes' => [ 'alt' => [ $old, $value ] ] ] );
			return;
		}
		$from = wp_basename( $old );
		$to   = wp_basename( $value );
		// 上傳後才產生的縮小版、轉正版（photo.jpg → photo-scaled.jpg）是程式做的。
		if ( '' === $from || '' === $to || preg_replace( '/-(scaled|rotated)(?=\.[^.]+$)/', '', $to ) === $from ) {
			return;
		}
		self::tell( $post, 'media_updated', [ 'changes' => [ 'file' => [ $from, $to ] ] ] );
	}

	/** 在媒體庫清單按「附加」「取消附加」。 @param mixed $action @param mixed $id @param mixed $parent */
	public static function attached( $action, $id, $parent ): void {
		$post = get_post( (int) $id );
		if ( $post instanceof \WP_Post ) {
			$title = YSReadable::post_title( (int) $parent );
			self::tell( $post, 'media_updated', [ 'changes' => [ 'post_parent' => 'attach' === $action ? [ '', $title ] : [ $title, '' ] ] ] );
		}
	}

	/** @param mixed $id */
	public static function delete_begin( $id ): void {
		$id                 = (int) $id;
		self::$files[ $id ] = [ 'file' => self::file( $id ), 'context' => (string) get_post_meta( $id, '_wp_attachment_context', true ) ];
		$post               = get_post( $id );
		if ( $post instanceof \WP_Post ) {
			YSCustomerPost::deleting( $post );
		}
	}

	/** 真的刪掉了（由 YSPostHistory::deleted() 轉過來）。 */
	public static function deleted( \WP_Post $post ): void {
		$known = self::$files[ $post->ID ] ?? [ 'file' => '', 'context' => '' ];
		unset( self::$files[ $post->ID ] );
		if ( 'upgrader' === $known['context'] ) {
			return; // 安裝外掛時暫存的壓縮檔，用完就刪。
		}
		self::tell( $post, 'media_deleted', [ 'level' => 'notice', 'args' => [ 'file' => $known['file'] ] ] );
	}

	/** @param array<string,mixed> $more @param null|\WP_Post $before 改之前的樣子。 */
	private static function tell( \WP_Post $post, string $event, array $more, ?\WP_Post $before = null ): void {
		YSHistory::record(
			YSCustomerPost::clean(
				$post,
				$more + [
					'source'       => 'wordpress',
					'event'        => $event,
					'object_type'  => 'attachment',
					'object_id'    => $post->ID,
					'object_label' => '' !== $post->post_title ? $post->post_title : self::file( $post->ID ),
					'long'         => [ 'post_content', 'post_excerpt' ],
				],
				$before
			)
		);
	}

	private static function file( int $id ): string {
		return wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
	}
}
