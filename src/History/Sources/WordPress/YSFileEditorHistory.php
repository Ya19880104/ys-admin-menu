<?php
/**
 * 後台的外掛與佈景檔案編輯器（v1.13.0）：記檔名與行數變化，不存內容。
 *
 * WordPress 存檔後會自己打開網站檢查，壞了就把檔案還原，而且沒有「存好了」的通知，
 * 所以動手之前先記下檔案的樣子，請求結束時再看一次，真的不一樣才記。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

defined( 'ABSPATH' ) || exit;

final class YSFileEditorHistory {

	public static function begin(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- 只看是哪個檔案；能不能改由 WordPress 自己檢查，沒改成就不會記。
		$file   = isset( $_POST['file'] ) && is_string( $_POST['file'] ) ? wp_unslash( $_POST['file'] ) : '';
		$plugin = isset( $_POST['plugin'] ) && is_string( $_POST['plugin'] ) ? wp_unslash( $_POST['plugin'] ) : '';
		$theme  = isset( $_POST['theme'] ) && is_string( $_POST['theme'] ) ? wp_unslash( $_POST['theme'] ) : '';
		// phpcs:enable
		if ( '' === $file || 0 !== validate_file( $file ) ) {
			return;
		}
		if ( '' !== $plugin && 0 === validate_file( $plugin ) && current_user_can( 'edit_plugins' ) ) {
			$path = WP_PLUGIN_DIR . '/' . $file;
			$row  = [ 'object_type' => 'plugin', 'object_id' => $plugin, 'object_label' => YSReadable::plugin( $plugin )['name'] ];
		} elseif ( '' !== $theme && 0 === validate_file( $theme ) && current_user_can( 'edit_themes' ) ) {
			$path = wp_get_theme( $theme )->get_stylesheet_directory() . '/' . $file;
			$row  = [ 'object_type' => 'theme', 'object_id' => $theme, 'object_label' => YSReadable::theme( $theme )['name'] ];
		} else {
			return;
		}
		$before = self::look( $path );
		if ( null === $before ) {
			return;
		}
		YSDeferred::once(
			'file|' . $path,
			static function () use ( $path, $file, $row, $before ): array {
				$after = self::look( $path );
				if ( null === $after || $after['hash'] === $before['hash'] ) {
					return [];
				}
				return [
					$row + [
						'source' => 'wordpress',
						'event'  => 'file_edited',
						'level'  => 'warning',
						'args'   => [ 'file' => $file, 'from' => $before['lines'], 'to' => $after['lines'] ],
						'people' => 'none',
						'merge'  => false,
					],
				];
			}
		);
	}

	/** @return null|array{hash:string,lines:int} */
	private static function look( string $path ): ?array {
		clearstatcache( true, $path );
		$text = is_file( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本機檔案
		return is_string( $text ) ? [ 'hash' => md5( $text ), 'lines' => substr_count( $text, "\n" ) + 1 ] : null;
	}
}
