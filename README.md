# YS Admin Menu

WordPress 後台選單管理工具 — wp-admin 原生選單的拖拉排序、隱藏、重新命名、改色、角色權限、個別使用者覆寫、直接網址防護，外加原生選單樣式美化與白牌。

> 從 YS CART 抽離的獨立工具，可單獨安裝，**不依賴** YS CART。

## 功能

| 模組 | 說明 |
|------|------|
| **選單編輯** | wp-admin 左側選單拖拉排序、隱藏／顯示、重新命名、改色、插入分隔列（頂層與子選單皆可管理）；子選單可「移到主選單」或「複製到主選單」（原位置保留，複製項可另外排序、改名、換圖示、隱藏、刪除）。v1.7.0 起：任何頂層選單換圖示、開新分頁、自訂連結、子選單標題、子選單顯示在別的上層、改名時頁面標題也跟著改 |
| **權限控管** | 每個選單設定「誰看得到」：不限／只有／除了，對象可以是角色或指定帳號，可另外「也套用到管理員」「只藏選單」（v1.7.0）；針對個別使用者設定白名單覆寫；以某位使用者試算（v1.7.0）。被隱藏的選單頁直接輸入網址也會回 404（只藏選單的除外），工具列上的連結一併拿掉 |
| **外掛使用權限**（v1.7.0） | 只讓勾選的帳號使用 YS 選單管理；可在外掛清單對其他管理員隱藏本外掛並擋下停用。預設照舊：所有管理員都能使用。這是分工用的介面設定，不是防範其他管理員的安全機制 |
| **後台精簡**（v1.7.0） | 關閉留言（全站或指定文章類型）、隱藏控制台小工具與歡迎面板（兩者預設不動）；v1.10.0 加上關閉 WordPress 7.2 的隨機文章網址（`/random/`，預設關閉）。都對所有人生效 |
| **原生選單樣式** | 美化側欄與 admin bar（背景／文字／圖示／hover 配色、字級、行高），含即時預覽，套用至全站 wp-admin。預設啟用：桌機寬版的側欄寬度為 300px，子選單改為點箭頭收放；側欄展開時子選單文字對齊上一層名稱 |
| **白牌** | 上傳 LOGO 作為頂層選單圖示、左側選單最上方的 LOGO 區塊、自訂 wp-admin 頁尾文字、隱藏 WordPress 標誌、後台背景色；管理 Admin Bar 節點（後台／前台各自隱藏）與前台 Admin Bar 載入方式（含角色限定） |
| **自訂登入頁** | wp-login.php 改成 YS CRM 登入頁的樣子：接近黑的深藍底、左側品牌區、右側白色大圓角登入卡片、膠囊形欄位與按鈕（標題／副標／標語／LOGO／背景圖／頁尾文字可設定，一個總開關控制；v1.6.0 起另可設定主色、背景、左上字標）。只改外觀與文字，不改登入流程；用本外掛的「登入網址」（v1.9.0）換了網址也照樣套用 |
| **登入網址**（v1.9.0） | 登入頁換到自己定的網址（例如 `/adminlogin/`），不必另外裝外掛：沒登入的人打開 wp-login.php、wp-admin 看到 404（或轉到指定的頁面），登入相關的連結與信件改用新網址。預設不使用；救援用 WP-CLI 或 wp-config 常數 |
| **登入防護** | 整合 Cloudflare Turnstile：在 wp-login.php 的登入（可另涵蓋註冊、忘記密碼）表單加入人機驗證，伺服器端向 Cloudflare 驗證；Cloudflare 判定失敗時擋下，連不到時可選寬鬆（放行並記錄）或嚴格（擋下）。不含 XML-RPC 與前台自訂登入表單。v1.6.0 起另有：登入次數限制（只鎖網路位址、涵蓋走 WordPress 登入流程的登入與 XML-RPC）、訪客 IP 偵測（六種方式）、「關閉 XML-RPC 登入」與「停用應用程式密碼」兩個開關，全部預設關閉 |

## 安裝

1. 將 `ys-admin-menu` 整個資料夾上傳至 `wp-content/plugins/`。
2. 於「外掛」頁面啟用「YS Admin Menu」。
3. 後台左側出現「YS 選單管理」頂層選單。

## 設定

- **選單與權限**：四個分頁 —「主選單（頂層）」、「全部選單（含子選單）」、「使用者覆寫」、「外掛使用權限」（v1.7.0）。可拖拉排序、設定誰看得到、改色、勾選隱藏、插入分隔列；並可針對個別使用者設定可見選單白名單。
  - 「誰看得到」（v1.7.0，取代「角色可見」）：點開面板選「不限」「只有」或「除了」，再勾角色、搜尋加帳號。列出站上全部角色；站上已經沒有的角色也會列出並標示，取消勾選後儲存才移除。
    - 「也套用到管理員」：管理員也照這一列的規則（沒勾時管理員不受限，跟角色、隱藏一樣）。帳號被指定時，不論是不是管理員都照指定的。
    - 「只藏選單」：只從側欄與工具列拿掉，直接開網址照樣進得去。複製項與自訂連結沒有這個選項：它們的規則本來就只管側欄上的那個連結，直接開網址照那一頁原本的設定。
    - 沒勾「只藏選單」時，擋的是那一個網址（跟隱藏一樣）：編輯畫面（例如 `post.php`）、底下的子頁、AJAX、REST 不在範圍內。擋頂層時，底下的子頁要各自設定，或在全部選單分頁按「套用到底下的子選單」。主選單分頁對「已移到主選單」的項目設的，也擋那一頁的網址。
    - 分類列表頁（v1.11.0 起）：「分類」「標籤」與自訂文章類型的分類選單，設的隱藏、角色、僅限本人與「誰看得到」也擋直接開 `edit-tags.php?taxonomy=…` 的網址（1.10.0 以前只藏側欄）。網址不帶 taxonomy 時跟 WordPress 一樣是「標籤」；網址拿掉 post_type、或帶了不用這個分類的文章類型時，照這個分類每一個選單項的設定；同一個分類給兩種文章類型用時，各自照各自的選單項。編輯單一分類（`term.php`）不在範圍內。使用者覆寫的可見清單照舊（以某位使用者試算、其他外掛用 `url_allows()` 問分類列表頁時，照問的那一頁判斷）。自訂文章類型的分類選單（例如商品分類）在側欄上與設定頁存下的寫法不同，1.4.0～1.10.0 存下的隱藏、角色、僅限本人在側欄套不上、設定表格也顯示成沒設定；v1.11.0 起對得上，以前存下的這些設定開始生效。
    - 跟隱藏、僅限本人、使用者覆寫一起生效（全部都過才看得到）。「只有這些角色」照舊存成 1.6.0 的格式；用到「除了」、指定帳號、套用到管理員、只藏選單時才用新格式（列上的 `access`）。
    - 「全部選單」分頁有子選單的頂層選單，面板裡有「套用到底下的子選單」。本外掛自己的頁面只看角色。
  - 「以某位使用者試算」（v1.7.0）：搜尋一個帳號，表上每一列標出他在側欄看不看得到、直接開網址進不進得去。照已儲存的設定與 WordPress 權限算，不切換身分；WordPress 自己的選單規則（例如子選單全部沒權限時頂層也不顯示）、「顯示在別的上層」（照原本的上層算）與「新出現的頂層選單」不在試算範圍。一次最多算 600 列（表格的列在前、「不在側欄上的頁面規則」在後），超過時畫面寫明最後幾列沒有算（v1.11.0）。
  - 「新出現的頂層選單」（v1.7.0，主選單分頁，預設「所有人照一般規則」）：改成「先只給能使用本外掛的帳號看」時，設定裡還沒有的頂層選單（主選單分頁存過之後才裝的外掛加的）只有能使用本外掛的人在側欄看得到；在主選單分頁存一次之後照一般規則。只管側欄；WordPress 核心選單、自訂連結、本外掛的選單不算新的。只有其他角色才看得到的頂層選單（你自己的側欄沒有）不會出現在你的表上，也就存不進設定：開了這個選項，它們會一直藏著。
  - 「僅限本人」（v1.7.0 起兩個分頁一致）：表上顯示側欄實際生效的設定；存檔時同一個選單在另一個分頁的列也改成同一個帳號。兩個分頁設得不一樣時（1.6.0 以前存的），設定頁會提示，存一次就統一。
  - 「不在側欄上的頁面規則」（v1.11.0，兩個分頁各一區，只在有這類規則時出現）：設定裡有、但你的側欄上沒有的頁面規則，例如不是選單的頁面（`options.php`）、停用中外掛的頁面、只有其他角色或帳號看得到的選單。這些規則照樣生效（直接開網址照樣擋）。每一列寫明為什麼不在表上，可以改「誰看得到」與「隱藏」，或按 × 移除，按「儲存設定」生效；同一個頁面有好幾列設定時一起改、一起刪：修改時順序、名稱、顏色、開新分頁與 YS CART 寫入的可見規則都保留，移除會連同整列（含 YS CART 寫入的可見規則）刪掉。「僅限本人」綁給別的帳號的只能看；綁定的帳號已不存在（刪掉的帳號、從別站匯入的設定）的只能移除，這種頁面在移除之前連管理員都打不開。一次最多修改 1000 個、移除 1000 個頁面，超過就整批不存並顯示錯誤；同一次存檔表格送出的頁面以表格為準。存檔期間（還沒回應）又改、又刪的照樣算沒存，要再按一次「儲存設定」。「以某位使用者試算」也算這一區（只看網址）。
  - 選單（v1.7.0）：主選單分頁任何頂層選單都可以換圖示；每一列可勾「開新分頁」；「新增自訂連結」（https 網址，或 wp-admin 底下的頁面，例如 `edit.php?post_status=draft`；這一列的設定只管這個連結，不影響網址相同的那一頁；網址已經在主選單上的不能再加）；全部選單分頁「新增子選單標題」，拖到某個選單的子選單之間；子選單可選「顯示在」別的頂層選單底下，沒有其他子選單的頂層也可以降為別的選單的子選單（連結與權限不變）；「改名時頁面標題也跟著改」（主選單分頁，預設關）。
  - 「外掛使用權限」（v1.7.0）：「所有能管理網站的管理員」（預設）或「只有下面勾選的帳號」。只管 YS 選單管理本身（設定頁、設定 API、表單與提醒），不影響側欄上的其他選單，電商工具箱（外掛市集、Hub 設定）也不在範圍內。清單裡一定有按儲存的人（最多 50 個帳號）；帳號都被刪除或失去管理權限時自動改回所有管理員。可另外勾「在外掛清單對不在清單裡的管理員隱藏 YS Admin Menu」（只在「只有下面勾選的帳號」時有作用；外掛頁、REST API 與外掛市集的停用都會被擋，停用不了就刪不了；擋不住 WP-CLI、主機面板、直接改資料庫或檔案）。救援：`wp ys-admin-menu access reset`，或在 wp-config.php 加 `define( 'YS_ADMIN_MENU_ACCESS_RESET', true );`。
    - **這是讓管理員分工、避免誤操作的介面設定，不是防範其他管理員的安全機制。** 任何有管理員權限的帳號仍然可以繞過，例如用 WordPress 內建的「全部設定」頁（wp-admin/options.php）直接改設定、上傳外掛取代本外掛、使用外掛／佈景主題檔案編輯器、安裝其他外掛，或把清單裡的帳號降級（清單失效後會自動改回所有管理員都能使用）。要真正限制某人，請不要給他管理員權限。
