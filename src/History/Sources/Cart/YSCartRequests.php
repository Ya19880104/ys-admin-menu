<?php
/**
 * YS CART 後台會寫入的頁面、表單與 REST 路徑對照（v1.13.0）：只有表，沒有邏輯。
 *
 * 現在的 YS CART 改商品分類、優惠券、折扣、設定時不會通知其他外掛，只能從「誰在哪一頁送出了什麼」知道。
 * 沒列在這裡的 REST 路徑（預覽、測試、查詢，或已經有明確 hook 的）不記。
 *
 * @package YangSheep\AdminMenu\History\Sources\Cart
 * @since   1.13.0
 */

namespace YangSheep\AdminMenu\History\Sources\Cart;

defined( 'ABSPATH' ) || exit;

final class YSCartRequests {

	/** 後台 REST 的開頭。 */
	public const REST = '/ys-ecommerce-headless/v1/admin/';

	/** 改一種對象的頁面：頁面 => [ 種類, 表單裡的編號欄, 名稱欄 ]。 */
	public const OBJECT_PAGES = [
		'ys-ec-products'         => [ 'product', 'product_id', 'title' ],
		'ys-ec-categories'       => [ 'category', 'category_id', 'name' ],
		'ys-ec-brands'           => [ 'brand', 'brand_id', 'brand_name' ],
		'ys-ec-digital-files'    => [ 'file', 'file_id', 'file_name' ],
		'ys-ec-coupons'          => [ 'coupon', 'coupon_id', 'code' ],
		'ys-ec-discounts'        => [ 'discount', 'discount_id', 'title' ],
		'ys-ec-addon-campaigns'  => [ 'addon', 'campaign_id', 'title' ],
		'ys-ec-combos'           => [ 'combo', 'combo_id', 'title' ],
		'ys-ec-member-tiers'     => [ 'tier', 'tier_id', 'name' ],
		'ys-ec-credit-rules'     => [ 'credit_rule', 'rule_id', 'rule_name' ],
		'ys-ec-credit-campaigns' => [ 'credit_campaign', 'campaign_id', 'campaign_name' ],
		'ys-ec-webhooks'         => [ 'webhook', 'webhook_id', 'name' ],
	];

	/** 設定頁：頁面 => 名稱。金流、物流、發票的設定要另外標示，見 MONEY_PAGES。 */
	public const SETTING_PAGES = [
		'ys-ec-settings'               => '商店設定',
		'ys-ec-emails'                 => 'Email 範本',
		'ys-ec-print-settings'         => '列印設定',
		'ys-ec-social-login'           => '社群登入設定',
		'ys-ec-ai-settings'            => '文案產生工具設定',
		'ys-cart-design-system'        => '前台配色',
		'ys-ec-credit-settings'        => '購物金設定',
		'ys-ec-discount-settings'      => '折扣設定',
		'ys-ec-page-settings'          => '頁面設定',
		'ys-ec-install-wizard'         => '安裝精靈',
		'ys-cart-whitelabel'           => '白牌設定',
		'ys-cart-admin-theme'          => '後台選單樣式',
		'ys-cart-platform-advanced-ui' => '進階介面',
		'ys-ec-logs'                   => '系統日誌',
		'ys-ec-help'                   => '使用說明',
	];

	public const MONEY_PAGES = [
		'ys-ec-payment-setup'     => '金流設定',
		'ys-ec-providers'         => '金物流供應商',
		'ys-ec-shipping'          => '物流設定',
		'ys-ec-provider-rules'    => '限制規則',
		'ys-ec-invoice-settings'  => '發票設定',
		'ys-ec-invoice-providers' => '發票供應商',
		'ys-ec-donate-codes'      => '發票捐贈碼',
		'ys-ec-amego'             => '發票供應商',
		'ys-ec-payuni'            => 'PAYUNi 設定',
		'ys-ec-shopline'          => 'SHOPLINE Payments 設定',
	];

