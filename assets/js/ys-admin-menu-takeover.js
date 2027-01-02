/**
 * YS Admin Menu v1.15.0：「搬過來並停用它」：看清單、按確定、一步一步做，以及「改回去」「知道了」「先不用」。
 *
 * PHP（YSTakeoverBar）印那一行說明與按鈕，資料在 data-takeover。畫面不自己記做到哪裡，一律看伺服器回的內容；
 * 中途關掉分頁，下次打開這一頁會顯示「上次搬到一半」。
 */
( function ( window, document ) {
	'use strict';

	var MOST_ITEMS   = 5;     // 細目最多列幾個。
	var MOST_RETRIES = 2;     // 沒收到完整的回應時，同一步再問幾次。
	var LOGIN_WAIT   = 20000; // 打開登入頁最多等多久。
	var SAY = {
		broken: '沒有收到完整的回應。請重新整理這一頁，會顯示做到哪裡。',
		start:  '還沒有改任何東西。按「{yes}」才會開始；設定都留著，之後可以改回去。'
	};

	var box = document.getElementById( 'ys-ec-takeover' );
	if ( ! box ) {
		return;
	}
	var data    = JSON.parse( box.getAttribute( 'data-takeover' ) );
	var panel   = box.querySelector( '.ys-ec-takeover__panel' );
	var working = false;
	var stale   = false; // 已經送出去做了：這一頁印的狀態與按鈕是之前的。

	/* ───── 畫面 ───── */

	function el( tag, text, className ) {
		var node = document.createElement( tag );
		if ( text ) {
			node.textContent = text;
		}
		if ( className ) {
			node.className = className;
		}
		return node;
	}

	/** 一行說明＋細目；太多時只寫前幾個，全部的收在下面可以展開。 */
	function sentence( tag, line, lead, className ) {
		var items = line.items || [];
		var text  = ( lead || '' ) + line.text;
		if ( items.length ) {
			text = text.replace( /。$/, '' ) + '：' + items.slice( 0, MOST_ITEMS ).join( '、' ) + ( items.length > MOST_ITEMS ? ' 等 ' + items.length + ' 個' : '' );
		}
		var node = el( tag, text, className );
		if ( items.length > MOST_ITEMS ) {
			var all = el( 'details', '', 'ys-ec-takeover__all' );
			all.appendChild( el( 'summary', '看全部 ' + items.length + ' 個' ) );
			all.appendChild( el( 'div', items.join( '、' ) ) );
			node.appendChild( all );
		}
		return node;
	}

	function section( title, lines ) {
		if ( ! lines.length ) {
			return;
		}
		panel.appendChild( el( 'h4', title ) );
		var list = el( 'ul' );
		lines.forEach( function ( line ) {
			list.appendChild( sentence( 'li', line ) );
		} );
		panel.appendChild( list );
	}

	function open() {
		panel.textContent = '';
		panel.hidden      = false;
	}

	function close() {
		if ( stale ) {
			window.location.reload();
			return;
		}
		panel.hidden = true;
		buttons( false );
		var first = box.querySelector( '[data-takeover-action]' );
		if ( first ) {
			first.focus();
		}
	}

	/** 上面那一行的按鈕：做事的時候都不能按。 */
	function buttons( off ) {
		Array.prototype.forEach.call( box.querySelectorAll( '[data-takeover-action]' ), function ( button ) {
			button.disabled = off;
		} );
	}

	/** 從面板的開頭看起：清單比畫面長、或按了最下面的鈕之後縮成一行時，不停在看不到它的地方。 */
	function reveal() {
		var top = panel.getBoundingClientRect().top;
		if ( top < 32 || top > window.innerHeight - 120 ) {
			box.scrollIntoView( { block: 'start' } );
		}
	}

	/** 畫面最下面那條儲存列的上緣；沒有（或還沒捲到）就是畫面底。 */
	function floor() {
		return Array.prototype.reduce.call( document.querySelectorAll( '.ys-admin-savebar' ), function ( low, bar ) {
			var at = bar.getBoundingClientRect();
			return at.height > 0 && at.top > 0 ? Math.min( low, at.top ) : low; // 別的分頁的那一條沒有高度。
		}, window.innerHeight );
	}

	/** 「取消」要看得到：被儲存列蓋住就往上捲；面板太長、開頭會被捲走時從頭看起，焦點改放在面板開頭。 */
	function clear( button ) {
		var over = button.getBoundingClientRect().bottom + 12 - floor();
		if ( over <= 0 ) {
			return;
		}
		if ( box.getBoundingClientRect().top - over >= 40 ) {
			window.scrollBy( 0, over );
			return;
		}
		box.scrollIntoView( { block: 'start' } );
		var title = panel.firstElementChild;
		title.tabIndex = -1;
		title.focus( { preventScroll: true } );
	}

	/** 左「取消」、右「確定」；焦點停在取消。 */
	function choices( yes, run ) {
		var row = el( 'div', '', 'ys-admin-actions' );
		var no  = el( 'button', yes ? '取消' : '關閉', 'ysca-btn ysca-btn--sm ysca-btn--ghost' );
		no.type = 'button';
		no.addEventListener( 'click', close );
		row.appendChild( no );
		if ( yes ) {
			var go  = el( 'button', yes, 'ysca-btn ysca-btn--sm ysca-btn--primary' );
			go.type = 'button';
			go.addEventListener( 'click', run );
			row.appendChild( go );
		}
		panel.appendChild( row );
		no.focus( { preventScroll: true } );
		reveal();
		clear( no );
	}

	function busy( text ) {
		open();
		buttons( true );
		var row = el( 'p', '', 'ys-ec-takeover__busy' );
		row.setAttribute( 'role', 'status' );
		var spin = el( 'span', '', 'spinner is-active' );
		row.appendChild( spin );
		row.appendChild( el( 'span', text ) );
		panel.appendChild( row );
		reveal();
	}

	/** 沒有完成：紅字留著，不自己消失。reasons：一條一條的原因（li）。 */
	function failed( text, reasons ) {
		working = false;
		open();
		buttons( stale );
		var note = el( 'p', text, 'ys-ec-takeover__error' );
		note.setAttribute( 'role', 'alert' );
		panel.appendChild( note );
		if ( reasons && reasons.length ) {
			var list = el( 'ul' );
			reasons.forEach( function ( reason ) { list.appendChild( reason ); } );
			panel.appendChild( list );
		}
		choices( '' );
	}

	function reload( text, type ) {
		working = false;
		if ( window.ysAdminMenuToast ) {
			window.ysAdminMenuToast( text, type || 'success' );
		}
		window.setTimeout( function () { window.location.reload(); }, 900 );
	}

	/* ───── 請求 ───── */

	/** 別的外掛可能在前後印了字：從最後一個像我們的回應開始讀，後面多的字也略過。 */
	function parse( text ) {
		var at = text.length;
		while ( at > 0 && ( at = text.lastIndexOf( '{"version"', at - 1 ) ) >= 0 ) {
			var end = text.lastIndexOf( '}' );
			for ( var n = 0; n < 20 && end > at; ++n ) {
				try {
					return JSON.parse( text.slice( at, end + 1 ) );
				} catch ( e ) {
					end = text.lastIndexOf( '}', end - 1 );
				}
			}
		}
		return null;
	}

	function send( action, input, tries ) {
		var form = new window.FormData();
		form.append( 'nonce', data.nonce );
		form.append( 'input', JSON.stringify( input ) );
		return window.fetch( data.url + '&ys_takeover=' + action, { method: 'POST', credentials: 'same-origin', body: form } )
			.then( function ( r ) { return r.text(); }, function () { return ''; } )
			.then( function ( text ) {
				var out = parse( text );
				if ( out ) {
					return out;
				}
				// 舊外掛停用時可能讓整個請求中斷；同一步可以再問一次，伺服器從停下的地方接著做。
				if ( 'next' === action && ( tries || 0 ) < MOST_RETRIES ) {
					return send( action, input, ( tries || 0 ) + 1 );
				}
				throw new Error( SAY.broken );
			} );
	}

	/** 不帶登入身分打開登入頁，把看到的回報給伺服器判斷。 */
	function openLogin( ask ) {
		var stop  = window.AbortController ? new window.AbortController() : null;
		var timer = window.setTimeout( function () { if ( stop ) { stop.abort(); } }, LOGIN_WAIT );
		return window.fetch( ask.url, { credentials: 'omit', cache: 'no-store', redirect: 'manual', signal: stop ? stop.signal : undefined } )
			.then( function ( r ) {
				return r.text().then( function ( html ) {
					return { key: ask.key, status: r.status, form: html.indexOf( 'id="loginform"' ) >= 0, proof: r.headers.get( 'X-YS-Takeover' ) || '' };
				} );
			} )
			.catch( function () { return { key: ask.key, status: 0, form: false, proof: '' }; } )
			.then( function ( check ) {
				window.clearTimeout( timer );
				return check;
			} );
	}

	/** 只有 Simple History 這一支：沒有設定要搬，用詞不同。 */
	function historyOnly( out ) {
		return 1 === out.jobs.length && 'simple-history' === out.jobs[0].id;
	}

	/** 一直做到伺服器說不用再做。 */
	function follow( out ) {
		if ( ! out.more ) {
			return out;
		}
		busy( out.text );
		return ( out.ask ? openLogin( out.ask ) : Promise.resolve( null ) )
			.then( function ( check ) { return send( 'next', check ? { run: out.run, check: check } : { run: out.run } ); } )
			.then( follow );
	}

	function finish( out ) {
		var ended = { done: historyOnly( out ) ? '已改用操作歷史' : '搬好了', undone: '已改回去' }[ out.result ];
		if ( ended ) {
			reload( ended );
			return;
		}
		if ( 'nothing' === out.result ) { // 這一頁是舊的：別的分頁或剛才已經做完了。
			reload( '沒有要做的了，正在重新載入' );
			return;
		}
		if ( 'partial' === out.result && 'run' === out.action && out.jobs.some( function ( job ) { return 'done' === job.step; } ) ) {
			reload( '搬好了，有項目沒有搬', 'warning' ); // 哪一項、為什麼，重新載入後寫在那一行下面。
			return;
		}
		var back = out.jobs.some( function ( job ) { return 'failed' === job.step && out.undo.jobs.indexOf( job.id ) < 0; } ); // 還改得回去的，就是還沒放回。
		failed( ( back ? '沒有完成，已改回原本的樣子：' : '沒有完成：' ) + out.text );
	}

	function run( first, input, text ) {
		working = true;
		stale   = true;
		busy( text );
		send( first, input ).then( follow ).then( finish ).catch( function ( e ) { failed( e.message ); } );
	}

	/* ───── 按鈕 ───── */

	/** 不能搬的原因。好幾種帳號各自多看到不同的頁時，一種一行寫清楚。 */
	function reasons( job ) {
		return job.blocks.reduce( function ( all, line ) {
			var each = 'would_widen' === line.code && job.wider.length > 1 && job.wider.length <= MOST_ITEMS;
			return all.concat( each ? job.wider : [ line ] );
		}, [] );
	}

	function showPlan( out, only ) {
		open();
		if ( 'ready' !== out.result ) {
			var why = [];
			out.jobs.forEach( function ( job ) {
				reasons( job ).forEach( function ( line ) {
					why.push( sentence( 'li', line, out.jobs.length > 1 && 'widen_ways' !== line.code ? job.label + '：' : '' ) );
				} );
			} );
			failed( ( historyOnly( out ) ? '現在不能停用它：' : '現在不能搬：' ) + ( why.length ? '' : out.text ), why );
			return;
		}
		out.jobs.forEach( function ( job ) {
			if ( out.jobs.length > 1 ) {
				panel.appendChild( el( 'h3', job.label ) );
			}
			if ( ! job.can ) {
				reasons( job ).forEach( function ( line, i ) {
					panel.appendChild( sentence( 'p', line, i ? '' : job.label + ( 'simple-history' === job.id ? ' 這次不會停用：' : ' 這次不會搬：' ) ) );
				} );
				return;
			}
			var swap = 'simple-history' === job.id; // 沒有設定要搬，標題換個說法。
			section( swap ? '會換成' : '會搬過去的', job.moves );
			section( '請看一眼', job.look.concat( job.notes ) );
			section( '有人會少看到', job.narrower );
			section( swap ? '會少掉的' : '不會搬的', job.lost );
		} );
		var off = out.jobs.some( function ( job ) { return job.can && job.active; } ); // 本來就停用的，沒有東西要停。
		var yes = historyOnly( out ) ? '確定改用並停用' : ( off ? '確定搬過來並停用' : '確定搬過來' );
		panel.appendChild( el( 'p', SAY.start.replace( '{yes}', yes ), 'description' ) );
		choices( yes, function () {
			run( 'start', { only: only, hash: out.hash }, '正在備份…' );
		} );
	}

	function showUndo( out, only ) {
		open();
		if ( 'ready' !== out.result ) {
			failed( out.text || '沒有可以改回去的。' );
			return;
		}
		panel.appendChild( el( 'p', out.text ) );
		out.jobs.forEach( function ( job ) {
			job.look.forEach( function ( line ) {
				panel.appendChild( sentence( 'p', line ) );
			} );
			job.blocks.forEach( function ( line ) {
				panel.appendChild( sentence( 'p', line, job.label + '：', 'ys-ec-takeover__error' ) );
			} );
		} );
		var lost = out.undo.changed;
		if ( lost.length ) {
			panel.appendChild( el( 'p', '搬完後改過的 ' + lost.length + ' 項會不見：' + lost.join( '、' ) ) );
		}
		choices( '確定改回去', function () {
			run( 'undo-start', { only: only, accept_loss: lost.length > 0 }, '正在開始…' );
		} );
	}

	box.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '[data-takeover-action]' );
		if ( ! button || button.disabled ) {
			return;
		}
		var action = button.getAttribute( 'data-takeover-action' );
		var value  = button.getAttribute( 'data-takeover-value' );
		var only   = value ? value.split( ',' ) : []; // 哪幾支；空的是全部。「知道了」「先不用」的 value 另有意思，不用它。
		if ( 'resume' === action ) {
			if ( 'undo' === data.state.last.action ) {
				run( 'undo-start', { only: only, accept_loss: true }, '正在開始…' ); // 上次已經說好了。
			} else {
				run( 'start', { hash: data.state.hash }, '正在開始…' );
			}
			return;
		}
		busy( 'dismiss' === action ? '正在儲存…' : '正在檢查…' );
		var sent = { plan: [ 'plan', { only: only } ], undo: [ 'undo-plan', { only: only } ], dismiss: [ 'dismiss', { what: value } ] }[ action ];
		send( sent[0], sent[1] ).then( function ( out ) {
			if ( 'failed' === out.result || ( 'dismiss' === action && out.code ) ) {
				failed( out.text );
			} else if ( 'dismiss' === action ) {
				window.location.reload();
			} else {
				( 'plan' === action ? showPlan : showUndo )( out, only );
			}
		} ).catch( function ( err ) { failed( err.message ); } );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( working ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );
}( window, document ) );
