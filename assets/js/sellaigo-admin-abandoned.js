/**
 * Unfinished carts screen: search, filters, row and bulk actions.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoAbandoned;
	if ( ! cfg ) { return; }

	var nonce   = cfg.nonce;
	var strings = cfg.strings;
	function post( data ) {
		data.append( 'nonce', nonce );
		return fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } ).then( function ( r ) { return r.json(); } );
	}
	function fd( action, extra ) {
		var d = new FormData();
		d.append( 'action', action );
		for ( var k in ( extra || {} ) ) { d.append( k, extra[ k ] ); }
		return d;
	}

	// ── AJAX search + filters ──────────────────────────────────────
	var search = document.getElementById( 'sellaigo-search' );
	var product = document.getElementById( 'sellaigo-product' );
	var from = document.getElementById( 'sellaigo-from' );
	var to = document.getElementById( 'sellaigo-to' );
	var spin = document.getElementById( 'sellaigo-spin' );
	var rowsBody = document.getElementById( 'sellaigo-rows' );
	var countEl = document.getElementById( 'sellaigo-count' );
	var cbAll = document.getElementById( 'sellaigo-cb-all' );
		var bulkCount = document.getElementById( 'sellaigo-bulk-count' );
		var statusFilter = cfg.status;
		function selectedKeys() { return Array.prototype.map.call( rowsBody.querySelectorAll( '.sellaigo-cb:checked' ), function ( c ) { return c.value; } ); }
		function updateBulkCount() { if ( bulkCount ) { bulkCount.textContent = strings.selected.replace( '%d', selectedKeys().length ); } }
	var t = null;
	function runQuery() {
		spin.classList.add( 'is-active' );
		post( fd( 'sellaigo_abandoned_query', {
			status: statusFilter,
			search: search.value,
			product: product.value,
			from: from.value,
			to: to.value
		} ) ).then( function ( j ) {
			spin.classList.remove( 'is-active' );
			if ( j && j.success ) {
				showQueryError( '' );
				rowsBody.innerHTML = j.data.html;
				countEl.textContent = strings.count.replace( '%d', j.data.count );
				if ( cbAll ) { cbAll.checked = false; }
				bindRows();
				updateBulkCount();
				return;
			}
			// A failed search used to do NOTHING visible: the spinner stopped
			// and the previous results stayed on screen, so an expired nonce or
			// a server error looked exactly like "no matching carts" — and the
			// operator would go on acting on rows that no longer answer the
			// filter they can see.
			showQueryError( ( j && j.data && j.data.message ) ? j.data.message : strings.queryFailed );
		} ).catch( function () {
			spin.classList.remove( 'is-active' );
			showQueryError( strings.queryFailed );
		} );
	}
	function showQueryError( msg ) {
		var box = document.getElementById( 'sellaigo-query-error' );
		if ( ! box ) { return; }
		box.textContent = msg || '';
		box.hidden = ! msg;
	}
	function debounced() { clearTimeout( t ); t = setTimeout( runQuery, 300 ); }
	if ( search ) { search.addEventListener( 'input', debounced ); }
	[ product, from, to ].forEach( function ( el ) { if ( el ) { el.addEventListener( 'change', runQuery ); } } );
	var clear = document.getElementById( 'sellaigo-clear' );
	if ( clear ) {
		clear.addEventListener( 'click', function () {
			search.value = '';
			product.value = '0';
			from.value = '';
			to.value = '';
			/*
			 * Assigning `.value` fires nothing, so the date picker that
			 * owns these two inputs would go on showing the range it
			 * last applied — a control claiming a filter that is no
			 * longer filtering. `input` rather than `change`, because
			 * `change` is what the picker fires when IT applies and is
			 * already wired to runQuery below; using it here would run
			 * the query twice for one press.
			 */
			from.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			runQuery();
		} );
	}

	// ── Row actions (delegated) ────────────────────────────────────
	function closeMenus( except ) {
			Array.prototype.forEach.call( rowsBody.querySelectorAll( '.sellaigo-menu' ), function ( m ) {
				if ( m !== except ) { m.hidden = true; var b = m.parentNode.querySelector( '.sellaigo-menu-btn' ); if ( b ) { b.setAttribute( 'aria-expanded', 'false' ); } }
			} );
		}
			/**
			 * Bind the courier controls inside `scope`.
			 *
			 * Scoped rather than global because a check replaces only its own
			 * cell — re-binding the whole table there would stack a second
			 * listener on every other row, and the next click would fire two
			 * (paid) lookups.
			 */
			function bindCourier( scope ) {
				// Show / hide the saved per-courier breakdown.
				Array.prototype.forEach.call( scope.querySelectorAll( '.sellaigo-courier-toggle' ), function ( btn ) {
					btn.addEventListener( 'click', function () {
						var wrap = btn.closest( '.sellaigo-courier' );
						var box = wrap ? wrap.querySelector( '.sellaigo-courier-detail' ) : null;
						if ( ! box ) { return; }
						box.hidden = ! box.hidden;
						btn.setAttribute( 'aria-expanded', box.hidden ? 'false' : 'true' );
					} );
				} );
				// Check / recheck. The server saves the result and hands back the
				// rendered cell, so what shows here is what a reload renders —
				// the result can no longer be a screen-only artefact.
				Array.prototype.forEach.call( scope.querySelectorAll( '.sellaigo-check-courier' ), function ( btn ) {
					btn.addEventListener( 'click', function () {
						var wrap = btn.closest( '.sellaigo-courier' );
						var tr = btn.closest( 'tr' );
						var key = tr ? tr.getAttribute( 'data-key' ) : '';
						var original = btn.innerHTML;
						btn.disabled = true; btn.textContent = '…';
						post( fd( 'sellaigo_abandoned_courier', { session_key: key } ) ).then( function ( j ) {
							if ( j && j.success && j.data.html && wrap && wrap.parentNode ) {
								var tmp = document.createElement( 'div' );
								tmp.innerHTML = j.data.html;
								var fresh = tmp.firstElementChild;
								if ( fresh ) {
									wrap.parentNode.replaceChild( fresh, wrap );
									bindCourier( fresh );
									return;
								}
							}
							btn.disabled = false;
							btn.innerHTML = original;
							window.alert( ( j && j.data && j.data.message ) ? j.data.message : strings.failed );
						} ).catch( function () { btn.disabled = false; btn.innerHTML = original; window.alert( strings.failed ); } );
					} );
				} );
			}

		function bindRows() {
			Array.prototype.forEach.call( rowsBody.querySelectorAll( '.sellaigo-cb' ), function ( c ) { c.addEventListener( 'change', updateBulkCount ); } );
			Array.prototype.forEach.call( rowsBody.querySelectorAll( '.sellaigo-menu-btn' ), function ( btn ) {
				btn.addEventListener( 'click', function ( e ) {
					e.stopPropagation();
					var menu = btn.parentNode.querySelector( '.sellaigo-menu' );
					var willOpen = menu.hidden;
					closeMenus( menu );
					menu.hidden = ! willOpen;
					btn.setAttribute( 'aria-expanded', willOpen ? 'true' : 'false' );
				} );
			} );
			bindCourier( rowsBody );
		Array.prototype.forEach.call( rowsBody.querySelectorAll( '.sellaigo-act' ), function ( btn ) {
			btn.addEventListener( 'click', function () {
				var tr = btn.closest( 'tr' );
				var key = tr ? tr.getAttribute( 'data-key' ) : '';
				var op = btn.getAttribute( 'data-op' );
				if ( op === 'details' ) { closeMenus( null ); openDetails( key ); return; }
				if ( op === 'delete' && ! window.confirm( strings.confirmDel ) ) { return; }
				if ( op === 'fake' && ! window.confirm( strings.confirmFake ) ) { return; }
				if ( op === 'resync' ) {
					btn.disabled = true; var orig = btn.textContent; btn.textContent = strings.syncing;
					post( fd( 'sellaigo_abandoned_resync', { scope: 'one', session_key: key } ) ).then( function ( j ) {
						btn.textContent = ( j && j.success ) ? ( '✓ ' + ( j.data.message || '' ) ) : ( ( j && j.data && j.data.message ) || strings.failed );
						if ( ! ( j && j.success ) ) { btn.disabled = false; btn.textContent = orig; alert( ( j && j.data && j.data.message ) || strings.failed ); }
					} ).catch( function () { btn.disabled = false; btn.textContent = orig; } );
					return;
				}
				btn.disabled = true; var original = btn.textContent; btn.textContent = strings.working;
				post( fd( 'sellaigo_abandoned_action', { op: op, session_key: key } ) ).then( function ( j ) {
					if ( j && j.success ) {
						if ( j.data.removeRow && tr ) { tr.parentNode.removeChild( tr ); return; }
						if ( j.data.orderUrl ) { window.location = j.data.orderUrl; return; }
						if ( j.data.reload ) { runQuery(); return; }
					} else {
						btn.disabled = false; btn.textContent = original;
						alert( ( j && j.data && j.data.message ) || strings.failed );
					}
				} ).catch( function () { btn.disabled = false; btn.textContent = original; alert( strings.failed ); } );
			} );
		} );
	}
	function openDetails( key ) {
		var root = document.getElementById( 'sellaigo-modal-root' );
		var xBtn = '<button class="sellaigo-x" aria-label="' + strings.close + '">×</button>';
		root.innerHTML = '<div class="sellaigo-modal-bg"><div class="sellaigo-modal" role="dialog" aria-modal="true" aria-label="' + strings.detailsTitle + '">' + xBtn + '<p>' + strings.working + '</p></div></div>';
		var bg = root.querySelector( '.sellaigo-modal-bg' );
		function onKey( e ) { if ( e.key === 'Escape' ) { close(); } }
		function close() { root.innerHTML = ''; document.removeEventListener( 'keydown', onKey ); }
		document.addEventListener( 'keydown', onKey );
		bg.addEventListener( 'click', function ( e ) { if ( e.target === bg ) { close(); } } );
		function bindX() { var x = root.querySelector( '.sellaigo-x' ); if ( x ) { x.addEventListener( 'click', close ); x.focus(); } }
		bindX();
		post( fd( 'sellaigo_abandoned_details', { session_key: key } ) ).then( function ( j ) {
			var box = root.querySelector( '.sellaigo-modal' );
			if ( ! box ) { return; }
			box.innerHTML = xBtn + ( ( j && j.success ) ? j.data.html : '<p>' + ( ( j && j.data && j.data.message ) || strings.failed ) + '</p>' );
			bindX();
		} );
	}
	bindRows();

	// ── Resync all ─────────────────────────────────────────────────
	// Close any open row-action menu on an outside click.
		document.addEventListener( 'click', function () { closeMenus( null ); } );

		// ── Select-all + bulk actions ──────────────────────────────────
		if ( cbAll ) {
			cbAll.addEventListener( 'change', function () {
				Array.prototype.forEach.call( rowsBody.querySelectorAll( '.sellaigo-cb' ), function ( c ) { c.checked = cbAll.checked; } );
				updateBulkCount();
			} );
		}
		var bulkOp = document.getElementById( 'sellaigo-bulk-op' );
		var bulkApply = document.getElementById( 'sellaigo-bulk-apply' );
		var bulkMsg = document.getElementById( 'sellaigo-bulk-msg' );
		if ( bulkApply ) {
			bulkApply.addEventListener( 'click', function () {
				var op = bulkOp.value;
				if ( ! op ) { window.alert( strings.pickOp ); return; }
				var keys = selectedKeys();
				if ( ! keys.length ) { window.alert( strings.pickRows ); return; }
				var label = bulkOp.options[ bulkOp.selectedIndex ].text;
				if ( ! window.confirm( strings.confirmBulk.replace( '%1$s', label ).replace( '%2$d', keys.length ) ) ) { return; }
				bulkApply.disabled = true; bulkMsg.textContent = strings.working; bulkMsg.style.color = '#555';
				var d = fd( 'sellaigo_abandoned_bulk', { op: op } );
				keys.forEach( function ( k ) { d.append( 'keys[]', k ); } );
				post( d ).then( function ( j ) {
					bulkApply.disabled = false;
					bulkMsg.textContent = ( j && j.data && j.data.message ) ? j.data.message : strings.failed;
					bulkMsg.style.color = ( j && j.success ) ? '#146c43' : '#b32d2e';
					if ( j && j.success ) { bulkOp.value = ''; runQuery(); }
				} ).catch( function () { bulkApply.disabled = false; bulkMsg.textContent = strings.failed; bulkMsg.style.color = '#b32d2e'; } );
			} );
		}
		updateBulkCount();

		var all = document.getElementById( 'sellaigo-resync-all' );
	var msg = document.getElementById( 'sellaigo-resync-msg' );
	if ( all ) {
		all.addEventListener( 'click', function () {
			all.disabled = true; msg.textContent = strings.syncing; msg.style.color = '#555';
			post( fd( 'sellaigo_abandoned_resync', { scope: 'all' } ) ).then( function ( j ) {
				msg.textContent = ( j && j.data && j.data.message ) ? j.data.message : strings.failed;
				msg.style.color = ( j && j.success ) ? '#146c43' : '#b32d2e';
				if ( j && j.success ) { setTimeout( function () { location.reload(); }, 900 ); }
			} ).catch( function () { all.disabled = false; msg.textContent = strings.failed; msg.style.color = '#b32d2e'; } );
		} );
	}
} )();
