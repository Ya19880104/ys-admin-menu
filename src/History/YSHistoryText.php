<?php
/**
 * 把一列紀錄換成人看得懂的字（v1.13.0）。畫面、個人資料匯出、命令列共用；資料表只存代碼。
 *
 * 回傳的都是純文字，輸出的地方自己跳脫。來源的 describe() 出錯時照樣顯示代碼，不會讓整頁打不開。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

final class YSHistoryText {

	/** 這個請求查過的動作群組。 @var array<string,array<string,array{0:string,1:string[]}>> */
	private static array $groups = [];

	/** 來源的類別；不是內建的回 null。 @return null|class-string<YSHistorySource> */
	public static function source( string $id ): ?string {
		foreach ( YSHistory::sources() as $source ) {
			if ( $source::id() === $id ) {
				return $source;
			}
		}
		return null;
	}

	/** 來源的顯示名稱。 */
	public static function source_label( string $id ): string {
		$source = self::source( $id );
		if ( null !== $source ) {
			return $source::label();
		}
		/**
		 * 其他外掛寫進來的紀錄，來源要顯示成什麼名稱。
		 *
		 * @param string $label 預設是來源代碼。
		 * @param string $id    來源代碼。
		 */
		$label = apply_filters( 'ys_admin_menu_history_source_label', $id, $id );
		return is_string( $label ) && '' !== $label ? $label : $id;
	}

	/**
	 * 一個來源的動作群組：代碼 => [ 顯示名稱, 事件代碼 ]。
	 *
	 * @return array<string,array{0:string,1:string[]}>
	 */
	public static function groups( string $source_id ): array {
		if ( ! isset( self::$groups[ $source_id ] ) ) {
			self::$groups[ $source_id ] = [];
			$source                     = self::source( $source_id );
			try {
				foreach ( null !== $source ? $source::groups() : [] as $key => $group ) {
					if ( is_array( $group ) && isset( $group[0], $group[1] ) && is_array( $group[1] ) ) {
						self::$groups[ $source_id ][ (string) $key ] = [ (string) $group[0], array_values( array_filter( $group[1], 'is_string' ) ) ];
					}
				}
			} catch ( \Throwable $e ) {
				self::$groups[ $source_id ] = [];
			}
		}
		return self::$groups[ $source_id ];
	}

	/**
	 * 列一頁之前先讓各來源把那一頁的對象一次查好，逐列 describe() 時就不用各查一次資料庫。
	 * 來源有 prime( array $rows ) 才呼叫，一個來源一次，只給它自己的列。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function prime( array $rows ): void {
		$mine = [];
		foreach ( $rows as $row ) {
			$mine[ (string) $row['source'] ][] = $row;
		}
		foreach ( $mine as $id => $list ) {
			$source = self::source( (string) $id );
			if ( null === $source || ! method_exists( $source, 'prime' ) ) {
				continue;
			}
			try {
				$source::prime( $list );
			} catch ( \Throwable $e ) {
				continue; // 沒查到的對象只是沒有連結，紀錄照樣要看得到
			}
		}
	}

	/**
	 * 做了什麼。
	 *
	 * changes 是前後對照的值：來源的 describe() 有給就用它的（例如把狀態代碼換成名稱），沒給就是存下來的那份。
	 *
	 * @param array<string,mixed> $row
	 * @return array{text:string,url:string,fields:array<string,string>,changes:array<string,array{0:mixed,1:mixed}>}
	 */
	public static function describe( array $row ): array {
		$source = self::source( (string) $row['source'] );
		$args   = (array) ( $row['data']['args'] ?? [] );
		$out    = null;
		if ( null !== $source ) {
			try {
				$out = $source::describe( $row );
			} catch ( \Throwable $e ) {
				$out = null;
			}
		}
		$out  = is_array( $out ) ? $out : [];
		$text = is_string( $out['text'] ?? null ) ? trim( $out['text'] ) : '';
		if ( ! empty( $args['bulk'] ) ) {
			// 太多筆合成的那一列沒有對象，寫動作名稱就好。
			$text = self::group_label( (string) $row['source'], (string) $row['event'] );
		}
		if ( '' === $text ) {
			$text = trim( (string) ( $row['data']['text'] ?? '' ) );
		}
		if ( '' === $text ) {
			$text = self::group_label( (string) $row['source'], (string) $row['event'] );
		}
		$fields = [];
		foreach ( is_array( $out['fields'] ?? null ) ? $out['fields'] : [] as $key => $label ) {
			if ( is_string( $label ) ) {
				$fields[ (string) $key ] = $label;
			}
		}
		return [
			'text'    => $text,
			'url'     => is_string( $out['url'] ?? null ) ? $out['url'] : '',
			'fields'  => $fields,
			'changes' => self::pairs( $out['changes'] ?? null ) ?? self::pairs( $row['data']['changes'] ?? null ) ?? [],
		];
	}

	/** 前後對照；格式不對的回 null。 @param mixed $changes @return null|array<string,array{0:mixed,1:mixed}> */
	private static function pairs( $changes ): ?array {
		if ( ! is_array( $changes ) ) {
			return null;
		}
		$out = [];
		foreach ( $changes as $field => $pair ) {
			if ( ! is_array( $pair ) ) {
				return null;
			}
			$out[ (string) $field ] = [ $pair[0] ?? null, $pair[1] ?? null ];
		}
		return $out;
	}

	/** 事件屬於哪個動作群組；找不到就用代碼。 */
	private static function group_label( string $source, string $event ): string {
		foreach ( self::groups( $source ) as $group ) {
			if ( in_array( $event, $group[1], true ) ) {
				return $group[0];
			}
		}
		return $event;
	}

	/** 次數：只發生一次、或那句話裡已經寫了數量時是空的（整批匯入會給 args.batch）。 @param array<string,mixed> $row */
	public static function times( array $row, string $text = '' ): string {
		$hits = (int) $row['hits'];
		$args = (array) ( $row['data']['args'] ?? [] );
		$n    = number_format_i18n( $hits );
		if ( ! empty( $args['bulk'] ) ) {
			/* translators: %s: number of records */
			return sprintf( __( '同一次操作另外還有 %s 筆', 'ys-admin-menu' ), $n );
		}
		if ( $hits < 2 || ! empty( $args['batch'] ) || 1 === preg_match( '/(?<![\d,])(?:' . $hits . '|' . preg_quote( $n, '/' ) . ')(?![\d,])/u', $text ) ) {
			return '';
		}
		/* translators: %s: number */
		return sprintf( empty( $args['counted'] ) ? __( '共 %s 次', 'ys-admin-menu' ) : __( '共 %s 筆', 'ys-admin-menu' ), $n );
	}

	/** 是誰。 @param array<string,mixed> $row */
	public static function actor( array $row ): string {
		if ( '' !== (string) $row['actor_label'] ) {
			return (string) $row['actor_label'];
		}
		if ( 'system' === $row['actor_type'] ) {
			return __( '系統', 'ys-admin-menu' );
		}
		if ( (int) $row['actor_id'] > 0 ) {
			/* translators: %d: user ID */
			return sprintf( __( '會員 #%d', 'ys-admin-menu' ), (int) $row['actor_id'] );
		}
		return __( '訪客', 'ys-admin-menu' );
	}

	/** 角色名稱；角色已經不在的照代碼。 */
	public static function role( string $role ): string {
		$names = '' !== $role && function_exists( 'wp_roles' ) ? wp_roles()->roles : [];
		return isset( $names[ $role ]['name'] ) ? translate_user_role( (string) $names[ $role ]['name'] ) : $role;
	}

	/** 從哪裡操作。 @return array<string,string> 代碼 => 名稱。 */
	public static function origins(): array {
		return [
			'admin'  => __( '後台', 'ys-admin-menu' ),
			'front'  => __( '前台', 'ys-admin-menu' ),
			'login'  => __( '登入頁', 'ys-admin-menu' ),
			'rest'   => __( '其他程式（REST）', 'ys-admin-menu' ),
			'xmlrpc' => __( '其他程式（XML-RPC）', 'ys-admin-menu' ),
			'cron'   => __( '排程', 'ys-admin-menu' ),
			'cli'    => __( '命令列', 'ys-admin-menu' ),
			'mcp'    => 'YS MCP',
		];
	}

	public static function origin( string $code ): string {
		return self::origins()[ $code ] ?? $code;
	}

	/** 從哪裡操作，加上哪個代理、排程、指令或路徑。後台、前台、登入頁不寫是哪一頁。 @param array<string,mixed> $row */
	public static function origin_detail( array $row ): string {
		$name  = self::origin( (string) $row['origin'] );
		$label = (string) $row['origin_label'];
		return '' === $label || in_array( $row['origin'], [ 'admin', 'front', 'login' ], true ) ? $name : $name . '（' . $label . '）';
	}

	/** 前後對照裡的一個值。 @param mixed $value */
	public static function value( $value ): string {
		if ( null === $value || '' === $value ) {
			return __( '（空白）', 'ys-admin-menu' );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( '是', 'ys-admin-menu' ) : __( '否', 'ys-admin-menu' );
		}
		if ( ! is_scalar( $value ) ) {
			return (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$value = (string) $value;
		// 勾選清單存成 ["上衣","特價"]，換成一般的寫法；其他結構照原樣。
		$list = str_starts_with( $value, '[' ) ? json_decode( $value, true ) : null;
		if ( is_array( $list ) && $list === array_values( array_filter( $list, 'is_scalar' ) ) ) {
			return [] === $list ? __( '（空白）', 'ys-admin-menu' ) : implode( '、', array_map( 'strval', $list ) );
		}
		return $value;
	}

	/** 網站時區的時間。 */
	public static function time( int $utc, string $format = 'Y-m-d H:i:s' ): string {
		return (string) wp_date( $format, $utc );
	}

	/** 搜尋的字對到哪些動作：資料庫存的是代碼，打「登入失敗」也要找得到。 @return string[] 事件代碼。 */
	public static function events_like( string $word ): array {
		$events = [];
		foreach ( YSHistory::sources() as $source ) {
			foreach ( self::groups( $source::id() ) as $group ) {
				// WordPress 只補了 mb_substr()、mb_strlen()；主機沒有 mbstring 時用 stripos()，中文一樣比得到。
				if ( false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $group[0], $word, 0, 'UTF-8' ) : stripos( $group[0], $word ) ) ) {
					$events = array_merge( $events, $group[1] );
				}
			}
		}
		return array_values( array_unique( $events ) );
	}

	/** 瀏覽器字串換成「Chrome 142（Windows）」；認不得就照原樣。 */
	public static function browser( string $ua ): string {
		$name = '';
		foreach ( [ 'Edge' => 'Edg(?:e|A|iOS)?', 'Opera' => 'OPR', 'Samsung Internet' => 'SamsungBrowser', 'LINE' => 'Line', 'Firefox' => '(?:Firefox|FxiOS)', 'Chrome' => '(?:Chrome|CriOS)', 'Safari' => 'Version' ] as $label => $token ) {
			if ( 1 === preg_match( '~\b' . $token . '/(\d+)~', $ua, $m ) ) {
				$name = $label . ' ' . $m[1];
				break;
			}
		}
		$system = '';
		foreach ( [ 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'Mac', 'Linux' => 'Linux' ] as $token => $label ) {
			if ( str_contains( $ua, $token ) ) {
				$system = $label;
				break;
			}
		}
		return '' === $name ? $ua : $name . ( '' !== $system ? '（' . $system . '）' : '' );
	}

	/** 外掛資料夾換成外掛名稱；外掛已經刪掉的照資料夾名稱。 */
	public static function plugin( string $folder ): string {
		if ( function_exists( 'get_plugins' ) ) {
			foreach ( get_plugins() as $file => $plugin ) {
				if ( strtok( (string) $file, '/' ) === $folder || $folder . '.php' === $file ) {
					return (string) ( $plugin['Name'] ?? $folder );
				}
			}
		}
		return $folder;
	}

	/** 清掉這個請求記住的（測試用）。 */
	public static function reset(): void {
		self::$groups = [];
	}
}
