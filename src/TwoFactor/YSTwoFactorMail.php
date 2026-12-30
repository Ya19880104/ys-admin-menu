<?php
/**
 * 寄給帳號本人的信（v1.13.0）：兩步驟的設定有變。
 *
 * 本人自己改的也寄。知道密碼的別人搶先替他設定時，他看到信才會發現。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\Security\YSClientIp;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorMail {

	/** 這個請求裡，誰的設定變了什麼。 @var array<int,array{by_staff:bool,what:string[]}> */
	private static array $news = [];

	/** 本人（或拿著他密碼的人）改了自己的設定。 @param string $what 改了什麼，一句話。 */
	public static function changed( \WP_User $user, string $what ): void {
		self::add( (int) $user->ID, false, $what );
	}

	/** 網站管理員替他重設。 */
	public static function was_reset( \WP_User $user ): void {
		self::add( (int) $user->ID, true, __( '網站管理員重設了你的兩步驟登入：原本的驗證方式和備援碼都不能再用，所有裝置都登出了。', 'ys-admin-menu' ) );
	}

	/** 寄信可能要等寄信主機好幾秒：排到請求最後。同一個請求改了好幾樣，只寄一封。 */
	private static function add( int $user_id, bool $by_staff, string $what ): void {
		if ( [] === self::$news ) {
			add_action( 'shutdown', [ self::class, 'flush' ] );
		}
		self::$news[ $user_id ]['by_staff'] = $by_staff;
		self::$news[ $user_id ]['what'][]   = $what;
	}

	public static function flush(): void {
		$news       = self::$news;
		self::$news = [];
		foreach ( $news as $user_id => $item ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$when = self::when_and_where( time() );
			self::send(
				$user,
				__( '兩步驟登入的設定有變', 'ys-admin-menu' ),
				array_merge(
					/* translators: 1: site name, 2: account name */
					[ sprintf( __( '你在「%1$s」的帳號 %2$s，兩步驟登入的設定有變：', 'ys-admin-menu' ), YSTwoFactorSettings::issuer(), $user->user_login ), '' ],
					$item['what'],
					[ '' ],
					$item['by_staff'] ? [ $when[0] ] : $when, // 不把管理員的 IP 寄給別人
					[
						'',
						$item['by_staff']
							? __( '你沒有請網站重設的話，請跟網站聯絡。', 'ys-admin-menu' )
							: __( '不是你本人嗎？代表有人知道你的密碼：請馬上改密碼，再請網站管理員重設你的兩步驟登入。', 'ys-admin-menu' ),
						home_url( '/' ),
					]
				)
			);
		}
	}

	/** @return array{0:string,1:string} 時間與 IP，各一行。 */
	public static function when_and_where( int $when ): array {
		$ip = (string) ( YSClientIp::resolve()['ip'] ?? '' );
		return [
			/* translators: %s: date and time */
			sprintf( __( '時間：%s', 'ys-admin-menu' ), wp_date( 'Y-m-d H:i', $when ) . ' (' . wp_timezone_string() . ')' ),
			/* translators: %s: IP address */
			sprintf( __( 'IP：%s', 'ys-admin-menu' ), '' !== $ip ? $ip : __( '不明', 'ys-admin-menu' ) ),
		];
	}

	/** @param string[] $lines @return bool 有沒有寄出去。 */
	public static function send( \WP_User $user, string $subject, array $lines ): bool {
		if ( '' === (string) $user->user_email ) {
			return false;
		}
		try {
			return (bool) wp_mail( (string) $user->user_email, '[' . YSTwoFactorSettings::issuer() . '] ' . $subject, implode( "\n", $lines ) );
		} catch ( \Throwable $e ) {
			return false; // 有些寄信外掛失敗時丟例外，不是回 false。
		}
	}
}
