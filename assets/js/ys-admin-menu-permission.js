/**
 * YS CART 權限設置 — 前端互動（v2.39.0）
 *
 * v2.38.2 → v2.39.0 變更：
 *   - 新 user_overrides tab 完整互動（debounced wp/v2/users 搜尋 + 新增/移除 card + 儲存）
 *   - compact row（td padding 6px、role-cb-group flex）— JS payload 不變
 *   - hide checkbox 加入 payload（boolean 欄位）+ separator row 模板更新
 *
 * v2.38.2 hotfix 改動（已保留）：
 *   - 不再 fetch /menu-enumeration（rows 改由 PHP 在 render 時直接輸出）
 *   - 不再 fetch /menu-config 預先 hydrate（已存的 saved values 由 PHP 預先填入）
 *   - JS 啟動時直接用 server-rendered rows + 套 wpColorPicker + init Sortable
 *   - 「+ 新增空白標題」 / 「儲存」 / 「移除 row」 邏輯保留
 *
 * v1.3.0（YS Admin Menu）：子選單「移到主選單」「複製到主選單」按鈕、複製區（按鈕或拖進來）、
 *   主選單分頁的複製項（圖示、刪除）；儲存時多送 top_copies（只動頁面上列出的複製項）。
 *
 * v1.12.2（YS Admin Menu）：「儲存設定」在分頁最下面的固定儲存列；儲存列的「有尚未儲存的變更」跟離開頁面的提醒同一個狀態
 *   （使用者覆寫、外掛使用權限分頁也算）；匯出、匯入的進度寫在那兩個按鈕旁邊。送出的內容不變。
 *   「誰看得到」面板的「加帳號」搜尋框只打字不算修改（選了帳號才算）；匯入成功、重新載入前清掉未存狀態（確認時先講明會捨棄）。
 *
 * Dependencies：sortablejs（CDN 或 enqueue local）+ wp-color-picker（jQuery + WP API）
 *
 * @package YangSheep\Ecommerce
 * @since   2.38.2
 * @updated 2.39.0
 */

