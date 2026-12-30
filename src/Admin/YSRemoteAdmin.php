<?php
/**
 * 「操作歷史」頁的「遠端備份」分頁（v1.13.0）。
 *
 * 每個按鈕都走同一個入口（handle()）：有 JavaScript 時用 admin-ajax，不換頁、直接換掉畫面上的那一塊；
 * 沒有 JavaScript 時用 admin-post 送出表單，做完轉回這一頁。兩邊做的事一樣。
 *
 * @package YangSheep\AdminMenu\Admin
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Admin;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\Remote\YSFtpTarget;
use YangSheep\AdminMenu\Remote\YSGoogleAuth;
use YangSheep\AdminMenu\Remote\YSRemoteBackup;
use YangSheep\AdminMenu\Remote\YSRemoteClock;
use YangSheep\AdminMenu\Remote\YSRemoteErrors;
use YangSheep\AdminMenu\Remote\YSRemoteSchema;
use YangSheep\AdminMenu\Remote\YSRemoteSettings;
use YangSheep\AdminMenu\Remote\YSRemoteUploads;
use YangSheep\AdminMenu\Security\YSSecretBox;

defined( 'ABSPATH' ) || exit;

final class YSRemoteAdmin {

	public const ACTION = 'ys_admin_menu_remote';

	/** 備份紀錄一頁幾天。 */
	private const PER_PAGE = 15;

	/** 按「立即上傳」時，一個請求最多做幾秒；沒做完的由畫面接著要。 */
	private const RUN_SECONDS = 15;

	/** 沒有 JavaScript 時，做完的結果留給下一個畫面顯示（每個人各自一份，5 分鐘）。 */
	private const FLASH = 'ys_am_remote_flash_';

	/** 掛存檔、測試連線、立即上傳、Google 連線的處理。 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle_ajax' ] );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle_post' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ], 20 );
		if ( YSRemoteSettings::enabled() ) {
			add_action( 'admin_notices', [ self::class, 'print_notice' ] );
		}
	}

	private static function is_tab(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 只看目前在哪一頁
		return YSHistoryAdmin::PAGE_SLUG === ( $_GET['page'] ?? '' ) && 'remote' === ( $_GET['tab'] ?? '' );
		// phpcs:enable
	}

	public static function enqueue(): void {
		if ( ! self::is_tab() || ! YSAccess::can_manage() ) {
			return;
		}
		wp_enqueue_style( 'ys-admin-menu-remote', YS_ADMIN_MENU_PLUGIN_URL . 'assets/css/ys-admin-menu-remote.css', [ 'ys-admin-ui' ], YS_ADMIN_MENU_VERSION );
		YSAdminUi::enqueue_toast();
		wp_enqueue_script( 'ys-admin-menu-remote', YS_ADMIN_MENU_PLUGIN_URL . 'assets/js/ys-admin-menu-remote.js', [ 'ys-admin-menu-toast' ], YS_ADMIN_MENU_VERSION, true );
	}

	/** 連續失敗、授權失效、空間滿了：在後台其他頁面提醒。這一頁自己就有寫，不重複。 */
	public static function print_notice(): void {
		if ( self::is_tab() || ! YSAccess::can_manage() ) {
			return;
		}
		$text = YSRemoteBackup::warning();
		if ( '' !== $text ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s%2$s <a href="%3$s">%4$s</a></p></div>',
				esc_html__( '操作歷史的遠端備份沒有成功。', 'ys-admin-menu' ),
				esc_html( $text ),
				esc_url( YSHistoryAdmin::url( [ 'tab' => 'remote' ] ) ),
				esc_html__( '去處理', 'ys-admin-menu' )
			);
		}
	}

	/* ─────────────────────────── 入口 ─────────────────────────── */

	public static function handle_ajax(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_send_json_error( [ 'message' => __( '權限不足。', 'ys-admin-menu' ) ], 403 );
		}
		if ( ! check_ajax_referer( self::ACTION, '_wpnonce', false ) ) {
			wp_send_json_error( [ 'message' => __( '這個畫面放太久了，請重新整理後再試一次。', 'ys-admin-menu' ) ], 403 );
		}
		$result            = self::handle( self::input() );
		$result['html']    = self::parts( $result );
		$result['values']  = self::field_values();
		$result['secrets'] = [ 'ftp_password' => self::secret_hint( 'ftp_password' ), 's3_secret' => self::secret_hint( 's3_secret' ), 'google_client_secret' => self::secret_hint( 'google_client_secret' ) ];
		wp_send_json_success( $result );
	}

	public static function handle_post(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足。', 'ys-admin-menu' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::ACTION );
		$result = self::handle( self::input() );
		set_transient( self::FLASH . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( YSHistoryAdmin::url( [ 'tab' => 'remote' ] ) );
		exit;
	}

	/** @return array<string,mixed> */
	private static function input(): array {
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 兩個入口都先驗過 nonce；值由 YSRemoteSettings::sanitize() 逐欄清理
		return is_array( $post ) ? $post : [];
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{ok:bool,message:string,error:string,note?:string,google_error?:string,typed?:bool,test?:array<string,mixed>,pending?:bool,reload?:bool,left?:int}
	 *         message：右下角的提示。error：出錯時留在原位的紅字。
	 */
	private static function handle( #[\SensitiveParameter] array $post ): array {
		$do = is_string( $post['do'] ?? null ) ? $post['do'] : '';
		if ( ! YSSecretBox::available() ) {
			return self::result( false, __( '沒有儲存', 'ys-admin-menu' ), __( '這台主機的 PHP 沒有 sodium 加密功能，不能安全保存密碼。請主機商開啟後再設定。', 'ys-admin-menu' ) );
		}
		switch ( $do ) {
			case 'save':
				return self::save( $post, false );
			case 'test':
				return self::save( $post, true );
			case 'run':
				return self::run( ! empty( $post['first'] ) );
			case 'google_start':
				if ( 'connected' === YSGoogleAuth::status() ) {
					return [ 'reload' => true ] + self::result( true, '' ); // 舊畫面：別的分頁已經連好了，不要動到它
				}
				$wrong = self::store_client( $post );
				if ( null !== $wrong ) {
					return [ 'typed' => true ] + self::google_failed( $wrong );
				}
				$started = YSGoogleAuth::start();
				return is_wp_error( $started ) ? self::google_failed( $started ) : self::result( true, '' );
			case 'google_poll':
				return self::google_poll( $post );
			case 'google_cancel':
				YSGoogleAuth::cancel();
				return self::result( true, '' );
			case 'google_disconnect':
				YSGoogleAuth::disconnect();
				self::record( 'remote_disconnected', __( '解除了 Google 雲端硬碟的連線', 'ys-admin-menu' ), [ 'level' => 'notice' ] );
				return self::result( true, __( '已解除連線，雲端硬碟裡的檔案還在', 'ys-admin-menu' ) );
		}
		return self::result( false, __( '沒有做任何事', 'ys-admin-menu' ), __( '這個畫面放太久了，請重新整理後再試一次。', 'ys-admin-menu' ) );
	}

	/** @return array{ok:bool,message:string,error:string} */
	private static function result( bool $ok, string $message, string $error = '' ): array {
		return [ 'ok' => $ok, 'message' => $message, 'error' => $error ];
	}

	/** 連線 Google 沒成功：紅字放在「連線」按鈕旁邊，不放到下面的結果區。 @return array<string,mixed> */
	private static function google_failed( \WP_Error $error ): array {
		return [ 'ok' => false, 'message' => __( '沒有連線', 'ys-admin-menu' ), 'error' => '', 'google_error' => $error->get_error_message() ];
	}

	/* ─────────────────────────── 儲存與測試 ─────────────────────────── */

	/**
	 * @param array<string,mixed> $post
	 * @return array<string,mixed> 天數變短時多一個 note：放在結果區的灰字。
	 */
	private static function save( #[\SensitiveParameter] array $post, bool $test ): array {
		$before = YSRemoteSettings::get()['keep'];
		$wrong  = null;
		if ( null !== YSGoogleAuth::waiting() || 'connected' === YSGoogleAuth::status() ) {
			unset( $post['google'], $post['google_client_secret'] ); // 這兩種狀態畫面上沒有這兩欄，有送來的是連線前就打開的舊畫面
		} elseif ( isset( $post['google'] ) ) {
			$wrong = self::wrong_client( $post );
			if ( null !== $wrong ) {
				unset( $post['google'], $post['google_client_secret'] );
				$wrong = 'google' === ( $post['target'] ?? '' ) ? $wrong : null; // 選別的目的地時那一欄是藏起來的，不為它說沒存好
			}
		}
		$secret  = $post['google_client_secret'] ?? '';
		$changed = self::store( $post );
		// 授權失效時換了密鑰、或按了測試：問 Google 一次才知道好了沒，還沒確認之前照樣顯示失效。
		$google = 'google' === YSRemoteSettings::get()['target'];
		$typed  = is_string( $secret ) && '' !== trim( $secret );
		$asked  = 'lost' === YSGoogleAuth::status() && ( $typed || ( $test && $google ) ) ? YSGoogleAuth::token( true ) : null;
		$result = self::after_save( $changed, $test );
		if ( is_wp_error( $asked ) && ( $google || $result['ok'] ) ) {
			$why    = 'server_busy' === $asked->get_error_code() ? YSRemoteErrors::make( 'google_down' ) : $asked; // 說這一次的原因，不是以前記著的
			$result = [ 'ok' => false, 'error' => '', 'message' => $test && $google ? __( '連線沒有成功', 'ys-admin-menu' ) : __( '已儲存，但 Google 還連不上', 'ys-admin-menu' ), 'google_error' => $why->get_error_message() ] + $result;
		}
		if ( null !== $wrong ) {
			$result = [ 'ok' => false, 'message' => __( '已儲存，但用戶端 ID 的格式不對', 'ys-admin-menu' ), 'google_error' => $wrong->get_error_message(), 'typed' => true ] + $result;
		}
		$keep    = YSRemoteSettings::get()['keep'];
		if ( YSRemoteSettings::enabled() && $keep > 0 && ( 0 === $before || $keep < $before ) ) {
			/* translators: %d: number of days */
			$result['note'] = sprintf( __( '下次上傳會刪掉遠端 %d 天以前的檔案。', 'ys-admin-menu' ), $keep );
		}
		return $result;
	}

	/** 存好之後：要不要測連線、能不能用。 @return array<string,mixed> */
	private static function after_save( bool $changed, bool $test ): array {
		$enabled = YSRemoteSettings::enabled();
		$target  = YSRemoteBackup::target();
		$ready   = '' !== $target::unavailable_reason() ? YSRemoteErrors::make( 'unavailable', [ $target::unavailable_reason() ] ) : $target::configured();

		if ( ( $enabled || $test ) && ! YSRemoteSchema::ensure() ) {
			return self::result( false, __( '已儲存，但還不能上傳', 'ys-admin-menu' ), YSRemoteErrors::make( 'no_table' )->get_error_message() );
		}
		if ( ! $test && ! $enabled ) {
			return self::result( true, __( '已儲存', 'ys-admin-menu' ) );
		}
		if ( is_wp_error( $ready ) ) {
			return self::result( false, $test ? __( '還不能測試', 'ys-admin-menu' ) : __( '已儲存，但還不能上傳', 'ys-admin-menu' ), $ready->get_error_message() );
		}
		// 開著的時候換了主機、帳號或資料夾：順便測一次，不用等到半夜才發現連不上。
		if ( ! $test && ! $changed ) {
			return self::result( true, __( '已儲存', 'ys-admin-menu' ) );
		}
		$report         = YSRemoteBackup::test( $test );
		$result         = self::result( $report['ok'], $report['ok'] ? ( $test ? __( '連線成功', 'ys-admin-menu' ) : __( '已儲存，連線成功', 'ys-admin-menu' ) ) : __( '連線沒有成功', 'ys-admin-menu' ) );
		$result['test'] = $report;
		return $result;
	}

	/**
	 * 存表單，回傳目的地的連線資料有沒有變。
	 *
	 * @param array<string,mixed> $post
	 */
	private static function store( #[\SensitiveParameter] array $post ): bool {
		$raw = [
			'enabled' => ! empty( $post['enabled'] ),
			'target'  => $post['target'] ?? '',
			'keep'    => self::keep_days( $post ),
			'ftp'     => $post['ftp'] ?? [],
			's3'      => $post['s3'] ?? [],
			'google'  => $post['google'] ?? YSRemoteSettings::get()['google'], // 連線之後畫面上沒有這一欄
		];
		$secrets = [];
		foreach ( [ 'ftp_password', 's3_secret', 'google_client_secret' ] as $name ) {
			$secrets[ $name ] = is_string( $post[ $name ] ?? null ) ? $post[ $name ] : '';
		}
		$secrets['s3_secret']            = trim( $secrets['s3_secret'] );
		$secrets['google_client_secret'] = trim( $secrets['google_client_secret'] );
		$saved                           = YSRemoteSettings::save( $raw, $secrets );
		if ( $saved['after']['enabled'] && ! $saved['before']['enabled'] ) {
			YSRemoteBackup::mark_start();
		}
		YSRemoteBackup::ensure_schedule();
		self::record_changes( $saved['before'], $saved['after'], $saved['secrets'] );

		$target = $saved['after']['target'];
		return $saved['before']['enabled'] !== $saved['after']['enabled']
			|| $saved['before']['target'] !== $target
			|| ( isset( $saved['after'][ $target ] ) && $saved['before'][ $target ] !== $saved['after'][ $target ] )
			|| in_array( [ 'ftp' => 'ftp_password', 's3' => 's3_secret', 'google' => 'google_client_secret' ][ $target ], $saved['secrets'], true );
	}

	/**
	 * 按「連線」時先把填好的用戶端 ID 與密鑰存起來，不用另外按儲存。其他欄位不動。
	 *
	 * @param array<string,mixed> $post
	 * @return null|\WP_Error 沒填或格式不對：什麼都不存。
	 */
	private static function store_client( #[\SensitiveParameter] array $post ): ?\WP_Error {
		if ( ! isset( $post['google'] ) ) {
			return null;
		}
		$wrong = self::wrong_client( $post );
		if ( null !== $wrong || '' === self::typed_client( $post ) ) {
			return $wrong ?? YSRemoteErrors::make( 'google_client_none' );
		}
		$secret = is_string( $post['google_client_secret'] ?? null ) ? trim( $post['google_client_secret'] ) : '';
		$saved  = YSRemoteSettings::save( [ 'google' => $post['google'] ] + YSRemoteSettings::get(), [ 'google_client_secret' => $secret ] );
		self::record_changes( $saved['before'], $saved['after'], $saved['secrets'] );
		return null;
	}

	/** @param array<string,mixed> $post */
	private static function typed_client( #[\SensitiveParameter] array $post ): string {
		$typed = is_array( $post['google'] ?? null ) ? $post['google']['client'] ?? '' : '';
		return is_scalar( $typed ) ? trim( (string) $typed ) : '';
	}

	/** 有填用戶端 ID、但不是那個格式。 @param array<string,mixed> $post */
	private static function wrong_client( #[\SensitiveParameter] array $post ): ?\WP_Error {
		$typed = self::typed_client( $post );
		return '' !== $typed && '' === YSRemoteSettings::client_id( $typed ) ? YSRemoteErrors::make( 'google_client_odd' ) : null;
	}

	/**
	 * 表單上的保留天數。空白、0、看不懂的都沿用原本的：換算成 1 天的話，下一次上傳就把遠端的備份刪光了。
	 *
	 * @param array<string,mixed> $post
	 */
	private static function keep_days( #[\SensitiveParameter] array $post ): int {
		$now    = YSRemoteSettings::get()['keep'];
		$custom = 'custom' === ( $post['keep'] ?? '' );
		$value  = $post[ $custom ? 'keep_days' : 'keep' ] ?? '';
		$value  = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( 1 !== preg_match( '/^\d+$/D', $value ) || ( $custom && (int) $value < 1 ) ) {
			return $now;
		}
		return min( YSRemoteSettings::KEEP_MAX, (int) $value );
	}

	/* ─────────────────────────── 立即上傳 ─────────────────────────── */

	/** @return array<string,mixed> */
	private static function run( bool $first ): array {
		if ( ! YSRemoteSettings::enabled() ) {
			return self::result( false, __( '沒有上傳', 'ys-admin-menu' ), __( '遠端備份還沒開啟，請先打開並儲存。', 'ys-admin-menu' ) );
		}
		if ( $first ) {
			self::record( 'remote_upload_now', __( '按了遠端備份的立即上傳', 'ys-admin-menu' ) );
		}
		YSRemoteSchema::ensure();
		$run    = YSRemoteBackup::run( self::RUN_SECONDS );
		$result = self::result( null === $run['error'], '' );
		if ( null !== $run['error'] ) {
			$busy              = 'busy' === $run['error']->get_error_code();
			$result['message'] = $busy ? $run['error']->get_error_message() : __( '上傳沒有成功', 'ys-admin-menu' );
			return $result;
		}
		YSRemoteBackup::continue_later( $run );
		$result['done']    = $run['done'];
		$result['left']    = $run['left'];
		$result['message'] = $run['done'] > 0 ? __( '上傳完成', 'ys-admin-menu' ) : __( '昨天以前的都已經上傳了', 'ys-admin-menu' );
		if ( $run['left'] > 0 ) {
			// 有 JavaScript 時畫面會直接接著要，不會顯示這句。
			/* translators: 1: number of days uploaded, 2: number of days left */
			$result['message'] = sprintf( __( '已上傳 %1$d 天，其餘 %2$d 天會自動接著傳', 'ys-admin-menu' ), $run['done'], $run['left'] );
		}
		return $result;
	}

	/* ─────────────────────────── Google ─────────────────────────── */

	/**
	 * @param array<string,mixed> $post
	 * @return array<string,mixed>
	 */
	private static function google_poll( #[\SensitiveParameter] array $post ): array {
		if ( null === YSGoogleAuth::waiting() && 'connected' === YSGoogleAuth::status() ) {
			$result           = self::result( true, '' );
			$result['reload'] = true;
			return $result; // 另一個分頁已經完成了
		}
		$state = YSGoogleAuth::poll();
		if ( is_wp_error( $state ) ) {
			return self::google_failed( $state );
		}
		$result = self::result( true, '' );
		if ( 'moved' === $state ) {
			return $result; // 照現在的狀態重畫就好
		}
		if ( 'pending' === $state ) {
			$result['message'] = __( 'Google 還沒有收到，請先在 Google 的頁面輸入代碼並選擇允許', 'ys-admin-menu' );
			$result['pending'] = true;
			return $result;
		}
		// 連線完成就直接開始用，不用再回來按一次儲存。畫面上其他還沒存的欄位一起存。
		$current         = YSRemoteSettings::get();
		$post['target']  = 'google';
		$post['enabled'] = '1';
		unset( $post['google'], $post['google_client_secret'] ); // 剛拿到的授權跟著已經存好的那一組
		$post           += [ 'keep' => $current['keep'], 'ftp' => $current['ftp'], 's3' => $current['s3'] ];
		self::record( 'remote_connected', __( '連線了 Google 雲端硬碟', 'ys-admin-menu' ), [ 'level' => 'notice' ] );
		self::store( $post );
		$result['message'] = __( '已連線 Google 雲端硬碟，遠端備份已開啟', 'ys-admin-menu' );
		if ( ! YSRemoteSchema::ensure() ) {
			$result['error'] = YSRemoteErrors::make( 'no_table' )->get_error_message();
		} else {
			// 馬上傳一次測試檔：專案沒有啟用 Drive API 的話，現在就說，不用等到半夜才失敗。
			$report = YSRemoteBackup::test();
			if ( ! $report['ok'] ) {
				$result['ok']      = false;
				$result['message'] = __( '已連線 Google，但還不能上傳', 'ys-admin-menu' );
				$result['test']    = $report;
			}
		}
		$result['reload'] = true;
		set_transient( self::FLASH . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
		return $result;
	}

	/* ─────────────────────────── 操作歷史 ─────────────────────────── */


	/**
	 * 設定換成店家看得懂的名稱與內容：操作歷史的細節、匯出檔都直接照著顯示。
	 *
	 * @param array<string,mixed> $all
	 * @return array<string,string>
	 */
	private static function readable( array $all ): array {
		return [
			__( '遠端備份', 'ys-admin-menu' )      => $all['enabled'] ? __( '開啟', 'ys-admin-menu' ) : __( '關閉', 'ys-admin-menu' ),
			__( '存到哪裡', 'ys-admin-menu' )      => YSRemoteBackup::target( $all['target'] )::label(),
			__( '遠端保留', 'ys-admin-menu' )      => self::keep_name( $all['keep'] ),
			__( 'FTP 連線方式', 'ys-admin-menu' )  => YSRemoteSettings::protocol_names()[ $all['ftp']['protocol'] ],
			__( 'FTP 主機', 'ys-admin-menu' )      => $all['ftp']['host'],
			__( 'FTP 連接埠', 'ys-admin-menu' )    => $all['ftp']['port'] > 0 ? (string) $all['ftp']['port'] : __( '自動', 'ys-admin-menu' ),
			__( 'FTP 帳號', 'ys-admin-menu' )      => $all['ftp']['user'],
			__( 'FTP 資料夾', 'ys-admin-menu' )    => $all['ftp']['folder'],
			__( 'S3 服務', 'ys-admin-menu' )       => YSRemoteSettings::service_names()[ $all['s3']['service'] ],
			__( 'S3 服務網址', 'ys-admin-menu' )   => $all['s3']['endpoint'],
			__( 'S3 區域', 'ys-admin-menu' )       => $all['s3']['region'],
			__( 'S3 儲存桶', 'ys-admin-menu' )     => $all['s3']['bucket'],
			__( 'S3 資料夾', 'ys-admin-menu' )     => $all['s3']['folder'],
			__( 'S3 網址格式', 'ys-admin-menu' )   => YSRemoteSettings::style_names()[ $all['s3']['style'] ],
		];
	}

	/** 保留天數的顯示文字。 */
	public static function keep_name( int $days ): string {
		/* translators: %d: number of days */
		return $days > 0 ? sprintf( __( '%d 天', 'ys-admin-menu' ), $days ) : __( '不刪除', 'ys-admin-menu' );
	}

	/**
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 * @param string[]            $secrets 這次換掉的密碼名稱。
	 */
	private static function record_changes( array $before, array $after, array $secrets ): void {
		$changes = [];
		$fields  = array_values( array_intersect_key( [ 'ftp_password' => __( 'FTP 密碼', 'ys-admin-menu' ), 's3_secret' => __( 'S3 私密金鑰', 'ys-admin-menu' ), 'google_client_secret' => __( 'Google 用戶端密鑰', 'ys-admin-menu' ) ], array_flip( $secrets ) ) );
		if ( $before['s3']['key'] !== $after['s3']['key'] ) {
			$fields[] = __( 'S3 存取金鑰 ID', 'ys-admin-menu' ); // 不是密碼，但也不用留在紀錄裡
		}
		if ( $before['google']['client'] !== $after['google']['client'] ) {
			$fields[] = __( 'Google 用戶端 ID', 'ys-admin-menu' );
		}
		$old     = self::readable( $before );
		foreach ( self::readable( $after ) as $name => $value ) {
			if ( $old[ $name ] !== $value ) {
				$changes[ $name ] = [ $old[ $name ], $value ];
			}
		}
		if ( [] === $changes && [] === $fields ) {
			return;
		}
		$turned = $before['enabled'] !== $after['enabled'];
		$text   = $turned ? ( $after['enabled'] ? __( '開啟了遠端備份', 'ys-admin-menu' ) : __( '關閉了遠端備份', 'ys-admin-menu' ) ) : __( '改了遠端備份的設定', 'ys-admin-menu' );
		self::record( 'remote_settings', $text, [ 'changes' => $changes, 'fields' => $fields, 'level' => $turned && ! $after['enabled'] ? 'warning' : 'notice' ] );
	}

	/** @param array<string,mixed> $more */
	private static function record( string $event, string $text, array $more = [] ): void {
		YSHistory::record(
			$more + [
				'source'       => 'security',
				'event'        => $event,
				'object_type'  => 'remote_backup',
				'object_label' => __( '遠端備份', 'ys-admin-menu' ),
				'people'       => 'none',
				'text'         => $text,
			]
		);
	}

	/* ─────────────────────────── 畫面 ─────────────────────────── */

	/** 分頁內容（頁首與分頁列由 YSHistoryAdmin 印）。 */
	public static function render_tab(): void {
		if ( ! YSAccess::can_manage() ) {
			wp_die( esc_html__( '權限不足。', 'ys-admin-menu' ), '', [ 'response' => 403 ] );
		}
		YSAccess::heal_autoload( YSRemoteSettings::OPTION );
		YSRemoteSettings::reset();
		$flash = get_transient( self::FLASH . get_current_user_id() );
		$flash = is_array( $flash ) ? $flash : self::result( true, '' );
		delete_transient( self::FLASH . get_current_user_id() );
		$settings = YSRemoteSettings::get();
		if ( null !== YSGoogleAuth::waiting() ) {
			$settings['target'] = 'google'; // 代碼還等著輸入：重新整理後要看得到它
		}
		$parts = self::parts( $flash );
		include YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/remote.php';
	}

	/**
	 * 會跟著操作更新的幾塊畫面。
	 *
	 * @param array<string,mixed> $result
	 * @return array<string,string> 容器代號 => HTML（樣板裡已經跳脫）。
	 */
	private static function parts( array $result ): array {
		return [
			'result' => self::template( 'remote-result', [ 'result' => $result ] ),
			'google' => self::template( 'remote-google', [ 'status' => YSGoogleAuth::status(), 'waiting' => YSGoogleAuth::waiting(), 'client' => YSRemoteSettings::get()['google']['client'], 'state' => YSRemoteSettings::state(), 'error' => (string) ( $result['google_error'] ?? '' ) ] ),
			'log'    => self::template( 'remote-log', self::log_data() ),
		];
	}

	/** @param array<string,mixed> $data */
	private static function template( string $name, array $data ): string {
		ob_start();
		( static function ( string $__file, array $data ): void {
			include $__file;
		} )( YS_ADMIN_MENU_PLUGIN_DIR . 'templates/admin/' . $name . '.php', $data );
		return trim( (string) ob_get_clean() );
	}

	/** @return array<string,mixed> */
	private static function log_data(): array {
		$ready   = YSRemoteSchema::is_ready();
		$enabled = YSRemoteSettings::enabled();
		$state   = YSRemoteSettings::state();
		$total   = $ready ? YSRemoteUploads::count() : 0;
		$pages   = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page    = max( 1, min( $pages, (int) ( $_REQUEST['log_page'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定看第幾頁
		$error   = (array) ( $state['error'] ?? [] );
		$ok_at   = (int) ( $state['ok_at'] ?? 0 );
		return [
			'enabled'      => $enabled,
			'rows'         => $total > 0 ? YSRemoteUploads::recent( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) : [],
			'page'         => $page,
			'pages'        => $pages,
			'left'         => $enabled && $ready ? YSRemoteBackup::due()['left'] : 0,
			'ok_at'        => $ok_at <= YSRemoteClock::soon( time() ) ? $ok_at : 0, // 主機時間跑掉時記的，不是真的那個時間
			'next_at'      => $enabled ? (int) wp_next_scheduled( YSRemoteBackup::CRON_HOOK ) : 0,
			'error'        => $enabled ? (string) ( $error['text'] ?? '' ) : '',
			'error_at'     => (int) ( $error['at'] ?? 0 ),
			'warning'      => $enabled && [] === $error ? YSRemoteBackup::warning() : '',
			'delete_error' => $enabled ? (string) ( $state['delete_error'] ?? '' ) : '',
		];
	}

	/** 清理過的欄位值：店家貼整段網址進來時，畫面換成真正存的樣子；保留天數換成實際生效的。 @return array<string,string> */
	private static function field_values(): array {
		$settings = YSRemoteSettings::get();
		$keep     = $settings['keep'];
		$out      = [ 'keep' => in_array( $keep, YSRemoteSettings::KEEP_CHOICES, true ) ? (string) $keep : 'custom' ];
		if ( $keep > 0 ) {
			$out['keep_days'] = (string) $keep;
		}
		foreach ( [ 'ftp' => [ 'host', 'port', 'user', 'folder' ], 's3' => [ 'endpoint', 'region', 'bucket', 'folder', 'key' ] ] as $group => $names ) {
			foreach ( $names as $name ) {
				$value                            = (string) $settings[ $group ][ $name ];
				$out[ $group . '[' . $name . ']' ] = 'port' === $name && '0' === $value ? '' : $value;
			}
		}
		return $out;
	}

	/** 密碼欄的提示：只說有沒有設定過，不把內容放進網頁。 */
	public static function secret_hint( string $name ): string {
		return YSRemoteSettings::has_secret( $name ) && null !== YSRemoteSettings::secret( $name ) ? __( '已設定，不換就留空', 'ys-admin-menu' ) : '';
	}

	/** 用網站時區顯示的時間。 */
	public static function time( int $time ): string {
		return $time > 0 ? (string) wp_date( 'Y-m-d H:i', $time ) : '';
	}

	/** 某一種 FTP 連線方式後面要加的字。 */
	public static function protocol_note( string $protocol ): string {
		return YSFtpTarget::protocol_reason( $protocol );
	}
}
