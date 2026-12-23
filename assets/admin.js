/**
 * Accounting Sync screen (SPEC §9 Admin UI). Plain JavaScript, no build step. Buttons and forms carry
 * data-perfacct-action="<METHOD> <route>"; wp.apiFetch adds the REST nonce. A route's error message shows
 * in the tab's error notice; success reloads the tab.
 */
( function () {
	'use strict';

	const NAMESPACE = '/performant-accounting/v1';
	const root = document.querySelector( '.perfacct' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	const errorBox = root.querySelector( '[data-perfacct-error]' );

	function showError( message ) {
		if ( ! errorBox ) {
			return;
		}
		errorBox.querySelector( 'p' ).textContent = message;
		errorBox.hidden = false;
	}

	function formData( form ) {
		const data = {};
		new window.FormData( form ).forEach( ( value, key ) => {
			data[ key ] = String( value );
		} );
		return data;
	}

	function run( element, data ) {
		const [ method, route ] = element.getAttribute( 'data-perfacct-action' ).split( ' ' );
		const confirmText = element.getAttribute( 'data-perfacct-confirm' );
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		element.setAttribute( 'aria-busy', 'true' );
		window.wp
			.apiFetch( { path: NAMESPACE + route, method, data } )
			.then( ( response ) => {
				if ( response && response.url ) {
					window.location.href = response.url;
					return;
				}
				window.location.reload();
			} )
			.catch( ( error ) => {
				element.removeAttribute( 'aria-busy' );
				showError( ( error && error.message ) || 'Something went wrong.' );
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
		if ( button.hasAttribute( 'data-perfacct-action' ) ) {
			run( button, {} );
		} else if ( button.hasAttribute( 'data-perfacct-replace' ) ) {
			const form = document.getElementById( button.getAttribute( 'data-perfacct-replace' ) );
			form.hidden = false;
			form.querySelector( 'input' ).focus();
		} else if ( button.hasAttribute( 'data-perfacct-copy' ) ) {
			copy( document.getElementById( button.getAttribute( 'data-perfacct-copy' ) ) );
		}
	} );

	// The buttons work from here on (the e2e spec waits for this).
	root.setAttribute( 'data-perfacct-ready', '' );

	function select( element ) {
		const range = document.createRange();
		range.selectNodeContents( element );
		const selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange( range );
	}

	function copy( element ) {
		const text = element.textContent;
		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( text ).catch( () => select( element ) );
			return;
		}
		select( element );
	}
} )();
