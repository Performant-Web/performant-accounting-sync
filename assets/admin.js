/**
 * Accounting Sync screen (SPEC §9 Admin UI). Plain JavaScript, no build step. Buttons and forms carry
 * data-perfacct-action="<METHOD> <route>"; wp.apiFetch adds the REST nonce. A route's error message shows
 * in the tab's error notice; success reloads the tab, except a row action, which replaces its row from the answer.
 */
( function () {
	'use strict';

	const NAMESPACE = '/performant-accounting/v1';
	const root = document.querySelector( '.perfacct' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	const errorBox = root.querySelector( '[data-perfacct-error]' );

	function showError( message, element ) {
		// A row's own message shows in its row.
		const cell = element && element.closest( '[data-perfacct-actions]' );
		const inRow = cell && cell.querySelector( '[data-perfacct-row-error]' );
		if ( inRow ) {
			inRow.textContent = message;
			inRow.hidden = false;
			return;
		}
		if ( ! errorBox ) {
			return;
		}
		errorBox.querySelector( 'p' ).textContent = message;
		errorBox.hidden = false;
	}

	function formData( form ) {
		const data = {};
		// An unticked checkbox sends nothing, so a hidden "0" comes first and a ticked box overwrites it.
		new window.FormData( form ).forEach( ( value, key ) => {
			// tax_map[4] becomes data.tax_map = { 4: value }.
			const nested = key.match( /^([a-z_]+)\[(.+)\]$/ );
			if ( nested ) {
				data[ nested[ 1 ] ] = data[ nested[ 1 ] ] || {};
				data[ nested[ 1 ] ][ nested[ 2 ] ] = String( value );
			} else {
				data[ key ] = String( value );
			}
		} );
		return data;
	}

	// After a row action: the row comes back from the route's answer, and the header with it. No reload.
	function replaceRow( row, response ) {
		const holder = document.createElement( 'tbody' );
		holder.innerHTML = response.html;
		const fresh = holder.firstElementChild;
		if ( fresh ) {
			row.replaceWith( fresh );
		}
		const header = root.querySelector( '[data-perfacct-line]' );
		if ( header && response.header ) {
			header.textContent = response.header.text;
			header.setAttribute( 'data-perfacct-line', response.header.line );
			header.className = 'perfacct-header perfacct-' + response.header.colour;
			replaceHeaderLinks( header, response.header.links );
		}
	}

	// Same markup as Screen::render(): one link per entry with a url, plain text otherwise, joined by a middle dot.
	function replaceHeaderLinks( header, links ) {
		let paragraph = root.querySelector( '[data-perfacct-attention]' );
		if ( ! links || ! links.length ) {
			if ( paragraph ) {
				paragraph.remove();
			}
			return;
		}
		if ( ! paragraph ) {
			paragraph = document.createElement( 'p' );
			paragraph.className = 'perfacct-header-links';
			paragraph.setAttribute( 'data-perfacct-attention', '' );
			header.after( paragraph );
		}
		paragraph.textContent = '';
		links.forEach( ( link, index ) => {
			if ( index > 0 ) {
				paragraph.append( ' · ' );
			}
			if ( link.url ) {
				const anchor = document.createElement( 'a' );
				anchor.href = link.url;
				anchor.textContent = link.text;
				paragraph.append( anchor );
			} else {
				paragraph.append( link.text );
			}
		} );
	}

	function run( element, data ) {
		const [ method, route ] = element.getAttribute( 'data-perfacct-action' ).split( ' ' );
		const confirmText = element.getAttribute( 'data-perfacct-confirm' );
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		const version = element.getAttribute( 'data-perfacct-version' );
		if ( null !== version ) {
			data = { version: parseInt( version, 10 ) };
		}
		const order = element.getAttribute( 'data-perfacct-order' );
		if ( order ) {
			data = { order: parseInt( order, 10 ) };
		}
		element.setAttribute( 'aria-busy', 'true' );
		window.wp
			.apiFetch( { path: NAMESPACE + route, method, data } )
			.then( ( response ) => {
				if ( response && response.notice ) {
					element.removeAttribute( 'aria-busy' );
					showError( response.notice, element );
					return;
				}
				if ( response && response.html && element.closest( '[data-perfacct-record]' ) ) {
					replaceRow( element.closest( '[data-perfacct-record]' ), response );
					return;
				}
				const result = element.getAttribute( 'data-perfacct-result' );
				if ( result && response && response.message ) {
					element.removeAttribute( 'aria-busy' );
					document.getElementById( result ).textContent = response.message;
					return;
				}
				if ( response && response.url ) {
					window.location.href = response.url;
					return;
				}
				if ( response && response.saved ) {
					const url = new window.URL( window.location.href );
					url.searchParams.set( 'perfacct_saved', response.confirmation_cleared ? 'cleared' : '1' );
					window.location.href = url.toString();
					return;
				}
				window.location.reload();
			} )
			.catch( ( error ) => {
				element.removeAttribute( 'aria-busy' );
				showError( ( error && error.message ) || 'Something went wrong.', element );
			} );
	}

	function check( button ) {
		const ids = JSON.parse( button.getAttribute( 'data-perfacct-check-ids' ) );
		button.setAttribute( 'aria-busy', 'true' );
		window.wp
			.apiFetch( { path: NAMESPACE + '/records/check', method: 'POST', data: { ids } } )
			.then( ( response ) => {
				button.removeAttribute( 'aria-busy' );
				if ( response.notice ) {
					showError( response.notice, button );
					return;
				}
				response.records.forEach( ( record ) => {
					const row = root.querySelector( '[data-perfacct-record="' + record.id + '"]' );
					if ( row ) {
						replaceRow( row, record );
						if ( record.missing ) {
							const cell = root.querySelector( '[data-perfacct-record="' + record.id + '"] td:nth-child(4)' );
							cell.insertAdjacentHTML( 'beforeend', '<br><small data-perfacct-xero-status></small>' );
							cell.lastElementChild.textContent = "Not in Xero's answer";
						}
					}
				} );
			} )
			.catch( ( error ) => {
				button.removeAttribute( 'aria-busy' );
				showError( ( error && error.message ) || 'Something went wrong.', button );
			} );
	}

	root.addEventListener( 'submit', ( event ) => {
		const form = event.target.closest( 'form[data-perfacct-action]' );
		if ( form ) {
			event.preventDefault();
			run( form, formData( form ) );
		}
	} );

	root.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		if ( button.hasAttribute( 'data-perfacct-check-ids' ) ) {
			check( button );
		} else if ( button.hasAttribute( 'data-perfacct-action' ) ) {
			run( button, {} );
		} else if ( button.hasAttribute( 'data-perfacct-replace' ) ) {
			const form = document.getElementById( button.getAttribute( 'data-perfacct-replace' ) );
			form.hidden = false;
			form.querySelector( 'input' ).focus();
		} else if ( button.hasAttribute( 'data-perfacct-copy' ) ) {
			copy( document.getElementById( button.getAttribute( 'data-perfacct-copy' ) ), button );
		}
	} );

	// The buttons work from here on (the e2e spec waits for this).
	root.setAttribute( 'data-perfacct-ready', '' );

	// While a scan runs, ask for its progress and reload when it ends.
	if ( root.querySelector( '[data-perfacct-scan-running]' ) ) {
		const timer = window.setInterval( () => {
			window.wp
				.apiFetch( { path: NAMESPACE + '/status' } )
				.then( ( status ) => {
					const scan = ( status.jobs && status.jobs.scan ) || {};
					if ( 'done' === scan.status || 'failed' === scan.status ) {
						window.clearInterval( timer );
						window.location.reload();
					}
				} )
				.catch( () => {} );
		}, 3000 );
	}

	function select( element ) {
		const range = document.createRange();
		range.selectNodeContents( element );
		const selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange( range );
	}

	function copy( element, button ) {
		const isField = 'value' in element;
		const text = isField ? element.value : element.textContent;
		const done = document.getElementById( button.getAttribute( 'data-perfacct-copied' ) || '' );
		const fallback = () => ( isField ? element.select() : select( element ) );
		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( text ).then( () => {
				if ( done ) {
					done.textContent = button.getAttribute( 'data-perfacct-copied-text' ) || '';
				}
			}, fallback );
			return;
		}
		fallback();
	}
} )();