- **後台精簡**（v1.7.0；留言與控制台小工具預設不動，v1.10.0 的隨機文章網址預設關閉；都對所有人生效，包括管理員）：
  - **留言**：不關閉、全站關閉、只關閉勾選的文章類型；可選「已有的留言照樣顯示」。
    - 不能再留言或 Pingback：留言表單、REST、XML-RPC，以及後台「留言」頁與控制台的「回覆」都擋。外掛自己用 `wp_insert_comment()` 寫入的（例如 WooCommerce 的訂單備註）不在範圍內。
    - 沒勾「已有的留言照樣顯示」時，前台頁面、留言 RSS、「最新留言」區塊與「近期留言」小工具都不列關閉範圍的留言，沒有審核留言權限的人用 REST 讀取也看不到；後台「留言」頁與資料庫裡的留言不動。
    - 全站關閉時另外拿掉後台「留言」選單、工具列留言圖示、控制台的留言數、留言 RSS、X-Pingback、XML-RPC 的新增留言與 Pingback、「近期留言」小工具，區塊編輯器也不能再插入「最新留言」區塊；不送 Pingback 給文章裡連到的網站（不改「設定 › 討論」的選項）。「設定 › 討論」只拿掉選單項目。
    - 區塊編輯器的「備註」照樣可以用（能編輯那一篇的人）。有頁面快取的站存完要清快取。
  - **隨機文章網址**（v1.10.0，WordPress 7.2 起）：WordPress 7.2 新增 `/random/`、`/random/category/分類/` 這類網址，以及在首頁、彙整、搜尋的網址加上 `?random`，會轉到該範圍裡隨機的一篇文章，核心預設開放。這裡的開關「關閉隨機文章網址」**預設開啟**（沒存過設定的站也是）：在 `wp_enable_random_content_redirect` 回 false，核心就不產生 `/random/` 的網址規則、網址上的 `random` 參數不再轉址，「設定 › 永久連結」也不顯示隨機網址前綴。
    - 關掉開關＝照 WordPress 預設開放。但偵測到其他程式也在用 `random` 這個網址參數時仍然維持關閉，避免核心在它們之前把那些網址轉到隨機文章；設定頁會列出偵測到什麼。偵測四種：用 `query_vars` 加成自己的參數、用 `add_rewrite_endpoint()` 註冊查詢變數是 `random` 的網址端點、註冊對到 `random` 的改寫標籤（`%random%` 或 `random=`）、用 `add_rewrite_rule()` 把網址對到 `random` 參數。
    - 其他外掛、佈景主題或 mu-plugin 也在 `wp_enable_random_content_redirect` 設定時不互相蓋：本外掛的 callback 掛在最早的優先順序（`PHP_INT_MIN`），只決定起始值，其他程式照樣在後面執行、以它們為準；設定頁列出這些 callback 與實際結果。
    - 實際結果改變時（存檔、更新本外掛、其他程式改了結果），本外掛在存檔或下一次打開後台頁面時重建一次網址規則（soft flush），不必到「設定 › 永久連結」按儲存。前台、AJAX、WP-CLI 不重建（那些請求可能沒載入全部外掛，重建出來的規則會少東西）；重建前 `/random/` 只顯示文章列表、不會轉址。WordPress 7.1 以前沒有這個功能，開關先存著、不做任何事；沒用永久連結的站也不重建。
    - 停用本外掛：先拿掉本外掛的設定；本外掛關掉過隨機文章網址（或更新後還沒打開過後台頁）時，清空網址規則讓下一個請求照核心預設重建（隨機文章網址回到開放）。
  - **控制台小工具**：勾選要隱藏的小工具（v1.7.1 起清單在打開「後台精簡」頁時自動讀取，不必先打開控制台；也會合併各管理員在控制台看過的小工具），可另外隱藏「歡迎使用 WordPress」面板。
  - 「使用者覆寫」的「僅允許存取受保護的管理選單」（v1.5.1 起照字面）：這位使用者只看得到、進得去 YS CART 的頁面（ys-cart、ys-cart-*、ys-ec-*、ys-provider-*，以及 YS CART 自己登錄的頁面，含 YS CART 附加外掛登記給 YS CART 的頁面，例如分潤）、本外掛的頁面，與 `ys_admin_menu_extra_admin_slugs`、`ys_admin_menu_external_admin_pages` 這兩個 filter 指定的頁面；綁給他的「僅限本人」選單照樣看得到。控制台、個人資料，以及 Rank Math 這類跟 YS CART 無關的外掛頁面都進不去。沒裝 YS CART 的站請改用可見清單。
- **子選單移到／複製到主選單**（v1.3.0 起；「全部選單（含子選單）」分頁，每個子選單列右側的按鈕）：
  - **移到主選單**：子選單變成頂層選單，原位置移除；等同勾選「升頂層」或把該列拖到「提升區」，再按一次「移回原位」還原。外部網址的子選單不提供「移到主選單」（v1.5.1 起，以前存下的也照原位顯示），要放上主選單請用「複製到主選單」。
  - **複製到主選單**：原位置保留，主選單另外多一個連到同一頁的項目（也可以把該列拖到「複製區」）。同一個子選單只能複製一次。儲存後到「主選單（頂層）」分頁，複製項標示「複製」，可排序、改名、換圖示、套色、限制角色、隱藏或刪除；刪除複製項不影響原子選單。複製項的角色、隱藏、僅限本人只管複製項，原子選單照它自己的規則（v1.5.1 起；外部網址的子選單以前會連帶套到原子選單）。「設定 → 一般」這類父選單預設頁也可以複製。
  - 兩者的連結都用原生父層組合的網址，頁面、權限、外掛的頁面掛鉤照舊。原子選單看得到、進得去的帳號才看得到複製項。
  - 高亮規則：同一頁只標一個目前所在。原位置優先（原父選單展開、原子選單標為目前頁）；原父選單對這個帳號隱藏時改標複製項。
