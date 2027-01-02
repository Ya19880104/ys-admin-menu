<?php
/**
 * v1.15.0：接手別的外掛，一支外掛一個工作。
 *
 * 停用、啟用、備份、逐步記錄與鎖都由 YSTakeover 做；工作只管自己的設定：讀對方的、寫我們的、核對、放回。
 * 除了 apply()、after_off()、undo()，其他方法都不寫資料庫；例外是 simple-history 的 verify()，要真的再記一筆才知道操作歷史記得下來。
 *
 * 這裡的 line 是一行說明（YSTakeoverText::line()）：array{code:string,text:string,items:string[],people:string[]}。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

defined( 'ABSPATH' ) || exit;

interface YSTakeoverJob {

	/** hide-login、menu-editor、loginpress、simple-history。 */
	public function id(): string;

	/**
	 * 站上現在怎樣。要便宜：不需要原始選單。
	 *
	 * @return array{present:bool,active:bool,edition:string,version:string,has_settings:bool,blocks:array<int,array>,notes:array<int,array>}
	 *   present：正在跑，或檔案、設定還在。active：現在有在跑（看類別或常數，不看路徑）。blocks：不能搬的原因（line）。notes：提醒（line）。
	 */
	public function status(): array;

	/**
	 * 搬之前先算一遍。
	 *
	 * @param array{at:int,by:int,cli:bool,row:array<string,mixed>,ours_before:?array<string,mixed>,check:array<string,mixed>} $context
	 *   at：這一輪開始的時間。by：按的人（指令是 0）。row：這個工作在逐步記錄裡的那一格。
	 *   ours_before：重搬時要當底的、我們原本的設定（null＝用現在的）。check：瀏覽器回報的登入頁結果。
	 * @return array{can:bool,hash:string,moves:array<int,array>,look:array<int,array>,narrower:array<int,array>,wider:array<int,array>,lost:array<int,array>,blocks:array<int,array>}
	 *   can：blocks 是空的。hash：對方的設定、我們現在的設定、要寫的內容、blocks 代碼合起來的雜湊；不放人數。
	 */
	public function plan( array $context ): array;

	/**
	 * 要備份哪些選項。
	 *
	 * @return array{ours:string[],theirs:string[],extra:array<string,mixed>}
	 */
	public function snapshot(): array;

	/**
	 * 寫我們的設定，並從資料庫讀回。重做一次結果要相同；內容本來就相同不算失敗。
	 *
	 * @param array<string,mixed> $context 同 plan()。
	 * @return array{ok:bool,code:string,after:array<string,string>,seen:array<string,mixed>}
	 *   after：選項名 => 資料庫原字串的 sha256。seen：搬之前每個人看得到、開得了的頁，搬完核對用。
	 */
	public function apply( array $context ): array;

	/**
	 * 停用已經讀回成功，收拾對方留下來的東西（例如排程）。
	 *
	 * @param array<string,mixed> $context 同 plan()。
	 */
	public function after_off( array $context ): void;

	/**
	 * 停用後的下一個請求（舊外掛已經沒載入）核對結果。
	 *
	 * @param array<string,mixed> $context 同 plan()。
	 * @return array{result:string,code:string,ask:?array{url:string,key:string}}
	 *   result：ok、failed（要自動退回）、unknown（沒辦法判斷，保留結果）、ask（要瀏覽器打開 ask.url 再回報）。
	 */
	public function verify( array $context ): array;

	/**
	 * 舊外掛已經啟用而且在跑，放回我們原本的設定並讀回。
	 *
	 * @param array<string,mixed> $backup  YSTakeoverBackup::read() 的內容。
	 * @param array<string,mixed> $context 同 plan()；without_plugin＝舊外掛啟用不回來，要讓網站留在能用的樣子。
	 * @return array{ok:bool,code:string}
	 */
	public function undo( array $backup, array $context ): array;
}
