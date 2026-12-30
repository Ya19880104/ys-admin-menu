<?php
/**
 * 一種遠端目的地（v1.13.0）：FTP、S3、Google 雲端硬碟各一個實作。
 *
 * 錯誤一律回 WP_Error（YSRemoteErrors 組的，訊息是給店家看的白話，不含密碼與權杖），不丟例外。
 *
 * @package YangSheep\AdminMenu\Remote
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\Remote;

defined( 'ABSPATH' ) || exit;

interface YSRemoteTarget {

	/** ftp／s3／google。 */
	public static function id(): string;

	public static function label(): string;

	/** 這台主機能不能用（少了 PHP 的 FTP 功能之類）；能用時回空字串，不能用回原因。 */
	public static function unavailable_reason(): string;

	/** 設定填完整了沒有。完整回 true；沒填、或存著的密碼解不開（搬過站），回 WP_Error 說明要補什麼。 @return true|\WP_Error */
	public static function configured();

	/**
	 * 存在哪裡（主機＋資料夾之類）的代號，不含密碼。
	 * 刪除到期檔案時用來確認「現在連的這個地方」就是當初上傳的地方：換過主機或帳號後，舊紀錄不會刪到別人的檔案。
	 */
	public static function place(): string;

	/** 連線、登入、確認資料夾。 @return true|\WP_Error */
	public static function connect();

	/**
	 * 有沒有這個檔名的檔案。上傳前用來決定檔名：查詢失敗不可以當成沒有，不然會把原本的蓋掉。
	 *
	 * @param string $name 遠端檔名，不含資料夾。
	 * @return null|string|\WP_Error 遠端編號或路徑；沒有回 null；看不出有沒有（沒有權限看）回空字串。
	 */
	public static function find( string $name );

	/**
	 * 上傳一個檔案，並確認對方收到的是完整的。同名的檔案會被蓋掉：能不能用這個檔名，呼叫的地方要先決定好（YSRemoteBackup）。
	 *
	 * @param string $local 本機檔案路徑。
	 * @param string $name  遠端檔名，不含資料夾。
	 * @return string|\WP_Error 遠端編號或路徑，之後讀回與刪除用。
	 */
	public static function put( string $local, string $name );

	/** 下載到本機檔案（不整份放進記憶體）。 @return true|\WP_Error */
	public static function get( string $remote, string $local );

	/**
	 * 遠端那個檔案現在的樣子；已經不在了回 null。
	 *
	 * @return null|array{name:string,size:int,tag:string}|\WP_Error tag：對方給的內容識別（S3 的 ETag、Google 的檢查碼），沒有就是空字串。
	 */
	public static function info( string $remote );

	/** 刪除。檔案本來就不在也算成功。 @return true|\WP_Error */
	public static function delete( string $remote );

	/**
	 * 收掉跟 $keep 同名、內容也一樣的檔案（只有 Google 會有：它允許同一個資料夾放好幾個同名檔案）。
	 *
	 * @param string $keep 要留下的遠端編號。
	 */
	public static function tidy( string $name, string $keep ): void;

	/** 用完關掉連線、忘掉這個請求記住的權杖。 */
	public static function close(): void;
}
