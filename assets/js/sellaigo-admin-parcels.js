/**
 * The Book and Take back buttons, on the orders list and on an order.
 */
( function () {
	'use strict';

	var cfg = window.SellAIGoParcels;
	if ( ! cfg ) {
		return;
	}

	function send( action, box, partner ) {
		var data = new FormData();
		data.set( 'action', 'sellaigo_parcel_' + action );
		data.set( 'nonce', cfg.nonce );
		data.set( 'order', box.getAttribute( 'data-order' ) );
		data.set( 'partner', partner );
		return fetch( window.ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( res ) {
			return res.json();
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var book   = e.target.closest( '[data-sellaigo-book]' );
		var cancel = e.target.closest( '[data-sellaigo-cancel]' );
		var button = book || cancel;
		if ( ! button ) {
			return;
		}
		// The list opens the order when a row is clicked.
		e.preventDefault();
		e.stopPropagation();

		// A second press, rather than a browser dialog, is the "are you sure".
		if ( cancel && ! cancel.hasAttribute( 'data-sure' ) ) {
			cancel.setAttribute( 'data-sure', '' );
			cancel.textContent = cfg.sure;
			return;
		}

		var box     = button.closest( '.sellaigo-parcel' );
		var courier = box.querySelector( '[data-sellaigo-courier]' );
		var words   = button.textContent;
		var note    = box.querySelector( '[role="status"]' ) || box.appendChild( document.createElement( 'span' ) );
		note.setAttribute( 'role', 'status' );
		note.textContent   = '';
		button.disabled    = true;
		button.textContent = cfg.busy;
		send( book ? 'book' : 'cancel', box, courier ? courier.value : '' ).then( function ( res ) {
			if ( res.success ) {
				button.remove();
				note.textContent = res.data.text;
				return;
			}
			button.disabled    = false;
			button.textContent = words;
			note.textContent   = res.data && res.data.message ? res.data.message : cfg.failed;
		} ).catch( function () {
			button.disabled    = false;
			button.textContent = words;
			note.textContent   = cfg.failed;
		} );
	}, true );
}() );
