<?php
/**
 * WP-CLI：把 Admin Menu Editor、WPS Hide Login、LoginPress 的設定搬過來並停用它們，Simple History 換成操作歷史（v1.15.0）。跟設定頁的按鈕同一套。
 *
 *   wp ys-admin-menu takeover status [--only=<jobs>] [--format=table|json]
 *   wp ys-admin-menu takeover plan   [--only=<jobs>] [--format=table|json]
 *   wp ys-admin-menu takeover run    [--only=<jobs>] [--format=table|json] [--yes]
 *   wp ys-admin-menu takeover undo   [--only=<jobs>] [--format=table|json] [--yes]
 *
 * 結束碼：0 全部完成；1 出錯；2 有項目因為條件不符沒有搬。
 *
 * 平常的 wp 沒有後台選單，所以每一步另開一個行程，在 WordPress 載入前先載入 admin-context.php（內部用的 step）。
 * 要讀選單的步驟另外帶 --user：有的外掛在 init 就照「現在是誰」決定選單怎麼放，WordPress 載入完才換帳號太晚。
 * 開不了子行程的主機：印出帶 --user、--require 的那一行，照打一次做一步。
 *
 * @package YangSheep\AdminMenu\Cli
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Cli;

use YangSheep\AdminMenu\Takeover\MenuEditor\YSMenuEditorReader;
use YangSheep\AdminMenu\Takeover\YSTakeover;
use YangSheep\AdminMenu\Takeover\YSTakeoverMenu;
use YangSheep\AdminMenu\Takeover\YSTakeoverPeople;
use YangSheep\AdminMenu\Takeover\YSTakeoverSteps;
use YangSheep\AdminMenu\Takeover\YSTakeoverText;

defined( 'ABSPATH' ) || exit;

/**
 * 換掉 Admin Menu Editor、WPS Hide Login、LoginPress、Simple History：設定搬過來，並停用它們。
 */
final class YSTakeoverCommand {

	/** 子行程輸出的那一行開頭。 */
	private const LINE = 'YSTK1 ';

	/** 子行程中途沒有回來時，最多接著做幾次。 */
	private const MOST_RETRIES = 3;

	/** 站上有 Admin Menu Editor 時，這幾個動作要讀後台選單。 */
	private const READS_MENU = [ 'plan', 'run', 'start', 'next' ];

	/** 這個行程已經載入過後台選單。 */
	private static bool $loaded = false;

	/** 下的是哪一個指令；結果的 action 照它寫。 */
	private string $method = 'status';

	/** 清單各段的標題。 */
	private const PARTS = [
		'moves'    => '會搬過去的',
		'look'     => '請看一眼',
		'narrower' => '有人會少看到',
		'lost'     => '不會搬的',
		'wider'    => '有人會多看到',
		'blocks'   => '不能搬的原因',
		'notes'    => '提醒',
	];

	/** Simple History 沒有設定要搬，這幾段換個標題。 */
	private const PARTS_HISTORY = [ 'moves' => '會換成', 'lost' => '會少掉的', 'blocks' => '不能停用的原因' ];

