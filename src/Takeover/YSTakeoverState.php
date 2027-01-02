<?php
/**
 * v1.15.0：搬到哪一步的記錄，以及同一時間只讓一個人搬的鎖。
 *
 * 記錄（不自動載入）：
 *   v:int、run:string、action:run|undo、started_at:int、updated_at:int、finished_at:int（0＝還沒完）、by:int、order:string[]、
 *   jobs：代號 => { step:string、hash:string、base:string、at:int、files:string[]（停用了哪些，照原本先後）、after:array<選項名,sha256>、
 *         theirs:string（當時對方設定的雜湊）、seen:array、code:string（停下來的原因）、blocks:line[]、tries:int、
 *         check:string（登入頁通行碼的 sha256）、check_at:int、login:string（登入頁確認的結果）、
 *         held:bool（我們的設定是搬來的內容，還沒放回）、from:string（從它的哪一版搬來：pro、free）、
 *         again:bool（搬完之後又從頭搬）、edited:string[]（從頭搬之前被改過的選項） }、
 *   dismissed：按過「知道了」「先不用」的說明代碼。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

use YangSheep\AdminMenu\Menu\YSSettingsInUse;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverState {

	public const OPTION = 'ys_admin_menu_takeover';

	/** 鎖的值是「時間:亂數」；只在一個請求裡拿著。 */
	public const LOCK_OPTION = 'ys_admin_menu_takeover_lock';

	public const LOCK_TIMEOUT = 120;

	/** 這個請求拿著的鎖；沒拿著是空字串。 */
	private static string $token = '';

	/** @return array<string,mixed> 沒有記錄或壞掉時是 []。直接讀資料庫，不用快取。 */
	public static function get(): array {
		$row = YSTakeoverBackup::stored( [ self::OPTION ] )[ self::OPTION ];
		if ( ! $row['exists'] || ! is_serialized( $row['raw'] ) ) {
			return [];
		}
		$state = @unserialize( $row['raw'], [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP -- 壞掉的記錄當成沒有，不要警告；不還原物件。
		if ( ! is_array( $state ) || 1 !== ( $state['v'] ?? 0 ) || ! is_array( $state['jobs'] ?? null ) ) {
			return [];
		}
		return array_merge( self::blank(), $state );
	}

	/** @return array<string,mixed> 還沒搬過的記錄。 */
	public static function blank(): array {
		return [
			'v'           => 1,
			'run'         => '',
			'action'      => 'run',
			'started_at'  => 0,
			'updated_at'  => 0,
			'finished_at' => 0,
			'by'          => 0,
			'order'       => [],
			'jobs'        => [],
			'dismissed'   => [],
		];
	}

	/**
	 * 寫入並讀回；沒寫成回 false。拿著鎖的請求順便把鎖的時間往後延；鎖已經被別人接手就不寫。
	 *
	 * Admin Menu Editor 的 held 另外有一個自動載入的記號（YSSettingsInUse）：先有記號，才記下我們的設定換了；先記下放回了，才拿掉記號。
	 * 中間斷掉時只會多留記號，那邊會再看一次這裡。
	 *
	 * @param array<string,mixed> $state
	 */
	public static function save( array $state ): bool {
		if ( ! self::hold() ) {
			return false;
		}
		$menu = $state['jobs']['menu-editor'] ?? null;
		$from = empty( $menu['held'] ) ? '' : ( 'free' === ( $menu['from'] ?? '' ) ? 'free' : 'pro' );
		if ( '' !== $from && ! YSSettingsInUse::mark( $from ) ) {
			return false;
		}
		$state['updated_at'] = time();
		self::forget( self::OPTION );
		update_option( self::OPTION, $state, false );
		$row = YSTakeoverBackup::stored( [ self::OPTION ] )[ self::OPTION ];
		$ok  = $row['exists'] && serialize( $state ) === $row['raw']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 跟 WordPress 存的原字串比。
		if ( $ok && null !== $menu && '' === $from ) {
			YSSettingsInUse::mark( '' );
		}
		return $ok;
	}

	/**
	 * 拿著鎖做一件事，做完或出錯都放掉。
	 *
	 * @return mixed $work 的結果；搶不到鎖回 null（$work 不可以回 null）。
	 * @throws \RuntimeException 資料庫寫不進去（訊息是 write_failed）。
	 */
	public static function with_lock( callable $work ) {
		if ( ! self::acquire() ) {
			return null;
		}
		register_shutdown_function( [ self::class, 'release' ] ); // 這個請求中途結束（致命錯誤、exit）也要放掉。
		try {
			return $work();
		} finally {
			self::release();
		}
	}

	/** 還拿著鎖嗎；拿著就把時間往後延。沒有在鎖裡面時一律是 true。 */
	public static function hold(): bool {
		if ( '' === self::$token ) {
			return true;
		}
		global $wpdb;
		$new = self::new_token();
		$n   = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", $new, self::LOCK_OPTION, self::$token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 比對自己的值。
		self::forget( self::LOCK_OPTION );
		if ( 1 !== (int) $n ) {
			return false;
		}
		self::$token = $new;
		return true;
	}

	/** 只刪自己寫進去的鎖。 */
	public static function release(): void {
		if ( '' === self::$token ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s", self::LOCK_OPTION, self::$token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 只刪自己的。
		self::$token = '';
		self::forget( self::LOCK_OPTION );
	}

	/** 讓下一次 get_option() 重新讀資料庫。 */
	public static function forget( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** 寫法同 YSMenuMovesMigrator：INSERT IGNORE；過期的鎖比對舊值接手。 */
	private static function acquire(): bool {
		global $wpdb;
		if ( '' !== self::$token ) {
			return false; // 同一個請求已經拿著。
		}
		$token = self::new_token();
		$done  = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 原子的「沒有才新增」。
		self::forget( self::LOCK_OPTION );
		if ( 1 === (int) $done ) {
			self::$token = $token;
			return true;
		}
		$held = YSTakeoverBackup::stored( [ self::LOCK_OPTION ] )[ self::LOCK_OPTION ];
		if ( ! $held['exists'] ) {
			if ( false === $done ) {
				throw new \RuntimeException( 'write_failed' ); // 沒有人拿著，是資料庫寫不進去。
			}
			return false; // 剛好放掉，下次再搶。
		}
		if ( (int) $held['raw'] > time() - self::LOCK_TIMEOUT ) {
			return false;
		}
		$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", $token, self::LOCK_OPTION, $held['raw'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 接手過期的鎖。
		self::forget( self::LOCK_OPTION );
		if ( 1 !== (int) $took ) {
			return false;
		}
		self::$token = $token;
		return true;
	}

	private static function new_token(): string {
		return time() . ':' . bin2hex( random_bytes( 16 ) );
	}
}
