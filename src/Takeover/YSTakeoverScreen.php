<?php
/**
 * v1.15.0：設定頁上「搬過來」的請求。
 *
 * 送到設定頁本身（admin.php?page=ys-admin-menu&ys_takeover=<動作>），因為完整的原始選單只有後台頁面才有；admin-post、ajax、REST 都沒有。
 * 網址帶 ys_takeover 才載入。在頁面輸出之前回 JSON 就結束；權限不過也在那裡結束，不會往下顯示頁面。
 *
 * 要原始選單的動作會先拿掉 Admin Menu Editor 與本外掛的側欄限制（YSTakeoverMenu::arm()），所以只有真的是這個請求時才接手：
 * POST、admin.php、本外掛的設定頁、動作認得。其他情形（例如直接打開網址）完全照常。
 *
 * @package YangSheep\AdminMenu\Takeover
 * @since   1.15.0
 */

namespace YangSheep\AdminMenu\Takeover;

defined( 'ABSPATH' ) || exit;

final class YSTakeoverScreen {

	public const QUERY_ARG = 'ys_takeover';

	public const ACTIONS = [ 'plan', 'start', 'next', 'undo-plan', 'undo-start', 'dismiss' ];

	private const PAGE = 'ys-admin-menu';

	public static function register(): void {
		$action = self::action();
		if ( '' === $action || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || 'admin.php' !== ( $GLOBALS['pagenow'] ?? '' ) || self::PAGE !== ( $_GET['page'] ?? '' ) || wp_doing_ajax() ) { // phpcs:ignore WordPress.Security.NonceVerification -- 這裡只決定要不要接手，nonce 在 handle() 驗。
			return;
		}
		ob_start(); // 其他外掛這時候印的警告不可以混進 JSON。
		ignore_user_abort( true ); // 按到一半關掉分頁：這一步還是做完，下次接得上。
		if ( in_array( $action, [ 'plan', 'start', 'next' ], true ) ) {
			add_action(
				'wp_loaded',
				static function () use ( $action ): void {
					if ( YSTakeover::needs_menu() ) {
						YSTakeoverMenu::arm( 'plan' !== $action );
					}
				},
				PHP_INT_MAX
			);
		}
		add_action( 'load-toplevel_page_' . self::PAGE, [ self::class, 'handle' ], PHP_INT_MIN );
		add_action( 'admin_enqueue_scripts', [ self::class, 'handle' ], PHP_INT_MIN ); // 保險：前面沒接到，也不可以往下輸出頁面。
	}

	/** 查權限與 nonce、做動作、回 JSON、結束。 */
	public static function handle(): void {
		$problem = YSTakeoverGate::problem();
		if ( '' === $problem && ! wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['nonce'] ?? null ) ? $_POST['nonce'] : '' ) ), YSTakeoverGate::NONCE ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$problem = 'expired';
		}
		if ( '' !== $problem ) {
			self::reply( YSTakeover::refused( $problem ), 403 );
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- 有的主機不准改，不准就算了。
		}
		wp_raise_memory_limit( 'admin' );
		self::reply( self::run( self::action(), self::input() ), 200 );
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>
	 */
	private static function run( string $action, array $in ): array {
		$only = array_values( array_filter( is_array( $in['only'] ?? null ) ? $in['only'] : [], 'is_string' ) );
		$text = static fn( string $key ): string => is_string( $in[ $key ] ?? null ) ? $in[ $key ] : '';
		switch ( $action ) {
			case 'plan':
				return YSTakeover::plan( $only );
			case 'start':
				return YSTakeover::start( $only, $text( 'hash' ), get_current_user_id(), false );
			case 'next':
				return YSTakeover::next( $text( 'run' ), is_array( $in['check'] ?? null ) ? $in['check'] : [] );
			case 'undo-plan':
				return YSTakeover::undo_plan( $only );
			case 'undo-start':
				return YSTakeover::start_undo( $only, true === ( $in['accept_loss'] ?? false ), get_current_user_id(), false );
			default:
				return YSTakeover::dismiss( $text( 'what' ) );
		}
	}

	private static function action(): string {
		$action = $_GET[ self::QUERY_ARG ] ?? ''; // phpcs:ignore WordPress.Security -- 只跟固定清單比。
		return is_string( $action ) && in_array( $action, self::ACTIONS, true ) ? $action : '';
	}

	/** @return array<string,mixed> */
	private static function input(): array {
		$raw  = is_string( $_POST['input'] ?? null ) ? wp_unslash( $_POST['input'] ) : ''; // phpcs:ignore WordPress.Security -- nonce 在 handle() 驗過；JSON 解開後每一格各自驗型別。
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : [];
	}

	/** @param array<string,mixed> $data */
	private static function reply( array $data, int $status ): void {
		while ( ob_get_level() > 0 && ob_end_clean() ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- 前面印出來的都丟掉。
			continue;
		}
		nocache_headers();
		wp_send_json( $data, $status );
	}
}
