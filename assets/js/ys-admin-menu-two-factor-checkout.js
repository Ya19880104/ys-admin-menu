/**
 * WooCommerce 結帳途中登入、需要第二步時，保留顧客已經填好的欄位（v1.13.0）。
 *
 * 第二步在另一頁。送出登入表單時把欄位記在這個分頁裡（sessionStorage，關掉分頁就沒了），
 * 從第二步回來（通過，或按取消改用訪客結帳）網址會帶記號，看到記號才填回去。沒有記號就清掉：
 * 沒開兩步驟的人，登入前後看到的跟原本一樣。
 *
 * 密碼、付款欄位、隱藏欄位一律不記。
 */
( function ( $ ) {
	'use strict';

	var BACK = 'ys-two-step-back';
	var KEY = 'ys_two_step_checkout:' + window.location.pathname;
	var MAX_AGE = 30 * 60 * 1000;

	function store( action, value ) {
		// 瀏覽器擋掉儲存空間時照常結帳，只是欄位不會填回去。
		try {
			if ( 'set' === action ) {
				window.sessionStorage.setItem( KEY, value );
			} else if ( 'take' === action ) {
				var saved = window.sessionStorage.getItem( KEY );
				window.sessionStorage.removeItem( KEY );
				return saved;
			}
		} catch ( e ) {
			return null;
		}
		return null;
	}

	function isSecret( field ) {
		return 'password' === field.type || 'file' === field.type || 'hidden' === field.type || 'submit' === field.type || 'button' === field.type ||
			0 === String( field.getAttribute( 'autocomplete' ) || '' ).indexOf( 'cc-' ) ||
			$( field ).closest( '.payment_box, .wc-payment-form, .wc-credit-card-form' ).length > 0;
	}

	function isText( field ) {
		return 'TEXTAREA' === field.tagName || ( 'INPUT' === field.tagName && 'checkbox' !== field.type && 'radio' !== field.type );
	}

	/** billing_／shipping_ 這一組地址有沒有填過。國家與縣市有店家的預設值，沒填地址時不能拿來蓋掉會員存好的地址。 */
	function addressTouched( $form, name ) {
		var group = ( name.match( /^(billing|shipping)_(country|state)$/ ) || [] )[ 1 ];
		if ( ! group ) {
			return true;
		}
		return [ 'address_1', 'address_2', 'city', 'postcode' ].some( function ( part ) {
			var field = $form.find( '[name="' + group + '_' + part + '"]' )[ 0 ];
			return field && isText( field ) && '' !== field.value;
		} );
	}

	function changed( field ) {
		var chosen = $.map( field.options || [], function ( option ) {
			return option.defaultSelected ? option.value : null;
		} );
		return chosen.length > 0 && chosen[ 0 ] !== field.value;
	}

	function collect( $form ) {
		var values = [];
		$form.find( 'input[name], select[name], textarea[name]' ).each( function () {
			if ( this.disabled || isSecret( this ) ) {
				return;
			}
			if ( 'checkbox' === this.type ) {
				if ( this.checked !== this.defaultChecked ) {
					values.push( { name: this.name, value: this.value, checked: this.checked } );
				}
			} else if ( 'radio' === this.type ) {
				if ( this.checked ) {
					values.push( { name: this.name, value: this.value, checked: true } );
				}
			} else if ( '' !== this.value && null !== this.value && ( isText( this ) || changed( this ) || addressTouched( $form, this.name ) ) ) {
				values.push( { name: this.name, value: $( this ).val() } );
			}
		} );
		return values;
	}

	function find( $form, item ) {
		return $form.find( 'input, select, textarea' ).filter( function () {
			return this.name === item.name && ! isSecret( this ) &&
				( ( 'radio' !== this.type && 'checkbox' !== this.type ) || this.value === item.value );
		} );
	}

	function apply( $form, item ) {
		var $field = find( $form, item );
		if ( ! $field.length ) {
			return;
		}
		if ( undefined !== item.checked ) {
			if ( $field.prop( 'checked' ) !== item.checked ) {
				$field.prop( 'checked', item.checked ).trigger( 'change' );
			}
			return;
		}
		// 這個選項在登入後不一定還在（例如會員不能寄送的國家），留著頁面原本的。
		if ( $field.is( 'select' ) && ! $field.find( 'option' ).filter( function () {
			return this.value === item.value;
		} ).length ) {
			return;
		}
		if ( $field.val() !== item.value ) {
			$field.val( item.value ).trigger( 'change' );
		}
	}

	/** 換國家會重做縣市欄位，所以國家要先填；勾「寄到不同地址」之後那一組才會打開。 */
	function rank( item ) {
		if ( 'ship_to_different_address' === item.name ) {
			return 0;
		}
		if ( /_country$/.test( item.name ) ) {
			return 1;
		}
		return /_state$/.test( item.name ) ? 2 : 3;
	}

	function isMethod( item ) {
		return 'payment_method' === item.name || 0 === item.name.indexOf( 'shipping_method' );
	}

	function restore( $form, items ) {
		items.filter( function ( item ) {
			return ! isMethod( item );
		} ).sort( function ( a, b ) {
			return rank( a ) - rank( b );
		} ).forEach( function ( item ) {
			apply( $form, item );
		} );

		// 配送與付款的選項要等 WooCommerce 用新地址重算完才會出現；配送一換又會重算一次，所以分兩輪，做完就不再管。
		var rounds = [ 'shipping_method', 'payment_method' ];
		$( document.body ).on( 'updated_checkout.ysTwoStep', function () {
			var round = rounds.shift();
			if ( ! round ) {
				$( document.body ).off( 'updated_checkout.ysTwoStep' );
				return;
			}
			var moved = false;
			items.filter( function ( item ) {
				return 0 === item.name.indexOf( round );
			} ).forEach( function ( item ) {
				var $field = find( $form, item );
				if ( $field.length && 'radio' === $field[ 0 ].type && ! $field[ 0 ].checked ) {
					moved = true;
					$field.trigger( 'click' );
				}
			} );
			if ( 'shipping_method' === round && ! moved ) {
				$( document.body ).triggerHandler( 'updated_checkout.ysTwoStep' );
			}
		} );
		$( document.body ).trigger( 'update_checkout' );
	}

	function cameBack() {
		if ( ! new RegExp( '[?&]' + BACK + '=' ).test( window.location.search ) ) {
			return false;
		}
		if ( window.history && window.history.replaceState ) {
			var query = window.location.search.slice( 1 ).split( '&' ).filter( function ( part ) {
				return 0 !== part.indexOf( BACK + '=' );
			} ).join( '&' );
			window.history.replaceState( window.history.state, '', window.location.pathname + ( query ? '?' + query : '' ) + window.location.hash );
		}
		return true;
	}

	$( function () {
		var $form = $( 'form.checkout' ).first();
		var back = cameBack();
		var saved = store( 'take' );

		if ( back && saved && $form.length ) {
			var data = null;
			try {
				data = JSON.parse( saved );
			} catch ( e ) {
				data = null;
			}
			if ( data && Array.isArray( data.items ) && Date.now() - data.at < MAX_AGE ) {
				restore( $form, data.items );
			}
		}

		// 登入表單在結帳表單外面；佈景的登入彈窗也送到同一個地方。
		function keep( login ) {
			if ( $form.length && login && login !== $form[ 0 ] && $( login ).find( 'input[name="woocommerce-login-nonce"]' ).length ) {
				store( 'set', JSON.stringify( { at: Date.now(), items: collect( $form ) } ) );
			}
		}
		$( document ).on( 'submit', 'form', function () {
			keep( this );
		} );
		// 用通行密鑰登入是程式送出表單，沒有 submit 事件；按鈕按下就會停用，要趕在那之前（擷取階段）記。
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '[data-ys2fa-signin] button' ) : null;
			if ( button ) {
				keep( button.form );
			}
		}, true );
	} );
}( window.jQuery ) );
