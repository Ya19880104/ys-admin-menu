<?php
/**
 * v1.14.0：左側選單用哪一份順序，由店家決定：改用原本的順序、套用建議排序、還原成建議排序。
 *
 * 設定頁（REST）與 WP-CLI 都走這裡。建議排序本身與什麼時候用它，見 YSSuggestedOrder。
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   1.14.0
 */

namespace YangSheep\AdminMenu\Menu;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Takeover\YSTakeoverGate;

defined( 'ABSPATH' ) || exit;

final class YSSuggestedOrderChoice {

	/** 左側選單現在照哪一份：店家自己存的、內建的建議排序、WordPress 與各外掛原本的。 */
	public const SAVED     = 'saved';
	public const SUGGESTED = 'suggested';
	public const ORIGINAL  = 'original';

	/** 三個動作：套用建議排序、改用原本的順序、還原成建議排序。 */
	public const ACTIONS = [ 'on', 'off', 'restore' ];

	/** 店家選了什麼：on、off，沒選過是 auto（什麼站會自動用建議排序，見 YSSuggestedOrder::applies()）。 */
	public static function choice(): string {
		$value = get_option( YSSuggestedOrder::OPTION );
		return 'on' === $value || 'off' === $value ? $value : 'auto';
	}

	/**
	 * 左側選單現在照哪一份。設定頁與 WP-CLI 都從這裡看：店家的選擇被別的工具改成不自動載入時，先改回來。
	 *
	 * @param array<string, mixed> $config 真正存下的選單設定（YSSettingsInUse::stored_config()）。
	 */
	public static function source( array $config ): string {
		YSAccess::heal_autoload( YSSuggestedOrder::OPTION );
		if ( YSMenuRouter::has_saved_top_order( $config ) ) {
			return self::SAVED;
		}
		return YSSuggestedOrder::applies( $config ) ? self::SUGGESTED : self::ORIGINAL;
	}

	/** 這個站不能用建議排序的原因，一句話；可以用時是空字串。 */
	public static function blocked_reason(): string {
		switch ( YSSuggestedOrder::blocked_by() ) {
			case 'old_cart':
				return '要用建議排序，請先把 YS CART 更新到 3.0.0 以上。';
			case 'other_editor':
				// v1.15.0：被 Admin Menu Editor 限制的管理員，不告訴他是哪一支。
				return ( defined( 'WP_CLI' ) && WP_CLI ) || '' === YSTakeoverGate::problem()
					? '側欄目前由 Admin Menu Editor 控制。請先搬過來，再換順序；不要直接停用它，隱藏與權限會跟著消失。'
					: '側欄目前由別的外掛控制，不能用建議排序。';
		}
		return '';
	}

	/**
	 * 沒選過的站，為什麼沒有自動換成建議排序，一句話；沒有這回事時是空字串。
	 *
	 * @param array<string, mixed> $config 真正存下的選單設定。
	 */
	public static function left_reason( array $config ): string {
		switch ( self::left_to( $config ) ) {
			case 'admin-site-enhancements':
				return 'Admin Site Enhancements 排過左側選單，所以沒有自動換成建議排序。';
			case 'site-language':
				return '網站語言不是繁體中文，分組標題只有中文，所以沒有自動換成建議排序。';
		}
		return '';
	}

	/**
	 * 見 left_reason()：原因的代號（YSSuggestedOrder::left_to()），沒有是空字串。
	 *
	 * @param array<string, mixed> $config
	 */
	public static function left_to( array $config ): string {
		return 'auto' === self::choice() && self::ORIGINAL === self::source( $config ) && '' === YSSuggestedOrder::blocked_by() && class_exists( 'WooCommerce', false )
			? YSSuggestedOrder::left_to()
			: '';
	}

	/**
	 * 做一個動作。寫入失敗時跟做之前一樣。
	 *
	 * @param string $action ACTIONS 其中一個。
	 * @return array{result:string,error:string} result：done、refused（這個站現在不能這樣做）、failed（資料庫寫不進去）。
	 */
	public static function run( string $action ): array {
		$refused = 'off' === $action ? '' : self::blocked_reason();
		if ( '' === $refused && 'on' === $action && self::SAVED === self::source( YSSettingsInUse::stored_config() ) ) {
			$refused = '這個網站存過自己的順序，左側選單照它排。要換成建議排序，請用「還原成建議排序」。';
		}
		if ( '' !== $refused ) {
			return [ 'result' => 'refused', 'error' => $refused ];
		}
		$done = 'restore' === $action ? self::restore() : self::choose( $action );
		return $done
			? [ 'result' => 'done', 'error' => '' ]
			: [ 'result' => 'failed', 'error' => '沒有存進資料庫，沒有任何變更。請再試一次；一直這樣時請主機商檢查資料庫。' ];
	}

	/** 記下店家的選擇（auto＝當作沒選過），並確認寫成。 */
	public static function choose( string $choice ): bool {
		if ( 'auto' === $choice ) {
			delete_option( YSSuggestedOrder::OPTION );
		} else {
			update_option( YSSuggestedOrder::OPTION, $choice, true );
			YSAccess::heal_autoload( YSSuggestedOrder::OPTION ); // 內容相同、但被改成不自動載入的，update_option() 不會動它。
		}
		return self::choice() === $choice;
	}

	/**
	 * 還原成建議排序：清掉店家存的先後與分組標籤，其他設定原樣。給 YS CART 的那一份一起換。
	 */
	private static function restore(): bool {
		$was = self::choice();
		if ( ! self::choose( 'on' ) ) {
			return false;
		}
		$config = YSSettingsInUse::stored_config();
		$bare   = self::without_order( $config );
		if ( $bare !== $config && ! YSMenuConfigBridge::save_authoritative( $bare ) ) {
			self::choose( $was );
			return false;
		}
		// 還原之前就打開的設定頁還是舊的先後，不讓它存回來（存檔時回 409，請重新整理）。
		YSMenuMovesMigrator::bump_import_seq();
		return true;
	}

	/**
	 * 拿掉設定裡頂層選單的先後：順序值、指定的位置（after）、分組標籤與順序是哪裡來的（YSSuggestedOrder::FROM）。其他欄位、每一列的先後都原樣。
	 *
	 * 列本身要留著：名稱、顏色、權限在上面；「新出現的頂層選單」也靠它認得哪些選單是原本就有的。
	 *
	 * @param array<string, mixed> $config
	 * @return array<string, mixed>
	 */
	public static function without_order( array $config ): array {
		if ( ! is_array( $config['wp_native']['items'] ?? null ) ) {
			return $config;
		}
		$rows = [];
		foreach ( $config['wp_native']['items'] as $row ) {
			if ( is_array( $row ) ) {
				if ( ! empty( $row['separator'] ) ) {
					continue;
				}
				unset( $row['order'], $row['after'] );
			}
			$rows[] = $row;
		}
		$config['wp_native']['items'] = $rows;
		unset( $config['wp_native'][ YSSuggestedOrder::FROM ] );
		return $config;
	}
}
