/**
 * Failed syncs screen: retry one, the selected or all.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoFailed;
	if ( ! cfg ) { return; }

	var nonce   = cfg.nonce;
	// Keyed exactly as read_filters() reads them, so the object can be
	// spread straight into a request body: a bulk retry that walked a
	// different set from the one on screen is the failure this whole
	// screen exists to stop making by hand.
	var filters = cfg.filters;
	var canRetry = cfg.canRetry;
	var msg     = document.getElementById( 'sellaigo-fo-msg' );
	var selBtn  = document.getElementById( 'sellaigo-fo-retry-selected' );
	var s       = cfg.strings;

	function say( t, ok ) { if ( msg ) { msg.textContent = t; msg.className = 'sellaigo-msg ' + ( ok ? 'is-ok' : 'is-err' ); } }
	function post( action, fields ) {
		var d = new FormData();
		d.append( 'action', action ); d.append( 'nonce', nonce );
		Object.keys( fields ).forEach( function ( k ) {
			var v = fields[ k ];
			// PHP only sees an array under a `name[]` key, and the
			// selection is always an array.
			if ( Array.isArray( v ) ) { v.forEach( function ( item ) { d.append( k + '[]', item ); } ); return; }
			d.append( k, v );
		} );
		return fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: d } ).then( function ( r ) { return r.json(); } );
	}
	function boxes( sel ) { return Array.prototype.slice.call( document.querySelectorAll( sel ) ); }
	function picked() { return boxes( '.sellaigo-fo-pick:checked' ); }

	function refresh() {
		if ( ! selBtn ) { return; }
		var n = picked().length;
		selBtn.textContent = s.selected.replace( '%d', n );
		selBtn.disabled = ! canRetry || 0 === n;
	}

	document.addEventListener( 'change', function ( e ) {
		if ( 'sellaigo-fo-cb-all' === e.target.id ) {
			boxes( '.sellaigo-fo-pick:not([disabled])' ).forEach( function ( b ) { b.checked = e.target.checked; } );
			refresh();
			return;
		}
		if ( e.target.classList && e.target.classList.contains( 'sellaigo-fo-pick' ) ) { refresh(); }
	} );

	// ── One row ──────────────────────────────────────────────────
	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest ? e.target.closest( '.sellaigo-fo-retry' ) : null;
		if ( ! b ) { return; }
		var row = b.closest( 'tr' );
		b.disabled = true;
		post( 'sellaigo_failed_retry', { order_id: row.getAttribute( 'data-order' ) } ).then( function ( j ) {
			if ( j && j.success ) {
				b.replaceWith( document.createTextNode( ( j.data && j.data.message ) || '' ) );
				row.style.opacity = '.55';
				// Untick it, or the next bulk send would spend a second
				// attempt on an order already on its way.
				var box = row.querySelector( '.sellaigo-fo-pick' );
				if ( box ) { box.checked = false; box.disabled = true; }
				refresh();
				return;
			}
			b.disabled = false;
			say( ( j && j.data && j.data.message ) || s.failed, false );
		} ).catch( function () { b.disabled = false; say( s.failed, false ); } );
	} );

	// ── The ticked rows ──────────────────────────────────────────
	function sendSelected( ids, queued, skipped ) {
		say( s.working, true );
		post( 'sellaigo_failed_retry_selected', { order_ids: ids } ).then( function ( j ) {
			if ( ! j || ! j.success ) { refresh(); say( ( j && j.data && j.data.message ) || s.failed, false ); return; }
			queued  += j.data.queued;
			skipped += j.data.skipped;
			// retry_orders() caps each call and hands back what it did
			// not reach; stopping here would report a long selection as
			// sent when only its first batch was.
			if ( j.data.remaining && j.data.remaining.length ) { sendSelected( j.data.remaining, queued, skipped ); return; }
			say( s.done.replace( '%1$d', queued ).replace( '%2$d', skipped ), true );
			setTimeout( function () { location.reload(); }, 900 );
		} ).catch( function () { refresh(); say( s.failed, false ); } );
	}

	if ( selBtn ) {
		selBtn.addEventListener( 'click', function () {
			var ids = picked().map( function ( b ) {
				var row = b.closest( 'tr' );
				return row ? row.getAttribute( 'data-order' ) : '';
			} ).filter( Boolean );
			if ( ! ids.length ) { return; }
			selBtn.disabled = true;
			sendSelected( ids, 0, 0 );
		} );
	}

	// ── Everything this view selects ─────────────────────────────
	var scopeBtn = document.getElementById( 'sellaigo-fo-retry-scope' );
	if ( scopeBtn ) {
		scopeBtn.addEventListener( 'click', function () {
			scopeBtn.disabled = true;
			var queued = 0, skipped = 0;
			// Cursored: a retried order keeps its attempt count and an
			// un-retryable one never leaves the set, so walking by
			// offset is the only way past them. The filters ride along
			// so the walk covers exactly what is on screen.
			( function step( offset ) {
				say( s.working, true );
				post( 'sellaigo_failed_retry_all', Object.assign( { offset: offset }, filters ) ).then( function ( j ) {
					if ( ! j || ! j.success ) { scopeBtn.disabled = false; say( ( j && j.data && j.data.message ) || s.failed, false ); return; }
					queued += j.data.queued; skipped += j.data.skipped;
					// The cursor must have MOVED, not merely be short of
					// the total: if rows leave the set mid-walk the total
					// goes stale, a page comes back empty, and "resume
					// where we were" becomes an unbreakable loop of
					// requests against the same offset.
					if ( j.data.next_offset > offset && j.data.next_offset < j.data.total ) { step( j.data.next_offset ); return; }
					say( s.done.replace( '%1$d', queued ).replace( '%2$d', skipped ), true );
					setTimeout( function () { location.reload(); }, 900 );
				} ).catch( function () { scopeBtn.disabled = false; say( s.failed, false ); } );
			} )( 0 );
		} );
	}

	refresh();
} )();
