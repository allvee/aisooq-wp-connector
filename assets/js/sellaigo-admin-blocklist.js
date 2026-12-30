/**
 * Block list screen: add and remove entries.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoBlocklist;
	if ( ! cfg ) { return; }

	var nonce = cfg.nonce;
	var msg   = document.getElementById( 'sellaigo-b-msg' );
	var strings = cfg.strings;

	function post( action, fields ) {
		var d = new FormData();
		d.append( 'action', action );
		d.append( 'nonce', nonce );
		Object.keys( fields ).forEach( function ( k ) { d.append( k, fields[ k ] ); } );
		return fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: d } )
			.then( function ( r ) { return r.json(); } );
	}
	function say( text, ok ) {
		if ( ! msg ) { return; }
		msg.textContent = text;
		msg.className = 'sellaigo-msg ' + ( ok ? 'is-ok' : 'is-err' );
	}
	function handle( p ) {
		return p.then( function ( j ) {
			if ( j && j.success ) {
				say( ( j.data && j.data.message ) || '', true );
				if ( j.data && j.data.reload ) { setTimeout( function () { location.reload(); }, 600 ); }
				return;
			}
			// Never silent: a failure the operator cannot see is a
			// block they think they applied and did not.
			say( ( j && j.data && j.data.message ) || strings.failed, false );
		} ).catch( function () { say( strings.failed, false ); } );
	}

	var addBtn = document.getElementById( 'sellaigo-b-add' );
	if ( addBtn ) {
		addBtn.addEventListener( 'click', function () {
			addBtn.disabled = true;
			handle( post( 'sellaigo_block_add', {
				type:   document.getElementById( 'sellaigo-b-type' ).value,
				value:  document.getElementById( 'sellaigo-b-value' ).value,
				mode:   document.getElementById( 'sellaigo-b-mode' ).value,
				days:   document.getElementById( 'sellaigo-b-days' ).value,
				reason: document.getElementById( 'sellaigo-b-reason' ).value
			} ) ).then( function () { addBtn.disabled = false; } );
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var q = e.target.closest ? e.target.closest( '.sellaigo-b-quick' ) : null;
		if ( q ) {
			q.disabled = true;
			handle( post( 'sellaigo_block_add', {
				type: q.getAttribute( 'data-type' ),
				value: q.getAttribute( 'data-value' ),
				mode: q.getAttribute( 'data-mode' ),
				days: 0,
				reason: ''
			} ) );
			return;
		}
		var r = e.target.closest ? e.target.closest( '.sellaigo-b-remove' ) : null;
		if ( r && window.confirm( strings.confirm ) ) {
			r.disabled = true;
			handle( post( 'sellaigo_block_remove', { id: r.getAttribute( 'data-id' ) } ) );
		}
	} );
} )();
