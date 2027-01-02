<?php
/**
 * v1.15.0：接手 Admin Menu Editor（免費版與 Pro）。
 *
 * 讀它的設定（YSMenuEditorReader）→ 轉成我們的、替每一種帳號算搬之前與搬完後（YSMenuEditorPlan），有人會多看到就不搬。
 * 寫入四個選項：選單設定、控制台小工具、原生選單樣式的分組標題、誰能使用本外掛（最後）。
 *
 * @package YangSheep\AdminMenu\Takeover\MenuEditor
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover\MenuEditor;

use YangSheep\AdminMenu\Access\YSAccess;
use YangSheep\AdminMenu\Menu\YSMenuConfigBridge;
use YangSheep\AdminMenu\Menu\YSMenuMovesMigrator;
use YangSheep\AdminMenu\Menu\YSMenuRouter;
use YangSheep\AdminMenu\Menu\YSSettingsInUse;
use YangSheep\AdminMenu\Menu\YSSuggestedOrder;
use YangSheep\AdminMenu\Rest\YSPermissionController;
use YangSheep\AdminMenu\Takeover\YSTakeoverBackup;
use YangSheep\AdminMenu\Takeover\YSTakeoverJob;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;
use YangSheep\AdminMenu\Takeover\YSTakeoverPeople;
use YangSheep\AdminMenu\Takeover\YSTakeoverPlugins;
use YangSheep\AdminMenu\Takeover\YSTakeoverState;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

final class YSMenuEditorJob implements YSTakeoverJob {

	/** 要備份、改回去時放回的選項。最後一個不會寫，但搬完之後店家按「還原成建議排序」會動到它。 */
	public const OUR_OPTIONS = [ 'ys_admin_menu_config', 'ys_admin_menu_dashboard_widgets', 'ys_admin_menu_theme_config', 'ys_admin_menu_access', YSSuggestedOrder::OPTION ];

	/** 會寫入的，照這個先後：轉換結果的鍵 => 選項名。 */
	private const PARTS = [
		'config'            => 'ys_admin_menu_config',
		'dashboard_widgets' => 'ys_admin_menu_dashboard_widgets',
		'theme'             => 'ys_admin_menu_theme_config',
		'access'            => 'ys_admin_menu_access',
	];

	public function id(): string {
		return 'menu-editor';
	}

	public function status(): array {
		$about = YSMenuEditorReader::about();
		$saved = in_array( true, array_column( YSTakeoverBackup::stored( array_values( YSMenuEditorReader::OPTIONS ) ), 'exists' ), true );
		$has   = $saved && ( $about['active'] || self::has_settings() );
		return [
			'present'      => $about['active'] || $saved || [] !== YSTakeoverPlugins::find( $this->id() )['files'],
			'active'       => $about['active'],
			'edition'      => $about['edition'],
			'version'      => $about['version'],
			'has_settings' => $has,
			'blocks'       => [],
			'notes'        => $has && ! $about['active'] ? [ YSTakeoverText::line( 'leftover' ) ] : [],
		];
	}

	public function plan( array $context ): array {
		$source = self::source();
		$stored = YSTakeoverBackup::ours_values( [ 'ours' => YSTakeoverBackup::stored( self::OUR_OPTIONS ) ] );
		$plan   = YSMenuEditorPlan::make( $source, self::parts( $context['ours_before'] ?? $stored ), self::parts( YSSettingsInUse::before() ?? $stored ), self::seconds( $context ), array_diff( $context['along'] ?? [], [ $this->id() ] ) );
		$hash   = [ $source['raw_hash'], YSTakeoverBackup::hashes( self::OUR_OPTIONS ), $plan['hash'], array_column( $plan['blocks'], 'code' ) ]; // 不放人數：中間多一個會員不用重看。
		return [
			'can'  => [] === $plan['blocks'],
			'hash' => hash( 'sha256', (string) wp_json_encode( $hash ) ),
		] + array_intersect_key( $plan, array_flip( [ 'moves', 'look', 'narrower', 'wider', 'lost', 'blocks', 'checked' ] ) );
	}

	public function snapshot(): array {
		$source = self::source();
		$theirs = array_merge( array_values( YSMenuEditorReader::OPTIONS ), YSMenuEditorModules::options_of( array_column( $source['modules'], 'id' ) ) );
		return [
			'ours'   => self::OUR_OPTIONS,
			'theirs' => array_keys( array_filter( YSTakeoverBackup::stored( $theirs ), static fn( array $row ): bool => $row['exists'] ) ),
			'extra'  => [],
		];
	}

	public function apply( array $context ): array {
		$stored = YSTakeoverBackup::stored( self::OUR_OPTIONS );
		$values = YSTakeoverBackup::ours_values( [ 'ours' => $stored ] );
		$before = $context['ours_before'] ?? $values;
		$last   = (array) ( $context['row']['after'] ?? [] );
		$again  = [] !== $last && YSTakeoverBackup::hashes( array_keys( $last ) ) === $last; // 重搬，它又沒在跑：現在用的是上次搬完的那一份。
		$plan   = YSMenuEditorPlan::make( self::source(), self::parts( $before ), self::parts( YSSettingsInUse::before() ?? ( $again ? $values : $before ) ), self::seconds( $context ) );
		if ( [] !== $plan['blocks'] ) { // 備份之前才算過可以搬。
			return self::failed( in_array( $plan['blocks'][0]['code'], [ 'too_slow', 'too_many_people' ], true ) ? $plan['blocks'][0]['code'] : 'changed' );
		}
		$done = YSMenuMovesMigrator::with_lock(
			static function () use ( $plan, $stored, $values, $before, $last, $context ): string {
				if ( YSTakeoverBackup::stored( self::OUR_OPTIONS ) !== $stored ) {
					return 'write_conflict';
				}
				$want = self::want( $plan['ours'], $before, (int) $context['at'] );
				foreach ( $want as $name => $value ) { // 只能是備份時、上次搬完、或寫到一半（可能是上一輪，只差開始的時間）的內容；其他就是有人剛存過。
					$now  = $values[ $name ] ?? null;
					$half = self::PARTS['config'] === $name && is_array( $now ) ? self::dated( $now, (int) $context['at'] ) : $now;
					if ( $value !== $half && ( $before[ $name ] ?? null ) !== $now && ( $last[ $name ] ?? null ) !== hash( 'sha256', $stored[ $name ]['raw'] ) ) {
						return 'write_conflict';
					}
				}
				$code = self::write( $want, $stored );
				if ( 'write_failed' === $code ) {
					self::put_back( $stored );
				} elseif ( '' === $code ) {
					YSMenuMovesMigrator::bump_import_seq();
				}
				return $code;
			}
		);
		return '' === $done ? [ 'ok' => true, 'code' => '', 'after' => YSTakeoverBackup::hashes( self::OUR_OPTIONS ), 'seen' => $plan['seen'] ] : self::failed( $done );
	}

	/** 停用後沒有要收拾的。 */
	public function after_off( array $context ): void {}

	public function verify( array $context ): array {
		$failed = static fn( string $code, int $n = 0 ): array => [ 'result' => 'failed', 'code' => $code, 'ask' => null, 'args' => [ 'n' => $n ] ];
		if ( class_exists( 'WPMenuEditor', false ) ) {
			return $failed( 'off_forced' );
		}
		$after = (array) ( $context['row']['after'] ?? [] );
		if ( [] === $after || YSTakeoverBackup::hashes( array_keys( $after ) ) !== $after ) {
			return $failed( 'write_conflict' );
		}
		$ours = self::parts( YSTakeoverBackup::ours_values( [ 'ours' => YSTakeoverBackup::stored( self::OUR_OPTIONS ) ] ) );
		try {
			$wider = YSTakeoverPreview::recheck( YSTakeoverMenu::raw(), YSMenuEditorPlan::site( self::source(), [ $ours ] ), [ 'config' => $ours['config'], 'access' => $ours['access'] ], (array) ( $context['row']['seen'] ?? [] ), self::seconds( $context ) );
		} catch ( \RuntimeException $e ) { // 沒辦法比不等於沒有變寬。
			return $failed( in_array( $e->getMessage(), [ 'too_slow', 'too_many_people', 'no_menu' ], true ) ? $e->getMessage() : 'step_failed' );
		}
		return [] === $wider ? [ 'result' => 'ok', 'code' => '', 'ask' => null ] : $failed( 'live_wider', count( array_unique( array_column( $wider, 'id' ) ) ) );
	}

	public function undo( array $backup, array $context ): array {
		$done = YSMenuMovesMigrator::with_lock(
			static function () use ( $backup, $context ): string {
				$keep = self::locks_out( (int) ( $context['by'] ?? 0 ), $backup ) ? [ YSAccess::OPTION ] : [];
				if ( ! self::put_back( $backup['ours'], $keep ) ) {
					return 'write_failed';
				}
				YSMenuMovesMigrator::bump_import_seq();
				return [] === $keep ? '' : 'access_kept';
			}
		);
		return [ 'ok' => in_array( $done, [ '', 'access_kept' ], true ), 'code' => $done ];
	}

	// ───────── 寫入

	/**
	 * 每個選項寫完後應該是什麼：沒有要動的照搬之前的；null＝不應該存在。
	 *
	 * @param array<string,?array> $ours   轉換結果。
	 * @param array<string,mixed>  $before 選項名 => 內容。
	 * @return array<string,mixed>
	 */
	private static function want( array $ours, array $before, int $at ): array {
		$out = [];
		foreach ( self::PARTS as $part => $name ) {
			$value = $ours[ $part ] ?? null;
			if ( null !== $value && 'config' === $part ) {
				$value = YSPermissionController::stamp_schema( self::dated( $value, $at ) );
			}
			$out[ $name ] = $value ?? $before[ $name ] ?? null;
		}
		return $out;
	}

	/** 搬過來的規則寫上時間。 @param array<string,mixed> $config @return array<string,mixed> */
	private static function dated( array $config, int $at ): array {
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			foreach ( (array) ( $config[ $tab ]['items'] ?? [] ) as $i => $row ) {
				foreach ( (array) ( $row['access_also'] ?? [] ) as $j => $rule ) {
					if ( YSMenuEditorConverter::RULE_SOURCE === ( $rule['source'] ?? '' ) ) {
						$config[ $tab ]['items'][ $i ]['access_also'][ $j ]['at'] = $at;
					}
				}
			}
		}
		return $config;
	}

	/**
	 * @param array<string,mixed>                                      $want
	 * @param array<string,array{exists:bool,raw:string,autoload:string}> $stored 現在資料庫裡的。
	 * @return string 空字串＝都寫好、讀回也一樣；否則 write_conflict（什麼都還沒寫）、write_failed。
	 */
	private static function write( array $want, array $stored ): string {
		foreach ( $want as $name => $value ) {
			if ( null === $value ) {
				if ( $stored[ $name ]['exists'] ) {
					delete_option( $name );
				}
			} elseif ( $stored[ $name ]['exists'] && maybe_serialize( $value ) === $stored[ $name ]['raw'] ) {
				continue;
			} elseif ( self::PARTS['config'] === $name && is_array( $value ) ) {
				$saved = YSMenuConfigBridge::save_authoritative_if_unchanged( $value, $stored[ $name ]['exists'] ? $stored[ $name ]['raw'] : null );
				if ( 'saved' !== $saved['result'] ) {
					return 'conflict' === $saved['result'] ? 'write_conflict' : 'write_failed';
				}
			} else {
				YSTakeoverState::forget( $name ); // 快取裡是舊的時，update_option() 會以為沒有變而不寫。
				update_option( $name, $value, true );
			}
		}
		foreach ( YSTakeoverBackup::stored( array_keys( $want ) ) as $name => $row ) {
			if ( null === $want[ $name ] ? $row['exists'] : ! $row['exists'] || maybe_serialize( $want[ $name ] ) !== $row['raw'] ) {
				return 'write_failed';
			}
		}
		return '';
	}

	/** 放回原字串；選單設定另外要讓 YS CART 那份跟上。 @param array<string,array> $rows @param string[] $keep */
	private static function put_back( array $rows, array $keep = [] ): bool {
		$ok = YSTakeoverBackup::restore_ours( [ 'ours' => $rows ], $keep );
		YSMenuConfigBridge::refresh_mirror();
		return $ok;
	}

	/** 放回「誰能使用本外掛」之後，按的人會不會進不來（現在進得來）。指令沒有人，不看。 @param array<string,mixed> $backup */
	private static function locks_out( int $by, array $backup ): bool {
		if ( $by <= 0 || ! YSTakeoverPeople::raw_can( $by, 'manage_options' ) ) {
			return false;
		}
		$lets = static function ( array $values ) use ( $by ): bool {
			$access = YSAccess::sanitize( $values[ YSAccess::OPTION ] ?? [] );
			return 'users' !== $access['mode'] || in_array( $by, $access['user_ids'], true ) || [] === array_filter( $access['user_ids'], static fn( int $id ): bool => YSTakeoverPeople::raw_can( $id, 'manage_options' ) ); // 清單裡沒有管理員時，全部管理員都能用。
		};
		return ! $lets( YSTakeoverBackup::ours_values( $backup ) ) && $lets( YSTakeoverBackup::ours_values( [ 'ours' => YSTakeoverBackup::stored( [ YSAccess::OPTION ] ) ] ) );
	}

	// ───────── 共用

	/** 它的設定；站上沒有時是一份空的。 @return array<string,mixed> */
	private static function source(): array {
		return YSMenuEditorReader::read() ?? YSMenuEditorReader::parse( [], [], [ 'option_name' => '', 'raw_hash' => '' ] + YSMenuEditorReader::about() );
	}

	/** 沒在跑時，留下來的設定有沒有東西可以搬。 */
	private static function has_settings(): bool {
		$source = self::source();
		return $source['has_menu'] || [] !== $source['modules'] || 'specific_user' === $source['limits']['mode'];
	}

	/** 選項名 => 內容，換成 { config、dashboard_widgets、theme、access }。 @param array<string,mixed> $values @return array<string,array> */
	private static function parts( array $values ): array {
		return array_map(
			static function ( string $name ) use ( $values ): array {
				$value = $values[ $name ] ?? [];
				return self::PARTS['config'] === $name ? ( YSMenuRouter::decode_config( $value ) ?? [] ) : ( is_array( $value ) ? $value : [] );
			},
			self::PARTS
		);
	}

	/** @param array<string,mixed> $context */
	private static function seconds( array $context ): int {
		return empty( $context['cli'] ) ? YSTakeoverPreview::SCREEN_SECONDS : 0;
	}

	/** @return array{ok:bool,code:string,after:array,seen:array} */
	private static function failed( string $code ): array {
		return [ 'ok' => false, 'code' => $code, 'after' => [], 'seen' => [] ];
	}
}
