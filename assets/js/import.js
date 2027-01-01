/* global perfredirImport */
( function () {
	'use strict';

	const form = document.getElementById( 'perfredir-import' );
	const report = document.getElementById( 'perfredir-report' );
	if ( ! form || ! report || typeof perfredirImport === 'undefined' ) {
		return;
	}
	const { _n, sprintf } = wp.i18n;
	const t = perfredirImport.text;
	const headers = { 'X-WP-Nonce': perfredirImport.nonce };
	let cancelled = false;

	function el( tag, text ) {
		const node = document.createElement( tag );
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function fill( template, ...values ) {
		return values.reduce(
			( out, value, i ) =>
				out
					.replace( '%' + ( i + 1 ) + '$s', value )
					.replace( '%s', value ),
			template
		);
	}

	function showReport( data, empty ) {
		report.textContent = '';
		const count = sprintf(
			/* translators: %s: number of rows that can be imported. */
			_n(
				'%s row can be imported.',
				'%s rows can be imported.',
				data.valid_count,
				'performant-redirects'
			),
			data.valid_count
		);
		report.appendChild(
			el( 'p', data.valid_count === 0 && empty ? empty : count )
		);
		if ( data.errors.length ) {
			const table = el( 'table' );
			table.className = 'widefat striped';
			const head = table.createTHead().insertRow();
			head.appendChild( el( 'th', t.line ) );
			head.appendChild( el( 'th', t.reason ) );
			const body = table.createTBody();
			data.errors.forEach( ( row ) => {
				const tr = body.insertRow();
				tr.insertCell().textContent = row.label || row.line;
				tr.insertCell().textContent = row.reason;
			} );
			report.appendChild( table );
		}
		if ( data.valid_count > 0 ) {
			const button = el(
				'button',
				sprintf(
					/* translators: %s: number of valid rows to import. */
					_n(
						'Import %s valid row',
						'Import %s valid rows',
						data.valid_count,
						'performant-redirects'
					),
					data.valid_count
				)
			);
			button.type = 'button';
			button.className = 'button button-primary';
			button.addEventListener( 'click', () => run( data, button ) );
			report.appendChild( button );
		}
	}

	function fail( message ) {
		const box = el( 'div' );
		box.className = 'notice notice-error inline';
		box.appendChild( el( 'p', message ) );
		report.textContent = '';
		report.appendChild( box );
	}

	async function run( data, button ) {
		const progress = el( 'p' );
		progress.id = 'perfredir-progress';
		const cancel = el( 'button', t.cancelButton );
		cancel.type = 'button';
		cancel.className = 'button';
		cancel.addEventListener( 'click', () => {
			cancelled = true;
		} );
		button.replaceWith( progress );
		progress.after( cancel );
		let offset = 0;
		let imported = 0;
		let skipped = 0;
		try {
			while ( offset !== null && ! cancelled ) {
				const body = new window.FormData();
				body.append( 'token', data.token );
				body.append( 'offset', offset );
				const response = await window.fetch( perfredirImport.base, {
					method: 'POST',
					headers,
					body,
				} );
				if ( ! response.ok ) {
					throw new Error( 'failed' );
				}
				const step = await response.json();
				imported += step.imported;
				skipped += step.skipped;
				offset = step.next_offset;
				progress.textContent = fill(
					t.progress,
					imported + skipped,
					data.valid_count
				);
			}
			if ( cancelled ) {
				await window.fetch( perfredirImport.base + '/' + data.token, {
					method: 'DELETE',
					headers,
				} );
				progress.textContent = t.cancel;
			} else {
				progress.textContent = fill( t.done, imported, skipped );
			}
		} catch {
			progress.textContent = t.failed;
		}
		cancel.remove();
	}

	function listen( node, path, empty ) {
		node.addEventListener( 'submit', ( event ) =>
			check( event, node, path, empty )
		);
	}

	async function check( event, node, path, empty ) {
		event.preventDefault();
		try {
			const response = await window.fetch( perfredirImport.base + path, {
				method: 'POST',
				headers,
				body: new window.FormData( node ),
			} );
			const data = await response.json();
			if ( ! response.ok ) {
				fail( data.message || t.failed );
				return;
			}
			cancelled = false;
			showReport( data, empty );
		} catch {
			fail( t.failed );
		}
	}

	listen( form, '/check' );
	document
		.querySelectorAll( 'form.perfredir-import-source' )
		.forEach( ( other ) =>
			listen(
				other,
				'/source/' + other.dataset.source,
				other.dataset.empty
			)
		);
} )();
