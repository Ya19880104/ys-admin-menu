/**
 * YS Admin Menu v1.13.0：「操作歷史」頁。
 *
 * 展開細節、「更多」篩選、日期欄位跟著切換。右下角的提示在 ys-admin-menu-toast.js。沒有這支程式頁面照樣能用（細節與「更多」直接攤開）。
 */
( function () {
	'use strict';

	function toggle( button, panel, open ) {
		button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		panel.classList.toggle( 'is-open', open );
	}

	/* 展開一列：按右邊的箭頭或整列都可以；在選字、按連結時不動。 */
	document.querySelectorAll( '[data-ys-am-row]' ).forEach( function ( row ) {
		var button = row.querySelector( '[data-ys-am-open]' );
		var detail = button && document.getElementById( button.getAttribute( 'aria-controls' ) );
		if ( ! detail ) {
			return;
		}
		row.addEventListener( 'click', function ( event ) {
			var onButton = button.contains( event.target );
			if ( ! onButton && ( event.target.closest( 'a, button, input, select' ) || String( window.getSelection() ) ) ) {
				return;
			}
			var open = 'true' !== button.getAttribute( 'aria-expanded' );
			toggle( button, detail, open );
			row.classList.toggle( 'is-open', open );
		} );
	} );

	/* 篩選列 */
	var form = document.querySelector( '[data-ys-am-filter]' );
	if ( form ) {
		var more  = form.querySelector( '[data-ys-am-more]' );
		var panel = document.getElementById( more.getAttribute( 'aria-controls' ) );
		var when  = form.querySelector( '[data-ys-am-when]' );
		var dates = form.querySelectorAll( '[data-ys-am-date]' );

		more.addEventListener( 'click', function () {
			toggle( more, panel, 'true' !== more.getAttribute( 'aria-expanded' ) );
		} );
		when.addEventListener( 'change', function () {
			if ( 'custom' === when.value ) {
				toggle( more, panel, true );
				dates[ 0 ].focus();
			} else {
				dates.forEach( function ( date ) {
					date.value = '';
				} );
			}
		} );
		dates.forEach( function ( date ) {
			date.addEventListener( 'change', function () {
				var filled = Array.prototype.some.call( dates, function ( one ) {
					return '' !== one.value;
				} );
				when.value = filled ? 'custom' : '';
			} );
		} );
		/* 沒填的欄位不帶進網址。瀏覽器按「上一頁」回來時要能再用，所以用 formdata，不停用欄位。 */
		form.addEventListener( 'formdata', function ( event ) {
			Array.from( event.formData.keys() ).forEach( function ( key ) {
				if ( '' === event.formData.get( key ) ) {
					event.formData.delete( key );
				}
			} );
		} );
	}
}() );
