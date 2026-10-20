/**
 * Halfborg Pixel Tracking — browser-side GA4 interactions.
 *
 * Page-load and cart events are printed by the server (includes/google.php).
 * This file covers what only the browser sees:
 *
 * - Cart changes made over AJAX (archive add-to-cart buttons, the cart page's
 *   remove links and quantity updates, the mini-cart): the server holds those
 *   events in the session, and this collects and fires them right after
 *   WooCommerce reports the update.
 * - select_item: a click on a product in a shop loop.
 * - add_shipping_info / add_payment_info: the classic checkout form being
 *   submitted, with the shipping method and payment method the customer chose.
 *
 * Config arrives as window.halfborgGoogle: { ga4, eventsUrl, products, checkout }.
 */
( function () {
	'use strict';

	var cfg = window.halfborgGoogle || {};
	if ( typeof window.gtag !== 'function' ) {
		return;
	}

	// Collect held cart events after an AJAX cart update. Debounced because one
	// update can trigger several of these WooCommerce events. With retry set, an
	// empty answer is asked again once a little later, for triggers that can fire
	// before the server has finished the cart change.
	var collectTimer = null;
	function collectHeldEvents( retry ) {
		if ( ! cfg.eventsUrl || ! window.fetch ) {
			return;
		}
		clearTimeout( collectTimer );
		collectTimer = setTimeout( function () {
			window.fetch( cfg.eventsUrl, { method: 'POST', credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.ok ? response.json() : [];
				} )
				.then( function ( calls ) {
					calls = Array.isArray( calls ) ? calls : [];
					calls.forEach( function ( args ) {
						window.gtag.apply( window, args );
					} );
					if ( ! calls.length && true === retry ) {
						setTimeout( collectHeldEvents, 1500 );
					}
				} )
				.catch( function () {} );
		}, 300 );
	}

	// Classic WooCommerce reports AJAX cart changes as jQuery events.
	var cartEvents = [ 'added_to_cart', 'removed_from_cart', 'updated_wc_div', 'updated_cart_totals', 'wc_cart_emptied' ];
	function bindJQueryCartEvents() {
		if ( window.jQuery ) {
			window.jQuery( document.body ).on( cartEvents.join( ' ' ), collectHeldEvents );
		}
	}

	// The cart, mini-cart and checkout blocks keep the cart in the wc/store/cart
	// data store, which updates once the Store API has answered. Watching the
	// lines (key and quantity) catches removals and quantity steps; product
	// buttons in block grids also fire wc-blocks_added_to_cart, bound below.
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
		// load, not a cart change, so it doesn't trigger a collection. (An add to an
		// empty cart from a block grid also fires wc-blocks_added_to_cart.)
		var last = signature();
		data.subscribe( function () {
			var current = signature();
			if ( current !== last ) {
				var hydrating = '' === last;
				last = current;
				if ( ! hydrating ) {
					// The store can update before the Store API reply is fully handled.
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
	[ 'wc-blocks_added_to_cart', 'wc-blocks_removed_from_cart' ].forEach( function ( name ) {
		document.body.addEventListener( name, collectHeldEvents );
	} );
	// The Interactivity API mini-cart and product buttons announce cart changes
	// to other blocks with this window event.
	window.addEventListener( 'wc-blocks_store_sync_required', function () {
		collectHeldEvents( true );
	} );

	if ( ! cfg.ga4 ) {
		return;
	}

	function send( name, params ) {
		params.send_to = cfg.ga4;
		window.gtag( 'event', name, params );
	}

	// The text of the label for a checked input, without the price WooCommerce
	// appends to shipping method labels.
	function labelText( input ) {
		if ( ! input ) {
			return '';
		}
		var label = input.id ? document.querySelector( 'label[for="' + input.id + '"]' ) : null;
		if ( ! label ) {
			return input.value || '';
		}
		var copy = label.cloneNode( true );
		var prices = copy.querySelectorAll( '.amount, .woocommerce-Price-amount' );
		for ( var i = 0; i < prices.length; i++ ) {
			prices[ i ].parentNode.removeChild( prices[ i ] );
		}
		return copy.textContent.replace( /\s+/g, ' ' ).replace( /[\s:]+$/, '' ).trim();
	}

	// select_item: any link inside a loop product card, except its add-to-cart
	// button (add_to_cart is captured server-side).
	document.addEventListener(
		'click',
		function ( e ) {
			var link = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
			if ( ! link || link.classList.contains( 'add_to_cart_button' ) ) {
				return;
			}
			var card = link.closest( '.product' );
			var match = card ? /\bpost-(\d+)\b/.exec( card.className ) : null;
			var item = match && cfg.products ? cfg.products[ match[ 1 ] ] : null;
			if ( ! item ) {
				return;
			}
			send( 'select_item', {
				item_list_id: item.item_list_id,
				item_list_name: item.item_list_name,
				items: [ item ]
			} );
		},
		true
	);

	// add_shipping_info / add_payment_info: once per page, when the customer
	// submits the checkout (classic form or Checkout block).
	var checkoutSent = false;
	function sendCheckoutSteps( shippingTier, paymentType ) {
		if ( checkoutSent || ! cfg.checkout ) {
			return;
		}
		checkoutSent = true;

		var base = {
			currency: cfg.checkout.currency,
			value: cfg.checkout.value,
			items: cfg.checkout.items
		};
		if ( cfg.checkout.coupon ) {
			base.coupon = cfg.checkout.coupon;
		}

		send( 'add_shipping_info', Object.assign( { shipping_tier: shippingTier }, base ) );
		send( 'add_payment_info', Object.assign( { payment_type: paymentType }, base ) );
	}

	// Classic checkout. Capture phase, so it runs before WooCommerce's own
	// handler takes over the submit.
	document.addEventListener(
		'submit',
		function ( e ) {
			var form = e.target;
			if ( ! form || ! form.classList || ! form.classList.contains( 'checkout' ) ) {
				return;
			}
			// A single shipping method renders as a hidden input, several as radios.
			var shipping = form.querySelector( 'input[name^="shipping_method"]:checked' ) ||
				form.querySelector( 'input[type="hidden"][name^="shipping_method"]' );
			var payment = form.querySelector( 'input[name="payment_method"]:checked' );
			sendCheckoutSteps( labelText( shipping ), labelText( payment ) );
		},
		true
	);

	// Checkout block. Its Place Order button fires this wp.hooks action (the name
	// is still prefixed experimental__ by WooCommerce). The chosen shipping rate
	// and payment method come from the block data stores.
	function blockShippingTier() {
		var rates = window.wp.data.select( 'wc/store/cart' ).getShippingRates() || [];
		var names = [];
		rates.forEach( function ( pkg ) {
			( pkg.shipping_rates || [] ).forEach( function ( rate ) {
				if ( rate.selected ) {
					names.push( rate.name );
				}
			} );
		} );
		return names.join( ', ' );
	}
	function blockPaymentType() {
		var payment = window.wp.data.select( 'wc/store/payment' );
		var slug = payment && payment.getActivePaymentMethod ? payment.getActivePaymentMethod() : '';
		var input = slug ? document.querySelector( 'input[value="' + slug.replace( /"/g, '' ) + '"][name*="payment-method"]' ) : null;
		return labelText( input ) || slug || '';
	}
	onReady( function () {
		if ( ! window.wp || ! window.wp.hooks || ! window.wp.data ) {
			return;
		}
		window.wp.hooks.addAction( 'experimental__woocommerce_blocks-checkout-submit', 'halfborg-pixel-tracking-for-woocommerce', function () {
			var shippingTier = '';
			var paymentType = '';
			try {
				shippingTier = blockShippingTier();
				paymentType = blockPaymentType();
			} catch ( err ) {}
			sendCheckoutSteps( shippingTier, paymentType );
		} );
	} );
} )();
