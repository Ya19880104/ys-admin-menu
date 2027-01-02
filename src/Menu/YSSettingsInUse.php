<?php
/**
 * v1.15.0：Admin Menu Editor 的設定已經搬過來、它卻還在跑的時候，網站照搬之前的那一份走；它停用的那一刻才換成搬來的。
 *
 * 搬來的選單設定會先拿掉一些選單，它比我們晚讀選單，認不得的頁就不擋，借出去的能力卻還在，所以兩邊不可以同時用。
 * 存著的內容不動：設定頁、匯出、指令看到與存進去的都是搬來的那一份，要看它用這裡的 stored_*()。
 *
 * 沒有它的站，只有設定頁、指令與試算會載入這個檔；有它、沒有在搬的站只看自動載入的選項；要換的時候一個請求多查兩次（記錄、備份）。
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Menu;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Dashboard\YSDashboardWidgets;
use YangSheep\AdminMenu\Takeover\YSTakeoverBackup;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;
use YangSheep\AdminMenu\Takeover\YSTakeoverPeople;
use YangSheep\AdminMenu\Takeover\YSTakeoverState;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSSettingsInUse {

	/** 自動載入的記號：我們的設定是從它的哪一版搬來的（pro、free）。沒有在搬、已經放回時沒有這個選項。 */
	public const MARK = 'ys_admin_menu_takeover_held';

	/** 它借出能力的程式。附加功能自己的限制（例如誰能編輯哪些帳號）不在裡面。 */
	private const LENDERS = [ 'menu-editor-core.php', 'extras.php' ];

	/** 這個請求讀過的：[ 選項名 => 內容 ]、false（備份讀不到）、null（不用換）；還沒讀是空陣列。 @var array<int,array<string,mixed>|false|null> */
	private static array $known = [];

	/** 在 plain() 裡。 */
	private static bool $plain = false;

	/** 現在要照搬之前的走時，那一份：選項名 => 內容，原本沒有的不在裡面。照存著的走時是 null。 @return array<string,mixed>|null */
	public static function before(): ?array {
		$rows = self::look();
		return is_array( $rows ) ? $rows : null;
	}

	/** 應該照搬之前的走，但備份讀不到：改成照搬來的，它的選單與借出的能力都不作用（等於已經停用），不會有人多看到。 */
	public static function no_backup(): bool {
		return false === self::look();
	}

	// 存著的那一份，不管現在是不是照它。寫在這裡，不寫在各自的類別：剛更新的那一兩秒，PHP 可能還記著舊的檔，新加的方法叫不到。

	/** @return array<string,mixed> */
	public static function stored_config(): array {
		return self::plain( [ YSMenuRouter::class, 'get_config' ] );
	}

	/** @return array{mode:string,user_ids:int[],hide_plugin_row:bool} */
	public static function stored_access(): array {
		return self::plain( [ YSAccess::class, 'get' ] );
	}

	/** @return array{version:int,hidden:string[],hide_welcome:bool} */
	public static function stored_widgets(): array {
		return self::plain( [ YSDashboardWidgets::class, 'settings' ] );
	}

	/** 做這件事的時候不換：讀存著的，或試算（給的那一份就是要用的）。 @return mixed $work 的結果。 */
	public static function plain( callable $work ) {
		$was         = self::$plain;
		self::$plain = true;
		try {
			return $work();
		} finally {
			self::$plain = $was;
		}
	}

	/** 設定頁用：存的還沒生效時印一行灰字。不寫是哪一支外掛：看得到設定頁的人不一定可以知道。 */
	public static function say(): void {
		if ( null !== self::before() ) {
			echo '<p class="description">' . esc_html( YSTakeoverText::say( 'not_in_use' ) ) . '</p>';
		}
	}

	/** init 最前面：見 no_backup()。 */
	public static function quiet(): void {
		if ( ! self::no_backup() ) {
			return;
		}
		$dirs = YSTakeoverMenu::editor_dirs();
		$drop = static function () use ( $dirs ): void {
			YSTakeoverPeople::drop( 'admin_menu', static fn( string $file ): bool => YSTakeoverPeople::is_in( $file, $dirs ) );
			foreach ( [ 'user_has_cap', 'map_meta_cap', 'role_has_cap' ] as $tag ) {
				YSTakeoverPeople::drop( $tag, static fn( string $file ): bool => in_array( basename( $file ), self::LENDERS, true ) && YSTakeoverPeople::is_in( $file, $dirs ) );
			}
		};
		$drop();
		add_action( '_admin_menu', $drop, PHP_INT_MAX ); // 這中間才掛上來的也拿掉。
	}

	/**
	 * 記下（或清掉）我們的設定是搬來的。只有 YSTakeoverState::save() 會叫。
	 *
	 * @param string $from pro、free；空字串＝已經放回。
	 * @return bool 資料庫裡是不是這個值。
	 */
	public static function mark( string $from ): bool {
		self::$known = [];
		$now         = YSTakeoverBackup::stored( [ self::MARK ] )[ self::MARK ];
		if ( $now['raw'] === $from && $now['exists'] === ( '' !== $from ) ) {
			return true;
		}
		YSTakeoverState::forget( self::MARK );
		if ( '' === $from ) {
			delete_option( self::MARK );
		} else {
			update_option( self::MARK, $from, true );
		}
		YSTakeoverState::forget( self::MARK );
		return YSTakeoverBackup::stored( [ self::MARK ] )[ self::MARK ]['raw'] === $from;
	}

	/** @return array<string,mixed>|false|null 見 $known。 */
	private static function look() {
		if ( self::$plain || ! class_exists( 'WPMenuEditor', false ) ) {
			return null;
		}
		$from = function_exists( 'wp_load_alloptions' ) ? ( wp_load_alloptions()[ self::MARK ] ?? '' ) : '';
		// 免費版只換側欄，不擋網址：從 Pro 搬來的限制要留著。
		if ( '' === $from || ( 'pro' === $from && 'ws_menu_editor' === ( $GLOBALS['wp_menu_editor']->option_name ?? '' ) ) || ! YSSuggestedOrder::has_other_editor() ) {
			return null;
		}
		if ( [] === self::$known ) {
			self::$known = [ self::load() ];
		}
		return self::$known[0];
	}

	/** @return array<string,mixed>|false|null */
	private static function load() {
		$state = YSTakeoverState::get();
		if ( [] !== $state && empty( $state['jobs']['menu-editor']['held'] ) ) {
			return null; // 已經放回，只差記號沒清掉。記錄本身讀不到時相信記號。
		}
		$backup = YSTakeoverBackup::read( 'menu-editor' );
		return null === $backup ? false : YSTakeoverBackup::ours_values( $backup );
	}
}
