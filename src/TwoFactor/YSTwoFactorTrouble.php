<?php
/**
 * 兩步驟的登入檢查自己出錯時（v1.14.0）：給人看的話、給站長查的紀錄、收拾到一半又出錯時怎麼辦。
 *
 * 出錯的多半是別的外掛掛在我們的 filter 上的程式、資料庫，或被換掉的登入狀態存法。登入檢查照樣擋住
 * （YSTwoFactorGate），這裡只負責說清楚與留下紀錄；每一個函式自己都不會再丟例外。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

use YangSheep\AdminMenu\YSErrorLog;

defined( 'ABSPATH' ) || exit;

final class YSTwoFactorTrouble {

	/** 這個請求寫過紀錄的地方（檔案:行號）。 @var array<string,true> */
	private static array $noted = [];

	public static function reset(): void {
		self::$noted = [];
	}

	/** 給人看的話。更早的時候還不能翻譯，翻譯本身也可能出錯（別的外掛掛得上去），都用原文。 */
	public static function message(): string {
		$text = '登入檢查暫時有問題，請再試一次。';
		return did_action( 'after_setup_theme' ) ? self::attempt( static fn(): string => __( '登入檢查暫時有問題，請再試一次。', 'ys-admin-menu' ), $text ) : $text;
	}

	/** 寫一筆錯誤紀錄。同一個請求、同一個地方只寫一次；不寫例外的訊息，裡面可能有帳號或查詢的內容。 */
	public static function note( \Throwable $e ): void {
		$where = $e->getFile() . ':' . $e->getLine();
		if ( isset( self::$noted[ $where ] ) ) {
			return;
		}
		self::$noted[ $where ] = true;
		$class                 = (string) strtok( get_class( $e ), "\0" ); // 沒有名字的類別，名稱後面會接一段路徑。
		YSErrorLog::write( sprintf( '[YS Admin Menu] 兩步驟登入檢查出錯：%1$s（%2$s）', $class, $where ) ); // 畫面只說通用的話，原因要留給站長查。
	}

	/**
	 * 做一件可以少的事：收拾、只決定顯示什麼。出錯時記一筆，回 $fallback，後面的照樣做。
	 * 決定能不能登入、能不能進後台的，$fallback 一定要是「擋」。
	 *
	 * @param callable $task
	 * @param mixed    $fallback
	 * @return mixed
	 */
	public static function attempt( callable $task, $fallback = null ) {
		try {
			return $task();
		} catch ( \Throwable $e ) {
			self::note( $e );
			return $fallback;
		}
	}
}
