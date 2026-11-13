<?php
/**
 * v1.12.0：其他外掛（例如 YS CART）把它翻好的權限規則併進本外掛的設定（只會變嚴）。
 *
 * 對外只經過 YangSheep\AdminMenu\Api\YSAdminMenuApi::merge_import()／config_sha256() 與 WP-CLI `wp ys-admin-menu import`；
 * 不開 REST 路由、不出後台提醒。只作用在目前這個站（多站網路的 WP-CLI 用 --url 選站）。
 *
 *   - plan()：純函式。每一列找本外掛的同一列，送來的規則一律放進那一列的 access_also（移轉來的限制，也要過）；列上自己的 access
 *     照留、不改。access_also 不算那一頁「自己有規則」，上層勾了串聯的子頁照樣跟著上層擋（兩邊都要過）。對不到的在「全部選單」
 *     分頁新增只帶 access_also 的列。本外掛自己的規則一條都不拿掉、不放寬；本外掛自己的頁面一律跳過。
 *   - merge()：從資料庫讀原值 → 比對 expect_sha256 → plan() → 有改才備份一份、比對原值再寫入、讀回確認 → 記 import_merge 事件。
 *   - backups()、restore()：備份清單與還原（只給 WP-CLI；還原前先把現在的設定備份一份，記 import_restore 事件）。
 *
 * @package YangSheep\AdminMenu\Menu
 * @since   1.12.0
 */

namespace YangSheep\AdminMenu\Menu;

use YangSheep\AdminMenu\Rest\YSPermissionController;

defined( 'ABSPATH' ) || exit;

final class YSMenuConfigMerger {

	/** 合併匯入、還原寫入前的設定備份（autoload no；最近 BACKUP_KEEP 份）。 */
	public const BACKUP_OPTION = 'ys_admin_menu_config_pre_import';

	/** 最多留幾份備份。 */
	public const BACKUP_KEEP = 3;

	/** remove_fields 只收這幾個欄位（YS CART V3 的可見規則）。 */
	public const REMOVABLE_FIELDS = [ 'visibility' ];

	/** 逐列結果的跳過原因。 */
	public const SKIP_REASONS = [ 'no_access', 'own_page', 'link_only', 'bad_slug', 'too_many', 'limit' ];

	/** 一次最多收幾列（兩個清單合起來；YSPermissionController::MAX_ROWS 的兩倍）。 */
	public const MAX_INCOMING_FACTOR = 2;

	private function __construct() {}

