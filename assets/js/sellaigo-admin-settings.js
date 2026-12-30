/**
 * Settings screen: tabs, search, dependent fields, unsaved bar, Verify and Sync.
 *
 * @package SellAIGo
 */
( function () {
	var cfg = window.SellAIGoSettings;
	if ( ! cfg ) { return; }

	var wrap = document.querySelector( '.wrap.sellaigo-app' );
	if ( ! wrap ) { return; }

	/* ── Tabs ────────────────────────────────────────────────────────
	 * One tablist at every width. The nav is a column on a desktop and
	 * a scrolling row of pills on a phone, but it is the same six
	 * buttons either way — see SellAIGo_Admin_Shell::sidebar() for why
	 * rendering a second set was wrong. */
	var tabs   = [].slice.call( wrap.querySelectorAll( '.sellaigo-tab' ) );
	var panels = [].slice.call( wrap.querySelectorAll( '.sellaigo-panel' ) );
	var KEY    = 'sellaigo_settings_tab';
	var current = '';

	function show( name, focusTab ) {
		if ( ! name || ! panels.some( function ( p ) { return p.dataset.panel === name; } ) ) {
			name = cfg.defaultTab;
		}
		current = name;
		panels.forEach( function ( p ) { p.hidden = p.dataset.panel !== name; } );
		tabs.forEach( function ( t ) {
			var on = t.dataset.tab === name;
			t.classList.toggle( 'is-active', on );
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			t.tabIndex = on ? 0 : -1;
			if ( on && focusTab ) { t.focus(); }
			// Keep the active item in view while the nav is a scroller.
			if ( on && t.scrollIntoView ) { t.scrollIntoView( { block: 'nearest', inline: 'nearest' } ); }
		} );
		try { window.sessionStorage.setItem( KEY, name ); } catch ( e ) {}
		if ( history.replaceState ) {
			history.replaceState( null, '', '#' + name );
		}
	}

	tabs.forEach( function ( t, i ) {
		t.addEventListener( 'click', function () { show( t.dataset.tab ); } );
		// Roving focus: a tablist is one stop, arrows move within it.
		t.addEventListener( 'keydown', function ( e ) {
			/*
			 * Both axes are accepted because the nav is a column on a
			 * desktop and a row on a phone, and the same markup serves
			 * both. Binding only one pair would leave whichever arrow
			 * matches what the user sees doing nothing.
			 */
			var d = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1, Home: -Infinity, End: Infinity }[ e.key ];
			if ( undefined === d ) { return; }
			e.preventDefault();
			var next = d === -Infinity ? 0 : d === Infinity ? tabs.length - 1 : ( i + d + tabs.length ) % tabs.length;
			show( tabs[ next ].dataset.tab, true );
		} );
	} );
	// The setup guide's steps are shortcuts to the tab that finishes them.
	[].slice.call( wrap.querySelectorAll( '[data-goto]' ) ).forEach( function ( b ) {
		b.addEventListener( 'click', function () { show( b.dataset.goto ); } );
	} );

	var stored = '';
	try { stored = window.sessionStorage.getItem( KEY ) || ''; } catch ( e ) {}
	show( ( location.hash || '' ).replace( '#', '' ) || stored );

	/* ── Search ──────────────────────────────────────────────────────
	 * With six tabs, "which tab is that in?" is the problem the
	 * grouping created. The index is built from the rendered labels
	 * rather than from a hand-kept list, so a setting added to a panel
	 * is findable the same day without anyone remembering to register
	 * it — the failure mode of every hardcoded search index. */
	var index = [];
	panels.forEach( function ( p ) {
		var tabBtn = wrap.querySelector( '#sellaigo-tab-' + p.dataset.panel );
		var tabLbl = tabBtn ? ( tabBtn.querySelector( 'span' ) || {} ).textContent || '' : '';
		[].slice.call( p.querySelectorAll( '.sellaigo-field, .sellaigo-check, .sellaigo-row-item' ) ).forEach( function ( f ) {
			var label = f.querySelector( '.h, .sellaigo-row-item__label' );
			var text  = ( label ? label.textContent : f.textContent ) || '';
			text = text.replace( /\s+/g, ' ' ).trim();
			if ( ! text ) { return; }
			// A whole field's prose makes every query match everything.
			if ( text.length > 60 ) { text = text.slice( 0, 60 ).trim() + '…'; }
			index.push( { text: text, hay: text.toLowerCase(), tab: p.dataset.panel, tabLabel: tabLbl, el: f } );
		} );
	} );

	var NO_MATCH = cfg.noMatch;

	function wireSearch( input ) {
		if ( ! input ) { return; }
		var box = input.closest( '.sellaigo-search' );
		var pop = null;
		var hits = [];
		var at = -1;

		function close() {
			if ( pop ) { pop.remove(); pop = null; }
			at = -1;
			input.setAttribute( 'aria-expanded', 'false' );
		}

		function pick( h ) {
			close();
			input.value = '';
			show( h.tab );
			// Highlight rather than only scroll: on a short panel the
			// scroll is a no-op and the jump looks like nothing happened.
			h.el.classList.add( 'is-found' );
			setTimeout( function () { h.el.classList.remove( 'is-found' ); }, 1600 );
			if ( h.el.scrollIntoView ) { h.el.scrollIntoView( { block: 'center' } ); }
			var focusable = h.el.querySelector( 'input, select, textarea' );
			if ( focusable ) { focusable.focus( { preventScroll: true } ); }
		}

		function render() {
			if ( pop ) { pop.remove(); }
			pop = document.createElement( 'div' );
			pop.className = 'sellaigo-results';
			pop.setAttribute( 'role', 'listbox' );
			if ( ! hits.length ) {
				var none = document.createElement( 'div' );
				none.className = 'sellaigo-results__none';
				none.textContent = NO_MATCH;
				pop.appendChild( none );
			}
			hits.forEach( function ( h, i ) {
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'sellaigo-results__item' + ( i === at ? ' is-active' : '' );
				b.setAttribute( 'role', 'option' );
				b.setAttribute( 'aria-selected', i === at ? 'true' : 'false' );
				var l = document.createElement( 'span' );
				l.textContent = h.text;
				var t = document.createElement( 'span' );
				t.className = 'sellaigo-results__tab';
				t.textContent = h.tabLabel;
				b.appendChild( l );
				b.appendChild( t );
				b.addEventListener( 'mousedown', function ( e ) { e.preventDefault(); pick( h ); } );
				pop.appendChild( b );
			} );
			box.appendChild( pop );
			input.setAttribute( 'aria-expanded', 'true' );
		}

		input.setAttribute( 'role', 'combobox' );
		input.setAttribute( 'aria-expanded', 'false' );
		input.setAttribute( 'aria-autocomplete', 'list' );

		input.addEventListener( 'input', function () {
			var q = input.value.trim().toLowerCase();
			if ( ! q ) { close(); return; }
			var seen = {};
			hits = index.filter( function ( r ) {
				if ( r.hay.indexOf( q ) === -1 || seen[ r.text ] ) { return false; }
				seen[ r.text ] = 1;
				return true;
			} ).slice( 0, 8 );
			at = hits.length ? 0 : -1;
			render();
		} );

		input.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) { input.value = ''; close(); return; }
			if ( ! pop || ! hits.length ) { return; }
			if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) {
				e.preventDefault();
				at = ( at + ( 'ArrowDown' === e.key ? 1 : -1 ) + hits.length ) % hits.length;
				render();
			} else if ( 'Enter' === e.key ) {
				e.preventDefault();
				pick( hits[ at < 0 ? 0 : at ] );
			}
		} );

		input.addEventListener( 'blur', function () { setTimeout( close, 120 ); } );
	}
	wireSearch( document.getElementById( 'sellaigo-find' ) );

	/* ── Status chips ────────────────────────────────────────────── */
	[].slice.call( wrap.querySelectorAll( '.sellaigo-chip input[type="checkbox"]' ) ).forEach( function ( cb ) {
		cb.addEventListener( 'change', function () {
			cb.closest( '.sellaigo-chip' ).classList.toggle( 'is-on', cb.checked );
		} );
	} );

	/* ── Dependent fields ────────────────────────────────────────────
	 * Dimmed, not hidden: an operator who came to change this setting
	 * must still find it, and a control that disappears reads as a
	 * missing feature rather than an inactive one. */
	function syncDeps() {
		[].slice.call( wrap.querySelectorAll( '[data-requires]' ) ).forEach( function ( f ) {
			var src = wrap.querySelector( '[name="sellaigo[' + f.dataset.requires + ']"]' );
			var on  = ! src || src.checked;
			f.classList.toggle( 'is-inactive', ! on );
			var note = f.querySelector( '.sellaigo-dep-note' );
			if ( ! note ) {
				note = document.createElement( 'p' );
				note.className = 'description sellaigo-dep-note';
				f.appendChild( note );
			}
			note.textContent = f.dataset.requiresNote;
			note.hidden = on;
		} );
	}
	syncDeps();

	/* ── Unsaved changes ─────────────────────────────────────────────
	 * Most of the form is off-screen behind a tab, so an edit made two
	 * tabs ago is easy to walk away from. The bar is the only thing
	 * that says so, and it offers both ways out. */
	var form    = document.getElementById( 'sellaigo-settings-form' );
	var bar     = document.getElementById( 'sellaigo-unsaved' );
	var isDirty = false;
	if ( form ) {
		// Compare against the state the page loaded with, rather than
		// latching on the first input event. A password manager filling
		// the secret field fires a real input event on load, and a
		// "you have unsaved changes" warning nobody caused is the kind
		// of false alarm that teaches people to click through warnings.
		var serialise = function () {
			var out = [];
			[].slice.call( form.elements ).forEach( function ( el ) {
				if ( ! el.name ) { return; }
				out.push( el.name + '=' + ( ( 'checkbox' === el.type || 'radio' === el.type ) ? ( el.checked ? 1 : 0 ) : el.value ) );
			} );
			return out.join( '&' );
		};
		var initial = serialise();

		var recheck = function () {
			var now = serialise() !== initial;
			if ( now === isDirty ) { return; }
			isDirty = now;
			if ( bar ) { bar.hidden = ! now; }
			wrap.classList.toggle( 'is-dirty', now );
		};
		form.addEventListener( 'input', recheck );
		form.addEventListener( 'change', function () { syncDeps(); recheck(); } );
		form.addEventListener( 'submit', function () { isDirty = false; } );
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( ! isDirty ) { return; }
			e.preventDefault();
			e.returnValue = '';
		} );

		var proxy = document.getElementById( 'sellaigo-save-proxy' );
		if ( proxy ) {
			/*
			 * Clicks the one real submit rather than being a second one
			 * — see the comment where this button is printed. Found by
			 * id and not by a name attribute selector: this comment is
			 * JavaScript, so it is printed into the page, and spelling
			 * the submit's name out here would put that string in the
			 * source a second time. test-settings-page.php counts those
			 * occurrences to prove there is only one such control, and
			 * a comment must not be what breaks it.
			 */
			proxy.addEventListener( 'click', function () {
				var real = document.getElementById( 'sellaigo-save' );
				if ( real ) { real.click(); }
			} );
		}
		var discard = document.getElementById( 'sellaigo-discard' );
		if ( discard ) {
			discard.addEventListener( 'click', function () {
				form.reset();
				// `reset()` restores the DOM defaults, which are the
				// values this page rendered with — the same baseline
				// `initial` was taken from. Everything derived from
				// those values has to be recomputed by hand.
				[].slice.call( wrap.querySelectorAll( '.sellaigo-chip input[type="checkbox"]' ) ).forEach( function ( cb ) {
					cb.closest( '.sellaigo-chip' ).classList.toggle( 'is-on', cb.checked );
				} );
				syncDeps();
				recheck();
			} );
		}
	}

	/* ── Verify + Sync ───────────────────────────────────────────── */
	var out   = document.getElementById( 'sellaigo-test-result' );
	var nonce = cfg.nonce;
	var toastEl = null;
	var toastT  = null;

	/*
	 * The toast is the design's feedback, and it is `aria-hidden` on
	 * purpose: `out` in the app bar already carries the same words in a
	 * live region that does not vanish after two seconds. Announcing
	 * both would say everything twice.
	 */
	function toast( msg, ok ) {
		if ( ! toastEl ) {
			toastEl = document.createElement( 'div' );
			toastEl.className = 'sellaigo-toast';
			toastEl.setAttribute( 'aria-hidden', 'true' );
			wrap.appendChild( toastEl );
		}
		toastEl.className = 'sellaigo-toast' + ( ok ? '' : ' is-err' );
		toastEl.textContent = msg;
		toastEl.hidden = false;
		clearTimeout( toastT );
		toastT = setTimeout( function () { toastEl.hidden = true; }, 2600 );
	}

	// Every button that can start one of these requests. Disabling them
	// for the duration is not cosmetic: without it a second click queues
	// a second backfill, and `aria-busy` is the only signal a
	// screen-reader user gets that anything is happening at all.
	var actionBtns = [].slice.call( document.querySelectorAll( '#sellaigo-test-connection, .sellaigo-sync' ) );
	function setBusy( busy ) {
		actionBtns.forEach( function ( b ) {
			b.disabled = busy;
			b.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
		} );
	}
	function call( action, pending, entity ) {
		setBusy( true );
		out.textContent = pending;
		out.className = 'sellaigo-appbar__result is-pending';
		var data = new FormData();
		data.append( 'action', action );
		data.append( 'nonce', nonce );
		if ( entity ) { data.append( 'entity', entity ); }
		fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				setBusy( false );
				var ok  = !! ( j && j.success );
				var msg = ( j && j.data && j.data.message ) ? j.data.message : 'Error';
				out.textContent = msg;
				out.className = 'sellaigo-appbar__result ' + ( ok ? 'is-ok' : 'is-err' );
				toast( msg, ok );
				// Verify success returns a fresh store profile + permissions;
				// reload to render the overview from the saved status.
				if ( ok && j.data && j.data.reload ) {
					isDirty = false;
					setBusy( true ); // the page is about to go
					setTimeout( function () { location.reload(); }, 900 );
				}
			} )
			.catch( function () {
				setBusy( false );
				var msg = cfg.failed;
				out.textContent = msg;
				out.className = 'sellaigo-appbar__result is-err';
				toast( msg, false );
			} );
	}
	var t = document.getElementById( 'sellaigo-test-connection' );
	if ( t ) { t.addEventListener( 'click', function () { call( 'sellaigo_test', cfg.verifying ); } ); }
	var pending = cfg.queueing;
	[].slice.call( document.querySelectorAll( '.sellaigo-sync' ) ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			call( 'sellaigo_sync', pending, b.getAttribute( 'data-entity' ) );
		} );
	} );
} )();
