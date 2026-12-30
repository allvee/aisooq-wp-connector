/**
 * Orders list: push one order to SellAIGo.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoOrders;
	if ( ! cfg ) { return; }

	var nonce = cfg.nonce;
	document.addEventListener( 'click', function ( e ) {
		// closest(), not the target itself: on touch the press often
		// lands on a node inside the button.
		var b = e.target && e.target.closest ? e.target.closest( '.sellaigo-sync-order' ) : null;
		if ( ! b || b.disabled ) { return; }
		e.preventDefault();
		b.disabled = true;
		// The label lives in aria-label now, not in text — writing to
		// textContent would delete the icon element inside the button.
		var icon = b.querySelector( '.dashicons' );
		var orig = { label: b.getAttribute( 'aria-label' ), title: b.getAttribute( 'title' ), icon: icon ? icon.className : '' };
		b.classList.add( 'is-busy' );
		b.setAttribute( 'aria-label', cfg.syncing );
		b.setAttribute( 'title', cfg.syncing );
		if ( icon ) { icon.className = 'dashicons dashicons-update'; }
		// A failed push must leave the control exactly as it was, or the
		// row starts claiming a state the platform never reached.
		function restore() {
			b.disabled = false;
			b.classList.remove( 'is-busy' );
			if ( orig.label ) { b.setAttribute( 'aria-label', orig.label ); }
			if ( orig.title ) { b.setAttribute( 'title', orig.title ); }
			if ( icon && orig.icon ) { icon.className = orig.icon; }
		}
		var data = new FormData();
		data.append( 'action', 'sellaigo_order_sync' );
		data.append( 'nonce', nonce );
		data.append( 'order_id', b.getAttribute( 'data-order' ) );
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				b.classList.remove( 'is-busy' );
				if ( j && j.success ) {
					// Leave the button in place and turn it into Resync,
					// so a corrected order can be pushed again without a
					// page reload — replacing it with a badge is what
					// made a synced order a dead end in the first place.
					var cell = b.parentNode;
					if ( ! cell.querySelector( '.sellaigo-order-synced' ) ) {
						var s = document.createElement( 'span' );
						s.className = 'sellaigo-order-synced';
						s.setAttribute( 'role', 'img' );
						s.setAttribute( 'aria-label', cfg.synced );
						s.innerHTML = '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>';
						cell.insertBefore( s, b );
					}
					b.classList.add( 'is-resync' );
					b.setAttribute( 'aria-label', cfg.resync );
					b.setAttribute( 'title', cfg.resync );
					if ( icon ) { icon.className = 'dashicons dashicons-update'; }
					b.disabled = false;
				} else {
					restore();
					window.alert( ( j && j.data && j.data.message ) || cfg.failed );
				}
			} )
			.catch( function () { restore(); window.alert( cfg.failed ); } );
	} );
} )();
