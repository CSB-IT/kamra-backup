/**
 * Kamra Backup: an open Backups or Restore page runs the site's steps
 * (includes/Admin/PageSteps.php), on a site that cannot do it by itself.
 * Each call to admin-ajax.php is a request of its own; the next one follows
 * a few seconds after its answer, or when the service wants to be asked.
 * It needs no session, which a restore of the database ends.
 */
( function () {
	'use strict';
	var cfg = window.kamraBackupSteps;
	if ( ! cfg || ! window.ajaxurl || ! window.fetch ) {
		return;
	}
	var box = null;
	var refused = 0;

	function show( busy ) {
		if ( busy && ! box ) {
			var end = document.querySelector( '.wrap .wp-header-end' );
			var p = document.createElement( 'p' );
			box = document.createElement( 'div' );
			box.className = 'notice notice-info inline';
			p.textContent = cfg.text;
			box.appendChild( p );
			if ( end ) {
				end.parentNode.insertBefore( box, end.nextSibling );
			}
			if ( window.wp && wp.a11y && wp.a11y.speak ) {
				wp.a11y.speak( cfg.text, 'polite' );
			}
		}
		if ( box ) {
			box.hidden = ! busy;
		}
	}

	function again( seconds ) {
		window.setTimeout( call, Math.min( 60, Math.max( 3, seconds ) ) * 1000 );
	}

	function call() {
		var body = new window.FormData();
		body.append( 'action', cfg.action );
		body.append( 'token', cfg.token );
		// the browser adds the password of a site that asks for one
		window.fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			if ( 404 === r.status && ++refused >= 3 ) {
				show( false ); // disconnected, set never to ask, or the token is too old
				return;
			}
			if ( ! r.ok ) {
				again( 10 ); // WordPress itself is being switched, say
				return;
			}
			return r.json().then( function ( d ) {
				refused = 0;
				show( d.busy );
				again( d.next );
			} );
		} ).catch( function () {
			again( 10 );
		} );
	}

	show( cfg.busy );
	call();
}() );
