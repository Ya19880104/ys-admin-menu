<?php
/**
 * 接上 WordPress 內建的「匯出／抹除個人資料」（v1.13.0）。
 *
 * 匯出：這個人自己做過的操作。
 * 抹除：紀錄本身留著（誰改了什麼是網站的紀錄，不能因為離職就少一塊），拿掉名稱、Email、IP、瀏覽器；
 * 別人對這個人的帳號做的操作（改角色、重設兩步驟）也一樣，對象改寫成「會員 #編號」。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryPrivacy {

	/** 一次處理幾列（WordPress 會一頁一頁叫）。 */
	private const PAGE = 200;

	private const KEY = 'ys-admin-menu-history';

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'add_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'add_eraser' ] );
	}

	/** @param mixed $list @return mixed */
	public static function add_exporter( $list ) {
		if ( is_array( $list ) ) {
			$list[ self::KEY ] = [ 'exporter_friendly_name' => __( '操作歷史', 'ys-admin-menu' ), 'callback' => [ self::class, 'export' ] ];
		}
		return $list;
	}

	/** @param mixed $list @return mixed */
	public static function add_eraser( $list ) {
		if ( is_array( $list ) ) {
			$list[ self::KEY ] = [ 'eraser_friendly_name' => __( '操作歷史', 'ys-admin-menu' ), 'callback' => [ self::class, 'erase' ] ];
		}
		return $list;
	}

	/**
	 * @param mixed $email
	 * @param mixed $page 從 1 開始。
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$user = self::user( $email );
		$rows = null === $user ? [] : YSHistoryStore::query( [ 'actor_type' => 'user', 'actor_id' => (int) $user->ID ], self::PAGE, ( max( 1, (int) $page ) - 1 ) * self::PAGE );
		$data = [];
		YSHistoryText::prime( $rows );
		foreach ( $rows as $row ) {
			$what   = YSHistoryText::describe( $row );
			$times  = YSHistoryText::times( $row, $what['text'] );
			$fields = [
				[ __( '時間', 'ys-admin-menu' ), YSHistoryText::time( $row['last_at'] ) ],
				[ __( '做了什麼', 'ys-admin-menu' ), $what['text'] . ( '' !== $times ? '（' . $times . '）' : '' ) ],
				[ __( '對象', 'ys-admin-menu' ), $row['object_label'] ],
				[ __( '從哪裡', 'ys-admin-menu' ), YSHistoryText::origin( $row['origin'] ) ],
				[ 'IP', $row['ip'] ],
				[ __( '瀏覽器', 'ys-admin-menu' ), $row['ua'] ],
			];
			$items = [];
			foreach ( $fields as [ $name, $value ] ) {
				if ( '' !== (string) $value ) {
					$items[] = [ 'name' => $name, 'value' => (string) $value ];
				}
			}
			$data[] = [
				'group_id'    => self::KEY,
				'group_label' => __( '操作歷史', 'ys-admin-menu' ),
				'item_id'     => self::KEY . '-' . $row['id'],
				'data'        => $items,
			];
		}
		return [ 'data' => $data, 'done' => count( $rows ) < self::PAGE ];
	}

	/**
	 * @param mixed $email
	 * @param mixed $page 從 1 開始。
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$user = self::user( $email );
		$rows = null === $user ? [] : YSHistoryStore::about_user( (int) $user->ID, self::PAGE, ( max( 1, (int) $page ) - 1 ) * self::PAGE );
		foreach ( $rows as $row ) {
			YSHistoryStore::rewrite( $row['id'], self::without_person( $row, $user ) );
		}
		return [
			'items_removed'  => [] !== $rows,
			'items_retained' => [] !== $rows,
			'messages'       => [] !== $rows && 1 === max( 1, (int) $page ) ? [ __( '操作歷史：紀錄本身留著，已經拿掉名稱、Email、IP 與瀏覽器。', 'ys-admin-menu' ) ] : [],
			'done'           => count( $rows ) < self::PAGE,
		];
	}

	/** @param mixed $email */
	private static function user( $email ): ?\WP_User {
		$user = is_string( $email ) && '' !== $email ? get_user_by( 'email', $email ) : false;
		return $user instanceof \WP_User && $user->ID > 0 ? $user : null;
	}

	/**
	 * 拿掉這個人的資料之後，要寫回去的欄位。
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function without_person( array $row, \WP_User $user ): array {
		$is_actor = (int) $user->ID === $row['actor_id'];
		$about    = 'user' === $row['object_type'] && (string) $user->ID === $row['object_id'];
		$data     = $row['data'];
		$set      = [];
		if ( $is_actor || ( $about && 0 === $row['actor_id'] ) ) { // 還沒登入時對自己帳號做的（例如登入失敗），那個 IP 也可能是他的
			$set = [ 'actor_label' => $is_actor ? '' : $row['actor_label'], 'ip' => '', 'ua' => '' ];
			unset( $data['args']['ips'] );
		}
		if ( $about ) {
			/* translators: %d: user ID */
			$set['object_label'] = sprintf( __( '會員 #%d', 'ys-admin-menu' ), (int) $user->ID );
			foreach ( (array) ( $data['changes'] ?? [] ) as $field => $pair ) {
				if ( YSHistoryMask::is_personal_name( (string) $field ) ) { // 個人資料的前後值不留，留欄位名稱
					unset( $data['changes'][ $field ] );
					$data['fields'][] = (string) $field;
				}
			}
		}
		$words = [ (string) $user->user_email, YSHistoryMask::email( (string) $user->user_email ), (string) $user->user_login, (string) $user->display_name, trim( $user->first_name . ' ' . $user->last_name ), trim( $user->last_name . $user->first_name ) ];
		$words = array_values( array_unique( array_filter( $words, static fn( string $word ): bool => mb_strlen( $word, 'UTF-8' ) > 1 ) ) );
		usort( $words, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( [ 'changes', 'args', 'text' ] as $part ) {
			if ( isset( $data[ $part ] ) ) {
				$data[ $part ] = self::replace( $data[ $part ], $words );
				if ( [] === $data[ $part ] ) {
					unset( $data[ $part ] );
				}
			}
		}
		if ( ! isset( $set['object_label'] ) ) {
			$set['object_label'] = self::replace( $row['object_label'], $words );
		}
		return $set + [ 'data' => $data ];
	}

	/** 內容裡出現的名稱與 Email 換成 ***。只換值，不動欄位名稱。 @param mixed $value @param string[] $words @return mixed */
	private static function replace( $value, array $words ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::replace( $item, $words );
			}
			return $value;
		}
		return is_string( $value ) ? str_replace( $words, '***', $value ) : $value;
	}
}
