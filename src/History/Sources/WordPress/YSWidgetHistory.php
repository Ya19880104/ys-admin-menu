<?php
/**
 * 小工具（v1.13.0）：一次儲存寫好幾個設定，合成一筆。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

defined( 'ABSPATH' ) || exit;

final class YSWidgetHistory {

	/** 各區塊原本放了什麼。 @var null|array<string,mixed> */
	private static ?array $sidebars = null;

	/** 各種小工具原本的設定。 @var array<string,array<mixed>> */
	private static array $widgets = [];

	/** @param mixed $old */
	public static function sidebars_changing( $old ): void {
		if ( null === self::$sidebars ) {
			self::$sidebars = is_array( $old ) ? $old : [];
			YSDeferred::once( 'widgets', [ self::class, 'settle' ] );
		}
	}

	/** @param mixed $old */
	public static function widget_changing( string $base, $old ): void {
		if ( ! isset( self::$widgets[ $base ] ) ) {
			self::$widgets[ $base ] = is_array( $old ) ? $old : [];
			YSDeferred::once( 'widgets', [ self::class, 'settle' ] );
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle(): array {
		$old            = self::$sidebars;
		$old_widgets    = self::$widgets;
		self::$sidebars = null;
		self::$widgets  = [];
		// 換佈景之後，WordPress 會自己重排小工具；外掛第一次載入時也會自己建立空的設定。
		if ( YSPackageHistory::has_switched_theme() || did_action( 'after_switch_theme' ) || YSHooks::is_just_viewing() ) {
			return [];
		}
		$new     = get_option( 'sidebars_widgets', [] );
		$new     = is_array( $new ) ? $new : [];
		$changes = [];
		if ( null !== $old ) {
			foreach ( array_keys( $old + $new ) as $sidebar ) {
				if ( in_array( $sidebar, [ 'array_version', 'wp_inactive_widgets' ], true ) ) {
					continue; // 新加的小工具會先放在「停用」再移到位置上，那一步不算；從位置上移走的，原本的位置看得出來。
				}
				$before = array_values( array_map( 'strval', (array) ( $old[ $sidebar ] ?? [] ) ) );
				$after  = array_values( array_map( 'strval', (array) ( $new[ $sidebar ] ?? [] ) ) );
				if ( $before !== $after ) {
					$changes[ 'sidebar:' . $sidebar ] = [ self::names( $before, $old_widgets ), self::names( $after, [] ) ];
				}
			}
		}
		$where = [];
		foreach ( $new as $sidebar => $list ) {
			foreach ( is_array( $list ) ? $list : [] as $id ) {
				$where[ (string) $id ] = (string) $sidebar;
			}
		}
		$fields = [];
		foreach ( $old_widgets as $base => $before ) {
			$after = get_option( 'widget_' . $base, [] );
			$after = is_array( $after ) ? $after : [];
			foreach ( $before as $number => $settings ) {
				// 新增與移除已經看得出來了，這裡只看原本就在、內容改了的。
				if ( is_numeric( $number ) && isset( $after[ $number ] ) && $settings != $after[ $number ] && isset( $where[ $base . '-' . $number ] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
					$fields[] = 'widget:' . self::name( $base . '-' . $number, [ $base => $after ] );
				}
			}
		}
		return [
			[
				'source'      => 'wordpress',
				'event'       => 'widgets_updated',
				'object_type' => 'widgets',
				'changes'     => $changes,
				'fields'      => array_values( array_unique( $fields ) ),
				'people'      => 'staff',
			],
		];
	}

	/** @param string[] $ids @param array<string,array<mixed>> $settings 已經被改掉的原值。 */
	private static function names( array $ids, array $settings ): string {
		$names = [];
		foreach ( $ids as $id ) {
			$names[] = self::name( $id, $settings );
		}
		return implode( '、', $names );
	}

	/** 小工具的名稱與標題，例如「文字（門市資訊）」。 @param array<string,array<mixed>> $settings */
	private static function name( string $id, array $settings ): string {
		global $wp_registered_widgets;
		$known = $wp_registered_widgets[ $id ]['name'] ?? '';
		if ( 1 !== preg_match( '/^(.+)-(\d+)$/', $id, $m ) ) {
			return is_string( $known ) && '' !== $known ? $known : $id;
		}
		$base = $m[1];
		if ( ! is_string( $known ) || '' === $known ) {
			$known = $base;
			foreach ( (array) ( $GLOBALS['wp_widget_factory']->widgets ?? [] ) as $widget ) {
				if ( $widget instanceof \WP_Widget && $widget->id_base === $base ) {
					$known = $widget->name;
					break;
				}
			}
		}
		$all   = $settings[ $base ] ?? get_option( 'widget_' . $base, [] );
		$one   = is_array( $all ) ? ( $all[ (int) $m[2] ] ?? [] ) : [];
		$title = is_array( $one ) && is_string( $one['title'] ?? null ) ? $one['title'] : '';
		if ( '' === $title && 'block' === $base && is_array( $one ) && is_string( $one['content'] ?? null ) ) {
			$text  = trim( wp_strip_all_tags( strip_shortcodes( $one['content'] ) ) );
			$title = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 20 ) : substr( $text, 0, 20 );
		}
		return '' === $title ? $known : $known . '（' . $title . '）';
	}
}
