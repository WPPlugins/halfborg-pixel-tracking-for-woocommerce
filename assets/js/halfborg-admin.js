/**
 * Halfborg Pixel Tracking — settings screen.
 *
 * Hides the Google settings that don't apply to what has been entered so far.
 * Each settings row lists what it depends on as CSS classes (set in
 * includes/admin-page.php):
 *
 * - halfborg-pixel-needs-ads-id:   a Google Ads Conversion ID is entered
 * - halfborg-pixel-needs-ads-tag:  purchases are counted by the Google Ads tag,
 *                                  not imported from GA4
 * - halfborg-pixel-needs-merchant: a Merchant Center ID is entered
 * - halfborg-pixel-needs-server:   server-side purchases are ticked
 *
 * A row is hidden while any of its conditions is unmet. Hidden fields are still
 * submitted, so their saved values are kept.
 */
( function () {
	'use strict';

	var rows = document.querySelectorAll( 'tr.halfborg-pixel-row' );
	if ( ! rows.length ) {
		return;
	}

	function filled( id ) {
		var input = document.getElementById( id );
		return !! input && '' !== input.value.replace( /\s+/g, '' );
	}

	function conditions() {
		var imported = document.querySelector( 'input[name="halfborg_pixel_gads_purchase_source"][value="ga4_import"]' );
		var server = document.getElementById( 'halfborg_pixel_gads_server_enabled' );
		return {
			'halfborg-pixel-needs-ads-id': filled( 'halfborg_pixel_gads_id' ),
			'halfborg-pixel-needs-ads-tag': filled( 'halfborg_pixel_gads_id' ) && ! ( imported && imported.checked ),
			'halfborg-pixel-needs-merchant': filled( 'halfborg_pixel_gads_merchant_id' ),
			'halfborg-pixel-needs-server': !! server && server.checked
		};
	}

	function update() {
		var met = conditions();
		Array.prototype.forEach.call( rows, function ( row ) {
			var show = true;
			Object.keys( met ).forEach( function ( name ) {
				if ( row.classList.contains( name ) && ! met[ name ] ) {
					show = false;
				}
			} );
			row.style.display = show ? '' : 'none';
		} );
	}

	document.addEventListener( 'input', update );
	document.addEventListener( 'change', update );
	update();

	// Tag snippet helper: pull "AW-123456789/label" out of whatever is pasted and
	// fill in the Conversion ID and the purchase label. The box itself is not a
	// setting and is never submitted.
	var snippet = document.getElementById( 'halfborg-pixel-snippet' );
	if ( snippet ) {
		snippet.addEventListener( 'input', function () {
			var match = /AW-(\d+)(?:\/([A-Za-z0-9_-]+))?/.exec( snippet.value );
			var idField = document.getElementById( 'halfborg_pixel_gads_id' );
			var labelField = document.getElementById( 'halfborg_pixel_gads_purchase_label' );
			var result = document.getElementById( 'halfborg-pixel-snippet-result' );
			if ( ! match || ! idField ) {
				return;
			}
			idField.value = 'AW-' + match[ 1 ];
			if ( match[ 2 ] && labelField ) {
				labelField.value = match[ 2 ];
			}
			if ( result ) {
				result.textContent = 'AW-' + match[ 1 ] + ( match[ 2 ] ? ' / ' + match[ 2 ] : '' );
			}
			update();
		} );
	}

	// Service account key: read the chosen file in the browser and put its text in
	// the key box, so nobody has to open the file and paste it. The file input has
	// no name, so only the text is submitted, with the rest of the form.
	var keyFile = document.getElementById( 'halfborg-pixel-key-file' );
	var keyBox = document.getElementById( 'halfborg_pixel_gads_service_account' );
	if ( keyFile && keyBox && window.FileReader ) {
		keyFile.addEventListener( 'change', function () {
			var result = document.getElementById( 'halfborg-pixel-key-file-result' );
			var file = keyFile.files && keyFile.files[ 0 ];
			if ( ! file ) {
				return;
			}
			var reader = new window.FileReader();
			reader.onload = function () {
				var valid = false;
				try {
					var key = JSON.parse( String( reader.result ) );
					valid = !! key && 'string' === typeof key.client_email && 'string' === typeof key.private_key;
				} catch ( err ) {}
				keyBox.value = valid ? String( reader.result ) : '';
				if ( ! valid ) {
					keyFile.value = '';
				}
				if ( result ) {
					result.textContent = keyFile.getAttribute( valid ? 'data-loaded' : 'data-invalid' ) || '';
				}
			};
			reader.readAsText( file );
		} );
	}

	// Copy buttons: data-halfborg-pixel-copy names the element whose text to copy.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target && e.target.closest ? e.target.closest( '[data-halfborg-pixel-copy]' ) : null;
		var source = button ? document.getElementById( button.getAttribute( 'data-halfborg-pixel-copy' ) ) : null;
		if ( ! source || ! navigator.clipboard ) {
			return;
		}
		navigator.clipboard.writeText( source.textContent ).then( function () {
			var label = button.textContent;
			button.textContent = button.getAttribute( 'data-copied' ) || label;
			setTimeout( function () {
				button.textContent = label;
			}, 1500 );
		} );
	} );
} )();