	/**
	 * 站上有哪幾支、能不能搬、上次搬到哪裡。
	 *
	 * ## OPTIONS
	 *
	 * [--only=<jobs>]
	 * : hide-login、menu-editor、loginpress、simple-history；多個用逗號隔開。沒給是四個都看，站上有在跑的才做。
	 *
	 * [--format=<format>]
	 * : table（預設）或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu takeover status
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function status( $args, $assoc_args ): void {
		$this->end( 'status', $this->ask( 'status', [ 'only' => $this->only( 'status', $assoc_args ) ], $assoc_args ), $assoc_args );
	}

	/**
	 * 列出會搬過去的、會不見的、誰會少看到。不寫入。
	 *
	 * ## OPTIONS
	 *
	 * [--only=<jobs>]
	 * : hide-login、menu-editor、loginpress、simple-history；多個用逗號隔開。沒給是四個都看，站上有在跑的才做。
	 *
	 * [--format=<format>]
	 * : table（預設）或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu takeover plan
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function plan( $args, $assoc_args ): void {
		$this->end( 'plan', $this->ask( 'plan', [ 'only' => $this->only( 'plan', $assoc_args ) ], $assoc_args ), $assoc_args );
	}

	/**
	 * 搬過來、核對、停用舊外掛、再核對。上次沒做完的會接著做。
	 *
	 * ## OPTIONS
	 *
	 * [--only=<jobs>]
	 * : hide-login、menu-editor、loginpress、simple-history；多個用逗號隔開。沒給是四個都看，站上有在跑的才做。
	 *
	 * [--yes]
	 * : 不詢問，直接做。
	 *
	 * [--format=<format>]
	 * : table（預設）或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu takeover run --yes
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function run( $args, $assoc_args ): void {
		$only = $this->only( 'run', $assoc_args );
		$this->go( 'run', $only, $assoc_args );
	}

	/**
	 * 改回去：重新啟用舊外掛，放回搬之前的設定。
	 *
	 * ## OPTIONS
	 *
	 * [--only=<jobs>]
	 * : 只改回這幾個；多個用逗號隔開。沒給是全部搬過的。
	 *
	 * [--yes]
	 * : 不詢問，直接做。搬完後改過的設定會不見。
	 *
	 * [--format=<format>]
	 * : table（預設）或 json。
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-admin-menu takeover undo --yes
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function undo( $args, $assoc_args ): void {
		$only = $this->only( 'undo', $assoc_args );
		$this->go( 'undo', $only, $assoc_args );
	}

	/**
	 * 內部使用：在有後台選單的子行程裡做一個動作，印一行結果。
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status、plan、start、next、undo-plan、undo-start。
	 *
	 * [--input=<data>]
	 * : base64 的 JSON。
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function step( $args, $assoc_args ): void {
		if ( ! defined( 'YS_ADMIN_MENU_TAKEOVER' ) ) {
			\WP_CLI::error( '這是內部用的指令，請改用 status、plan、run、undo。' );
		}
		$in  = json_decode( (string) base64_decode( (string) ( $assoc_args['input'] ?? '' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 外層包的參數。
		$out = self::work( (string) ( $args[0] ?? '' ), is_array( $in ) ? $in : [] );
		\WP_CLI::line( "\n" . self::LINE . wp_json_encode( $out ) ); // 前面先換行：別的外掛印到一半的字不可以黏在同一行。
	}

	/* ─────────────────────────── 外層 ─────────────────────────── */

	/** @param string[] $only @param array<string,string> $assoc_args */
	private function go( string $action, array $only, array $assoc_args ): void {
		$input = [ 'only' => $only ];
		$now   = $this->ask( 'status', $input, $assoc_args );
		$left  = null !== $now && 'unfinished' === $now['result'] && $action === ( $now['last']['action'] ?? '' );
		$plan  = $left && 'run' === $action ? $now : $this->ask( 'undo' === $action ? 'undo-plan' : 'plan', $input, $assoc_args );
		if ( null === $plan || 'nothing' === $plan['result'] || 'failed' === $plan['result'] || ( 'plan' === $plan['action'] && 'ready' !== $plan['result'] ) ) {
			$this->end( $action, $plan, $assoc_args );
			return;
		}
		if ( $left ) {
			$this->say( ( 'undo' === $action ? '上次改回去改到一半：' : '上次搬到一半：' ) . $now['text'] );
		}
		if ( ! $this->sure( $action, $plan, $assoc_args ) ) {
			$this->end( $action, self::no_answer( $plan ), $assoc_args );
			return;
		}
		$start = 'undo' === $action ? [ 'undo-start', $input + [ 'accept_loss' => true ] ] : [ 'start', $input + [ 'hash' => $plan['hash'] ] ];
		$out   = $this->ask( $start[0], $start[1], $assoc_args );
		for ( $lost = 0; null === $out || $out['more']; ) {
			if ( null !== $out ) {
				$this->say( $out['text'] );
				$out = $this->ask( 'next', [ 'run' => $out['run'] ], $assoc_args );
				continue;
			}
			// 子行程沒有回來（例如舊外掛停用時讓它當掉）：看停在哪裡，接著做。
			if ( ++$lost > self::MOST_RETRIES ) {
				break;
			}
			$now = $this->ask( 'status', $input, $assoc_args );
			if ( null === $now || 'unfinished' !== $now['result'] ) {
				$out = $now;
				break;
			}
			$this->say( $now['text'] );
			$out = 'undo' === $action ? $this->ask( 'undo-start', $input + [ 'accept_loss' => true ], $assoc_args ) : $this->ask( 'start', $input + [ 'hash' => $now['hash'] ], $assoc_args );
		}
		$this->end( $action, $out, $assoc_args );
	}

