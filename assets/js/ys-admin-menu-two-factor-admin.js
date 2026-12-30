/**
 * YS Admin Menu v1.13.0：兩步驟登入的設定頁、使用者頁，與緩衝中的精靈外框。
 *
 * 設定精靈本身（選方式、掃碼、備援碼）是另一支程式；它在整個做完時對 document 發 ys2fa:done，這裡只負責接下來要做的事。
 */
( function ( document, window ) {
	'use strict';

	var $ = function ( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	};

	// 右下角的提示在 ys-admin-menu-toast.js。網址上的代碼用完就拿掉，重新整理不會再跳一次同樣的提示。
	if ( document.querySelector( '.ys-admin-toasts' ) && window.history.replaceState && window.URL ) {
		var here = new window.URL( window.location.href );
		here.searchParams.delete( 'done' );
		here.searchParams.delete( 'error' );
		window.history.replaceState( null, '', here.toString() );
	}

	/* ─── 設定頁 ─── */

	var roles = document.querySelector( '[data-ys-am-2fa-roles]' );
	if ( roles ) {
		$( 'input[name="tf[scope]"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				roles.hidden = 'custom' !== radio.value;
			} );
		} );
		$( 'tr', roles ).forEach( function ( row ) {
			var hint = row.querySelector( '[data-ys-am-2fa-member-hint]' );
			if ( hint ) {
				row.addEventListener( 'change', function ( event ) {
					hint.hidden = 'required' !== event.target.value;
				} );
			}
		} );
	}

	var firstError = document.querySelector( '.ys-am-2fa-form [role="alert"]' );
	if ( firstError ) {
		firstError.scrollIntoView( { block: 'center' } );
	}

	/* ─── 使用者頁：展開一列的動作 ─── */

	$( '[data-ys-am-2fa-more]' ).forEach( function ( button ) {
		var more = document.getElementById( button.getAttribute( 'aria-controls' ) );
		button.addEventListener( 'click', function () {
			more.hidden = ! more.hidden;
			button.setAttribute( 'aria-expanded', more.hidden ? 'false' : 'true' );
		} );
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( 'button[data-confirm]' ) : null;
		if ( button && ! window.confirm( button.getAttribute( 'data-confirm' ) ) ) {
			event.preventDefault();
		}
	} );

	/* ─── 先設定好自己：做完就把管理員存成必須 ─── */

	var apply = document.querySelector( '[data-ys-am-2fa-apply]' );
	if ( apply && document.querySelector( '[data-ys-am-2fa-setup]' ) ) {
		document.addEventListener( 'ys2fa:done', function () {
			apply.submit();
		} );
	}

	/* ─── 緩衝中：角落的精靈 ─── */

	var dialog = document.querySelector( '[data-ys-am-2fa-dialog]' );
	if ( ! dialog ) {
		return;
	}
	var later   = dialog.querySelector( '[data-ys-am-2fa-later]' );
	var body    = dialog.querySelector( '[data-ys-am-2fa-body]' );
	var open    = dialog.querySelector( '[data-ys-am-2fa-open]' );
	var content = document.getElementById( 'wpbody-content' );
	var oldPad  = content ? content.style.paddingBottom : '';
	var watcher = null;

	/**
	 * 不遮住頁面上的東西：頁面底部多留跟這一塊一樣高的空白，最後面的按鈕也捲得上來；
	 * 頁面有固定在底部的儲存列時，這一塊放在它的上面。
	 */
	function place() {
		var bar  = document.querySelector( '#wpbody-content .ys-admin-savebar' );
		var lift = 0;
		if ( bar && bar.offsetParent !== null ) {
			lift = bar.offsetHeight;
		}
		dialog.style.setProperty( '--ys-am-2fa-lift', lift + 'px' );
		if ( content ) {
			content.style.paddingBottom = ( dialog.offsetHeight + lift + 48 ) + 'px';
		}
	}

	function remove() {
		if ( watcher ) {
			watcher.disconnect();
		}
		window.removeEventListener( 'resize', place );
		document.removeEventListener( 'keydown', onKey );
		if ( content ) {
			content.style.paddingBottom = oldPad;
		}
		if ( dialog.parentNode ) {
			dialog.parentNode.removeChild( dialog );
		}
	}

	function putOff() {
		var data = new window.FormData( later );
		window.fetch( later.getAttribute( 'data-ajax' ), { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				// 沒有記下來（例如頁面放太久）：改用一般送出，讓使用者看得到原因。
				later.submit();
				return;
			}
			remove();
		} ).catch( function () {
			// 斷線：先收起來，下一頁會再出現。
			remove();
		} );
	}

	function onKey( event ) {
		if ( 'Escape' !== event.key || event.defaultPrevented ) {
			return;
		}
		// 正在存備援碼：收掉就看不到了，要按「完成」才收。
		if ( dialog.querySelector( '[data-ys2fa-step="backup"]' ) ) {
			return;
		}
		// 只在焦點在這一塊裡、或沒有在任何欄位與其他視窗裡時才收，不搶頁面上其他東西的 Esc。
		var active = document.activeElement;
		if ( dialog.contains( active ) || ! active || active === document.body ) {
			putOff();
		}
	}

	later.addEventListener( 'submit', function ( event ) {
		if ( window.fetch && window.FormData ) {
			event.preventDefault();
			putOff();
		}
	} );
	document.addEventListener( 'ys2fa:later', putOff );
	document.addEventListener( 'keydown', onKey );
	document.addEventListener( 'ys2fa:done', function () {
		remove();
		$( '.ys-am-2fa-line' ).forEach( function ( line ) {
			line.parentNode.removeChild( line );
		} );
	} );

	// 手機上先只佔一小條，按「現在設定」才展開。
	if ( open && body && window.matchMedia( '(max-width: 782px)' ).matches ) {
		body.hidden = true;
		open.hidden = false;
		open.addEventListener( 'click', function () {
			body.hidden = false;
			open.hidden = true;
			place();
			var first = body.querySelector( 'input:not([type="hidden"]), button, a[href], select' );
			if ( first ) {
				first.focus();
			}
		} );
	}

	place();
	window.addEventListener( 'resize', place );
	if ( window.ResizeObserver ) {
		watcher = new window.ResizeObserver( place );
		watcher.observe( dialog );
	}
}( document, window ) );
