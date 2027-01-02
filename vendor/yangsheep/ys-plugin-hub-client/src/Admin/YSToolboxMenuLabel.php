<?php
/**
 * 與 2.0.9 開發期間副本同名的轉接類別。
 *
 * @package YangSheep\PluginHubClient\Admin
 */

namespace YangSheep\PluginHubClient\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 2.0.9 開發期間的副本在載入檔守門前做這件事：類別不存在才 require 自己的 YSToolboxMenuLabel，然後呼叫 register()；
 * 那一份把頂層改成沒有發布的「YS 外掛市集」。
 *
 * 本版的載入檔先宣告同名類別，那一份就不會載入；它呼叫的 register()、apply() 轉給 YSToolboxLabelPass，
 * 名稱照「YS 工具箱」。那一份先載入時這支不會被用到，由 YSToolboxLabelPass 在它之後改回來。
 */
final class YSToolboxMenuLabel {

    /**
     * 開發期副本載入檔呼叫的入口：只註冊名稱校正（重複呼叫不會多註冊）。
     */
    public static function register(): void {
        if ( self::has_label_pass() ) {
            YSToolboxLabelPass::register();
        }
    }

    /**
     * 與開發期副本同名的公開方法，行為改成名稱校正。
     */
    public static function apply(): void {
        if ( self::has_label_pass() ) {
            YSToolboxLabelPass::apply();
        }
    }

    /**
     * 名稱校正類別在不在；還沒載入就從同一個資料夾載入。
     *
     * 更新外掛後的一兩秒，載入檔可能還是更新前的舊檔：它載入這個類別後馬上呼叫 register()，
     * 不知道後來才有 YSToolboxLabelPass，那時自動載入也還沒註冊。檔案不在時只是不校正名稱。
     */
    private static function has_label_pass(): bool {
        if ( ! class_exists( YSToolboxLabelPass::class, false ) && file_exists( __DIR__ . '/YSToolboxLabelPass.php' ) ) {
            require_once __DIR__ . '/YSToolboxLabelPass.php';
        }

        return class_exists( YSToolboxLabelPass::class, false );
    }
}
