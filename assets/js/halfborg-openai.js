/**
 * Halfborg Pixel Tracking — ChatGPT Ads (OpenAI pixel) cart events.
 *
 * Page-load events are printed by the server (includes/openai.php). This file
 * covers adds to cart made over AJAX (archive add-to-cart buttons, the cart
 * page's quantity inputs, the mini-cart and the cart blocks): the server holds
 * those events in the WooCommerce session, and this collects and fires them
 * right after WooCommerce reports the update.
 *
 * Config arrives as window.halfborgOpenAI: { eventsUrl }.
 */
( function () {
	'use strict';

	var cfg = window.halfborgOpenAI || {};
	if ( typeof window.oaiq !== 'function' || ! cfg.eventsUrl || ! window.fetch ) {
		return;
	}

	// Debounced because one cart update can trigger several of these events. With
	// retry set, an empty answer is asked again once a little later, for triggers
	// that can fire before the server has finished the cart change.
	var collectTimer = null;
	function collectHeldEvents( retry ) {
		clearTimeout( collectTimer );
		collectTimer = setTimeout( function () {
			window.fetch( cfg.eventsUrl, { method: 'POST', credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.ok ? response.json() : [];
				} )
				.then( function ( events ) {
					events = Array.isArray( events ) ? events : [];
					events.forEach( function ( args ) {
						window.oaiq.apply( window, [ 'measure' ].concat( args ) );
					} );
					if ( ! events.length && true === retry ) {
						setTimeout( collectHeldEvents, 1500 );
					}
				} )
				.catch( function () {} );
		}, 300 );
	}

	// Classic WooCommerce reports AJAX cart changes as jQuery events.
	function bindJQueryCartEvents() {
		if ( window.jQuery ) {
			window.jQuery( document.body ).on( 'added_to_cart updated_wc_div updated_cart_totals', collectHeldEvents );
		}
	}

	// The cart, mini-cart and checkout blocks keep the cart in the wc/store/cart
	// data store, which updates once the Store API has answered.
	function watchBlockCartStore() {
		var data = window.wp && window.wp.data;
		if ( ! data || typeof data.select !== 'function' || ! data.select( 'wc/store/cart' ) ) {
			return;
		}
		function signature() {
			var cart = data.select( 'wc/store/cart' ).getCartData();
			return ( cart && cart.items ? cart.items : [] ).map( function ( item ) {
				return item.key + ':' + item.quantity;
			} ).join( '|' );
		}
		// A change away from an empty first reading is the store filling in on page
		// load, not a cart change.
		var last = signature();
		data.subscribe( function () {
			var current = signature();
			if ( current !== last ) {
				var hydrating = '' === last;
				last = current;
				if ( ! hydrating ) {
					collectHeldEvents( true );
				}
			}
		} );
	}

	// Bound on DOMContentLoaded because this script has no dependencies and may
	// print before jQuery or the block scripts do.
	function onReady( fn ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}
	onReady( bindJQueryCartEvents );
	onReady( watchBlockCartStore );
	document.body.addEventListener( 'wc-blocks_added_to_cart', collectHeldEvents );
	// The Interactivity API mini-cart and product buttons announce cart changes
	// to other blocks with this window event.
	window.addEventListener( 'wc-blocks_store_sync_required', function () {
		collectHeldEvents( true );
	} );
} )();
