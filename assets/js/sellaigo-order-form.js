/**
 * The order form on a product page. It sends which product, how many and where
 * to; every figure it shows comes back from the shop.
 */
( function () {
	'use strict';

	var cfg = window.SellAIGoOrderForm;
	if ( ! cfg ) {
		return;
	}

	function call( action, data ) {
		data.set( 'action', 'sellaigo_form_' + action );
		data.set( 'nonce', cfg.nonce );
		return fetch( cfg.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( res ) {
			return res.json();
		} );
	}

	/** A cached page carries a nonce that has run out: get a fresh one and try once more. */
	function ask( action, data ) {
		return call( action, data ).then( function ( res ) {
			if ( res.success || ! res.data || 'nonce' !== res.data.field ) {
				return res;
			}
			return call( 'nonce', new FormData() ).then( function ( fresh ) {
				cfg.nonce = fresh.data.nonce;
				return call( action, data );
			} );
		} );
	}

	function token() {
		if ( window.crypto && window.crypto.getRandomValues ) {
			return Array.prototype.map.call( window.crypto.getRandomValues( new Uint8Array( 16 ) ), function ( b ) {
				return ( '0' + b.toString( 16 ) ).slice( -2 );
			} ).join( '' );
		}
		return '';
	}

	function setup( box ) {
		var form    = box.querySelector( 'form' );
		var dialog  = box.querySelector( 'dialog' );
		var sum     = form.querySelector( '[data-of-sum]' );
		var areas   = form.querySelector( '[data-of-areas]' );
		var list    = form.querySelector( '[data-of-arealist]' );
		var message = form.querySelector( '[data-of-message]' );
		var submit  = form.querySelector( '[type="submit"]' );
		var qty     = form.elements.qty;
		var label   = submit.textContent;
		var sent    = token();
		var challenge = '';
		var timer   = 0;
		var round   = 0;

		function values() {
			var data = new FormData( form );
			data.set( 'token', sent );
			data.set( 'challenge', challenge );
			return data;
		}

		function say( field, text ) {
			form.querySelectorAll( '[data-of-error]' ).forEach( function ( el ) {
				var mine = el.getAttribute( 'data-of-error' ) === field;
				var input = el.parentNode.querySelector( 'input, select, textarea' );
				el.textContent = mine ? text : '';
				if ( input ) {
					input.setAttribute( 'aria-invalid', mine ? 'true' : 'false' );
				}
			} );
			var place = field && form.querySelector( '[data-of-error="' + field + '"]' );
			message.textContent = field && ! place ? text : '';
			return place;
		}

		/** The code box is made only now that a code was sent; the page itself holds none. */
		function askCode( sentCode ) {
			var step  = document.createElement( 'div' );
			var words = document.createElement( 'p' );
			var field = document.createElement( 'p' );
			var title = document.createElement( 'label' );
			var input = document.createElement( 'input' );
			var error = document.createElement( 'span' );
			challenge = sentCode.challenge;
			label     = sentCode.button;
			step.className    = 'sellaigo-of__fields';
			field.className   = 'sellaigo-of__field';
			error.className   = 'sellaigo-of__error';
			error.setAttribute( 'data-of-error', 'code' );
			input.type         = 'text';
			input.name         = 'code';
			input.id           = 'sellaigo-of-code-' + form.elements.product_id.value;
			input.maxLength    = 6;
			input.inputMode    = 'numeric';
			input.autocomplete = 'one-time-code';
			title.htmlFor      = input.id;
			title.textContent  = sentCode.label;
			words.textContent  = sentCode.text;
			field.append( title, input, error );
			step.append( words, field );
			form.querySelector( '[data-of-details]' ).hidden = true;
			form.insertBefore( step, message );
			submit.textContent = label;
			input.focus();
		}

		function row( name, amount ) {
			var div = document.createElement( 'div' );
			var dt  = document.createElement( 'dt' );
			var dd  = document.createElement( 'dd' );
			dt.textContent = name;
			dd.textContent = amount;
			div.append( dt, dd );
			return div;
		}

		function drawAreas( options ) {
			var chosen = new FormData( form ).get( 'rate' );
			areas.hidden = ! options.length;
			list.replaceChildren.apply( list, options.map( function ( area ) {
				var wrap  = document.createElement( 'label' );
				var input = document.createElement( 'input' );
				input.type    = 'radio';
				input.name    = 'rate';
				input.value   = area.id;
				input.checked = area.id === chosen;
				wrap.append( input, document.createTextNode( area.label ) );
				return wrap;
			} ) );
		}

		function quote() {
			var mine = ++round;
			sum.classList.add( 'is-busy' );
			ask( 'quote', values() ).then( function ( res ) {
				if ( mine !== round ) {
					return;
				}
				sum.classList.remove( 'is-busy' );
				if ( ! res.success ) {
					sum.hidden = true;
					say( res.data.field, res.data.message );
					return;
				}
				[ 'quantity', 'variation', 'product' ].forEach( function ( field ) {
					var el = form.querySelector( '[data-of-error="' + field + '"]' );
					if ( el ) {
						el.textContent = '';
					}
				} );
				message.textContent = '';
				sum.replaceChildren.apply( sum, res.data.rows.concat( [ res.data.total ] ).map( function ( r ) {
					return row( r[ 0 ], r[ 1 ] );
				} ) );
				sum.hidden = false;
				drawAreas( res.data.areas );
			} ).catch( function () {
				sum.classList.remove( 'is-busy' );
			} );
		}

		function quoteSoon() {
			clearTimeout( timer );
			timer = setTimeout( quote, 400 );
		}

		function markTier() {
			form.querySelectorAll( '[data-of-tier]' ).forEach( function ( tier ) {
				tier.setAttribute( 'aria-pressed', String( tier.getAttribute( 'data-of-tier' ) === String( qty.value ) ) );
			} );
		}

		function setQty( value ) {
			var most = parseInt( qty.max, 10 ) || Infinity;
			qty.value = Math.max( 1, Math.min( most, value || 1 ) );
			markTier();
			quoteSoon();
		}

		function open() {
			if ( dialog ) {
				dialog.showModal();
			} else {
				form.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				form.elements.name.focus( { preventScroll: true } );
			}
		}

		box.addEventListener( 'click', function ( e ) {
			var step = e.target.closest( '[data-of-step]' );
			var tier = e.target.closest( '[data-of-tier]' );
			if ( step ) {
				setQty( parseInt( qty.value, 10 ) + parseInt( step.getAttribute( 'data-of-step' ), 10 ) );
			} else if ( tier ) {
				setQty( parseInt( tier.getAttribute( 'data-of-tier' ), 10 ) );
			} else if ( e.target.closest( '[data-of-open]' ) ) {
				open();
			} else if ( e.target.closest( '[data-of-close]' ) || e.target === dialog ) {
				dialog.close();
			}
		} );

		form.addEventListener( 'change', function ( e ) {
			if ( e.target === qty ) {
				setQty( parseInt( qty.value, 10 ) );
			} else if ( [ 'variation_id', 'upsell', 'rate', 'address' ].indexOf( e.target.name ) > -1 ) {
				quoteSoon();
			}
		} );

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			if ( submit.disabled ) {
				return;
			}
			say( '', '' );
			submit.disabled    = true;
			submit.textContent = cfg.sending;
			ask( 'place', values() ).then( function ( res ) {
				if ( res.success && res.data.redirect ) {
					window.location.href = res.data.redirect;
					return;
				}
				submit.disabled    = false;
				submit.textContent = label;
				if ( res.success ) {
					askCode( res.data );
					return;
				}
				if ( 'rate' === res.data.field ) {
					quote();
				}
				var place = say( res.data.field, res.data.message );
				var input = place && place.parentNode.querySelector( 'input, select, textarea' );
				if ( input ) {
					input.focus();
				}
			} ).catch( function () {
				submit.disabled    = false;
				submit.textContent = label;
				message.textContent = cfg.failed;
			} );
		} );

		// The theme's own picker above the form: choosing there chooses here.
		if ( window.jQuery && form.elements.variation_id ) {
			window.jQuery( '.variations_form[data-product_id="' + form.elements.product_id.value + '"]' ).on( 'found_variation', function ( e, variation ) {
				form.elements.variation_id.value = variation.variation_id;
				quoteSoon();
			} );
		}

		var sticky = box.querySelector( '[data-of-sticky]' );
		if ( sticky && 'IntersectionObserver' in window ) {
			// Shown only while the form, or the button that opens it, is off the screen.
			new IntersectionObserver( function ( seen ) {
				sticky.hidden = seen[ 0 ].isIntersecting;
			} ).observe( dialog ? box.querySelector( '[data-of-open]' ) : form );
		}

		// The figures are asked for when the form comes into view, not on every page load.
		if ( dialog || ! ( 'IntersectionObserver' in window ) ) {
			box.addEventListener( 'click', function first( e ) {
				if ( e.target.closest( '[data-of-open]' ) ) {
					box.removeEventListener( 'click', first );
					quote();
				}
			} );
			if ( ! dialog ) {
				quote();
			}
		} else {
			new IntersectionObserver( function ( seen, watcher ) {
				if ( seen[ 0 ].isIntersecting ) {
					watcher.disconnect();
					quote();
				}
			} ).observe( form );
		}
		markTier();
	}

	document.querySelectorAll( '[data-sellaigo-form]' ).forEach( setup );
}() );