	/** 商店設定的分頁。 */
	public const TABS = [
		'general'        => '基本資料',
		'pricing'        => '價格與計算',
		'notifications'  => '訂單通知',
		'product_images' => '商品圖',
		'shop'           => '商品頁設定',
		'style'          => '視覺設計',
		'search'         => '搜尋設定',
		'seo'            => '搜尋引擎索引',
		'checkout'       => '結帳設定',
		'temperature'    => '多溫層',
		'subscription'   => '訂閱設定',
		'birthday'       => '會員生日',
		'legal'          => '隱私與條款',
		'security'       => '安全設定',
		'advanced'       => '進階設定',
		'readiness'      => '升級就緒',
		'enabled'        => '物流方式',
		'custom'         => '自訂物流',
		'cod'            => '貨到付款',
		'pickup'         => '門市自取',
	];

	/** 訂單頁的表單：認得出是哪一張的欄位 => 做了什麼。改狀態另外有 hook，不列。 */
	public const ORDER_FORMS = [
		'admin_note_order_id'              => '儲存內部備註',
		'manual_shipping_order_id'         => '儲存手動出貨資料',
		'update_address_order_id'          => '儲存地址',
		'destination_choice_order_id'      => '選擇收件地址',
		'update_customer_info_order_id'    => '儲存顧客資料',
		'autofill_customer_order_id'       => '帶入會員資料',
		'remit_confirm_order_id'           => '確認收到轉帳',
		'remit_reject_order_id'            => '退回轉帳回報',
		'provider_backfill_order_id'       => '補登付款紀錄',
		'manual_collection_order_id'       => '登記人工收款',
		'confirmed_unpaid_cancel_order_id' => '取消未付款訂單',
	];

	/** 訂單頁「訪客訂單連結」的兩顆按鈕。 */
	public const ORDER_LINKS = [
		'revoke' => '撤銷訪客連結',
		'resend' => '重寄訂單驗證信',
	];

	/** 訂閱頁的動作（ys_ec_sub_action）。暫停、恢復、取消、改金額有 hook，這裡是備用。 */
	public const SUBSCRIPTION_FORMS = [
		'change_schedule'               => '改扣款日',
		'pause'                         => '暫停訂閱',
		'retry_blocked'                 => '重新扣款',
		'resume'                        => '恢復訂閱',
		'cancel'                        => '取消訂閱',
		'cancel_now'                    => '立刻取消訂閱',
		'withdraw_cancel'               => '撤回取消',
		'retry'                         => '重新扣款',
		'resolve_blocked_settlement'    => '處理卡住的款項',
		'reapply_cancelled_settlement'  => '處理卡住的款項',
		'change_amount'                 => '改訂閱金額',
		'custom_order'                  => '建立單次訂單',
		'upgrade'                       => '更換方案',
		'clear_stale_lock'              => '解除卡住的扣款',
	];

	/** 會員頁的動作（ys_ec_member_action）=> [ 事件, 做了什麼 ]。預覽不記。 */
	public const MEMBER_FORMS = [
		'import_commit'    => [ 'data_imported', '匯入會員' ],
		'convert_wp_user'  => [ 'customer_updated', '把網站帳號轉成會員' ],
		'ensure_member_no' => [ 'customer_updated', '補上會員編號' ],
		'update_birthday'  => [ 'customer_updated', '改會員生日' ],
		'purge_orphan'     => [ 'customer_deleted', '清除會員資料' ],
	];

	/** 清單上的批次操作。 */
	public const BULK = [
		'activate'           => '啟用',
		'deactivate'         => '停用',
		'publish'            => '上架',
		'draft'              => '改成草稿',
		'delete'             => '刪除',
		'backorder_stop'     => '改成賣完就停售',
		'backorder_continue' => '改成賣完繼續賣',
	];