- **原生選單樣式**：自訂 wp-admin 側欄與 admin bar 的顏色、字級、行高，支援即時預覽與一鍵重設。站上有 YS CART 時這一頁的設定不會套用（見下面「跟 YS CART 一起使用」），頁首下方會提醒（v1.11.0）。
- **主選單的顏色**（「主選單（頂層）」分頁每一列的「顏色」）：只管平常的樣子；滑過去、鍵盤聚焦、浮出子選單開著、目前所在的選單照原生選單樣式（本外掛或 YS CART 的）或 WordPress 配色的 hover 字色（v1.11.0 起；以前這幾種狀態也套用設定的顏色）。
- **白牌設定**（四個分頁）：
  - **後台品牌**：上傳 LOGO（取代頂層選單圖示、也可放在左側選單最上方）、後台頁尾文字、後台背景色、資料清除設定。
  - **Admin Bar**：隱藏左上角 WordPress 標誌；逐一設定各節點在後台／前台要不要隱藏；前台 Admin Bar 的載入方式（照預設／完全不載入／套用前台隱藏清單）與角色限定。「隱藏」只是工具列上看不到，不是停用功能。
  - **登入頁**：v1.9.0 起最上面是「登入網址」卡片（見下面「登入網址」一節）。啟用自訂登入頁，設定標題、副標、標語、品牌名稱、LOGO（沒有 LOGO 時左上角放網站標題）、背景圖、頁尾文字、「返回首頁」連結與「顯示語言切換」（預設不顯示 WordPress 的語言選單）。v1.6.0 起的「樣式」卡片：主色、背景（預設深藍、淺色、自訂顏色）、左上字標；三項都留空時跟 1.5.2 一樣。
  - **登入防護**：v1.6.0 起依序是「登入次數限制」「登入入口」「Cloudflare Turnstile」與收合的「進階：訪客 IP」，表單下方是「鎖定與紀錄」（見下面幾節）。Turnstile：填入 Site Key 與 Secret Key，選擇套用範圍與「連不到 Cloudflare 時」的處理方式，並可當場「測試設定」。

### 配合 YS CART V3 的選單分組（v1.5.0 起）

- YS CART V3 把幾個選單換到新的分組（會員等級、購物金設定／總覽／規則搬到「顧客」，購物金活動搬到「優惠促銷」，運輸標籤搬到「訂單」），並拆掉「購物金」頂層。升級後第一次打開後台，本外掛會把這幾個選單已存的順序、自訂名稱、移到主選單、複製到主選單搬到新位置。附加外掛（物流、分潤、內容存取等）的頁面不在 YS CART 的搬家清單裡，WordPress 選單上的位置不變，本外掛也不動它們的設定。
- 原本因為看不到上層選單而看不到這幾頁的角色或帳號，搬家後照樣看不到（只加不減）：看不到「購物金」的不會在「顧客」「優惠促銷」底下看到購物金的頁面，看不到「促銷活動」的不會在「顧客」底下看到「會員等級」，看不到「金物流管理」的不會在「訂單」底下看到「運輸標籤」，看不到「商店設定」的不會在「顧客」底下看到「會員生日」的連結；這些角色或帳號直接開網址或從頁面裡的連結也會被擋。上層選單的「僅限本人」會帶到搬走的子選單；綁定的帳號原本就看不到那一頁的，再加上隱藏（到「全部選單」調整之前，沒有任何帳號看得到或打得開那一頁）。「購物金」頂層自己的隱藏、角色、「僅限本人」，在「購物金設定」變成子選單後照樣有效。v1.7.0 起，上層設了「誰看得到」而子選單沒有時，以「只藏選單」帶過去：側欄跟以前一樣藏起來，工具列上指向這一頁的連結也一起藏（以前不會）；網址不變嚴。
- 搬家的對照由 YS CART 提供（`YSAdminNavigationRegistry::moves()`），本外掛只讀不改 YS CART 的資料。
- 「顧客」底下的「會員生日」照它連到的「商店設定」判斷誰看得到；「使用者覆寫」的可見清單不另外列它，勾「商店設定」就看得到。「商店設定」自己底下的分頁連結照 1.4.0。
- 搬完後台會提醒一次（只給管理員，可關掉），列出要你確認的帳號與頁面。使用者覆寫的可見清單不會自動改。
- 其他外掛在背景替你啟用本外掛、而且要求不出提醒時（v1.12.0，見下面「給其他外掛的介面」），這次啟用的提醒，以及之後第一次配合同一份搬家對照調整設定的提醒都不出；設定照樣調整、紀錄照記，`wp ys-admin-menu moves status` 看得到。之後 YS CART 又有新的調整時照常提醒。
- 搬家之前就打開的「選單與權限」設定頁，按「儲存設定」會請你重新整理再存，不會把搬好的設定寫回舊分組。
- 遷移前的設定備份在 `ys_admin_menu_config_pre_moves_b1`（最後一段是 YS CART 的搬家版本）。沒有自動還原；要還原時把備份的值寫回 `ys_admin_menu_config`。
- 本外掛停用期間 YS CART 已經升到 V3、自己搬過一次選單設定的站：啟用本外掛時，只要本外掛自己還沒搬過這一批，帳號設定（使用者覆寫、舊版只允許受保護選單的帳號清單）照 YS CART 現在那份帶過來；選單每一列的設定（順序、名稱、顏色、上層與層級、移到主選單、複製到主選單、隱藏與角色等規則，連同哪些列存在）改用 YS CART 搬家前存下的那份（`ys_ec_menu_config_pre_moves_b1`，只讀），照本外掛的規則重新搬一次再同步回去。升級 V3 之後在 YS CART 改的選單設定（包括 V3 的「全部隱藏」等新規則）不會帶過來；換掉之前 YS CART 原本那份會原樣另存，查看：`wp option get ys_admin_menu_core_copy_pre_activation`。本外掛已經搬過、或讀不到 YS CART 的搬家標記與備份時照 1.4.0 沿用 YS CART 那份；裡面有 V3 的新可見規則（全部隱藏、隱藏指定角色、僅限操作本人）時，本外掛看不懂這些規則，後台會提醒一次並列出選單。
- 多站網路「網路啟用」時，只有主站走上面這段啟用時的處理，其他站照各自留著的本外掛設定遷移。
- V3 上把「商店設定」底下的分頁連結移到主選單時，「使用者覆寫」的可見清單仍把它列在商店設定底下，勾了沒作用：它跟著「商店設定」判斷。
- WP-CLI（只讀）：`wp ys-admin-menu moves status` 看遷移狀態、`wp ys-admin-menu moves dry-run` 預覽會改哪些設定列。
- 搭配舊版 YS CART 或沒有 YS CART 時不會做任何事，側欄與直接開網址都跟 1.4.0 一樣。

### 跟 YS CART 一起使用（v1.11.0 補充說明）

- **選單路由由本外掛負責**：外掛主檔載入時宣告 `YS_ADMIN_MENU_OWNS_MENU_ROUTING`，YS CART（2.56.3 起）看到就不套用自己的選單路由；側欄的排序、隱藏、改名、各項顏色、分組標籤、「誰看得到」與直接網址的防護都照本外掛的設定。
- **側欄的外觀由 YS CART 負責**：站上有 YS CART 時，本外掛的「原生選單樣式」（皮膚與點箭頭收放的子選單）整個不載入，側欄的配色、字級、留白由 YS CART 的「原生選單樣式」頁設定。本外掛那一頁照樣能存，但「啟用」「顏色」「文字大小」「選單項留白」「子選單項」不會套用，停用 YS CART 後才生效；頁首下方有提醒與前往 YS CART 那一頁的連結（v1.11.0）。「分組標籤樣式」：YS CART 的選單樣式套用的頁面，分組標籤與子選單標題的字色、字級和行高跟著 YS CART 的子選單設定（v1.12.0）；其他頁面與停用 YS CART 後照本外掛的設定。
- 主選單分頁設的「顏色」只管平常的樣子，滑過去與目前所在的選單照 YS CART「原生選單樣式」的 hover 字色（v1.11.0）。
- 本外掛每次存檔、停用時把選單設定同步到 `ys_ec_menu_config`，停用本外掛時 YS CART 讀那一份（見下面「給其他外掛的介面」）。刪除本外掛時，除非確定沒裝 YS CART（外掛目錄與每個子目錄都讀得到、硬碟上沒有 YS CART 的檔、外掛清單與啟用中清單都沒有），否則保留這一份（v1.11.0 起；以前 YS CART 沒啟用時會一起刪）。

### 登入網址（v1.9.0 起，預設不使用）

