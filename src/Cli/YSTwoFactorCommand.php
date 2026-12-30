<?php
/**
 * WP-CLI：兩步驟登入的狀態與救援（v1.13.0）。有主機權限的人把自己鎖在外面時用這裡進來。
 *
 *   wp ys-admin-menu two-factor status [<user>]
 *   wp ys-admin-menu two-factor reset <user>
 *   wp ys-admin-menu two-factor extend <user> --days=<天數>
 *   wp ys-admin-menu two-factor unlock <user>
 *   wp ys-admin-menu two-factor allow-once <user> [--minutes=<分鐘>]
 *   wp ys-admin-menu two-factor enable | disable
 *
 * 沒有 WP-CLI 時：在 wp-config.php 加上 define( 'YS_ADMIN_MENU_2FA_DISABLED', true ); 整個停用，設定都留著。
 *
 * @package YangSheep\AdminMenu\Cli
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Cli;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\Security\YSSecretBox;
use YangSheep\AdminMenu\TwoFactor\YSBackupCodes;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactor;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorConflicts;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorDevices;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorLock;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMail;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorMethods;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorPolicy;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSchema;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorSettings;
use YangSheep\AdminMenu\TwoFactor\YSTwoFactorUser;

defined( 'ABSPATH' ) || exit;

/**
 * 兩步驟登入：狀態、重設、延長緩衝、解除暫停、放行一次、開關。
 */
final class YSTwoFactorCommand {

