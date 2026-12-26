/* global perfredirLog */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-confirm]' );
		// eslint-disable-next-line no-alert
		if ( button && ! window.confirm( button.dataset.confirm ) ) {
			event.preventDefault();
		}
	} );

	const line = document.getElementById( 'perfredir-clearing' );
	if ( ! line || typeof perfredirLog === 'undefined' ) {
		return;
	}

	function poll() {
		window
			.fetch( perfredirLog.url, {
				headers: { 'X-WP-Nonce': perfredirLog.nonce },
			} )
			.then( ( response ) => response.json() )
			.then( ( data ) => {
				if ( ! data.clearing ) {
					window.location.reload();
					return;
				}
				line.textContent = perfredirLog.left.replace(
					'%s',
					data.remaining
				);
			} )
			.catch( () => {} );
	}
	window.setInterval( poll, 3000 );
} )();