- 在「白牌設定」的「登入頁」分頁最上面的「登入網址」卡片填一個代稱（例如 `adminlogin`），登入頁就換到 `https://你的網站/adminlogin/`（結尾斜線照「設定 › 固定網址」；沒用固定網址的站是 `https://你的網站/?adminlogin`）。留空＝不使用，跟 WordPress 預設一樣；沒設定過的站更新到 1.9.0 什麼都不變。
- 代稱：小寫英文、數字與連字號，3～50 個字；不能用 WordPress 自己的路徑或查詢變數（`wp-` 開頭、`admin`、`login`、`dashboard`、`feed`、`page`、`search` 等），也不能跟站上的頁面、文章、附件、文章類型或分類的網址一樣。改了之後先用無痕視窗打開新網址、確認看得到登入頁，再登出。
- **新網址**：登入、登出、忘記密碼、重設密碼、註冊（有開放註冊時）、文章密碼、隱私請求確認、管理員信箱確認、後台逾時跳出的登入小視窗都在新網址，照 WordPress 原本的流程（新網址載入的就是 wp-login.php）。自訂登入頁、Cloudflare Turnstile、登入次數限制在新網址照樣作用。大小寫不同、少了或多了結尾斜線的寫法轉到正式的寫法。
- **網址自動換掉**：WordPress 產生的登入相關網址（`wp_login_url()`、`wp_logout_url()`、`wp_lostpassword_url()`、`wp_registration_url()`，以及 `site_url()`、`network_site_url()` 與轉址裡指向本站 wp-login.php 的網址）改成新網址，查詢字串原樣保留；重設密碼、新帳號、隱私請求確認的信也帶新網址。佈景主題的「登入」連結、「要登入才能留言」的連結也會顯示新網址。
- **擋下的地方**（只擋沒登入的人）：
  - wp-login.php 顯示佈景主題的 404（跟打開不存在的網址一樣）；wp-admin 先轉到 wp-login.php 再顯示 404（不在後台的環境裡載入佈景主題）。也可以改成「轉到本站的這個路徑」（例如 `/`）。
  - 單站的 wp-signup.php 一樣擋（它只會把人轉到註冊頁）；wp-activate.php 那裡 WordPress 不載入外掛，它轉去的 wp-login.php 一樣是 404。
  - 核心的 `/login`、`/admin`、`/dashboard` 捷徑只對已登入的人轉址。
  - 已登入的人照常打開 wp-login.php 與後台。
- **不受影響**：admin-ajax.php、admin-post.php、REST API（包括其他外掛有簽章的 REST 路由）、XML-RPC、WP-Cron、WP-CLI。前台的文章密碼表單照常送到 wp-login.php（不在公開的頁面上露出新網址）；復原模式（recovery mode）的信照常是 wp-login.php 的連結，進入復原模式之後在 wp-login.php 登入。
- **救援**（忘了新網址或進不去時）：
  - `wp ys-admin-menu login-url get` 查看；`wp ys-admin-menu login-url reset` 關掉，登入回到 wp-login.php；`wp ys-admin-menu login-url set adminlogin` 設定（跟設定頁同一套檢查；`--redirect=/` 改成轉址、`--404` 改回 404）。
  - 在 wp-config.php 加 `define( 'YS_ADMIN_MENU_LOGIN_URL_DISABLED', true );`：整個功能暫停，登入回到 wp-login.php；設定留著，拿掉那一行就恢復。
  - 停用本外掛：登入回到 wp-login.php。
- **給整合用的 filter**：`ys_admin_menu_login_url_allow_request`（預設 `false`）讓信任的流程進得了 wp-login.php（或 wp-admin、wp-signup.php），例如主機面板的一鍵登入落在 wp-login.php 的時候。第二個參數有 `where`（`wp-login`、`signup`、`admin`）、`action`（wp-login.php 實際會用的 action，來自請求、不可信）與 `method`；回傳 `true` 才放行。放行之前請自己驗證（例如驗簽章或一次性的 token）：只看「有沒有某個參數」等於讓所有人都能打開 wp-login.php。在 `init` 或更早就讓人登入、自己轉址的單一登入不需要它（已登入的人本來就不擋）。
- **匯出、匯入**：登入網址不在「選單與權限」的匯出檔裡，匯入也不會改它。它是每個站自己的入口：跟著設定檔搬到別的站或交給別人，等於把新網址交出去。很多站要用同一個網址時，在每個站各設一次（或從範本站複製整個資料庫）。
- 設定存在 `ys_admin_menu_login_url`（自動載入；只有代稱與轉去的路徑，沒有任何帳號資料）。刪除外掛時照「刪除外掛時一併清除所有設定」保留或清除；保留時重新安裝、啟用後新網址照舊作用。

### 已知限制（v1.9.0 的登入網址）

- 只是讓掃描程式找不到登入頁，不是驗證：知道新網址的人照樣看得到登入頁（登出連結、佈景主題的「登入」連結都會顯示它）。請搭配登入次數限制或 Turnstile。
- 多站網路不支援（設定了也不作用）。WPS Hide Login 也在作用時這裡的設定不作用，請停用其中一個。
- 新網址用「設定 › 一般」的網站網址（home），不套用多語外掛的語言前綴。網站網址指向另一個網域的前台（headless）時不適用。
- 有頁面快取的站（包括主機的快取），改完請清一次快取，免得新網址拿到改之前快取的 404。
- 改網址之前寄出的重設密碼、新帳號信，連結還是 wp-login.php，沒登入的人打不開，請重新申請。
- 寫死 wp-login.php、不經過 WordPress 網址函式的外掛連結，沒登入的人打開會是 404。
- 降回 1.8.x：設定留著但不作用，登入回到 wp-login.php。

### 登入防護（Cloudflare Turnstile）

- 啟用開關、Site Key、Secret Key 都填好才會生效；少一個就不顯示、也不擋登入。
- 後端驗證掛在 `authenticate`、早於帳號密碼檢查。**Cloudflare 有回應且判定失敗時擋下**（沒完成驗證、token 無效或用過、Secret Key 錯誤，以及重試後仍是 `internal-error`——寬鬆模式也擋）；**連不到 Cloudflare 時依模式處理**：寬鬆（預設）放行並記錄、嚴格擋下。擋下時不因帳號是否存在而給出不同回應。
- **只涵蓋 wp-login.php 的表單送出**（含送到 wp-login.php 的前台 `wp_login_form()`）；不含 XML-RPC、REST API、WooCommerce「我的帳號」等前台自訂登入表單，也不含社群登入／SSO 在 wp-login.php 的 GET 回呼。
- **站台設定擋住了對 Cloudflare 的連線**（`WP_HTTP_BLOCK_EXTERNAL` 沒放行 challenges.cloudflare.com、主機防火牆、攔截 HTTP 請求的外掛）時，Turnstile 實際上沒有作用：設定頁顯示「目前實際沒有作用」，後台對管理員常駐提醒；設定頁也會顯示最後一次驗證成功的時間。
- **一個客戶站一個 widget**：在 Cloudflare 為每個站建立自己的 Turnstile widget、設好網域白名單，不要多站共用同一組金鑰。需要額外比對網域時，用 `ys_admin_menu_turnstile_expected_hostnames` filter 回傳網域清單（預設不比對）。
- **隱私提醒**：啟用後，登入頁與前台使用 `wp_login_form()` 的頁面都會載入 Cloudflare 的腳本（challenges.cloudflare.com）。
- Secret Key 不會回填、不顯示、不寫進紀錄或匯出檔；**刪除外掛時一律刪除 Secret Key**（不論有沒有勾「刪除外掛時一併清除所有設定」，多站網路逐站刪除；其他設定照勾選保留或清除）。送往 Cloudflare 的 IP 預設只用 `REMOTE_ADDR`（反向代理可用 `ys_admin_menu_turnstile_remote_ip` filter 覆寫）；v1.6.0 起勾了「Turnstile 也使用偵測到的 IP」才改用「進階：訪客 IP」偵測到的位址，沒勾的站不管存了哪個分頁都照舊。
- **被鎖在外面時**：在 wp-config.php 加 `define( 'YS_ADMIN_MENU_TURNSTILE_DISABLED', true );`，或執行 `wp option update ys_admin_menu_turnstile_enabled no`。

### 登入次數限制（v1.6.0 起，預設關閉）

- 在「登入防護」分頁的「登入次數限制」卡片打開。打開後的預設：同一個網路位址 15 分鐘內失敗 10 次，鎖 30 分鐘；24 小時內第 3 次被鎖起，改鎖 24 小時（「逐次加長」）。次數與時間都可以調。
- **只鎖網路位址，不鎖帳號**：別人故意輸錯，也不會把管理員的帳號鎖住。IPv6 以 /64 為一個單位；「IPv6 也以 /48 彙總計算」（預設關）另外合計同一個 /48 的失敗，門檻是 5 倍、到了就鎖整個 /48。
- **涵蓋的登入**：走 WordPress 登入流程（`wp_authenticate()`）的登入——wp-login.php（含被其他外掛改過的登入網址）、前台呼叫 `wp_signon()` 的登入表單、XML-RPC。用應用程式密碼的 REST 請求在鎖定期間也擋，失敗不計數。
- 被鎖住時，密碼對不對、帳號存不存在，看到的訊息都一樣；**已經登入的人不受影響**。同一個人打錯又登入成功，只原諒他自己帳號的那幾次，猜別人帳號的照算。
- **分不出訪客位址的登入併成一桶**：站在代理或 Cloudflare 後面、「進階：訪客 IP」還沒設好時，失敗會記到同一個共用的桶（門檻 5 倍、不逐次加長），設定頁與後台會提醒。純內網、前面沒有代理的站可以打開「內網位址逐一計數」。
- **計數有上限**：計數空間滿了、或同一個網段的位址太多時，新來的位址改用它的網段（IPv4 /24、IPv6 /48）一起計算；網段多到連這個也放不下時，超出的部分只計數、不擋人，後台紅字提醒。
- **拒絕從其他網站送來的登入（建議）**：登入次數限制底下的子開關，打開總開關時預設勾選。別的網站可以讓訪客的瀏覽器替它送出錯誤的登入、把訪客的 IP 鎖住；打開後這種登入直接拒絕、不計數。
  - 剛打開的頭 24 小時只記錄、不拒絕；要提早開始按「現在就開始拒絕」。
  - YS CART headless 前台設定的來源與 WordPress 的 `allowed_http_origins` 自動允許。其他前台請加進「允許跨站登入的來源」（一行一個 `https://主機`，可帶埠；本機開發可以用 `http://localhost`），或在「鎖定與紀錄」被拒的來源旁按「允許這個來源」。
  - **前台在另一個網域、用 JWT 或 WPGraphQL 這類回傳 token 的方式登入**時，觀察期過後這些從瀏覽器送來的登入會被擋，要把前台的網址加進允許清單。
  - YS CART 的前台登入會把被擋的原因一律顯示成「帳號或密碼錯誤」，請看「鎖定與紀錄」與後台提醒。