	/** 清單上的連結（GET 加上驗證碼）：動作 => [ 事件的後半段, 做了什麼 ]。 */
	public const LINKS = [
		'delete'       => [ 'deleted', '刪除' ],
		'force_delete' => [ 'deleted', '永久刪除' ],
		'restore'      => [ 'restored', '還原' ],
		'duplicate'    => [ 'created', '複製' ],
		'toggle'       => [ 'updated', '切換啟用' ],
		'sync'         => [ 'updated', '同步' ],
		'empty_trash'  => [ 'deleted', '清空垃圾桶：' ],
	];

	/** 匯出時的對象名稱。 */
	public const ENTITIES = [
		'products'      => '商品',
		'orders'        => '訂單',
		'subscriptions' => '訂閱',
		'customers'     => '會員',
		'inventory'     => '庫存',
		'credits'       => '購物金',
	];

	/**
	 * 後台 REST：路徑（編號換成 #）=> [ 事件, 種類（空的＝沒有特定對象）, 做了什麼, 等級 ]。
	 * 同一個請求已經有明確事件時不寫，所以有 hook 的也可以列著當備用。
	 */
	public const ROUTES = [
		'orders/#'                                => [ 'order_deleted', 'order', '永久刪除訂單', 'notice' ],
		'orders/#/trash'                          => [ 'order_trashed', 'order', '把訂單移到垃圾桶', 'notice' ],
		'orders/bulk-trash'                       => [ 'order_trashed', '', '把訂單移到垃圾桶', 'notice' ],
		'orders/bulk-delete'                      => [ 'order_deleted', '', '永久刪除訂單', 'notice' ],
		'orders/empty-trash'                      => [ 'order_deleted', '', '清空訂單垃圾桶', 'notice' ],
		'orders/#/late-payment-ack'               => [ 'order_updated', 'order', '確認逾期付款', 'info' ],
		'orders/#/link-customer'                  => [ 'order_updated', 'order', '把訂單連到會員', 'info' ],
		'orders/#/cancel-only-invoice-keep'       => [ 'order_updated', 'order', '取消訂單，發票保留', 'notice' ],
		'orders/#/cancel-paid'                    => [ 'order_updated', 'order', '取消已付款訂單', 'notice' ],
		'orders/#/cancel-unpaid'                  => [ 'order_updated', 'order', '取消未付款訂單', 'info' ],
		'orders/#/refund'                         => [ 'refund_requested', 'order', '送出退款', 'notice' ],
		'orders/#/refund-resolve'                 => [ 'refund_resolved', 'order', '確認退款結果', 'notice' ],
		'orders/#/shipment'                       => [ 'shipment_created', 'order', '建立物流單', 'info' ],
		'orders/#/shipment/cancel'                => [ 'shipment_canceled', 'order', '取消物流單', 'notice' ],
		'orders/#/shipment/recreate'              => [ 'shipment_created', 'order', '重新建立物流單', 'info' ],
		'orders/#/shipment/resolve'               => [ 'shipment_updated', 'order', '處理物流單', 'info' ],
		'orders/#/change-store'                   => [ 'order_updated', 'order', '改取貨門市', 'info' ],
		'orders/bulk-print'                       => [ 'order_printed', '', '列印訂單', 'info' ],
		'orders/batch-print'                      => [ 'order_printed', '', '列印訂單', 'info' ],
		'shipping-labels/print'                   => [ 'order_printed', '', '列印物流單', 'info' ],
		'orders/#/invoice/issue'                  => [ 'invoice_updated', 'order', '開立發票', 'info' ],
		'orders/#/invoice/void'                   => [ 'invoice_updated', 'order', '作廢發票', 'notice' ],
		'orders/#/invoice/manual-issued'          => [ 'invoice_updated', 'order', '登記自行開立的發票', 'info' ],
		'orders/export'                           => [ 'data_exported', '', '匯出訂單', 'notice' ],

		'subscriptions'                           => [ 'subscription_created', 'subscription', '新增訂閱', 'info' ],
		'subscriptions/#'                         => [ 'subscription_trashed', 'subscription', '把訂閱移到垃圾桶', 'notice' ],
		'subscriptions/#/cancel'                  => [ 'subscription_canceled', 'subscription', '取消訂閱', 'notice' ],
		'subscriptions/#/cancel-now'              => [ 'subscription_canceled', 'subscription', '立刻取消訂閱', 'notice' ],
		'subscriptions/#/withdraw-cancel'         => [ 'subscription_updated', 'subscription', '撤回取消', 'info' ],
		'subscriptions/#/card'                    => [ 'subscription_updated', 'subscription', '換扣款的卡片', 'notice' ],
		'subscriptions/#/schedule'                => [ 'subscription_updated', 'subscription', '改扣款日', 'info' ],
		'subscriptions/#/fulfillment'             => [ 'subscription_updated', 'subscription', '改收件資料', 'info' ],
		'subscriptions/#/early-renewal/execute'   => [ 'subscription_updated', 'subscription', '提前續訂', 'notice' ],
		'subscriptions/#/manual-renewal/execute'  => [ 'subscription_updated', 'subscription', '手動續訂', 'notice' ],
		'subscriptions/#/period-resolution'       => [ 'subscription_period_resolved', 'subscription', '處理卡住的這一期', 'info' ],
		'subscriptions/#/refund-and-skip'         => [ 'subscription_updated', 'subscription', '退款並跳過這一期', 'notice' ],
		'subscriptions/#/release-refunded-period' => [ 'subscription_updated', 'subscription', '釋出已退款的這一期', 'info' ],
		'subscriptions/#/skip'                    => [ 'subscription_skipped', 'subscription', '跳過一期', 'info' ],
		'subscriptions/#/undo-skip'               => [ 'subscription_skip_undone', 'subscription', '取消跳過', 'info' ],
		'subscriptions/#/restore'                 => [ 'subscription_restored', 'subscription', '還原訂閱', 'info' ],
		'subscriptions/#/purge'                   => [ 'subscription_deleted', 'subscription', '永久刪除訂閱', 'notice' ],
		'subscriptions/bulk-cancel'               => [ 'subscription_canceled', '', '取消訂閱', 'notice' ],
		'subscriptions/bulk-delete'               => [ 'subscription_trashed', '', '把訂閱移到垃圾桶', 'notice' ],
		'subscriptions/bulk-restore'              => [ 'subscription_restored', '', '還原訂閱', 'info' ],
		'subscriptions/empty-trash'               => [ 'subscription_deleted', '', '清空訂閱垃圾桶', 'notice' ],
		'subscriptions/export'                    => [ 'data_exported', '', '匯出訂閱', 'notice' ],

		'products/#/toggle-featured'              => [ 'product_updated', 'product', '切換精選商品', 'info' ],
		'products/#/revisions/#/restore-deep'     => [ 'product_updated', 'product', '把商品還原成較早的版本', 'notice' ],

		'customers/#/change-tier'                 => [ 'customer_updated', 'customer', '改會員等級', 'info' ],
		'customers/segment/batch-credits'         => [ 'credit_batch', '', '批次發購物金給會員', 'notice' ],
		'customers/segment/batch-coupons'         => [ 'coupon_granted', '', '批次發優惠券給會員', 'notice' ],
		'members/bulk-change-tier'                => [ 'customer_updated', '', '批次改會員等級', 'info' ],
		'members/#/ensure-member-no'              => [ 'customer_updated', 'customer', '補上會員編號', 'info' ],
		'members/convert-wp-user'                 => [ 'customer_updated', '', '把網站帳號轉成會員', 'info' ],
		'members/import'                          => [ 'data_imported', '', '匯入會員', 'notice' ],

		'import-export/export'                    => [ 'data_exported', '', '匯出', 'notice' ],
		'export-jobs/#/download'                  => [ 'data_exported', '', '下載匯出的檔案', 'notice' ],

		'api-keys'                                => [ 'api_key_created', '', '新增 API 金鑰', 'warning' ],
		'api-keys/#/name'                         => [ 'api_key_updated', '', '改 API 金鑰的名稱', 'notice' ],
		'api-keys/#/scopes'                       => [ 'api_key_updated', '', '改 API 金鑰的權限', 'warning' ],
		'api-keys/#/sources'                      => [ 'api_key_updated', '', '改 API 金鑰允許的來源', 'warning' ],
		'api-keys/#/rotate'                       => [ 'api_key_updated', '', '更換 API 金鑰', 'warning' ],
		'api-keys/#/suspend'                      => [ 'api_key_updated', '', '停用 API 金鑰', 'warning' ],
		'api-keys/#/resume'                       => [ 'api_key_updated', '', '恢復 API 金鑰', 'warning' ],
		'api-keys/#/revoke'                       => [ 'api_key_revoked', '', '撤銷 API 金鑰', 'warning' ],
		'site-lock/confirm-clone'                 => [ 'site_confirmed', '', '確認網站搬家', 'warning' ],
		'site-lock/relock'                        => [ 'site_confirmed', '', '重新鎖定網站', 'warning' ],
		'access/action'                           => [ 'license_updated', '', '處理 YS CART 授權', 'notice' ],
		'install/activate-license'                => [ 'license_updated', '', '啟用 YS CART 授權', 'notice' ],
		'permissions/menu-config'                 => [ 'permission_updated', '', '儲存選單與權限', 'warning' ],

		'install/save-settings'                   => [ 'settings_updated', '', '儲存安裝精靈的設定', 'info' ],
		'install/run-pages'                       => [ 'settings_updated', '', '產生商店頁面', 'info' ],
		'ai/settings'                             => [ 'settings_updated', '', '儲存文案產生工具設定', 'notice' ],
		'ai/templates'                            => [ 'settings_updated', '', '儲存文案產生工具的範本', 'info' ],
		'ai/templates/#'                          => [ 'settings_updated', '', '刪除文案產生工具的範本', 'info' ],
		'print/settings'                          => [ 'settings_updated', '', '儲存列印設定', 'info' ],
		'social-login/settings'                   => [ 'settings_updated', '', '儲存社群登入設定', 'notice' ],
		'whitelabel/settings'                     => [ 'settings_updated', '', '儲存白牌設定', 'info' ],
		'mt-wizard/start'                         => [ 'settings_updated', '', '開始啟用多溫層', 'notice' ],
		'mt-wizard/complete'                      => [ 'settings_updated', '', '完成啟用多溫層', 'notice' ],
		'mt-wizard/abort'                         => [ 'settings_updated', '', '取消啟用多溫層', 'notice' ],
		'invoice/settings'                        => [ 'gateway_updated', '', '儲存發票設定', 'notice' ],
		'amego/settings'                          => [ 'gateway_updated', '', '儲存發票供應商設定', 'notice' ],
		'donate-codes'                            => [ 'gateway_updated', '', '儲存發票捐贈碼', 'info' ],
		'shipping/custom-methods'                 => [ 'gateway_updated', '', '儲存自訂物流', 'notice' ],
		'shipping/restriction-rules'              => [ 'gateway_updated', '', '儲存限制規則', 'notice' ],
		'maintenance/partition-lifecycle/run'     => [ 'tool_run', '', '執行資料維護', 'notice' ],
		'maintenance/pending-indexes/run'         => [ 'tool_run', '', '執行資料維護', 'notice' ],
		'maintenance/schema-repair/run'           => [ 'tool_run', '', '執行資料維護', 'notice' ],
		'maintenance/upgrade-bridge/run'          => [ 'tool_run', '', '執行資料維護', 'notice' ],
	];
}
