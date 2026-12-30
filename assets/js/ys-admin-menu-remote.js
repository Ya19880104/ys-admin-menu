/**
 * 「操作歷史 › 遠端備份」分頁（v1.13.0）。
 *
 * 按鈕本來就能用一般表單送出；這支把它改成不換頁：送出、換掉畫面上會變的那幾塊、在右下角提示結果。
 * - 立即上傳：一次做十幾秒，沒做完就接著要，直到補完。
 * - 連線 Google：每隔幾秒問一次店家輸入好了沒，好了就重新整理。
 */
( function () {
	'use strict';

	var root = document.getElementById( 'ys-am-remote' );
	if ( ! root || ! window.fetch || ! window.FormData ) {
		return;
	}
	var form  = document.getElementById( 'ys-am-remote-form' );
	var busy  = false;
	var timer = 0;
	var asked = false; // 背景正在問 Google
	var held  = null;  // 背景還在問的時候按下的按鈕
	var toast = window.ysAdminMenuToast; // 右下角的提示（ys-admin-menu-toast.js）
	var keep  = document.getElementById( 'ys-am-remote-keep' );
	var days  = form.elements.keep_days;
	var wrong = document.getElementById( 'ys-am-remote-days-error' );
	var port  = form.elements[ 'ftp[port]' ];
	var used  = port.value; // 上一次填對的連接埠

	/* ───── 送出 ───── */

	function send( data ) {
		return window.fetch( root.dataset.ajax, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.data ) {
				throw new Error( 'reply' );
			}
			if ( ! json.success ) {
				return { ok: false, message: json.data.message || '', error: '', html: null };
			}
			return json.data;
		} );
	}

	function redraw( html, only ) {
		Object.keys( html || {} ).forEach( function ( name ) {
			if ( only && -1 === only.indexOf( name ) ) {
				return;
			}
			var part = root.querySelector( '[data-part="' + name + '"]' );
			if ( part ) {
				part.innerHTML = html[ name ]; // 伺服器端的樣板已經逐欄跳脫
			}
		} );
		prepare();
	}

	/** 上傳與測試都可能要等很久：按鈕顯示進行中，其他送出按鈕先不能按。 */
	function lock( button, on ) {
		busy = on;
		if ( button ) {
			button.classList.toggle( 'is-loading', on );
			button.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}
		root.querySelectorAll( 'button[type="submit"]' ).forEach( function ( other ) {
			if ( other !== button ) {
				other.disabled = on;
			}
		} );
	}

	function failed() {
		toast( '沒有收到網站的回應，請重新整理後再試一次', 'danger', true );
	}

	function submit( source, button ) {
		var action = button ? button.value : 'save';
		var data   = new FormData( source );
		data.set( 'do', action );
		window.clearTimeout( timer );
		toast.clear(); // 上一次的結果不要留到這一次
		lock( button, true );
		if ( 'google_poll' === action && asked ) { // 等背景那一次的結果：另外再問一次會看不到它說的原因
			held = button;
			return;
		}
		if ( 'run' === action ) {
			upload( data, button, 0 );
			return;
		}
		send( data ).then( function ( result ) {
			lock( button, false );
			if ( result.reload ) {
				window.location.reload();
				return;
			}
			redraw( result.html );
			toast( result.message, result.pending ? 'warning' : ( result.ok ? 'success' : 'danger' ), ! result.ok && ! result.html );
			if ( 'save' === action || 'test' === action ) {
				stored( data, result );
			}
			if ( result.typed ) {
				retype( data );
			}
		} ).catch( function () {
			lock( button, false );
			failed();
		} );
	}

	/** 存好之後：密碼欄清空，改成顯示「已設定」。 */
	function stored( data, result ) {
		if ( ! result.html ) {
			return;
		}
		form.querySelectorAll( 'input[type="password"]' ).forEach( function ( input ) {
			var hint          = result.secrets ? result.secrets[ input.name ] : '';
			input.value       = '';
			input.placeholder = hint || '';
		} );
		Object.keys( result.values || {} ).forEach( function ( name ) {
			var input = form.elements[ name ];
			if ( input && data.get( name ) === input.value ) { // 等待時又改過的欄位不蓋掉
				input.value = result.values[ name ];
			}
		} );
		custom();
	}

	/** 用戶端 ID 沒有存：剛才打的字放回去，不用整組重貼。 */
	function retype( data ) {
		[ 'google[client]', 'google_client_secret' ].forEach( function ( name ) {
			var input = form.elements[ name ];
			if ( input && null !== data.get( name ) ) {
				input.value = data.get( name );
			}
		} );
	}

	/* ───── 自訂保留天數 ───── */

	/** 選「自訂天數」才檢查那一格：藏起來的欄位不可以擋住儲存。 */
	function custom() {
		var on        = 'custom' === keep.value;
		days.disabled = ! on;
		days.required = on;
		if ( ! on || days.validity.valid ) {
			mark( false );
		}
	}

	function mark( on ) {
		wrong.hidden = ! on;
		days.setAttribute( 'aria-invalid', on ? 'true' : 'false' );
	}

	days.min = 1;
	days.max = days.dataset.max;
	keep.addEventListener( 'change', custom );
	days.addEventListener( 'input', custom );
	days.addEventListener( 'invalid', function ( event ) { // 換成欄位下面的紅字，不用瀏覽器的泡泡
		event.preventDefault();
		mark( true );
		days.focus();
	} );

	/* ───── FTP 連接埠 ───── */

	/** 填錯之後又換到別的目的地：改回上一次填對的。藏起來的欄位不可以擋住儲存。 */
	form.addEventListener( 'change', function () {
		if ( port.validity.valid ) {
			used = port.value;
		} else if ( 'ftp' !== form.elements.target.value ) {
			port.value = used;
		}
	} );
	port.min = 1;
	port.max = port.dataset.max;

	/** 立即上傳：沒補完就接著做，按鈕旁邊的那行字會跟著更新。 */
	function upload( data, button, total ) {
		send( data ).then( function ( result ) {
			total += result.done || 0;
			if ( result.ok && result.left > 0 && result.done > 0 ) {
				var line = root.querySelector( '.ys-am-remote__line' );
				if ( line ) {
					line.textContent = '正在上傳，已完成 ' + total + ' 天，還有 ' + result.left + ' 天';
				}
				data.delete( 'first' );
				upload( data, button, total );
				return;
			}
			lock( button, false );
			redraw( result.html, [ 'log' ] );
			toast( result.message, result.ok ? 'success' : 'danger', ! result.ok && ! result.html );
		} ).catch( function () {
			lock( button, false );
			failed();
		} );
	}

	/* ───── 連線 Google ───── */

	function wait() {
		var box = root.querySelector( '[data-google-waiting]' );
		window.clearTimeout( timer );
		if ( ! box ) {
			return;
		}
		timer = window.setTimeout( function () {
			if ( busy ) {
				wait();
				return;
			}
			var data = new FormData( form );
			data.set( 'do', 'google_poll' );
			asked = true;
			send( data ).then( function ( result ) {
				var pressed = release();
				if ( result.reload ) {
					window.location.reload();
					return;
				}
				if ( result.pending ) {
					if ( pressed ) {
						toast( result.message, 'warning' );
					}
					wait();
					return;
				}
				redraw( result.html );
				toast( result.message, 'danger', ! result.html );
			} ).catch( function () {
				if ( release() ) {
					failed();
				}
				wait();
			} );
		}, Math.max( 5, parseInt( box.dataset.interval, 10 ) || 5 ) * 1000 );
	}

	/** 背景問完了：有按鈕在等的話放開它。 */
	function release() {
		var button = held;
		asked = false;
		held  = null;
		if ( button ) {
			lock( button, false );
		}
		return null !== button;
	}

	/** 每次換過畫面都要做的。 */
	function prepare() {
		if ( window.navigator.clipboard ) {
			root.querySelectorAll( '[data-copy]' ).forEach( function ( button ) {
				button.hidden = false;
			} );
		}
		wait();
	}

	root.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( ! busy ) {
			submit( event.target, event.submitter );
		}
	} );

	root.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-copy]' );
		if ( button ) {
			window.navigator.clipboard.writeText( root.querySelector( button.dataset.copy ).textContent ).then( function () {
				toast( '已複製' );
			} );
		}
	} );

	toast( root.dataset.toast, root.dataset.toastType );
	custom();
	prepare();
}() );
