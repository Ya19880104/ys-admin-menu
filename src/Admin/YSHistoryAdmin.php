<?php
/**
 * 「操作歷史」頁（v1.13.0）：紀錄、設定、遠端備份三個分頁。
 *
 * 紀錄只能看、篩選、匯出，不能改也不能單筆刪；清空要重新輸入密碼，而且會留下一筆是誰清空的。
 * 存檔、匯出、清空都送 admin-post.php：先看權限、再看 nonce、再清理。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryDownload;
use YangSheep\AdminMenu\History\YSHistorySchema;
use YangSheep\AdminMenu\History\YSHistorySettings;
use YangSheep\AdminMenu\History\YSHistoryStore;
use YangSheep\AdminMenu\History\YSHistoryText;
use YangSheep\AdminMenu\Remote\YSRemoteBackup;

defined( 'ABSPATH' ) || exit;

final class YSHistoryAdmin {

	public const PAGE_SLUG = 'ys-admin-menu-history';

	/** 分頁。 */
	public const TABS = [ 'log', 'settings', 'remote' ];

	/** 三個動作：admin-post 的 action，也是各自的 nonce。 */
	public const ACTION_SAVE   = 'ys_admin_menu_history_save';
	public const ACTION_EXPORT = 'ys_admin_menu_history_export';
	public const ACTION_CLEAR  = 'ys_admin_menu_history_clear';

	/** 做完之後帶回來的代碼（網址參數）；畫面只認得這幾個。 */
	private const DONE = 'ys_done';

	/** 存設定時清掉了幾筆（網址參數）。 */
	private const CLEANED = 'ys_cleaned';

	private const PER_PAGE = 50;

	/** 清空時密碼打錯幾次之後先停一下、停多久（秒）：免得有人拿這裡來猜密碼。 */
	private const TRIES      = 5;
	private const TRIES_WAIT = 900;

	/** 日期的選項：代碼 => 往前幾天（從網站時區的今天零點算）。 */
	private const PERIODS = [ 'today' => 0, '7' => 6, '30' => 29 ];

	/** 掛存檔、匯出、清空的處理。 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION_SAVE, [ self::class, 'handle_save' ] );
		add_action( 'admin_post_' . self::ACTION_EXPORT, [ self::class, 'handle_export' ] );
		add_action( 'admin_post_' . self::ACTION_CLEAR, [ self::class, 'handle_clear' ] );
		add_filter( 'removable_query_args', [ self::class, 'removable_args' ] );
	}

	/** @param array<string,string|int> $args */
	public static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::PAGE_SLUG ], $args ), admin_url( 'admin.php' ) );
	}

	/** 做完的代碼看過一次就從網址列拿掉，重新整理不會再跳一次「已儲存」。 @param mixed $args @return mixed */
	public static function removable_args( $args ) {
		if ( is_array( $args ) ) {
			$args[] = self::DONE;
			$args[] = self::CLEANED;
		}
		return $args;
	}

	/** 出錯時放在出錯位置的一行紅字。 @return string 已經跳脫的 HTML。 */
	public static function error_line( string $text, string $id = '' ): string {
		return '<p class="ysca-field__error" role="alert"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( $text ) . '</p>';
	}

	public static function render(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足', 'ys-admin-menu' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 只決定顯示什麼，不改任何東西
		$get = wp_unslash( $_GET );
		$tab = is_string( $get['tab'] ?? null ) && in_array( $get['tab'], self::TABS, true ) ? $get['tab'] : 'log';
		// phpcs:enable
		if ( YSAccess::heal_autoload( YSHistorySettings::OPTION ) ) {
			YSHistorySettings::reset();
		}
		wp_enqueue_style( 'ys-admin-menu-history', YS_ADMIN_MENU_PLUGIN_URL . 'assets/css/ys-admin-menu-history.css', [ 'ys-admin-menu-settings', 'dashicons' ], YS_ADMIN_MENU_VERSION );
		wp_enqueue_script( 'ys-admin-menu-history', YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-history.js', [], YS_ADMIN_MENU_VERSION, true );
		YSAdminUi::enqueue_toast();

		$done     = self::done( $get[ self::DONE ] ?? '', $get[ self::CLEANED ] ?? 0 );
		$settings = YSHistorySettings::get();
		$view     = 'log' === $tab ? self::log_view( $get, $settings ) : ( 'settings' === $tab ? self::settings_view( $settings ) : [] );
		include YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/history.php';
	}

	/**
	 * 做完的代碼換成一句話。at＝出錯的位置（原位也要有一行紅字）。
	 *
	 * @param mixed $code
	 * @param mixed $cleaned 清掉了幾筆過期的。
	 * @return null|array{text:string,ok:bool,at:string}
	 */
	private static function done( $code, $cleaned = 0 ): ?array {
		$cleaned = is_numeric( $cleaned ) ? (int) $cleaned : 0;
		$all     = [
			/* translators: %s: number of entries */
			'saved'          => [ $cleaned > 0 ? sprintf( __( '已儲存，清掉 %s 筆過期的紀錄', 'ys-admin-menu' ), number_format_i18n( $cleaned ) ) : __( '已儲存', 'ys-admin-menu' ), true, '' ],
			'saved_later'    => [ __( '已儲存。過期的紀錄會在幾天內自動清掉', 'ys-admin-menu' ), true, '' ],
			'saved_days'     => [ __( '已儲存。保留天數只能填 1 到 90，已經改成最接近的天數', 'ys-admin-menu' ), true, '' ],
			'saved_cleaning' => [ __( '已儲存。過期的紀錄很多，會在接下來幾分鐘分批清完', 'ys-admin-menu' ), true, '' ],
			'save_failed'    => [ __( '沒有存進去，請再按一次「儲存」', 'ys-admin-menu' ), false, 'save' ],
			'no_table'       => [ __( '設定已儲存，但資料表建不起來，現在不會記錄。請主機商確認資料庫帳號可以建立資料表，再按一次「儲存」', 'ys-admin-menu' ), false, 'save' ],
			'cleared'        => [ __( '已清空', 'ys-admin-menu' ), true, '' ],
			'no_password'    => [ __( '請輸入你的登入密碼', 'ys-admin-menu' ), false, 'clear' ],
			'bad_password'   => [ __( '密碼不對，沒有清空。請再輸入一次', 'ys-admin-menu' ), false, 'clear' ],
			'too_many'       => [ __( '密碼錯太多次，請 15 分鐘後再試', 'ys-admin-menu' ), false, 'clear' ],
			'clear_failed'   => [ __( '還沒清完，資料庫正在忙。請過幾分鐘再清一次', 'ys-admin-menu' ), false, 'clear' ],
			'export_failed'  => [ __( '匯出到一半失敗，沒有產生檔案。請縮小日期範圍再試一次', 'ys-admin-menu' ), false, 'export' ],
		];
		return is_string( $code ) && isset( $all[ $code ] ) ? array_combine( [ 'text', 'ok', 'at' ], $all[ $code ] ) : null;
	}

	/* ── 紀錄 ── */

	/**
	 * 網址上的篩選條件清理成固定的幾項；沒有選的是空字串。
	 *
	 * @param array<string,mixed> $get 已經 wp_unslash()。
	 * @return array{s:string,when:string,from:string,to:string,source:string,who:string,act:string,origin:string,level:string,object:string}
	 */
	public static function clean_filters( array $get ): array {
		$text = static function ( string $key, int $max = 100 ) use ( $get ): string {
			return is_string( $get[ $key ] ?? null ) ? trim( sanitize_text_field( mb_substr( $get[ $key ], 0, $max, 'UTF-8' ) ) ) : '';
		};
		$code = static function ( string $key, string $pattern ) use ( $get ): string {
			return is_string( $get[ $key ] ?? null ) && 1 === preg_match( $pattern, $get[ $key ] ) ? $get[ $key ] : '';
		};
		$out  = [
			's'      => $text( 's' ),
			'when'   => $code( 'when', '/^(today|7|30|custom)$/D' ),
			'from'   => self::clean_date( $get['from'] ?? '' ),
			'to'     => self::clean_date( $get['to'] ?? '' ),
			'source' => $code( 'source', '/^[a-z0-9_-]{1,32}$/D' ),
			'who'    => $code( 'who', '/^(system|guest|member|[1-9]\d{0,18})$/D' ),
			'act'    => $code( 'act', '/^[a-z0-9_-]{1,32}\.[A-Za-z0-9_-]{1,64}$/D' ),
			'origin' => $code( 'origin', '/^(' . implode( '|', array_keys( YSHistoryText::origins() ) ) . ')$/D' ),
			'level'  => $code( 'level', '/^(notice|warning)$/D' ),
			'object' => $text( 'object', 105 ),
		];
		if ( 'custom' !== $out['when'] || ( '' === $out['from'] && '' === $out['to'] ) ) {
			$out['when'] = 'custom' === $out['when'] ? '' : $out['when'];
			$out['from'] = '';
			$out['to']   = '';
		}
		// 來源改了、動作還是別的來源的：以來源為準。
		if ( '' !== $out['source'] && '' !== $out['act'] && ! str_starts_with( $out['act'], $out['source'] . '.' ) ) {
			$out['act'] = '';
		}
		if ( 1 !== preg_match( '/^[a-z0-9_-]{1,40}:.{1,64}$/Du', $out['object'] ) ) {
			$out['object'] = '';
		}
		return $out;
	}

	/** @param mixed $date */
	private static function clean_date( $date ): string {
		return is_string( $date ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $date : '';
	}

	/**
	 * 換成 YSHistoryStore 的查詢條件。日期是網站時區的日子。
	 *
	 * @param array<string,string> $f clean_filters() 的結果。
	 * @return array<string,mixed>
	 */
	public static function store_filters( array $f ): array {
		$out  = [];
		$zone = wp_timezone();
		$day  = static function ( string $date, string $move = '' ) use ( $zone ): int {
			return ( new \DateTimeImmutable( $date . ' 00:00:00', $zone ) )->modify( '' !== $move ? $move : '+0 day' )->getTimestamp();
		};
		if ( isset( self::PERIODS[ $f['when'] ] ) ) {
			$out['from'] = $day( 'today', '-' . self::PERIODS[ $f['when'] ] . ' day' );
		}
		if ( '' !== $f['from'] ) {
			$out['from'] = $day( $f['from'] );
		}
		if ( '' !== $f['to'] ) {
			$out['to'] = $day( $f['to'], '+1 day' ); // 含那一整天
		}
		if ( '' !== $f['s'] ) {
			$out['search'] = $f['s'];
			foreach ( YSHistoryStore::terms( $f['s'] ) as $term ) {
				$out['search_events'][ $term ] = YSHistoryText::events_like( $term );
			}
		}
		if ( '' !== $f['source'] ) {
			$out['source'] = $f['source'];
		}
		if ( '' !== $f['act'] ) {
			[ $source, $group ] = explode( '.', $f['act'], 2 );
			$out['source']      = $source;
			$out['events']      = YSHistoryText::groups( $source )[ $group ][1] ?? [ $group ];
		}
		if ( 'member' === $f['who'] ) {
			$out['members'] = true;
		} elseif ( 'system' === $f['who'] || 'guest' === $f['who'] ) {
			$out['actor_type'] = $f['who'];
		} elseif ( '' !== $f['who'] ) {
			$out['actor_id'] = (int) $f['who'];
		}
		if ( '' !== $f['origin'] ) {
			$out['origin'] = $f['origin'];
		}
		if ( '' !== $f['level'] ) {
			$out['level'] = 'notice' === $f['level'] ? [ 'notice', 'warning' ] : [ 'warning' ];
		}
		if ( '' !== $f['object'] ) {
			[ $out['object_type'], $out['object_id'] ] = explode( ':', $f['object'], 2 );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $get
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private static function log_view( array $get, array $settings ): array {
		$f     = self::clean_filters( $get );
		$where = self::store_filters( $f );
		$page  = max( 1, min( 100000, is_scalar( $get['paged'] ?? 1 ) ? (int) ( $get['paged'] ?? 1 ) : 1 ) );
		$rows  = YSHistoryStore::query( $where, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		// 這一頁沒有滿就已經知道總共幾筆，不用再數一次。
		$total = count( $rows ) < self::PER_PAGE && ( 1 === $page || [] !== $rows ) ? ( $page - 1 ) * self::PER_PAGE + count( $rows ) : YSHistoryStore::count( $where );
		$max   = YSHistoryStore::COUNT_MAX;

		$list    = [];
		$objects = [];
		YSHistoryText::prime( $rows );
		foreach ( $rows as $row ) {
			$list[] = self::row_view( $row, '' !== $f['object'] );
			$objects[ $row['object_type'] . ':' . $row['object_id'] ] ??= $row['object_label']; // 最近的在前：改過名稱的用最新的
		}
		if ( '' !== $f['object'] && ! isset( $objects[ $f['object'] ] ) ) { // 篩到一筆都不剩時，標題照樣是名稱不是代碼
			$one                     = YSHistoryStore::query( self::store_filters( self::clean_filters( [ 'object' => $f['object'] ] ) ), 1 );
			$objects[ $f['object'] ] = $one[0]['object_label'] ?? '';
		}
		$active = array_filter( $f, 'strlen' );
		return [
			'f'       => $f,
			'args'    => $active,
			'rows'    => $list,
			'total'   => $total,
			'capped'  => $total > $max,
			'count'   => $total > $max
				/* translators: %s: number */
				? sprintf( __( '超過 %s 筆', 'ys-admin-menu' ), number_format_i18n( $max ) )
				/* translators: %s: number */
				: sprintf( __( '共 %s 筆', 'ys-admin-menu' ), number_format_i18n( $total ) ),
			'page'    => $page,
			'pages'   => (int) ceil( min( $total, $max ) / self::PER_PAGE ),
			'object'  => '' !== $f['object'] ? ( '' !== (string) ( $objects[ $f['object'] ] ?? '' ) ? (string) $objects[ $f['object'] ] : $f['object'] ) : '',
			'more'    => '' !== $f['origin'] || '' !== $f['level'],
			'sources' => self::source_choices( $f ),
			'actors'  => self::actor_choices( $f ),
			'actions' => self::action_choices(),
			'enabled' => (bool) $settings['enabled'],
			'ready'   => YSHistorySchema::is_ready(),
		];
	}

	/**
	 * 一列要顯示的東西；全部是純文字，模板負責跳脫。
	 *
	 * @param array<string,mixed> $row
	 * @param bool                $single 正在看單一對象：標題就是它的名稱。
	 * @return array<string,mixed>
	 */
	private static function row_view( array $row, bool $single = false ): array {
		$what    = YSHistoryText::describe( $row );
		$data    = $row['data'];
		$args    = (array) ( $data['args'] ?? [] );
		$changes = [];
		foreach ( $what['changes'] as $field => $pair ) {
			$changes[] = [
				'label' => (string) ( $what['fields'][ $field ] ?? $field ),
				'old'   => YSHistoryText::value( $pair[0] ),
				'new'   => YSHistoryText::value( $pair[1] ),
			];
		}
		$names = array_map(
			static function ( $field ) use ( $what ): string {
				return (string) ( $what['fields'][ $field ] ?? $field );
			},
			array_filter( (array) ( $data['fields'] ?? [] ), 'is_scalar' )
		);
		if ( ! empty( $data['more'] ) ) {
			/* translators: %s: number */
			$names[] = sprintf( __( '另外 %s 個欄位', 'ys-admin-menu' ), number_format_i18n( (int) $data['more'] ) );
		}

		$from = YSHistoryText::origin_detail( $row );
		$ips  = array_values( array_filter( array_map( 'strval', array_filter( (array) ( $args['ips'] ?? [] ), 'is_scalar' ) ) ) );
		$info = [
			// 清單上已經有時間；合併了好幾次的才需要寫從什麼時候開始。
			__( '第一次', 'ys-admin-menu' )       => $row['hits'] > 1 && $row['created_at'] < $row['last_at'] ? YSHistoryText::time( $row['created_at'], 'Y-m-d H:i' ) : '',
			__( '角色', 'ys-admin-menu' )         => YSHistoryText::role( $row['actor_role'] ),
			__( '來源', 'ys-admin-menu' )         => YSHistoryText::source_label( $row['source'] ),
			__( '從哪裡', 'ys-admin-menu' )       => YSHistoryText::origin( $row['origin'] ) !== $from ? $from : '', // 跟清單上一樣的不再寫一次
			__( '由哪個外掛造成', 'ys-admin-menu' ) => is_string( $args['via'] ?? null ) && '' !== $args['via'] ? YSHistoryText::plugin( $args['via'] ) : '',
			__( '最近幾個 IP', 'ys-admin-menu' )  => count( $ips ) > 1 ? implode( '、', array_reverse( $ips ) ) : '',
			'IP'                                  => count( $ips ) > 1 ? '' : ( $ips[0] ?? $row['ip'] ),
			__( '瀏覽器', 'ys-admin-menu' )       => YSHistoryText::browser( $row['ua'] ),
		];
		if ( null === YSHistoryText::source( $row['source'] ) ) {
			// 其他外掛寫進來的：沒有自己的說明文字，附的資料照樣列出來。
			foreach ( array_diff_key( $args, array_flip( [ 'via', 'ips', 'bulk', 'counted', 'batch' ] ) ) as $key => $value ) {
				$info[ (string) $key ] = YSHistoryText::value( $value );
			}
		}
		return [
			'id'      => $row['id'],
			'time'    => YSHistoryText::time( $row['last_at'], 'Y-m-d H:i' ),
			'iso'     => gmdate( 'c', $row['last_at'] ),
			'exact'   => YSHistoryText::time( $row['last_at'] ),
			'actor'   => YSHistoryText::actor( $row ),
			'text'    => $single ? [ $what['text'], '', '' ] : self::with_name( $what['text'], $row ),
			'times'   => YSHistoryText::times( $row, $what['text'] ),
			'warning' => 'warning' === $row['level'],
			'link'    => self::url( [ 'object' => rawurlencode( $row['object_type'] . ':' . $row['object_id'] ) ] ),
			'url'     => $what['url'],
			'origin'  => YSHistoryText::origin( $row['origin'] ),
			'changes' => $changes,
			'names'   => $names,
			'info'    => array_filter( array_map( 'strval', $info ), 'strlen' ),
		];
	}

	/**
	 * 對象的名稱只寫一次：句子裡的那個做成連結，點下去看它的全部紀錄；句子沒有寫到的放在最前面。對象就是操作者自己時不再寫。
	 *
	 * @param array<string,mixed> $row
	 * @return array{0:string,1:string,2:string} 名稱前面的字、要做成連結的名稱（沒有就是空的）、名稱後面的字。
	 */
	private static function with_name( string $text, array $row ): array {
		$name = (string) $row['object_label'];
		$bare = '' === $name; // 沒有名稱的，句子裡寫的是編號。
		$name = $bare ? '#' . $row['object_id'] : $name;
		$at   = strpos( $text, '「' . $name . '」' );
		if ( false !== $at ) {
			$at += strlen( '「' );
		} elseif ( $bare ) {
			return [ $text, '', '' ];
		} elseif ( 1 === preg_match( '/(?<![A-Za-z0-9])' . preg_quote( $name, '/' ) . '(?![A-Za-z0-9])/u', $text, $found, PREG_OFFSET_CAPTURE ) ) {
			$at = $found[0][1];
		} elseif ( 'user' === $row['object_type'] && (int) $row['actor_id'] > 0 && (int) $row['object_id'] === (int) $row['actor_id'] ) {
			return [ $text, '', '' ];
		} else {
			$at   = 0;
			$text = $name . ' ' . $text;
		}
		if ( '' === $row['object_type'] || '' === $row['object_id'] ) {
			return [ $text, '', '' ];
		}
		return [ substr( $text, 0, $at ), $name, substr( $text, $at + strlen( $name ) ) ];
	}

	/** 來源的選項：裝了的，加上有紀錄的。 @param array<string,string> $f @return array<string,string> */
	private static function source_choices( array $f ): array {
		$out     = [];
		$present = YSHistoryStore::sources();
		foreach ( YSHistory::sources() as $source ) {
			if ( $source::available() || in_array( $source::id(), $present, true ) || $source::id() === $f['source'] ) {
				$out[ $source::id() ] = YSHistoryText::source_label( $source::id() );
			}
		}
		foreach ( array_merge( $present, array_filter( [ $f['source'] ] ) ) as $id ) {
			$out[ $id ] = $out[ $id ] ?? YSHistoryText::source_label( $id );
		}
		return $out;
	}

	/** 操作者的選項：代碼或編號 => 名稱。 @param array<string,string> $f @return array<int|string,string> */
	private static function actor_choices( array $f ): array {
		$out = [];
		foreach ( YSHistoryStore::actors() as $actor ) {
			$out[ $actor['id'] ] = $actor['label'];
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		$out['member'] = __( '會員', 'ys-admin-menu' );
		$out['guest']  = __( '訪客', 'ys-admin-menu' );
		$out['system'] = __( '系統', 'ys-admin-menu' );
		if ( '' !== $f['who'] && ! isset( $out[ $f['who'] ] ) ) {
			$out[ $f['who'] ] = YSHistoryText::actor( [ 'actor_label' => '', 'actor_type' => 'user', 'actor_id' => (int) $f['who'] ] );
		}
		return $out;
	}

	/** 動作的選項，依來源分組。 @return array<string,array{label:string,items:array<string,string>}> */
	private static function action_choices(): array {
		$out = [];
		foreach ( YSHistory::sources() as $source ) {
			$groups = $source::available() ? YSHistoryText::groups( $source::id() ) : [];
			if ( [] === $groups ) {
				continue;
			}
			$items = [];
			foreach ( $groups as $key => $group ) {
				$items[ $source::id() . '.' . $key ] = $group[0];
			}
			$out[ $source::id() ] = [ 'label' => YSHistoryText::source_label( $source::id() ), 'items' => $items ];
		}
		return $out;
	}

	/* ── 設定 ── */

	/** @param array<string,mixed> $settings @return array<string,mixed> */
	private static function settings_view( array $settings ): array {
		$sources = [];
		foreach ( YSHistory::sources() as $source ) {
			$sources[] = [
				'id'        => $source::id(),
				'label'     => $source::label(),
				'available' => $source::available(),
				'on'        => ! in_array( $source::id(), $settings['off'], true ),
			];
		}
		$totals = YSHistoryStore::totals();
		$health = YSHistoryStore::health();
		return [
			'settings' => $settings,
			'sources'  => $sources,
			'rows'     => number_format_i18n( $totals['rows'] ),
			'oldest'   => $totals['oldest'] > 0 ? YSHistoryText::time( $totals['oldest'], 'Y-m-d H:i' ) : '',
			'lost'     => $health['lost'],
			'lost_at'  => $health['last_lost_at'] > 0 ? YSHistoryText::time( $health['last_lost_at'], 'Y-m-d H:i' ) : '',
			'max_rows' => number_format_i18n( $settings['max_rows'] ),
			'pending'  => null !== self::pending_since(),
		];
	}

	private static function pending_since(): ?int {
		try {
			return YSRemoteBackup::pending_since();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/* ── 動作 ── */

	/** 權限與 nonce；沒過就停在這裡。 @return array<string,mixed> 已經 wp_unslash() 的表單。 */
	private static function authorize( string $action ): array {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足。', 'ys-admin-menu' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $action );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 各處理函式逐欄清理
		return is_array( $post ) ? $post : [];
	}

	/** @param array<string,string|int> $args */
	private static function back( string $done, array $args, string $anchor = '' ): void {
		wp_safe_redirect( self::url( $args + [ self::DONE => $done ] ) . $anchor );
		exit;
	}

	/** 存設定。 */
	public static function handle_save(): void {
		$post = self::authorize( self::ACTION_SAVE );
		$old  = YSHistorySettings::get();
		$on   = is_array( $post['sources'] ?? null ) ? array_map( 'strval', array_filter( $post['sources'], 'is_scalar' ) ) : [];
		$off  = $old['off'];
		foreach ( YSHistory::sources() as $source ) {
			$id = $source::id();
			// 沒裝的外掛在畫面上是灰的、不會送出來：照原本的，不要因為這次沒裝就變成關閉。
			if ( $source::available() ) {
				$off = in_array( $id, $on, true ) ? array_values( array_diff( $off, [ $id ] ) ) : array_values( array_unique( array_merge( $off, [ $id ] ) ) );
			}
		}
		$days = is_scalar( $post['days'] ?? null ) && is_numeric( $post['days'] ) ? (int) $post['days'] : $old['days'];
		$done = YSHistory::configure(
			[
				'enabled'       => ! empty( $post['enabled'] ),
				'member_logins' => ! empty( $post['member_logins'] ),
				'off'           => $off,
				'days'          => $days,
				'max_rows'      => $old['max_rows'],
			]
		);
		$code = 'saved';
		if ( ! $done['saved'] ) {
			$code = 'save_failed';
		} elseif ( $done['settings']['enabled'] && ! $done['ready'] ) {
			$code = 'no_table';
		} elseif ( $done['settings']['days'] !== $days ) {
			$code = 'saved_days';
		} elseif ( ! $done['done'] ) {
			$code = 'saved_cleaning';
		} elseif ( ! empty( $done['later'] ) ) {
			$code = 'saved_later';
		}
		self::back( $code, [ 'tab' => 'settings' ] + ( 'saved' === $code && $done['deleted'] > 0 ? [ self::CLEANED => $done['deleted'] ] : [] ) );
	}

	/** 匯出目前篩選的結果。先寫到暫存檔，確定整份都好了才開始下載：中途出錯不會給人一份缺了一半的檔案。 */
	public static function handle_export(): void {
		$post   = self::authorize( self::ACTION_EXPORT );
		$f      = self::clean_filters( $post );
		$active = array_map( 'rawurlencode', array_filter( $f, 'strlen' ) );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions -- 有些主機不准改，不准就照主機的
		}
		$name = 'ys-history-' . sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . wp_date( 'Ymd-His' ) . '.csv';
		if ( ! YSHistoryDownload::send( self::store_filters( $f ), $name ) ) {
			self::back( 'export_failed', $active );
		}
		exit;
	}

	/** 清空：重新輸入密碼，清完留一筆是誰清空的。 */
	public static function handle_clear(): void {
		$post     = self::authorize( self::ACTION_CLEAR );
		$back     = static function ( string $done ): void {
			self::back( $done, [ 'tab' => 'settings' ], '#ys-am-h-clear' ); // 回到這一塊，結果才看得到
		};
		$user     = wp_get_current_user();
		$password = is_string( $post['password'] ?? null ) ? $post['password'] : '';
		$key      = 'ys_admin_menu_history_tries_' . (int) $user->ID;
		$tries    = (int) get_transient( $key );
		if ( $tries >= self::TRIES ) {
			$back( 'too_many' );
		}
		if ( '' === $password ) {
			$back( 'no_password' );
		}
		// WordPress 登入時比的是還沒 unslash 的密碼（wp_signon 用加過反斜線的），兩種都算對，跟登入一致。
		if ( ! wp_check_password( $password, $user->user_pass, $user->ID ) && ! wp_check_password( wp_slash( $password ), $user->user_pass, $user->ID ) ) {
			set_transient( $key, $tries + 1, self::TRIES_WAIT );
			$back( $tries + 1 >= self::TRIES ? 'too_many' : 'bad_password' );
		}
		delete_transient( $key );
		$back( YSHistorySchema::ensure( true ) && YSHistory::clear( true ) >= 0 ? 'cleared' : 'clear_failed' );
	}
}
