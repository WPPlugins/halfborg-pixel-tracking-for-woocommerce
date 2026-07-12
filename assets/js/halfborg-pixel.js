/**
 * Halfborg Pixel Tracking — browser-side AddToCart.
 *
 * Mints a shared event_id, fires the browser AddToCart pixel with it, and reports
 * the same id to the plugin REST endpoint so the CAPI half deduplicates against
 * it. Covers both AJAX archive adds (WooCommerce's `added_to_cart` event) and
 * non-AJAX single-product form submits.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.halfborgPixel || {};
	if ( ! cfg.restUrl ) {
		return;
	}

	// Short-lived guard to avoid double-counting the same add within 1.5s.
	var recent = {};

	function uuid() {
		if ( window.crypto && typeof window.crypto.randomUUID === 'function' ) {
			return window.crypto.randomUUID();
		}
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace( /[xy]/g, function ( c ) {
			var r = ( Math.random() * 16 ) | 0;
			var v = 'x' === c ? r : ( r & 0x3 ) | 0x8;
			return v.toString( 16 );
		} );
	}

	function fire( productId, quantity ) {
		productId = parseInt( productId, 10 ) || 0;
		quantity = parseInt( quantity, 10 ) || 1;
		if ( ! productId ) {
			return;
		}

		var key = productId + ':' + quantity;
		var now = ( new Date() ).getTime();
		if ( recent[ key ] && now - recent[ key ] < 1500 ) {
			return;
		}
		recent[ key ] = now;

		var eventId = uuid();

		if ( typeof fbq === 'function' ) {
			fbq(
				'track',
				'AddToCart',
				{
					content_ids: [ String( productId ) ],
					content_type: 'product',
					currency: cfg.currency
				},
				{ eventID: eventId }
			);
		}

		// keepalive lets the request survive the page navigation on single-product adds.
		fetch( cfg.restUrl, {
			method: 'POST',
			keepalive: true,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: JSON.stringify( {
				event_id: eventId,
				product_id: productId,
				quantity: quantity
			} )
		} ).catch( function () {} );
	}

	// AJAX adds from shop/archive/loop buttons.
	$( document.body ).on( 'added_to_cart', function ( e, fragments, cartHash, $button ) {
		if ( ! $button || ! $button.length ) {
			return;
		}
		fire( $button.data( 'product_id' ), $button.data( 'quantity' ) || 1 );
	} );

	// Non-AJAX single-product form submits (simple + variable products).
	document.addEventListener(
		'submit',
		function ( e ) {
			var form = e.target;
			if ( ! form || ! form.classList || ! form.classList.contains( 'cart' ) ) {
				return;
			}

			var qtyEl = form.querySelector( '[name="quantity"]' );
			var qty = qtyEl ? parseInt( qtyEl.value, 10 ) || 1 : 1;

			var productId = 0;
			var variationEl = form.querySelector( '[name="variation_id"]' );
			if ( variationEl && variationEl.value ) {
				productId = parseInt( variationEl.value, 10 );
			}
			if ( ! productId ) {
				var atc = form.querySelector( '[name="add-to-cart"]' );
				if ( atc && atc.value ) {
					productId = parseInt( atc.value, 10 );
				}
			}
			if ( ! productId ) {
				var btn = form.querySelector( 'button[name="add-to-cart"]' );
				if ( btn && btn.value ) {
					productId = parseInt( btn.value, 10 );
				}
			}

			if ( productId ) {
				fire( productId, qty );
			}
		},
		true
	);
} )( jQuery );
