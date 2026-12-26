/* global perfredirRules */
( function () {
	'use strict';

	const list = document.querySelector( '.wp-list-table' );
	const form = list ? list.closest( 'form' ) : null;
	if ( ! form || typeof perfredirRules === 'undefined' ) {
		return;
	}

	function chosen() {
		const top = form.querySelector( '[name="action"]' );
		const bottom = form.querySelector( '[name="action2"]' );
		return (
			( top && top.value === 'reset_counts' ) ||
			( bottom && bottom.value === 'reset_counts' )
		);
	}

	function step( offset, line ) {
		return window
			.fetch( perfredirRules.url, {
				method: 'POST',
				headers: {
					'X-WP-Nonce': perfredirRules.nonce,
					'Content-Type': 'application/json',
				},
				body: JSON.stringify( { offset } ),
			} )
			.then( ( response ) => {
				if ( ! response.ok ) {
					throw new Error( 'failed' );
				}
				return response.json();
			} )
			.then( ( data ) => {
				if ( data.next_offset === null ) {
					line.textContent = perfredirRules.done;
					window.location.reload();
					return null;
				}
				line.textContent = perfredirRules.working.replace(
					'%s',
					data.next_offset
				);
				return step( data.next_offset, line );
			} );
	}

	form.addEventListener( 'submit', function ( event ) {
		if ( ! chosen() ) {
			return;
		}
		event.preventDefault();
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( perfredirRules.confirm ) ) {
			return;
		}
		const line = document.createElement( 'p' );
		line.setAttribute( 'role', 'status' );
		form.prepend( line );
		step( 0, line ).catch( () => {
			line.textContent = perfredirRules.failed;
		} );
	} );
} )();
