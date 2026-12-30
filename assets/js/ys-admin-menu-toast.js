/**
 * YS Admin Menu v1.13.0：右下角的提示。樣式在中央樣式的 .ys-admin-toasts。
 *
 * - 頁面印好的（YSAdminUi::toast()）：接上關閉鈕；成功的過幾秒自己消失，出錯的留著等人關。
 * - 其他程式要顯示時：ysAdminMenuToast( 文字, 'success'／'warning'／'danger', 要不要留著 )；ysAdminMenuToast.clear() 收掉畫面上的。
 */
( function ( window, document ) {
	'use strict';

	var OK_MS  = 5000;
	var BAD_MS = 8000;

	function icon( name ) {
		var mark       = document.createElement( 'span' );
		mark.className = 'dashicons dashicons-' + name;
		mark.setAttribute( 'aria-hidden', 'true' );
		return mark;
	}

	/** ms 是 0＝留著等人關。 */
	function watch( toast, ms ) {
		function close() {
			toast.remove();
		}
		toast.querySelector( '.ysca-toast__close' ).addEventListener( 'click', close );
		if ( ms > 0 ) {
			window.setTimeout( close, ms );
		}
	}

	/** @param {boolean} [stay] 畫面上沒有別的地方寫原因時，留著等人關；有原位紅字的會自己收掉，才不會一直蓋住那行字。 */
	function show( text, type, stay ) {
		if ( ! text ) {
			return;
		}
		var region = document.querySelector( '.ys-admin-toasts' );
		if ( ! region ) {
			region           = document.createElement( 'div' );
			region.className = 'ysca-toast-region ys-admin-toasts';
			document.body.appendChild( region );
		}
		var bad   = 'danger' === type;
		var toast = document.createElement( 'div' );
		var label = document.createElement( 'span' );
		var close = document.createElement( 'button' );

		toast.className   = 'ysca-toast ysca-toast--' + ( type || 'success' );
		label.textContent = text;
		close.type        = 'button';
		close.className   = 'ysca-toast__close';
		close.setAttribute( 'aria-label', '關閉提示' );
		close.appendChild( icon( 'no-alt' ) );
		toast.setAttribute( 'role', bad ? 'alert' : 'status' );
		toast.appendChild( icon( bad || 'warning' === type ? 'warning' : 'yes-alt' ) );
		toast.appendChild( label );
		toast.appendChild( close );
		region.appendChild( toast );
		watch( toast, stay ? 0 : ( bad ? BAD_MS : OK_MS ) );
	}

	show.clear = function () {
		document.querySelectorAll( '.ys-admin-toasts .ysca-toast' ).forEach( function ( toast ) {
			toast.remove();
		} );
	};

	document.querySelectorAll( '.ys-admin-toasts .ysca-toast' ).forEach( function ( toast ) {
		watch( toast, toast.classList.contains( 'ysca-toast--success' ) ? OK_MS : 0 );
	} );

	window.ysAdminMenuToast = show;
}( window, document ) );
