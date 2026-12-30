<?php
/**
 * 一種驗證方式（v1.13.0）：驗證器 App、通行密鑰、Email 驗證碼各一個實作。
 *
 * 實作本身不管「第幾次輸錯、要不要鎖、通過之後做什麼」，那些由登入流程統一處理；也不自己存進行中的狀態，
 * 狀態用 $state 交給呼叫的人保管（存在一次性的挑戰裡），下一步再交回來。
 *
 * @package YangSheep\AdminMenu\TwoFactor
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\TwoFactor;

defined( 'ABSPATH' ) || exit;

interface YSTwoFactorMethod {

	/** totp／passkey／email。 */
	public static function id(): string;

	/** 顯示名稱。 */
	public static function label(): string;

	/** 這個網站的環境能不能用（例如通行密鑰要 HTTPS）。不查資料庫。 */
	public static function available(): bool;

	/** 不能用時的原因（一句話）；能用時回空字串。 */
	public static function unavailable_reason(): string;

	/** 這個人設定過、而且現在真的驗得了（秘鑰解得開、通行密鑰屬於目前的網域）。 */
	public static function usable( int $user_id ): bool;

	/**
	 * 準備驗證：寄出驗證碼、產生通行密鑰的挑戰。不需要準備的方式回空的兩個陣列。
	 *
	 * @param array<string,mixed> $state 上一次的狀態（重寄時要用）；第一次是空陣列。
	 * @return array{state:array<string,mixed>,client:array<string,mixed>}|\WP_Error
	 *         state：伺服器保管，不可以送到瀏覽器。client：可以給瀏覽器的（遮過的 Email、幾秒後能重寄、通行密鑰選項）。
	 */
	public static function prepare( \WP_User $user, array $state );

	/**
	 * 核對。通過回 true；用過的碼、過期、不對都回 WP_Error（給使用者看的一句話）。
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $input code（文字）或 passkey（瀏覽器回傳的 JSON 文字）。
	 * @return true|\WP_Error
	 */
	public static function check( \WP_User $user, array $state, array $input );

	/**
	 * 開始設定：產生秘鑰、寄出測試碼、產生註冊用的挑戰。還沒通過驗證之前不寫進使用者資料。
	 *
	 * @param array<string,mixed> $state
	 * @return array{state:array<string,mixed>,client:array<string,mixed>}|\WP_Error
	 */
	public static function enroll( \WP_User $user, array $state );

	/**
	 * 完成設定：驗過一次才存檔，並用 YSTwoFactorUser::set_method() 記下。
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $input 同 check()；通行密鑰另有 name（這支密鑰的名稱）。
	 * @return true|\WP_Error
	 */
	public static function enroll_check( \WP_User $user, array $state, array $input );

	/** 拿掉這個人的這種方式（含 YSTwoFactorUser::set_method( …, false )）。 */
	public static function remove( int $user_id ): void;
}
