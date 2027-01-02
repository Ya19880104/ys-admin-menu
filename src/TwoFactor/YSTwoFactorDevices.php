<?php
/**
 * 信任的裝置（v1.13.0）：「這台裝置 N 天內不用再驗證」。
 *
 * cookie 裡是編號＋秘密，資料庫只存秘密的雜湊；綁使用者與目前的密碼，改密碼、重設兩步驟時全部失效。
 * 每次用過就換一個新的秘密：偷到舊 cookie 的人拿來用時對不上，這台裝置就整個撤銷。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSClientIp;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorDevices {

	/** 每個人最多記幾台；超過時拿掉最久沒用的。 */
	public const MAX = 20;

	/** 記住目前這台。天數看 YSTwoFactorPolicy::remember_days()；0 天時什麼都不做。 */
	public static function remember( \WP_User $user ): void {
		global $wpdb;
		$user_id = (int) $user->ID;
		$days    = YSTwoFactorPolicy::remember_days( $user );
		$check   = YSTwoFactorChallenge::pass_check( $user_id );
		if ( $days < 1 || '' === $check || headers_sent() || ! YSTwoFactorSchema::is_ready() ) {
			return;
		}
		$table = YSTwoFactorSchema::tables()['devices'];
		$old   = self::current( $user_id );
		if ( null !== $old ) {
			$wpdb->delete( $table, [ 'id' => (int) $old['id'] ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 同一台重新記，不要變成兩台
		}
		try {
			$selector = bin2hex( random_bytes( 16 ) );
			$secret   = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $e ) {
			return;
		}
		$now    = time();
		$name   = self::device_name();
		$silent = $wpdb->suppress_errors( true );
		$done   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			[
				'selector'     => $selector,
				'token_hash'   => hash( 'sha256', $secret ),
				'user_id'      => $user_id,
				'pass_check'   => $check,
				'name'         => $name,
				'ip'           => substr( (string) ( YSClientIp::resolve()['ip'] ?? '' ), 0, 45 ),
				'created_at'   => $now,
				'last_used_at' => $now,
				'expires_at'   => $now + $days * DAY_IN_SECONDS,
			]
		);
		$wpdb->suppress_errors( $silent );
		if ( 1 !== (int) $done ) {
			YSTwoFactorSchema::recheck();
			return;
		}
		self::trim( $user_id );
		YSTwoFactorRequest::set_cookie( self::cookie_name( $user_id ), $selector . '.' . $secret, $now + $days * DAY_IN_SECONDS );
		YSTwoFactor::log( '2fa_device_trusted', $user, [ 'actor' => $user, 'args' => [ 'device' => $name ], 'merge' => false ] );
	}

	/** 目前這台是不是這個人信任的裝置。 */
	public static function trusted( \WP_User $user ): bool {
		global $wpdb;
		$user_id = (int) $user->ID;
		$days    = YSTwoFactorPolicy::remember_days( $user );
		if ( $days < 1 ) {
			return false; // 店家之後改成不提供，以前記住的也不再算數。
		}
		$row = self::current( $user_id );
		if ( null === $row ) {
			return false;
		}
		$now = time();
		// 天數改短了，以前記的照新的天數算。
		if ( (int) $row['expires_at'] <= $now || (int) $row['created_at'] + $days * DAY_IN_SECONDS <= $now ) {
			return false;
		}
		$check = YSTwoFactorChallenge::pass_check( $user_id );
		if ( '' === $check || ! hash_equals( (string) $row['pass_check'], $check ) ) {
			return false;
		}
		if ( headers_sent() ) {
			return true; // cookie 送不出去就先不換，不然下次就對不上了。
		}
		try {
			$secret = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $e ) {
			return true;
		}
		$changed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			YSTwoFactorSchema::tables()['devices'],
			[ 'token_hash' => hash( 'sha256', $secret ), 'last_used_at' => $now, 'ip' => substr( (string) ( YSClientIp::resolve()['ip'] ?? '' ), 0, 45 ) ],
			[ 'id' => (int) $row['id'], 'token_hash' => (string) $row['token_hash'] ]
		);
		if ( 1 === (int) $changed ) {
			YSTwoFactorRequest::set_cookie( self::cookie_name( $user_id ), $row['selector'] . '.' . $secret, (int) $row['expires_at'] );
		}
		return true;
	}

	/** @return array<int,array{id:int,name:string,ip:string,created_at:int,last_used_at:int,expires_at:int,current:bool}> 還有效的裝置，最近用的在前。 */
	public static function all( int $user_id ): array {
		global $wpdb;
		if ( $user_id < 1 || ! YSTwoFactorSchema::is_ready() ) {
			return [];
		}
		$table = YSTwoFactorSchema::tables()['devices'];
		$check = YSTwoFactorChallenge::pass_check( $user_id );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, selector, name, ip, created_at, last_used_at, expires_at FROM {$table} WHERE user_id = %d AND expires_at > %d AND pass_check = %s ORDER BY last_used_at DESC, id DESC", $user_id, time(), $check ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		$here  = strstr( YSTwoFactorRequest::cookie( self::cookie_name( $user_id ) ), '.', true );
		$out   = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = [
				'id'           => (int) $row['id'],
				'name'         => (string) $row['name'],
				'ip'           => (string) $row['ip'],
				'created_at'   => (int) $row['created_at'],
				'last_used_at' => (int) $row['last_used_at'],
				'expires_at'   => (int) $row['expires_at'],
				'current'      => is_string( $here ) && hash_equals( (string) $row['selector'], $here ),
			];
		}
		return $out;
	}

	public static function revoke( int $user_id, int $device_id ): bool {
		global $wpdb;
		if ( $user_id < 1 || $device_id < 1 || ! YSTwoFactorSchema::is_ready() ) {
			return false;
		}
		$table = YSTwoFactorSchema::tables()['devices'];
		$name  = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$table} WHERE id = %d AND user_id = %d", $device_id, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		$done  = 1 === (int) $wpdb->delete( $table, [ 'id' => $device_id, 'user_id' => $user_id ], [ '%d', '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$user  = $done ? get_userdata( $user_id ) : false;
		if ( $user instanceof \WP_User ) {
			YSTwoFactor::log( '2fa_device_revoked', $user, [ 'args' => [ 'device' => (string) $name ], 'merge' => false ] );
		}
		return $done;
	}

	/** @return int 撤銷了幾台。 */
	public static function revoke_all( int $user_id ): int {
		global $wpdb;
		if ( $user_id < 1 || ! YSTwoFactorSchema::is_ready() ) {
			return 0;
		}
		return (int) $wpdb->delete( YSTwoFactorSchema::tables()['devices'], [ 'user_id' => $user_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** 清掉過期的（每天的清理排程呼叫）。 */
	public static function cleanup(): void {
		global $wpdb;
		if ( YSTwoFactorSchema::is_ready() ) {
			$table = YSTwoFactorSchema::tables()['devices'];
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d", time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		}
	}

	/** 這個瀏覽器帶來的那一台（編號與秘密都對）；編號對、秘密不對的當成被偷用過，整台撤銷。 @return null|array<string,mixed> */
	private static function current( int $user_id ): ?array {
		global $wpdb;
		if ( 1 !== preg_match( '/^([a-f0-9]{32})\.([a-f0-9]{64})$/D', YSTwoFactorRequest::cookie( self::cookie_name( $user_id ) ), $m ) || ! YSTwoFactorSchema::is_ready() ) {
			return null;
		}
		$table  = YSTwoFactorSchema::tables()['devices'];
		$silent = $wpdb->suppress_errors( true );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE selector = %s AND user_id = %d", $m[1], $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		$failed = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $silent );
		if ( $failed ) {
			YSTwoFactorSchema::recheck();
			return null;
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( ! hash_equals( (string) $row['token_hash'], hash( 'sha256', $m[2] ) ) ) {
			self::revoke( $user_id, (int) $row['id'] );
			return null;
		}
		return $row;
	}

	/** 只留最近用過的 MAX 台。 */
	private static function trim( int $user_id ): void {
		global $wpdb;
		$table = YSTwoFactorSchema::tables()['devices'];
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d ORDER BY last_used_at DESC, id DESC", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名是固定的
		foreach ( array_slice( is_array( $ids ) ? $ids : [], self::MAX ) as $id ) {
			$wpdb->delete( $table, [ 'id' => (int) $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/** 每個人一個 cookie 名稱：同一台電腦的兩個帳號不會互相蓋掉；名稱裡看不出是誰。 */
	private static function cookie_name( int $user_id ): string {
		return YSTwoFactorRequest::cookie_name( 'device_' . substr( hash_hmac( 'sha256', 'ys2fa-device|' . $user_id, wp_salt( 'auth' ) ), 0, 12 ) );
	}

	/** 給人看的裝置名稱，例如「Chrome（Windows）」。 */
	private static function device_name(): string {
		$agent   = YSTwoFactorRequest::server( 'HTTP_USER_AGENT' );
		$browser = '';
		foreach ( [ 'Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari' ] as $mark => $label ) {
			if ( str_contains( $agent, $mark ) ) {
				$browser = $label;
				break;
			}
		}
		$system = '';
		foreach ( [ 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Macintosh' => 'Mac', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux' ] as $mark => $label ) {
			if ( str_contains( $agent, $mark ) ) {
				$system = $label;
				break;
			}
		}
		if ( '' === $browser && '' === $system ) {
			return __( '不明的裝置', 'ys-admin-menu' );
		}
		return '' === $browser || '' === $system ? $browser . $system : $browser . '（' . $system . '）';
	}
}
