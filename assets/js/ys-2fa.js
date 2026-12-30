/**
 * 兩步驟登入的畫面（v1.13.0）：第二步頁、設定精靈、自己的設定、登入頁的通行密鑰按鈕，以及給結帳頁等
 * 前端登入視窗用的 window.YsEcSecondStep.mount()。
 *
 * 沒有這支程式時表單照樣能用（通行密鑰除外）；這裡只做瀏覽器才做得到的事：通行密鑰、QR code、倒數、
 * 複製下載、不換頁更新。不連到別的網站；驗證碼與秘鑰不寫進主控台、網址或瀏覽器的儲存空間。
 */
( function ( window, document ) {
	'use strict';

	var TEXT = {
		busy: '處理中…',
		wait: '%s 秒後可以重寄',
		network: '連不上網站，請檢查網路再試一次。',
		cancelled: '沒有完成。可以再試一次，或換一種方式。',
		cancelledCreate: '沒有完成，通行密鑰還沒建立。可以再按一次，或換一種方式。',
		cancelledSignin: '沒有完成。可以再試一次，或用密碼登入。',
		duplicate: '這支裝置已經建立過通行密鑰了，換一支裝置再新增。',
		insecure: '這個網址不能用通行密鑰，請換一種方式。',
		unsupported: '這個瀏覽器不支援通行密鑰，請換一種方式。',
		unsupportedLogin: '這個帳號用通行密鑰驗證，但這個瀏覽器不支援。請換一個瀏覽器或裝置登入。',
		unsupportedShort: '這個瀏覽器不支援，換一個瀏覽器或裝置才能設定。',
		copied: '已複製',
		copyFailed: '沒有複製成功，請自己選起來複製。',
		downloaded: '已下載，請放到安全的地方。',
		qrFailed: 'QR code 沒有顯示出來，請用下面的金鑰手動輸入。',
		code: '輸入驗證碼',
		codeTotp: '打開手機的驗證器 App，輸入 6 位數字',
		codeEmail: '輸入信裡的 6 位數字',
		codeBackup: '輸入一組備援碼',
		backupHint: '每一組只能用一次。備援碼也找不到時，請網站管理員幫你重設。',
		mail: '驗證碼已經寄到 %s，10 分鐘內有效。沒看到的話，也找一下垃圾信件。',
		mailing: '正在寄驗證碼…',
		mailAgain: '再寄一次',
		resend: '重寄驗證碼',
		passkey: '用指紋、臉部或裝置的 PIN 確認是你本人。',
		passkeyButton: '用通行密鑰驗證',
		tryAgain: '再試一次',
		verify: '驗證',
		remember: '這台裝置 %s 天內不用再驗證',
		useTotp: '改用驗證器 App',
		usePasskey: '改用通行密鑰',
		useEmail: '改用 Email 驗證碼',
		useBackup: '改用備援碼',
		cancel: '取消，回到登入',
		back: '回到登入',
		expired: '等太久了，請重新登入。'
	};

	function each( root, selector, fn ) {
		Array.prototype.forEach.call( root.querySelectorAll( selector ), fn );
	}

	function format( text, value ) {
		return text.replace( '%s', String( value ) );
	}

	function emit( name, detail ) {
		document.dispatchEvent( new CustomEvent( name, { detail: detail || {} } ) );
	}

	/* ─────────────────────────── 通行密鑰 ─────────────────────────── */

	function supported() {
		return !! ( window.isSecureContext && window.PublicKeyCredential && navigator.credentials && navigator.credentials.get );
	}

	function toBytes( text ) {
		var raw = window.atob( String( text ).replace( /-/g, '+' ).replace( /_/g, '/' ) );
		var out = new Uint8Array( raw.length );
		for ( var i = 0; i < raw.length; i++ ) {
			out[ i ] = raw.charCodeAt( i );
		}
		return out;
	}

	function toText( buffer ) {
		var bytes = new Uint8Array( buffer );
		var raw = '';
		for ( var i = 0; i < bytes.length; i++ ) {
			raw += String.fromCharCode( bytes[ i ] );
		}
		return window.btoa( raw ).replace( /\+/g, '-' ).replace( /\//g, '_' ).replace( /=+$/, '' );
	}

	function withIds( list ) {
		return ( list || [] ).map( function ( item ) {
			return Object.assign( {}, item, { id: toBytes( item.id ) } );
		} );
	}

	/** 問瀏覽器。mode：get（驗證）／create（建立）。結果是可以送出去的文字。 */
	function askPasskey( mode, options ) {
		if ( ! supported() ) {
			return Promise.reject( new Error( TEXT.unsupported ) );
		}
		var publicKey;
		try {
			publicKey = Object.assign( {}, options, { challenge: toBytes( options.challenge ) } );
			if ( 'create' === mode ) {
				publicKey.user = Object.assign( {}, options.user, { id: toBytes( options.user.id ) } );
				publicKey.excludeCredentials = withIds( options.excludeCredentials );
			} else {
				publicKey.allowCredentials = withIds( options.allowCredentials );
			}
		} catch ( error ) {
			return Promise.reject( new Error( TEXT.cancelled ) );
		}
		return navigator.credentials[ mode ]( { publicKey: publicKey } ).then( function ( result ) {
			if ( ! result ) {
				throw new Error( TEXT.cancelled );
			}
			var from = result.response;
			var response = { clientDataJSON: toText( from.clientDataJSON ) };
			if ( 'create' === mode ) {
				response.attestationObject = toText( from.attestationObject );
				response.transports = from.getTransports ? from.getTransports() : [];
			} else {
				response.authenticatorData = toText( from.authenticatorData );
				response.signature = toText( from.signature );
				response.userHandle = from.userHandle ? toText( from.userHandle ) : '';
			}
			return JSON.stringify( { id: toText( result.rawId ), type: result.type, response: response } );
		} );
	}

	/** 瀏覽器給的錯誤是英文，換成看得懂的。 */
	function passkeyMessage( error, cancelled ) {
		switch ( error && error.name ) {
			case 'InvalidStateError':
				return TEXT.duplicate;
			case 'SecurityError':
				return TEXT.insecure;
			case 'NotSupportedError':
				return TEXT.unsupported;
			case 'Error':
				return error.message;
		}
		return cancelled;
	}

	/* ─────────────────────────── 表單 ─────────────────────────── */

	function showError( root, message ) {
		var box = root.querySelector( '[data-ys2fa-error]' );
		if ( ! box ) {
			return;
		}
		box.textContent = message;
		box.hidden = '' === message;
	}

	/** 送出中：按鈕停用。晚一步才停用，瀏覽器要先把「按了哪一顆」收進表單。 */
	function setBusy( form, busy ) {
		form.toggleAttribute( 'data-ys2fa-busy', busy );
		window.setTimeout( function () {
			var on = form.hasAttribute( 'data-ys2fa-busy' );
			form.setAttribute( 'aria-busy', on ? 'true' : 'false' );
			each( form, 'button', function ( button ) {
				button.disabled = on || button.hasAttribute( 'data-ys2fa-waiting' );
			} );
		}, 0 );
	}

	/** 用程式送出，帶上按鈕的名稱與值。 */
	function submitAs( form, name, value ) {
		var button = document.createElement( 'button' );
		button.type = 'submit';
		button.name = name;
		button.value = value;
		button.formNoValidate = true;
		button.hidden = true;
		form.appendChild( button );
		button.click();
		button.remove();
	}

	function countdown( button ) {
		var text = button.parentNode.querySelector( '[data-ys2fa-wait-text]' );
		var end = Date.now() + 1000 * Number( button.getAttribute( 'data-ys2fa-wait' ) );
		button.setAttribute( 'data-ys2fa-waiting', '' );
		button.disabled = true;
		( function tick() {
			var left = Math.ceil( ( end - Date.now() ) / 1000 );
			if ( ! button.isConnected ) {
				return;
			}
			if ( left > 0 ) {
				if ( text ) {
					text.textContent = format( TEXT.wait, left );
				}
				window.setTimeout( tick, 1000 );
				return;
			}
			button.removeAttribute( 'data-ys2fa-waiting' );
			button.disabled = !! button.closest( '[data-ys2fa-busy]' );
			if ( text ) {
				text.textContent = '';
			}
		}() );
	}

	function passkeyButton( button ) {
		var form = button.form;
		var mode = button.getAttribute( 'data-ys2fa-passkey' );
		if ( ! supported() ) {
			button.disabled = true;
			button.setAttribute( 'data-ys2fa-waiting', '' );
			showError( form, TEXT.unsupported );
			return;
		}
		button.addEventListener( 'click', function () {
			showError( form, '' );
			setBusy( form, true );
			askPasskey( mode, JSON.parse( button.getAttribute( 'data-ys2fa-options' ) ) ).then( function ( result ) {
				form.removeAttribute( 'data-ys2fa-busy' );
				form.elements.ys2fa_passkey.value = result;
				submitAs( form, button.getAttribute( 'data-ys2fa-do-name' ), button.getAttribute( 'data-ys2fa-do-value' ) );
			}, function ( error ) {
				setBusy( form, false );
				showError( form, passkeyMessage( error, 'create' === mode ? TEXT.cancelledCreate : TEXT.cancelled ) );
			} );
		} );
	}

	/* ─────────────────────────── QR code、備援碼 ─────────────────────────── */

	var qrLoading = null;

	/** 用到才載入，檔案在自己的網站上。 */
	function loadQr( src ) {
		if ( window.qrcode ) {
			return Promise.resolve();
		}
		if ( ! qrLoading ) {
			qrLoading = new Promise( function ( resolve, reject ) {
				var script = document.createElement( 'script' );
				script.src = src;
				script.onload = resolve;
				script.onerror = function () {
					qrLoading = null;
					reject( new Error( 'qr' ) );
				};
				document.head.appendChild( script );
			} );
		}
		return qrLoading;
	}

	function drawQr( box ) {
		loadQr( box.getAttribute( 'data-src' ) ).then( function () {
			var code = window.qrcode( 0, 'L' );
			code.addData( box.getAttribute( 'data-uri' ) );
			code.make();
			var size = code.getModuleCount();
			var path = '';
			for ( var row = 0; row < size; row++ ) {
				for ( var col = 0; col < size; col++ ) {
					if ( code.isDark( row, col ) ) {
						path += 'M' + ( col + 4 ) + ' ' + ( row + 4 ) + 'h1v1h-1z';
					}
				}
			}
			var ns = 'http://www.w3.org/2000/svg';
			var svg = document.createElementNS( ns, 'svg' );
			var dots = document.createElementNS( ns, 'path' );
			svg.setAttribute( 'viewBox', '0 0 ' + ( size + 8 ) + ' ' + ( size + 8 ) );
			svg.setAttribute( 'role', 'img' );
			svg.setAttribute( 'aria-label', box.getAttribute( 'data-label' ) );
			svg.setAttribute( 'shape-rendering', 'crispEdges' );
			dots.setAttribute( 'd', path );
			svg.appendChild( dots );
			box.textContent = '';
			box.appendChild( svg );
			box.hidden = false;
		} ).catch( function () {
			box.textContent = TEXT.qrFailed;
			box.classList.add( 'ys2fa-qr--failed' );
			box.hidden = false;
		} );
	}

	/** 複製。沒有 HTTPS 的網站沒有 navigator.clipboard，用選取的方式。 */
	function copy( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		return new Promise( function ( resolve, reject ) {
			var area = document.createElement( 'textarea' );
			area.value = text;
			area.className = 'ys2fa-offscreen';
			document.body.appendChild( area );
			area.select();
			var done = document.execCommand( 'copy' );
			area.remove();
			return done ? resolve() : reject( new Error( 'copy' ) );
		} );
	}

	function copyButton( button ) {
		var label = button.textContent;
		button.hidden = false;
		button.addEventListener( 'click', function () {
			copy( button.parentNode.querySelector( '[data-ys2fa-copy-source]' ).textContent.replace( /\s/g, '' ) ).then( function () {
				button.textContent = TEXT.copied;
			}, function () {
				button.textContent = TEXT.copyFailed;
			} ).then( function () {
				window.setTimeout( function () {
					button.textContent = label;
				}, 2500 );
			} );
		} );
	}

	function backupTool( button ) {
		var box = button.form.querySelector( '[data-ys2fa-codes]' );
		var status = button.form.querySelector( '[data-ys2fa-tool-status]' );
		function text() {
			var lines = [ box.getAttribute( 'data-title' ), '' ];
			each( box, 'li', function ( item ) {
				lines.push( item.textContent.trim() );
			} );
			return lines.join( '\r\n' ) + '\r\n';
		}
		button.addEventListener( 'click', function () {
			switch ( button.getAttribute( 'data-ys2fa-backup' ) ) {
				case 'copy':
					copy( text() ).then( function () {
						status.textContent = TEXT.copied;
					}, function () {
						status.textContent = TEXT.copyFailed;
					} );
					break;
				case 'download':
					var link = document.createElement( 'a' );
					// 檔頭加 BOM，Windows 的記事本才不會把中文標題看成亂碼。
					link.href = URL.createObjectURL( new Blob( [ '\ufeff' + text() ], { type: 'text/plain;charset=utf-8' } ) );
					link.download = box.getAttribute( 'data-file' );
					document.body.appendChild( link );
					link.click();
					link.remove();
					window.setTimeout( function () {
						URL.revokeObjectURL( link.href );
					}, 1000 );
					status.textContent = TEXT.downloaded;
					break;
				case 'print':
					printCodes( box );
			}
		} );
	}

	/** 只印備援碼：複製一份放到最外層，列印樣式把其他的藏起來。 */
	function printCodes( box ) {
		var sheet = box.cloneNode( true );
		sheet.className = 'ys2fa-sheet';
		sheet.removeAttribute( 'data-ys2fa-codes' );
		document.body.appendChild( sheet );
		document.documentElement.classList.add( 'ys2fa-printing' );
		window.addEventListener( 'afterprint', function done() {
			window.removeEventListener( 'afterprint', done );
			document.documentElement.classList.remove( 'ys2fa-printing' );
			sheet.remove();
		} );
		window.print();
	}

	/* ─────────────────────────── 自己的設定：不換頁更新 ─────────────────────────── */

	function toast( message ) {
		each( document, '.ys2fa-toast', function ( old ) {
			old.remove();
		} );
		var box = document.createElement( 'div' );
		box.className = 'ys2fa-toast';
		box.setAttribute( 'role', 'status' );
		document.body.appendChild( box );
		// 先放進頁面再寫字，螢幕報讀軟體才會唸。
		window.setTimeout( function () {
			box.textContent = message;
			box.classList.add( 'is-shown' );
		}, 30 );
		window.setTimeout( function () {
			box.remove();
		}, 5000 );
	}

	/** 成功的訊息改成右下角的提示；錯誤留在原地。 */
	function flash( panel ) {
		each( panel, '[data-ys2fa-flash="ok"]', function ( line ) {
			toast( line.textContent );
			line.remove();
		} );
	}

	function send( form, panel, button ) {
		var data = new URLSearchParams( new FormData( form ) );
		if ( button && button.name ) {
			data.append( button.name, button.value );
		}
		data.append( 'ys2fa_ajax', '1' );
		setBusy( form, true );
		return window.fetch( form.getAttribute( 'action' ), { method: 'POST', credentials: 'same-origin', body: data } ).then( function ( response ) {
			return response.json().catch( function () {
				return null;
			} );
		} ).then( function ( result ) {
			if ( ! result || ! result.success ) {
				throw new Error( result && result.data && result.data.message ? result.data.message : TEXT.network );
			}
			replace( panel, result.data.html );
			if ( result.data.done ) {
				emit( 'ys2fa:done', { method: result.data.method } );
			}
		} ).catch( function ( error ) {
			setBusy( form, false );
			panelError( panel, form, 'TypeError' === error.name ? TEXT.network : error.message );
		} );
	}

	function panelError( panel, form, message ) {
		if ( form.querySelector( '[data-ys2fa-error]' ) ) {
			showError( form, message );
			return;
		}
		each( panel, '[data-ys2fa-flash]', function ( line ) {
			line.remove();
		} );
		var line = document.createElement( 'p' );
		line.className = 'ys2fa-error';
		line.setAttribute( 'role', 'alert' );
		line.setAttribute( 'data-ys2fa-flash', 'error' );
		line.textContent = message;
		panel.insertBefore( line, panel.firstChild );
	}

	/** 內容由自己的網站產生、已經跳脫過。 */
	function replace( panel, html ) {
		var holder = document.createElement( 'div' );
		holder.innerHTML = html;
		var fresh = holder.firstElementChild;
		if ( ! fresh ) {
			throw new Error( TEXT.network );
		}
		panel.replaceWith( fresh );
		init( fresh );
		var target = fresh.querySelector( 'input:not([type="hidden"]):not([type="checkbox"])' );
		if ( ! target ) {
			fresh.tabIndex = -1;
			target = fresh;
		}
		target.focus( { preventScroll: true } );
		var top = fresh.getBoundingClientRect().top;
		if ( top < 0 || top > window.innerHeight / 2 ) {
			fresh.scrollIntoView( { block: 'start' } );
		}
	}

	/* ─────────────────────────── 用通行密鑰登入 ─────────────────────────── */

	function signin( box ) {
		var form = box.closest( 'form' );
		if ( ! form || ! supported() ) {
			return;
		}
		var button = box.querySelector( 'button' );
		var error = box.querySelector( '[role="alert"]' );
		var field = box.querySelector( 'input[type="hidden"]' );
		if ( 'loginform' === form.id ) {
			form.appendChild( box ); // 登入頁的掛點在「登入」鈕上面，移到下面
		}
		box.hidden = false;
		button.addEventListener( 'click', function () {
			var url = box.getAttribute( 'data-ys2fa-signin' ) + '?action=' + encodeURIComponent( box.getAttribute( 'data-action' ) );
			error.hidden = true;
			button.disabled = true;
			window.fetch( url, { method: 'POST', credentials: 'same-origin' } ).then( function ( response ) {
				return response.json();
			} ).then( function ( result ) {
				return askPasskey( 'get', result.data.options );
			} ).then( function ( answer ) {
				field.value = answer;
				fillLogin( form );
				HTMLFormElement.prototype.submit.call( form );
			} ).catch( function ( reason ) {
				button.disabled = false;
				error.textContent = 'TypeError' === reason.name || 'SyntaxError' === reason.name ? TEXT.network : passkeyMessage( reason, TEXT.cancelledSignin );
				error.hidden = false;
			} );
		} );
	}

	/** 打到一半的密碼不送出。前台的登入表單沒有帳號會直接擋掉，補一個字讓它往下走；真正的對象由通行密鑰決定。 */
	function fillLogin( form ) {
		each( form, 'input[type="password"], input[name="password"]', function ( input ) {
			input.value = '';
		} );
		var name = form.elements.username;
		if ( name && 'value' in name && '' === name.value.trim() ) {
			name.value = 'passkey';
		}
		var submit = form.querySelector( 'button[type="submit"][name], input[type="submit"][name]' );
		if ( submit ) {
			var copyOf = document.createElement( 'input' );
			copyOf.type = 'hidden';
			copyOf.name = submit.name;
			copyOf.value = submit.value;
			form.appendChild( copyOf );
		}
	}

	/* ─────────────────────────── 起動 ─────────────────────────── */

	function init( root ) {
		each( root, '[data-ys2fa-js]', function ( item ) {
			item.hidden = false;
		} );
		each( root, '[data-ys2fa-wait]', countdown );
		each( root, '[data-ys2fa-passkey]', passkeyButton );
		each( root, '[data-ys2fa-qr]', drawQr );
		each( root, '[data-ys2fa-copy]', copyButton );
		each( root, '[data-ys2fa-backup]', backupTool );
		each( root, '[data-ys2fa-signin]', signin );
		if ( ! supported() ) {
			each( root, '[data-ys2fa-needs-passkey] button', function ( button ) {
				button.disabled = true;
				button.setAttribute( 'data-ys2fa-waiting', '' );
				button.querySelector( 'span' ).textContent = TEXT.unsupportedShort;
			} );
		}
		if ( root.matches && root.matches( '[data-ys2fa-panel]' ) ) {
			flash( root );
		} else {
			each( root, '[data-ys2fa-panel]', flash );
		}
	}

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form.matches || ! form.matches( '[data-ys2fa-form]' ) ) {
			return;
		}
		if ( form.hasAttribute( 'data-ys2fa-busy' ) ) {
			event.preventDefault(); // 按兩下只送一次
			return;
		}
		var panel = form.closest( '[data-ys2fa-panel]' );
		if ( panel && window.fetch ) {
			event.preventDefault();
			send( form, panel, event.submitter );
			return;
		}
		setBusy( form, true );
	} );

	document.addEventListener( 'click', function ( event ) {
		var later = event.target.closest ? event.target.closest( '[data-ys2fa-later][href^="#"]' ) : null;
		if ( later ) {
			event.preventDefault();
			emit( 'ys2fa:later' );
		}
	} );

	// 按「上一頁」回來時，瀏覽器會把停用的按鈕原樣還原。
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			each( document, '[data-ys2fa-form]', function ( form ) {
				setBusy( form, false );
			} );
		}
	} );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			init( document );
		} );
	} else {
		init( document );
	}

	/* ─────────────────────────── 給其他登入視窗用的元件 ─────────────────────────── */

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	/**
	 * 在一個容器裡畫出第二步。
	 *
	 * @param {Element} container 內容會被清空。
	 * @param {{challenge:string,methods:string[],expiresIn?:number,message?:string,rememberDays?:number,
	 *          request:function(string,Object):Promise<Object>,onComplete:function(Object):void,onCancel?:function():void}} options
	 *        request( 'prepare', { challenge, method } ) 要給 { method, client }；request( 'verify', { challenge, method,
	 *        code 或 passkey, remember } ) 成功就把結果交給 onComplete。失敗時 reject，物件帶 code 與 message。
	 * @return {{destroy:function():void}}
	 */
	function mount( container, options ) {
		var known = { totp: TEXT.useTotp, passkey: TEXT.usePasskey, email: TEXT.useEmail, backup: TEXT.useBackup };
		var methods = ( options.methods || [] ).filter( function ( method ) {
			return Object.prototype.hasOwnProperty.call( known, method ) && ( 'passkey' !== method || supported() );
		} );
		var state = { method: '', client: {}, error: '', busy: false, remember: false, dead: false };
		var clients = {};
		var over = false;
		var timer = 0;
		var root = el( 'div', 'ys2fa ys2fa--front ys2fa-mount' );

		function cancel() {
			destroy();
			if ( options.onCancel ) {
				options.onCancel();
			}
		}

		function destroy() {
			over = true;
			window.clearTimeout( timer );
			root.remove();
		}

		/** 錯誤可能包在 data 裡（WordPress 的 REST 與 admin-ajax 都有這種寫法）。 */
		function failed( error ) {
			var data = error && error.data && error.data.message ? error.data : error || {};
			state.busy = false;
			state.error = data.message && 'TypeError' !== data.name ? String( data.message ) : TEXT.network;
			if ( 'login_restart_required' === data.code || 'ys_2fa_restart' === data.code ) {
				state.dead = true;
			}
		}

		function ask( what, payload ) {
			state.busy = true;
			draw();
			return Promise.resolve().then( function () {
				return options.request( what, Object.assign( { challenge: options.challenge }, payload ) );
			} ).then( function ( result ) {
				return result && result.data ? result.data : result || {};
			} );
		}

		/** 換到某一種。Email 會寄信、通行密鑰要拿新的題目；其他的不用準備。 */
		function choose( method, message ) {
			state.method = method;
			state.error = message || '';
			state.client = clients[ method ] || {};
			if ( 'email' !== method && 'passkey' !== method ) {
				draw( true );
				return;
			}
			ask( 'prepare', { method: method } ).then( function ( result ) {
				if ( over ) {
					return;
				}
				state.busy = false;
				state.client = result.client || {};
				if ( 'email' === method ) {
					clients.email = state.client;
					state.client.readyAt = Date.now();
				}
				draw( true );
			}, function ( error ) {
				if ( ! over ) {
					failed( error );
					draw();
				}
			} );
		}

		function verify( payload ) {
			state.error = '';
			ask( 'verify', Object.assign( { method: state.method, remember: state.remember }, payload ) ).then( function ( result ) {
				if ( over ) {
					return;
				}
				state.busy = false;
				destroy();
				options.onComplete( result );
			}, function ( error ) {
				if ( over ) {
					return;
				}
				failed( error );
				if ( 'passkey' === state.method && ! state.dead ) {
					choose( 'passkey', state.error ); // 同一題不能用第二次
					return;
				}
				draw( true );
			} );
		}

		function button( className, text, click ) {
			var node = el( 'button', className, text );
			node.type = 'button';
			node.disabled = state.busy;
			if ( click ) {
				node.addEventListener( 'click', click );
			}
			return node;
		}

		function line( className, child ) {
			var node = el( 'p', className );
			node.appendChild( child );
			return node;
		}

		function codeField( form, label, backup ) {
			var field = el( 'div', 'ys2fa-field' );
			var name = el( 'label', 'ys2fa-label', label );
			var input = el( 'input', 'ys2fa-input ys2fa-code' + ( backup ? ' ys2fa-code--backup' : '' ) );
			name.htmlFor = 'ys2fa-code';
			Object.assign( input, { type: 'text', id: 'ys2fa-code', required: true, maxLength: backup ? 24 : 12, spellcheck: false, disabled: state.busy } );
			input.setAttribute( 'autocomplete', backup ? 'off' : 'one-time-code' );
			input.setAttribute( 'inputmode', backup ? 'text' : 'numeric' );
			input.setAttribute( 'aria-describedby', 'ys2fa-error' );
			if ( state.error ) {
				input.setAttribute( 'aria-invalid', 'true' );
			}
			field.appendChild( name );
			field.appendChild( input );
			form.appendChild( field );
			form.addEventListener( 'submit', function () {
				verify( { code: input.value } );
			} );
		}

		function rememberBox( form ) {
			if ( ! ( options.rememberDays > 0 ) ) {
				return;
			}
			var label = el( 'label' );
			var box = el( 'input' );
			box.type = 'checkbox';
			box.checked = state.remember;
			box.addEventListener( 'change', function () {
				state.remember = box.checked;
			} );
			label.appendChild( box );
			label.appendChild( el( 'span', '', format( TEXT.remember, options.rememberDays ) ) );
			form.appendChild( line( 'ys2fa-check', label ) );
		}

		function submitButton( form ) {
			var node = button( 'ys2fa-btn ys2fa-btn--primary', state.busy ? TEXT.busy : TEXT.verify );
			node.type = 'submit';
			form.appendChild( line( 'ys2fa-submit', node ) );
		}

		function drawEmail( form ) {
			if ( ! state.client.to ) {
				form.appendChild( state.busy ? el( 'p', 'ys2fa-lead', TEXT.mailing ) : line( 'ys2fa-submit', button( 'ys2fa-btn ys2fa-btn--primary', TEXT.mailAgain, function () {
					choose( 'email' );
				} ) ) );
				return;
			}
			form.appendChild( el( 'p', 'ys2fa-lead', format( TEXT.mail, state.client.to ) ) );
			codeField( form, TEXT.codeEmail, false );
			rememberBox( form );
			submitButton( form );
			var again = button( 'ys2fa-link', TEXT.resend, function () {
				choose( 'email' );
			} );
			var row = line( 'ys2fa-resend', again );
			var hint = el( 'span', 'ys2fa-hint' );
			hint.setAttribute( 'data-ys2fa-wait-text', '' );
			row.appendChild( hint );
			form.appendChild( row );
			// 伺服器說還差幾秒，減掉收到之後過了多久；訪客電腦的時間不準也沒關係。
			var left = Math.ceil( ( Number( state.client.wait ) || 0 ) - ( Date.now() - state.client.readyAt ) / 1000 );
			if ( left > 0 ) {
				again.setAttribute( 'data-ys2fa-wait', String( left ) );
			}
		}

		function drawPasskey( form ) {
			form.appendChild( el( 'p', 'ys2fa-lead', TEXT.passkey ) );
			rememberBox( form );
			if ( ! state.client.options ) {
				form.appendChild( line( 'ys2fa-submit', button( 'ys2fa-btn ys2fa-btn--primary', state.busy ? TEXT.busy : TEXT.tryAgain, function () {
					choose( 'passkey' );
				} ) ) );
				return;
			}
			form.appendChild( line( 'ys2fa-submit', button( 'ys2fa-btn ys2fa-btn--primary', TEXT.passkeyButton, function () {
				state.busy = true;
				state.error = '';
				draw();
				askPasskey( 'get', state.client.options ).then( function ( result ) {
					if ( ! over ) {
						verify( { passkey: result } );
					}
				}, function ( error ) {
					if ( ! over ) {
						state.busy = false;
						state.error = passkeyMessage( error, TEXT.cancelled );
						draw();
					}
				} );
			} ) ) );
		}

		function draw( focus ) {
			var form = el( 'form' );
			var error = el( 'p', 'ys2fa-error', state.error );
			form.noValidate = false;
			form.setAttribute( 'aria-busy', state.busy ? 'true' : 'false' );
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				event.stopPropagation();
			} );
			error.id = 'ys2fa-error';
			error.setAttribute( 'role', 'alert' );
			error.hidden = '' === state.error;
			form.appendChild( error );
			if ( state.dead ) {
				form.appendChild( line( 'ys2fa-submit', button( 'ys2fa-btn ys2fa-btn--primary', TEXT.back, cancel ) ) );
				render( form );
				return;
			}
			if ( 'totp' === state.method || 'backup' === state.method ) {
				codeField( form, 'totp' === state.method ? TEXT.codeTotp : TEXT.codeBackup, 'backup' === state.method );
				rememberBox( form );
				submitButton( form );
				if ( 'backup' === state.method ) {
					form.appendChild( el( 'p', 'ys2fa-hint', TEXT.backupHint ) );
				}
			} else if ( 'email' === state.method ) {
				drawEmail( form );
			} else {
				drawPasskey( form );
			}
			var others = el( 'ul', 'ys2fa-others' );
			methods.forEach( function ( method ) {
				if ( method !== state.method ) {
					var item = el( 'li' );
					item.appendChild( button( 'ys2fa-link', known[ method ], function () {
						choose( method );
					} ) );
					others.appendChild( item );
				}
			} );
			if ( others.firstChild ) {
				form.appendChild( others );
			}
			var quit = button( 'ys2fa-link', TEXT.cancel, cancel );
			quit.disabled = false;
			form.appendChild( line( 'ys2fa-cancel', quit ) );
			render( form );
			if ( focus ) {
				var target = form.querySelector( 'input:not([type="checkbox"])' ) || form.querySelector( '.ys2fa-btn--primary' );
				if ( target ) {
					target.focus();
				}
			}
		}

		function render( form ) {
			while ( root.lastChild ) {
				root.lastChild.remove();
			}
			if ( options.message && ! state.dead ) {
				root.appendChild( el( 'p', 'ys2fa-lead', options.message ) );
			}
			root.appendChild( form );
			each( form, '[data-ys2fa-wait]', countdown );
		}

		if ( ! methods.length && ( options.methods || [] ).indexOf( 'passkey' ) >= 0 ) {
			// 只設定了通行密鑰，這個瀏覽器又不支援：講清楚，不要直接關掉。
			state.dead = true;
			state.error = TEXT.unsupportedLogin;
		} else if ( ! methods.length ) {
			over = true;
			if ( options.onCancel ) {
				options.onCancel();
			}
			return { destroy: function () {} };
		}
		container.textContent = '';
		container.appendChild( root );
		if ( options.expiresIn > 0 ) {
			timer = window.setTimeout( function () {
				state.dead = true;
				state.busy = false;
				state.error = TEXT.expired;
				draw();
			}, 1000 * options.expiresIn );
		}
		if ( state.dead ) {
			draw();
		} else {
			choose( methods[ 0 ] );
		}
		return { destroy: destroy };
	}

	window.YsEcSecondStep = { mount: mount };
}( window, document ) );
