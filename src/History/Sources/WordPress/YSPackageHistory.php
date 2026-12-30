<?php
/**
 * 外掛、佈景與 WordPress 本身（v1.13.0）：安裝、啟用、停用、更新（新舊版本）、刪除、更新失敗、自動更新的開關。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;

defined( 'ABSPATH' ) || exit;

final class YSPackageHistory {

	/** 正在安裝或更新的：開始時記下，有結果就拿掉；請求結束還在的就是失敗了（下載不到、解不開）。 @var array<string,array<string,mixed>> */
	private static array $running = [];

	/** 這個請求已經記過啟用、停用的外掛。 @var array<string,bool> */
	private static array $told = [];

	/** 啟用中的外掛原本有哪些。 @var null|string[] */
	private static ?array $active = null;

	/** 自動更新的名單原本有哪些。 @var array<string,string[]> */
	private static array $auto = [];

	/** 刪除之前先記下名稱與版本。 @var array<string,array{name:string,version:string}> */
	private static array $leaving = [];

	/** 這個請求換過佈景。 */
	private static bool $switched = false;

	public static function has_switched_theme(): bool {
		return self::$switched;
	}

	/* ---------- 啟用與停用 ---------- */

	/** @param mixed $file @param mixed $network */
	public static function activated( $file, $network = false ): void {
		self::$told[ (string) $file ] = true;
		self::tell_plugin( 'plugin_activated', (string) $file, 'info', $network ? [ 'network' => true ] : [], true );
	}

	/** @param mixed $file @param mixed $network */
	public static function deactivated( $file, $network = false ): void {
		self::$told[ (string) $file ] = true;
		self::tell_plugin( 'plugin_deactivated', (string) $file, 'notice', $network ? [ 'network' => true ] : [], true );
	}

	/**
	 * 啟用中的外掛名單被改（由 YSOptionHistory 轉過來）。
	 * 有些做法不會觸發啟用、停用的通知：安靜啟用、直接改這個設定、外掛檔案不見了被 WordPress 拿掉。結束時補上沒記到的。
	 *
	 * @param mixed $old
	 */
	public static function active_changing( $old ): void {
		if ( null === self::$active ) {
			self::$active = array_map( 'strval', array_values( (array) $old ) );
			YSDeferred::once( 'active_plugins', [ self::class, 'settle_active' ], true );
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function settle_active(): array {
		$old          = self::$active ?? [];
		self::$active = null;
		if ( self::is_reactivating() ) {
			return []; // 更新外掛時 WordPress 會先停用、換好檔案再啟用，不是使用者停用或啟用。
		}
		$new = array_map( 'strval', array_values( (array) get_option( 'active_plugins', [] ) ) );
		$out = [];
		foreach ( array_diff( $new, $old ) as $file ) {
			if ( ! isset( self::$told[ $file ] ) ) {
				$out[] = self::plugin_row( 'plugin_activated', $file, 'info', [] );
			}
		}
		foreach ( array_diff( $old, $new ) as $file ) {
			if ( isset( self::$told[ $file ] ) || isset( self::$told[ 'updated|' . $file ] ) || isset( self::$told[ 'deleted|' . $file ] ) ) {
				continue;
			}
			$missing = 0 !== validate_file( $file ) || ! is_file( WP_PLUGIN_DIR . '/' . $file );
			$out[]   = self::plugin_row( 'plugin_deactivated', $file, 'notice', $missing ? [ 'missing' => true ] : [] ) + ( $missing ? [ 'actor' => 'system' ] : [] );
		}
		return $out;
	}

	private static function is_reactivating(): bool {
		$action = $_REQUEST['action'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷是哪個步驟
		return 'update.php' === ( $GLOBALS['pagenow'] ?? '' ) && 'activate-plugin' === $action;
	}

	/* ---------- 刪除、換佈景 ---------- */

	/** @param mixed $file */
	public static function plugin_delete_begin( $file ): void {
		self::$leaving[ 'plugin|' . $file ] = YSReadable::plugin( (string) $file );
	}

	/** @param mixed $file @param mixed $done */
	public static function plugin_deleted( $file, $done ): void {
		$file                                   = (string) $file;
		self::$told[ 'deleted|' . $file ]       = true;
		if ( $done ) {
			self::deleted( 'plugin', $file );
		}
	}

	/** @param mixed $stylesheet */
	public static function theme_delete_begin( $stylesheet ): void {
		self::$leaving[ 'theme|' . $stylesheet ] = YSReadable::theme( (string) $stylesheet );
	}

	/** @param mixed $stylesheet @param mixed $done */
	public static function theme_deleted( $stylesheet, $done ): void {
		if ( $done ) {
			self::deleted( 'theme', (string) $stylesheet );
		}
	}

	private static function deleted( string $type, string $id ): void {
		$known = self::$leaving[ $type . '|' . $id ] ?? [ 'name' => $id, 'version' => '' ];
		YSHistory::record( self::row( $type . '_deleted', $type, $id, $known['name'], 'notice', [ 'version' => $known['version'] ] ) );
	}

	/** @param mixed $name @param mixed $new @param mixed $old */
	public static function theme_switched( $name, $new = null, $old = null ): void {
		self::$switched = true;
		$from           = $old instanceof \WP_Theme ? (string) $old->get( 'Name' ) : '';
		$to             = $new instanceof \WP_Theme ? (string) $new->get( 'Name' ) : (string) $name;
		$row            = self::row( 'theme_switched', 'theme', $new instanceof \WP_Theme ? $new->get_stylesheet() : '', $to, 'notice', [] );
		YSHistory::record( $row + [ 'changes' => [ 'theme' => [ $from, $to ] ], 'via' => true ] );
	}

	/* ---------- 安裝與更新 ---------- */

	/** 開始處理一個壓縮檔（filter，只看）。 @param mixed $options */
	public static function started( $options ): void {
		$extra = is_array( $options ) && is_array( $options['hook_extra'] ?? null ) ? $options['hook_extra'] : [];
		$what  = self::what( $extra );
		if ( null === $what ) {
			return; // 翻譯檔。
		}
		[ $type, $id ] = $what;
		$known         = '' === $id ? [ 'name' => '', 'version' => '' ] : ( 'plugin' === $type ? YSReadable::plugin( $id ) : YSReadable::theme( $id ) );
		self::$running[ $type . '|' . $id ] = [
			'type'    => $type,
			'id'      => $id,
			'name'    => $known['name'],
			'version' => $known['version'],
		];
		YSDeferred::once( 'packages', [ self::class, 'settle_packages' ] );
	}

	/** 解開了、還沒換掉舊的：安裝時這裡才知道是哪一個，順便看原本有沒有、是什麼版本。 @param mixed $source @param mixed $remote @param mixed $upgrader @param mixed $extra */
	public static function unpacked( $source, $remote, $upgrader, $extra = [] ): void {
		$what = self::what( is_array( $extra ) ? $extra : [] );
		if ( null === $what || '' !== $what[1] || ! is_string( $source ) || ! isset( self::$running[ $what[0] . '|' ] ) ) {
			return;
		}
		$folder = wp_basename( untrailingslashit( $source ) );
		$known  = [ 'name' => '', 'version' => '' ];
		if ( 'plugin' === $what[0] ) {
			$file = self::main_file( $folder );
			if ( '' !== $file ) {
				$known = YSReadable::plugin( $file );
			}
		} elseif ( wp_get_theme( $folder )->exists() ) {
			$known = YSReadable::theme( $folder );
		}
		self::$running[ $what[0] . '|' ] = [ 'folder' => $folder, 'version' => $known['version'], 'name' => $known['name'] ] + self::$running[ $what[0] . '|' ];
	}

	/** 一個壓縮檔處理完（filter，只看）。 @param mixed $result @param mixed $extra */
	public static function finished( $result, $extra = [] ): void {
		$what = self::what( is_array( $extra ) ? $extra : [] );
		if ( null === $what ) {
			return;
		}
		[ $type, $id ] = $what;
		$key           = $type . '|' . $id;
		$was           = self::$running[ $key ] ?? [ 'type' => $type, 'id' => $id, 'name' => '', 'version' => '' ];
		unset( self::$running[ $key ] );
		if ( is_wp_error( $result ) || ! $result ) {
			// 上傳的外掛已經有了：WordPress 接著會問要不要換掉，還不算失敗。
			if ( ! is_wp_error( $result ) || 'folder_exists' !== $result->get_error_code() ) {
				YSHistory::record( self::failed( $was, is_wp_error( $result ) ? $result->get_error_message() : '' ) );
			}
			return;
		}
		if ( '' === $id ) {
			$folder = is_array( $result ) ? (string) ( $result['destination_name'] ?? '' ) : '';
			$folder = '' !== $folder ? $folder : (string) ( $was['folder'] ?? '' );
			$id     = 'plugin' === $type ? self::main_file( $folder ) : $folder;
			if ( '' === $id ) {
				$id = $folder;
			}
		}
		if ( 'theme' === $type ) {
			wp_get_theme( $id )->cache_delete(); // 不然讀到的是換掉之前的版本。
		}
		$now   = 'plugin' === $type ? YSReadable::plugin( $id ) : YSReadable::theme( $id );
		$from  = (string) $was['version'];
		$event = '' === $from ? $type . '_installed' : $type . '_updated';
		self::$told[ 'updated|' . $id ] = true;
		$args = '' === $from ? [ 'to' => $now['version'] ] : [ 'from' => $from, 'to' => $now['version'] ];
		YSHistory::record( self::row( $event, $type, $id, $now['name'], 'info', $args ) + [ 'merge' => false ] );
	}

	/** 有開始、沒有結果的。 @return array<int,array<string,mixed>> */
	public static function settle_packages(): array {
		$out           = array_map( static fn( array $item ): array => self::failed( $item, '' ), array_values( self::$running ) );
		self::$running = [];
		return $out;
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	private static function failed( array $item, string $why ): array {
		$installing = '' === $item['id'];
		$name       = '' !== $item['name'] ? (string) $item['name'] : (string) ( $item['folder'] ?? '' );
		$args       = '' === $why ? [] : [ 'why' => wp_strip_all_tags( $why ) ];
		return self::row( $item['type'] . ( $installing ? '_install_failed' : '_update_failed' ), $item['type'], (string) $item['id'], $name, 'warning', $args ) + [ 'merge' => false ];
	}

	/** @param array<string,mixed> $extra @return null|array{0:string,1:string} [ plugin／theme, 是哪一個（安裝時還不知道，是空的） ]；null＝不是外掛也不是佈景。 */
	private static function what( array $extra ): ?array {
		foreach ( [ 'plugin', 'theme' ] as $type ) {
			if ( isset( $extra[ $type ] ) && is_string( $extra[ $type ] ) && '' !== $extra[ $type ] ) {
				return [ $type, $extra[ $type ] ];
			}
			if ( ( $extra['type'] ?? '' ) === $type ) {
				return [ $type, '' ];
			}
		}
		return null;
	}

	/** 這個資料夾裡的外掛主檔（資料夾／檔名）；沒有就空字串。 */
	private static function main_file( string $folder ): string {
		if ( '' === $folder || 0 !== validate_file( $folder ) ) {
			return '';
		}
		foreach ( (array) glob( WP_PLUGIN_DIR . '/' . $folder . '/*.php' ) as $path ) {
			$data = get_file_data( (string) $path, [ 'name' => 'Plugin Name' ] );
			if ( '' !== trim( $data['name'] ) ) {
				return $folder . '/' . wp_basename( (string) $path );
			}
		}
		return '';
	}

	/* ---------- WordPress 本身、自動更新 ---------- */

	/** @param mixed $version 新版本。這時候全域的 $wp_version 還是舊的。 */
	public static function core_updated( $version ): void {
		YSHistory::record( self::row( 'core_updated', 'core', '', 'WordPress', 'notice', [ 'from' => (string) ( $GLOBALS['wp_version'] ?? '' ), 'to' => (string) $version ] ) + [ 'merge' => false ] );
	}

	/** 自動更新的結果：成功的上面各自記了，這裡只補 WordPress 本身失敗。 @param mixed $results */
	public static function auto_updated( $results ): void {
		foreach ( is_array( $results ) ? (array) ( $results['core'] ?? [] ) : [] as $item ) {
			$result = is_object( $item ) ? ( $item->result ?? null ) : null;
			if ( is_wp_error( $result ) || false === $result ) {
				YSHistory::record( self::row( 'core_update_failed', 'core', '', 'WordPress', 'warning', is_wp_error( $result ) ? [ 'why' => $result->get_error_message() ] : [] ) );
			}
		}
	}

	/** 自動更新的名單被改（由 YSOptionHistory 轉過來）。 @param string $type plugin／theme。 @param mixed $old */
	public static function auto_changing( string $type, $old ): void {
		if ( ! isset( self::$auto[ $type ] ) ) {
			self::$auto[ $type ] = array_map( 'strval', array_values( (array) $old ) );
			YSDeferred::once(
				'auto|' . $type,
				static function () use ( $type ): array {
					return self::settle_auto( $type );
				}
			);
		}
	}

	/** @return array<int,array<string,mixed>> */
	private static function settle_auto( string $type ): array {
		$old = self::$auto[ $type ] ?? [];
		unset( self::$auto[ $type ] );
		$new = array_map( 'strval', array_values( (array) get_option( 'auto_update_' . $type . 's', [] ) ) );
		$out = [];
		foreach ( [ 'on' => array_diff( $new, $old ), 'off' => array_diff( $old, $new ) ] as $to => $list ) {
			foreach ( $list as $id ) {
				if ( 'off' === $to && isset( self::$told[ 'deleted|' . $id ] ) ) {
					continue;
				}
				$name  = 'plugin' === $type ? YSReadable::plugin( $id )['name'] : YSReadable::theme( $id )['name'];
				$out[] = self::row( $type . '_auto_update_' . $to, $type, $id, $name, 'info', [] );
			}
		}
		return $out;
	}

	/* ---------- 共用 ---------- */

	/** @param array<string,mixed> $args */
	private static function tell_plugin( string $event, string $file, string $level, array $args, bool $via ): void {
		YSHistory::record( self::plugin_row( $event, $file, $level, $args ) + [ 'via' => $via ] );
	}

	/** @param array<string,mixed> $args @return array<string,mixed> */
	private static function plugin_row( string $event, string $file, string $level, array $args ): array {
		return self::row( $event, 'plugin', $file, YSReadable::plugin( $file )['name'], $level, $args );
	}

	/** @param array<string,mixed> $args @return array<string,mixed> */
	private static function row( string $event, string $type, string $id, string $label, string $level, array $args ): array {
		return [
			'source'       => 'wordpress',
			'event'        => $event,
			'level'        => $level,
			'object_type'  => $type,
			'object_id'    => $id,
			'object_label' => $label,
			'args'         => $args,
			'people'       => 'none',
		];
	}
}