- **鎖定與紀錄**（設定表單下方）：目前鎖定中的位址（解鎖、全部解鎖）、最近 7 天被拒的跨站登入來源、最近的紀錄（可以只看某一個 IP）、清空紀錄、把你目前的 IP 加進白名單（IPv6 加它的 /64）。每個動作都要有管理網站的權限。
- **通知**（預設關）：建立一次鎖定就寄一封純文字信給網站管理員（或你指定的信箱）。同一個位址 24 小時內一封，全站每 24 小時最多十封；信裡只列站上存在的帳號，不存在的只寫個數。
- **後台提醒**（只給管理員）：資料表建不起來、最近一小時有查詢失敗（計數表不見了、資料庫回報表不存在但沒辦法再確認、資料庫帳號沒有權限或其他錯誤，提醒會寫是哪一種；計數表不見或沒辦法確認時，管理員下一次打開後台就自動檢查並重建）、資料庫查詢暫時失敗（死結、逾時、連線中斷：只有一次時是黃色的提醒，一小時內一再發生才算「沒有正常作用」）、只少了紀錄表或「鍵＋帳號」表（計數與鎖定照常，管理員打開後台時自動補回）、IP 偵測可能沒設好、計數空間用完、計數資料有一部分不見了、其他網站的 Cloudflare Worker 送來登入失敗、被拒的跨站來源一天超過 5 次、通知信寄不出去、清理出錯。查詢失敗的那幾次照常可以登入。
- **不會把自己鎖在外面**：
  - WP-CLI：`wp ys-admin-menu login-guard unlock 你的IP`、`unlock --all`、`disable`。
  - 在 wp-config.php 加 `define( 'YS_ADMIN_MENU_LOGIN_GUARD_DISABLED', true );`，整個登入次數限制不作用（「登入入口」的兩個開關不受影響；每天的清理照樣依保留天數刪掉舊紀錄）。
  - 白名單（一行一個 IP 或 CIDR，最多 200 行）：白名單裡的位址不計數、不鎖，從那裡來的登入沒有這一層保護。
- **資料**：三張自己的資料表——計數（`{prefix}ys_admin_menu_login_guard`）、「鍵＋帳號」（`{prefix}ys_admin_menu_login_guard_acct`，帳號只存使用者 ID 的雜湊；這張表把 IP 鍵跟帳號的雜湊連在一起，最多保留到下次清理，「清空紀錄」也會清掉）、紀錄（`{prefix}ys_admin_menu_login_log`）。紀錄裡有 IP 與嘗試的帳號名稱，只有管理員看得到，保留天數可設（預設 30 天，紀錄最多 50,000 筆）；總開關關掉之後，留下的紀錄照樣每天依保留天數清掉。建表只在管理員打開後台、外掛啟用、WP-CLI 時做，建不起來時照常可以登入。
- 2FA 外掛「需要第二步驗證」的錯誤會被算成一次失敗時，可以用 `ys_admin_menu_login_guard_should_count` filter 排除。

### 訪客 IP 偵測（v1.6.0 起）

- 「登入防護」分頁的「進階：訪客 IP」（預設收合）。登入次數限制用它判斷訪客是誰；Turnstile 只有勾了「Turnstile 也使用偵測到的 IP」才用它。
- 六種方式：自動（預設）、只用 REMOTE_ADDR、Cloudflare、X-Forwarded-For、X-Real-IP、自訂標頭。
  - **自動就是 REMOTE_ADDR**，不猜標頭；打開「信任 Cloudflare」時，從 Cloudflare 範圍來的請求才改用 CF-Connecting-IP。
  - 標頭模式只在 REMOTE_ADDR 是你加入的「信任的代理」時才看標頭；X-Forwarded-For 從右往左讀、跳過信任的代理，遇到不合法的段落就停。私有位址不會自動被信任。
  - IPv4 對應的 IPv6 位址（`::ffff:` 開頭）與 NAT64 標準前綴 `64:ff9b::/96` 裡的位址，一律換回內嵌的 IPv4 判斷與計數：只有 IPv6 的主機前面用 NAT64 轉進 IPv4 訪客時，每個 IPv4 訪客照樣分開計算。白名單與「信任的代理」裡請直接填內嵌的 IPv4：填 NAT64 的寫法時，單一位址存起來會變成 IPv4，網段會被判成不合法。
- **「信任 Cloudflare」預設關**。只有原站只收自己這個 Cloudflare zone 的流量時才安全（例如 Authenticated Origin Pulls 或 Cloudflare Tunnel）；只把防火牆開給 Cloudflare 的 IP 不夠，其他 Cloudflare 客戶也從那些 IP 連進來。其他網站的 Cloudflare Worker 送來的請求不採用 CF-Connecting-IP。
- **其他網站的 Cloudflare Worker 送來的登入，一律併成一桶計算，白名單對它們不適用**（Worker 帶來的位址不可信）。站方自己掛在另一個網域的 Worker（例如另一個網域的前台用 Worker 代送登入），請用 `ys_admin_menu_ip_own_domains` filter 把那個網域加進本站的網域；在那之前，從那裡來的登入會併成同一桶。
- 診斷表列出這一次請求的各個標頭、每種選項會得到什麼 IP，並可以一鍵「信任這個代理」。改設定之前也可以用 `wp ys-admin-menu ip check --remote-addr=10.0.0.2 --header="X-Forwarded-For: 9.9.9.9, 10.0.0.5"` 試算。
- 內建的 Cloudflare 範圍隨外掛版本更新，不會自動下載；`wp ys-admin-menu ip cloudflare-check` 手動比對官方清單、只印差異，需要時用 `ys_admin_menu_ip_cloudflare_ranges` filter 調整。
- 整合用的 `ys_admin_menu_client_ip` filter：回傳合法、而且跟偵測結果不一樣的位址時採用。伺服器給不出合法的 REMOTE_ADDR 時也會呼叫（收到的位址是空字串），可以用它補上訪客的位址。

### 登入入口（v1.6.0 起，預設都關）

- 「登入防護」分頁的「登入入口」卡片，兩個獨立開關，跟登入次數限制的總開關無關：
  - **關閉 XML-RPC 登入**：需要帳密的 XML-RPC 方法一律失敗，其他照常。
  - **停用應用程式密碼**：已建立的應用程式密碼保留，關掉就恢復。
- WP-CLI：`wp ys-admin-menu login-guard xmlrpc on|off`、`wp ys-admin-menu login-guard app-passwords on|off`。
- 「停用應用程式密碼」與登入次數限制的總開關，請用設定頁或上面的 WP-CLI 指令設定（會寫成自動載入）。沒存過設定的站，為了每個請求都不多查資料庫，本外掛只看自動載入的設定；用別的工具把它們改成不自動載入時，前台會先當成「關」，直到管理員下一次打開後台，或執行 `wp ys-admin-menu login-guard status`，本外掛會把它們改回自動載入。用 `pre_option_`、`default_option_` filter 指定這兩個值的，照樣有效：交給 `default_option_` 的開關，本外掛不會替它寫入預設值（寫了就蓋掉 filter），所以前台每個請求會為它查一次資料庫，要完全不查請用 `pre_option_`；`default_option_` 只在沒有存過值時作用，在設定頁或 WP-CLI 改成別的值之後，以存的值為準。

### WP-CLI（v1.6.0 起）

