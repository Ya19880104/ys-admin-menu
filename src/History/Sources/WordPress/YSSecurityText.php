<?php
/**
 * 登入與安全來源的文字（v1.13.0）：登入、兩步驟、本外掛自己的設定、操作歷史本身。
 *
 * 兩步驟、操作歷史、遠端備份的事件由各自的功能寫入，這裡只負責換成看得懂的話。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\Security\YSLoginGuardNotices;

defined( 'ABSPATH' ) || exit;

final class YSSecurityText {

	/** @return array<string,array{0:string,1:string[]}> */
	public static function groups(): array {
		return [
			'login'    => [ __( '登入與登出', 'ys-admin-menu' ), [ 'login', 'logout', 'sessions_destroyed' ] ],
			'failed'   => [ __( '登入失敗與鎖定', 'ys-admin-menu' ), [ 'login_failed', 'login_locked', 'login_unlocked', 'login_log_cleared' ] ],
			'password' => [ __( '重設密碼與應用程式密碼', 'ys-admin-menu' ), [ 'password_reset_requested', 'password_reset', 'app_password_created', 'app_password_updated', 'app_password_deleted' ] ],
			'2fa'      => [
				__( '兩步驟登入', 'ys-admin-menu' ),
				[ '2fa_method_added', '2fa_method_removed', '2fa_backup_generated', '2fa_backup_used', '2fa_failed', '2fa_locked', '2fa_unlocked', '2fa_reset', '2fa_extended', '2fa_extension_cancelled', '2fa_allowed_once', '2fa_logged_out', '2fa_device_trusted', '2fa_device_revoked', '2fa_settings' ],
			],
			'settings' => [ __( '本外掛的設定', 'ys-admin-menu' ), [ 'plugin_settings', 'menu_config_updated', 'remote_settings', 'remote_connected', 'remote_disconnected', 'remote_upload_now' ] ],
			'history'  => [ __( '操作歷史', 'ys-admin-menu' ), [ 'history_cleared', 'history_settings', 'history_exported' ] ],
			'takeover' => [ __( '換掉外掛、改回去', 'ys-admin-menu' ), [ 'takeover' ] ],
		];
	}

	/** @param array<string,mixed> $row @return null|array{text:string,url?:string,fields?:array<string,string>,changes?:array<string,array{0:mixed,1:mixed}>} */
	public static function describe( array $row ): ?array {
		$words = '2fa_settings' === ( $row['event'] ?? '' );
		if ( $words ) {
			$row['data']['changes'] = self::readable( (array) ( $row['data']['changes'] ?? [] ) );
		}
		$labels = self::labels( $row );
		$ready  = trim( (string) ( $row['data']['text'] ?? '' ) ); // 寫入的功能自己附了一句話；遠端備份的用它自己那一句。
		$text   = '' !== $ready && 'remote_backup' === ( $row['object_type'] ?? '' ) ? $ready : ( self::text( $row, $labels ) ?? $ready );
		if ( '' === $text ) {
			return null;
		}
		$out = [ 'text' => $text ];
		$url = self::url( $row );
		if ( '' !== $url ) {
			$out['url'] = $url;
		}
		$fields = YSSentence::used( $row, $labels );
		if ( [] !== $fields ) {
			$out['fields'] = $fields;
		}
		if ( $words ) {
			$out['changes'] = $row['data']['changes'];
		}
		return $out;
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function text( array $row, array $labels ): ?string {
		$event = (string) ( $row['event'] ?? '' );
		$name  = YSSentence::object( $row );
		$whose = '' === $name ? '' : $name . __( '的', 'ys-admin-menu' );
		$apps  = implode( '、', array_filter( (array) YSSentence::arg( $row, 'apps', [] ), 'is_scalar' ) );
		$apps  = '' === $apps ? '' : '（' . $apps . '）';
		switch ( $event ) {
			case 'login':
				$how = self::method( (string) YSSentence::arg( $row, 'method' ) );
				if ( '' !== $how && YSSentence::arg( $row, 'direct' ) ) {
					/* translators: %s: method */
					return sprintf( __( '登入（%s）', 'ys-admin-menu' ), $how );
				}
				/* translators: %s: method */
				return __( '登入', 'ys-admin-menu' ) . ( '' === $how ? '' : sprintf( __( '（第二步：%s）', 'ys-admin-menu' ), $how ) );
			case 'logout':
				return __( '登出', 'ys-admin-menu' );
			case 'sessions_destroyed':
				/* translators: %s: user */
				return self::is_self( $row ) ? __( '登出自己的其他裝置', 'ys-admin-menu' ) : sprintf( __( '把使用者%s從所有裝置登出', 'ys-admin-menu' ), $name );
			case 'login_failed':
				$app = YSSentence::arg( $row, 'app' ) ? __( '（用應用程式密碼）', 'ys-admin-menu' ) : '';
				switch ( YSSentence::arg( $row, 'who' ) ) {
					case 'members':
						return __( '一般會員的帳號登入失敗', 'ys-admin-menu' );
					case 'unknown':
						return __( '用不存在的帳號登入失敗', 'ys-admin-menu' );
				}
				/* translators: %s: user */
				return sprintf( __( '帳號%s登入失敗', 'ys-admin-menu' ), $name ) . $app;
			case 'login_locked':
				/* translators: %d: minutes */
				return sprintf( __( '登入失敗太多次，暫時不讓它登入（%d 分鐘）', 'ys-admin-menu' ), (int) YSSentence::arg( $row, 'minutes', 0 ) );
			case 'login_unlocked':
				$key = (string) YSSentence::arg( $row, 'target', '' );
				return '' === $key
					/* translators: %d: number of addresses */
					? sprintf( __( '解除全部的登入鎖定（%d 個）', 'ys-admin-menu' ), (int) YSSentence::arg( $row, 'rows', 0 ) )
					/* translators: %s: address */
					: sprintf( __( '解除登入鎖定：%s', 'ys-admin-menu' ), YSLoginGuardNotices::describe_key( $key ) );
			case 'login_log_cleared':
				/* translators: %s: number of records */
				return sprintf( __( '清空登入防護的紀錄（%s 筆）', 'ys-admin-menu' ), number_format_i18n( (int) YSSentence::arg( $row, 'rows', 0 ) ) );
			case 'password_reset_requested':
				/* translators: %s: user */
				return sprintf( __( '要求重設帳號%s的密碼，已寄出連結', 'ys-admin-menu' ), $name );
			case 'password_reset':
				/* translators: %s: user */
				return sprintf( __( '用信裡的連結重設了帳號%s的密碼', 'ys-admin-menu' ), $name );
			case 'app_password_created':
				/* translators: %s: user */
				return sprintf( __( '替帳號%s新增應用程式密碼', 'ys-admin-menu' ), $name ) . $apps;
			case 'app_password_updated':
				/* translators: %s: user */
				return sprintf( __( '修改帳號%s的應用程式密碼', 'ys-admin-menu' ), $name ) . $apps;
			case 'app_password_deleted':
				/* translators: %s: user */
				return sprintf( __( '撤銷帳號%s的應用程式密碼', 'ys-admin-menu' ), $name ) . $apps;

			case 'plugin_settings':
				return YSSentence::edited( self::page_name( (string) ( $row['object_id'] ?? '' ) ), $row, $labels );
			case 'menu_config_updated':
				$summary = self::menu_summary( $row );
				$order   = self::menu_order( (string) YSSentence::arg( $row, 'order', '' ) );
				if ( '' !== $order && '' === $summary && ! YSSentence::arg( $row, 'other' ) && ! YSSentence::arg( $row, 'first' ) ) {
					return $order; // 只換了左側選單用的順序。
				}
				return ( YSSentence::arg( $row, 'first' ) ? __( '第一次儲存選單與權限', 'ys-admin-menu' ) : __( '修改選單與權限', 'ys-admin-menu' ) ) . $summary . ( '' === $order ? '' : '；' . $order );
			case 'history_cleared':
				return __( '清空操作歷史', 'ys-admin-menu' );
			case 'history_exported':
				$rows = number_format_i18n( (int) YSSentence::arg( $row, 'rows', 0 ) );
				/* translators: %s: number of records */
				return sprintf( YSSentence::arg( $row, 'part' ) ? __( '匯出操作歷史，沒有傳完（傳了 %s 筆）', 'ys-admin-menu' ) : __( '匯出操作歷史，共 %s 筆', 'ys-admin-menu' ), $rows );
			case 'history_settings':
				return self::settings( __( '操作歷史', 'ys-admin-menu' ), __( '操作歷史', 'ys-admin-menu' ), $row, $labels );
			case 'remote_settings':
				return YSSentence::edited( __( '遠端備份設定', 'ys-admin-menu' ), $row, $labels );
			case 'remote_connected':
				return __( '連線了 Google 雲端硬碟', 'ys-admin-menu' );
			case 'remote_disconnected':
				return __( '解除了 Google 雲端硬碟的連線', 'ys-admin-menu' );
			case 'remote_upload_now':
				return __( '按了遠端備份的立即上傳', 'ys-admin-menu' );
			case 'takeover':
				$said = trim( (string) ( $row['data']['text'] ?? '' ) ); // 寫的時候就附了哪幾支、結果怎樣。
				return '' === $said ? __( '換掉外掛，或改回去', 'ys-admin-menu' ) : $said;
		}
		return str_starts_with( $event, '2fa_' ) ? self::two_factor( $row, $event, $name, $whose, $labels ) : null;
	}

	/** @param array<string,mixed> $row @param array<string,string> $labels */
	private static function two_factor( array $row, string $event, string $name, string $whose, array $labels ): ?string {
		$method = self::method( (string) YSSentence::arg( $row, 'method' ) );
		$method = '' === $method ? __( '一種驗證方式', 'ys-admin-menu' ) : $method;
		$until  = YSSentence::arg( $row, 'until', 0 );
		$until  = is_numeric( $until ) && (int) $until > 0 ? wp_date( 'Y-m-d H:i', (int) $until ) : ( is_string( $until ) ? $until : '' );
		$device = (string) YSSentence::arg( $row, 'device' );
		$device = '' === $device ? '' : '（' . $device . '）';
		$whose  = self::is_self( $row ) ? '' : $whose;
		$left   = YSSentence::arg( $row, 'left', null );
		switch ( $event ) {
			case '2fa_method_added':
				/* translators: 1: whose, 2: method */
				return sprintf( __( '設定了%1$s兩步驟登入：%2$s', 'ys-admin-menu' ), $whose, $method );
			case '2fa_method_removed':
				/* translators: 1: whose, 2: method */
				return sprintf( __( '拿掉%1$s兩步驟登入的%2$s', 'ys-admin-menu' ), $whose, $method );
			case '2fa_backup_generated':
				/* translators: %s: whose */
				return sprintf( __( '產生%s新備援碼', 'ys-admin-menu' ), $whose );
			case '2fa_backup_used':
				/* translators: %d: number of codes left */
				return __( '用掉一組備援碼', 'ys-admin-menu' ) . ( is_numeric( $left ) ? sprintf( __( '（還剩 %d 組）', 'ys-admin-menu' ), (int) $left ) : '' );
			case '2fa_failed':
				if ( 'counter' === YSSentence::arg( $row, 'reason' ) ) {
					/* translators: %s: user */
					return sprintf( __( '帳號%s的通行密鑰可能被複製過，已經擋下這次登入', 'ys-admin-menu' ), $name );
				}
				/* translators: 1: user, 2: method */
				return sprintf( __( '帳號%1$s的第二步驗證失敗（%2$s）', 'ys-admin-menu' ), $name, $method );
			case '2fa_locked':
				$minutes = (int) YSSentence::arg( $row, 'minutes', 0 );
				/* translators: %s: user */
				return sprintf( __( '帳號%s的第二步輸錯太多次，暫停登入', 'ys-admin-menu' ), $name )
					/* translators: %d: minutes */
					. ( $minutes > 0 ? sprintf( __( ' %d 分鐘', 'ys-admin-menu' ), $minutes ) : '' );
			case '2fa_unlocked':
				/* translators: %s: user */
				return sprintf( __( '解除帳號%s的登入暫停', 'ys-admin-menu' ), $name );
			case '2fa_reset':
				/* translators: %s: user */
				return sprintf( __( '重設帳號%s的兩步驟登入，要重新設定', 'ys-admin-menu' ), $name );
			case '2fa_extended':
				/* translators: 1: user, 2: date */
				return '' === $until ? sprintf( __( '延長帳號%s的設定期限', 'ys-admin-menu' ), $name ) : sprintf( __( '把帳號%1$s的設定期限延長到 %2$s', 'ys-admin-menu' ), $name, $until );
			case '2fa_extension_cancelled':
				/* translators: %s: user */
				return sprintf( __( '取消帳號%s延長的設定期限', 'ys-admin-menu' ), $name );
			case '2fa_allowed_once':
				/* translators: 1: user, 2: date */
				return sprintf( __( '讓帳號%s下一次登入不用第二步', 'ys-admin-menu' ), $name ) . ( '' === $until ? '' : sprintf( __( '（%s 前有效）', 'ys-admin-menu' ), $until ) );
			case '2fa_logged_out':
				/* translators: %s: user */
				return self::is_self( $row ) ? __( '登出自己的所有裝置', 'ys-admin-menu' ) : sprintf( __( '把帳號%s從所有裝置登出', 'ys-admin-menu' ), $name );
			case '2fa_device_trusted':
				return __( '記住這台裝置，之後不用第二步', 'ys-admin-menu' ) . $device;
			case '2fa_device_revoked':
				/* translators: %s: whose */
				return sprintf( __( '取消%s記住的裝置', 'ys-admin-menu' ), $whose ) . $device;
			case '2fa_settings':
				return self::settings( __( '兩步驟登入', 'ys-admin-menu' ), 'enabled', $row, $labels );
		}
		return null;
	}

	/**
	 * 「開啟某某，同時修改設定：……」；沒動到總開關就照一般的寫。
	 *
	 * @param string               $switch 總開關的欄位代碼。
	 * @param array<string,mixed>  $row
	 * @param array<string,string> $labels
	 */
	private static function settings( string $what, string $switch, array $row, array $labels ): string {
		$turned = $row['data']['changes'][ $switch ] ?? null;
		if ( ! is_array( $turned ) ) {
			/* translators: %s: feature */
			return YSSentence::edited( sprintf( __( '%s設定', 'ys-admin-menu' ), $what ), $row, $labels );
		}
		$text = YSReadable::on_off( YSReadable::on_off( true ) === ( $turned[1] ?? '' ) ) . $what;
		unset( $row['data']['changes'][ $switch ] );
		return [] === YSSentence::keys( $row ) ? $text : $text . __( '，同時', 'ys-admin-menu' ) . YSSentence::edited( __( '設定', 'ys-admin-menu' ), $row, $labels );
	}

	/** 兩步驟登入的設定換成看得懂的內容。第一次儲存時每個角色都會從沒有變成不開放，那不是改動。 @param array<string,mixed> $changes @return array<string,array{0:mixed,1:mixed}> */
	private static function readable( array $changes ): array {
		$out = [];
		foreach ( $changes as $key => $pair ) {
			$old = is_array( $pair ) ? $pair[0] ?? null : null;
			$new = is_array( $pair ) ? $pair[1] ?? null : null;
			if ( null !== $old || 'off' !== $new ) {
				$out[ $key ] = [ self::setting( (string) $key, $old ), self::setting( (string) $key, $new ) ];
			}
		}
		return $out;
	}

	/** @param mixed $value @return mixed */
	private static function setting( string $key, $value ) {
		$group = (string) strtok( $key, '.' );
		$names = [
			'scope'         => [ 'admins_optional' => __( '管理員可選', 'ys-admin-menu' ), 'admins_required' => __( '所有管理員必須', 'ys-admin-menu' ), 'custom' => __( '自訂角色', 'ys-admin-menu' ) ],
			'roles'         => [ 'off' => __( '不開放', 'ys-admin-menu' ), 'optional' => __( '可選', 'ys-admin-menu' ), 'required' => __( '必須', 'ys-admin-menu' ) ],
			'social_member' => [ 'skip' => __( '不用再驗證', 'ys-admin-menu' ), 'ask' => __( '也要驗證', 'ys-admin-menu' ) ],
		];
		if ( 'methods' === $group ) {
			$list = is_string( $value ) ? json_decode( $value, true ) : $value; // 清單存成文字
			return implode( '、', array_map( [ self::class, 'method' ], array_filter( (array) $list, 'is_string' ) ) );
		}
		if ( is_bool( $value ) ) {
			return YSReadable::on_off( $value );
		}
		return null === $value ? '' : ( is_string( $value ) ? $names[ $group ][ $value ] ?? $value : $value );
	}

	/** 「：改了 3 個項目、新增 1 個」。 @param array<string,mixed> $row */
	private static function menu_summary( array $row ): string {
		$parts = [];
		/* translators: %d: number of items */
		foreach ( [ 'changed' => __( '改了 %d 個項目', 'ys-admin-menu' ), 'added' => __( '新增 %d 個項目', 'ys-admin-menu' ), 'removed' => __( '移除 %d 個項目', 'ys-admin-menu' ) ] as $key => $text ) {
			$count = (int) YSSentence::arg( $row, $key, 0 );
			if ( $count > 0 ) {
				$parts[] = sprintf( $text, $count );
			}
		}
		if ( YSSentence::arg( $row, 'moved' ) ) {
			$parts[] = __( '調整順序', 'ys-admin-menu' );
		}
		if ( YSSentence::arg( $row, 'fixed' ) ) {
			$parts[] = __( '把目前的順序固定下來', 'ys-admin-menu' );
		}
		return [] === $parts ? '' : '：' . implode( '、', $parts );
	}

	/** 左側選單換成哪一份順序（YSOwnSettings::order_change()）；沒換是空字串。 */
	private static function menu_order( string $order ): string {
		$names = [
			'on'      => __( '左側選單套用內建的建議排序', 'ys-admin-menu' ),
			'off'     => __( '左側選單改用原本的順序', 'ys-admin-menu' ),
			'restore' => __( '左側選單還原成內建的建議排序', 'ys-admin-menu' ),
			'auto'    => __( '左側選單的順序改成自動', 'ys-admin-menu' ),
		];
		return $names[ $order ] ?? '';
	}

	/** 自己對自己做的。 @param array<string,mixed> $row */
	private static function is_self( array $row ): bool {
		return (int) ( $row['actor_id'] ?? 0 ) > 0 && (string) ( $row['actor_id'] ?? '' ) === (string) ( $row['object_id'] ?? '' );
	}

	private static function method( string $method ): string {
		$names = [
			'totp'    => __( '驗證器 App', 'ys-admin-menu' ),
			'passkey' => __( '通行密鑰', 'ys-admin-menu' ),
			'email'   => __( 'Email 驗證碼', 'ys-admin-menu' ),
			'backup'  => __( '備援碼', 'ys-admin-menu' ),
			'device'  => __( '記住的裝置', 'ys-admin-menu' ),
			'allow'   => __( '管理員放行一次', 'ys-admin-menu' ),
			'carry'   => '', // 沿用原本的登入，沒有再驗一次。
		];
		return $names[ $method ] ?? $method;
	}

	private static function page_name( string $page ): string {
		$pages = [
			'ys-admin-menu-whitelabel' => __( '白牌與登入設定', 'ys-admin-menu' ),
			'ys-admin-menu-declutter'  => __( '後台精簡', 'ys-admin-menu' ),
			'ys-admin-menu-theme'      => __( '原生選單樣式', 'ys-admin-menu' ),
			'ys-admin-menu-access'     => __( '外掛使用權限', 'ys-admin-menu' ),
		];
		return $pages[ $page ] ?? __( 'YS 選單管理設定', 'ys-admin-menu' );
	}

	/** @param array<string,mixed> $row */
	private static function url( array $row ): string {
		$id   = (string) ( $row['object_id'] ?? '' );
		$type = (string) ( $row['object_type'] ?? '' );
		if ( 'user' === $type ) {
			return (int) $id > 0 && wp_cache_get( (int) $id, 'users' ) ? admin_url( 'user-edit.php?user_id=' . (int) $id ) : '';
		}
		if ( 'ys_settings' === $type && '' !== $id ) {
			return admin_url( 'admin.php?page=' . ( 'ys-admin-menu-access' === $id ? 'ys-admin-menu&tab=access' : sanitize_key( $id ) ) );
		}
		if ( 'remote_backup' === $type ) {
			return admin_url( 'admin.php?page=ys-admin-menu-history&tab=remote' );
		}
		if ( '2fa_settings' === ( $row['event'] ?? '' ) ) {
			return admin_url( 'admin.php?page=ys-admin-menu-two-factor' );
		}
		return '';
	}

	/** @param array<string,mixed> $row @return array<string,string> */
	private static function labels( array $row ): array {
		switch ( (string) ( $row['event'] ?? '' ) ) {
			case 'plugin_settings':
				return YSOwnSettings::field_names( (string) ( $row['object_id'] ?? '' ) );
			case '2fa_settings':
				$labels = [
					'enabled'              => __( '兩步驟登入', 'ys-admin-menu' ),
					'scope'                => __( '誰要用', 'ys-admin-menu' ),
					'methods'              => __( '開放的驗證方式', 'ys-admin-menu' ),
					'grace_days'           => __( '設定期限（天）', 'ys-admin-menu' ),
					'remember_member_days' => __( '一般會員記住裝置（天）', 'ys-admin-menu' ),
					'remember_admin_days'  => __( '後台帳號記住裝置（天）', 'ys-admin-menu' ),
					'email_only_admin'     => __( '後台帳號可以只用 Email 驗證碼', 'ys-admin-menu' ),
					'passkey_login'        => __( '用通行密鑰直接登入', 'ys-admin-menu' ),
					'social_member'        => __( '會員用社群帳號登入時', 'ys-admin-menu' ),
					'woocommerce'          => __( 'WooCommerce 我的帳號', 'ys-admin-menu' ),
					'yscart'               => __( 'YS CART 會員中心', 'ys-admin-menu' ),
					'issuer'               => __( '驗證器 App 上顯示的網站名稱', 'ys-admin-menu' ),
				];
				foreach ( YSSentence::keys( $row ) as $key ) {
					if ( str_starts_with( $key, 'roles.' ) ) {
						$labels[ $key ] = YSReadable::role( substr( $key, 6 ) );
					}
				}
				return $labels;
		}
		return [];
	}
}
