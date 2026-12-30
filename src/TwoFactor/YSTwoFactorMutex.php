<?php
/**
 * 每個帳號一把鎖（v1.13.0）：核對第二步時，同一個帳號一次只有一個請求在做。
 *
 * 沒有這把鎖的話，同時送出很多個答案時，每一個都會看到「還沒超過次數」。
 * 用資料庫的 GET_LOCK：請求中途斷掉時資料庫會自己放開。有些叢集或代理環境不能用，改用 options 表的一列，
 * 寫入時資料庫保證只有一個人成功（add_option() 不行：已經有的時候它會改寫，兩個人都以為自己拿到）。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSLoginGuardStore;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorMutex {

	/** 最多等幾次、每次等多久（微秒）。寄驗證碼時會連到寄信主機，要等得夠久。 */
	private const TRIES = 50;
	private const PAUSE = 100000;

	/** 備用鎖多久之後可以被接手（秒）：前一個請求中途斷掉時不會卡住。 */
	private const LEASE = 60;

	private const ROW = 'ys_admin_menu_2fa_mutex_';

	/** @var array<int,string> 這個請求拿著的鎖：使用者 => db 或備用鎖寫進去的值。 */
	private static array $held = [];

	/**
	 * 拿著鎖做一件事。拿不到（另一個請求一直沒做完）時回 $busy，不做。
	 *
	 * @template T
	 * @param callable():T $task
	 * @param T            $busy
	 * @return T
	 */
	public static function run( int $user_id, callable $task, $busy ) {
		if ( isset( self::$held[ $user_id ] ) ) {
			return $task(); // 同一個請求裡已經拿著了。
		}
		if ( ! self::take( $user_id ) ) {
			return $busy;
		}
		try {
			return $task();
		} finally {
			self::release( $user_id );
		}
	}

	/**
	 * 拿著鎖的時候讀暫存。WordPress 在同一個請求裡會一直給第一次讀到的那一份，
	 * 等鎖的時候別的請求改過或用掉了就看不出來：先丟掉記住的再讀。
	 *
	 * @return mixed 沒有時是 false。
	 */
	public static function read_transient( string $name ) {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( $name, 'transient', true ); // 不再問 get_transient()：有的物件快取發現沒有了，仍然記得舊的那一份。
		}
		wp_cache_delete( '_transient_' . $name, 'options' );
		wp_cache_delete( '_transient_timeout_' . $name, 'options' );
		return get_transient( $name );
	}

	private static function take( int $user_id ): bool {
		for ( $i = 0; $i < self::TRIES; ++$i ) {
			$got = YSLoginGuardStore::get_lock( self::name( $user_id ) );
			if ( 1 === $got ) {
				self::$held[ $user_id ] = 'db';
				return true;
			}
			if ( null === $got && self::take_row( $user_id ) ) {
				return true;
			}
			usleep( self::PAUSE );
		}
		return false;
	}

	private static function take_row( int $user_id ): bool {
		global $wpdb;
		$name  = self::ROW . $user_id;
		$value = ( time() + self::LEASE ) . '.' . bin2hex( random_bytes( 8 ) );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
		if ( 1 !== (int) $wpdb->rows_affected ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $value, $name, time() ) );
			if ( 1 !== (int) $wpdb->rows_affected ) {
				return false;
			}
		}
		self::$held[ $user_id ] = $value;
		return true;
	}

	private static function release( int $user_id ): void {
		global $wpdb;
		$held = self::$held[ $user_id ] ?? '';
		unset( self::$held[ $user_id ] );
		if ( 'db' === $held ) {
			YSLoginGuardStore::release_lock( self::name( $user_id ) );
		} elseif ( '' !== $held ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::ROW . $user_id, $held ) );
		}
	}

	/** GET_LOCK 的名稱是整台資料庫共用的，要帶資料庫名稱與前綴；最長 64 個字。 */
	private static function name( int $user_id ): string {
		global $wpdb;
		return 'ys_am_2fa_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $user_id );
	}
}