| 指令 | 做什麼 |
|------|--------|
| `wp ys-admin-menu login-guard status [--repair]` | 開關、停用常數、資料表、IP 偵測、有沒有正常作用與原因、鎖定中幾個、最近的失敗與提醒；`--repair` 重新建表 |
| `wp ys-admin-menu login-guard list [--locked] [--ip=9.9.9.9]` | 列出計數或鎖定中的位址 |
| `wp ys-admin-menu login-guard unlock 9.9.9.9`、`unlock 2001:db8::1`、`unlock via:internal`、`unlock --all` | 解除鎖定；IPv6 位址解它的 /64，打開 /48 彙總時一併解它的 /48；共用的桶用 `via:` 加名稱 |
| `wp ys-admin-menu login-guard allowlist list`、`allowlist add 203.0.113.0/24`、`allowlist remove 203.0.113.0/24` | 白名單（跟設定頁同一套驗證） |
| `wp ys-admin-menu login-guard enable`、`disable` | 總開關；`enable` 會建表 |
| `wp ys-admin-menu login-guard cleanup` | 立刻清理 |
| `wp ys-admin-menu login-guard log [--since=24h] [--ip=9.9.9.9]` | 最近的紀錄 |
| `wp ys-admin-menu login-guard purge --drop-tables [--yes]` | 刪掉三張資料表與內部用的鍵（降版前用）；沒帶 `--yes` 只印會刪什麼 |
| `wp ys-admin-menu ip check`、`wp ys-admin-menu ip cloudflare-check` | 試算 IP 偵測、比對 Cloudflare 清單（都不改設定） |
| `wp ys-admin-menu login-url get [--format=json]` | v1.9.0：登入網址、狀態（作用中、沒有使用、常數暫停、多站、跟 WPS Hide Login 衝突）與被擋下時的處理 |
| `wp ys-admin-menu login-url set adminlogin [--redirect=/] [--404]` | v1.9.0：設定登入網址（跟設定頁同一套檢查） |
| `wp ys-admin-menu login-url reset` | v1.9.0：關掉登入網址，登入回到 wp-login.php |

輸出裡從資料庫來的帳號名稱、來源會先清掉控制字元。`list` 與 `log` 加 `--format=json` 時用英文鍵（例如 `key`、`last_ip`、`locked_until`、`created_at`），時間是 UNIX 秒，給腳本用：STDOUT 只有 JSON，沒有資料時印 `[]`，`log` 超過 500 筆時「只列最新的 500 筆」的說明寫到 STDERR。表格是中文，給人看。

### 已知限制（v1.6.0 的登入防護）

- IPv6 位址很容易大量取得。攻擊分散在大量 IPv6 網段時，登入次數限制只能把每個網段的猜測速度壓低，沒辦法單獨擋住。請搭配 Cloudflare Turnstile 或 WAF。
- 本外掛的 Turnstile 只保護 wp-login.php，不保護 XML-RPC、REST 與前台表單；不需要 XML-RPC 時，建議打開「關閉 XML-RPC 登入」。
- 不經過 `wp_authenticate()` 的密碼驗證不在範圍內，例如外掛自己直接比對密碼的登入（YS CART headless 的 token 端點）；社群登入、單一登入、忘記密碼、註冊不計數。
- 站在代理或 Cloudflare 後面、「進階：訪客 IP」沒設好時，所有人併成同一桶：有人在那條路上猜到門檻時，從那條路登入的人會一起暫停（已經登入的不受影響）。
- 打開「信任 Cloudflare」、而原站沒有限制只收自己這個 zone 的流量時，訪客的 IP 可以被偽造。
- 用標頭判斷訪客 IP 時（Cloudflare、X-Forwarded-For、X-Real-IP、自訂標頭）：有些伺服器會把名稱帶底線的標頭跟帶連字號的當成同一個。請確認伺服器會丟掉名稱帶底線的標頭（nginx 預設就會）。
- NAT64 用的是自己網段的前綴（不是 `64:ff9b::/96`）時，IPv4 訪客會落在同一個 IPv6 /64 一起計算；請用 `ys_admin_menu_client_ip` filter 換回內嵌的 IPv4。
- 不支援標準的 `Forwarded` 標頭（RFC 7239）；請用 X-Forwarded-For、X-Real-IP 或自訂標頭。
- 計數空間滿了之後，同一個網段裡在表裡沒有自己紀錄的人，會跟同網段的人一起算。
- 次數用固定的時間窗計算：剛好跨過時間窗交界的那一小段時間，允許的失敗次數會比設定的門檻多。
- 很久沒動的位址被清理（或計數空間滿了、騰出空間）之後，逐次加長的次數從頭算；鎖定中的位址不會被清掉。
- XML-RPC 與應用程式密碼（REST）登入成功時，不會原諒之前打錯的次數；wp-login.php 與前台登入表單的成功登入才會。
- 在登入流程很早的時點（`authenticate` 優先順序 0 或更早）就自己驗證帳密、設好登入 cookie 的外掛，鎖定擋不住它。
- 拒絕跨站登入時，同一個註冊網域底下的其他子網域照常放行；既不送 Sec-Fetch-Site 也不送 Origin 的很舊瀏覽器照常處理。
- 常駐的 PHP 執行方式（一個程序連續處理很多個請求，例如 FrankenPHP 的 worker 模式、RoadRunner）不在支援範圍。
- 使用讀寫分離的資料庫外掛（`db.php`，例如 HyperDB、LudicrousDB）時：計數照樣寫進主庫、讀回同一條連線，不受影響；剛建立的鎖定可能因為讀庫的延遲，晚一點才擋得到；清理用的互斥鎖可能落在讀庫的連線上，清理偶爾會同時跑或略過一次。
- 「停用應用程式密碼」與總開關被別的工具改成不自動載入時，前台會先當成「關」，要等管理員下一次打開後台（或執行 WP-CLI 的 `status`）才改回來；請用設定頁或 WP-CLI 設定這兩個開關。
- 站方自己掛在另一個網域的 Cloudflare Worker 送來的登入，要用 `ys_admin_menu_ip_own_domains` filter 加進本站的網域；沒加之前會併成一桶，白名單對它不適用。
- 多站網路是各站分開計算；有外掛在請求中途切換到別的站（`switch_to_blog()`）再登入時，判斷會用到切換後那個站的資料表與設定。

### 解除安裝、停用與降版（v1.6.0）

- **刪除外掛時一律刪掉登入次數限制的三張資料表**、內部用的鍵與清理排程（裡面有 IP 與嘗試的帳號名稱），不論有沒有勾「刪除外掛時一併清除所有設定」；多站網路逐站刪。其他設定照勾選保留或清除。
- 停用外掛：取消每天的清理排程，資料表與設定都留著。
- **降版回 1.5.x 之前**，請先在 1.6.0 執行 `wp ys-admin-menu login-guard disable`，再執行 `wp ys-admin-menu login-guard purge --drop-tables --yes`：1.5.x 的解除安裝不知道這三張表，之後在 1.5.x 刪外掛，紀錄會留在資料庫裡。總開關開著時，下一次有管理員打開後台就會重新建表，所以要先關。不能用 WP-CLI 時，先在設定頁取消「啟用登入次數限制」並儲存，再到「鎖定與紀錄」按「清空紀錄」（計數表裡每個位址最後一次的 IP 與帳號名稱還會留著）。
- **降回 1.5.x 之後，「關閉 XML-RPC 登入」與「停用應用程式密碼」都不再作用**：XML-RPC 登入與應用程式密碼會恢復，登入次數限制也不再作用。打開過這兩個開關的站，降版前要先知道，需要的話改用其他方式關閉。

### 已知限制與降版（v1.7.0）

- 「外掛使用權限」是分工用的介面設定，不是安全機制（見上面「選單與權限」）。
- 關閉留言只擋走 WordPress 留言流程的新增；外掛自己用 `wp_insert_comment()` 寫入的不在範圍內。
- 外掛使用權限、關閉留言、控制台小工具這三個設定必須保持自動載入；被別的工具改成不自動載入時，打開「外掛使用權限」分頁或「後台精簡」頁（或執行 `wp ys-admin-menu access status`）會自動改回並提示，在那之前設定等於回到預設。
- YS CART V3 寫進選單設定的可見規則（`visibility`）只保留、不執行；從設定頁移除那一列會一起刪掉（表上標「YS CART 規則」）。匯入是整份取代，匯出檔裡本外掛不認得的欄位不會還原。
- 以某位使用者試算不含 WordPress 自己的選單規則、「顯示在別的上層」與「新出現的頂層選單」。
- 「誰看得到」與隱藏一樣只擋選單對應的那一個網址（見上面「選單與權限」）。
- YS CART 後台頁面裡的頁內導覽由 YS CART 自己判斷，不看「誰看得到」：在這裡藏起來的 YS CART 頁面，頁內導覽仍會列出（擋網址的點了會顯示無權存取）。
- 自訂連結只在「主選單（頂層）」分頁管理；網址等於某個你自己看不到的頂層選單時（例如綁給別人的僅限本人），這個自訂連結不會出現。
- 降回 1.6.x：「只有這些角色」照舊作用；新格式的「誰看得到」（除了、指定帳號、套用到管理員、只藏選單）、自訂連結、開新分頁、子選單標題、顯示在別的上層、新出現的頂層選單、改名時頁面標題也跟著改都不再作用，用到新格式的列在 1.6.x 等於不限；1.6.x 在設定頁儲存時會清掉這些欄位。停用本外掛、由 YS CART 接手選單時也一樣（YS CART 讀的副本只認得舊欄位）。要回到 1.7.0 之前的設定，可以從 `ys_admin_menu_config_v1_backup` 還原。

