<?php
/**
 * v1.15.0：搬家清單的每一句話。畫面與 WP-CLI 共用。
 *
 * 其他類別只給代碼與要填進去的值；還沒有文字的代碼先顯示代碼。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverText {

	/** 工作代號 => 外掛名稱。 */
	public const LABELS = [
		'hide-login'     => 'WPS Hide Login',
		'menu-editor'    => 'Admin Menu Editor',
		'loginpress'     => 'LoginPress',
		'simple-history' => 'Simple History',
	];

	/** 我們的選項 => 給人看的名稱（改回去之前說明哪些會不見）。 */
	public const OPTIONS = [
		'ys_admin_menu_config'            => '選單與權限',
		'ys_admin_menu_access'            => '誰能使用本外掛',
		'ys_admin_menu_dashboard_widgets' => '控制台小工具',
		'ys_admin_menu_theme_config'      => '原生選單樣式',
		'ys_admin_menu_suggested_order'   => '要不要用建議排序',
		'ys_admin_menu_login_url'         => '登入網址',
		'ys_admin_menu_login_enabled'     => '登入頁的開關',
		'ys_admin_menu_history'           => '操作歷史的開關',
	];

	/** 代碼 => 句子；{名稱} 換成 $args 裡的值。 */
	private const TEXT = [
		// 不能做的原因。
		'multisite'          => '多站網路目前不能搬。',
		'mu_plugin'          => '它裝在 mu-plugins，停用不了。請先移到一般外掛資料夾。',
		'no_file'            => '在外掛清單裡找不到它，停用不了。',
		'not_allowed'        => '沒有權限。',
		'expired'            => '頁面過期了，請重新整理。',
		'runner_not_admin'   => '你的管理權限是 Admin Menu Editor 借的，停用後會進不來。請用真正的管理員帳號操作。',
		'busy'               => '另一個分頁或指令正在搬，請稍後再試。',
		'changed'            => '設定在這段時間改過，請重新看一次清單。',
		'finish_first'       => '{plugins} 上次搬到一半，請先接著做完，或先改回去。',
		'no_menu'            => '讀不到這個網站的選單，沒有做任何改動。',
		'no_launch'          => '這台主機不能由指令再開一個指令，請照下面這一行執行。',
		'need_user'          => '要用真正的管理員帳號才讀得到完整的選單，請照下面這一行執行。',
		'no_people'          => '帳號資料讀不出來，現在不能搬。',
		'need_yes'           => '沒有回答，什麼都沒做。確定要做請加 --yes。',
		'more'               => '還沒做完，請再執行一次同一行。',
		'bad_only'           => '--only 只認得 {known}，收到的是「{got}」。',
		'skip_plugins'       => '不可以加 --skip-plugins：要看得到舊外掛在跑，才算得準。',
		'plan_failed'        => '檢查的時候出錯，沒有做任何改動。',
		'step_failed'        => '這一步出錯，沒有完成。',
		'backup_too_big'     => '設定太大，備份不下來。',
		'backup_failed'      => '備份沒有寫進資料庫，沒有做任何改動。',
		'backup_lost'        => '換它之前的備份讀不到，不能再搬一次。搬好的設定都在，要停用它請到「外掛」頁。',
		'write_failed'       => '設定沒有寫進資料庫。',
		'write_conflict'     => '有人同時改了選單設定。',
		'off_failed'         => '停用沒有成功。',
		'off_forced'         => '有別的程式把它重新啟用。',
		'live_wider'         => '停用後有人會多看到 {n} 頁。',
		'files_missing'      => '找不到它的檔案，請先裝回來再改回去。',
		'on_failed'          => '重新啟用 {plugin} 沒有成功：{message}',
		'back_failed'        => '核對沒有過，也沒辦法重新啟用它。請到「外掛」頁看一下。',
		'undo_loss'          => '搬完後又改過設定，改回去會不見。',

		// 提醒。
		'access_kept'        => '「誰能使用本外掛」沒有放回，不然你會進不來。',
		'leftover'           => '找到以前的設定，它現在沒有啟用。',
		'came_back'          => '它又啟用了。',
		'still_ours'         => '我們的設定還是上次搬來的內容；不搬的話，可以改回去。',
		'not_yet'            => '還沒搬。',
		'not_in_use'         => '網站現在照的是換外掛之前的設定。這裡存的，等舊外掛停用才會生效。',
		'addons_gone'        => '這幾支附加外掛的檔案不見了，不會跟著啟用。',
		'addons_off'         => '這幾支附加外掛沒有跟著啟用，請到「外掛」頁看一下。',

		// 登入網址。
		'login_constant'     => 'wp-config.php 關掉了自訂登入網址，請先拿掉那一行。',
		'login_slug'         => '這個登入網址我們不能用。',
		'login_redirect'     => '它把沒登入的人轉去的網址，我們不能用：{path}',
		'login_sg_2fa'       => 'SiteGround Security 的兩步驟登入開著，換掉後可能登不進來。',
		'login_second'       => '還有另一支外掛也在改登入網址：{plugin}。',
		'login_custom'       => '有客製程式在改它的登入網址。',
		'login_failed'       => '新的登入頁打不開。',
		'moved_login'        => '登入網址：{url}',
		'login_replaced'     => '會改用現在的登入網址，取代之前設的「{old}」。',
		'login_weak'         => '這個登入網址很好猜，建議之後換一個。',
		'login_not_checked'  => '沒辦法自動確認登入頁，請用無痕視窗看一次。',
		'login_two_slugs'    => '兩邊的登入網址不同，現在用的是 WPS Hide Login 的。',

		// 登入頁。
		'moved_login_page'   => '登入頁改用 YS 登入頁。',
		'loginpress_pro'     => 'LoginPress Pro 有我們沒有的功能，停用可能讓內部網站變公開，所以不停用。',
		'loginpress_feature' => '停用後不再{feature}。',
		'loginpress_custom'  => '側欄的「外觀 → 自訂」可能會不見：你的佈景主題用不到它，是 LoginPress 讓它出現的。',
		'loginpress_look'    => '登入頁外觀不搬。LOGO 用白牌設定的，沒設就顯示網站名稱。',
		'loginpress_page'    => 'LoginPress 建的「{title}」頁會改成草稿，不然停用後可能出現在前台選單。改回去時再公開。',

		// Simple History。
		'moved_history'      => '後台操作改由操作歷史記錄，保留 {n} 天。',
		'moved_history_less' => '後台操作改由操作歷史記錄。原本保留 {old} 天，改成 {n} 天。',
		'moved_history_all'  => '後台操作改由操作歷史記錄。原本不會自動清掉，改成保留 {n} 天。',
		'history_opens'      => '操作歷史現在關著，會先打開。',
		'history_kept'       => '舊紀錄留在 Simple History，不會搬過來。要看得重新啟用它。',
		'history_kept_days'  => '舊紀錄留在 Simple History，不會搬過來。要看得重新啟用它；啟用後，它會照自己的設定清掉超過 {n} 天的。',
		'history_who'        => '操作歷史只有能使用本外掛的帳號看得到；Simple History 預設連編輯也看得到。',
		'history_partly'     => '操作歷史的設定裡關掉了這幾種，不會記。',
		'history_members'    => '一般會員登入不會記。要記，請到操作歷史的「設定」打開「會員登入」。',
		'history_addons'     => '這幾支附加外掛要靠它才能用，會一起停用。',
		'history_feature'    => '停用後就沒有「{feature}」。',
		'history_plugins'    => '停用後不再記這幾支外掛自己的操作。',
		'history_all_off'    => '操作歷史的「要記哪些」全部關著，換過去什麼都不會記。請先到操作歷史的「設定」打開。',
		'history_needed'     => '還有別的外掛要靠它才能用，請先停用那些外掛。',
		'history_open'       => '操作歷史打不開，所以沒有停用 Simple History。',
		'history_table'      => '操作歷史的資料表建不起來，所以沒有停用 Simple History。',
		'history_write'      => '操作歷史寫不進紀錄，所以沒有停用 Simple History。',
		'history_lost'       => '停用後操作歷史沒有在記。',
		'history_closes'     => '操作歷史會關掉，跟搬之前一樣；已經記的紀錄留著。',

		// Admin Menu Editor：不能搬的原因。
		'ame_too_new'        => '它的設定格式比我們認得的新。',
		'ame_unreadable'     => '它的設定讀不出來。',
		'ame_no_menu'        => '它沒有自訂選單，只搬其他設定。',
		'owner_missing'      => '它只給一個帳號用，但那個帳號已經不在。',
		'owner_not_admin'    => '它只給「{who}」用，但他的管理權限是它借的。請先把他設成管理員。',
		'owner_none'         => '它只給有「{cap}」的人用，但沒有管理員有這個能力。',
		'owner_too_many'     => '有這個能力的管理員太多，放不下（最多 {n} 個）。',
		'owner_conflict'     => '兩邊「誰能使用」的帳號沒有重疊。',
		'actor_missing'      => '有 {n} 個被點名的帳號已經不在這個網站。',
		'cap_unknown'        => '有選單要看「{cap}」，算不出哪些角色有。',
		'too_many_rules'     => '「{title}」的限制超過 5 條，放不下。',
		'param_url'          => '「{title}」只擋帶參數的網址，我們擋不了。',
		'rule_dropped'       => '這幾項的限制存不進去。',
		'exposes'            => '停用後這些限制會消失。',
		'caps_removed'       => '它拿掉了某些角色的能力，停用後會回來。',
		'would_widen'        => '搬過去後，{who}會多看到 {n} 頁。',
		'widen_ways'         => '要搬的話，請先在 Admin Menu Editor 把這幾頁設成不給這種帳號看（同時有兩種角色的人，直接對他的帳號設），再檢查一次。',
		'widen_ways_off'     => '要搬的話，請先啟用 Admin Menu Editor，把這幾頁設成不給這種帳號看（同時有兩種角色的人，直接對他的帳號設），再檢查一次。',
		'late_menu'          => '「{title}」太晚才加進側欄，我們擋不到。',
		'same_name_page'     => 'WordPress 把{titles}當成同一個名稱，算不準搬完後誰開得了。請先把這幾頁設成一樣的規則，再檢查一次。',
		'too_many_people'    => '角色組合太多，算不完。',
		'too_slow'           => '算太久了，請改用指令。',

		// Admin Menu Editor：會搬過去的、請看一眼、會少看到、不會搬的。
		'moved_title'        => '改名 {n} 項',
		'moved_order'        => '順序 {n} 項',
		'moved_heading'      => '分組標題 {n} 項',
		'moved_icon'         => '圖示 {n} 項',
		'moved_copy'         => '複製到主選單 {n} 項',
		'moved_link'         => '自訂連結 {n} 項',
		'moved_parent'       => '換上層 {n} 項',
		'moved_hide'         => '隱藏 {n} 項',
		'moved_block'        => '擋網址 {n} 項',
		'moved_access'       => '誰能使用 {n} 項',
		'moved_widget'       => '控制台小工具 {n} 項',
		'look_last'          => '「{title}」換了上層，會排在最後面。',
		'look_same_page'     => '「{title}」跟主選單是同一頁，會留在側欄。',
		'look_same_page_who' => '{who}的側欄還看得到這 {n} 項：跟主選單是同一頁，不能只藏子選單。',
		'look_role_list'     => '「{title}」只給現在有這個權限的角色看，之後新增的角色看不到。',
		'look_heading'       => '「{title}」不能另外設給誰看：底下沒有選單時標題自動不見。',
		'look_line'          => '「{title}」上面會多一條空白，是 WooCommerce 自己放的。',
		'look_order'         => '{who}的選單順序會跟現在不同。',
		'look_sub_order'     => '{who}的這 {n} 組，子選單的先後會跟現在不同。',
		'look_double'        => '{who}的側欄會多出 {n} 列：同一組裡有兩列是同一頁，Admin Menu Editor 只留一列。',
		'look_no_heading'    => '{who}的側欄會少 {n} 個分組標題：底下沒有他看得到的選單時，標題不顯示。',
		'look_heading_off'   => '{who}的側欄會少 {n} 個分組標題：改照 Admin Menu Editor 以前的排法。',
		'look_folded'        => '「{title}」底下的 {n} 項會從側欄收起來：外掛原本就放在它自己的頁面裡，功能還在。',
		'row_appears'        => '側欄會多出：Admin Menu Editor 開著時被它蓋掉的頁，{who}本來就能用。',
		'row_added'          => '{who}的側欄會多出 {n} 項：是 Admin Menu Editor 以前的設定加的，本來就開得了。',
		'lent_cap'           => '{who}會少看到 {n} 頁：他原本沒有這些頁的權限，是 Admin Menu Editor 借的。',
		'lent_ways'          => '借來的那幾頁，之後可以由管理員處理，或到那支外掛自己的權限設定裡加。',
		'many_roles'         => '{who}同時有好幾種角色，會少看到 {n} 頁。',
		'same_page'          => '「{title}」跟它的子選單是同一頁，會一起藏，{who}會少看到。',
		'widget_all'         => '控制台小工具會對所有人藏起來。',
		'narrower_manage'    => '{who}不能再用 YS 選單管理的設定頁：跟 Admin Menu Editor 一樣只給指定的人。',
		'narrower_other'     => '{who}會少看到 {n} 頁。',
		'narrower_shut'      => '{who}的側欄還看得到這 {n} 項，但點了打不開。',
		'narrower_url'       => '{who}另外有 {n} 個側欄本來就沒有的頁，也會打不開。',
		'page_unnamed'       => '沒有名稱的頁（{slug}）',
		'lost_line'          => '沒有文字的分隔線 {n} 條',
		'lost_style'         => '單項的底色、子選單圖示、側欄配色與寬度',
		'lost_frame'         => '在後台框架裡開的頁，改成直接開',
		'lost_deep'          => '第三層選單',
		'lost_link'          => '子選單裡的自訂連結',
		'lost_twin'          => '跟主選單同一個網址的自訂連結，側欄只留原本那一個',
		'lost_page'          => '在後台裡嵌入網站頁面的選單，沒有搬',
		'lost_orders'        => '連到訂單舊網址的選單：網站已改用新的訂單頁，現在側欄上也沒有這幾項',
		'row_dropped'        => '這幾項存不進去，沒有搬',
		'lost_module'        => '{feature}：停用後不再有',

		// 做到哪一步。
		'at_waiting'         => '還沒開始。',
		'at_again'           => '我們的設定是上次搬來的，這一次還沒搬。',
		'at_saved'           => '備份好了，還沒寫入設定。',
		'at_written'         => '設定已經搬好，{plugin} 還沒停用。現在還是照 {plugin} 的。',
		'at_off'             => '{plugin} 已停用，還沒確認結果。',
		'at_on_again'        => '{plugin} 又啟用了，這一次還沒做完。',
		'at_done'            => '完成。改用 YS 選單管理。',
		'at_blocked'         => '沒有搬：{reason}',
		'at_failed'          => '沒有完成，已改回原本的樣子：{reason}',
		'at_back_failed'     => '沒有完成：{reason}',
		'at_undo_on'         => '{plugin} 已啟用，還沒放回原本的設定。',
		'at_undone'          => '已改回用 {plugin}。',
		'at_no_backup'       => '換外掛之前的備份讀不到。側欄與權限現在照搬好的設定，{plugin} 的不作用。',
		'history_at_saved'   => '備份好了，還沒確認操作歷史記得下來。',
		'history_at_written' => '操作歷史已經在記，{plugin} 還沒停用。',
		'history_at_done'    => '完成。改用操作歷史。',
		'history_at_blocked' => '沒有停用：{reason}',
		'history_at_undo_on' => '{plugin} 已啟用，操作歷史的開關還沒放回。',
		'loginpress_at_written' => '登入頁已經換成 YS 的，{plugin} 還沒停用。',

		// 正在做什麼。
		'doing_waiting'      => '正在備份 {plugin} 的設定…',
		'doing_saved'        => '正在搬 {plugin} 的設定…',
		'doing_written'      => '正在停用 {plugin}…',
		'doing_off'          => '正在核對停用 {plugin} 後的結果…',
		'doing_login'        => '正在確認停用 {plugin} 後登入頁打得開…',
		'doing_turn_on'      => '正在重新啟用 {plugin}…',
		'doing_put_back'     => '正在放回換掉 {plugin} 之前的設定…',
		'doing_count'        => '（第 {n} 支，共 {all} 支）',
		'history_doing_saved' => '正在確認操作歷史記得下來，再停用 {plugin}…',

		// 改回去之前。
		'undo_on'            => '會重新啟用 {plugins}，並放回搬之前的設定。',
		'undo_on_history'    => '會重新啟用 {plugins}。',
		'undo_settings'      => '會放回搬之前的設定。',
		'undo_not_on'        => '{plugins} 搬之前就沒有啟用，不會啟用它。',

		// 那一行說明。
		'bar_editor'         => '側欄目前由 {plugins} 控制。',
		'bar_many'           => '側欄與登入頁目前由 {plugins} 控制。',
		'bar_login_url'      => '登入網址目前由 WPS Hide Login 控制。',
		'bar_login_page'     => '登入頁目前由 LoginPress 控制。',
		'bar_login_both'     => '登入網址與登入頁目前由 {plugins} 控制。',
		'bar_history'        => '後台操作目前由 Simple History 記錄。',
		'bar_unfinished'     => '上次搬到一半：{step}',
		'bar_undoing'        => '上次改回去改到一半：{step}',
		'bar_done'           => '已改用 YS 選單管理，{plugins} 已停用。',
		'bar_done_history'   => '已改用操作歷史，Simple History 已停用。',
		'bar_back'           => '{plugins} 又啟用了，側欄現在由它控制。',
		'bar_back_lost'      => '{plugins} 又啟用了，但換外掛之前的備份讀不到。側欄與權限照搬好的設定，它的不作用。',
		'bar_back_login'     => '{plugins} 又啟用了，登入頁現在由它控制。',
		'bar_back_history'   => 'Simple History 又啟用了，它現在也在記錄後台操作。',
		'bar_leftover'       => '找到 Admin Menu Editor 以前的設定。',
		'bar_look_login'     => '請用無痕視窗打開 {url}，確認看得到登入頁。',

		// 操作歷史。
		'log_done'           => '從 {plugins} 搬過來，舊外掛已停用',
		'log_failed'         => '從 {plugins} 搬過來沒有完成：{reason}',
		'log_undone'         => '改回用 {plugins}',
		'log_undo_failed'    => '改回用 {plugins} 沒有完成：{reason}',
		'history_log_failed' => '改用操作歷史沒有完成：{reason}',
	];

	/**
	 * 一行說明。
	 *
	 * @param string                   $code   固定的英文代碼。
	 * @param array<string,string|int> $args   句子裡要填的值，例如 [ 'who' => '編輯', 'n' => 3 ]。
	 * @param string[]                 $items  細目。
	 * @param string[]                 $people 影響到誰。
	 * @return array{code:string,text:string,items:string[],people:string[]}
	 */
	public static function line( string $code, array $args = [], array $items = [], array $people = [] ): array {
		return [
			'code'   => $code,
			'text'   => self::say( $code, $args ),
			'items'  => array_values( array_map( 'strval', $items ) ),
			'people' => array_values( array_map( 'strval', $people ) ),
		];
	}

	/**
	 * 只要那一句話。空的代碼是空字串。{who} 的最後一個字是英文或數字時，後面空一格；在引號裡的不用。
	 *
	 * @param array<string,string|int> $args
	 */
	public static function say( string $code, array $args = [] ): string {
		$fill = [];
		foreach ( $args as $name => $value ) {
			$fill[ '{' . $name . '}' ] = (string) $value;
		}
		if ( 1 === preg_match( '/[A-Za-z0-9]$/D', $fill['{who}'] ?? '' ) ) {
			$fill = [ '{who}」' => $fill['{who}'] . '」', '{who}' => $fill['{who}'] . ' ' ] + $fill;
		}
		return strtr( self::TEXT[ $code ] ?? $code, $fill );
	}

	/** 一行說明加上細目，接成一句：「…：A、B。」。 @param array<string,mixed> $line */
	public static function full( array $line ): string {
		return [] === $line['items'] ? $line['text'] : preg_replace( '/。$/u', '', $line['text'] ) . '：' . implode( '、', $line['items'] ) . '。';
	}

	/**
	 * 步驟的那一句話。Simple History 沒有設定要搬、LoginPress 的登入頁先換好，有自己的說法就用自己的（代碼前面多 history_、loginpress_）。
	 *
	 * @param array<string,string|int> $args
	 */
	public static function step( string $job, string $code, array $args = [] ): string {
		$own = ( [ 'simple-history' => 'history_', 'loginpress' => 'loginpress_' ][ $job ] ?? '' ) . $code;
		return self::say( isset( self::TEXT[ $own ] ) ? $own : $code, $args );
	}

	/** 工作代號 => 「A、B」。 @param string[] $ids */
	public static function names( array $ids ): string {
		return implode( '、', array_map( static fn( $id ) => self::LABELS[ $id ] ?? (string) $id, $ids ) );
	}

	/** @return string[] 有文字的代碼（測試用）。 */
	public static function codes(): array {
		return array_keys( self::TEXT );
	}
}
