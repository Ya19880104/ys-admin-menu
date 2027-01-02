<?php
/**
 * v1.15.0：找出要接手的外掛檔、停用、啟用，並從資料庫讀回確認。
 *
 * 看實際載入的是哪個檔，不寫死資料夾名稱。免費版與 Pro 同時啟用時兩支都算，要一起停；認得的附加外掛也是。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\YSErrorLog;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverPlugins {

	/** 外掛檔頭的名稱 => 版本別。 */
	private const NAMES = [
		'hide-login'     => [ 'WPS Hide Login' => 'free' ],
		'menu-editor'    => [ 'Admin Menu Editor Pro' => 'pro', 'Admin Menu Editor' => 'free' ],
		'loginpress'     => [ 'LoginPress' => 'free' ],
		'simple-history' => [ 'Simple History' => 'free' ],
	];

	/** 載入後才有的常數：值是主檔或資料夾，用來認出正在作用的那一支。 */
	private const LOADED_FROM = [
		'hide-login'     => 'WPS_HIDE_LOGIN_DIR',
		'menu-editor'    => 'AME_ROOT_DIR',
		'loginpress'     => 'LOGINPRESS_DIR_PATH',
		'simple-history' => 'SIMPLE_HISTORY_PATH',
	];

	/** 要靠本體才能用的附加外掛：跟本體一起停、一起開。 */
	private const ADDONS = [
		'simple-history' => [
			'simple-history-premium/simple-history-premium.php',
			'simple-history-woocommerce/index.php',
			'simple-history-debug-and-monitor/index.php',
			'simple-history-extended-settings/index.php',
		],
	];

	/** 它們自己的後台頁（YSTakeoverMenu::target() 的 id）：停用後本來就會不見。 */
	private const PAGES = [
		'hide-login'     => '/^\?page=whl_settings$/',
		'loginpress'     => '/^\?page=(?:loginpress|abw$)/i',
		'simple-history' => '/^\?page=(?:simple_history_|general_settings_subtab_)/',
	];

	/** 這一頁是不是這幾個工作的外掛自己的頁。 @param string[] $jobs */
	public static function has_page( array $jobs, string $id ): bool {
		foreach ( array_intersect_key( self::PAGES, array_flip( $jobs ) ) as $pattern ) {
			if ( 1 === preg_match( $pattern, $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $job 工作代號。
	 * @return array{files:array<int,array{file:string,name:string,version:string,edition:string,active:bool,loaded:bool,mu:bool,addon:bool}>,loaded_dirs:string[]}
	 *   file：啟用清單裡的寫法。loaded：正在作用的那一支。mu：裝在 mu-plugins，停不了。addon：附加外掛。
	 *   loaded_dirs：正在跑的程式所在的夾（結尾沒有斜線）。先後照啟用清單，沒啟用的排在後面；附加外掛一律在本體後面，啟用時才找得到本體。
	 */
	public static function find( string $job ): array {
		self::need_api();
		$dir    = defined( self::LOADED_FROM[ $job ] ) ? self::real( (string) constant( self::LOADED_FROM[ $job ] ) ) : '';
		$active = array_values( (array) get_option( 'active_plugins', [] ) );
		$files  = [];
		foreach ( [ false => get_plugins(), true => get_mu_plugins() ] as $mu => $list ) {
			foreach ( $list as $file => $data ) {
				$edition = self::NAMES[ $job ][ $data['Name'] ?? '' ] ?? '';
				$home    = self::real( ( $mu ? WPMU_PLUGIN_DIR : WP_PLUGIN_DIR ) . '/' . ( '.' === dirname( $file ) ? $file : dirname( $file ) ) );
				$loaded  = '' !== $dir && $home === $dir;
				$addon   = ! $mu && in_array( $file, self::ADDONS[ $job ] ?? [], true );
				if ( '' === $edition && ! $loaded && ! $addon ) {
					continue;
				}
				$files[] = [
					'file'    => (string) $file,
					'name'    => (string) ( $data['Name'] ?? '' ),
					'version' => (string) ( $data['Version'] ?? '' ),
					'edition' => '' === $edition ? 'free' : $edition,
					'active'  => $mu || in_array( $file, $active, true ),
					'loaded'  => $loaded,
					'mu'      => (bool) $mu,
					'addon'   => $addon,
				];
			}
		}
		if ( '' !== $dir && [] === array_filter( array_column( $files, 'mu' ) ) && 0 === strpos( $dir . '/', self::real( WPMU_PLUGIN_DIR ) . '/' ) ) {
			// 放在 mu-plugins 的子資料夾、由另一個檔載入：WordPress 的清單看不到它。
			$files[] = [ 'file' => basename( $dir ), 'name' => YSTakeoverText::LABELS[ $job ], 'version' => '', 'edition' => 'free', 'active' => true, 'loaded' => true, 'mu' => true, 'addon' => false ];
		}
		$at = array_flip( $active );
		usort( $files, static fn( array $a, array $b ): int => [ $a['addon'], $at[ $a['file'] ] ?? PHP_INT_MAX ] <=> [ $b['addon'], $at[ $b['file'] ] ?? PHP_INT_MAX ] );
		return [ 'files' => $files, 'loaded_dirs' => '' === $dir ? [] : [ $dir ] ];
	}

	/**
	 * 檔頭寫明要靠它（Requires Plugins）、還在跑、又不會一起停的外掛。WordPress 自己也不讓人在這時候停用它。
	 *
	 * @return string[] 外掛名稱。
	 */
	public static function dependents( string $job ): array {
		$found = self::find( $job )['files'];
		$ours  = array_column( $found, 'file' );
		$names = array_map( 'dirname', array_column( array_filter( $found, static fn( array $file ): bool => $file['active'] && ! $file['addon'] ), 'file' ) );
		$out   = [];
		foreach ( get_plugins() as $file => $data ) {
			$needs = array_map( 'trim', explode( ',', (string) ( $data['RequiresPlugins'] ?? '' ) ) ); // WordPress 6.5 起才有。
			if ( ! in_array( $file, $ours, true ) && [] !== array_intersect( $needs, $names ) && is_plugin_active( $file ) ) {
				$out[] = (string) ( $data['Name'] ?? $file );
			}
		}
		return $out;
	}

	/**
	 * 一次停用全部，再從資料庫讀回。沒停成時啟用清單維持原樣。
	 *
	 * @param string[] $files
	 * @return array{ok:bool,code:string,still:string[]} code：off_failed（資料庫裡還在）、off_forced（資料庫裡沒有，但還是被當成啟用）。
	 */
	public static function deactivate( array $files ): array {
		self::need_api();
		$before = self::list_in_db();
		try {
			deactivate_plugins( $files ); // 一般的停用，不用靜默模式：它們自己的收尾要跑。
		} catch ( \Throwable $e ) {
			YSErrorLog::write( 'YS Admin Menu: ' . implode( ', ', $files ) . ' deactivation failed: ' . $e->getMessage() ); // 給工程師看為什麼停不了。
		}
		$still = self::active_in_db( $files );
		YSTakeoverState::forget( 'active_plugins' );
		$forced = array_values( array_intersect( $files, (array) get_option( 'active_plugins', [] ) ) );
		if ( [] === $still && [] === $forced ) {
			return [ 'ok' => true, 'code' => '', 'still' => [] ];
		}
		if ( self::list_in_db() !== $before ) {
			// 只停掉一部分、或別的程式硬把它當成啟用：清單放回原樣，不留一半。用 SQL：有人改寫 get_option() 時 update_option() 會以為沒變而不寫。
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'active_plugins'", serialize( $before ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions
			YSTakeoverState::forget( 'active_plugins' );
		}
		return [ 'ok' => false, 'code' => [] === $still ? 'off_forced' : 'off_failed', 'still' => [] === $still ? $forced : $still ];
	}

	/**
	 * 照原本的先後啟用，再從資料庫讀回。附加外掛啟用不了不算失敗：本體先回來比較要緊。
	 *
	 * @param string[] $files
	 * @return array{ok:bool,code:string,missing:string[],plugin:string,error:string,left:array<string,string>}
	 *   code：files_missing、on_failed（plugin：哪一支，error：為什麼）。left：沒有回來的附加外掛，檔案 => 原因。
	 */
	public static function activate( array $files ): array {
		self::need_api();
		$out  = [ 'ok' => false, 'code' => 'files_missing', 'missing' => self::missing( $files ), 'plugin' => '', 'error' => '', 'left' => [] ];
		$main = self::main( $files );
		if ( [] !== array_intersect( $main, $out['missing'] ) ) {
			return $out;
		}
		$why = array_fill_keys( $out['missing'], '找不到檔案' );
		YSTakeoverState::forget( 'active_plugins' );
		foreach ( [ $main, array_diff( $files, $main, $out['missing'] ) ] as $some ) {
			foreach ( array_diff( $some, self::active_in_db( $some ) ) as $file ) {
				try {
					$result       = activate_plugin( $file );
					$why[ $file ] = is_wp_error( $result ) ? $result->get_error_message() : '';
				} catch ( \Throwable $e ) {
					$why[ $file ] = $e->getMessage();
				}
			}
			// 以資料庫為準：外掛啟用時印了字，WordPress 也回錯誤，但其實已經啟用。
			$off = array_values( array_diff( $main, self::active_in_db( $main ) ) );
			if ( [] !== $off ) { // 本體沒有回來，附加外掛就不用試了。
				return array_merge( $out, [ 'code' => 'on_failed', 'plugin' => self::name( $off[0] ), 'error' => wp_strip_all_tags( $why[ $off[0] ] ?? '' ) ] );
			}
		}
		foreach ( array_diff( $files, self::active_in_db( $files ) ) as $file ) {
			$out['left'][ $file ] = wp_strip_all_tags( $why[ $file ] ?? '' );
		}
		return array_merge( $out, [ 'ok' => true, 'code' => '' ] );
	}

	/** 附加外掛以外的。 @param string[] $files @return string[] */
	public static function main( array $files ): array {
		return array_values( array_diff( $files, ...array_values( self::ADDONS ) ) );
	}

	/** 沒有跟著啟用的附加外掛，一行說明。 @param array<string,string> $left 檔案 => 原因。 @return array<string,mixed> */
	public static function left( array $left ): array {
		$say = [];
		foreach ( $left as $file => $why ) {
			$say[] = self::name( (string) $file ) . ( '' === $why ? '' : '（' . preg_replace( '/。$/u', '', $why ) . '）' );
		}
		return YSTakeoverText::line( 'addons_off', [], $say );
	}

	/** 外掛名稱；檔案不在時是檔案的路徑。 */
	private static function name( string $file ): string {
		self::need_api();
		return (string) ( get_plugins()[ $file ]['Name'] ?? '' ) ?: $file;
	}

	/** 直接查資料庫的啟用清單，不經過快取與過濾。 @param string[] $files @return string[] 還在清單裡的。 */
	public static function active_in_db( array $files ): array {
		return array_values( array_intersect( $files, self::list_in_db() ) );
	}

	/** 檔案不在的。 @param string[] $files @return string[] */
	public static function missing( array $files ): array {
		return array_values( array_filter( $files, static fn( string $file ): bool => 0 !== validate_file( $file ) || ! is_file( WP_PLUGIN_DIR . '/' . $file ) ) );
	}

	/** @return string[] */
	private static function list_in_db(): array {
		$raw  = YSTakeoverBackup::stored( [ 'active_plugins' ] )['active_plugins']['raw'];
		$list = is_serialized( $raw ) ? @unserialize( $raw, [ 'allowed_classes' => false ] ) : []; // phpcs:ignore WordPress.PHP -- 讀不懂當成空的。
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : [];
	}

	private static function need_api(): void {
		if ( ! function_exists( 'get_mu_plugins' ) || ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/** 真正的路徑（外掛夾可能是連結），結尾沒有斜線。 */
	private static function real( string $path ): string {
		$real = realpath( $path );
		return rtrim( str_replace( '\\', '/', false === $real ? $path : $real ), '/' );
	}
}
