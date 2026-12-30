<?php
/**
 * 操作歷史的來源（v1.13.0）：WordPress、WooCommerce、YS CART、登入與安全各一個實作。
 *
 * 來源只做兩件事：把發生的事交給 YSHistory::record()；把存下來的代碼換成看得懂的一句話。
 * 遮蔽、合併、寫入、清除都不在這裡，由 YSHistory 之後的同一關處理。
 *
 * @package YangSheep\AdminMenu\History
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History;

defined( 'ABSPATH' ) || exit;

interface YSHistorySource {

	/** 來源代碼（存進資料表的 source 欄）。 */
	public static function id(): string;

	/** 顯示名稱。 */
	public static function label(): string;

	/** 這個站現在能不能用（對應的外掛有沒有裝）。不查資料庫。 */
	public static function available(): bool;

	/** 掛 hook。只在操作歷史開著、這個來源開著、available() 為真時呼叫一次。 */
	public static function register(): void;

	/**
	 * 動作清單，給篩選與顯示用：動作群組代碼 => [ 顯示名稱, 這一群的事件代碼 ]。
	 *
	 * @return array<string, array{0:string,1:string[]}>
	 */
	public static function groups(): array;

	/**
	 * 把一列換成畫面文字。事件代碼不認得就回 null，畫面會顯示代碼。
	 *
	 * @param array<string,mixed> $row YSHistoryStore 讀出來的一列（data 已經是陣列）。
	 * @return null|array{text:string,url?:string,fields?:array<string,string>}
	 *         text：純文字一句話（畫面會做跳脫）；url：對象的後台網址，沒有就不給；
	 *         fields：欄位代碼 => 欄位顯示名稱（前後對照用）。
	 */
	public static function describe( array $row ): ?array;
}
