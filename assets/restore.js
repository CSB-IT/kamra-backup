/**
 * Kamra Backup: the Restore screen's progress (includes/Admin/RestorePage.php).
 * Polls GET kamra-backup/v1/admin/restore every 5 s, updates the status line
 * and announces changes with wp.a11y.speak; at the end shows the result.
 * Strings come translated from the page (kamraBackupRestore.text).
 */
( function () {
	'use strict';
	var cfg = window.kamraBackupRestore;
	var status = document.getElementById( 'kamra-restore-status' );
	var bar = document.getElementById( 'kamra-restore-progress' );
	var result = document.getElementById( 'kamra-restore-result' );
	if ( ! cfg || ! status || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var last = '';

	function say( text ) {
		status.textContent = text;
		if ( text !== last && wp.a11y && wp.a11y.speak ) {
			wp.a11y.speak( text, 'polite' );
		}
		last = text;
	}

	function notice( type, text, link ) {
		var div = document.createElement( 'div' );
		var p = document.createElement( 'p' );
		div.className = 'notice notice-' + type + ' inline';
		p.textContent = text;
		if ( link ) {
			var a = document.createElement( 'a' );
			a.href = link;
			a.textContent = cfg.text.logIn;
			p.appendChild( document.createTextNode( ' ' ) );
			p.appendChild( a );
		}
		div.appendChild( p );
		result.textContent = '';
		result.appendChild( div );
		if ( bar ) {
			bar.hidden = true;
		}
		if ( wp.a11y && wp.a11y.speak ) {
			wp.a11y.speak( text, 'assertive' );
		}
	}

	function poll() {
		wp.apiFetch( { path: cfg.path } ).then( function ( r ) {
			if ( 'done' === r.state ) {
				say( cfg.text.done );
				notice( 'success', cfg.text.done );
				return;
			}
			if ( 'failed' === r.state ) {
				var t = cfg.text.failed + ' ' + ( r.reason || '' ) + ( r.partial ? '. ' + r.partial : '' );
				say( t );
				notice( 'error', t );
				return;
			}
			if ( r.waiting ) {
				// a restore onto a fresh WordPress waits for the choice of the core mode: the page shows it
				window.location.reload();
				return;
			}
			say( 'running' === r.state ? cfg.text.running + ' ' + r.phase : cfg.text.queued );
			window.setTimeout( poll, 5000 );
		}, function ( err ) {
			if ( err && ( 'rest_forbidden' === err.code || 'rest_cookie_invalid_nonce' === err.code || ( err.data && 401 === err.data.status ) ) ) {
				// the restored database ended the session
				notice( 'warning', cfg.text.loggedOut, cfg.loginUrl );
				return;
			}
			say( cfg.text.network );
			window.setTimeout( poll, 10000 );
		} );
	}

	window.setTimeout( poll, 3000 );
}() );
