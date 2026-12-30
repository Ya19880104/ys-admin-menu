<?php
/**
 * 匯出、匯入與個人資料請求（v1.13.0）。匯出是少數「沒有改東西也要記」的：資料離開了網站。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSToolsHistory {

	/** 匯入中：已經新增幾篇。null＝沒有在匯入。 */
	private static ?int $imported = null;

	/** @param mixed $args */
	public static function exported( $args ): void {
		$what = is_array( $args ) && is_string( $args['content'] ?? null ) ? $args['content'] : 'all';
		$type = 'all' === $what ? null : get_post_type_object( $what );
		YSHistory::record(
			[
				'source' => 'wordpress',
				'event'  => 'content_exported',
				'level'  => 'notice',
				'args'   => [ 'content' => $type ? (string) $type->labels->name : ( 'all' === $what ? '' : $what ) ],
				'people' => 'none',
			]
		);
	}

	/** 用 WordPress 匯入工具匯入：一次可能幾千篇，只記一筆寫總數。 */
	public static function import_begin(): void {
		if ( null !== self::$imported ) {
			return;
		}
		YSDeferred::once( 'import', [ self::class, 'settle_import' ] );
		self::$imported = 0;
		YSDeferred::mute( true );
		YSHistory::pause();
	}

	/** @param mixed $id @param mixed $post @param mixed $update */
	public static function count_imported( $id, $post, $update ): void {
		if ( null !== self::$imported && ! $update && $post instanceof \WP_Post && 'revision' !== $post->post_type ) {
			++self::$imported;
		}
	}

	public static function import_end(): void {
		if ( null !== self::$imported ) {
			YSDeferred::mute( false );
			YSHistory::resume();
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle_import(): array {
		$count          = self::$imported ?? 0;
		self::$imported = null;
		$done           = did_action( 'import_end' ) > 0;
		if ( ! $done ) { // 匯入到一半就斷了：前面進來的還在，照樣要寫出來。
			YSDeferred::mute( false );
			YSHistory::resume();
		}
		return [
			[
				'source' => 'wordpress',
				'event'  => 'content_imported',
				'level'  => 'notice',
				'args'   => [ 'items' => $count, 'finished' => $done ],
				'people' => 'none',
				'merge'  => false,
			],
		];
	}

	/** 個人資料的匯出或抹除請求：建立、本人確認。不寫 Email。 @param mixed $new @param mixed $old @param mixed $post */
	public static function request_changed( $new, $old, $post ): void {
		if ( ! $post instanceof \WP_Post || 'user_request' !== $post->post_type || $new === $old ) {
			return;
		}
		if ( 'new' === $old ) {
			self::request( 'privacy_requested', $post );
		} elseif ( 'request-confirmed' === $new ) {
			self::request( 'privacy_confirmed', $post );
		}
	}

	/** @param mixed $path @param mixed $url @param mixed $html @param mixed $id */
	public static function personal_data_exported( $path, $url, $html, $id ): void {
		$post = get_post( (int) $id );
		if ( $post instanceof \WP_Post ) {
			self::request( 'privacy_exported', $post );
		}
	}

	/** @param mixed $id */
	public static function personal_data_erased( $id ): void {
		$post = get_post( (int) $id );
		if ( $post instanceof \WP_Post ) {
			self::request( 'privacy_erased', $post );
		}
	}

	private static function request( string $event, \WP_Post $post ): void {
		YSHistory::record(
			[
				'source'       => 'wordpress',
				'event'        => $event,
				'level'        => 'notice',
				'object_type'  => 'user_request',
				'object_id'    => $post->ID,
				/* translators: %d: request ID */
				'object_label' => sprintf( __( '請求 #%d', 'ys-admin-menu' ), $post->ID ),
				'args'         => [ 'kind' => 'remove_personal_data' === $post->post_name ? 'erase' : 'export' ],
				'people'       => 'customer',
			]
		);
	}
}
