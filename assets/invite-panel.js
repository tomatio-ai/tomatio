/**
 * TomaTío #1367: the Access panel on the artifact screen (invite by email).
 *
 * The panel sits inside the artifact edit form, so it uses plain buttons
 * (never submit buttons) and fetch() calls to admin-post.php. Every answer
 * carries the list again, escaped on the server.
 */
( function () {
	'use strict';

	var config = window.tomatioInvites;
	var panel = document.getElementById( 'ab-invite-panel' );

	if ( ! config || ! panel || ! window.fetch ) {
		return;
	}

	var list = document.getElementById( 'ab-invite-list' );
	var result = document.getElementById( 'ab-invite-result' );

	function post( op, fields ) {
		var body = new URLSearchParams();
		body.append( 'action', config.action );
		body.append( 'artifact_id', String( config.artifactId ) );
		body.append( 'nonce', config.nonce );
		body.append( 'op', op );
		Object.keys( fields ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );

		return fetch( config.endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} ).then( function ( response ) {
			return response.json().then(
				function ( data ) {
					if ( ! response.ok ) {
						throw new Error( ( data && data.message ) || config.failed );
					}
					return data;
				},
				function () {
					throw new Error( config.failed );
				}
			);
		} );
	}

	function done( data ) {
		result.setAttribute( 'role', 'status' );
		result.textContent = data.message || '';
		if ( typeof data.html === 'string' ) {
			list.innerHTML = data.html; // Escaped on the server (InvitesPanel::listHtml).
		}
	}

	function failed( error ) {
		result.setAttribute( 'role', 'alert' );
		result.textContent = error && error.message ? error.message : config.failed;
	}

	var send = document.getElementById( 'ab-invite-send' );
	if ( send ) {
		send.addEventListener( 'click', function () {
			var emails = document.getElementById( 'ab-invite-emails' );
			post( 'invite', {
				emails: emails.value,
				role: document.getElementById( 'ab-invite-role' ).value,
				expires: document.getElementById( 'ab-invite-expires' ).value,
			} ).then( function ( data ) {
				emails.value = '';
				done( data );
			}, failed );
		} );
	}

	list.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.ab-invite-op' );
		if ( ! button ) {
			return;
		}
		post( button.getAttribute( 'data-op' ), { invite_id: button.getAttribute( 'data-invite-id' ) } ).then( done, failed );
	} );
}() );
