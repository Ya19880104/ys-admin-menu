<?php
/**
 * 給 2.0.5 以前的主類別呼叫的空類別，不做任何事。
 *
 * 為什麼留著：2.0.7 起市集操作改走 YSHubRestController，這個類別原本已經刪掉。但從 2.0.5 以前的版本更新上來時，
 * OPcache 要過一兩秒才逐檔換新，那段時間後台跑的還是舊的 YSPluginHubClient，它會呼叫 YSHubAjaxHandler::init()；
 * 檔案不在就是致命錯誤頁。本版自己的程式不會用到這個類別。
 *
 * 什麼時候可以拿掉：客戶站上的外掛都已經更新過，不再有內附 2.0.5 以前更新元件的外掛時。
 *
 * @package YangSheep\PluginHubClient\Admin
 */

namespace YangSheep\PluginHubClient\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 只留舊主類別會呼叫的入口。
 */
final class YSHubAjaxHandler {

    /**
     * 舊主類別在後台呼叫的入口：不註冊任何 AJAX 動作。
     */
    public static function init(): void {}
}
