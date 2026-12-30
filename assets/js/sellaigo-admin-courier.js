/**
 * Courier history on the orders list and the order page.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoCourier;
	if ( ! cfg ) { return; }

	var nonce = cfg.nonce;
	var busy  = cfg.busy;
	var failed = cfg.failed;
	var loading = cfg.loading;
	var closeLbl = cfg.close;

	var modal = null;
	function closeModal() {
		if ( ! modal ) { return; }
		modal.remove();
		modal = null;
		document.removeEventListener( 'keydown', onKey );
	}
	function onKey( e ) { if ( 'Escape' === e.key ) { closeModal(); } }
	function openModal( title, html ) {
		closeModal();
		modal = document.createElement( 'div' );
		modal.className = 'sellaigo-modal';
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );
		var box = document.createElement( 'div' );
		box.className = 'sellaigo-modal-box';
		var head = document.createElement( 'div' );
		head.className = 'sellaigo-modal-head';
		var h = document.createElement( 'h2' );
		h.textContent = title;
		var x = document.createElement( 'button' );
		x.type = 'button';
		x.className = 'sellaigo-modal-x';
		x.setAttribute( 'aria-label', closeLbl );
		x.innerHTML = '&times;';
		x.addEventListener( 'click', closeModal );
		head.appendChild( h );
		head.appendChild( x );
		var body = document.createElement( 'div' );
		body.className = 'sellaigo-modal-body';
		body.innerHTML = html;
		box.appendChild( head );
		box.appendChild( body );
		modal.appendChild( box );
		// Backdrop closes; a click inside must not.
		modal.addEventListener( 'click', function ( ev ) { if ( ev.target === modal ) { closeModal(); } } );
		document.body.appendChild( modal );
		document.addEventListener( 'keydown', onKey );
		x.focus();
	}

	// Eye: show what is already stored. No lookup, so no charge.
	document.addEventListener( 'click', function ( e ) {
		var eye = e.target.closest ? e.target.closest( '.sellaigo-ordc-eye' ) : null;
		if ( ! eye ) { return; }
		e.preventDefault();
		var wrap = eye.closest( '.sellaigo-ordc' );
		if ( ! wrap ) { return; }
		openModal( loading, '' );
		var body = new FormData();
		body.append( 'action', 'sellaigo_order_courier_detail' );
		body.append( 'nonce', nonce );
		body.append( 'order_id', wrap.dataset.order );
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.success ) { openModal( j.data.title, j.data.html ); }
				else { openModal( failed, '' ); }
			} )
			.catch( function () { openModal( failed, '' ); } );
	} );

	// Delegated: the orders list redraws rows on filter, and a bound
	// handler would be lost on every redraw.
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.sellaigo-ordc-check' );
		if ( ! btn || btn.disabled ) { return; }
		e.preventDefault();
		var wrap = btn.closest( '.sellaigo-ordc' );
		if ( ! wrap ) { return; }

		var original = btn.innerHTML;
		btn.disabled = true;
		btn.textContent = busy;

		var body = new FormData();
		body.append( 'action', 'sellaigo_order_courier_recheck' );
		body.append( 'nonce', nonce );
		body.append( 'order_id', wrap.dataset.order );
		body.append( 'detailed', wrap.closest( '#sellaigo_order_courier' ) ? '1' : '' );

		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.success && j.data.html && wrap.parentNode ) {
					var tmp = document.createElement( 'div' );
					tmp.innerHTML = j.data.html;
					var fresh = tmp.firstElementChild;
					if ( fresh ) { wrap.parentNode.replaceChild( fresh, wrap ); return; }
				}
				btn.disabled = false;
				btn.innerHTML = original;
				window.alert( ( j && j.data && j.data.message ) || failed );
			} )
			.catch( function () {
				btn.disabled = false;
				btn.innerHTML = original;
				window.alert( failed );
			} );
	} );
}() );