### 已知限制（v1.10.0 的隨機文章網址）

- 只認得 WordPress 7.2 的 `wp_enable_random_content_redirect`；核心之後改名或改做法，要跟著更新本外掛。
- 參數衝突只偵測得到「註冊過」的用法（`query_vars`、網址端點、改寫標籤、`add_rewrite_rule()` 的規則）；外掛直接讀 `$_GET['random']`、直接呼叫 `$wp->add_query_var( 'random' )`、或用 `rewrite_rules_array` filter 加的規則偵測不到。這種情況請保持開關開啟（預設）。
- 關閉後網址上的 `random` 參數不再轉址，但核心的 `is_random()` 遇到帶 `random` 參數的網址仍會回 true（核心 7.2 的做法，不看這個開關）。
- 「照 WordPress」模式下，核心要判斷的時候（例如網址帶 `random` 參數、重建網址規則），以及每次打開一般後台頁比對網址規則時，會多跑一次 `query_vars` filter 來偵測衝突；預設的關閉模式不會。
- 有頁面快取的網站，存檔後請清一次快取。

### 已知限制（v1.11.0）

- 「不在側欄上的頁面規則」只能改「誰看得到」「隱藏」或移除，不能在這裡新增頁面規則，也不能改「僅限本人」（綁給你自己的要取消，請移除那個頁面的規則）。同一個頁面有好幾列設定時，表上顯示最後一列，存檔時一起改成表上的設定。
- 「不在側欄上的頁面規則」用「選單與權限」頁這次請求登記過的選單分辨原因：外掛在畫面輸出前才從側欄拿掉的頁（例如 YS CART「商店設定」收編的頁），會歸在「只有其他角色或帳號的側欄有這個選單」。
- 分類列表頁的網址防護只管 `edit-tags.php` 本身；編輯單一分類（`term.php`）、分類的 AJAX（新增、行內編輯、刪除）與 REST（例如 `/wp/v2/categories`）不在範圍內，有管理分類權限的帳號照樣能從這些路管分類。
- 分類的名稱要是小寫英文、數字、底線或連字號：名稱有大寫或其他字元的分類，網址防護對不到那個分類選單的列（照 1.10.0，只藏側欄）。
- `ys_ec_menu_config` 是本外掛設定的完整副本，含使用者覆寫裡的帳號名稱與 email；確定沒裝 YS CART 之前刪除本外掛也會留著它（YS CART 自己刪除時也不刪），不需要時請手動刪除。
- 主選單顏色的狀態條件用到 CSS 的 `:focus-within`；不支援它的舊瀏覽器不會套用設定的顏色。

## 給其他外掛的介面（v1.11.0 起）

其他外掛（例如 YS CART）要問本外掛的判斷時，請用下面的公開介面，不要讀寫本外掛的 option。改版前兩邊要對這兩張表。

**其他外掛讀本外掛的（簽章與意思不改）**

| 介面 | 說明 |
|------|------|
| `YangSheep\AdminMenu\Api\YSAdminMenuApi` | 1.11.0 起的正式介面，`API_VERSION` 是 2（v1.12.0 加 `activation_log()`；1.11.0 是 1）。`version()`、`owns_menu_routing()`、`url_allows( string $page, int $user_id )`（直接開網址進不進得去）、`sidebar_allows( string $slug, int $user_id, ?string $parent = null )`（側欄看不看得到）、`can_manage( ?int $user_id = null )`（能不能使用 YS 選單管理，null＝目前登入的人）、`login_page_enabled()`。只讀、不掛 hook；出錯時回 false（進不去、看不到、不能管、沒開）。使用前先 `class_exists()` 再看 `API_VERSION`。`url_allows()` 除了下面「頁面寫法」那一列，也收網址（前面帶網站網址、`/wp-admin/`）、`admin.php?page=X`、參數順序不同或帶 `&amp;` 的 `edit-tags.php?…`；空字串、帳號 0 或認不得的寫法一律回 false（`sidebar_allows()` 的空字串與帳號 0 也是），比舊方法嚴。授權目前這個請求請用不帶參數的 `can_manage()`，帶帳號 ID 的問法只用來顯示或試算。參數型別不對時 PHP 照樣拋 TypeError |
| `YSAdminMenuApi::ACCESS_FORMAT_VERSION`、`ACCESS_FEATURES` | 列上「誰看得到」（`access`）的格式版本（1）與認得的規則：`allow.roles`、`allow.users`、`deny.roles`、`deny.users`、`others:inherit`、`others:deny`、`super_admin:exempt`、`super_admin:apply`、`scope:block`、`scope:menu_only`。格式改版時升版本，舊格式照樣讀得懂；新規則往後加 |
| filter `ys_admin_menu_activation_notices`、`YSAdminMenuApi::activation_log()` | v1.12.0。在背景替店家啟用本外掛的程式（例如排程），只在自己啟用本外掛的那個請求裡掛這個 filter 並回傳 false：這次啟用不出本外掛的後台提醒，之後第一次配合同一份 YS CART 搬家對照調整選單設定也不提醒（設定照樣調整、紀錄照記）。filter 收到 `( true, 'activation', 請求種類 )`，請求種類是 `wp-cli`、`cron`、`ajax`、`rest`、`admin` 或 `other`；只有回傳 false 才算，callback 出錯時照常提醒。`activation_log()` 唯讀回傳啟用時記的事件（最多 10 筆，舊的在前），每筆有 `at`、`type`、`silent`，靜默的另有 `source` |
| `YS_ADMIN_MENU_OWNS_MENU_ROUTING` | 外掛主檔載入時宣告為 true：本外掛負責選單路由 |
| `YSMenuRouter::url_allows( string $page, array $config, int $user_id ): bool`、`YSMenuRouter::get_config(): array`、`YSMenuRouter::current_user_can_access_admin_slug( string $slug, ?int $user_id = null, ?string $parent = null ): bool`、`YSAccess::can_manage(): bool`、`YSLoginPage::is_enabled(): bool` | 供 YS CART 直接呼叫（其中 `YSLoginPage::is_enabled()` YS CART 3.0.1 起就在呼叫），簽章與意思不改；新寫的程式請改用 `YSAdminMenuApi` |
| `url_allows()` 的頁面寫法 | `admin.php?page=X` 的 X、`.php` 檔名、`edit.php?post_type=X`；分類列表頁是 `edit-tags.php?taxonomy=X`，自訂文章類型的分類另帶 `&post_type=Y`（`YSMenuRouter::taxonomy_page_key()`） |
| 「白牌設定 › 登入頁」 | `admin.php?page=ys-admin-menu-whitelabel&tab=login`（`YSMenuPage::SLUG_SETTINGS`） |
| 選單上的字串 `ys-ec-sep-`、`ys-am-subhead`、`ys-am-newtab` | 帶標題的分組標籤，選單代稱以 `ys-ec-sep-` 開頭；子選單標題的 class 是 `ys-am-subhead`（選單代稱 `ys-am-subhead-…`）；設了開新分頁的項目 class 是 `ys-am-newtab`（class 都在 `$menu`／`$submenu` 的第 5 欄）。YS CART 的選單畫布認這三個字串（v1.12.0 起列為穩定，改名要兩邊一起改） |
| `ys_ec_menu_config` | 本外掛每次存檔與停用時，把 `ys_admin_menu_config` 原樣寫進這一份；停用本外掛時 YS CART 讀它；本外掛啟用中，YS CART 的選單畫布也讀這一份的各項顏色。刪除本外掛時，除非確定沒裝 YS CART，否則保留（讀不到外掛目錄、不確定時也保留） |

**本外掛讀 YS CART 的（YS CART 改這些時，本外掛要一起改）**

| YS CART 的東西 | 本外掛用在哪裡 |
|------|------|
| `YS_ECOMMERCE_VERSION` | 有沒有 YS CART：原生選單樣式讓位、解除安裝保留 `ys_ec_menu_config`、「電商工具箱」的名稱 |
| `YangSheep\Ecommerce\Frontend\YSAdminThemeRenderer`（類別在不在） | 有它時本外掛的原生選單樣式讓位 |
| `YangSheep\Ecommerce\Admin\YSAdminThemeAdmin::PAGE_SLUG` | 「原生選單樣式」頁的提醒連結（v1.11.0） |
| body class `ys-theme-active` 與 YS CART「原生選單樣式」印的 CSS 變數 `--ys-theme-submenu-text`、`--ys-theme-submenu-font-size`、`--ys-theme-submenu-line-height`、`--ys-theme-menu-item-x` | 有 YS CART 時分組標籤與子選單標題的外觀（v1.12.0） |
| `YangSheep\Ecommerce\Permission\YSMenuRouter::is_ys_cart_admin_slug()` | 「僅允許存取受保護的管理選單」 |
| `YSAdminNavigationRegistry::moves()`、`YSAdminNavigationMigration::MOVES_MARKER`、`BACKUP_PREFIX` | 配合 YS CART V3 的選單分組（v1.5.0） |
| 外掛目錄、外掛清單與啟用中清單裡的 YS CART（主檔 `ys-cart.php`、名稱 YS CART 或 Text Domain `ys-cart`） | 解除安裝時判斷要不要保留 `ys_ec_menu_config`（v1.11.0：確定沒裝才刪） |