	/**
	 * 併入規則（純函式：不讀寫資料庫）。
	 *
	 * @param array<string,mixed> $config   本外掛目前的設定。
	 * @param mixed               $incoming { wp_native: { items }, ys_cart: { items } }；每列 slug、access 必填，全部選單分頁另看
	 *                                      level、parent_slug（沒給是頂層），可以帶 access_cascade（true）、url_match（'subset'）。
	 * @param array<string,mixed> $opts     source、remove_fields、now（時間戳）。
	 * @return array{config:array<string,mixed>,changed:bool,rows:array<int,array<string,mixed>>,counts:array<string,int>}
	 */
	public static function plan( array $config, $incoming, array $opts = [] ): array {
		$original = $config;
		$source   = substr( sanitize_key( is_string( $opts['source'] ?? null ) ? $opts['source'] : '' ), 0, 40 );
		$now      = is_int( $opts['now'] ?? null ) ? $opts['now'] : 0;
		$remove   = array_values( array_intersect( self::REMOVABLE_FIELDS, is_array( $opts['remove_fields'] ?? null ) ? $opts['remove_fields'] : [] ) );
		$links    = YSMenuRouter::link_row_keys( $config );
		$rows     = [];
		$counts   = [ 'added' => 0, 'merged' => 0, 'unchanged' => 0, 'skipped' => 0 ];

		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			$items = is_array( $incoming ) && is_array( $incoming[ $tab ]['items'] ?? null ) ? $incoming[ $tab ]['items'] : [];
			foreach ( $items as $in ) {
				$in   = is_array( $in ) ? $in : [];
				$slug = is_string( $in['slug'] ?? null ) ? trim( $in['slug'] ) : '';
				// 上層跟設定頁存檔一樣清（sanitize_text_field()）。
				$parent = 'ys_cart' === $tab && is_string( $in['parent_slug'] ?? null ) ? trim( sanitize_text_field( $in['parent_slug'] ) ) : '';
				$level  = 'ys_cart' === $tab && 'sub' === ( $in['level'] ?? null ) && '' !== $parent ? 'sub' : 'top';
				$access = YSMenuRouter::sanitize_access( $in['access'] ?? null );
				$row    = [
					'tab'            => $tab,
					'slug'           => $slug,
					'level'          => $level,
					'parent_slug'    => 'sub' === $level ? $parent : '',
					'result'         => 'skipped',
					'reason'         => '',
					'kept_existing'  => false,
					'dropped'        => [],
					'stored_in'      => '',
					'kept_core_rule' => false,
					'users'          => null === $access ? [] : array_values( array_unique( array_merge( $access['allow']['users'], $access['deny']['users'] ) ) ),
				];
				$want = [
					'cascade' => true === ( $in['access_cascade'] ?? null ),
					'url'     => 'subset' === ( $in['url_match'] ?? null ),
				];
				$row   = self::plan_row( $config, $tab, $slug, $level, $parent, $access, $want, $links, $source, $now, $row );
				$found = $row['found'] ?? null;
				// 寫上的規則與新增的列馬上進 $config：同一次送來的後面幾列看得到前面的結果（同一條規則送兩次，第二次是 unchanged）。
				if ( null !== $found && isset( $row['write'] ) ) {
					$config[ $found[0] ]['items'][ $found[1] ] = $row['write'];
				}
				if ( isset( $row['new_row'] ) ) {
					$config['ys_cart']['items'][] = $row['new_row'];
				}
				// remove_fields 只從這次有對到、沒有跳過、要的旗標都留得住（dropped 是空的）的列拿。跳過的列照留，讓那一層照擋；
				// 旗標被拿掉的列也照留（翻譯只生效一部分，Core 那一層的規則還要在），逐列結果標 kept_core_rule。
				if ( null !== $found && [] !== $remove && 'skipped' !== $row['result'] ) {
					foreach ( $remove as $field ) {
						if ( ! array_key_exists( $field, $config[ $found[0] ]['items'][ $found[1] ] ) ) {
							continue;
						}
						if ( [] !== $row['dropped'] ) {
							$row['kept_core_rule'] = true;
							continue;
						}
						unset( $config[ $found[0] ]['items'][ $found[1] ][ $field ] );
					}
				}
				unset( $row['found'], $row['write'], $row['new_row'] );
				$counts[ $row['result'] ] = ( $counts[ $row['result'] ] ?? 0 ) + 1;
				$rows[]                   = $row;
			}
		}

