/**
 * Products list: push one product to SellAIGo.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoProducts;
	if ( ! cfg ) { return; }

	var nonce = cfg.nonce;
	document.addEventListener( 'click', function ( e ) {
		var b = e.target && e.target.classList && e.target.classList.contains( 'sellaigo-sync-product' ) ? e.target : null;
		if ( ! b ) { return; }
		e.preventDefault();
		b.disabled = true;
		var orig = b.textContent;
		b.textContent = cfg.syncing;
		var data = new FormData();
		data.append( 'action', 'sellaigo_product_sync' );
		data.append( 'nonce', nonce );
		data.append( 'product_id', b.getAttribute( 'data-product' ) );
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.success ) {
					var s = document.createElement( 'span' );
					s.className = 'sellaigo-prod-synced';
					s.style.cssText = 'color:#00844a;font-weight:600;white-space:nowrap';
					s.textContent = '✓ ' + cfg.synced;
					b.parentNode.replaceChild( s, b );
				} else {
					b.disabled = false;
					b.textContent = orig;
					window.alert( ( j && j.data && j.data.message ) || cfg.failed );
				}
			} )
			.catch( function () { b.disabled = false; b.textContent = orig; window.alert( cfg.failed ); } );
	} );
} )();