	/**
	 * 叫子行程做一個動作。
	 *
	 * @param array<string,mixed>  $input
	 * @param array<string,string> $assoc_args
	 * @return array<string,mixed>|null null＝沒有回來。
	 */
	private function ask( string $action, array $input, array $assoc_args ): ?array {
		if ( defined( 'YS_ADMIN_MENU_TAKEOVER' ) ) {
			$this->by_hand( $assoc_args ); // 照著印出來的那一行打的：這個行程自己就有後台選單，做一步就結束。
		}
		if ( ! function_exists( 'proc_open' ) || ! function_exists( 'proc_close' ) ) {
			$this->end( $this->method, array_merge( YSTakeover::refused( 'no_launch' ), [ 'require' => self::context_file() ] ), $assoc_args );
		}
		$ran = \WP_CLI::runcommand(
			'ys-admin-menu takeover step ' . $action . ' --input=' . base64_encode( (string) wp_json_encode( $input ) ) . self::as_admin( $action ) . ' --require=' . escapeshellarg( self::context_file() ) . ' 2>&1', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 只是包參數，免得引號出錯。2>&1：WP-CLI 先讀完 stdout 才讀 stderr，子行程的警告一多就會互等、卡住不動。
			[ 'launch' => true, 'return' => 'all', 'exit_error' => false ]
		);
		$out = null;
		foreach ( explode( "\n", (string) $ran->stdout ) as $line ) {
			if ( 0 === strpos( $line, self::LINE ) ) {
				$out = json_decode( substr( $line, strlen( self::LINE ) ), true );
			} elseif ( '' !== trim( $line ) ) {
				$this->say( rtrim( $line ) ); // 別的外掛印的，不可以混進結果。
			}
		}
		return is_array( $out ) ? $out : null;
	}

