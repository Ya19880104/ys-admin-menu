/**
 * YS Admin Menu v1.13.0：「選單與權限」表格的頂層順序（主選單、全部選單兩個分頁共用）。
 *
 * - 全部選單分頁：頂層選單、分組標籤、複製／移到主選單的項目可以拖；底下的子選單跟著自己的頂層走，放開時整理好（tidy()）。
 * - 兩個分頁存檔時都送 top_order：開頁（或上次存成功）時的先後，與現在的先後。左側選單的順序只有一份，伺服器據此判斷
 *   店家真的改了什麼，才不會把另一個分頁剛存的順序蓋掉（PHP YSTopOrder）。
 * - 拖過、改過數字的子選單標上 data-sub-moved，存檔時跟著那一列送（PHP YSSubOrder）。
 *
 * 表格的列：頂層的一列帶 data-top（全部選單分頁；側欄上的代稱），標籤是沒有 data-subhead 的分隔列；
 * 子選單、子選單標題、父選單預設頁帶 data-parent，換到別的上層顯示的帶 data-shown-under。
 * WordPress 替這個帳號換過代稱的頂層，底下的列記的是原本的上層：那個頂層的一列另帶 data-group。
 */
( function ( root ) {
	'use strict';

	function is( row, name ) {
		return '1' === row.getAttribute( name );
	}
	function isLabel( row ) {
		return is( row, 'data-separator' ) && ! is( row, 'data-subhead' );
	}
	function isExtra( row ) { // 複製、已移到主選單的項目。
		return is( row, 'data-copy' ) || is( row, 'data-promoted' );
	}
	/** 底下可以接子選單的頂層：那些列的 data-parent；其他的列回空字串。 */
	function groupKey( row ) {
		return row.getAttribute( 'data-group' ) || ( 'top' === row.getAttribute( 'data-level' ) && ! isExtra( row ) && row.getAttribute( 'data-top' ) ) || '';
	}

	/**
	 * @param {Element}  tbody
	 * @param {boolean}  grouped 全部選單分頁（頂層底下接著子選單）。
	 * @param {Function} slugOf  一列在側欄上的代稱；不在側欄上的回空字串。
	 * @return {Object|null} 表格沒有帶順序指紋（data-top-state）時回 null。
	 */
	function create( tbody, grouped, slugOf ) {
		var table = tbody.closest( 'table' );
		if ( ! table || ! table.hasAttribute( 'data-top-state' ) ) {
			return null;
		}
		var state      = table.getAttribute( 'data-top-state' ) || '';
		var base       = JSON.parse( table.getAttribute( 'data-top-base' ) || 'null' ); // 開頁當下用的是建議排序：那一份先後，原樣送回去。
		var seq        = 0;
		var renumbered = 0; // 上次存成功之後，頂層的數字整串重編過（那一次的流水號）。
		var shown      = [];
		var last       = [];
		var start      = {}; // 每一組子選單開頁（或上次存成功）時的樣子。
		var lastGroups = {};

		function rows() {
			return Array.prototype.slice.call( tbody.children );
		}
		function isTop( row ) {
			return ! grouped || isLabel( row ) || isExtra( row ) || row.hasAttribute( 'data-top' );
		}
		/** 左側選單上由上到下的列（不含這次不在側欄上的複製項）。 */
		function tops() {
			return rows().filter( function ( row ) {
				return isTop( row ) && ( isLabel( row ) || '' !== slugOf( row ) );
			} );
		}
		function orderOf( row ) {
			var input = row.querySelector( '.ys-ec-order-input' );
			return parseInt( input ? input.value : row.getAttribute( 'data-top-order' ), 10 ) || 0;
		}
		function mark( row, name ) {
			row.setAttribute( name || 'data-top-moved', String( ++seq ) );
		}
		/** 存成功：拿掉送出時的標記；送出之後又動過的照樣算動過。 */
		function unmark( entry, name ) {
			if ( entry.mark && entry.row.getAttribute( name ) === entry.mark ) {
				entry.row.removeAttribute( name );
			}
		}

		/** 子選單標題屬於它前面最近的那個頂層選單；前面沒有就是後面第一個。 */
		function adopt( head ) {
			var all   = rows();
			var at    = all.indexOf( head );
			var owner = all.slice( 0, at ).reverse().filter( groupKey )[ 0 ] || all.slice( at + 1 ).filter( groupKey )[ 0 ];
			if ( owner ) {
				head.setAttribute( 'data-parent', groupKey( owner ) );
			}
		}

		/** 一列屬於哪個頂層（換到別的上層顯示的，算現在顯示的那一個）。 */
		function ownerOf( row ) {
			return row.getAttribute( row.hasAttribute( 'data-shown-under' ) ? 'data-shown-under' : 'data-parent' ) || '';
		}

		/**
		 * 每個頂層底下接回它自己的列：父選單預設頁、子選單與標題（照目前的先後）、換到這裡顯示的。
		 * 頂層放在別組中間＝放在那一組後面；子選單拖出自己那一組＝回到那一組的頭或尾。上層不在表上的留在最後。
		 */
		function tidy() {
			var under = {};
			var want  = [];
			rows().forEach( function ( row ) {
				if ( isTop( row ) ) {
					return;
				}
				var key = 'g:' + ownerOf( row );
				under[ key ] = under[ key ] || [ [], [] ];
				under[ key ][ row.hasAttribute( 'data-shown-under' ) ? 1 : 0 ].push( row );
			} );
			rows().filter( isTop ).forEach( function ( row ) {
				var key = 'g:' + groupKey( row );
				want.push( row );
				if ( groupKey( row ) && under[ key ] ) {
					want = want.concat( under[ key ][ 0 ], under[ key ][ 1 ] );
					delete under[ key ];
				}
			} );
			want = want.concat( rows().filter( function ( row ) { return want.indexOf( row ) < 0; } ) );
			place( want );
		}
		function place( want ) {
			var next = tbody.firstElementChild;
			want.forEach( function ( row ) {
				if ( row === next ) {
					next = next.nextElementSibling;
				} else {
					tbody.insertBefore( row, next );
				}
			} );
		}

		/** 每個頂層底下的子選單、標題與父選單預設頁，照畫面的先後，帶著現在的順序值（換到這裡顯示的固定在最後，不算）。 */
		function groups() {
			var out = {};
			rows().forEach( function ( row ) {
				if ( ! grouped || isTop( row ) || row.hasAttribute( 'data-shown-under' ) ) {
					return;
				}
				var key   = 'g:' + ownerOf( row );
				var input = row.querySelector( '.ys-ec-order-input' );
				out[ key ] = out[ key ] || [];
				out[ key ].push( { row: row, value: input ? input.value : null, unordered: row.hasAttribute( 'data-unordered' ) } );
			} );
			return out;
		}
		/**
		 * 動過一組（moved 是動的那一列）：先後跟開頁（或上次存成功）時一樣就整組還原，還沒排過的還是沒排過；
		 * 不一樣才照畫面編 10、20、30…，父選單預設頁排第一個（左側選單排過的都是這樣）。其他組不動。回傳有沒有重編。
		 */
		function regroup( owner, moved ) {
			var key     = 'g:' + owner;
			var rowsOf  = function ( list ) { return ( list || [] ).map( function ( e ) { return e.row; } ); };
			var others  = function ( list ) { return list.filter( function ( row ) { return row !== self; } ); };
			var same    = function ( x, y ) { return x.length === y.length && x.every( function ( row, i ) { return row === y[ i ]; } ); };
			var now     = rowsOf( groups()[ key ] );
			var was     = rowsOf( lastGroups[ key ] );
			var before  = rowsOf( start[ key ] );
			var self    = now.filter( function ( row ) { return is( row, 'data-self-row' ); } )[ 0 ];
			var above   = function ( list ) { return list.indexOf( moved ) < list.indexOf( self ); };
			var crossed = self && was.indexOf( moved ) >= 0 && now.indexOf( moved ) >= 0 && above( was ) !== above( now );
			if ( same( now, was ) ) {
				return false;
			}
			var back = same( others( now ), others( before ) ) && ( ! crossed || self === before[ 0 ] );
			var want = back ? before : ( self ? [ self ] : [] ).concat( others( now ) );
			var all  = rows();
			all.splice.apply( all, [ all.indexOf( now[ 0 ] ), now.length ].concat( want ) );
			place( all );
			if ( back ) {
				( start[ key ] || [] ).forEach( function ( e ) {
					e.row.removeAttribute( 'data-sub-moved' );
					if ( null !== e.value ) {
						e.row.querySelector( '.ys-ec-order-input' ).value = e.value;
						e.row.toggleAttribute( 'data-unordered', e.unordered );
					}
				} );
			} else {
				others( now ).forEach( function ( row, i ) {
					row.querySelector( '.ys-ec-order-input' ).value = ( i + 1 ) * 10;
					row.removeAttribute( 'data-unordered' );
				} );
			}
			return ! back;
		}

		/** 頂層的先後真的變了才整串重編。回傳有沒有變。 */
		function numberTops() {
			var now = tops();
			var same = now.length === last.length && now.every( function ( row, i ) { return row === last[ i ]; } );
			last = now;
			if ( same ) {
				return false;
			}
			now.forEach( function ( row, i ) {
				var input = row.querySelector( '.ys-ec-order-input' );
				if ( input ) {
					input.value = ( i + 1 ) * 10;
				} else {
					row.setAttribute( 'data-top-order', ( i + 1 ) * 10 );
				}
			} );
			renumbered = ++seq;
			return true;
		}

		/** 現在的樣子（按儲存時記下，存成功後當成新的起點）。 */
		function take() {
			return {
				renumbered: renumbered,
				groups:     groups(),
				subs:       rows().filter( function ( row ) { return row.hasAttribute( 'data-sub-moved' ); } ).map( function ( row ) {
					return { row: row, mark: row.getAttribute( 'data-sub-moved' ) };
				} ),
				rows:       tops().map( function ( row ) {
					var out = { row: row, order: orderOf( row ), mark: row.getAttribute( 'data-top-moved' ), pinned: isExtra( row ) };
					if ( isLabel( row ) ) {
						out.title = ( row.querySelector( '.ys-ec-separator-title' ) || {} ).value || '';
					} else {
						out.slug = slugOf( row );
					}
					return out;
				} )
			};
		}
		function plain( entry ) {
			return 'slug' in entry ? { slug: entry.slug, order: entry.order } : { title: entry.title, order: entry.order };
		}

		// 直接改數字也算動過這一列；子選單的話，它那一組都照畫面上的數字存。
		tbody.addEventListener( 'input', function ( e ) {
			var row = e.target && e.target.classList && e.target.classList.contains( 'ys-ec-order-input' ) ? e.target.closest( 'tr' ) : null;
			if ( row && isTop( row ) ) {
				mark( row );
			} else if ( row ) {
				mark( row, 'data-sub-moved' );
				( groups()[ 'g:' + ownerOf( row ) ] || [] ).forEach( function ( e ) { e.row.removeAttribute( 'data-unordered' ); } );
			}
		} );
		shown = take().rows;
		last  = tops();
		start = lastGroups = groups();

		return {
			/** 拖完一列（全部選單分頁）：整理、重編。 */
			dropped: function ( row ) {
				var from = ownerOf( row );
				if ( is( row, 'data-subhead' ) ) {
					adopt( row );
				}
				tidy();
				if ( ! isTop( row ) ) {
					if ( regroup( ownerOf( row ), row ) ) {
						mark( row, 'data-sub-moved' );
					}
					if ( from !== ownerOf( row ) ) {
						regroup( from, row ); // 標題離開的那一組。
					}
				} else if ( numberTops() ) {
					mark( row );
				}
				lastGroups = groups();
			},
			/** 拖完一列（主選單分頁）：數字由表格自己重編，這裡只記下來。 */
			moved: function ( row ) {
				last       = tops();
				renumbered = ++seq;
				mark( row );
			},
			/** 按鈕加進來的一列（標籤、子選單標題、複製／移到主選單的項目、移回原位的子選單）。 */
			added: function ( row ) {
				if ( isExtra( row ) ) {
					var before = tops().filter( function ( top ) { return top.compareDocumentPosition( row ) & 4; } ).pop();
					row.setAttribute( 'data-top', row.getAttribute( 'data-copy-key' ) || '' );
					row.setAttribute( 'data-top-order', before ? orderOf( before ) : 0 );
				}
				if ( is( row, 'data-subhead' ) ) {
					adopt( row );
				}
				tidy();
				if ( ! isTop( row ) ) {
					regroup( ownerOf( row ), row );
				}
				last       = tops();
				lastGroups = groups();
			},
			/** 新標籤的順序值：頂層裡最大的＋10。 */
			nextOrder: function () {
				return tops().reduce( function ( max, row ) { return Math.max( max, orderOf( row ) ); }, 0 ) + 10;
			},
			/** 這一列前面最近的、在左側選單上的項目；沒有就是空字串（排在最前面）。 */
			after: function ( row ) {
				var prev = row.previousElementSibling;
				while ( prev && ! prev.getAttribute( 'data-top' ) ) {
					prev = prev.previousElementSibling;
				}
				return prev ? prev.getAttribute( 'data-top' ) : '';
			},
			take: take,
			/** 開頁（或上次存成功）時已存順序的指紋。 */
			state: function () { return state; },
			/** 存檔要送的 top_order。 */
			payload: function ( sent ) {
				var data = {
					state:      state,
					renumbered: sent.renumbered > 0,
					shown:      shown.map( plain ),
					items:      sent.rows.map( function ( entry ) {
						var out = plain( entry );
						if ( 'title' in out ) {
							var was = shown.map( function ( old ) { return old.row; } ).indexOf( entry.row );
							out.was = was < 0 ? null : was;
						}
						if ( entry.mark ) { out.moved = true; }
						if ( entry.pinned ) { out.pinned = true; }
						return out;
					} )
				};
				if ( base ) { data.base = base; }
				return data;
			},
			/** 存成功：送出的那一份是新的起點；送出之後又拖的照樣算動過。 */
			saved: function ( sent, data ) {
				state = String( ( data && data.top_order_state ) || '' );
				shown = sent.rows;
				start = sent.groups;
				sent.rows.forEach( function ( entry ) { unmark( entry, 'data-top-moved' ); } );
				sent.subs.forEach( function ( entry ) { unmark( entry, 'data-sub-moved' ); } );
				if ( renumbered === sent.renumbered ) {
					renumbered = 0;
				}
			}
		};
	}

	root.YSAdminMenuTopOrder = { create: create };
}( window ) );
