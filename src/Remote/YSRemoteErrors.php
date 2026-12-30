<?php
/**
 * 遠端備份的錯誤說明（v1.13.0）：每一種失敗都要讓店家看得懂發生什麼事、接下來怎麼做。
 *
 * 文字集中在這裡，各目的地只給代碼。對方主機回的內容只留短短一段、去掉換行與標籤，而且先把密碼與權杖換掉。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

final class YSRemoteErrors {

	/** 對方回覆最多留幾個字。 */
	private const DETAIL_MAX = 120;

	/** 不用等 3 天、馬上要讓店家知道的：不處理就不會自己好。 */
	public const URGENT = [ 'reconnect', 'google_client', 'google_api', 'google_unreadable', 'unreadable', 'full' ];

	/** 代碼 => 說明。%1$s 由呼叫的地方給。 */
	private static function text( string $code ): string {
		$texts = [
			// 設定
			'not_ready'          => __( '遠端備份的設定還沒填完整：%1$s。', 'ys-admin-menu' ),
			'unreadable'         => __( '存著的密碼讀不出來，通常是網站搬過家或換過金鑰。請重新輸入%1$s再儲存。', 'ys-admin-menu' ),
			'unavailable'        => '%1$s',
			'no_table'           => __( '建立上傳紀錄的資料表失敗，請確認資料庫帳號有建表的權限，再按一次儲存。', 'ys-admin-menu' ),
			// 連線
			'host_invalid'       => __( '主機名稱的格式不對，請只填主機名稱，例如 ftp.example.com。', 'ys-admin-menu' ),
			'endpoint_invalid'   => __( '服務網址的格式不對，請填像 https://s3.example.com 這樣的網址。', 'ys-admin-menu' ),
			'host_not_found'     => __( '找不到「%1$s」這台主機，請檢查主機名稱有沒有打錯。', 'ys-admin-menu' ),
			'host_blocked'       => __( '「%1$s」是內部網路的位址，不能使用。請改填外面連得到的主機名稱。', 'ys-admin-menu' ),
			'connect_failed'     => __( '連不上「%1$s」。請檢查主機名稱與連接埠，或請網站主機商開放對外連線。', 'ys-admin-menu' ),
			'timeout'            => __( '「%1$s」太久沒有回應。請稍後再試；一直這樣的話，請聯絡那台主機的管理者。', 'ys-admin-menu' ),
			'cut_off'            => __( '傳到一半連線中斷，這份檔案沒有算成功。下次上傳會重傳。', 'ys-admin-menu' ),
			'tls_failed'         => __( '和「%1$s」建立加密連線失敗。請檢查主機名稱；仍然不行的話，請對方檢查憑證。', 'ys-admin-menu' ),
			'server_busy'        => __( '「%1$s」現在太忙或暫時故障，下次上傳會再試。', 'ys-admin-menu' ),
			'bad_reply'          => __( '「%1$s」回的內容看不懂，可能填到別的服務。請檢查主機或服務網址。', 'ys-admin-menu' ),
			'site_blocks'        => __( '這個網站的 wp-config.php 設定了不准對外連線，連不到「%1$s」。請主機商或工程師把它加進允許清單（WP_ACCESSIBLE_HOSTS）。', 'ys-admin-menu' ),
			'redirected'         => __( '「%1$s」把連線轉到別的網址，為了安全沒有跟過去。請直接填最後的網址。', 'ys-admin-menu' ),
			// FTP
			'ftp_no_tls'         => __( '這台主機不支援加密的 FTP。請把連線方式改成 FTP，或請主機商開啟 FTPS。', 'ys-admin-menu' ),
			'ftp_need_tls'       => __( '這台主機只接受加密的連線，請把連線方式改成 FTPS。', 'ys-admin-menu' ),
			'ftp_tls_data'       => __( '這台主機不肯加密檔案內容。請把連線方式改成 FTP，或請主機商開啟完整的 FTPS。', 'ys-admin-menu' ),
			'login_failed'       => __( '帳號或密碼不對，請重新輸入後再測試。', 'ys-admin-menu' ),
			'folder_missing'     => __( '資料夾「%1$s」不存在，也沒有權限自動建立。請先在主機上建立，或改填已經有的資料夾。', 'ys-admin-menu' ),
			'no_write'           => __( '登入成功，但沒有權限把檔案寫進資料夾「%1$s」。請開放寫入權限，或換一個資料夾。', 'ys-admin-menu' ),
			'ftp_data_blocked'   => __( '登入成功，但傳檔案的連線被擋住。請主機商開放 FTP 被動模式的連接埠。', 'ys-admin-menu' ),
			'host_key_changed'   => __( '這台主機的識別碼跟上次不一樣，為了安全先停止。確定是同一台主機的話，按「測試連線」就會改認新的。', 'ys-admin-menu' ),
			// S3
			'bucket_missing'     => __( '找不到儲存桶「%1$s」，請檢查名稱，或先到服務後台建立。', 'ys-admin-menu' ),
			'bad_key'            => __( '存取金鑰不對：%1$s。請重新複製金鑰 ID 與私密金鑰。', 'ys-admin-menu' ),
			'wrong_region'       => __( '區域不對，請填儲存桶所在的區域。', 'ys-admin-menu' ),
			'wrong_region_is'    => __( '區域不對，這個儲存桶在 %1$s，請改填這個區域。', 'ys-admin-menu' ),
			'need_https'         => __( '服務網址要用 https:// 開頭，備份內容才不會在路上被看到。', 'ys-admin-menu' ),
			'clock'              => __( '網站主機的時間不準，對方拒絕連線。請主機商校正時間。', 'ys-admin-menu' ),
			's3_no_write'        => __( '這組金鑰沒有寫入「%1$s」的權限。請在服務後台把寫入、讀取、刪除的權限開給它。', 'ys-admin-menu' ),
			// 讀回、刪除
			'full'               => __( '%1$s的空間滿了，檔案放不進去。請清出空間或加大容量，之後會自動補傳。', 'ys-admin-menu' ),
			'no_read'            => __( '檔案傳上去了，但沒有權限讀回來確認。請開放讀取權限。', 'ys-admin-menu' ),
			'no_delete'          => __( '沒有權限刪除檔案。請開放刪除權限，不然到期的檔案會一直留著。', 'ys-admin-menu' ),
			'mismatch'           => __( '傳上去的檔案跟原本的不一樣，沒有算成功。下次上傳會重傳。', 'ys-admin-menu' ),
			// Google
			'google_client_none' => __( '請先填用戶端 ID（結尾是 .apps.googleusercontent.com）與用戶端密鑰，再按連線。', 'ys-admin-menu' ),
			'google_client_odd'  => __( '用戶端 ID 的格式不對，沒有存。它是數字開頭，結尾是 .apps.googleusercontent.com，請重新複製。', 'ys-admin-menu' ),
			'google_client'      => __( 'Google 不接受這組用戶端 ID 與密鑰。請重新複製一次，並確認建立時的類型選的是「電視和受限制的輸入裝置」。密鑰看不到了的話，在那個用戶端裡新增一個。', 'ys-admin-menu' ),
			'google_api'         => __( '你的 Google 專案還沒有啟用 Google Drive API。請到 Google Cloud 選建立用戶端 ID 的那個專案，按啟用，過幾分鐘再按「測試連線」。', 'ys-admin-menu' ),
			'google_busy'        => __( 'Google 說連線的次數太多，請 %1$s 分鐘後再按一次連線，設定不用改。', 'ys-admin-menu' ),
			'google_denied'      => __( '你在 Google 的畫面選了拒絕，所以沒有連線。要使用的話，請再按一次連線並選擇允許。', 'ys-admin-menu' ),
			'google_expired'     => __( '代碼過期了，請再按一次連線，拿新的代碼。', 'ys-admin-menu' ),
			'google_scope'       => __( '連線時沒有允許存放檔案，請再按一次連線，並勾選允許的項目。', 'ys-admin-menu' ),
			'google_policy'      => __( '這個 Google 帳號的管理者不允許使用這項備份。請改用別的帳號，或請管理者開放。', 'ys-admin-menu' ),
			'google_internal'    => __( '你的 Google 專案只開放給公司內部的帳號。請到 Google Auth Platform 的「目標對象」改成「外部」，改好後再按一次連線或測試連線。', 'ys-admin-menu' ),
			'google_down'        => __( 'Google 現在太忙或暫時故障，請過幾分鐘再試一次。', 'ys-admin-menu' ),
			'google_unreadable'  => __( '存著的用戶端密鑰讀不出來，通常是網站搬過家或換過金鑰。請重新輸入用戶端密鑰，再按連線。', 'ys-admin-menu' ),
			'google_odd'         => __( 'Google 回的內容看不懂，沒有連線。請再按一次連線。', 'ys-admin-menu' ),
			'google_none'        => __( '還沒有連線 Google 雲端硬碟。', 'ys-admin-menu' ),
			'reconnect'          => __( 'Google 雲端硬碟的授權已經失效，請重新連線，失效期間的紀錄會補傳。連線後 7 天就失效的話，是 Google 專案還在「測試」狀態，要先按「發布應用程式」。', 'ys-admin-menu' ),
			// 本機
			'temp_failed'        => __( '網站主機的暫存空間不能寫入，檔案做不出來。請主機商檢查硬碟空間。', 'ys-admin-menu' ),
			'read_failed'        => __( '讀取操作歷史時中斷，這次沒有上傳。下次會再試。', 'ys-admin-menu' ),
			'clock_jump'         => __( '主機的時間跳動過，為了安全先暫停上傳與刪除。時間正常的話，%1$s 天後會自動接著傳。', 'ys-admin-menu' ),
			'clock_early'        => __( '主機的時間不對，現在顯示 %1$s。請主機商校正時間，之後會自動接著傳。', 'ys-admin-menu' ),
			'clock_off'          => __( '主機的時間不準，差了 %1$s，為了安全先停止。請主機商校正時間。', 'ys-admin-menu' ),
			'busy'               => __( '另一次上傳正在進行，請過幾分鐘再看。', 'ys-admin-menu' ),
		];
		return $texts[ $code ] ?? $texts['bad_reply'];
	}

	/**
	 * @param array<int,string> $args   說明裡的 %1$s…。
	 * @param string            $detail 對方主機的原話，會接在後面；呼叫的地方先把密碼換掉（hide()）。
	 */
	public static function make( string $code, array $args = [], string $detail = '' ): \WP_Error {
		$args = array_map(
			static function ( $arg ): string {
				return self::plain( (string) $arg, 200 );
			},
			array_pad( array_values( $args ), 2, '' )
		);
		$text   = vsprintf( self::text( $code ), $args );
		$detail = self::plain( $detail, self::DETAIL_MAX );
		/* translators: 1: what went wrong, 2: the reply from the other server */
		return new \WP_Error( $code, '' !== $detail ? sprintf( __( '%1$s（對方回覆：%2$s）', 'ys-admin-menu' ), $text, $detail ) : $text );
	}

	/**
	 * 把不能外流的字換掉。空的、太短的（1～2 個字，換掉會把整句打散）略過。
	 *
	 * @param string[] $secrets
	 */
	public static function hide( #[\SensitiveParameter] string $text, #[\SensitiveParameter] array $secrets ): string {
		foreach ( $secrets as $secret ) {
			if ( strlen( $secret ) > 2 ) {
				$text = str_replace( [ $secret, rawurlencode( $secret ) ], '***', $text );
			}
		}
		return $text;
	}

	/** 一行純文字。 */
	private static function plain( string $text, int $max ): string {
		$text = wp_check_invalid_utf8( $text, true );
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F\s]+/', ' ', wp_strip_all_tags( $text ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}
}
