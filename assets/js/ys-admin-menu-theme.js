/**
 * 原生選單樣式 — Live Preview + Color Picker（v2.39.0）
 *
 * 由 YSAdminThemeAdmin::render() enqueue。
 *
 * 行為：
 *   1) 初始化所有 .ys-ec-color-picker 為 wp.colorPicker（WP 內建）
 *   2) 監聽所有色彩 / 數字 / 啟用 checkbox 變更
 *   3) 變更後 → 直接 update inline <style id="ys-ec-admin-theme-preview">
 *      → 同頁面立即看到效果（不需要 reload，也不需要 round-trip backend）
 *   4) 「儲存設定」走標準 form POST（PRG），由 PHP 寫入 wp_options
 *
 * 注意：
 *   - 預覽 <style> 與後端 inject 的 <style id="ys-ec-admin-theme"> 共存時，
 *     瀏覽器會以 DOM order 後者覆蓋（preview 在 head 內，admin_head inject
 *     已先 echo，所以 preview 後追加 > 後寫入 = preview 勝出）。
 *   - 儲存後重新整理頁面，後端 inject 會接管，preview 區塊重新初始化。
 *
 * 依賴：jQuery（wp.colorPicker 需要）。
 */
( function ( $ ) {
	'use strict';

	if ( ! $ ) {
		return;
	}

	// 預覽 <style> 元素 id（與後端 inject 區分）
	var PREVIEW_STYLE_ID = 'ys-ec-admin-theme-preview';

	// PHP 給的設定：defaults＝沒填時的值；painter＝由誰畫（'self' 本外掛、'ys_cart' YS CART、'none' YS CART 但這一頁沒套用）。
	var settings = window.ysEcAdminTheme || {};
	var defaults = settings.defaults || {};

	// 細部設定：[ 欄位, CSS 變數, 單位 ]。
	var DETAIL_NUMBERS = [
		[ 'menu_item_padding_top', '--ys-theme-menu-item-pt', 'px' ],
		[ 'menu_item_padding_right', '--ys-theme-menu-item-pr', 'px' ],
		[ 'menu_item_padding_bottom', '--ys-theme-menu-item-pb', 'px' ],
		[ 'menu_item_padding_left', '--ys-theme-menu-item-pl', 'px' ],
		[ 'submenu_item_padding_top', '--ys-theme-submenu-item-pt', 'px' ],
		[ 'submenu_item_padding_right', '--ys-theme-submenu-item-pr', 'px' ],
		[ 'submenu_item_padding_bottom', '--ys-theme-submenu-item-pb', 'px' ],
		[ 'submenu_item_padding_left', '--ys-theme-submenu-item-pl', 'px' ],
		[ 'submenu_font_weight', '--ys-theme-submenu-font-weight', '' ],
		[ 'submenu_indent', '--ys-theme-submenu-indent', 'px' ],
	];
	var DETAIL_COLORS = [
		[ 'submenu_hover_bg', '--ys-theme-submenu-hover-bg' ],
		[ 'opensub_bg', '--ys-theme-opensub-bg' ],
		[ 'current_bg', '--ys-theme-current-bg' ],
	];

	$( function () {
		initColorPickers();
		bindLivePreview();
		bindResetWithConfirm();

		// 首次載入：若 enabled 已勾，立即套用 preview（讓使用者看到目前儲存值的效果）
		applyPreview();
	} );

	/**
	 * 初始化 wp colorPicker
	 *
	 * change 事件 setTimeout 0 避免 wpColorPicker 內部 race（值尚未寫入 input.val()）
	 */
	function initColorPickers() {
		$( '.ys-ec-color-picker' ).each( function () {
			var $input = $( this );
			$input.wpColorPicker( {
				change: function () {
					setTimeout( applyPreview, 0 );
				},
				clear: function () {
					setTimeout( applyPreview, 0 );
				},
			} );
		} );
	}

	/**
	 * 綁定數字 input + enabled checkbox 的 live update
	 */
	function bindLivePreview() {
		$( document ).on( 'input change', 'input[type="number"]', applyPreview );
		$( document ).on( 'change', 'input[name="enabled"], input[name="admin_bg_everywhere"]', applyPreview );
	}

	/**
	 * Reset button：JS 端僅做 UX confirm（confirm 已在 inline onclick）
	 *
	 * 真正的 reset 由 PHP 處理（POST ys_ec_admin_theme_reset → delete_option）。
	 * 此處保留 hook 給未來若需擴充 reset 行為。
	 */
	function bindResetWithConfirm() {
		// no-op — confirm() 已掛在 button onclick
	}

	/**
	 * 從表單讀目前所有值並重組成設定 object
	 *
	 * @returns {Object}
	 */
	function readForm() {
		return {
			enabled: $( 'input[name="enabled"]' ).is( ':checked' ),
			admin_main_bg: getValue( 'admin_main_bg' ),
			menu_bg: getValue( 'menu_bg' ),
			menu_text_color: getValue( 'menu_text_color' ),
			// v2.39.15 NEW 4 個欄位
			menu_icon_color: getValue( 'menu_icon_color' ),
			submenu_bg: getValue( 'submenu_bg' ),
			submenu_text_color: getValue( 'submenu_text_color' ),
			admin_bar_text_color: getValue( 'admin_bar_text_color' ),
			admin_bar_bg: getValue( 'admin_bar_bg' ),
			menu_hover_bg: getValue( 'menu_hover_bg' ),
			menu_hover_text_color: getValue( 'menu_hover_text_color' ),
			menu_font_size: getNumber( 'menu_font_size', 10, 20 ),
			menu_line_height: getNumber( 'menu_line_height', 1.0, 2.5 ),
			submenu_font_size: getNumber( 'submenu_font_size', 10, 18 ),
			submenu_line_height: getNumber( 'submenu_line_height', 1.0, 2.5 ),
		};
	}

	/**
	 * 細部設定的變數。範圍照欄位的 min／max；顏色沒填時用 Hover 背景色（本外掛畫的子選項 hover 用淡一點的）。
	 *
	 * @param {string} hoverBg
	 * @returns {string[]}
	 */
	function readDetails( hoverBg ) {
		return DETAIL_NUMBERS.map( function ( row ) {
			var input = $( 'input[name="' + row[ 0 ] + '"]' );
			return '    ' + row[ 1 ] + ': ' + getNumber( row[ 0 ], parseFloat( input.attr( 'min' ) ), parseFloat( input.attr( 'max' ) ) ) + row[ 2 ] + ';';
		} ).concat( DETAIL_COLORS.map( function ( row ) {
			var unset = 'submenu_hover_bg' === row[ 0 ] && 'self' === settings.painter ? 'color-mix(in srgb, ' + hoverBg + ' 28%, transparent)' : hoverBg;
			return '    ' + row[ 1 ] + ': ' + ( getValue( row[ 0 ] ) || unset ) + ';';
		} ) );
	}

	/**
	 * 從 input 取值，若為空白則用預設值（跟存檔時一樣）
	 *
	 * @param {string} name
	 * @returns {string}
	 */
	function getValue( name ) {
		var val = ( $( 'input[name="' + name + '"]' ).val() || '' ).trim();
		return val ? val : ( defaults[ name ] || '' );
	}

	/**
	 * 從數字 input 取值，夾在範圍內；不是數字時用預設值
	 */
	function getNumber( name, min, max ) {
		return clamp( parseFloat( $( 'input[name="' + name + '"]' ).val() ), min, max, defaults[ name ] );
	}

	/**
	 * Clamp 數值至範圍內，NaN 則 fallback
	 */
	function clamp( v, min, max, fallback ) {
		if ( isNaN( v ) ) {
			return fallback;
		}
		return Math.max( min, Math.min( max, v ) );
	}

	/**
	 * 套用 / 移除 preview <style>
	 *
	 * v2.45.x：
	 *   - 預覽 CSS 只輸出 :root CSS variables
	 *   - body.ys-theme-active class toggle 由此處控制
	 *   - companion stylesheet (ys-ec-admin-theme-runtime.css) 已 enqueue，
	 *     會自動消費 variables；preview 改 variable 值即時生效
	 */
	function applyPreview() {
		previewBackground();

		// YS CART 的選單樣式沒有套用在這一頁（它的 CSS 也沒載入）：預覽不出來，畫面維持 WordPress 原生。
		if ( 'none' === settings.painter ) {
			return;
		}

		var cfg = readForm();
		var existing = document.getElementById( PREVIEW_STYLE_ID );

		if ( ! cfg.enabled ) {
			// 取消勾選 → 移除 preview style + body class，回到 WP 預設
			if ( existing && existing.parentNode ) {
				existing.parentNode.removeChild( existing );
			}
			document.body.classList.remove( 'ys-theme-active' );
			return;
		}

		// enabled → 加 body class（companion CSS 才會 match），寫入 variables
		document.body.classList.add( 'ys-theme-active' );

		var css = buildCss( cfg ) + '\n:root {\n' + readDetails( cfg.menu_hover_bg ).join( '\n' ) + '\n}';
		if ( 'ys_cart' === settings.painter ) {
			document.body.classList.add( 'ys-theme-details' );
		}
		if ( ! existing ) {
			existing = document.createElement( 'style' );
			existing.id = PREVIEW_STYLE_ID;
			document.head.appendChild( existing );
		}
		existing.textContent = css;
	}

	/**
	 * 「沒有套用選單樣式的後台頁也用這個顏色」另外有一條比較優先的樣式（YSWhiteLabelAdmin::print_admin_bg_style()），一起預覽。
	 */
	function previewBackground() {
		var style = document.getElementById( 'ys-admin-menu-admin-bg' );
		if ( ! $( 'input[name="admin_bg_everywhere"]' ).is( ':checked' ) ) {
			if ( style ) {
				style.textContent = '';
			}
			return;
		}
		if ( ! style ) {
			style = document.createElement( 'style' );
			style.id = 'ys-admin-menu-admin-bg';
			document.head.appendChild( style );
		}
		style.textContent = 'body.wp-admin{background-color:' + getValue( 'admin_main_bg' ) + ' !important;}';
	}

	/**
	 * v1.14.0：左側選單滑過與聚焦（淡色底）的字色，跟 YSAdminThemeRenderer::soft_hover_text() 同一套算法。
	 * 預覽一律輸出這個變數，才蓋得掉上次存檔印的那一份。
	 *
	 * @param {Object} c
	 * @returns {string}
	 */
	function softHoverText( c ) {
		var back = mix( c.menu_bg, c.menu_hover_bg, 0.22 );
		var now = contrast( rgb( c.menu_hover_text_color ), back );
		return now < 4.5 && contrast( rgb( c.menu_text_color ), back ) > now ? c.menu_text_color : c.menu_hover_text_color;
	}

	/**
	 * v1.15.0：目前頁、展開的那一列、子選單滑過與目前子選單的字色，跟 YSAdminThemeRenderer::output() 同一套算法。一律輸出，理由同上。
	 *
	 * @param {Object} c
	 * @returns {string[]}
	 */
	function solidTexts( c ) {
		var subHover = getValue( 'submenu_hover_bg' );
		return [
			[ 'current-text', rgb( getValue( 'current_bg' ) || c.menu_hover_bg ), c.menu_text_color ],
			[ 'opensub-text', rgb( getValue( 'opensub_bg' ) || c.menu_hover_bg ), c.menu_text_color ],
			[ 'submenu-hover-text', subHover ? rgb( subHover ) : mix( c.submenu_bg, c.menu_hover_bg, 0.28 ), c.submenu_text_color ],
			[ 'submenu-current-text', mix( c.submenu_bg, c.menu_hover_bg, 0.36 ), c.submenu_text_color ],
		].map( function ( row ) {
			return '    --ys-theme-' + row[ 0 ] + ': ' + readableText( row[ 1 ], c.menu_hover_text_color, row[ 2 ] ) + ';';
		} );
	}

	/**
	 * 在 back 這個底色上看得清楚的字色（YSAdminThemeRenderer::readable_text()）
	 */
	function readableText( back, hoverText, own ) {
		var texts = [ hoverText, own ];
		var steps = [ [ 4.5, texts ], [ 3, texts ], [ 4.5, [ '#1d2327', '#ffffff', '#000000' ] ] ];
		for ( var i = 0; i < steps.length; i++ ) {
			for ( var j = 0; j < steps[ i ][ 1 ].length; j++ ) {
				if ( contrast( rgb( steps[ i ][ 1 ][ j ] ), back ) >= steps[ i ][ 0 ] ) {
					return steps[ i ][ 1 ][ j ];
				}
			}
		}
		return hoverText;
	}

	/**
	 * over 以 part 的比例疊在 under 上面
	 */
	function mix( under, over, part ) {
		var top = rgb( over );
		return rgb( under ).map( function ( v, i ) {
			return Math.round( v + ( top[ i ] - v ) * part );
		} );
	}

	/**
	 * 色碼（3 碼或 6 碼）轉成 [ r, g, b ]
	 */
	function rgb( hex ) {
		var h = hex.replace( '#', '' );
		h = 3 === h.length ? h.replace( /./g, '$&$&' ) : h;
		return [ 0, 2, 4 ].map( function ( i ) {
			return parseInt( h.substr( i, 2 ), 16 );
		} );
	}

	/**
	 * 兩個顏色的對比（WCAG 2）
	 */
	function contrast( a, b ) {
		var light = [ a, b ].map( function ( c ) {
			var v = c.map( function ( n ) {
				n = n / 255;
				return n <= 0.04045 ? n / 12.92 : Math.pow( ( n + 0.055 ) / 1.055, 2.4 );
			} );
			return 0.2126 * v[ 0 ] + 0.7152 * v[ 1 ] + 0.0722 * v[ 2 ];
		} );
		return ( Math.max( light[ 0 ], light[ 1 ] ) + 0.05 ) / ( Math.min( light[ 0 ], light[ 1 ] ) + 0.05 );
	}

	/**
	 * 從設定 cfg 建構 CSS 文字（與 PHP renderer 1:1 對齊）
	 *
	 * v2.45.x：只輸出 :root CSS variables，無 cascade override。
	 * 實際樣式由 ys-ec-admin-theme-runtime.css 透過 body.ys-theme-active 消費。
	 *
	 * @param {Object} c
	 * @returns {string}
	 */
	function buildCss( c ) {
		return [
			':root {',
			'    --ys-theme-admin-main-bg: ' + c.admin_main_bg + ';',
			'    --ys-theme-admin-bar-bg: ' + c.admin_bar_bg + ';',
			'    --ys-theme-admin-bar-text: ' + c.admin_bar_text_color + ';',
			'    --ys-theme-menu-bg: ' + c.menu_bg + ';',
			'    --ys-theme-menu-text: ' + c.menu_text_color + ';',
			'    --ys-theme-menu-icon-color: ' + c.menu_icon_color + ';',
			'    --ys-theme-submenu-bg: ' + c.submenu_bg + ';',
			'    --ys-theme-submenu-text: ' + c.submenu_text_color + ';',
			'    --ys-theme-hover-bg: ' + c.menu_hover_bg + ';',
			'    --ys-theme-hover-text: ' + c.menu_hover_text_color + ';',
			'    --ys-theme-hover-soft-text: ' + softHoverText( c ) + ';',
			solidTexts( c ).join( '\n' ),
			'    --ys-theme-menu-font-size: ' + c.menu_font_size + 'px;',
			'    --ys-theme-menu-line-height: ' + c.menu_line_height + ';',
			'    --ys-theme-submenu-font-size: ' + c.submenu_font_size + 'px;',
			'    --ys-theme-submenu-line-height: ' + c.submenu_line_height + ';',
			'}',
		].join( '\n' );
	}

	// v2.39.16 P3-B：把 admin-theme.php inline onclick confirm 搬進 JS module，集中行為。
	// 監聽任何 [data-ys-confirm] 元素的 click → 跳 confirm dialog；使用者按取消 → preventDefault。
	// 範例：<button data-ys-confirm="確定要重設？">重設</button>
	$( document ).on( 'click', '[data-ys-confirm]', function ( e ) {
		var msg = $( this ).attr( 'data-ys-confirm' ) || '確定要執行此操作？';
		if ( ! window.confirm( msg ) ) {
			e.preventDefault();
			return false;
		}
		return true;
	} );

}( jQuery ) );
