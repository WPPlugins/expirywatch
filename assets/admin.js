/* ExpiryWatch admin. Everything works without it; this only tidies the item form and confirms deletes. */
( function () {
	'use strict';

	function sourceToggle() {
		var form = document.getElementById( 'expirywatch-item-form' );
		if ( ! form ) {
			return;
		}
		var radios = form.querySelectorAll( 'input[name="item[source]"]' );
		var date = document.getElementById( 'expirywatch-expires' );

		function update() {
			var checked = form.querySelector( 'input[name="item[source]"]:checked' );
			var source = checked ? checked.value : 'manual';
			var auto = source !== 'manual';
			form.querySelectorAll( '.expirywatch-when-auto' ).forEach( function ( el ) {
				el.classList.toggle( 'expirywatch-hidden', ! auto );
			} );
			form.querySelectorAll( '.expirywatch-when-ssl' ).forEach( function ( el ) {
				el.classList.toggle( 'expirywatch-hidden', source !== 'ssl' );
			} );
			form.querySelectorAll( '.expirywatch-when-domain' ).forEach( function ( el ) {
				el.classList.toggle( 'expirywatch-hidden', source !== 'domain' );
			} );
			if ( date ) {
				date.required = ! auto;
			}
			var category = document.getElementById( 'expirywatch-category' );
			if ( category && auto && ( category.value === 'other' || category.value === 'ssl' || category.value === 'domain' ) ) {
				category.value = source;
			}
		}

		radios.forEach( function ( r ) {
			r.addEventListener( 'change', update );
		} );
		update();
	}

	function confirmDeletes() {
		document.querySelectorAll( '[data-expirywatch-confirm="delete"]' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( e ) {
				var text = ( window.expirywatchAdmin && window.expirywatchAdmin.confirmDelete ) || 'Delete?';
				if ( ! window.confirm( text ) ) {
					e.preventDefault();
				}
			} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		sourceToggle();
		confirmDeletes();
	} );
} )();