	/** 印結果、結束。 @param array<string,mixed>|null $out @param array<string,string> $assoc_args */
	private function end( string $action, ?array $out, array $assoc_args ): void {
		$out           = $out ?? YSTakeover::refused( 'step_failed' );
		$out['action'] = $action; // 讀 JSON 的程式看的是下了哪個指令，不是裡面走到哪一段。
		$code          = self::exit_code( $action, $out );
		$file          = $out['require'] ?? '';
		unset( $out['require'] );
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			if ( '' !== $file ) {
				$this->say( self::by_hand_line( $file, $assoc_args ) );
			}
			\WP_CLI::line( (string) wp_json_encode( $out ) );
		} else {
			foreach ( self::table( $action, $out ) as $line ) {
				\WP_CLI::line( $line );
			}
			if ( '' !== $file ) {
				\WP_CLI::line( self::by_hand_line( $file, $assoc_args ) );
			}
		}
		\WP_CLI::halt( $code );
	}

	/** @param array<string,mixed> $out */
	public static function exit_code( string $action, array $out ): int {
		if ( 'status' === $action ) {
			return in_array( $out['code'], [ 'step_failed', 'no_launch' ], true ) ? 1 : 0;
		}
		if ( 'nothing' === $out['result'] && '' === $out['code'] ) {
			return 0;
		}
		if ( 'plan' === $action ) {
			if ( ! in_array( $out['result'], [ 'ready', 'partial' ], true ) || 'no_menu' === $out['code'] ) {
				return 1;
			}
			return in_array( false, array_column( $out['jobs'], 'can' ), true ) ? 2 : 0;
		}
		if ( 'partial' === $out['result'] ) {
			return 2;
		}
		return in_array( $out['result'], [ 'done', 'undone' ], true ) ? 0 : 1;
	}

	/** @param array<string,mixed> $plan @return array<string,mixed> */
	private static function no_answer( array $plan ): array {
		return array_merge( $plan, [ 'code' => 'need_yes', 'text' => YSTakeoverText::say( 'need_yes' ) ] );
	}

	/** 要不要做。 @param array<string,mixed> $plan @param array<string,string> $assoc_args */
	private function sure( string $action, array $plan, array $assoc_args ): bool {
		if ( ! empty( $assoc_args['yes'] ) ) {
			return true;
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) || ! function_exists( 'stream_isatty' ) || ! stream_isatty( STDIN ) ) {
			return false;
		}
		foreach ( self::table( $action, $plan ) as $line ) {
			\WP_CLI::line( $line );
		}
		$off = [] !== array_filter( $plan['jobs'], static fn( array $job ): bool => $job['can'] && $job['active'] ); // 這一次有沒有要停用的。
		fwrite( STDOUT, ( 'undo' === $action ? '確定要改回去嗎？' : ( $off ? '確定要搬過來並停用嗎？' : '確定要搬過來嗎？' ) ) . ' [y/N] ' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- 終端機。
		return 'y' === strtolower( trim( (string) fgets( STDIN ) ) );
	}

	/**
	 * --only 的內容；有不認得的就停。順便擋掉會算錯的寫法。
	 *
	 * @param string               $action 下的是哪一個指令。
	 * @param array<string,string> $assoc_args
	 * @return string[]
	 */
	private function only( string $action, array $assoc_args ): array {
		$this->method = $action;
		$skip         = \WP_CLI::get_config( 'skip-plugins' );
		if ( null !== $skip && false !== $skip && '' !== $skip && [] !== $skip ) {
			$this->wrong( 'skip_plugins', [], $assoc_args );
		}
		if ( ! isset( $assoc_args['only'] ) ) {
			return [];
		}
		$only = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['only'] ) ), 'strlen' ) );
		$odd  = array_diff( $only, YSTakeover::ORDER );
		if ( [] !== $odd || [] === $only ) {
			$this->wrong( 'bad_only', [ 'known' => implode( '、', YSTakeover::ORDER ), 'got' => (string) $assoc_args['only'] ], $assoc_args );
		}
		return $only;
	}

	/** 指令打錯：什麼都不做就結束。要 JSON 的照樣印一行 JSON。 @param array<string,string> $args @param array<string,string> $assoc_args */
	private function wrong( string $code, array $args, array $assoc_args ): void {
		$text = YSTakeoverText::say( $code, $args );
		if ( 'json' !== ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::error( $text );
		}
		\WP_CLI::line( (string) wp_json_encode( array_merge( YSTakeover::refused( $code, $this->method ), [ 'text' => $text ] ) ) );
		\WP_CLI::halt( 1 );
	}

	/** 進度與別人印的字走 stderr，stdout 只留結果。 */
	private function say( string $text ): void {
		if ( '' !== $text ) {
			fwrite( STDERR, $text . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- 終端機。
		}
	}

	/**
	 * 給人看的樣子。
	 *
	 * @param array<string,mixed> $out
	 * @return string[]
	 */
	private static function table( string $action, array $out ): array {
		$say = [];
		foreach ( $out['jobs'] as $job ) {
			$state = 'plan' === $action || 'waiting' === $job['step'] ? ( $job['can'] ? '可以' : '不能' ) . ( 'simple-history' === $job['id'] ? '換掉' : '搬' ) : YSTakeoverText::step( $job['id'], 'at_' . YSTakeoverSteps::shown( $job['step'], $job['active'] ), [ 'plugin' => $job['label'], 'reason' => $job['why'] ] );
			$say[] = $job['label'] . ( '' === $job['version'] ? '' : ' ' . $job['version'] ) . '（' . ( $job['active'] ? '啟用中' : '沒有啟用' ) . '）：' . $state;
			foreach ( array_replace( self::PARTS, 'simple-history' === $job['id'] ? self::PARTS_HISTORY : [] ) as $key => $title ) {
				if ( [] === $job[ $key ] ) {
					continue;
				}
				$say[] = '  ' . $title;
				foreach ( $job[ $key ] as $line ) {
					$say[] = '    ' . $line['text'] . ( [] === $line['items'] ? '' : ' ' . implode( '、', $line['items'] ) );
				}
			}
			if ( null !== $job['checked'] ) {
				$say[] = sprintf( '  算過 %d 種帳號、%d 個網址', $job['checked']['people'], $job['checked']['pages'] );
			}
		}
		if ( null !== $out['login'] ) {
			$say[] = '登入網址：' . $out['login']['url'] . ( 'unknown' === $out['login']['check'] ? '（' . YSTakeoverText::say( 'login_not_checked' ) . '）' : '' );
		}
		if ( 'undo' === $action && [] !== $out['undo']['changed'] ) {
			$say[] = '搬完後改過、改回去會不見：' . implode( '、', $out['undo']['changed'] );
		}
		$only = [ 'simple-history' ] === array_column( $out['jobs'], 'id' );
		$end  = [
			'nothing'    => 'undo' === $action ? '沒有搬過，不用改回去。' : '站上沒有要搬的外掛。',
			'done'       => $only ? '換好了。' : '搬好了。',
			'undone'     => '已改回去。',
			'partial'    => 'plan' === $action || 'status' === $action ? ( $only ? '現在不能停用它：' : '現在不能搬：' ) : '沒有全部完成：',
			'unfinished' => '還沒做完：',
			'failed'     => '沒有完成：',
		][ $out['result'] ] ?? '';
		if ( 'need_yes' === $out['code'] ) {
			$say[] = $out['text'];
		} elseif ( '' !== $end || '' !== $out['text'] ) {
			$say[] = $end . $out['text'];
		}
		return $say;
	}

	/* ─────────────────────────── 內層 ─────────────────────────── */

	/**
	 * 這個行程有後台選單：做一個動作。
	 *
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>
	 */
	private static function work( string $action, array $in ): array {
		$only = array_values( array_filter( is_array( $in['only'] ?? null ) ? $in['only'] : [], 'is_string' ) );
		if ( ! self::$loaded && in_array( $action, self::READS_MENU, true ) && YSTakeover::needs_menu() ) {
			$admin = self::admin_id();
			if ( 0 === $admin ) {
				return YSTakeover::refused( 'no_menu', $action );
			}
			if ( get_current_user_id() !== $admin ) {
				return array_merge( YSTakeover::refused( 'need_user', $action ), [ 'require' => self::context_file() ] );
			}
			self::load_menu( 'plan' !== $action );
		}
		switch ( $action ) {
			case 'plan':
				return YSTakeover::plan( $only, true );
			case 'start':
				return YSTakeover::start( $only, (string) ( $in['hash'] ?? '' ), 0, true );
			case 'next':
				return YSTakeover::next( (string) ( $in['run'] ?? '' ), [], true );
			case 'undo-plan':
				return YSTakeover::undo_plan( $only );
			case 'undo-start':
				return YSTakeover::start_undo( $only, ! empty( $in['accept_loss'] ), 0, true );
			default:
				return YSTakeover::status( $only );
		}
	}

	/** 載入後台選單；載入完就換回沒有人，操作歷史才會記成命令列做的。同一個行程只能一次。 */
	private static function load_menu( bool $keep_moves ): void {
		self::$loaded = true;
		YSTakeoverMenu::arm( $keep_moves );
		YSTakeoverMenu::load_admin_menu();
		wp_set_current_user( 0 );
	}

	/** 要讀選單的動作用哪個帳號執行；不用讀是空字串。 */
	private static function as_admin( string $action ): string {
		$admin = in_array( $action, self::READS_MENU, true ) && YSTakeover::needs_menu() ? self::admin_id() : 0;
		return 0 === $admin ? '' : ' --user=' . $admin;
	}

	/** Admin Menu Editor 只給一個帳號用時用那個帳號；否則編號最小、角色資料裡真的有 manage_options 的。找不到是 0。 */
	private static function admin_id(): int {
		foreach ( [ 'ws_menu_editor_pro', 'ws_menu_editor' ] as $name ) {
			$saved = YSMenuEditorReader::unpack( get_option( $name ) ); // 它可以存成壓縮的或 JSON；讀不懂的，算清單時會擋下。
			$owner = is_array( $saved ) && 'specific_user' === ( $saved['plugin_access'] ?? '' ) ? (int) ( $saved['allowed_user_id'] ?? 0 ) : 0;
			if ( $owner > 0 && YSTakeoverPeople::raw_can( $owner, 'manage_options' ) ) {
				return $owner;
			}
		}
		$roles = array_keys( array_filter( wp_roles()->roles, static fn( array $role ): bool => ! empty( $role['capabilities']['manage_options'] ) ) );
		foreach ( [] === $roles ? [] : get_users( [ 'role__in' => $roles, 'orderby' => 'ID', 'order' => 'ASC', 'number' => 50, 'fields' => 'ID' ] ) as $id ) {
			if ( YSTakeoverPeople::raw_can( (int) $id, 'manage_options' ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/** 照著印出來的那一行打的：做一步就結束，還沒做完請他再打一次。 @param array<string,string> $assoc_args */
	private function by_hand( array $assoc_args ): void {
		$words  = \WP_CLI::get_runner()->arguments;
		$action = is_array( $words ) ? (string) end( $words ) : 'status';
		$only   = $this->only( $action, $assoc_args );
		if ( ! in_array( $action, [ 'run', 'undo' ], true ) ) {
			$this->end( $action, self::work( $action, [ 'only' => $only ] ), $assoc_args );
		}
		$now  = self::work( 'status', [ 'only' => $only ] );
		$left = 'unfinished' === $now['result'] && $action === ( $now['last']['action'] ?? '' );
		$plan = $left && 'run' === $action ? $now : self::work( 'undo' === $action ? 'undo-plan' : 'plan', [ 'only' => $only ] );
		$can  = $left || 'ready' === $plan['result'];
		if ( ! $can || ! $this->sure( $action, $plan, $assoc_args ) ) {
			$this->end( $action, $can ? self::no_answer( $plan ) : $plan, $assoc_args );
		}
		$out = 'undo' === $action ? self::work( 'undo-start', [ 'only' => $only, 'accept_loss' => true ] ) : self::work( 'start', [ 'only' => $only, 'hash' => $plan['hash'] ] );
		$out = $out['more'] ? self::work( 'next', [ 'run' => $out['run'] ] ) : $out;
		if ( $out['more'] ) {
			$out = array_merge( $out, [ 'code' => 'more', 'text' => YSTakeoverText::say( 'more' ) ] );
		}
		$this->end( $action, $out, $assoc_args );
	}

	private static function context_file(): string {
		return YS_ADMIN_MENU_PLUGIN_DIR . 'src/Takeover/admin-context.php';
	}

	/** 請人照打的那一行。 @param array<string,string> $assoc_args */
	private static function by_hand_line( string $file, array $assoc_args ): string {
		$words = \WP_CLI::get_runner()->arguments;
		$words = is_array( $words ) ? $words : [];
		$last  = (string) end( $words );
		return 'wp ' . implode( ' ', $words ) . ( isset( $assoc_args['only'] ) ? ' --only=' . $assoc_args['only'] : '' ) . ( in_array( $last, [ 'run', 'undo' ], true ) ? ' --yes' : '' ) . self::as_admin( $last ) . ' --require=' . escapeshellarg( $file );
	}
}