	/**
	 * 顯示整站的狀態；給了使用者就顯示那個人的。
	 *
	 * ## OPTIONS
	 *
	 * [<user>]
	 * : 使用者編號、帳號或 Email。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor status
	 *     wp ys-admin-menu two-factor status 1
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function status( $args, $assoc_args ): void {
		if ( isset( $args[0] ) ) {
			self::user_status( self::user( $args ) );
			return;
		}
		$settings = YSTwoFactorSettings::get();
		$reasons  = [
			''          => '有',
			'off'       => '沒有（總開關關著）',
			'constant'  => '沒有（wp-config.php 有 ' . YSTwoFactor::DISABLED_CONSTANT . '）',
			'multisite' => '沒有（多站網路不提供）',
		];
		$required = array_keys( YSTwoFactorSettings::rules_of( $settings ), 'required', true );
		$optional = array_keys( YSTwoFactorSettings::rules_of( $settings ), 'optional', true );
		$others   = YSTwoFactorConflicts::active();
		\WP_CLI\Utils\format_items(
			'table',
			[
				[ '項目' => '有沒有作用', '值' => $reasons[ YSTwoFactor::off_reason() ] ],
				[ '項目' => '總開關', '值' => $settings['enabled'] ? '開' : '關' ],
				[ '項目' => '必須設定的角色', '值' => [] !== $required ? implode( '、', $required ) : '沒有' ],
				[ '項目' => '可以自己設定的角色', '值' => [] !== $optional ? implode( '、', $optional ) : '沒有' ],
				[ '項目' => '緩衝天數', '值' => (string) $settings['grace_days'] ],
				[ '項目' => '開放的方式', '值' => implode( '、', array_map( [ YSTwoFactorMethods::class, 'label' ], $settings['methods'] ) ) ],
				[ '項目' => '資料表', '值' => YSTwoFactorSchema::is_ready() ? '正常' : '還沒建立（打開功能時會建）' ],
				[ '項目' => '加密', '值' => YSSecretBox::available() ? '正常' : '不能用（主機的 PHP 沒有需要的加密功能）' ],
				[ '項目' => '其他兩步驟外掛', '值' => [] !== $others ? self::clean( implode( '、', $others ) ) : '沒有' ],
			],
			[ '項目', '值' ]
		);
	}

	/**
	 * 重設一個人：清掉驗證方式、備援碼、信任的裝置，並登出全部裝置。下次登入照規則重新設定。
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : 使用者編號、帳號或 Email。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor reset admin
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function reset( $args, $assoc_args ): void {
		$user = self::user( $args );
		YSTwoFactor::reset_user( (int) $user->ID );
		YSTwoFactor::log( '2fa_reset', $user, [ 'level' => 'warning', 'merge' => false ] );
		YSTwoFactorMail::was_reset( $user );
		\WP_CLI::success( self::name( $user ) . ' 的兩步驟已經重設，全部裝置都登出了。' );
		if ( 'setup' === YSTwoFactorPolicy::demand( $user ) ) {
			\WP_CLI::line( '他的緩衝期已過，下次登入要先收 Email 驗證碼再設定。網站寄不出信的話，另外用 allow-once 放行一次，或用 extend 多給幾天。' );
		}
	}

	/**
	 * 給一個人多幾天緩衝，從現在起算。
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : 使用者編號、帳號或 Email。
	 *
	 * --days=<days>
	 * : 幾天，1 到 90。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor extend admin --days=7
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function extend( $args, $assoc_args ): void {
		$user = self::user( $args );
		$days = self::number( $assoc_args, 'days', 0, 1, 90 );
		if ( YSTwoFactorUser::is_configured( (int) $user->ID ) ) {
			\WP_CLI::warning( '他已經設定過兩步驟，登入時照樣要驗證；要讓他先進來請用 allow-once。' );
		}
		$until = YSTwoFactorUser::extend( (int) $user->ID, $days, 0 );
		YSTwoFactor::log( '2fa_extended', $user, [ 'args' => [ 'until' => $until ], 'merge' => false ] );
		\WP_CLI::success( self::name( $user ) . ' 可以到 ' . wp_date( 'Y-m-d H:i', $until ) . ' 再設定兩步驟。' );
	}

	/**
	 * 解除暫停：驗證碼輸錯太多次的人可以馬上再試。
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : 使用者編號、帳號或 Email。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor unlock admin
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function unlock( $args, $assoc_args ): void {
		$user = self::user( $args );
		$left = YSTwoFactorLock::seconds_left( (int) $user->ID );
		YSTwoFactorLock::clear( (int) $user->ID );
		if ( $left < 1 ) {
			\WP_CLI::success( self::name( $user ) . ' 沒有被暫停；輸錯的次數已經歸零。' );
			return;
		}
		YSTwoFactor::log( '2fa_unlocked', $user, [ 'args' => [ 'minutes' => (int) ceil( $left / MINUTE_IN_SECONDS ) ], 'merge' => false ] );
		\WP_CLI::success( self::name( $user ) . ' 已經解除暫停，可以再輸入驗證碼。' );
	}

	/**
	 * 這個人的下一次登入不用第二步。密碼還是要對。
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : 使用者編號、帳號或 Email。
	 *
	 * [--minutes=<minutes>]
	 * : 幾分鐘內有效，1 到 60。
	 * ---
	 * default: 15
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor allow-once admin
	 *     wp ys-admin-menu two-factor allow-once admin --minutes=30
	 *
	 * @subcommand allow-once
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function allow_once( $args, $assoc_args ): void {
		$user  = self::user( $args );
		$until = YSTwoFactorUser::allow_once( (int) $user->ID, self::number( $assoc_args, 'minutes', 15, 1, 60 ) );
		YSTwoFactor::log( '2fa_allowed_once', $user, [ 'level' => 'warning', 'args' => [ 'until' => $until ], 'merge' => false ] );
		\WP_CLI::success( self::name( $user ) . ' 在 ' . wp_date( 'Y-m-d H:i', $until ) . ' 之前登入一次，不用兩步驟。進後台之後，請到自己的兩步驟設定重新設定。' );
	}

	/**
	 * 打開兩步驟登入。套用對象、方式照之前存的設定；沒存過的話是「管理員可以自己設定」。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor enable
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function enable( $args, $assoc_args ): void {
		if ( is_multisite() ) {
			\WP_CLI::error( '多站網路不提供兩步驟登入。' );
		}
		$others = YSTwoFactorConflicts::active();
		if ( [] !== $others ) {
			\WP_CLI::error( '這些外掛的兩步驟正在作用，兩套同時開會把人鎖在外面，請先關掉其中一套：' . self::clean( implode( '、', $others ) ) );
		}
		if ( ! YSSecretBox::available() ) {
			\WP_CLI::error( '主機的 PHP 沒有需要的加密功能（sodium 或 OpenSSL），不能打開。請主機商補上。' );
		}
		if ( ! YSTwoFactorSchema::ensure( true ) ) {
			\WP_CLI::error( '建不出資料表，請確認資料庫帳號有建表的權限。' );
		}
		self::switch_to( true );
		\WP_CLI::success( '兩步驟登入已經打開。' );
		if ( 'constant' === YSTwoFactor::off_reason() ) {
			\WP_CLI::warning( 'wp-config.php 有 ' . YSTwoFactor::DISABLED_CONSTANT . '，拿掉之後才會作用。' );
		}
	}

	/**
	 * 關掉兩步驟登入。每個人設定好的方式都留著，再打開就能用。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu two-factor disable
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function disable( $args, $assoc_args ): void {
		self::switch_to( false );
		\WP_CLI::success( '兩步驟登入已經關掉，現在只要帳號密碼就能登入。設定都留著。' );
	}

	private static function switch_to( bool $on ): void {
		$old = YSTwoFactorSettings::get();
		YSTwoFactorSettings::save( array_merge( $old, [ 'enabled' => $on ] ) ); // save() 會把沒帶的設定改回預設值，要整份帶。
		YSHistory::record(
			[
				'source'       => 'security',
				'event'        => '2fa_settings',
				'level'        => 'warning',
				'object_type'  => 'option',
				'object_id'    => YSTwoFactorSettings::OPTION,
				'object_label' => '兩步驟登入',
				'changes'      => [ 'enabled' => [ $old['enabled'], $on ] ],
				'people'       => 'none',
			]
		);
	}

	private static function user_status( \WP_User $user ): void {
		$user_id = (int) $user->ID;
		$status  = YSTwoFactorPolicy::status( $user );
		$states  = [
			YSTwoFactorPolicy::NONE       => '不需要',
			YSTwoFactorPolicy::OPTIONAL   => '可以自己設定，還沒設定',
			YSTwoFactorPolicy::CONFIGURED => '已經設定',
			YSTwoFactorPolicy::GRACE      => '必須設定，緩衝中（還有 ' . $status['days_left'] . ' 天，到 ' . wp_date( 'Y-m-d H:i', $status['deadline'] ) . '）',
			YSTwoFactorPolicy::EXPIRED    => '必須設定，緩衝已過：下次登入要先設定',
			YSTwoFactorPolicy::RECOVER    => '設定過的方式全部失效：下次登入要重新確認身分並設定',
		];
		$locked  = YSTwoFactorLock::seconds_left( $user_id );
		$allow   = (int) get_user_meta( $user_id, YSTwoFactorUser::META_ALLOW, true );
		$labels  = static fn( array $ids ): string => [] !== $ids ? implode( '、', array_map( [ YSTwoFactorMethods::class, 'label' ], $ids ) ) : '沒有';
		\WP_CLI\Utils\format_items(
			'table',
			[
				[ '項目' => '帳號', '值' => self::name( $user ) ],
				[ '項目' => '狀態', '值' => YSTwoFactor::is_active() ? $states[ $status['state'] ] : '功能沒有作用（用不帶使用者的 status 看原因）' ],
				[ '項目' => '設定過的方式', '值' => $labels( YSTwoFactorUser::methods( $user_id ) ) ],
				[ '項目' => '現在能用的方式', '值' => YSTwoFactor::is_active() ? $labels( $status['methods'] ) : '－' ],
				[ '項目' => '備援碼', '值' => '剩 ' . YSBackupCodes::left( $user_id ) . ' 組' ],
				[ '項目' => '信任的裝置', '值' => count( YSTwoFactorDevices::all( $user_id ) ) . ' 台' ],
				[ '項目' => '輸錯暫停', '值' => $locked > 0 ? '暫停中，還有 ' . (int) ceil( $locked / MINUTE_IN_SECONDS ) . ' 分鐘' : '沒有' ],
				[ '項目' => '一次放行', '值' => $allow > time() ? '有，到 ' . wp_date( 'Y-m-d H:i', $allow ) : '沒有' ],
			],
			[ '項目', '值' ]
		);
	}

	/** @param array<int,string> $args */
	private static function user( $args ): \WP_User {
		$who  = trim( (string) ( $args[0] ?? '' ) );
		$user = ctype_digit( $who ) ? get_userdata( (int) $who ) : false;
		if ( ! $user instanceof \WP_User && '' !== $who ) {
			$user = get_user_by( 'login', $who );
			$user = $user instanceof \WP_User ? $user : get_user_by( 'email', $who );
		}
		if ( ! $user instanceof \WP_User ) {
			\WP_CLI::error( '找不到這個使用者：' . self::clean( $who ) );
		}
		return $user;
	}

	/** @param array<string,string> $assoc_args */
	private static function number( $assoc_args, string $key, int $fallback, int $min, int $max ): int {
		$value = (string) ( $assoc_args[ $key ] ?? $fallback );
		if ( ! ctype_digit( $value ) || (int) $value < $min || (int) $value > $max ) {
			\WP_CLI::error( sprintf( '--%1$s 要是 %2$d 到 %3$d 的整數。', $key, $min, $max ) );
		}
		return (int) $value;
	}

	private static function name( \WP_User $user ): string {
		return self::clean( $user->user_login ) . '（#' . (int) $user->ID . '）';
	}

	/** 從資料庫來的字串先清掉控制字元，不會變成終端機的控制序列。 */
	private static function clean( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $text );
	}
}