(function () {
    'use strict';

    var cfg = window.ysPermissionAdmin || {};
    if ( ! cfg.restUrl ) {
        return; // bootstrap 沒 inject — 非權限設置頁
    }

    // ─────────────────────────────────────────────
    // 路由：依當前頁面 DOM 結構決定走哪一個 controller
    // ─────────────────────────────────────────────
    var rowsTbody = document.getElementById( 'ys-ec-permission-rows' );
    var userList  = document.getElementById( 'ys-ec-user-overrides-list' );
    // v1.12.2：「外掛使用權限」分頁（YSAccessAdmin 的表單，admin-post 送出）。
    var accessForm = document.querySelector( 'form.ys-am-access__form' );

    /**
     * v2.39.0：保留 v2.38.2 baseline test 的 bootstrap() 名稱（避免破壞 regression）
     * 內部分流到對應 controller。
     */
    function bootstrap() {
        if ( rowsTbody ) {
            bootMainTable( rowsTbody );
        } else if ( userList ) {
            bootUserOverrides( userList );
        } else if ( accessForm ) {
            bootAccessForm( accessForm );
        }
    }

    // ═════════════════════════════════════════════
    // CONTROLLER A：wp_native / ys_cart 主表
    // ═════════════════════════════════════════════
    // v1.3.2：有沒有未儲存的變更（離開頁面時提醒）。
    // v1.11.0：每一次修改也記進 saveState（YSAdminMenuSaveState，bootMainTable 建）：存檔回應回來時，送出之後又改過的照樣算沒存。
    // v1.12.2：同一個狀態也顯示在儲存列（「有尚未儲存的變更」，#ys-ec-unsaved-note）。
    // v1.12.3：#ys-ec-unsaved-note 是常駐的 role="status" 容器，只換文字（字在 data-unsaved-text）：螢幕報讀器先看到這個區域，
    // 內容改變才會唸；用 hidden 切換時區域跟內容一起出現，有的報讀器不唸。文字沒變就不重寫（每打一個字都會呼叫）。
    var isDirty = false;
    var saveState = null;
    var topOrder = null; // v1.13.0：頂層順序（YSAdminMenuTopOrder，bootMainTable 建）；null＝表格沒有帶順序指紋。
    function syncUnsavedNote() {
        var note = document.getElementById( 'ys-ec-unsaved-note' );
        if ( ! note ) {
            return;
        }
        if ( note.hasAttribute( 'hidden' ) ) {
            note.removeAttribute( 'hidden' );
        }
        var text = isDirty ? ( note.getAttribute( 'data-unsaved-text' ) || '有尚未儲存的變更' ) : '';
        if ( note.textContent !== text ) {
            note.textContent = text;
        }
    }
    function markDirty() { isDirty = true; if ( saveState ) { saveState.touch(); } syncUnsavedNote(); }
    function markClean() { isDirty = false; syncUnsavedNote(); }
    // v1.12.2：表格裡的輸入、勾選都算修改，只有「誰看得到」面板的「加帳號」搜尋框例外：打字只是找帳號，
    // 真的選了帳號時（帳號搜尋那一段）另外呼叫 markDirty()。
    // v1.13.0：拖拉元件在拖的途中也會送 change（對象是整張表），那不是有人改了欄位；真的換了位置才算（拖拉的 onEnd）。
    function markDirtyFromField( e ) {
        var t = e && e.target;
        if ( t && t.matches && ! t.matches( 'input, select, textarea' ) ) {
            return;
        }
        if ( t && t.classList && t.classList.contains( 'ys-ec-access-user-search' ) ) {
            return;
        }
        markDirty();
    }
    window.addEventListener( 'beforeunload', function ( e ) {
        if ( ! isDirty ) {
            return undefined;
        }
        e.preventDefault();
        e.returnValue = '';
        return '';
    } );

    function bootMainTable( tbody ) {
        var table = tbody.closest( 'table' );
        if ( ! table ) {
            return;
        }
        var tab = table.getAttribute( 'data-tab' ) || 'wp_native';
        var saveBtn = document.getElementById( 'ys-ec-save-permissions' );
        var saveStatus = document.getElementById( 'ys-ec-save-status' );
        var addSepBtn = document.getElementById( 'ys-ec-add-separator' );

        if ( typeof window.jQuery !== 'undefined' && window.jQuery.fn.wpColorPicker ) {
            try {
                window.jQuery( tbody ).find( '.ys-ec-color-picker' ).wpColorPicker( { change: markDirty, clear: markDirty } );
            } catch ( e ) { /* swallow */ }
        }
        // v1.13.0：頂層順序與分組標籤（兩個分頁共用同一份，ys-admin-menu-top-order.js）。
        topOrder = window.YSAdminMenuTopOrder ? window.YSAdminMenuTopOrder.create( tbody, 'wp_native' !== tab, 'wp_native' === tab ? rowSlug : function ( row ) {
            return row.getAttribute( 'data-top' ) || '';
        } ) : null;
        setupSortable( tbody, tab );
        setupIconPickers( table );

        // 頁面載入時列出的選單／複製列。儲存時一併送出，伺服器據此分辨「使用者移除的列」與
        // 「這個帳號本來就看不到、所以沒列出來的列」，後者的設定原樣保留。
        var renderedSlugs = rowSlugs( tbody );
        var renderedTopKeys = topRowKeys( tbody );
        var renderedCopies = collectCopies( tab ); // 載入時的複製項（{slug,parent_slug}）。
        var renderedCustom = customRowUrls( tbody ); // v1.7.0：載入時的自訂連結網址。
        // v1.11.2：載入時每一列「僅限本人」顯示的帳號（存檔時一起送，伺服器據此判斷哪些是這一頁改的；存成功後換成送出當下的）。
        var renderedSelf = selfOnlyShown( tbody );
        // v1.14.0：載入時每一列的規則（存檔時沒動過的列帶 rules_same，伺服器照已存的留著；存成功後換成送出當下的）。
        rowsWithRules( tbody ).forEach( function ( r ) { r.row.ysRules = r.rules; } );
        // v1.11.0：「不在側欄上的頁面規則」那一區：載入時每一列的設定是基準，存檔時只送跟基準不同的（改過的與移除的，unlisted）；
        // 存成功後基準換成送出當下的快照（YSAdminMenuSaveState），送出之後才改的下次照樣送。
        var unlistedTbody = document.getElementById( 'ys-ec-unlisted-rows' );
        var missing = ! window.YSAdminMenuSaveState ? 'ys-admin-menu-save-state.js'
            : ( table.hasAttribute( 'data-top-state' ) && ! window.YSAdminMenuTopOrder ? 'ys-admin-menu-top-order.js' : '' );
        if ( missing ) {
            setStatus( saveStatus, '缺少存檔元件（' + missing + '），請重新整理頁面後再修改', '#dc2626' );
            if ( saveBtn ) { saveBtn.disabled = true; }
            return;
        }
        saveState = window.YSAdminMenuSaveState.create( unlistedTbody ? unlistedSnapshot( unlistedTbody ) : {} );
        if ( unlistedTbody ) {
            var unlistedTable = unlistedTbody.closest( 'table' );
            unlistedTbody.addEventListener( 'click', function ( e ) {
                var btn = e.target.closest && e.target.closest( 'button' );
                if ( ! btn || ! btn.classList.contains( 'ys-ec-unlisted-remove' ) ) {
                    return;
                }
                var row = btn.closest( 'tr' );
                var coreNote = row && row.getAttribute( 'data-core-rules' ) === '1' ? '\n這一列有 YS CART 寫入的可見規則，會一起刪掉。' : '';
                coreNote += row && row.querySelector( '.ys-ec-access-also' ) ? ALSO_DELETE_NOTE : '';
                if ( row && window.confirm( '確定要移除這個頁面的規則？\n（按「儲存設定」後生效；移除後這一頁照沒有設定處理）' + coreNote ) ) {
                    row.parentNode.removeChild( row );
                    markDirty();
                }
            } );
            if ( unlistedTable ) {
                unlistedTable.addEventListener( 'input', markDirtyFromField );
                unlistedTable.addEventListener( 'change', markDirtyFromField );
            }
        }
        // v1.12.0：「新增一個不在側欄上的頁面規則」（「全部選單」分頁）：寫法對、表上與這一區都還沒有，才在這一區最後加一列。
        var addSlugInput = document.getElementById( 'ys-ec-unlisted-add-slug' );
        var addSlugBtn = document.getElementById( 'ys-ec-unlisted-add' );
        var addSlugStatus = document.getElementById( 'ys-ec-unlisted-add-status' );
        if ( unlistedTbody && addSlugInput && addSlugBtn ) {
            var addUnlisted = function () {
                var slug = unlistedPageSlug( addSlugInput.value );
                if ( '' === slug ) {
                    setStatus( addSlugStatus, '寫法不對：外掛的頁面填 admin.php?page= 後面那一段，WordPress 的頁面填 wp-admin 底下的檔名（見下面的說明）', '#dc2626' );
                    addSlugInput.focus();
                    return;
                }
                var dup = findPageRow( slug );
                if ( dup ) {
                    setStatus( addSlugStatus, '這一頁已經在上面的表格或這一區裡，直接在那一列設定', '#b45309' );
                    flashRow( dup );
                    return;
                }
                unlistedTbody.appendChild( buildUnlistedRow( slug ) );
                addSlugInput.value = '';
                setStatus( addSlugStatus, '已加在這一區的最後一列，設定「誰看得到」或「隱藏」後按「儲存設定」', '#16a34a', 4000 );
                markDirty();
            };
            addSlugBtn.addEventListener( 'click', addUnlisted );
            addSlugInput.addEventListener( 'keydown', function ( e ) {
                if ( 'Enter' === e.key ) {
                    e.preventDefault();
                    addUnlisted();
                }
            } );
        }
        syncCopyButtons();
        if ( 'wp_native' !== tab ) {
            addApplyChildrenButtons( tbody );
        }
        bootPreview( tbody );
        markClean();

        // v1.7.0：新增自訂連結（主選單分頁）。
        var addCustomBtn = document.getElementById( 'ys-ec-add-custom-link' );
        if ( addCustomBtn ) {
            addCustomBtn.addEventListener( 'click', function () {
                var row = buildCustomRow( nextOrder( tbody ) );
                tbody.appendChild( row );
                if ( typeof window.jQuery !== 'undefined' && window.jQuery.fn.wpColorPicker ) {
                    try { window.jQuery( row ).find( '.ys-ec-color-picker' ).wpColorPicker( { change: markDirty, clear: markDirty } ); } catch ( e ) { /* swallow */ }
                }
                renderIconPreview( row.querySelector( '.ys-ec-icon-field' ) );
                var titleInput = row.querySelector( '.ys-ec-custom-title' );
                if ( titleInput ) { titleInput.focus(); }
                if ( row.scrollIntoView ) { row.scrollIntoView( { behavior: 'smooth', block: 'center' } ); }
                markDirty();
            } );
        }
        // v1.7.0：新增子選單標題（全部選單分頁）：拖到某個選單的子選單之間。
        var addSubheadBtn = document.getElementById( 'ys-ec-add-subhead' );
        if ( addSubheadBtn ) {
            addSubheadBtn.addEventListener( 'click', function () {
                var temp = document.createElement( 'tbody' );
                temp.innerHTML = renderSeparatorRow( '', nextOrder( tbody ), tab, true );
                var newRow = temp.firstElementChild;
                if ( newRow ) {
                    tbody.appendChild( newRow );
                    if ( topOrder ) { topOrder.added( newRow ); }
                    var titleInput = newRow.querySelector( '.ys-ec-separator-title' );
                    if ( titleInput ) { titleInput.focus(); }
                    if ( newRow.scrollIntoView ) { newRow.scrollIntoView( { behavior: 'smooth', block: 'center' } ); }
                    markDirty();
                }
            } );
        }

        // 「+ 新增空白標題」 separator — 直接插入一列可即時編輯的分隔列。
        if ( addSepBtn ) {
            addSepBtn.addEventListener( 'click', function () {
                var temp = document.createElement( 'tbody' );
                temp.innerHTML = renderSeparatorRow( '', topOrder ? topOrder.nextOrder() : nextOrder( tbody ), tab );
                var newRow = temp.firstElementChild;
                if ( newRow ) {
                    tbody.appendChild( newRow );
                    if ( topOrder ) { topOrder.added( newRow ); }
                    var titleInput = newRow.querySelector( '.ys-ec-separator-title' );
                    if ( titleInput ) { titleInput.focus(); }
                    if ( newRow.scrollIntoView ) { newRow.scrollIntoView( { behavior: 'smooth', block: 'center' } ); }
                    markDirty();
                }
            } );
        }

        // 列上的按鈕（event delegation）。
        table.addEventListener( 'click', function ( e ) {
            var btn = e.target.closest && e.target.closest( 'button' );
            if ( ! btn || ! table.contains( btn ) ) {
                return;
            }
            var row = btn.closest( 'tr' );
            if ( ! row ) {
                return;
            }

            if ( btn.classList.contains( 'ys-ec-delete-row' ) ) {
                var coreNote = row.getAttribute( 'data-core-rules' ) === '1' ? '\n這一列有 YS CART 寫入的可見規則，會一起刪掉。' : '';
                coreNote += row.querySelector( '.ys-ec-access-also' ) ? ALSO_DELETE_NOTE : '';
                if ( window.confirm( '確定要從清單移除？\n（不會真的刪除選單，只是不在管理範圍內）' + coreNote ) ) {
                    row.parentNode.removeChild( row );
                    markDirty();
                }
                return;
            }

            // v1.3.2：複製到主選單——當下在主列表插入一列頂層複製列（原父選單那組之後）。
            if ( btn.classList.contains( 'ys-ec-copy-btn' ) ) {
                var copied = copyRowFromSource( tbody, row );
                if ( copied ) {
                    markDirty();
                    setStatus( saveStatus, '已複製到主選單（在下方清單中，可拖拉排序）；按「儲存設定」生效', '#0f766e', 5000 );
                }
                return;
            }

            // v1.3.2：移到主選單——把子選單列換成主列表裡的頂層列（原位置移除）。
            if ( btn.classList.contains( 'ys-ec-move-btn' ) ) {
                if ( moveRowToTop( tbody, row ) ) {
                    markDirty();
                    setStatus( saveStatus, '已移到主選單（在下方清單中，可拖拉排序）；按「儲存設定」生效', 'var(--ysca-primary-strong, #123f9c)', 5000 );
                }
                return;
            }

            // v1.3.2：移回原位——把已移到主選單的頂層列換回原本的子選單列。
            if ( btn.classList.contains( 'ys-ec-move-back-btn' ) ) {
                placeAnchoredTo( tbody, row );
                if ( moveRowBackToSub( tbody, row ) ) {
                    markDirty();
                }
                return;
            }

            // 刪除複製項（原子選單不受影響）。
            if ( btn.classList.contains( 'ys-ec-copy-remove' ) || btn.classList.contains( 'ys-ec-delete-copy' ) ) {
                if ( window.confirm( '確定刪除這個複製項？\n（只刪除主選單上的複製項，原子選單不受影響；按「儲存設定」後生效）' ) ) {
                    placeAnchoredTo( tbody, row );
                    row.parentNode.removeChild( row );
                    syncCopyButtons();
                    markDirty();
                }
            }
        } );

        // 任何輸入／勾選都算有未儲存變更（「加帳號」搜尋框除外，見 markDirtyFromField）。
        table.addEventListener( 'input', markDirtyFromField );
        table.addEventListener( 'change', markDirtyFromField );
        [ 'ys-ec-new-items-visibility', 'ys-ec-rename-page-titles' ].forEach( function ( id ) {
            var control = document.getElementById( id );
            if ( control ) { control.addEventListener( 'change', markDirty ); }
        } );

        if ( saveBtn ) {
            saveBtn.addEventListener( 'click', function () {
                // v1.7.0：自訂連結要有名稱與正確的網址，也不能跟主選單上已有的項目重複。
                var bad = invalidCustomRow( tbody );
                if ( bad ) {
                    setStatus( saveStatus, bad.dup
                        ? '這個自訂連結的網址已經在主選單上（或跟另一個自訂連結重複），不用另外加；請改網址或移除這一列'
                        : '自訂連結要填名稱，網址要是 https://… 或 wp-admin 底下的頁面（例：edit.php?post_status=draft）', '#dc2626' );
                    flashRow( bad.row );
                    var focus = bad.row.querySelector( '.ys-ec-custom-title' );
                    if ( bad.dup || ( focus && '' !== trimStr( focus.value ) ) ) { focus = bad.row.querySelector( '.ys-ec-custom-url' ); }
                    if ( focus ) { focus.focus(); }
                    return;
                }
                try {
                    saveBtn.disabled = true;
                    setStatus( saveStatus, '儲存中…', '#6b7280' );

                    // v1.11.0：送出當下的狀態。存成功後以它為基準（表格上存下的列、「不在側欄上的頁面規則」每一列的設定），
                    // 不是回應回來時畫面上的樣子：送出之後才改、才刪的照樣算沒存，下次照樣送、離開頁面照樣提醒。
                    markRenumbered( tbody );
                    var sentRendered = renderedAtSend( tbody, tab );
                    var sent = saveState.begin( unlistedTbody ? unlistedSnapshot( unlistedTbody ) : {} );

                    var payload = ( 'wp_native' === tab )
                        ? buildWpNativePayload( tbody, renderedSlugs, renderedCustom, renderedSelf )
                        : buildYsCartPayload( tbody, renderedSlugs, renderedTopKeys, renderedCopies, renderedSelf );
                    if ( unlistedTbody ) {
                        payload = Object.assign( payload, { unlisted: unlistedPayload( unlistedTbody, saveState.baseline(), tab ) } );
                    }
                    var sentAfter = sentAfters( payload ); // v1.11.2：這次送了位置（after）的列。
                    var sentOrder = topOrder ? topOrder.take() : null;
                    if ( sentOrder ) {
                        payload.top_order = topOrder.payload( sentOrder );
                    }

                    postMenuConfig( payload )
                        .then( function ( ok ) {
                            var clean = saveState.done( sent, ok );
                            if ( ok ) {
                                // 自訂連結的代稱與網址換成這次送出的（下次儲存時 rendered 清單才對；送出之後又改的網址下次照樣送）。
                                sentRendered.customRows.forEach( function ( c ) {
                                    c.row.setAttribute( 'data-slug', customMenuKey( c.url ) );
                                    c.row.setAttribute( 'data-custom-url', c.url );
                                } );
                                renderedSlugs   = sentRendered.slugs;
                                renderedTopKeys = sentRendered.topKeys;
                                clearPlaced( tbody, sentRendered.placed );
                                applySentAfters( tbody, sentAfter );
                                renderedCopies  = sentRendered.copies;
                                renderedCustom  = sentRendered.custom;
                                renderedSelf    = sentRendered.self;
                                sentRendered.rules.forEach( function ( r ) { r.row.ysRules = r.rules; } );
                                if ( sentOrder ) {
                                    topOrder.saved( sentOrder, ok );
                                }
                                if ( ok.top_order_saved ) {
                                    showOwnOrder();
                                }
                                if ( clean && ok.top_order_elsewhere ) {
                                    markClean();
                                    setStatus( saveStatus, '已儲存 ✓ 別的分頁也改過主選單的順序，已一併保留；重新整理後看得到', '#b45309' );
                                } else if ( clean ) {
                                    markClean();
                                    setStatus( saveStatus, '已儲存 ✓', '#16a34a', 3000 );
                                } else {
                                    setStatus( saveStatus, '已儲存；送出之後又有修改還沒存，請再按一次「儲存設定」', '#b45309' );
                                }
                            }
                        } )
                        .catch( function ( err ) {
                            markDirty();
                            setStatus( saveStatus, '儲存錯誤：' + ( err && err.message ? err.message : '請再試一次' ), '#dc2626' );
                        } )
                        .finally( function () {
                            saveBtn.disabled = false;
                        } );
                } catch ( err ) {
                    if ( sent && saveState ) {
                        try { saveState.done( sent, false ); } catch ( ignored ) { /* 保留未儲存狀態 */ }
                    }
                    markDirty();
                    saveBtn.disabled = false;
                    setStatus( saveStatus, '儲存錯誤：' + ( err && err.message ? err.message : '請再試一次' ), '#dc2626' );
                }
            } );
        }

        bootOrderSource( saveBtn );

        // 匯出 / 匯入設定。v1.12.2：進度寫在匯出、匯入按鈕旁邊（#ys-ec-file-status），不寫在儲存列。
        var exportBtn = document.getElementById( 'ys-ec-export-config' );
        var importBtn = document.getElementById( 'ys-ec-import-config' );
        var importFile = document.getElementById( 'ys-ec-import-file' );
        var fileStatus = document.getElementById( 'ys-ec-file-status' ) || saveStatus;
        if ( exportBtn ) {
            exportBtn.addEventListener( 'click', function () { exportConfig( fileStatus ); } );
        }
        if ( importBtn && importFile ) {
            importBtn.addEventListener( 'click', function () { importFile.value = ''; importFile.click(); } );
            importFile.addEventListener( 'change', function () {
                var file = importFile.files && importFile.files[ 0 ];
                if ( file ) { importConfig( file, fileStatus ); }
            } );
        }
    }

    // ─────────────────────────────────────────────
    // v1.14.0：工具列上方那一行：左側選單用哪一份順序（PHP YSSuggestedOrderBar）。按一次就存好，重新載入。
    // ─────────────────────────────────────────────
    function bootOrderSource( saveBtn ) {
        var box = document.getElementById( 'ys-ec-order-source' );
        var status = document.getElementById( 'ys-ec-order-status' );
        if ( ! box ) {
            return;
        }
        box.addEventListener( 'click', function ( e ) {
            var btn = e.target.closest && e.target.closest( 'button[data-order-action]' );
            if ( ! btn || btn.disabled ) {
                return;
            }
            var action = btn.getAttribute( 'data-order-action' );
            var ask = [];
            if ( 'restore' === action ) {
                ask.push( '會清掉目前的順序與分組標題，換成內建的建議排序。改名、權限、隱藏不變。' );
            }
            if ( isDirty ) {
                ask.push( '目前有尚未儲存的變更：未存的修改會一併捨棄。' );
            }
            if ( ask.length && ! window.confirm( ask.join( '\n' ) + '\n確定要' + btn.textContent + '嗎？' ) ) {
                return;
            }
            var token = document.getElementById( 'ys-admin-menu-moves-token' );
            var buttons = Array.prototype.slice.call( box.querySelectorAll( 'button' ) ).concat( saveBtn || [] );
            var lock = function ( on ) { buttons.forEach( function ( b ) { b.disabled = on; } ); };
            lock( true );
            setStatus( status, '處理中…', '#6b7280' );
            fetch( cfg.restUrl + '/suggested-order', {
                method:      'POST',
                credentials: 'same-origin',
                headers: {
                    'X-WP-Nonce':   cfg.nonce,
                    'Content-Type': 'application/json',
                    'Accept':       'application/json'
                },
                body: JSON.stringify( { action: action, moves_token: token ? token.value : '', state: topOrder ? topOrder.state() : '' } )
            } )
                .then( function ( r ) { return r.json(); } )
                .then( function ( res ) {
                    if ( ! res || ! res.success ) {
                        throw new Error( ( res && ( res.error || res.message ) ) || '請再試一次' );
                    }
                    markClean(); // 沒存的修改已經說好捨棄，重新載入時不再跳離開提醒。
                    window.location.reload();
                } )
                .catch( function ( err ) {
                    lock( false );
                    setStatus( status, '沒有完成：' + err.message, '#dc2626' );
                } );
        } );
    }

    /** 在這一頁把順序存下來之後，那一行換成「這個網站自己的順序」。 */
    function showOwnOrder() {
        Array.prototype.forEach.call( document.querySelectorAll( '#ys-ec-order-source [data-order-source]' ), function ( line ) {
            line.toggleAttribute( 'hidden', 'saved' !== line.getAttribute( 'data-order-source' ) );
        } );
    }

    // ── v1.11.0：送出當下表格上的列（存成功後當成已存的列，下一次存檔的 rendered 清單）。自訂連結列照這次送出的網址算代稱。 ──
    function renderedAtSend( tbody, tab ) {
        var customRows = [];
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-custom="1"]' ), function ( row ) {
            customRows.push( { row: row, url: trimStr( ( row.querySelector( '.ys-ec-custom-url' ) || {} ).value ) } );
        } );
        var slugs = Array.prototype.map.call( tbody.querySelectorAll( 'tr[data-slug]' ), function ( r ) {
            if ( r.getAttribute( 'data-custom' ) === '1' ) {
                return customMenuKey( trimStr( ( r.querySelector( '.ys-ec-custom-url' ) || {} ).value ) );
            }
            return r.getAttribute( 'data-slug' );
        } );
        return {
            slugs:      slugs,
            topKeys:    topRowKeys( tbody ),
            placed:     placedMarks( tbody ),
            self:       selfOnlyShown( tbody ),
            rules:      rowsWithRules( tbody ),
            copies:     collectCopies( tab ),
            custom:     customRows.map( function ( c ) { return c.url; } ).filter( function ( u ) { return '' !== u; } ),
            customRows: customRows
        };
    }

    // v1.13.0：主選單分頁一列在側欄上的代稱（自訂連結照目前填的網址）。
    function rowSlug( row ) {
        return ( row.getAttribute( 'data-custom' ) === '1' ? customMenuKey( ( row.querySelector( '.ys-ec-custom-url' ) || {} ).value ) : row.getAttribute( 'data-slug' ) ) || '';
    }

    // ── 收集目前列的 slug / 頂層複製鍵（rendered 清單用） ──
    function rowSlugs( tbody ) {
        return Array.prototype.map.call(
            tbody.querySelectorAll( 'tr[data-slug]' ),
            function ( r ) { return r.getAttribute( 'data-slug' ); }
        );
    }
    // v1.11.2：每一列「僅限本人」目前顯示的帳號：代稱 => 帳號（0＝沒勾；算法同 readRowItem()）。
    // 「已移到主選單」的列同時記子選單代稱（data-slug）與移上去之後的頂層連結（data-copy-key），兩個都是這一個勾選框。
    function selfOnlyShown( tbody ) {
        var out = {};
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr' ), function ( row ) {
            var cb = row.querySelector( '.ys-ec-self-only' );
            if ( ! cb ) {
                return;
            }
            var uid = cb.checked ? ( ( parseInt( row.getAttribute( 'data-self-uid' ) || '0', 10 ) || 0 ) || ( cfg.currentUserId | 0 ) ) : 0;
            [ row.getAttribute( 'data-slug' ), row.getAttribute( 'data-copy-key' ) ].forEach( function ( k ) {
                if ( k ) {
                    out[ k ] = uid;
                }
            } );
        } );
        return out;
    }

    // v1.11.2：使用者在這一頁親手放過位置的列（拖動過、或剛「複製／移到主選單」插進來的）標 data-ys-placed（流水號）。
    // 「全部選單」分頁存檔時，複製／已移到主選單的列只有標了的才送 after；沒標的不送，伺服器保留原本的位置，
    // 不會把「主選單」分頁排好的順序蓋掉，也不會因為旁邊的列被拖走、這一列在表上的鄰居變了就改掉它的位置。
    var placedSeq = 0;
    function markPlaced( row ) {
        if ( row && row.setAttribute ) {
            row.setAttribute( 'data-ys-placed', String( ++placedSeq ) );
        }
    }
    // 要移除一個複製／已移到主選單的列時：存下的位置接在它後面的複製／已移到主選單列（data-after 是它）標成親手放過，
    // 存檔時送它們在表上的新位置（錨點不在了，不能留著指向它）。伺服器另外會拿掉指向被移除項目的 after（drop_dangling_anchors()）。
    function placeAnchoredTo( tbody, gone ) {
        var key = gone.getAttribute( 'data-copy-key' ) || '';
        if ( '' === key ) {
            return;
        }
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-copy="1"], tr[data-promoted="1"]' ), function ( r ) {
            if ( r !== gone && r.getAttribute( 'data-after' ) === key ) {
                markPlaced( r );
            }
        } );
    }
    // v1.11.2：這次存檔送了位置（after）的複製／已移到主選單列：代稱 => 送出的 after。
    function sentAfters( payload ) {
        var out = {};
        ( ( payload && payload.top_rows && payload.top_rows.items ) || [] ).forEach( function ( it ) {
            if ( it && it.slug && Object.prototype.hasOwnProperty.call( it, 'after' ) ) {
                out[ it.slug ] = it.after;
            }
        } );
        return out;
    }
    // 存成功：這次送了位置的列，data-after 換成送出的值（伺服器存下的就是它）。之後在同一頁刪掉它接著的項目時，
    // placeAnchoredTo() 才找得到它（不然拿的是載入時的舊值）。
    function applySentAfters( tbody, afters ) {
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-copy="1"], tr[data-promoted="1"]' ), function ( r ) {
            var k = r.getAttribute( 'data-copy-key' ) || '';
            if ( k && Object.prototype.hasOwnProperty.call( afters, k ) ) {
                r.setAttribute( 'data-after', afters[ k ] );
            }
        } );
    }
    // v1.12.6：「主選單」分頁裡位置是在「全部選單」分頁指定的列（data-kept-order＝存下的順序值；順序欄顯示的是它在左側選單上的位置）：
    // 這一頁改過它的順序數字，也算親手放過。拖動時整張表重編，reassignOrder() 會標。
    function markRenumbered( tbody ) {
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-kept-order]' ), function ( r ) {
            var inp = r.querySelector( '.ys-ec-order-input' );
            if ( inp && inp.value !== inp.defaultValue ) {
                markPlaced( r );
            }
        } );
    }
    // 送出當下標著的列：列 => 流水號。
    function placedMarks( tbody ) {
        return Array.prototype.map.call( tbody.querySelectorAll( 'tr[data-ys-placed]' ), function ( r ) {
            return { row: r, mark: r.getAttribute( 'data-ys-placed' ) };
        } );
    }
    // 存成功：拿掉這次送出時標著、之後沒再拖動的標記（送出之後又拖的，下次照樣送）。
    // v1.12.6：「主選單」分頁送過的列，伺服器已經改照順序數字排，之後跟一般列一樣送（拿掉 data-kept-order）。
    function clearPlaced( tbody, placed ) {
        ( placed || [] ).forEach( function ( p ) {
            p.row.removeAttribute( 'data-kept-order' );
            if ( p.row.getAttribute( 'data-ys-placed' ) === p.mark ) {
                p.row.removeAttribute( 'data-ys-placed' );
            }
        } );
    }
    function topRowKeys( tbody ) {
        return Array.prototype.map.call(
            tbody.querySelectorAll( 'tr[data-copy="1"], tr[data-promoted="1"]' ),
            function ( r ) { return r.getAttribute( 'data-copy-key' ); }
        ).filter( function ( k ) { return !! k; } );
    }

    // ── v1.11.0：「不在側欄上的頁面規則」（只有可以改的列有 data-unlisted-key；綁給別人的只讀，不送） ──
    function unlistedState( row ) {
        var who = readAccess( row );
        var hideCb = row.querySelector( '.ys-ec-hide-checkbox' );
        var state = { roles: who.roles, access: who.access, hide: hideCb ? !! hideCb.checked : false };
        // v1.12.0：按了「移除」的移轉來的限制（access_also）。沒按時不放這個鍵，載入時的快照照舊。
        if ( accessAlsoRemoved( row ) ) {
            state.alsoRemoved = true;
        }
        // v1.12.0：逐條按了「移除」的那幾條（沒按時不放這個鍵）。
        var alsoIds = accessAlsoRemovedIds( row );
        if ( alsoIds.length ) {
            state.alsoRemovedIds = alsoIds;
        }
        return state;
    }
    // v1.12.0：「全部選單」分頁還沒有規則的頁面（候選）與自己新增的頁面（tr[data-unlisted-new]）。快照裡的鍵是 NEW_KEY＋頁面，
    // 跟已有規則的列（data-unlisted-key）分開；頁面的鍵不會有換行。
    var NEW_KEY = '\n';
    function unlistedSnapshot( tbody ) {
        var out = {};
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-unlisted-key]' ), function ( row ) {
            out[ row.getAttribute( 'data-unlisted-key' ) ] = JSON.stringify( unlistedState( row ) );
        } );
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-unlisted-new]' ), function ( row ) {
            out[ NEW_KEY + ( row.getAttribute( 'data-slug' ) || '' ) ] = JSON.stringify( unlistedState( row ) );
        } );
        return out;
    }
    function unlistedHasRules( s ) {
        return !! ( s && ( ( s.roles && s.roles.length ) || s.access || s.hide ) );
    }
    // 存檔要送的：改過的（跟載入時不同）與移除的（載入時有、現在沒有）；沒動的不送，伺服器照原樣保留。
    // v1.12.0：新增的頁面（added）：設了規則、而且跟上次存成功時不同的才送；上次存過規則、現在規則都拿掉或那一列移除了，送 deleted（以頁面）。
    function unlistedPayload( tbody, initial, tab ) {
        var changed = [];
        var added = [];
        var present = {};
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-unlisted-key]' ), function ( row ) {
            var key = row.getAttribute( 'data-unlisted-key' );
            var now = unlistedState( row );
            present[ key ] = true;
            if ( initial[ key ] !== JSON.stringify( now ) ) {
                var edit = { key: key, roles: now.roles, access: now.access, hide: now.hide };
                if ( now.alsoRemoved ) {
                    edit.remove_access_also = true;
                } else if ( now.alsoRemovedIds ) {
                    edit.remove_access_also_ids = now.alsoRemovedIds;
                }
                changed.push( edit );
            }
        } );
        var deleted = Object.keys( initial ).filter( function ( key ) { return 0 !== key.indexOf( NEW_KEY ) && ! present[ key ]; } );
        var seenNew = {};
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-unlisted-new]' ), function ( row ) {
            var slug = row.getAttribute( 'data-slug' ) || '';
            if ( '' === slug || seenNew[ slug ] ) { return; }
            seenNew[ slug ] = true;
            var now = unlistedState( row );
            var was = initial[ NEW_KEY + slug ];
            if ( was === JSON.stringify( now ) ) { return; }
            if ( unlistedHasRules( now ) ) {
                added.push( { slug: slug, level: row.getAttribute( 'data-unlisted-level' ) || 'top', parent: row.getAttribute( 'data-unlisted-parent' ) || '', roles: now.roles, access: now.access, hide: now.hide } );
            } else if ( unlistedHasRules( parseJson( was ) ) ) {
                deleted.push( slug );
            }
        } );
        Object.keys( initial ).forEach( function ( key ) {
            if ( 0 !== key.indexOf( NEW_KEY ) ) { return; }
            var slug = key.slice( NEW_KEY.length );
            if ( '' !== slug && ! seenNew[ slug ] && unlistedHasRules( parseJson( initial[ key ] ) ) ) {
                deleted.push( slug );
            }
        } );
        return { tab: tab, changed: changed, deleted: deleted, added: added };
    }

    // v1.12.0：「新增一個不在側欄上的頁面規則」收的頁面寫法（跟 PHP YSPermissionController::unlisted_page_slug() 同一套；存檔時伺服器再檢查一次）。
    // 收不了回空字串。
    var NOT_A_PAGE_FILES = [ 'admin.php', 'admin-ajax.php', 'admin-post.php' ];
    function unlistedPageSlug( raw ) {
        var s = trimStr( String( raw || '' ).replace( /&amp;/g, '&' ) );
        s = s.replace( /^https?:\/\/[^\/?#]*/i, '' ).replace( /#[\s\S]*$/, '' );
        var m = s.match( /^(?:[^?]*\/)?wp-admin\/+([\s\S]*)$/i );
        if ( m ) { s = m[1]; }
        s = s.replace( /^(?:\.\/|\/)+/, '' );
        m = s.match( /^admin\.php\?page=([^&]+)$/i );
        if ( m ) {
            try { s = decodeURIComponent( m[1] ); } catch ( e ) { return ''; }
        }
        if ( /^[a-z0-9_\-]+\.php$/i.test( s ) ) {
            s = s.toLowerCase();
            return NOT_A_PAGE_FILES.indexOf( s ) >= 0 ? '' : s;
        }
        m = s.match( /^(edit|post-new)\.php\?post_type=([a-z0-9_\-]+)$/i );
        if ( m ) {
            var type = m[2].toLowerCase();
            return m[1].toLowerCase() + '.php' + ( 'post' === type ? '' : '?post_type=' + type );
        }
        m = s.match( /^edit-tags\.php\?taxonomy=([a-z0-9_\-]+)(?:&post_type=([a-z0-9_\-]+))?$/i );
        if ( m ) {
            var postType = ( m[2] || '' ).toLowerCase();
            return 'edit-tags.php?taxonomy=' + m[1].toLowerCase() + ( '' !== postType && 'post' !== postType ? '&post_type=' + postType : '' );
        }
        if ( s.length <= 200 && /^[A-Za-z0-9_\-][A-Za-z0-9_\-.\/]*$/.test( s ) && s.indexOf( '..' ) < 0 && '/' !== s.slice( -1 ) ) {
            return s;
        }
        return '';
    }

    // v1.12.0：表格或「不在側欄上的頁面規則」那一區已經有這一頁（&amp; 當成 &）。
    function findPageRow( slug ) {
        var norm = function ( v ) { return String( v || '' ).replace( /&amp;/g, '&' ); };
        var want = norm( slug );
        var rows = document.querySelectorAll( '#ys-ec-permission-rows tr[data-slug], #ys-ec-unlisted-rows tr[data-slug]' );
        for ( var i = 0; i < rows.length; i++ ) {
            if ( norm( rows[ i ].getAttribute( 'data-slug' ) ) === want ) { return rows[ i ]; }
        }
        return null;
    }

    // v1.12.0：本外掛自己的頁面（跟 PHP YSMenuRouter::is_own_page() 同一套；新增欄位已經把 admin.php?page= 換成代稱）。
    // 「誰看得到」對它不作用，跟主表格、候選列一樣只給角色面板。
    function isOwnPage( slug ) {
        slug = String( slug || '' );
        return 'ys-admin-menu' === slug || 0 === slug.indexOf( 'ys-admin-menu-' );
    }

    // v1.12.0：只有角色的面板（跟 PHP YSPermissionAdmin::role_picker_html() 同一套；JS 新增的本外掛頁面用）。
    function rolePickerHtml( roles ) {
        var picked = roles || [];
        var opts = Array.isArray( cfg.roles ) && cfg.roles.length ? cfg.roles : [ [ 'administrator', '管理員' ], [ 'editor', '編輯' ] ];
        var labels = [];
        var boxes = opts.map( function ( o ) {
            var key = String( o[0] );
            var on = picked.indexOf( key ) >= 0;
            if ( on ) { labels.push( o[1] ); }
            return '<label><input type="checkbox" class="ys-ec-role-cb" data-role="' + escHtml( key ) + '"' + ( on ? ' checked' : '' ) + '> ' + escHtml( o[1] ) + '</label>';
        } ).join( '' );
        return '<details class="ys-ec-roles"><summary class="ys-ec-roles__sum" title="沒有勾選＝不限角色">' + escHtml( roleSummary( labels ) ) + '</summary>'
            + '<div class="ys-ec-roles__panel">' + boxes + '</div></details>';
    }

    // v1.12.0：自己新增的頁面一列（存成頂層、沒有上層；跟候選列同一套控制項，另有 × 拿掉）。
    function buildUnlistedRow( slug ) {
        var row = document.createElement( 'tr' );
        row.setAttribute( 'data-unlisted-new', '1' );
        row.setAttribute( 'data-unlisted-typed', '1' );
        row.setAttribute( 'data-slug', slug );
        row.setAttribute( 'data-unlisted-level', 'top' );
        row.setAttribute( 'data-unlisted-parent', '' );
        row.innerHTML = '<td><div class="menu-line"><code>' + escHtml( slug ) + '</code><span class="level-badge">頂層</span>'
            + '<span class="ys-ec-preview-badges" aria-live="polite"></span></div>'
            + '<p class="description">' + escHtml( '你新增的頁面（還沒儲存）。設定「誰看得到」或「隱藏」後按「儲存設定」；兩個都沒設定的不會存。' ) + '</p></td>'
            + '<td><div class="role-cb-group">' + ( isOwnPage( slug ) ? rolePickerHtml( [] ) : accessPickerHtml( [], null, false ) ) + '</div></td>'
            + '<td class="ys-ec-hide-cb"><input type="checkbox" class="ys-ec-hide-checkbox" title="勾選後這一頁對管理員以外的帳號隱藏（直接開網址也擋）"></td>'
            + '<td class="ys-ec-row-actions"><button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-unlisted-remove" title="移除這個頁面的規則（按「儲存設定」後生效）">×</button></td>';
        return row;
    }

    // ── 建立 payload ──
    function readRowItem( row ) {
        var who     = readAccess( row );
        var colorEl = row.querySelector( '.ys-ec-color-picker' );
        var titleEl = row.querySelector( '.ys-ec-title-override' );
        var hideCb  = row.querySelector( '.ys-ec-hide-checkbox' );
        var selfCb  = row.querySelector( '.ys-ec-self-only' );
        var existingSelfUid = parseInt( row.getAttribute( 'data-self-uid' ) || '0', 10 ) || 0;
        var selfOnlyUid = ( selfCb && selfCb.checked ) ? ( existingSelfUid || ( cfg.currentUserId | 0 ) ) : 0;
        var iconEl = row.querySelector( '.ys-ec-icon-input' );
        var newTabCb = row.querySelector( '.ys-ec-newtab' );
        var moveEl = row.querySelector( '.ys-ec-display-parent' );
        var item = {
            slug:           row.getAttribute( 'data-custom' ) === '1' ? customMenuKey( ( row.querySelector( '.ys-ec-custom-url' ) || {} ).value ) : row.getAttribute( 'data-slug' ),
            // v1.13.0：全部選單分頁的頂層列：順序欄是主選單的順序（另外送，top_order），這裡是它在整份清單裡的順序值。
            order:          parseInt( row.getAttribute( 'data-list-order' ) || ( row.querySelector( '.ys-ec-order-input' ) || {} ).value || '0', 10 ) || 0,
            roles:          who.roles,
            color:          colorEl ? colorEl.value : null,
            title_override: titleEl ? titleEl.value : '',
            level:          row.getAttribute( 'data-level' ) || 'top',
            parent_slug:    row.getAttribute( 'data-parent' ) || null,
            hide:           hideCb ? !! hideCb.checked : false,
            self_only_uid:  selfOnlyUid,
            promote_to_top: false
        };
        // v1.13.0：還沒排過順序的子選單，這一組沒動過就不送順序值（ys-admin-menu-top-order.js 動到那一組時會拿掉這個標記）。
        if ( topOrder && row.hasAttribute( 'data-unordered' ) ) {
            delete item.order;
        }
        if ( iconEl ) {
            item.icon = iconEl.value.replace( /^\s+|\s+$/g, '' );
        }
        // v1.7.0：逐項目權限（只在舊欄位表達不了時才有）、開新分頁、換到別的上層顯示。
        if ( who.access ) {
            item.access = who.access;
            // v1.12.0：上層列勾了「底下的子選單也照這個設定」（伺服器只留在有「誰看得到」的頂層列）。
            if ( who.cascade ) {
                item.access_cascade = true;
            }
            // v1.12.0：帶參數的連結列勾了「也擋帶這些參數的網址」（伺服器只留在寫法符合、「誰看得到」是 block 的列）。
            if ( who.urlMatch ) {
                item.url_match = 'subset';
            }
        }
        // v1.12.0：移轉來的限制（access_also）以伺服器已存的為準，不送；按了某一條的「移除」才送 remove_access_also_ids
        // （存檔後只拿掉那幾條）；舊的整塊「移除」送 remove_access_also（拿掉這一頁全部的）。
        if ( accessAlsoRemoved( row ) ) {
            item.remove_access_also = true;
        } else {
            var removedIds = accessAlsoRemovedIds( row );
            if ( removedIds.length ) {
                item.remove_access_also_ids = removedIds;
            }
        }
        if ( newTabCb && newTabCb.checked ) {
            item.target = '_blank';
        }
        if ( moveEl && moveEl.value ) {
            item.display_parent = moveEl.value;
        }
        if ( row.ysRules === rowRules( item ) ) {
            item.rules_same = true;
        }
        return item;
    }

    // v1.14.0：一列的規則：角色、「誰看得到」、隱藏。帶著代稱：自訂連結改了網址就是另一個選單，不算沒動過。
    function rowRules( item ) {
        return JSON.stringify( [ item.slug, item.roles, item.access || null, !! item.access_cascade, item.url_match || '', item.hide ] );
    }
    function rowsWithRules( tbody ) {
        return Array.prototype.map.call( tbody.querySelectorAll( 'tr[data-slug], tr[data-copy-key]' ), function ( row ) {
            return { row: row, rules: rowRules( readRowItem( row ) ) };
        } );
    }

    function trimStr( s ) {
        return String( s == null ? '' : s ).replace( /^\s+|\s+$/g, '' );
    }

    // v1.7.0：自訂連結的網址（跟 PHP YSMenuRouter::sanitize_custom_url() 同一套：http(s) 網址，或 wp-admin 底下的 .php 頁面）。
    // http(s) 網址也不收 ^ ` { } [ ]：伺服器端 esc_url_raw() 會拿掉或編碼它們，存下的網址就跟這一列對不上。
    var CUSTOM_URL_RE = /^(https?:\/\/[^\s'"<>\\\/?#^`{}\[\]]+[^\s'"<>\\^`{}\[\]]*|[a-z0-9_\-]+\.php(\?[^\s'"<>\\#]*)?(#[^\s'"<>\\]*)?)$/i;

    // v1.7.0：自訂連結的選單代稱（跟 PHP YSMenuRouter::custom_menu_key() 一樣）：http(s) 網址照原樣，wp-admin 底下的頁面前面加 ./
    // （跟複製項一樣，這一列的規則只管這個連結，不會套到原本那一頁）。
    function customMenuKey( url ) {
        url = trimStr( url );
        if ( '' === url ) { return ''; }
        return /^https?:\/\//i.test( url ) ? url : './' + url;
    }

    // v1.7.0：自訂連結列：名稱與網址都要填、網址格式要對、不能跟主選單上已有的項目（或另一個自訂連結）重複；
    // 有問題回傳 { row, dup }（不送出）。
    function invalidCustomRow( tbody ) {
        var taken = {};
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-slug]' ), function ( r ) {
            if ( r.getAttribute( 'data-custom' ) !== '1' && r.getAttribute( 'data-slug' ) ) {
                taken[ r.getAttribute( 'data-slug' ) ] = true;
            }
        } );
        var rows = tbody.querySelectorAll( 'tr[data-custom="1"]' );
        for ( var i = 0; i < rows.length; i++ ) {
            var title = trimStr( ( rows[ i ].querySelector( '.ys-ec-custom-title' ) || {} ).value );
            var url   = trimStr( ( rows[ i ].querySelector( '.ys-ec-custom-url' ) || {} ).value );
            if ( '' === title || ! CUSTOM_URL_RE.test( url ) ) {
                return { row: rows[ i ], dup: false };
            }
            var key = customMenuKey( url );
            if ( taken[ url ] || taken[ key ] ) {
                return { row: rows[ i ], dup: true };
            }
            taken[ key ] = true;
        }
        return null;
    }

    // 頁面載入（或上次儲存）時列出的自訂連結網址（伺服器據此分辨「刪掉的」與「這個帳號看不到、沒列出來的」）。
    function customRowUrls( tbody ) {
        return Array.prototype.map.call( tbody.querySelectorAll( 'tr[data-custom="1"]' ), function ( row ) {
            return row.getAttribute( 'data-custom-url' ) || '';
        } ).filter( function ( u ) { return '' !== u; } );
    }

    function buildWpNativePayload( tbody, renderedSlugs, renderedCustom, renderedSelf ) {
        var items = [];
        var custom = [];
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr' ), function ( row ) {
            if ( row.getAttribute( 'data-separator' ) === '1' ) {
                var sepTitleInput = row.querySelector( '.ys-ec-separator-title' );
                items.push( {
                    separator: true,
                    title:     sepTitleInput ? sepTitleInput.value : '',
                    order:     parseInt( ( row.querySelector( '.ys-ec-order-input' ) || {} ).value || '0', 10 ) || 0
                } );
                return;
            }
            if ( row.getAttribute( 'data-custom' ) === '1' ) {
                var item = readRowItem( row );
                custom.push( {
                    url:   trimStr( ( row.querySelector( '.ys-ec-custom-url' ) || {} ).value ),
                    title: trimStr( ( row.querySelector( '.ys-ec-custom-title' ) || {} ).value )
                } );
                item.title_override = '';
                items.push( item );
                return;
            }
            if ( ! row.getAttribute( 'data-slug' ) ) {
                return;
            }
            var rowItem = readRowItem( row );
            // v1.12.6：位置是在「全部選單」分頁指定的列：這一頁沒動過就送回存下的順序值（伺服器保留指定的位置）；
            // 拖過、改過數字的照表上的數字，標 moved。
            if ( row.hasAttribute( 'data-kept-order' ) ) {
                if ( row.hasAttribute( 'data-ys-placed' ) ) {
                    rowItem.moved = true;
                } else {
                    rowItem.order = parseInt( row.getAttribute( 'data-kept-order' ), 10 ) || 0;
                }
            }
            // v1.14.0：還沒有自己位置的列（data-loose）：這一頁沒動過順序就照樣沒有位置。
            var orderInput = row.querySelector( '.ys-ec-order-input' );
            if ( row.hasAttribute( 'data-loose' ) && orderInput && orderInput.value === orderInput.defaultValue ) {
                rowItem.unplaced = true;
            }
            items.push( rowItem );
        } );
        var copies = collectCopies( 'wp_native' );
        var newItems = document.getElementById( 'ys-ec-new-items-visibility' );
        var renameTitles = document.getElementById( 'ys-ec-rename-page-titles' );
        return {
            // v1.11.2：「僅限本人」欄顯示的是側欄實際生效的值（兩個分頁一樣）；連同載入時顯示的值一起送，伺服器據此判斷哪些是這次改的。
            wp_native:    { items: items, rendered_slugs: renderedSlugs, self_only_basis: 'effective', self_only_shown: renderedSelf || {} },
            top_copies:   { items: copies, rendered: copies },
            // v1.7.0：自訂連結（只動頁面載入時列出的）與主選單分頁的預設行為。
            custom_items: { items: custom, rendered: renderedCustom || [] },
            defaults:     {
                new_items_visibility: newItems ? newItems.value : 'show',
                rename_page_titles:   renameTitles ? !! renameTitles.checked : false
            }
        };
    }

    // v1.13.0：這一頁拖過、改過數字的子選單與子選單標題（YSAdminMenuTopOrder 標的）：有些子選單沒列在這一頁上時，伺服器才分得出動的是哪一個。
    function withMoved( row, item ) {
        if ( row.hasAttribute( 'data-sub-moved' ) ) {
            item.moved = true;
        }
        return item;
    }

    function buildYsCartPayload( tbody, renderedSlugs, renderedTopKeys, renderedCopies, renderedSelf ) {
        var ysItems = [];
        var topCopies = [];
        var topRows = [];

        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr' ), function ( row ) {
            // v1.13.0：分組標籤跟主選單分頁同一份（top_order），不放進全部選單的清單。
            if ( topOrder && row.getAttribute( 'data-separator' ) === '1' && row.getAttribute( 'data-subhead' ) !== '1' ) {
                return;
            }
            // 分隔列 → ys_cart.items。
            if ( row.getAttribute( 'data-separator' ) === '1' ) {
                var sepTitleInput = row.querySelector( '.ys-ec-separator-title' );
                var sep = {
                    separator: true,
                    title:     sepTitleInput ? sepTitleInput.value : '',
                    order:     parseInt( ( row.querySelector( '.ys-ec-order-input' ) || {} ).value || '0', 10 ) || 0
                };
                // v1.7.0：子選單標題：記下它夾在哪個上層的子選單之間（依目前位置判斷）。
                if ( row.getAttribute( 'data-subhead' ) === '1' ) {
                    sep.subhead = true;
                    sep.parent_slug = topOrder ? ( row.getAttribute( 'data-parent' ) || '' ) : subheadParent( row );
                }
                ysItems.push( withMoved( row, sep ) );
                return;
            }
            // 父選單預設頁列：只提供複製，不是可管理的選單列。
            if ( row.getAttribute( 'data-self-row' ) === '1' ) {
                return;
            }
            var isCopy = row.getAttribute( 'data-copy' ) === '1';
            var isPromoted = row.getAttribute( 'data-promoted' ) === '1';

            if ( isCopy ) {
                topCopies.push( {
                    slug:        row.getAttribute( 'data-copy-slug' ) || '',
                    parent_slug: row.getAttribute( 'data-copy-parent' ) || ''
                } );
                topRows.push( topRowSettings( row, renderedTopKeys ) );
                return;
            }
            if ( isPromoted ) {
                // 已移到主選單：以子選單身分寫回 ys_cart.items（promote_to_top），位置／圖示寫回 top_rows。
                var item = readRowItem( row );
                item.level = 'sub';
                item.promote_to_top = true;
                ysItems.push( item );
                topRows.push( topRowSettings( row, renderedTopKeys ) );
                return;
            }
            // 一般頂層／子選單列。
            if ( row.getAttribute( 'data-slug' ) ) {
                ysItems.push( withMoved( row, readRowItem( row ) ) );
            }
        } );

        return {
            ys_cart:    { items: ysItems, rendered_slugs: renderedSlugs, self_only_basis: 'effective', self_only_shown: renderedSelf || {} },
            top_copies: { items: topCopies, rendered: renderedCopies || [] },
            top_rows:   { items: topRows, rendered: renderedTopKeys, self_only_basis: 'effective', self_only_shown: renderedSelf || {} }
        };
    }

    // 一個頂層複製／提升列的設定（寫回 wp_native.items 的 ./ 或原生代稱列）。
    // v1.11.2：位置（after）只在這一列親手放過（拖動過、剛插進來，markPlaced()），或是載入（上次儲存）時還沒有這一列時才送；
    // 沒動就不送，伺服器保留原本的位置。
    function topRowSettings( row, renderedTopKeys ) {
        var item = readRowItem( row );
        var key = row.getAttribute( 'data-copy-key' ) || '';
        var out = {
            slug:           key,
            title_override: item.title_override,
            icon:           item.icon || '',
            roles:          item.roles,
            hide:           item.hide,
            self_only_uid:  item.self_only_uid
        };
        if ( row.hasAttribute( 'data-ys-placed' ) || ! renderedTopKeys || -1 === renderedTopKeys.indexOf( key ) ) {
            out.after = computeAfter( row );
        }
        if ( item.access ) {
            out.access = item.access;
        }
        // v1.12.0：已移到主選單的帶參數連結勾了「也擋帶這些參數的網址」：跟 access 一樣兩邊都寫（主選單分頁那一列才不會在這裡存檔時被洗掉）。
        if ( item.url_match ) {
            out.url_match = item.url_match;
        }
        if ( item.target ) {
            out.target = item.target;
        }
        // v1.14.0：剛移到主選單的列，主選單分頁還沒有它：規則兩邊都要寫，不算沒動過。
        if ( item.rules_same && renderedTopKeys && -1 !== renderedTopKeys.indexOf( key ) ) {
            out.rules_same = true;
        }
        // v1.12.0：複製項自己的列按了「移除」移轉來的限制（已移到主選單的列另外由子選單列送）。
        if ( item.remove_access_also ) {
            out.remove_access_also = true;
        } else if ( item.remove_access_also_ids ) {
            out.remove_access_also_ids = item.remove_access_also_ids;
        }
        return out;
    }

    // v1.7.0：子選單標題夾在哪個上層的子選單之間：下一列是子選單＝它的上層；不然看上一列（子選單＝它的上層，頂層＝它自己）。
    function subheadParent( row ) {
        var real = function ( r ) {
            return r && r.getAttribute( 'data-separator' ) !== '1' && r.getAttribute( 'data-copy' ) !== '1' && r.getAttribute( 'data-promoted' ) !== '1';
        };
        var next = row.nextElementSibling;
        while ( next && ! real( next ) ) { next = next.nextElementSibling; }
        if ( next && ( next.getAttribute( 'data-level' ) === 'sub' || next.getAttribute( 'data-self-row' ) === '1' ) ) {
            return next.getAttribute( 'data-parent' ) || '';
        }
        var prev = row.previousElementSibling;
        while ( prev && ! real( prev ) ) { prev = prev.previousElementSibling; }
        if ( ! prev ) {
            return '';
        }
        if ( prev.getAttribute( 'data-level' ) === 'top' ) {
            return prev.getAttribute( 'data-slug' ) || '';
        }
        return prev.getAttribute( 'data-parent' ) || '';
    }

    // 這個頂層列前面最靠近的「頂層錨點」代稱（真實頂層 data-slug，或另一個複製／提升列的 data-copy-key）；
    // 沒有就回空字串＝排在最前面。據此存 after，重新載入與側欄順序一致。
    function computeAfter( row ) {
        if ( topOrder ) {
            return topOrder.after( row );
        }
        var prev = row.previousElementSibling;
        while ( prev ) {
            if ( prev.getAttribute( 'data-separator' ) !== '1' && prev.getAttribute( 'data-self-row' ) !== '1' ) {
                if ( prev.getAttribute( 'data-copy' ) === '1' || prev.getAttribute( 'data-promoted' ) === '1' ) {
                    return prev.getAttribute( 'data-copy-key' ) || '';
                }
                if ( prev.getAttribute( 'data-level' ) === 'top' && prev.getAttribute( 'data-slug' ) ) {
                    return prev.getAttribute( 'data-slug' );
                }
                // 子選單列：沿用它的父選單作為錨點。
                if ( prev.getAttribute( 'data-level' ) === 'sub' && prev.getAttribute( 'data-parent' ) ) {
                    return prev.getAttribute( 'data-parent' );
                }
            }
            prev = prev.previousElementSibling;
        }
        return '';
    }

    // ═════════════════════════════════════════════
    // 匯出 / 匯入設定
    // ═════════════════════════════════════════════
    function exportConfig( statusEl ) {
        setStatus( statusEl, '匯出中…', '#6b7280' );
        fetch( cfg.restUrl + '/export', {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': cfg.nonce, 'Accept': 'application/json' }
        } )
            .then( function ( r ) { return r.json(); } )
            .then( function ( bundle ) {
                if ( ! bundle || bundle._type !== 'ys-admin-menu-export' ) {
                    throw new Error( '伺服器回應格式不符' );
                }
                var blob = new Blob( [ JSON.stringify( bundle, null, 2 ) ], { type: 'application/json' } );
                var url  = URL.createObjectURL( blob );
                var a    = document.createElement( 'a' );
                var stamp = new Date().toISOString().slice( 0, 10 ).replace( /-/g, '' );
                a.href = url;
                a.download = 'ys-admin-menu-settings-' + stamp + '.json';
                document.body.appendChild( a );
                a.click();
                document.body.removeChild( a );
                setTimeout( function () { URL.revokeObjectURL( url ); }, 1000 );
                setStatus( statusEl, '已匯出 ✓', '#16a34a', 3000 );
            } )
            .catch( function ( err ) {
                setStatus( statusEl, '匯出失敗：' + err.message, '#dc2626' );
            } );
    }

    function importConfig( file, statusEl ) {
        var reader = new FileReader();
        reader.onload = function () {
            var parsed;
            try {
                parsed = JSON.parse( String( reader.result ) );
            } catch ( e ) {
                setStatus( statusEl, '匯入失敗：檔案不是有效的 JSON', '#dc2626' );
                return;
            }
            if ( ! parsed || typeof parsed !== 'object' || parsed._type !== 'ys-admin-menu-export' ) {
                setStatus( statusEl, '匯入失敗：這不是本外掛的設定匯出檔', '#dc2626' );
                return;
            }
            // v1.12.2：有還沒存的修改時先講明：匯入成功後重新載入，那些修改不會保留。
            var discardNote = isDirty ? '\n目前有尚未儲存的變更：未存的修改會一併捨棄。' : '';
            if ( ! window.confirm( '匯入將以此檔案的內容「覆蓋」目前全部的選單、權限與樣式設定，確定要繼續嗎？\n（建議先按「匯出設定」備份目前設定）' + discardNote ) ) {
                return;
            }
            setStatus( statusEl, '匯入中…', '#6b7280' );
            fetch( cfg.restUrl + '/import', {
                method:      'POST',
                credentials: 'same-origin',
                headers: {
                    'X-WP-Nonce':   cfg.nonce,
                    'Content-Type': 'application/json',
                    'Accept':       'application/json'
                },
                body: JSON.stringify( parsed )
            } )
                .then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, data: d }; } ); } )
                .then( function ( res ) {
                    if ( res.ok && res.data && res.data.success ) {
                        // v1.12.2：伺服器已經寫入、接著重新載入：畫面上還沒存的修改已經捨棄（確認時講過），重新載入時不再跳離開提醒；
                        // 也免得按「留下」後再按「儲存設定」，用匯入前的表格蓋掉剛匯入的設定。
                        markClean();
                        // v1.7.0：設定裡指到這個站上沒有的帳號時，先提示再重新載入。
                        if ( Array.isArray( res.data.warnings ) && res.data.warnings.length ) {
                            window.alert( '已匯入，但請注意：\n' + res.data.warnings.join( '\n' ) );
                        }
                        setStatus( statusEl, '已匯入 ✓ 重新載入中…', '#16a34a' );
                        setTimeout( function () { window.location.reload(); }, 800 );
                    } else {
                        var msg = ( res.data && ( res.data.error || res.data.message ) ) || '未知錯誤';
                        setStatus( statusEl, '匯入失敗：' + msg, '#dc2626' );
                        // v1.13.0：已經換掉一部分：畫面上的表格是舊的，重新載入才不會又存回去。
                        if ( res.data && res.data.reload ) {
                            markClean();
                            window.alert( '匯入失敗：' + msg );
                            window.location.reload();
                        }
                    }
                } )
                .catch( function ( err ) {
                    setStatus( statusEl, '匯入失敗：' + err.message, '#dc2626' );
                } );
        };
        reader.onerror = function () {
            setStatus( statusEl, '匯入失敗：無法讀取檔案', '#dc2626' );
        };
        reader.readAsText( file );
    }

    // ─────────────────────────────────────────────
    // v1.3.2：SortableJS — 單一主列表拖拉排序。複製／已移到主選單的列是主列表裡的頂層列，
    // 和一般列一起拖拉；放到哪個頂層選單後面，儲存時以 after 記錄，重新載入與側欄順序一致。
    // ─────────────────────────────────────────────
    function setupSortable( tbody, tab ) {
        if ( typeof window.Sortable === 'undefined' ) {
            console.warn( '[ys-ec-permission] SortableJS not loaded' );
            return;
        }
        window.Sortable.create( tbody, {
            handle: '.ys-ec-drag-handle',
            draggable: 'tr',
            animation: 150,
            ghostClass: 'sortable-ghost',
            onEnd: function ( evt ) {
                if ( ! evt || ! evt.item || evt.oldIndex === evt.newIndex ) {
                    return; // 拖起來又放回原處：什麼都沒變，數字也不重編。
                }
                markDirty();
                if ( topOrder && 'wp_native' !== tab ) {
                    // v1.13.0：全部選單分頁：底下的子選單跟著頂層走，頂層的位置另外送（top_order）。
                    // 這次不在側欄上的複製項沒有位置可以比，照舊記它接在誰後面。
                    topOrder.dropped( evt.item );
                    if ( ! evt.item.hasAttribute( 'data-top' ) && evt.item.hasAttribute( 'data-copy-key' ) ) {
                        markPlaced( evt.item );
                    }
                    return;
                }
                markPlaced( evt.item );
                reassignOrder( tbody );
                if ( topOrder ) {
                    topOrder.moved( evt.item );
                }
            }
        } );
    }

    // ── 複製／移到主選單／移回原位（當下在主列表動作，不重新載入、不換分頁） ──

    // 複製到主選單：原子選單保留，主列表插入一列頂層複製列（原父選單那組之後）。
    function copyRowFromSource( tbody, source ) {
        var key = source.getAttribute( 'data-copy-key' ) || '';
        if ( '' === key ) {
            return false;
        }
        if ( findTopRowByKey( tbody, key ) ) {
            flashRow( findTopRowByKey( tbody, key ) );
            syncCopyButtons();
            return false;
        }
        var parent = source.getAttribute( 'data-copy-parent' ) || source.getAttribute( 'data-parent' ) || '';
        var tr = buildTopRow( 'copy', {
            key:          key,
            copySlug:     source.getAttribute( 'data-copy-slug' ) || source.getAttribute( 'data-slug' ) || '',
            copyParent:   parent,
            parent:       parent,
            parentTitle:  source.getAttribute( 'data-parent-title' ) || parent,
            title:        rowTitle( source ),
            titleOverride: '',
            icon:         '',
            defaultIcon:  '',
            roles:        [],
            hide:         false,
            selfUid:      0,
            newTab:       false
        } );
        insertAfterGroup( tbody, parent, tr );
        if ( topOrder ) { topOrder.added( tr ); }
        markPlaced( tr ); // v1.11.2：剛插進來的列，存檔時送它的位置。
        renderIconPreview( tr.querySelector( '.ys-ec-icon-field' ) );
        flashRow( tr );
        syncCopyButtons();
        return true;
    }

    // 移到主選單：子選單列換成主列表裡的頂層列（原位置移除）。
    function moveRowToTop( tbody, sub ) {
        var promoteKey = sub.getAttribute( 'data-promote-key' ) || '';
        if ( '' === promoteKey ) {
            return false;
        }
        var parent = sub.getAttribute( 'data-parent' ) || '';
        var tr = buildTopRow( 'promoted', {
            key:          promoteKey,
            subSlug:      sub.getAttribute( 'data-slug' ) || '',
            parent:       parent,
            parentTitle:  sub.getAttribute( 'data-parent-title' ) || parent,
            title:        rowTitle( sub ),
            titleOverride: ( sub.querySelector( '.ys-ec-title-override' ) || {} ).value || '',
            icon:         '',
            defaultIcon:  '',
            roles:        checkedRoles( sub ),
            panelHtml:    panelHtmlOf( sub ), // v1.7.0：「誰看得到」面板原樣帶過去。
            newTab:       !! ( sub.querySelector( '.ys-ec-newtab' ) || {} ).checked,
            hide:         !! ( sub.querySelector( '.ys-ec-hide-checkbox' ) || {} ).checked,
            selfUid:      ( sub.querySelector( '.ys-ec-self-only' ) || {} ).checked ? ( parseInt( sub.getAttribute( 'data-self-uid' ) || '0', 10 ) || ( cfg.currentUserId | 0 ) ) : 0
        } );
        tr.ysRules = sub.ysRules; // v1.14.0：換了一列，規則還是原本那一份。
        insertAfterGroup( tbody, parent, tr );
        markPlaced( tr ); // v1.11.2：剛插進來的列，存檔時送它的位置。
        sub.parentNode.removeChild( sub );
        if ( topOrder ) { topOrder.added( tr ); }
        renderIconPreview( tr.querySelector( '.ys-ec-icon-field' ) );
        flashRow( tr );
        syncCopyButtons();
        return true;
    }

    // 移回原位：已移到主選單的頂層列換回子選單列，放回原父選單那組。
    function moveRowBackToSub( tbody, top ) {
        var parent = top.getAttribute( 'data-parent' ) || '';
        var slug   = top.getAttribute( 'data-slug' ) || '';
        var named  = ( top.querySelector( '.ys-ec-title-override' ) || {} ).value || '';
        var was    = top.querySelector( '.ys-ec-original-name' ); // v1.14.0：建議的名稱只給主選單，移回去就是原名。
        var tr = buildSubRow( {
            slug:         slug,
            parent:       parent,
            parentTitle:  top.getAttribute( 'data-parent-title' ) || parent,
            title:        '' === named && was ? was.getAttribute( 'data-name' ) : rowTitle( top ),
            titleOverride: named,
            roles:        checkedRoles( top ),
            panelHtml:    panelHtmlOf( top ),
            newTab:       !! ( top.querySelector( '.ys-ec-newtab' ) || {} ).checked,
            hide:         !! ( top.querySelector( '.ys-ec-hide-checkbox' ) || {} ).checked,
            selfUid:      ( top.querySelector( '.ys-ec-self-only' ) || {} ).checked ? ( parseInt( top.getAttribute( 'data-self-uid' ) || '0', 10 ) || ( cfg.currentUserId | 0 ) ) : 0,
            copyKey:      copyKeyFromPromote( top.getAttribute( 'data-copy-key' ) || '' ),
            promoteKey:   top.getAttribute( 'data-copy-key' ) || '',
            order:        0
        } );
        tr.ysRules = top.ysRules; // v1.14.0
        insertAfterGroup( tbody, parent, tr );
        top.parentNode.removeChild( top );
        if ( topOrder ) { topOrder.added( tr ); }
        flashRow( tr );
        syncCopyButtons();
        return true;
    }

    // 複製代稱（./…）↔ 提升代稱（原生網址）：移回原位時子選單列的複製鍵＝提升鍵加 ./。
    function copyKeyFromPromote( promoteKey ) {
        if ( '' === promoteKey ) {
            return '';
        }
        return /^[a-z][a-z0-9+.\-]*:\/\//i.test( promoteKey ) ? promoteKey : ( './' + promoteKey );
    }

    function rowTitle( row ) {
        return ( ( row.querySelector( '.menu-line strong' ) || {} ).textContent || '' ).replace( /^\s+|\s+$/g, '' );
    }
    function checkedRoles( row ) {
        return Array.prototype.slice.call( row.querySelectorAll( '.ys-ec-role-cb:checked' ) ).map( function ( c ) { return c.dataset.role; } );
    }

    // v1.7.0：面板裡的文字跳脫。新增的列一律用「誰看得到」面板（accessPickerHtml()，列出站上全部角色；已存但站上已經沒有的
    // 角色也列出並保持勾選，不會因為表上看不到就在儲存時被清掉）。只有角色的面板（本外掛自己的頁面）由 PHP 畫出來；
    // v1.12.0 起「新增一個不在側欄上的頁面規則」加的本外掛頁面也用只有角色的面板（rolePickerHtml()）。
    function escHtml( s ) {
        return String( s ).replace( /[&<>"']/g, function ( ch ) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ ch ];
        } );
    }
    function roleSummary( labels ) {
        if ( ! labels.length ) { return '不限角色'; }
        if ( labels.length <= 2 ) { return labels.join( '、' ); }
        return labels[0] + ' 等 ' + labels.length + ' 個角色';
    }
    // 勾選改變時更新摘要；打開一個面板時收起其他面板。
    document.addEventListener( 'change', function ( e ) {
        var cb = e.target;
        if ( ! cb || ! cb.classList ) { return; }
        // v1.7.0：「誰看得到」面板：模式、角色、也套用到管理員、只藏選單。
        var accessBox = cb.closest && cb.closest( '.ys-ec-access' );
        if ( accessBox && ( cb.classList.contains( 'ys-ec-role-cb' ) || cb.classList.contains( 'ys-ec-access-mode' )
            || cb.classList.contains( 'ys-ec-access-admins' ) || cb.classList.contains( 'ys-ec-access-menu-only' ) || cb.classList.contains( 'ys-ec-access-cascade' )
            || cb.classList.contains( 'ys-ec-access-url-match' ) ) ) {
            accessBox.setAttribute( 'data-touched', '1' );
            updateAccessSummary( accessBox );
            return;
        }
        if ( ! cb.classList.contains( 'ys-ec-role-cb' ) ) { return; }
        var box = cb.closest( '.ys-ec-roles' );
        if ( ! box ) { return; }
        var labels = Array.prototype.slice.call( box.querySelectorAll( '.ys-ec-role-cb:checked' ) ).map( function ( c ) {
            return ( c.parentNode.textContent || '' ).replace( /（角色已不存在）$/, '' ).replace( /^\s+|\s+$/g, '' );
        } );
        var sum = box.querySelector( '.ys-ec-roles__sum' );
        if ( sum ) { sum.textContent = roleSummary( labels ); }
    } );

    // ─────────────────────────────────────────────
    // v1.7.0：「誰看得到」面板（與 PHP access_picker_html() 同一套）
    //   不限／只有／除了 × 角色＋帳號，加上「也套用到管理員」「只藏選單」。存檔時只在舊欄位表達不了時才送 access：
    //   「只有這些角色」（沒有帳號、不含管理員、不是只藏選單）照舊存 roles，1.6.0 也看得懂。
    // ─────────────────────────────────────────────
    var accessSeq = 0;
    // 複製項、自訂連結的面板說明（與 PHP YSPermissionAdmin::LINK_ONLY_NOTE 相同）。
    var LINK_ONLY_NOTE = '這一列只管側欄上的這個連結；直接開網址照那一頁原本的設定。';
    // v1.12.0：「底下的子選單也照這個設定」（.ys-ec-access-cascade）只有 PHP 畫的頂層列面板有（access_picker_html()）；
    // JS 新增的列（複製項、自訂連結）都不能串聯。「也擋帶這些參數的網址」（.ys-ec-access-url-match）也一樣只有 PHP 畫的
    // 帶參數連結列有。

    function parseJson( s ) {
        if ( ! s ) { return null; }
        try { return JSON.parse( s ); } catch ( e ) { return null; }
    }

    function accessState( box ) {
        var modeEl = box.querySelector( '.ys-ec-access-mode:checked' );
        return {
            mode:     modeEl ? modeEl.value : ( box.getAttribute( 'data-mode' ) || 'any' ),
            roles:    Array.prototype.slice.call( box.querySelectorAll( '.ys-ec-role-cb:checked' ) ).map( function ( c ) { return c.dataset.role; } ),
            users:    Array.prototype.slice.call( box.querySelectorAll( '.ys-ec-user-chip' ) ).map( function ( chip ) {
                return { id: parseInt( chip.getAttribute( 'data-uid' ) || '0', 10 ) || 0, name: chip.getAttribute( 'data-name' ) || '' };
            } ).filter( function ( u ) { return u.id > 0; } ),
            admins:   !! ( box.querySelector( '.ys-ec-access-admins' ) || {} ).checked,
            menuOnly: !! ( box.querySelector( '.ys-ec-access-menu-only' ) || {} ).checked,
            cascade:  !! ( box.querySelector( '.ys-ec-access-cascade' ) || {} ).checked,
            urlMatch: !! ( box.querySelector( '.ys-ec-access-url-match' ) || {} ).checked
        };
    }

    // 這一列要存的 roles 與 access（access＝null 表示不寫）。
    function readAccess( row ) {
        var box = row.querySelector( '.ys-ec-roles' );
        if ( ! box ) {
            return { roles: [], access: null };
        }
        if ( ! box.classList.contains( 'ys-ec-access' ) ) {
            return { roles: checkedRoles( row ), access: null }; // 本外掛自己的頁面：只有角色。
        }
        var s = accessState( box );
        // v1.14.0：同一列另外存著的角色限制（面板上那一行說明）：沒動過就一起送回，改過就只剩面板上選的。
        var kept = box.getAttribute( 'data-touched' ) !== '1' ? ( parseJson( box.getAttribute( 'data-roles' ) ) || [] ) : [];
        if ( box.getAttribute( 'data-complex' ) === '1' && box.getAttribute( 'data-touched' ) !== '1' ) {
            var original = parseJson( box.getAttribute( 'data-access' ) );
            if ( original ) {
                return { roles: kept, access: original, cascade: s.cascade, urlMatch: s.urlMatch }; // 複合規則沒動過：原樣送回。
            }
        }
        if ( 'any' === s.mode ) {
            return { roles: [], access: null };
        }
        var ids = s.users.map( function ( u ) { return u.id; } );
        // v1.12.0：勾了「底下的子選單也照這個設定」或「也擋帶這些參數的網址」時照送 access（兩個都讀 access），不折回 roles。
        if ( 'only' === s.mode && s.roles.length && ! kept.length && ! ids.length && ! s.admins && ! s.menuOnly && ! s.cascade && ! s.urlMatch ) {
            return { roles: s.roles, access: null };
        }
        var side = { roles: s.roles, users: ids };
        var none = { roles: [], users: [] };
        return {
            roles:  kept,
            access: {
                v:           1,
                allow:       'only' === s.mode ? side : none,
                deny:        'only' === s.mode ? none : side,
                others:      'only' === s.mode ? 'deny' : 'inherit',
                super_admin: s.admins ? 'apply' : 'exempt',
                scope:       s.menuOnly ? 'menu_only' : 'block'
            },
            cascade:  s.cascade,
            urlMatch: s.urlMatch && ! s.menuOnly // 只藏選單本來就不擋網址：不送。
        };
    }

    function accessSummary( mode, labels, admins, menuOnly, cascade, urlMatch ) {
        if ( 'any' === mode ) {
            return '不限';
        }
        var text;
        if ( ! labels.length ) {
            text = 'only' === mode ? ( admins ? '沒有人' : '只有管理員' ) : '不限';
        } else {
            var list = labels.length <= 2 ? labels.join( '、' ) : labels[0] + ' 等 ' + labels.length + ' 項';
            text = ( 'only' === mode ? '只有 ' : '除了 ' ) + list;
        }
        if ( admins && ! ( 'only' === mode && ! labels.length ) ) {
            text += '（含管理員）';
        }
        if ( menuOnly ) {
            text += '・只藏選單';
        }
        if ( cascade ) {
            text += '・含子選單';
        }
        if ( urlMatch && ! menuOnly ) {
            text += '・也擋帶參數的網址';
        }
        return text;
    }

    function updateAccessSummary( box ) {
        var s = accessState( box );
        var labels = Array.prototype.slice.call( box.querySelectorAll( '.ys-ec-role-cb:checked' ) ).map( function ( c ) {
            return ( c.parentNode.textContent || '' ).replace( /（角色已不存在）$/, '' ).replace( /^\s+|\s+$/g, '' );
        } );
        s.users.forEach( function ( u ) { labels.push( u.name || ( '#' + u.id ) ); } );
        box.setAttribute( 'data-mode', s.mode );
        // v1.12.0：選「不限」時不能勾「底下的子選單也照這個設定」（存檔時 access 是 null，這個勾選也不存）。
        var cascadeCb = box.querySelector( '.ys-ec-access-cascade' );
        if ( cascadeCb ) {
            cascadeCb.disabled = 'any' === s.mode;
        }
        // v1.12.0：選「不限」或勾了「只藏選單」時不能勾「也擋帶這些參數的網址」（存檔時也不送）。
        var urlCb = box.querySelector( '.ys-ec-access-url-match' );
        if ( urlCb ) {
            urlCb.disabled = 'any' === s.mode || s.menuOnly;
        }
        var sum = box.querySelector( '.ys-ec-roles__sum' );
        if ( sum ) {
            sum.textContent = accessSummary( s.mode, labels, s.admins, s.menuOnly, s.cascade && 'any' !== s.mode, s.urlMatch && 'any' !== s.mode );
        }
    }

    // 新面板（JS 新增的列）。access 有帳號時名稱未知，顯示 #ID。
    // linkOnly：複製項、自訂連結（規則只管側欄上的這個連結，直接開網址照那一頁原本的設定），不提供「只藏選單」。
    function accessPickerHtml( roles, access, linkOnly ) {
        var mode = 'any', picked = roles || [], users = [], admins = false, menuOnly = false;
        if ( access ) {
            mode = 'deny' === access.others ? 'only' : 'except';
            var side = 'only' === mode ? access.allow : access.deny;
            picked = ( side && side.roles ) || [];
            users = ( side && side.users ) || [];
            admins = 'apply' === access.super_admin;
            menuOnly = ! linkOnly && 'menu_only' === access.scope;
        } else if ( picked.length ) {
            mode = 'only';
        }
        var opts = Array.isArray( cfg.roles ) && cfg.roles.length ? cfg.roles : [ [ 'administrator', '管理員' ], [ 'editor', '編輯' ] ];
        var known = {};
        var labels = [];
        var boxes = opts.map( function ( o ) {
            var key = String( o[0] ); // 純數字的角色鍵在 JSON 裡可能是數字，存下的是字串。
            known[ key ] = true;
            var on = picked.indexOf( key ) >= 0;
            if ( on ) { labels.push( o[1] ); }
            return '<label><input type="checkbox" class="ys-ec-role-cb" data-role="' + escHtml( key ) + '"' + ( on ? ' checked' : '' ) + '> ' + escHtml( o[1] ) + '</label>';
        } ).join( '' );
        picked.forEach( function ( r ) {
            if ( 'string' !== typeof r || '' === r || known[ r ] ) { return; }
            labels.push( r );
            boxes += '<label class="ys-ec-roles__missing" title="站上已經沒有這個角色；取消勾選後儲存就會移除"><input type="checkbox" class="ys-ec-role-cb" data-role="' + escHtml( r ) + '" checked> ' + escHtml( r + '（角色已不存在）' ) + '</label>';
        } );
        var chips = users.map( function ( id ) {
            labels.push( '#' + ( id | 0 ) );
            return userChipHtml( id | 0, '#' + ( id | 0 ) );
        } ).join( '' );
        var name = 'ys-ec-access-mode-js-' + ( ++accessSeq );
        var modes = [ [ 'any', '不限' ], [ 'only', '只有' ], [ 'except', '除了' ] ].map( function ( m ) {
            return '<label><input type="radio" class="ys-ec-access-mode" name="' + name + '" value="' + m[0] + '"' + ( mode === m[0] ? ' checked' : '' ) + '> ' + m[1] + '</label>';
        } ).join( '' );
        return '<details class="ys-ec-roles ys-ec-access" data-mode="' + mode + '">'
            + '<summary class="ys-ec-roles__sum" title="誰看得到這個選單">' + escHtml( accessSummary( mode, labels, admins, menuOnly ) ) + '</summary>'
            + '<div class="ys-ec-roles__panel">'
            + '<div class="ys-ec-access__modes" role="radiogroup" aria-label="誰看得到">' + modes + '</div>'
            + '<div class="ys-ec-access__roles">' + boxes + '</div>'
            + '<div class="ys-ec-access__users"><span class="ys-ec-access__chips">' + chips + '</span>'
            + '<input type="search" class="ys-ec-access-user-search" placeholder="加帳號：輸入名稱或 email" autocomplete="off" aria-label="加帳號">'
            + '<ul class="ys-ec-access__results" hidden></ul></div>'
            + '<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-admins"' + ( admins ? ' checked' : '' ) + '> 也套用到管理員</label>'
            + ( linkOnly
                ? '<p class="ys-ec-access__note">' + escHtml( LINK_ONLY_NOTE ) + '</p>'
                : '<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-menu-only"' + ( menuOnly ? ' checked' : '' ) + '> 只藏選單（網址照樣進得去）</label>' )
            + '</div></details>';
    }

    function userChipHtml( id, name ) {
        return '<span class="ys-ec-user-chip" data-uid="' + ( id | 0 ) + '" data-name="' + escHtml( name ) + '">' + escHtml( name )
            + '<button type="button" class="ys-ec-user-chip__x" aria-label="' + escHtml( '移除 ' + name ) + '">×</button></span>';
    }

    // 一列的面板（「誰看得到」或角色面板）原樣取出，移到主選單／移回原位、套用到底下的子選單時帶過去。
    function panelHtmlOf( row ) {
        var box = row.querySelector( '.ys-ec-roles' );
        if ( ! box ) {
            return '';
        }
        box.open = false;
        // outerHTML 帶的是 checked「屬性」（頁面載入時的勾選）：畫面上改過、還沒存的勾選先寫回屬性，帶過去的才是現在的設定。
        Array.prototype.forEach.call( box.querySelectorAll( 'input[type="checkbox"], input[type="radio"]' ), function ( input ) {
            if ( input.checked ) {
                input.setAttribute( 'checked', 'checked' );
            } else {
                input.removeAttribute( 'checked' );
            }
        } );
        return box.outerHTML;
    }

    // 複製過來的面板換一組單選鈕 name（跟原本那一列分開）。
    function freshRadioNames( html ) {
        var name = 'ys-ec-access-mode-js-' + ( ++accessSeq );
        return String( html ).replace( /name="ys-ec-access-mode-[^"]*"/g, 'name="' + name + '"' );
    }

    // 「開新分頁」與「顯示在」（JS 新增的列）。
    function rowOptionsHtml( newTab, level ) {
        var html = '<div class="ys-ec-row-options"><label class="ys-ec-newtab-label" title="點這個選單時在新分頁打開">'
            + '<input type="checkbox" class="ys-ec-newtab"' + ( newTab ? ' checked' : '' ) + '> 開新分頁</label>';
        if ( 'sub' === level ) {
            html += '<label class="ys-ec-display-parent-field" title="把這個子選單放到別的頂層選單底下顯示（連結與權限不變）">顯示在 '
                + '<select class="ys-ec-display-parent"><option value="">原本的位置</option></select></label>';
        }
        return html + '</div>';
    }

    // 帳號搜尋（wp/v2/users）。
    function searchUsers( q ) {
        var url = ( cfg.usersUrl || '/wp-json/wp/v2/users' )
            + ( ( cfg.usersUrl || '' ).indexOf( '?' ) >= 0 ? '&' : '?' )
            + 'search=' + encodeURIComponent( q ) + '&context=edit&per_page=10';
        return fetch( url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': cfg.nonce, 'Accept': 'application/json' }
        } ).then( function ( r ) { return r.ok ? r.json() : []; } ).catch( function () { return []; } );
    }

    function userDisplayName( u ) {
        var login = u.slug || u.username || ( 'user-' + ( u.id | 0 ) );
        return u.name && u.name !== login ? u.name + '（' + login + '）' : login;
    }

    function renderUserResults( list, users, onPick ) {
        list.innerHTML = '';
        if ( ! users || ! users.length ) {
            var none = document.createElement( 'li' );
            none.className = 'no-results';
            none.textContent = '找不到符合的帳號';
            list.appendChild( none );
            list.hidden = false;
            return;
        }
        users.forEach( function ( u ) {
            var li = document.createElement( 'li' );
            li.setAttribute( 'role', 'option' );
            li.tabIndex = 0;
            li.textContent = userDisplayName( u ) + ( u.email ? '　' + u.email : '' ) + '　#' + ( u.id | 0 );
            var pick = function () { onPick( { id: u.id | 0, name: userDisplayName( u ) } ); };
            li.addEventListener( 'click', pick );
            li.addEventListener( 'keydown', function ( e ) {
                if ( 'Enter' === e.key ) { e.preventDefault(); pick(); }
            } );
            list.appendChild( li );
        } );
        list.hidden = false;
    }

    // 面板裡的帳號搜尋（每個面板一個計時器）。
    document.addEventListener( 'input', function ( e ) {
        var input = e.target;
        if ( ! input || ! input.classList || ! input.classList.contains( 'ys-ec-access-user-search' ) ) { return; }
        var box = input.closest( '.ys-ec-access' );
        var list = box ? box.querySelector( '.ys-ec-access__results' ) : null;
        if ( ! list ) { return; }
        clearTimeout( input._ysTimer );
        var q = trimStr( input.value );
        if ( q.length < 2 ) {
            list.hidden = true;
            list.innerHTML = '';
            return;
        }
        input._ysTimer = setTimeout( function () {
            searchUsers( q ).then( function ( users ) {
                renderUserResults( list, users, function ( u ) {
                    var chips = box.querySelector( '.ys-ec-access__chips' );
                    if ( chips && ! chips.querySelector( '.ys-ec-user-chip[data-uid="' + u.id + '"]' ) ) {
                        chips.insertAdjacentHTML( 'beforeend', userChipHtml( u.id, u.name ) );
                    }
                    // 選了帳號但還是「不限」時，自動改成「只有」。
                    var any = box.querySelector( '.ys-ec-access-mode[value="any"]' );
                    if ( any && any.checked ) {
                        var only = box.querySelector( '.ys-ec-access-mode[value="only"]' );
                        if ( only ) { only.checked = true; }
                    }
                    input.value = '';
                    list.hidden = true;
                    list.innerHTML = '';
                    box.setAttribute( 'data-touched', '1' );
                    updateAccessSummary( box );
                    markDirty();
                } );
            } );
        }, 300 );
    } );

    // 移除帳號、套用到底下的子選單。
    document.addEventListener( 'click', function ( e ) {
        var x = e.target && e.target.closest && e.target.closest( '.ys-ec-user-chip__x' );
        if ( x ) {
            var box = x.closest( '.ys-ec-access' );
            var chip = x.closest( '.ys-ec-user-chip' );
            if ( chip ) { chip.parentNode.removeChild( chip ); }
            if ( box ) {
                box.setAttribute( 'data-touched', '1' );
                updateAccessSummary( box );
            }
            markDirty();
            return;
        }
        var apply = e.target && e.target.closest && e.target.closest( '.ys-ec-access-apply-children' );
        if ( apply ) {
            applyToChildren( apply.closest( 'tr' ) );
        }
    } );

    // 全部選單分頁：有子選單的頂層列，面板裡加「套用到底下的子選單」。
    function addApplyChildrenButtons( tbody ) {
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-level="top"][data-slug]' ), function ( row ) {
            var box = row.querySelector( '.ys-ec-access .ys-ec-roles__panel' );
            if ( ! box || ! childRows( tbody, row.getAttribute( 'data-slug' ) ).length ) { return; }
            box.insertAdjacentHTML( 'beforeend', '<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost ys-ec-access-apply-children">套用到底下的子選單</button>' );
        } );
    }

    function childRows( tbody, parent ) {
        return Array.prototype.filter.call( tbody.querySelectorAll( 'tr[data-level="sub"]' ), function ( r ) {
            return r.getAttribute( 'data-parent' ) === parent && r.getAttribute( 'data-promoted' ) !== '1' && r.getAttribute( 'data-copy' ) !== '1';
        } );
    }

    function applyToChildren( row ) {
        var tbody = row ? row.closest( 'tbody' ) : null;
        var source = row ? row.querySelector( '.ys-ec-access' ) : null;
        if ( ! tbody || ! source ) { return; }
        var kids = childRows( tbody, row.getAttribute( 'data-slug' ) );
        var html = panelHtmlOf( row ).replace( /<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost ys-ec-access-apply-children">[^<]*<\/button>/, '' )
            // v1.12.0：「底下的子選單也照這個設定」只給頂層列，帶給子選單時拿掉（連同說明）。
            .replace( /<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-cascade"[^>]*>[^<]*<\/label>(?:<p class="ys-ec-access__note">[^<]*<\/p>)?/, '' )
            // v1.12.0：「也擋帶這些參數的網址」列的是那一列自己的參數，不帶過去（子選單自己有的照留，見下面）。
            .replace( /<label class="ys-ec-access__opt"><input type="checkbox" class="ys-ec-access-url-match"[^>]*>[^<]*<\/label>(?:<p class="ys-ec-access__note">[^<]*<\/p>)?/, '' );
        kids.forEach( function ( kid ) {
            var group = kid.querySelector( '.role-cb-group' );
            if ( ! group || ! group.querySelector( '.ys-ec-access' ) ) { return; } // 本外掛自己的頁面只有角色，不套。
            var keep = ownUrlMatchHtml( group );
            group.innerHTML = freshRadioNames( html );
            var box = group.querySelector( '.ys-ec-access' );
            if ( box ) {
                box.setAttribute( 'data-touched', '1' );
                box.removeAttribute( 'data-complex' );
                // v1.12.0：子選單自己的「也擋帶這些參數的網址」放回去（勾選照舊）。
                var panel = box.querySelector( '.ys-ec-roles__panel' );
                if ( keep && panel ) {
                    panel.insertAdjacentHTML( 'beforeend', keep );
                }
                updateAccessSummary( box ); // v1.12.0：摘要照這一列重算（上層的「含子選單」不帶過來；自己的「也擋帶參數的網址」照算）。
            }
            flashRow( kid );
        } );
        source.open = false;
        markDirty();
        setStatus( document.getElementById( 'ys-ec-save-status' ), '已套用到 ' + kids.length + ' 個子選單；按「儲存設定」生效', '#0f766e', 5000 );
    }

    // v1.12.0：移轉來的限制（access_also，其他外掛用 merge_import() 併進來的）：PHP 畫在「誰看得到」面板外面
    // （.ys-ec-access-also 的 data-access-also），「套用到底下的子選單」不會帶走或蓋掉。存檔時伺服器照已存的保留；
    // 按某一條的「移除」之後送 remove_access_also_ids，只拿掉那幾條；舊的整塊「移除」送 remove_access_also，這一頁全部拿掉；存檔才生效。
    // 整列按 × 移除時，這一列的移轉來的限制也一起刪（確認視窗多這一句）。
    var ALSO_DELETE_NOTE = '\n這一列有移轉來的限制（其他外掛併進來的），會一起刪掉。';
    function accessAlsoRemoved( row ) {
        var box = row.querySelector( '.ys-ec-access-also' );
        return !! box && box.getAttribute( 'data-removed' ) === '1';
    }
    // v1.12.0：逐條按了「移除」的那幾條的代號（.ys-ec-access-also-item 的 data-also-id）；整塊移除時不另外送。
    function accessAlsoRemovedIds( row ) {
        var box = row.querySelector( '.ys-ec-access-also' );
        if ( ! box || box.getAttribute( 'data-removed' ) === '1' ) {
            return [];
        }
        return Array.prototype.map.call(
            box.querySelectorAll( '.ys-ec-access-also-item[data-removed="1"]' ),
            function ( item ) { return item.getAttribute( 'data-also-id' ) || ''; }
        ).filter( function ( id ) { return '' !== id; } );
    }
    document.addEventListener( 'click', function ( e ) {
        var btn = e.target && e.target.closest && e.target.closest( '.ys-ec-access-also-remove' );
        var box = btn ? btn.closest( '.ys-ec-access-also' ) : null;
        if ( ! box || box.getAttribute( 'data-removed' ) === '1' ) { return; }
        // v1.12.0：每一條自己的「移除」只標那一條（存檔送 remove_access_also_ids）。
        var item = btn.getAttribute( 'data-also-id' ) ? btn.closest( '.ys-ec-access-also-item' ) : null;
        if ( item ) {
            if ( item.getAttribute( 'data-removed' ) === '1' ) { return; }
            item.setAttribute( 'data-removed', '1' );
            var line = item.querySelector( '.ys-ec-access__note' );
            if ( line ) {
                line.textContent = '這一條已移除（按「儲存設定」生效）：' + line.textContent;
            }
            btn.hidden = true;
            markDirty();
            return;
        }
        // 舊的整塊「移除」（沒有逐條代號的畫面）：照舊拿掉這一頁全部的。
        box.setAttribute( 'data-removed', '1' );
        var note = box.querySelector( '.ys-ec-access__note' );
        if ( note ) {
            note.textContent = '移轉來的限制已移除（按「儲存設定」生效）';
        }
        btn.hidden = true;
        markDirty();
    } );

    // v1.12.0：子選單自己的「也擋帶這些參數的網址」（勾選與說明，照現在的勾選）；沒有回空字串。
    function ownUrlMatchHtml( group ) {
        var cb = group.querySelector( '.ys-ec-access-url-match' );
        var label = cb ? cb.closest( 'label' ) : null;
        if ( ! label ) {
            return '';
        }
        if ( cb.checked ) {
            cb.setAttribute( 'checked', 'checked' );
        } else {
            cb.removeAttribute( 'checked' );
        }
        var note = label.nextElementSibling;
        return label.outerHTML + ( note && note.classList.contains( 'ys-ec-access__note' ) ? note.outerHTML : '' );
    }

    // 「顯示在」下拉選單：第一次打開時才填入全部頂層選單（每一列都放完整清單太大）。
    function fillDisplayParent( e ) {
        var sel = e.target && e.target.closest && e.target.closest( '.ys-ec-display-parent' );
        if ( ! sel || sel.getAttribute( 'data-filled' ) === '1' ) { return; }
        sel.setAttribute( 'data-filled', '1' );
        var row = sel.closest( 'tr' );
        var own = row ? ( row.getAttribute( 'data-slug' ) || '' ) : '';
        var parent = row ? ( row.getAttribute( 'data-parent' ) || '' ) : '';
        var current = sel.value;
        ( Array.isArray( cfg.tops ) ? cfg.tops : [] ).forEach( function ( t ) {
            if ( ! t || t[0] === own || t[0] === parent || t[0] === current ) { return; }
            var opt = document.createElement( 'option' );
            opt.value = t[0];
            opt.textContent = t[1];
            sel.appendChild( opt );
        } );
    }
    document.addEventListener( 'mousedown', fillDisplayParent, true );
    document.addEventListener( 'focusin', fillDisplayParent );
    document.addEventListener( 'keydown', fillDisplayParent, true );

    // 自訂連結列（主選單分頁；與 PHP render_item_row() 的自訂連結列對齊）。
    function buildCustomRow( order ) {
        var html = '<tr data-slug="" data-level="top" data-self-uid="0" data-custom="1" data-custom-url="" data-default-icon="dashicons-admin-links">'
            + '<td class="ys-ec-drag-handle" title="拖拉以排序">&#x205E;&#x205E;</td>'
            + '<td><input type="number" class="ys-ec-order-input" value="' + ( order | 0 ) + '" min="0" max="9999"></td>'
            + '<td><div class="menu-line"><strong>自訂連結</strong> <span class="level-badge level-custom">自訂連結</span>'
                + '<span class="ys-ec-preview-badges" aria-live="polite"></span></div>'
                + '<div class="ys-ec-custom-fields"><input type="text" class="ys-ec-custom-title" value="" placeholder="連結名稱（必填）" aria-label="連結名稱">'
                + '<input type="text" class="ys-ec-custom-url" value="" placeholder="網址：https://… 或 edit.php?post_status=draft" aria-label="連結網址" spellcheck="false"></div>'
                + '<div class="ys-ec-icon-field"><button type="button" class="ys-ec-icon-btn" aria-expanded="false" title="選擇圖示"><span class="ys-ec-icon-preview" aria-hidden="true"></span><span class="screen-reader-text">選擇圖示</span></button>'
                + '<input type="text" class="ys-ec-icon-input" value="" placeholder="圖示：留空用連結圖示（dashicons-… 或圖片網址）" spellcheck="false"></div>'
                + rowOptionsHtml( false, null ) + '</td>'
            + '<td><div class="role-cb-group">' + accessPickerHtml( [], null, true ) + '</div>'
                + '<label class="ys-ec-self-only-label" title="勾選後此選單只有目前登入的帳號看得到（含其他管理員）"><input type="checkbox" class="ys-ec-self-only"> 僅限本人</label></td>'
            + '<td><input type="text" class="ys-ec-color-picker" value="" data-default-color="" placeholder="#0073aa" maxlength="7"></td>'
            + '<td class="ys-ec-hide-cb"><input type="checkbox" class="ys-ec-hide-checkbox" title="對管理員以外的帳號隱藏這個連結（那一頁本身不受影響）"></td>'
            + '<td class="ys-ec-row-actions"><button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-delete-row" title="從清單移除">×</button></td>'
            + '</tr>';
        return parseRow( html );
    }

    // 新增列用的順序值：目前最大的＋10。
    function nextOrder( tbody ) {
        var max = 0;
        Array.prototype.forEach.call( tbody.querySelectorAll( '.ys-ec-order-input' ), function ( inp ) {
            var v = parseInt( inp.value || '0', 10 ) || 0;
            if ( v > max ) { max = v; }
        } );
        return max + 10;
    }

    // ─────────────────────────────────────────────
    // v1.7.0：以某位使用者試算（照已儲存的設定，不切換身分）
    // ─────────────────────────────────────────────
    function previewRows( tbody ) {
        var out = [];
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr' ), function ( row ) {
            if ( row.getAttribute( 'data-separator' ) === '1' || row.getAttribute( 'data-self-row' ) === '1' ) { return; }
            var d = null;
            if ( row.getAttribute( 'data-copy' ) === '1' ) {
                d = { kind: 'copy', slug: row.getAttribute( 'data-copy-slug' ) || '', parent: row.getAttribute( 'data-copy-parent' ) || '' };
            } else if ( row.getAttribute( 'data-promoted' ) === '1' ) {
                d = { kind: 'top', slug: row.getAttribute( 'data-copy-key' ) || '' };
            } else if ( row.getAttribute( 'data-custom' ) === '1' ) {
                d = { kind: 'top', slug: row.getAttribute( 'data-slug' ) || '' };
            } else if ( row.getAttribute( 'data-slug' ) ) {
                d = row.getAttribute( 'data-level' ) === 'sub'
                    ? { kind: 'sub', slug: row.getAttribute( 'data-slug' ), parent: row.getAttribute( 'data-parent' ) || '' }
                    : { kind: 'top', slug: row.getAttribute( 'data-slug' ) };
            }
            if ( ! d || '' === d.slug ) { return; }
            d.cap = row.getAttribute( 'data-cap' ) || '';
            d.i = out.length;
            out.push( { row: row, data: d } );
        } );
        // v1.11.0：「不在側欄上的頁面規則」那一區（含只讀的列）：側欄上沒有，只算網址（kind page）。
        var unlisted = document.getElementById( 'ys-ec-unlisted-rows' );
        if ( unlisted ) {
            Array.prototype.forEach.call( unlisted.querySelectorAll( 'tr[data-slug]' ), function ( row ) {
                var slug = row.getAttribute( 'data-slug' ) || '';
                if ( '' === slug ) { return; }
                out.push( { row: row, data: { kind: 'page', slug: slug, cap: '', i: out.length } } );
            } );
        }
        return out;
    }

    function paintPreview( row, result ) {
        var holder = row.querySelector( '.ys-ec-preview-badges' );
        if ( ! holder ) {
            var line = row.querySelector( '.menu-line' );
            if ( ! line ) { return; }
            holder = document.createElement( 'span' );
            holder.className = 'ys-ec-preview-badges';
            line.appendChild( holder );
        }
        var badge = function ( ok, label ) {
            return '<span class="ys-ec-pv ' + ( ok ? 'ys-ec-pv--ok' : 'ys-ec-pv--no' ) + '">' + ( ok ? '✓ ' : '✕ ' ) + label + '</span>';
        };
        // v1.11.0：sidebar 是 null＝側欄上沒有這一項（「不在側欄上的頁面規則」），只標網址。
        holder.innerHTML = ( null === result.sidebar ? '' : badge( !! result.sidebar, result.sidebar ? '側欄看得到' : '側欄看不到' ) )
            + ( null === result.url || undefined === result.url ? '' : badge( !! result.url, result.url ? '網址進得去' : '網址進不去' ) );
    }

    function clearPreview( tbody ) {
        Array.prototype.forEach.call( tbody.querySelectorAll( '.ys-ec-preview-badges' ), function ( h ) { h.innerHTML = ''; } );
        var unlisted = document.getElementById( 'ys-ec-unlisted-rows' );
        if ( unlisted ) {
            Array.prototype.forEach.call( unlisted.querySelectorAll( '.ys-ec-preview-badges' ), function ( h ) { h.innerHTML = ''; } );
        }
    }

    function bootPreview( tbody ) {
        var input = document.getElementById( 'ys-ec-preview-search' );
        var results = document.getElementById( 'ys-ec-preview-results' );
        var status = document.getElementById( 'ys-ec-preview-status' );
        var clear = document.getElementById( 'ys-ec-preview-clear' );
        if ( ! input || ! results ) { return; }
        var timer = null;
        input.addEventListener( 'input', function () {
            var q = trimStr( input.value );
            clearTimeout( timer );
            if ( q.length < 2 ) {
                results.hidden = true;
                results.innerHTML = '';
                return;
            }
            timer = setTimeout( function () {
                searchUsers( q ).then( function ( users ) { renderUserResults( results, users, run ); } );
            }, 300 );
        } );
        if ( clear ) {
            clear.addEventListener( 'click', function () {
                clearPreview( tbody );
                input.value = '';
                clear.hidden = true;
                setStatus( status, '', '' );
            } );
        }
        function run( u ) {
            input.value = u.name;
            results.hidden = true;
            results.innerHTML = '';
            setStatus( status, '試算中…', '#6b7280' );
            var rows = previewRows( tbody );
            fetch( cfg.restUrl + '/preview', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify( { user_id: u.id, rows: rows.map( function ( r ) { return r.data; } ) } )
            } )
                .then( function ( r ) { return r.json().then( function ( d ) { return { ok: r.ok, data: d }; } ); } )
                .then( function ( res ) {
                    if ( ! res.ok || ! res.data || ! res.data.success ) {
                        setStatus( status, '試算失敗：' + ( ( res.data && ( res.data.error || res.data.message ) ) || '未知錯誤' ), '#dc2626' );
                        return;
                    }
                    clearPreview( tbody );
                    ( res.data.rows || [] ).forEach( function ( result ) {
                        var hit = rows[ result.i | 0 ];
                        if ( hit && null !== result.i ) { paintPreview( hit.row, result ); }
                    } );
                    if ( clear ) { clear.hidden = false; }
                    // v1.11.0：一次最多算 600 列（表格的列在前、「不在側欄上的頁面規則」在後），沒算到的照實寫出來。
                    var skipped = parseInt( res.data.skipped, 10 ) || 0;
                    setStatus( status, '以「' + u.name + '」試算'
                        + ( skipped > 0 ? '（最多算 600 列，最後 ' + skipped + ' 列沒有算、沒有標結果）' : '' )
                        + ( isDirty ? '（照已儲存的設定，表上還有沒存的變更）' : '' ), '#0f766e' );
                } )
                .catch( function ( err ) {
                    setStatus( status, '試算失敗：' + err.message, '#dc2626' );
                } );
        }
    }
    document.addEventListener( 'toggle', function ( e ) {
        var box = e.target;
        if ( ! box || ! box.classList || ! box.classList.contains( 'ys-ec-roles' ) || ! box.open ) { return; }
        Array.prototype.forEach.call( document.querySelectorAll( '.ys-ec-roles[open]' ), function ( other ) {
            if ( other !== box ) { other.open = false; }
        } );
        positionPanel( box );
    }, true );

    // v1.7.0：表格外框有捲軸（overflow），往下展開的面板在最後幾列會被切掉、外框多出垂直捲軸。打開時看外框（與視窗）裡
    // 還有多少空間：下面放不下而上面比較寬就往上開，兩邊都放不下就限高；右邊超出外框就往左移。面板留在 details 裡用
    // absolute 定位（新版 Chrome 的 details 內容有 containment，position:fixed 會變成相對 details，不能用）。
    // v1.12.3：可見範圍比面板窄時（375px 寬的手機，表格外框只有約 300px），面板最寬限在可見寬度減 16px（border-box，內距與框線
    // 一起算，min-width 也放掉），不然右邊會被外框切掉；寬度夠時不加。每次打開先清掉上一次加的。
    function positionPanel( box ) {
        var sum = box.querySelector( '.ys-ec-roles__sum' );
        var panel = box.querySelector( '.ys-ec-roles__panel' );
        if ( ! sum || ! panel ) { return; }
        panel.style.top = '';
        panel.style.bottom = '';
        panel.style.left = '';
        panel.style.maxHeight = '';
        panel.style.maxWidth = '';
        panel.style.minWidth = '';
        panel.style.boxSizing = '';
        var wrap = box.closest( '.ysca-table-wrap' ) || document.documentElement;
        var w = wrap.getBoundingClientRect();
        var view = {
            top:    Math.max( 0, w.top ),
            bottom: Math.min( window.innerHeight, w.bottom ),
            left:   Math.max( 0, w.left ),
            right:  Math.min( document.documentElement.clientWidth, w.right )
        };
        var room = Math.floor( view.right - view.left - 16 );
        if ( panel.offsetWidth > room ) {
            panel.style.boxSizing = 'border-box';
            panel.style.minWidth = '0';
            panel.style.maxWidth = Math.max( 200, room ) + 'px';
        }
        var s = sum.getBoundingClientRect();
        var h = panel.offsetHeight;
        var pw = panel.offsetWidth;
        var below = view.bottom - s.bottom - 8;
        var above = s.top - view.top - 8;
        if ( h > below && above > below ) {
            panel.style.top = 'auto';
            panel.style.bottom = 'calc(100% + 4px)';
            if ( h > above ) { panel.style.maxHeight = Math.max( 160, above ) + 'px'; }
        } else if ( h > below ) {
            panel.style.maxHeight = Math.max( 160, below ) + 'px';
        }
        var overflow = s.left + pw - ( view.right - 8 );
        if ( overflow > 0 ) {
            panel.style.left = -Math.min( overflow, Math.max( 0, s.left - view.left ) ) + 'px';
        }
    }
    window.addEventListener( 'resize', function () {
        Array.prototype.forEach.call( document.querySelectorAll( '.ys-ec-roles[open]' ), function ( box ) { box.open = false; } );
    } );
    // 鍵盤：Esc 收起面板、焦點回到摘要；用 Tab 離開面板時也收起。
    document.addEventListener( 'keydown', function ( e ) {
        if ( 'Escape' !== e.key ) { return; }
        var box = e.target && e.target.closest && e.target.closest( '.ys-ec-roles[open]' );
        if ( ! box ) { return; }
        box.open = false;
        var sum = box.querySelector( '.ys-ec-roles__sum' );
        if ( sum ) { sum.focus(); }
    } );
    document.addEventListener( 'focusout', function ( e ) {
        var box = e.target && e.target.closest && e.target.closest( '.ys-ec-roles[open]' );
        if ( box && e.relatedTarget && ! box.contains( e.relatedTarget ) ) {
            box.open = false;
        }
    } );
    document.addEventListener( 'click', function ( e ) {
        // v1.7.0：點了面板裡的搜尋結果後，那一項已經從畫面拿掉（isConnected＝false），不算點在面板外面。
        if ( e.target && ( false === e.target.isConnected || ( e.target.closest && e.target.closest( '.ys-ec-roles' ) ) ) ) { return; }
        Array.prototype.forEach.call( document.querySelectorAll( '.ys-ec-roles[open]' ), function ( box ) { box.open = false; } );
    } );

    function parseRow( html ) {
        var temp = document.createElement( 'tbody' );
        temp.innerHTML = html.replace( /^\s+|\s+$/g, '' );
        return temp.firstElementChild;
    }

    // 頂層複製／提升列（與 PHP render_top_copy_row 對齊）。
    function buildTopRow( kind, d ) {
        var isCopy = 'copy' === kind;
        var code   = isCopy ? d.copySlug : d.subSlug;
        var cls    = isCopy ? 'ys-ec-copy-top-row' : 'ys-ec-promoted-top-row';
        var badge  = isCopy ? '複製' : '已移到主選單';
        var badgeCls = isCopy ? 'level-copy' : 'level-promoted';
        var attrs = ' data-row-kind="' + kind + '"'
            + ' data-copy-key="' + escapeAttr( d.key ) + '"'
            + ' data-after=""'
            + ' data-default-icon="' + escapeAttr( d.defaultIcon || '' ) + '"'
            + ' data-self-uid="' + ( d.selfUid | 0 ) + '"'
            + ' data-parent="' + escapeAttr( d.parent || '' ) + '"'
            + ' data-parent-title="' + escapeAttr( d.parentTitle || '' ) + '"';
        if ( isCopy ) {
            attrs += ' data-copy="1" data-copy-slug="' + escapeAttr( d.copySlug ) + '" data-copy-parent="' + escapeAttr( d.copyParent ) + '"';
        } else {
            attrs += ' data-promoted="1" data-slug="' + escapeAttr( d.subSlug ) + '"';
        }
        var actions = isCopy
            ? '<button type="button" class="ys-ec-row-btn ys-ec-row-btn--danger ys-ec-delete-copy" title="刪除這個複製項（原子選單不受影響）"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="ys-ec-row-btn__label">刪除複製</span></button>'
            : '<button type="button" class="ys-ec-row-btn ys-ec-move-back-btn" title="移回原位：把這個項目放回原本的子選單位置"><span class="dashicons dashicons-undo" aria-hidden="true"></span><span class="ys-ec-row-btn__label">移回原位</span></button>';
        var html = '<tr class="' + cls + '"' + attrs + '>'
            + '<td class="ys-ec-drag-handle" title="拖拉以排序（放到想要的頂層選單後面）">&#x205E;&#x205E;</td>'
            + '<td class="ysca-text-center"><span class="ys-ec-order-drag ysca-text-muted" title="拖拉左側把手調整位置">&#x21C5;</span></td>'
            + '<td><div class="menu-line"><strong>' + escapeHtml( d.title ) + '</strong> <code>' + escapeHtml( code ) + '</code> '
                + '<span class="level-badge ' + badgeCls + '">' + badge + '</span> '
                + '<span class="ys-ec-copy-source">原位置：' + escapeHtml( d.parentTitle || '' ) + ' › ' + escapeHtml( d.title ) + '</span>'
                + '<span class="ys-ec-preview-badges" aria-live="polite"></span></div>'
                + '<input type="text" class="title-override-inline ys-ec-title-override" value="' + escapeAttr( d.titleOverride || '' ) + '" placeholder="自訂顯示名稱（留空保留原名）">'
                + '<div class="ys-ec-icon-field"><button type="button" class="ys-ec-icon-btn" aria-expanded="false" title="選擇圖示"><span class="ys-ec-icon-preview" aria-hidden="true"></span><span class="screen-reader-text">選擇圖示</span></button>'
                + '<input type="text" class="ys-ec-icon-input" value="' + escapeAttr( d.icon || '' ) + '" placeholder="圖示：留空沿用原父選單（dashicons-… 或圖片網址）" spellcheck="false"></div>'
                + rowOptionsHtml( !! d.newTab, null ) + '</td>'
            + '<td><div class="role-cb-group">' + ( d.panelHtml ? freshRadioNames( d.panelHtml ) : accessPickerHtml( d.roles || [], null, isCopy ) ) + '</div>'
                + '<label class="ys-ec-self-only-label"><input type="checkbox" class="ys-ec-self-only"' + ( ( d.selfUid | 0 ) > 0 ? ' checked' : '' ) + '> 僅限本人</label></td>'
            + '<td class="ys-ec-promote-cell ysca-text-center"><span class="ysca-text-muted" aria-hidden="true">—</span></td>'
            + '<td class="ys-ec-hide-cb"><input type="checkbox" class="ys-ec-hide-checkbox"' + ( d.hide ? ' checked' : '' ) + '></td>'
            + '<td class="ys-ec-row-actions">' + actions + '</td>'
            + '</tr>';
        return parseRow( html );
    }

    // 子選單列（與 PHP render_item_row 的 ys_cart 子列對齊；移回原位時重建）。
    function buildSubRow( d ) {
        var copyAttrs = d.copyKey
            ? ' data-copy-key="' + escapeAttr( d.copyKey ) + '" data-copy-slug="' + escapeAttr( d.slug ) + '" data-copy-parent="' + escapeAttr( d.parent ) + '"'
            : '';
        if ( d.promoteKey ) {
            copyAttrs += ' data-promote-key="' + escapeAttr( d.promoteKey ) + '"';
        }
        var html = '<tr data-slug="' + escapeAttr( d.slug ) + '" data-level="sub" data-self-uid="' + ( d.selfUid | 0 ) + '"'
            + ' data-parent="' + escapeAttr( d.parent ) + '" data-parent-title="' + escapeAttr( d.parentTitle || '' ) + '"' + copyAttrs + '>'
            + '<td class="ys-ec-drag-handle" title="拖拉以排序">&#x205E;&#x205E;</td>'
            + '<td><input type="number" class="ys-ec-order-input" value="' + escapeAttr( String( d.order || 0 ) ) + '" min="0" max="9999"></td>'
            + '<td><div class="menu-line"><span class="menu-indent">&#8627;</span> <strong>' + escapeHtml( d.title ) + '</strong> <code>' + escapeHtml( d.slug ) + '</code> <span class="level-badge level-sub">子頁</span>'
                + '<span class="ys-ec-preview-badges" aria-live="polite"></span></div>'
                + '<input type="text" class="title-override-inline ys-ec-title-override" value="' + escapeAttr( d.titleOverride || '' ) + '" placeholder="自訂顯示名稱（留空保留原名）">'
                + rowOptionsHtml( !! d.newTab, 'sub' ) + '</td>'
            + '<td><div class="role-cb-group">' + ( d.panelHtml ? freshRadioNames( d.panelHtml ) : accessPickerHtml( d.roles || [], null ) ) + '</div>'
                + '<label class="ys-ec-self-only-label"><input type="checkbox" class="ys-ec-self-only"' + ( ( d.selfUid | 0 ) > 0 ? ' checked' : '' ) + '> 僅限本人</label></td>'
            + '<td class="ys-ec-promote-cell ysca-text-center"></td>'
            + '<td class="ys-ec-hide-cb"><input type="checkbox" class="ys-ec-hide-checkbox"' + ( d.hide ? ' checked' : '' ) + '></td>'
            + '<td class="ys-ec-row-actions">'
                + '<button type="button" class="ys-ec-row-btn ys-ec-move-btn" title="移到主選單：變成 wp-admin 頂層選單，原位置移除"><span class="dashicons dashicons-arrow-up-alt" aria-hidden="true"></span><span class="ys-ec-row-btn__label">移到主選單</span></button>'
                + ( d.copyKey ? '<button type="button" class="ys-ec-row-btn ys-ec-copy-btn" title="複製到主選單：主選單另外多一個連到同一頁的項目，原位置保留"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span><span class="ys-ec-row-btn__label">複製到主選單</span></button>' : '' )
            + '</td></tr>';
        return parseRow( html );
    }

    // 這一列屬於哪一個頂層群組（頂層＝自己 slug；子選單／父選單預設頁＝父；複製／提升列＝自己的代稱）。
    function groupOf( row ) {
        if ( row.getAttribute( 'data-copy' ) === '1' || row.getAttribute( 'data-promoted' ) === '1' ) {
            return row.getAttribute( 'data-copy-key' ) || '';
        }
        // v1.13.0：換到別的上層顯示的，算在現在顯示的那一組。
        if ( row.hasAttribute( 'data-shown-under' ) ) {
            return row.getAttribute( 'data-shown-under' );
        }
        if ( row.getAttribute( 'data-level' ) === 'top' ) {
            return row.getAttribute( 'data-group' ) || row.getAttribute( 'data-slug' ) || '';
        }
        return row.getAttribute( 'data-parent' ) || '';
    }

    // 把列插到某個頂層群組的最後一列之後；找不到就接在最後。
    function insertAfterGroup( tbody, anchor, tr ) {
        var rows = tbody.children;
        var ref = null;
        for ( var i = 0; i < rows.length; i++ ) {
            if ( groupOf( rows[ i ] ) === anchor ) {
                ref = rows[ i ];
            }
        }
        if ( ref ) {
            tbody.insertBefore( tr, ref.nextSibling );
        } else {
            tbody.appendChild( tr );
        }
    }

    function findTopRowByKey( tbody, key ) {
        if ( ! key ) {
            return null;
        }
        var rows = tbody.querySelectorAll( 'tr[data-copy="1"], tr[data-promoted="1"]' );
        for ( var i = 0; i < rows.length; i++ ) {
            if ( rows[ i ].getAttribute( 'data-copy-key' ) === key ) {
                return rows[ i ];
            }
        }
        return null;
    }

    // 目前頁面上的複製項（頂層複製列）。
    function collectCopies( tab ) {
        var tbody = document.getElementById( 'ys-ec-permission-rows' );
        if ( ! tbody ) {
            return [];
        }
        return Array.prototype.map.call( tbody.querySelectorAll( 'tr[data-copy="1"]' ), function ( row ) {
            return {
                slug:        row.getAttribute( 'data-copy-slug' ) || '',
                parent_slug: row.getAttribute( 'data-copy-parent' ) || ''
            };
        } ).filter( function ( c ) {
            return '' !== c.slug && '' !== c.parent_slug;
        } );
    }

    // 子選單／父選單預設頁列的「複製到主選單」按鈕：已複製＝停用並顯示「已複製」。
    function syncCopyButtons() {
        var tbody = document.getElementById( 'ys-ec-permission-rows' );
        if ( ! tbody ) {
            return;
        }
        var existing = {};
        Array.prototype.forEach.call( tbody.querySelectorAll( 'tr[data-copy="1"], tr[data-promoted="1"]' ), function ( r ) {
            var k = r.getAttribute( 'data-copy-key' );
            if ( k ) { existing[ k ] = true; }
        } );
        Array.prototype.forEach.call( tbody.querySelectorAll( '.ys-ec-copy-btn' ), function ( btn ) {
            var row = btn.closest( 'tr' );
            if ( ! row ) { return; }
            var copied = !! existing[ row.getAttribute( 'data-copy-key' ) || '' ];
            btn.disabled = copied;
            btn.classList.toggle( 'is-copied', copied );
            var label = btn.querySelector( '.ys-ec-row-btn__label' );
            if ( label ) { label.textContent = copied ? '已複製' : '複製到主選單'; }
            var icon = btn.querySelector( '.dashicons' );
            if ( icon ) { icon.className = 'dashicons ' + ( copied ? 'dashicons-yes' : 'dashicons-admin-page' ); }
            btn.title = copied
                ? '已經複製到主選單；要刪除請按該複製列的「刪除複製」'
                : '複製到主選單：主選單另外多一個連到同一頁的項目，原位置保留';
        } );
    }

    function flashRow( row ) {
        if ( ! row || ! row.classList ) {
            return;
        }
        row.classList.remove( 'ys-ec-flash' );
        void row.offsetWidth;
        row.classList.add( 'ys-ec-flash' );
        setTimeout( function () { row.classList.remove( 'ys-ec-flash' ); }, 1600 );
    }

    // ─────────────────────────────────────────────
    // v1.3.0：複製項的圖示（主選單分頁）。常用 dashicons 一鍵選，也可以直接貼 dashicons-… 或圖片網址。
    // ─────────────────────────────────────────────
    var ICONS = [
        'admin-home', 'admin-site', 'dashboard', 'admin-post', 'admin-page', 'admin-media', 'admin-comments',
        'admin-appearance', 'admin-plugins', 'admin-users', 'admin-tools', 'admin-settings', 'admin-generic',
        'admin-links', 'admin-customizer', 'edit', 'edit-page', 'text-page', 'media-document', 'format-image',
        'images-alt2', 'format-gallery', 'video-alt3', 'playlist-audio', 'category', 'tag', 'list-view',
        'clipboard', 'calendar-alt', 'clock', 'location', 'flag', 'star-filled', 'heart', 'email-alt', 'phone',
        'groups', 'businessman', 'id', 'cart', 'products', 'store', 'money-alt', 'chart-bar', 'chart-line',
        'chart-pie', 'analytics', 'search', 'filter', 'shield', 'lock', 'visibility', 'bell', 'megaphone',
        'lightbulb', 'book', 'portfolio', 'screenoptions', 'layout', 'grid-view', 'database', 'cloud',
        'download', 'upload', 'share', 'art', 'translation', 'feedback', 'forms', 'awards', 'info', 'sos'
    ];
    var iconPanel = null;
    var iconPanelField = null;

    function setupIconPickers( table ) {
        Array.prototype.forEach.call( table.querySelectorAll( '.ys-ec-icon-field' ), function ( field ) {
            renderIconPreview( field );
        } );
        table.addEventListener( 'input', function ( e ) {
            if ( e.target && e.target.classList && e.target.classList.contains( 'ys-ec-icon-input' ) ) {
                renderIconPreview( e.target.closest( '.ys-ec-icon-field' ) );
            }
        } );
        table.addEventListener( 'click', function ( e ) {
            var btn = e.target.closest && e.target.closest( '.ys-ec-icon-btn' );
            if ( ! btn ) {
                return;
            }
            var field = btn.closest( '.ys-ec-icon-field' );
            if ( iconPanel && ! iconPanel.hidden && iconPanelField === field ) {
                closeIconPanel();
            } else {
                openIconPanel( field, btn );
            }
        } );
        document.addEventListener( 'click', function ( e ) {
            if ( ! iconPanel || iconPanel.hidden ) {
                return;
            }
            if ( iconPanel.contains( e.target ) || ( e.target.closest && e.target.closest( '.ys-ec-icon-btn' ) ) ) {
                return;
            }
            closeIconPanel();
        } );
        document.addEventListener( 'keydown', function ( e ) {
            if ( 'Escape' === e.key && iconPanel && ! iconPanel.hidden ) {
                var btn = iconPanelField && iconPanelField.querySelector( '.ys-ec-icon-btn' );
                closeIconPanel();
                if ( btn ) {
                    btn.focus();
                }
            }
        } );
    }

    function iconValueFor( field ) {
        var input = field.querySelector( '.ys-ec-icon-input' );
        var row = field.closest( 'tr' );
        var value = input ? input.value.replace( /^\s+|\s+$/g, '' ) : '';
        return value || ( row && row.getAttribute( 'data-default-icon' ) ) || 'dashicons-admin-generic';
    }

    function renderIconPreview( field ) {
        if ( ! field ) {
            return;
        }
        var preview = field.querySelector( '.ys-ec-icon-preview' );
        if ( ! preview ) {
            return;
        }
        var value = iconValueFor( field );
        preview.style.backgroundImage = '';
        if ( /^dashicons-[a-z0-9-]+$/.test( value ) ) {
            preview.className = 'ys-ec-icon-preview dashicons ' + value;
        } else if ( /^(https?:\/\/|data:image\/svg\+xml;base64,)/i.test( value ) ) {
            preview.className = 'ys-ec-icon-preview is-image';
            preview.style.backgroundImage = 'url("' + value.replace( /["\\\s]/g, '' ) + '")';
        } else {
            preview.className = 'ys-ec-icon-preview is-none';
        }
    }

    function ensureIconPanel() {
        if ( iconPanel ) {
            return iconPanel;
        }
        iconPanel = document.createElement( 'div' );
        iconPanel.className = 'ys-ec-icon-picker';
        iconPanel.setAttribute( 'role', 'dialog' );
        iconPanel.setAttribute( 'aria-label', '選擇圖示' );
        iconPanel.hidden = true;
        var html = '<div class="ys-ec-icon-picker__grid">';
        ICONS.forEach( function ( name ) {
            html += '<button type="button" class="ys-ec-icon-picker__item" data-icon="dashicons-' + name + '" title="dashicons-' + name + '">'
                + '<span class="dashicons dashicons-' + name + '" aria-hidden="true"></span>'
                + '<span class="screen-reader-text">dashicons-' + name + '</span></button>';
        } );
        html += '</div><div class="ys-ec-icon-picker__foot">'
            + '<button type="button" class="ys-ec-icon-picker__reset">沿用原父選單圖示</button>'
            + '<span>也可以在欄位直接貼 dashicons-… 或圖片網址</span></div>';
        iconPanel.innerHTML = html;
        iconPanel.addEventListener( 'click', function ( e ) {
            var item = e.target.closest && e.target.closest( '.ys-ec-icon-picker__item, .ys-ec-icon-picker__reset' );
            if ( ! item || ! iconPanelField ) {
                return;
            }
            var input = iconPanelField.querySelector( '.ys-ec-icon-input' );
            if ( input ) {
                input.value = item.classList.contains( 'ys-ec-icon-picker__reset' ) ? '' : ( item.getAttribute( 'data-icon' ) || '' );
                input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
            }
            renderIconPreview( iconPanelField );
            var btn = iconPanelField.querySelector( '.ys-ec-icon-btn' );
            closeIconPanel();
            if ( btn ) {
                btn.focus();
            }
        } );
        document.body.appendChild( iconPanel );
        return iconPanel;
    }

    function openIconPanel( field, btn ) {
        var panel = ensureIconPanel();
        if ( iconPanelField && iconPanelField !== field ) {
            var prev = iconPanelField.querySelector( '.ys-ec-icon-btn' );
            if ( prev ) {
                prev.setAttribute( 'aria-expanded', 'false' );
            }
        }
        iconPanelField = field;
        var current = iconValueFor( field );
        Array.prototype.forEach.call( panel.querySelectorAll( '.ys-ec-icon-picker__item' ), function ( item ) {
            item.classList.toggle( 'is-selected', item.getAttribute( 'data-icon' ) === current );
        } );
        panel.hidden = false;
        var rect = btn.getBoundingClientRect();
        var width = panel.offsetWidth || 320;
        var left = Math.max( 8, Math.min( rect.left + window.pageXOffset, window.pageXOffset + document.documentElement.clientWidth - width - 8 ) );
        panel.style.top = ( rect.bottom + window.pageYOffset + 6 ) + 'px';
        panel.style.left = left + 'px';
        btn.setAttribute( 'aria-expanded', 'true' );
        var selected = panel.querySelector( '.ys-ec-icon-picker__item.is-selected' ) || panel.querySelector( '.ys-ec-icon-picker__item' );
        if ( selected ) {
            selected.focus();
        }
    }

    function closeIconPanel() {
        if ( ! iconPanel ) {
            return;
        }
        iconPanel.hidden = true;
        if ( iconPanelField ) {
            var btn = iconPanelField.querySelector( '.ys-ec-icon-btn' );
            if ( btn ) {
                btn.setAttribute( 'aria-expanded', 'false' );
            }
        }
        iconPanelField = null;
    }

    // 重新指派各列 order = (i+1)*10（拖曳後；「全部選單」分頁的複製／提升列沒有順序欄，位置用 after 記錄）。
    // v1.12.6：「主選單」分頁的複製項也跟著編號（以前跳過，拖了沒有作用）；位置原本是在「全部選單」分頁指定的列改照表上的數字。
    function reassignOrder( listEl ) {
        var i = 0;
        Array.prototype.forEach.call( listEl.querySelectorAll( 'tr' ), function ( row ) {
            var inp = row.querySelector( '.ys-ec-order-input' );
            if ( ! inp ) {
                return;
            }
            i += 1;
            inp.value = i * 10;
            row.removeAttribute( 'data-loose' );
            if ( row.hasAttribute( 'data-kept-order' ) ) {
                markPlaced( row );
            }
        } );
    }

    // Separator row HTML — 客戶端動態新增用（7 欄；separator 主 cell colspan = 4）。
    // v1.7.0：subhead＝子選單標題（全部選單分頁「新增子選單標題」）。
    function renderSeparatorRow( title, order, tab, subhead ) {
        var colspan = 4;
        return '<tr data-separator="1" class="ys-ec-separator-row ysca-separator-row' + ( subhead ? ' ys-ec-subhead-row" data-subhead="1"' : '"' ) + '>'
            + '<td class="ys-ec-drag-handle" title="拖拉以排序">&#x205E;&#x205E;</td>'
            + '<td><input type="number" class="ys-ec-order-input" value="' + escapeAttr( String( order ) )
                + '" min="0" max="9999"></td>'
            + '<td colspan="' + colspan + '" class="ysca-separator-cell">'
                + '<strong class="ysca-separator-title">&mdash; '
                + '<input type="text" class="ys-ec-separator-title ysca-separator-input" value="' + escapeAttr( title )
                    + '" placeholder="標題文字">'
                + ' &mdash;</strong>'
                + ( subhead
                    ? ' <em class="ysca-separator-note ysca-text-muted">(子選單標題：拖到某個選單的子選單之間；後面沒有子選單時不顯示)</em>'
                    : ' <em class="ysca-separator-note ysca-text-muted">(分隔列)</em>' )
            + '</td>'
            + '<td class="ys-ec-row-actions"><button type="button" class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-delete-row" title="從清單移除">×</button></td>'
            + '</tr>';
    }

    // ═════════════════════════════════════════════
    // CONTROLLER B：user_overrides tab（v2.39.0）
    // ═════════════════════════════════════════════
    function bootUserOverrides( list ) {
        var saveBtn       = document.getElementById( 'ys-ec-save-permissions' );
        var saveStatus    = document.getElementById( 'ys-ec-save-status' );
        var searchInput   = document.getElementById( 'ys-ec-user-search' );
        var resultsBox    = document.getElementById( 'ys-ec-user-search-results' );
        var emptyHint     = document.getElementById( 'ys-ec-empty-overrides' );
        var template      = document.getElementById( 'ys-ec-user-override-card-template' );

        if ( ! template || ! searchInput || ! resultsBox ) {
            return;
        }
        // v1.12.2：每一次修改記進 saveState（跟主表同一個工具）：回應回來時，送出之後又改過的照樣算沒存。
        if ( window.YSAdminMenuSaveState ) {
            saveState = window.YSAdminMenuSaveState.create( {} );
        }

        // ─── User search autocomplete (debounced) ───
        var searchTimer = null;
        searchInput.addEventListener( 'input', function () {
            var q = searchInput.value.replace( /^\s+|\s+$/g, '' );
            if ( searchTimer ) {
                clearTimeout( searchTimer );
            }
            if ( q.length < 2 ) {
                hideResults();
                return;
            }
            searchTimer = setTimeout( function () {
                fetchUsers( q ).then( renderResults ).catch( function () {
                    renderResults( [] );
                } );
            }, 300 );
        } );

        // 點擊外部時收起下拉
        document.addEventListener( 'click', function ( e ) {
            if ( ! resultsBox.contains( e.target ) && e.target !== searchInput ) {
                hideResults();
            }
        } );

        function fetchUsers( q ) {
            var url = ( cfg.usersUrl || '/wp-json/wp/v2/users' )
                + ( ( cfg.usersUrl || '' ).indexOf( '?' ) >= 0 ? '&' : '?' )
                + 'search=' + encodeURIComponent( q )
                + '&context=edit&per_page=10';
            return fetch( url, {
                method:      'GET',
                credentials: 'same-origin',
                headers: {
                    'X-WP-Nonce': cfg.nonce,
                    'Accept':     'application/json'
                }
            } ).then( function ( r ) {
                if ( ! r.ok ) {
                    return [];
                }
                return r.json();
            } );
        }

        function renderResults( users ) {
            resultsBox.innerHTML = '';
            if ( ! users || ! users.length ) {
                var li = document.createElement( 'li' );
                li.className = 'no-results';
                li.textContent = '找不到符合的使用者';
                resultsBox.appendChild( li );
                resultsBox.hidden = false;
                return;
            }
            users.forEach( function ( u ) {
                var li = document.createElement( 'li' );
                var login = u.slug || u.username || ( 'user-' + u.id );
                var email = u.email || u.user_email || '';
                // v1.11.0：email 與 ID 的字級、顏色改由 ys-admin-menu-permission.css 管（原本內嵌 10px 淡灰字）。
                li.innerHTML = '<strong>' + escapeHtml( login ) + '</strong> '
                    + '<code class="ys-ec-user-result__email">' + escapeHtml( email ) + '</code> '
                    + '<span class="ys-ec-user-result__id">#' + ( u.id | 0 ) + '</span>';
                li.dataset.userId    = String( u.id | 0 );
                li.dataset.userLogin = login;
                li.dataset.userEmail = email;
                li.addEventListener( 'click', function () {
                    addUserCard( {
                        user_id:    u.id | 0,
                        user_login: login,
                        user_email: email
                    } );
                    searchInput.value = '';
                    hideResults();
                } );
                resultsBox.appendChild( li );
            } );
            resultsBox.hidden = false;
        }

        function hideResults() {
            resultsBox.hidden = true;
            resultsBox.innerHTML = '';
        }

        // ─── 新增 user override card ───
        function addUserCard( user ) {
            // 已存在就不重複加
            var existing = list.querySelector( '.ys-ec-user-override-card[data-user-id="' + ( user.user_id | 0 ) + '"]' );
            if ( existing ) {
                existing.scrollIntoView( { behavior: 'smooth', block: 'center' } );
                existing.classList.add( 'highlight' );
                setTimeout( function () { existing.classList.remove( 'highlight' ); }, 1500 );
                return;
            }

            // 移除空狀態
            if ( emptyHint && emptyHint.parentNode ) {
                emptyHint.parentNode.removeChild( emptyHint );
                emptyHint = null;
            }

            // Clone template + replace placeholders
            var html = template.innerHTML
                .replace( /\{\{user_id\}\}/g, String( user.user_id | 0 ) )
                .replace( /\{\{user_login\}\}/g, escapeHtml( user.user_login || '' ) )
                .replace( /\{\{user_email\}\}/g, escapeHtml( user.user_email || '' ) );

            var temp = document.createElement( 'div' );
            temp.innerHTML = html.replace( /^\s+|\s+$/g, '' );
            var card = temp.firstElementChild;
            if ( card ) {
                list.appendChild( card );
                markDirty(); // v1.12.2
            }
        }

        // ─── 移除 card + slug count update（event delegation） ───
        list.addEventListener( 'click', function ( e ) {
            var rm = e.target.closest && e.target.closest( '.ys-ec-remove-override' );
            if ( rm ) {
                var card = rm.closest( '.ys-ec-user-override-card' );
                if ( card && window.confirm( '確定移除此使用者覆寫？\n（儲存後該使用者將回到預設權限）' ) ) {
                    card.parentNode.removeChild( card );
                    markDirty(); // v1.12.2
                }
                return;
            }
        } );

        // v1.12.2：卡片裡任何勾選都算有未儲存的變更（儲存列顯示提示、離開頁面提醒）。
        list.addEventListener( 'change', markDirty );
        list.addEventListener( 'change', function ( e ) {
            // 即時更新 picked-count
            var cb = e.target;
            if ( cb && cb.classList && cb.classList.contains( 'visible-slug' ) ) {
                var card = cb.closest( '.ys-ec-user-override-card' );
                if ( card ) {
                    var checked = card.querySelectorAll( '.visible-slug:checked' ).length;
                    var counter = card.querySelector( '.picked-count' );
                    if ( counter ) {
                        counter.textContent = String( checked );
                    }
                }
            }
        } );

        // ─── Save ───
        if ( saveBtn ) {
            saveBtn.addEventListener( 'click', function () {
                saveBtn.disabled = true;
                setStatus( saveStatus, '儲存中…', '#6b7280' );

                var cards = list.querySelectorAll( '.ys-ec-user-override-card' );
                var items = Array.prototype.slice.call( cards ).map( function ( card ) {
                    var userId = parseInt( card.getAttribute( 'data-user-id' ) || '0', 10 ) || 0;
                    var ysCartOnlyCb = card.querySelector( '.ys-cart-only' );
                    var slugCbs = card.querySelectorAll( '.visible-slug:checked' );
                    var slugs = Array.prototype.slice.call( slugCbs ).map( function ( cb ) {
                        return cb.value;
                    } );
                    var login = ( card.querySelector( '.card-header strong' ) || {} ).textContent || '';
                    var email = ( card.querySelector( '.card-header code' ) || {} ).textContent || '';
                    return {
                        user_id:       userId,
                        user_login:    login,
                        user_email:    email,
                        visible_slugs: slugs,
                        ys_cart_only:  ysCartOnlyCb ? !!ysCartOnlyCb.checked : false
                    };
                } );

                var payload = { user_overrides: { items: items } };
                var sent = saveState ? saveState.begin( {} ) : null; // v1.12.2

                postMenuConfig( payload )
                    .then( function ( ok ) {
                        var clean = saveState ? saveState.done( sent, ok ) : ok;
                        if ( ok ) {
                            if ( clean ) {
                                markClean();
                                setStatus( saveStatus, '已儲存 ✓', '#16a34a', 3000 );
                            } else {
                                setStatus( saveStatus, '已儲存；送出之後又有修改還沒存，請再按一次「儲存設定」', '#b45309' );
                            }
                        }
                    } )
                    .finally( function () {
                        saveBtn.disabled = false;
                    } );
            } );
        }
    }

    // ═════════════════════════════════════════════
    // CONTROLLER C：「外掛使用權限」分頁（v1.12.2）
    // 表單照舊用 admin-post 送出；這裡只管未儲存提示：改過就顯示、送出（就是儲存）時清掉，離開頁面的提醒沿用上面同一個。
    // ═════════════════════════════════════════════
    function bootAccessForm( form ) {
        form.addEventListener( 'change', markDirty );
        form.addEventListener( 'input', markDirty );
        form.addEventListener( 'submit', function () {
            markClean();
        } );
    }

    // ═════════════════════════════════════════════
    // 共用：POST /menu-config + 狀態提示
    // ═════════════════════════════════════════════
    function postMenuConfig( payload ) {
        // v1.5.0：帶回開頁當下的選單搬家標記（隱藏欄位）；遷移之前打開的頁面，伺服器會拒絕並請你重新整理。
        var movesToken = document.getElementById( 'ys-admin-menu-moves-token' );
        payload.moves_token = movesToken ? movesToken.value : '';
        return fetch( cfg.restUrl + '/menu-config', {
            method:      'POST',
            credentials: 'same-origin',
            headers: {
                'X-WP-Nonce':   cfg.nonce,
                'Content-Type': 'application/json',
                'Accept':       'application/json'
            },
            body: JSON.stringify( payload )
        } )
            .then( function ( r ) { return r.json().then( function ( data ) { return { ok: r.ok, data: data }; } ); } )
            .then( function ( res ) {
                if ( res.ok && res.data && res.data.success ) {
                    return res.data; // v1.13.0：帶著存好之後的順序指紋（top_order_state）。
                }
                var msg = ( res.data && ( res.data.error || res.data.message ) ) || '未知錯誤';
                setStatus( document.getElementById( 'ys-ec-save-status' ), '錯誤：' + msg, '#dc2626' );
                return false;
            } )
            .catch( function ( err ) {
                setStatus( document.getElementById( 'ys-ec-save-status' ), '網路錯誤：' + err.message, '#dc2626' );
                return false;
            } );
    }

    function setStatus( el, text, color, autoClearMs ) {
        if ( ! el ) {
            return;
        }
        el.textContent = text;
        el.style.color = color;
        if ( autoClearMs && autoClearMs > 0 ) {
            setTimeout( function () {
                if ( el.textContent === text ) {
                    el.textContent = '';
                }
            }, autoClearMs );
        }
    }


    // ─────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────
    function escapeHtml( s ) {
        if ( s == null ) {
            return '';
        }
        return String( s ).replace( /[<>&"']/g, function ( c ) {
            return { '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;', "'": '&#39;' }[ c ];
        } );
    }

    function escapeAttr( s ) {
        return escapeHtml( s );
    }
    // 初始化所有控制器共用狀態後，才連接頁面事件。
    bootstrap();
}());
