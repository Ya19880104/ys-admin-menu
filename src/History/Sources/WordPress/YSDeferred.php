<?php
/**
 * 等這次請求做完才算差異的事（v1.13.0）。
 *
 * 有些操作一次會寫好幾次（存選單時逐項寫、改使用者時資料與角色分開寫、外掛在存檔後又補存），中途算會記成好幾筆，
 * 也可能記到改了又改回去的。所以第一次碰到時先記下是誰、從哪裡，做完再跟原本的比一次。
 *
 * @package YangSheep\AdminMenu\History\Sources\WordPress
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\WordPress;

use YangSheep\AdminMenu\History\YSHistory;
use YangSheep\AdminMenu\History\YSHistoryContext;

defined( 'ABSPATH' ) || exit;

final class YSDeferred {

	/** @var array<string,array{job:callable,who:array<string,mixed>,via:string,blog:int}> */
	private static array $jobs = [];

	private static bool $hooked = false;

	/** 整批匯入時不逐筆記。 */
	private static bool $muted = false;

	/**
	 * 同一個 $key 只登記第一次。
	 *
	 * @param callable $job 請求結束時呼叫，回傳要記的事件（YSHistory::record() 的格式）清單。
	 * @param bool     $via 要不要記下是哪個外掛造成的（只有現在找得到，結束時就看不出來了）。
	 */
	public static function once( string $key, callable $job, bool $via = false ): void {
		if ( self::$muted ) {
			return;
		}
		$key = get_current_blog_id() . '|' . $key;
		if ( isset( self::$jobs[ $key ] ) ) {
			if ( $via && '' === self::$jobs[ $key ]['via'] ) {
				self::$jobs[ $key ]['via'] = YSHistoryContext::via_plugin();
			}
			return;
		}
		$who = [ 'origin' => YSHistoryContext::origin() ];
		$by  = YSHooks::is_just_viewing() ? YSHistoryContext::actor( 'system' ) : YSHistoryContext::actor();
		if ( null !== $by ) {
			$who['actor'] = $by;
		}
		self::$jobs[ $key ] = [
			'job'  => $job,
			'who'  => $who,
			'via'  => $via ? YSHistoryContext::via_plugin() : '',
			'blog' => get_current_blog_id(),
		];
		if ( ! self::$hooked ) {
			self::$hooked = true;
			YSHooks::add( self::class, [ [ 'shutdown', 'settle', 0, -1 ] ] ); // 在 YSHistory 第一次寫入（0）之前。
		}
	}

	/** 算出差異並記下來。算的時候可能又碰到新的，所以做到沒有為止。 */
	public static function settle(): void {
		for ( $round = 0; $round < 5 && [] !== self::$jobs; ++$round ) {
			$jobs       = self::$jobs;
			self::$jobs = [];
			foreach ( $jobs as $item ) {
				$switch = is_multisite() && get_current_blog_id() !== $item['blog'];
				if ( $switch ) {
					switch_to_blog( $item['blog'] );
				}
				try {
					foreach ( (array) ( $item['job'] )() as $event ) {
						if ( ! is_array( $event ) ) {
							continue;
						}
						if ( '' !== $item['via'] ) {
							$event['args']        = (array) ( $event['args'] ?? [] );
							$event['args']['via'] = $item['via'];
						}
						YSHistory::record( $event + $item['who'] );
					}
				} catch ( \Throwable $e ) {
					YSHistory::note_trouble( $e ); // 一件算不出來，不影響其他件。
				}
				if ( $switch ) {
					restore_current_blog();
				}
			}
		}
	}

	/** 整批匯入開始與結束。 */
	public static function mute( bool $on ): void {
		self::$muted = $on;
	}

	/** 測試用。 */
	public static function reset(): void {
		self::$jobs   = [];
		self::$hooked = false;
		self::$muted  = false;
	}
}