## 技術資訊

- **命名空間**：`YangSheep\AdminMenu`
- **設定儲存**（wp_options；v1.6.0 的登入次數限制另有三張資料表，見「登入次數限制」一節）：
  - `ys_admin_menu_config` — 選單與權限設定（JSON）。子選單複製到主選單存在 `top_copies.items[]`（每筆只記來源 `slug`、`parent_slug`）；複製項在主選單的排序、名稱、圖示（`icon`）等存在 `wp_native.items[]`，`slug` 是 `./` 開頭的選單代稱（例：`./options-writing.php`）
  - `ys_admin_menu_theme_config` — 原生選單樣式設定
  - `ys_admin_menu_logo_url` / `ys_admin_menu_footer_text` — 白牌
  - v1.5.0 YS CART 選單搬家：`ys_admin_menu_moves_applied`（遷移標記：版本、對照的 sha256、本外掛的規則版本、已套用的 `since:slug`、有沒有還沒關掉的提醒；自動載入。後台提醒只在它記著有提醒時才去讀遷移紀錄；沒有 YS CART V3 的站不會遷移，平常後台頁不會多查資料庫）、`ys_admin_menu_moves_log`（遷移紀錄與提醒）、`ys_admin_menu_moves_lock`（遷移時的暫時鎖，值是拿到鎖的請求自己的 token）、`ys_admin_menu_config_pre_moves_b1`（遷移前備份，最後一段是 YS CART 的搬家版本）、`ys_admin_menu_core_copy_pre_activation`（啟用時改用 YS CART 搬家前備份之前，另存的 YS CART 那份原字串），後四種不自動載入
- **YS CART 的搬家版本**：本外掛只認得 b1（`YSMenuConfigBridge::KNOWN_CORE_MOVES_VERSIONS`）。YS CART 的搬家版本換成 b1 以外的版本時，本外掛要同時更新，否則啟用時改回 1.4.0 的做法（沿用 YS CART 那份）。
- v1.7.0 選單設定的新欄位（`ys_admin_menu_config`，1.6.x 讀到會略過）：
  - 列上的 `access`（誰看得到：`{ v, allow:{roles,users}, deny:{roles,users}, others: inherit|deny, super_admin: exempt|apply, scope: block|menu_only }`）、`target`（`_blank`＝開新分頁）、全部選單分頁列的 `display_parent`（顯示在哪個上層）；全部選單分頁的子選單標題是帶 `subhead` 與 `parent_slug` 的分隔列。
  - 頂層的 `custom_items.items[]`（自訂連結：`url`、`title`；排序、圖示、誰看得到等存在主選單分頁那一列，`slug` 是選單代稱：https 網址照原樣，wp-admin 底下的頁面前面加 `./`，例：`./edit.php?post_status=draft`，所以規則只管這個連結）、`defaults`（`new_items_visibility`、`rename_page_titles`）。
  - 設定格式版本：用 1.7.0 的設定頁存檔或匯入時寫入 `schema_version: 2` 與 `_meta`（寫入的外掛版本）。第一次寫第 2 版之前，原本的設定原樣備份到 `ys_admin_menu_config_v1_backup`（只寫一次、不自動載入）。
- v1.7.0 的設定（都自動載入；沒存過時不讀資料庫，照預設；被別的工具改成不自動載入時，打開「外掛使用權限」分頁或「後台精簡」頁，或執行 `wp ys-admin-menu access status`，會自動改回並提示）：`ys_admin_menu_access`（外掛使用權限：`mode` capability／users、`user_ids`、`hide_plugin_row`；不放進選單設定、不鏡像給 YS CART、不進匯出檔）、`ys_admin_menu_comments`（關閉留言：`mode` off／everywhere／post_types、`post_types`、`keep_existing`）、`ys_admin_menu_dashboard_widgets`（`hidden` 小工具 id、`hide_welcome`）；另有 `ys_admin_menu_dashboard_widgets_seen`（記下的控制台小工具清單，不自動載入）
- v1.10.0 的設定：`ys_admin_menu_random_content`（隨機文章網址：`mode` disable（預設，關閉）／core（照 WordPress）；自動載入，沒存過時不讀資料庫）；`ys_admin_menu_random_rules_state`（上次重建網址規則時的結果 on／off，自動載入；只在 WordPress 7.2 以上、用永久連結的站寫入：第一次打開後台頁時記下，之後結果改變才再寫；停用外掛時刪掉）。兩者都不進匯出檔
- v1.9.0 的設定：`ys_admin_menu_login_url`（登入網址：`slug`、`redirect`；自動載入，沒存過時不讀資料庫；不進匯出檔）。外掛主檔載入時決定要不要作用：沒設定、wp-config 定義了 `YS_ADMIN_MENU_LOGIN_URL_DISABLED`、多站網路、WPS Hide Login 也在作用時一個 hook 都不掛
- **REST**：`ys-admin-menu/v1`（權限：`manage_options`＋「外掛使用權限」（v1.7.0）＋ `wp_rest` nonce ＋ body size cap）
- **存檔保留不認得的欄位**（v1.7.0）：選單設定每一列只用設定頁送來的值覆寫本外掛認得的欄位，其他欄位（例如 YS CART V3 的可見規則）照已存的值保留
- **自動更新**：透過內嵌的 YS Plugin Hub Client（2.0.7；外掛市集走 WordPress REST，更新與下載只接受 yangsheep.com.tw 的網址；同站有其他版本時先載入的那份負責連線，「電商工具箱」選單的名稱與位置由 2.0.4 起的共用整理統一，本外掛有設定時先整理再套用設定）。它會定期向 yangsheep.com.tw 查詢更新（送出站台網址與站上 YS 外掛的版本），並建立兩張自己的資料表（`{prefix}ys_hub_client_logs`、`{prefix}ys_hub_client_settings`）
- **slug 比對**（v1.5.1）：存檔時 slug 經過 `sanitize_text_field()`，網址裡的 %xx 編碼會被拿掉。比對存下的設定與側欄上實際的 slug 時，兩邊都換成同一個鍵（`YSMenuRouter::slug_key()`：帶 %xx 的網址與 customize.php 的連結先還原 HTML 實體，再用同一個函式清理；customize.php 的 `return` 參數只留名稱、不比值）。實際 slug 存檔時不會被改掉的，照原字串比對；會被改掉的（帶 %xx、customize.php 帶 return）原字串對不上時才用鍵。存法不變。
- **防自我鎖死**：super admin（單站 administrator）不受隱藏、角色限制與使用者覆寫影響，避免把自己鎖在後台外。例外是「僅限本人」（綁定後連其他管理員也看不到該選單），以及「誰看得到」勾了「也套用到管理員」或指定了帳號的列（v1.7.0）。本外掛自己的頁面不受「誰看得到」影響。「外掛使用權限」只管 YS 選單管理本身，救援方式見上面「選單與權限」
- **隱藏不是權限**：隱藏、角色限制與「誰看得到」是整理介面用的，直接開網址時只擋選單對應的那一個網址（編輯畫面、子頁、AJAX、REST 不在範圍內；分類列表頁 v1.11.0 起照那個分類選單的列）。被隱藏的頂層選單底下的子頁要各自設定；真正要禁止的功能請調整角色的 capability

## 注意事項

- 本外掛與 YS CART 內建的選單管理功能為同一套機制（兩者皆在 `admin_menu` priority 9999 套用設定）。兩者都啟用時由本外掛負責選單路由，YS CART（2.56.3 起）不套用自己那一套；側欄的外觀由 YS CART 負責（見上面「跟 YS CART 一起使用」）。
- 設定以 `ys_admin_menu_*` option 為準；每次儲存會同步一份到 `ys_ec_menu_config`，供 YS CART 核心在本外掛停用時接手。YS CART 核心接手時不會顯示「複製到主選單」的項目（其他設定照常）。本外掛停用、由 YS CART V3 接手時：副本裡只要有任何一列 YS 頂層選單（包含「YS CART 平台」、「電商工具箱」等平台列；在本外掛的「主選單（頂層）」分頁存過就會有），YS CART 就照這份設定的順序排側欄；從未存過的套用 YS CART 的預設順序：商家功能接在「控制台」之後，平台列接在「設定」之後。

## 作者

YANGSHEEP DESIGN — <https://yangsheep.com.tw>