		return [ 'config' => $config, 'changed' => $config !== $original, 'rows' => $rows, 'counts' => $counts ];
	}

	/**
	 * 一列的處理（plan() 用）：回傳逐列結果，另外放 found（[ 分頁, 索引 ]）、write（要寫回的那一列）、new_row（要新增的列）。
	 *
	 * 送來的規則一律放進 access_also（帶自己的旗標），列上自己的 access 不動：
	 *   - 同一條規則（名單不看順序、旗標一樣；YSMenuRouter::access_rule_key()）已經是這一列的 access 或其中一條 access_also：unchanged。
	 *   - 已有 ACCESS_ALSO_MAX 條：跳過（too_many），一條既有的都不拿掉。
	 *   - 其他：加在 access_also 最後面（merged）。
	 *
	 * @param array<string,mixed>      $config
	 * @param array<string,mixed>|null $access
	 * @param array{cascade:bool,url:bool} $want
	 * @param array<string,bool>       $links
	 * @param array<string,mixed>      $row
	 * @return array<string,mixed>
	 */
	private static function plan_row( array $config, string $tab, string $slug, string $level, string $parent, ?array $access, array $want, array $links, string $source, int $now, array $row ): array {
		if ( '' === $slug ) {
			$row['reason'] = 'bad_slug';
			return $row;
		}
		if ( null === $access ) {
			$row['reason'] = 'no_access';
			return $row;
		}
		$key = YSMenuRouter::slug_key( $slug );
		if ( YSMenuRouter::is_own_page( $slug ) ) {
			$row['reason'] = 'own_page';
			return $row;
		}
		if ( str_starts_with( $slug, './' ) || YSMenuRouter::is_external_url( $slug ) || ( 'wp_native' === $tab && isset( $links[ $key ] ) ) ) {
			$row['reason'] = 'link_only';
			return $row;
		}

		$found = self::find_row( $config, $tab, $slug, $level, $parent );
		if ( null === $found ) {
			return self::plan_new_row( $config, $slug, $level, $parent, $access, $want, $links, $source, $now, $row );
		}
		[ $ftab, $index ] = $found;
		$existing        = $config[ $ftab ]['items'][ $index ];
		$row['found']    = $found;

		// 旗標照串聯、子集規則的存檔條件（看對到的那一列）；不符就拿掉，逐列結果註明。
		$cascade = $want['cascade'] && YSMenuRouter::cascade_row_ok( $ftab, $existing, $links );
		$url     = $want['url'] && YSMenuRouter::url_match_row_ok( $existing ) && 'block' === $access['scope'];
		$row['dropped'] = self::dropped( $want, $cascade, $url );

		$current              = YSMenuRouter::sanitize_access( $existing['access'] ?? null );
		$also                 = YSMenuRouter::access_also_entries( $existing['access_also'] ?? null );
		$row['kept_existing'] = null !== $current;
		$wanted               = YSMenuRouter::access_rule_key( $access, $cascade, $url );
		$same                 = null !== $current
			&& YSMenuRouter::access_rule_key( $current, true === ( $existing['access_cascade'] ?? null ), 'subset' === ( $existing['url_match'] ?? null ) ) === $wanted;
		foreach ( $also as $entry ) {
			$same = $same || YSMenuRouter::access_also_key( $entry ) === $wanted;
		}
		if ( $same ) {
			$row['result'] = 'unchanged';
			return $row;
		}
		if ( count( $also ) >= YSMenuRouter::ACCESS_ALSO_MAX ) {
			$row['reason'] = 'too_many';
			return $row;
		}
		$also[]                  = self::entry( $access, $cascade, $url, $source, $now );
		$existing['access_also'] = $also;
		$row['result']           = 'merged';
		$row['stored_in']        = 'access_also';
		$row['write']            = $existing;
		return $row;
	}

	/**
	 * 對不到的列：在「全部選單」分頁新增只帶 access_also 的列（沒有順序值、名稱照預設、沒有自己的 access）。不在主選單分頁新增：
	 * 主選單分頁只要有一般列，頂層就照順序重排，多一列會動到側欄順序。
	 *
	 * @param array<string,mixed>          $config
	 * @param array<string,mixed>          $access
	 * @param array{cascade:bool,url:bool} $want
	 * @param array<string,bool>           $links
	 * @param array<string,mixed>          $row
	 * @return array<string,mixed>
	 */
	private static function plan_new_row( array $config, string $slug, string $level, string $parent, array $access, array $want, array $links, string $source, int $now, array $row ): array {
		$page = YSPermissionController::unlisted_page_slug( $slug );
		if ( '' === $page ) {
			$plain = str_replace( '&amp;', '&', $slug );
			$page  = null !== YSMenuRouter::subset_rule_parts( $plain ) ? $plain : '';
		}
		if ( '' === $page || YSMenuRouter::is_own_page( $page ) ) {
			$row['reason'] = '' === $page ? 'bad_slug' : 'own_page';
			return $row;
		}
		$before = is_array( $config['ys_cart']['items'] ?? null ) ? count( $config['ys_cart']['items'] ) : 0;
		if ( YSPermissionController::grows_past_row_limit( $before, $before + 1 ) ) {
			$row['reason'] = 'limit';
			return $row;
		}
		$new = [
			'slug'           => $page,
			'roles'          => [],
			'level'          => $level,
			'parent_slug'    => 'sub' === $level ? $parent : '',
			'hide'           => false,
			'self_only_uid'  => 0,
			'promote_to_top' => false,
			'title_override' => null,
		];
		$cascade            = $want['cascade'] && YSMenuRouter::cascade_row_ok( 'ys_cart', $new, $links );
		$url                = $want['url'] && YSMenuRouter::url_match_row_ok( $new ) && 'block' === $access['scope'];
		$new['access_also'] = [ self::entry( $access, $cascade, $url, $source, $now ) ];
		$row['dropped']     = self::dropped( $want, $cascade, $url );
		$row['slug']        = $page;
		$row['result']      = 'added';
		$row['stored_in']   = 'access_also';
		$row['new_row']     = $new;
		return $row;
	}

	/**
	 * access_also 的一條。
	 *
	 * @param array<string,mixed> $access
	 * @return array<string,mixed>
	 */
	private static function entry( array $access, bool $cascade, bool $url, string $source, int $now ): array {
		$entry = [ 'access' => $access, 'source' => $source, 'at' => $now ];
		if ( $cascade ) {
			$entry['cascade'] = true;
		}
		if ( $url ) {
			$entry['url_match'] = 'subset';
		}
		return $entry;
	}

	/**
	 * 找本外掛的同一列：照設定頁存檔判斷「同一列」的方法（主選單分頁看鍵，全部選單分頁另看層級與上層）；主選單分頁對不到時，
	 * 再找全部選單分頁同一個鍵的頂層列。都對不到時，全部選單分頁裡同一個鍵的列（同層級的先）也算：同一頁不另外新增一列
	 * （設定頁照頁面顯示已存的列，同一頁多一列會蓋掉表格上那一列的設定）。規則照鍵生效，放在哪一列都一樣擋。
	 *
	 * @param array<string,mixed> $config
	 * @return array{0:string,1:int|string}|null
	 */
	private static function find_row( array $config, string $tab, string $slug, string $level, string $parent ): ?array {
		$key        = YSMenuRouter::slug_key( $slug );
		$parent_key = '' === $parent ? '' : YSMenuRouter::slug_key( $parent );
		$lookups    = 'wp_native' === $tab
			? [ [ 'wp_native', 'top', '' ], [ 'ys_cart', 'top', '' ], [ 'ys_cart', '*', '*' ] ]
			: [ [ 'ys_cart', $level, $parent_key ], [ 'ys_cart', $level, '*' ], [ 'ys_cart', '*', '*' ] ];
		foreach ( $lookups as [ $ftab, $flevel, $fparent ] ) {
			foreach ( is_array( $config[ $ftab ]['items'] ?? null ) ? $config[ $ftab ]['items'] : [] as $i => $item ) {
				if ( ! is_array( $item ) || ! empty( $item['separator'] ) || ! is_string( $item['slug'] ?? null ) || YSMenuRouter::slug_key( $item['slug'] ) !== $key ) {
					continue;
				}
				if ( 'ys_cart' === $ftab && '*' !== $flevel ) {
					$ilevel  = 'sub' === ( $item['level'] ?? 'top' ) ? 'sub' : 'top';
					$iparent = is_string( $item['parent_slug'] ?? null ) && '' !== $item['parent_slug'] ? YSMenuRouter::slug_key( $item['parent_slug'] ) : '';
					if ( $ilevel !== $flevel || ( '*' !== $fparent && 'sub' === $flevel && $iparent !== $fparent ) ) {
						continue;
					}
				}
				return [ $ftab, $i ];
			}
		}
		return null;
	}

	/**
	 * @param array{cascade:bool,url:bool} $want
	 * @return array<int,string>
	 */
	private static function dropped( array $want, bool $cascade, bool $url ): array {
		$out = [];
		if ( $want['cascade'] && ! $cascade ) {
			$out[] = 'access_cascade';
		}
		if ( $want['url'] && ! $url ) {
			$out[] = 'url_match';
		}
		return $out;
	}

	/**
	 * 資料庫裡設定原值的 sha256（沒有設定時回空字串）。
	 */
	public static function sha256(): string {
		$raw = YSMenuConfigBridge::raw_config();
		return null === $raw ? '' : hash( 'sha256', $raw );
	}

	/**
	 * 一次最多收幾列（兩個清單合起來）。
	 */
	public static function max_incoming_rows(): int {
		return self::MAX_INCOMING_FACTOR * YSPermissionController::MAX_ROWS;
	}

	/**
	 * 併入規則並寫入（YSAdminMenuApi::merge_import()）。
	 *
	 * @param mixed               $incoming plan() 的 $incoming。
	 * @param array<string,mixed> $opts     dry_run（bool）、source、expect_sha256、remove_fields。
	 * @return array{result:string,sha256_before:string,sha256_after:string,backup:int|null,counts:array<string,int>,rows:array<int,array<string,mixed>>,error?:string}
	 */
	public static function merge( $incoming, array $opts = [] ): array {
		$out = [
			'result'        => 'invalid',
			'sha256_before' => '',
			'sha256_after'  => '',
			'backup'        => null,
			'counts'        => [ 'added' => 0, 'merged' => 0, 'unchanged' => 0, 'skipped' => 0 ],
			'rows'          => [],
		];
		if ( ! is_array( $incoming ) || ( ! is_array( $incoming['wp_native']['items'] ?? null ) && ! is_array( $incoming['ys_cart']['items'] ?? null ) ) ) {
			$out['error'] = '要有 wp_native.items 或 ys_cart.items';
			return $out;
		}
		$total = 0;
		foreach ( [ 'wp_native', 'ys_cart' ] as $tab ) {
			$total += is_array( $incoming[ $tab ]['items'] ?? null ) ? count( $incoming[ $tab ]['items'] ) : 0;
		}
		if ( $total > self::max_incoming_rows() ) {
			$out['error'] = '一次最多 ' . self::max_incoming_rows() . ' 列（兩個清單合起來），這次有 ' . $total . ' 列；請分幾次送';
			return $out;
		}
		// expect_sha256：有帶（不是 null、不是空字串）就要是 64 位十六進位（大小寫都可以），型別不對不當成沒帶。
		$expect = $opts['expect_sha256'] ?? null;
		if ( null !== $expect && '' !== $expect ) {
			if ( ! is_string( $expect ) || 1 !== preg_match( '/^[0-9a-f]{64}$/i', trim( $expect ) ) ) {
				$out['error'] = 'expect_sha256 要是 config_sha256() 讀到的 64 位十六進位字串';
				return $out;
			}
			$expect = strtolower( trim( $expect ) );
		} else {
			$expect = '';
		}
		$raw = YSMenuConfigBridge::raw_config();
		if ( null === $raw ) {
			$out['result'] = 'failed';
			$out['error']  = '找不到本外掛的設定（啟用本外掛時會建立）';
			return $out;
		}
		$out['sha256_before'] = hash( 'sha256', $raw );
		if ( '' !== $expect && ! hash_equals( $out['sha256_before'], $expect ) ) {
			$out['result'] = 'conflict';
			$out['error']  = '設定在讀到 sha256 之後被改過';
			return $out;
		}

		// 跟 YSMenuRouter::get_config() 同一套解法（陣列照用、JSON 字串解開）；解不出來的不當成空的設定（會把規則全部蓋掉）。
		$config = YSMenuRouter::decode_config( maybe_unserialize( $raw ) );
		if ( null === $config ) {
			$out['result'] = 'failed';
			$out['error']  = '設定的原值讀不出來（不是陣列也不是 JSON），什麼都沒寫';
			return $out;
		}
		$source = substr( sanitize_key( is_string( $opts['source'] ?? null ) ? $opts['source'] : '' ), 0, 40 );
		$plan   = self::plan( $config, $incoming, [ 'source' => $source, 'remove_fields' => $opts['remove_fields'] ?? [], 'now' => time() ] );

		$out['counts'] = $plan['counts'];
		$out['rows']   = self::with_unknown_users( $plan['rows'] );
		if ( ! empty( $opts['dry_run'] ) ) {
			$out['result']       = 'dry_run';
			$out['sha256_after'] = $plan['changed'] ? hash( 'sha256', (string) maybe_serialize( $plan['config'] ) ) : $out['sha256_before'];
			return $out;
		}
		if ( ! $plan['changed'] ) {
			$out['result']       = 'unchanged';
			$out['sha256_after'] = $out['sha256_before'];
			return $out;
		}

		$backup = self::push_backup( $raw, $source );
		if ( null === $backup ) {
			$out['result'] = 'failed';
			$out['error']  = '寫入前的備份存不進去，什麼都沒寫';
			return $out;
		}
		$out['backup'] = $backup['n'];
		$saved         = YSMenuConfigBridge::save_authoritative_if_unchanged( $plan['config'], $raw );
		if ( 'saved' !== $saved['result'] ) {
			self::withdraw_backup( $backup );
			$out['backup'] = null;
			$out['result'] = $saved['result'];
			$out['error']  = 'conflict' === $saved['result'] ? '寫入前設定被別人存過，什麼都沒寫' : '資料庫寫入失敗或讀回不符';
			return $out;
		}
		$after               = YSMenuConfigBridge::raw_config();
		$out['result']       = 'saved';
		$out['sha256_after'] = null === $after ? '' : hash( 'sha256', $after );
		YSMenuMovesMigrator::bump_import_seq();
		YSMenuMovesMigrator::record_quiet_event(
			'import_merge',
			[
				'source'        => $source,
				'counts'        => $out['counts'],
				'sha256_before' => $out['sha256_before'],
				'sha256_after'  => $out['sha256_after'],
				'backup'        => $out['backup'],
			]
		);
		return $out;
	}

	/**
	 * 逐列結果補上「站上沒有的帳號」（照收，逐列回報）；拿掉內部用的 users。
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_unknown_users( array $rows ): array {
		foreach ( $rows as $i => $row ) {
			$unknown = [];
			foreach ( (array) ( $row['users'] ?? [] ) as $uid ) {
				if ( ! get_userdata( (int) $uid ) ) {
					$unknown[] = (int) $uid;
				}
			}
			unset( $rows[ $i ]['users'] );
			if ( [] !== $unknown ) {
				$rows[ $i ]['unknown_users'] = $unknown;
			}
		}
		return $rows;
	}

	/**
	 * 備份清單（新的在後）：每份 n、at、source、sha256（不含設定本身）。
	 *
	 * @return array<int,array{n:int,at:int,source:string,sha256:string}>
	 */
	public static function backups(): array {
		$out = [];
		foreach ( self::read_backups()['items'] as $item ) {
			$out[] = [ 'n' => $item['n'], 'at' => $item['at'], 'source' => $item['source'], 'sha256' => $item['sha256'] ];
		}
		return $out;
	}

	/**
	 * 把設定還原成第 $n 份備份（會放寬：只給 WP-CLI 的 restore <n> --yes，其他情境呼叫回 invalid）。
	 * 備份的原值要跟記下的 sha256 對得上；設定用 YSMenuRouter::decode_config() 解（JSON 字串的備份也解得開）。
	 * 跟現在的設定一模一樣時回 unchanged（不寫、不備份）。還原前先把現在的設定備份一份；比對原值再寫入、讀回確認；記 import_restore 事件。
	 *
	 * @return array{result:string,restored:int,backup:int|null,sha256_before:string,sha256_after:string,error?:string}
	 */
	public static function restore( int $n ): array {
		$out = [ 'result' => 'invalid', 'restored' => $n, 'backup' => null, 'sha256_before' => '', 'sha256_after' => '' ];
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$out['error'] = '還原只能從 WP-CLI 執行（wp ys-admin-menu import restore <n> --yes）';
			return $out;
		}
		$target = null;
		foreach ( self::read_backups()['items'] as $item ) {
			if ( $item['n'] === $n ) {
				$target = $item;
			}
		}
		if ( null === $target ) {
			$out['error'] = '沒有第 ' . $n . ' 份備份';
			return $out;
		}
		if ( ! hash_equals( $target['sha256'], hash( 'sha256', $target['raw'] ) ) ) {
			$out['error'] = '第 ' . $n . ' 份備份的內容跟記下的 sha256 對不上（被改過或壞掉），不還原';
			return $out;
		}
		$config = YSMenuRouter::decode_config( maybe_unserialize( $target['raw'] ) );
		if ( null === $config ) {
			$out['error'] = '第 ' . $n . ' 份備份讀不出設定';
			return $out;
		}
		$raw = YSMenuConfigBridge::raw_config();
		if ( null === $raw ) {
			$out['result'] = 'failed';
			$out['error']  = '找不到本外掛的設定';
			return $out;
		}
		$out['sha256_before'] = hash( 'sha256', $raw );
		if ( (string) maybe_serialize( $config ) === $raw ) {
			$out['result']       = 'unchanged';
			$out['sha256_after'] = $out['sha256_before'];
			return $out;
		}
		$backup = self::push_backup( $raw, 'restore' );
		if ( null === $backup ) {
			$out['result'] = 'failed';
			$out['error']  = '還原前的備份存不進去，什麼都沒寫';
			return $out;
		}
		$out['backup'] = $backup['n'];
		$saved         = YSMenuConfigBridge::save_authoritative_if_unchanged( $config, $raw );
		if ( 'saved' !== $saved['result'] ) {
			self::withdraw_backup( $backup );
			$out['backup'] = null;
			$out['result'] = $saved['result'];
			$out['error']  = 'conflict' === $saved['result'] ? '寫入前設定被別人存過，什麼都沒寫' : '資料庫寫入失敗或讀回不符';
			return $out;
		}
		$after               = YSMenuConfigBridge::raw_config();
		$out['result']       = 'saved';
		$out['sha256_after'] = null === $after ? '' : hash( 'sha256', $after );
		YSMenuMovesMigrator::bump_import_seq();
		YSMenuMovesMigrator::record_quiet_event(
			'import_restore',
			[
				'restored'      => $n,
				'backup'        => $out['backup'],
				'sha256_before' => $out['sha256_before'],
				'sha256_after'  => $out['sha256_after'],
			]
		);
		return $out;
	}

	/**
	 * 寫一份備份（原值原字串），只留最近 BACKUP_KEEP 份。最新一份跟這次的原值一樣時不再存一份（用那一份的序號）：連續失敗的嘗試
	 * 不會把舊備份擠掉。存不進去（update_option() 回 false）時回 null。
	 *
	 * @return array{n:int,pushed:bool,prev?:mixed,value?:array<string,mixed>}|null
	 */
	private static function push_backup( string $raw, string $source ): ?array {
		$prev = get_option( self::BACKUP_OPTION, null );
		$data = self::read_backups();
		$sha  = hash( 'sha256', $raw );
		$last = [] === $data['items'] ? null : $data['items'][ count( $data['items'] ) - 1 ];
		if ( null !== $last && hash_equals( $last['sha256'], $sha ) && $last['raw'] === $raw ) {
			return [ 'n' => $last['n'], 'pushed' => false ];
		}
		$n               = $data['next'];
		$data['items'][] = [ 'n' => $n, 'at' => time(), 'source' => $source, 'sha256' => $sha, 'raw' => $raw ];
		$value           = [ 'next' => $n + 1, 'items' => array_slice( $data['items'], -self::BACKUP_KEEP ) ];
		if ( ! update_option( self::BACKUP_OPTION, $value, false ) ) {
			return null;
		}
		return [ 'n' => $n, 'pushed' => true, 'prev' => $prev, 'value' => $value ];
	}

	/**
	 * 寫入沒成功（conflict、failed）時撤回 push_backup() 剛存的那一份：備份還是剛才存的樣子就整份換回存之前的（被擠掉的舊備份也回來）；
	 * 中間有別的請求也存了備份時，只拿掉這一份。沿用既有那一份的（pushed＝false）不動。
	 *
	 * @param array<string,mixed> $backup push_backup() 的回傳值。
	 */
	private static function withdraw_backup( array $backup ): void {
		if ( empty( $backup['pushed'] ) ) {
			return;
		}
		if ( get_option( self::BACKUP_OPTION, null ) === ( $backup['value'] ?? null ) ) {
			if ( null === ( $backup['prev'] ?? null ) ) {
				delete_option( self::BACKUP_OPTION );
			} else {
				update_option( self::BACKUP_OPTION, $backup['prev'], false );
			}
			return;
		}
		$data  = self::read_backups();
		$items = array_values( array_filter( $data['items'], static fn( array $item ): bool => $item['n'] !== $backup['n'] ) );
		if ( count( $items ) !== count( $data['items'] ) ) {
			update_option( self::BACKUP_OPTION, [ 'next' => $data['next'], 'items' => $items ], false );
		}
	}

	/**
	 * @return array{next:int,items:array<int,array{n:int,at:int,source:string,sha256:string,raw:string}>}
	 */
	private static function read_backups(): array {
		$value = get_option( self::BACKUP_OPTION, null );
		$items = [];
		foreach ( is_array( $value['items'] ?? null ) ? $value['items'] : [] as $item ) {
			if ( is_array( $item ) && is_int( $item['n'] ?? null ) && is_string( $item['raw'] ?? null ) ) {
				$items[] = [
					'n'      => $item['n'],
					'at'     => (int) ( $item['at'] ?? 0 ),
					'source' => (string) ( $item['source'] ?? '' ),
					'sha256' => (string) ( $item['sha256'] ?? '' ),
					'raw'    => $item['raw'],
				];
			}
		}
		$next = is_int( $value['next'] ?? null ) ? $value['next'] : 1;
		foreach ( $items as $item ) {
			$next = max( $next, $item['n'] + 1 );
		}
		return [ 'next' => $next, 'items' => $items ];
	}
}
