/**
 * WPVibe Live Reload — polls for changes and updates the browser.
 *
 * Expects wpvibeLiveReload to be localized via wp_localize_script with:
 *   endpoint  — REST URL for /wpvibe/v1/last-change
 *   nonce     — wp_rest nonce
 *   isAdmin   — "1" or ""
 *   postId    — ID of the post being edited (admin) or shown (front end), or "0"
 *   postUrl   — that post's address when the page loaded (front end only), or ""
 *   userId    — current WordPress user ID
 */
(function () {
	'use strict';

	var config = window.wpvibeLiveReload;
	if ( ! config || ! config.endpoint || ! window.WPVibePoller ) {
		return;
	}

	var endpoint      = config.endpoint;
	var nonce         = config.nonce;
	var isAdmin       = config.isAdmin === '1';
	var currentPostId = parseInt( config.postId, 10 ) || 0;
	var currentUserId = parseInt( config.userId, 10 ) || 0;
	// Every poll is a full WordPress request on the customer's server (#738).
	var pollInterval  = 5000;
	var toastDuration = 15000;

	var lastTimestamp = 0;
	var toastTimer   = null;
	var toastKey     = 'wpvibeReloadToast';
	var lastToast    = null;
	var reloading    = false;

	function pollUrl() {
		return lastTimestamp
			? endpoint + ( endpoint.indexOf( '?' ) !== -1 ? '&' : '?' ) + 'since=' + lastTimestamp
			: endpoint;
	}

	function receiveChanges( data ) {
		var changes = data.changes || ( data.timestamp ? [ data ] : [] );
		var baseline = lastTimestamp === 0;
		var changed = false;
		for ( var i = 0; i < changes.length; i++ ) {
			if ( changes[ i ].timestamp <= lastTimestamp ) continue;
			lastTimestamp = changes[ i ].timestamp;
			if ( ! baseline ) {
				handleChange( changes[ i ] );
				changed = true;
			}
		}
		return changed;
	}

	function handleChange( change ) {
		var action       = change.action || {};
		var url          = isAdmin ? ( action.admin_url || action.url || '' ) : ( action.url || '' );
		var label        = action.label || ( url ? 'View' : 'Refresh' );
		var changedPostId = change.post_id || 0;
		var changeUserId = change.user_id || 0;
		var forceNav     = action.force || false;
		var isMyChange   = currentUserId && changeUserId && currentUserId === changeUserId;

		// Only show notifications for the current user's own MCP changes.
		if ( ! isMyChange ) {
			return;
		}

		// Explicit navigate — go immediately, no toast.
		if ( forceNav && url ) {
			window.location.href = url;
			return;
		}

		if ( isAdmin ) {
			if ( currentPostId && changedPostId && currentPostId === changedPostId ) {
				location.reload();
			} else {
				showToast( change.summary || 'Something changed', url, label );
			}
		} else {
			var here       = location.href.split( '#' )[0];
			var isThisPost = currentPostId && currentPostId === changedPostId;
			// A draft theme's change shows on every page of its preview, not only the one it links to.
			var isPreview  = previewToken( url ) && previewToken( url ) === previewToken( here );
			if ( ! url || here === url || here === url + '/' || isPreview || ( isThisPost && url === config.postUrl ) ) {
				reloading = true;
				location.reload();
			} else if ( isThisPost ) {
				// This tab's own post, now at another address: a reload could 404.
				window.location.href = url;
			} else {
				// The user is reading another page: offer the link, never move the tab (#2347).
				showToast( change.summary || 'Something changed', url, label === 'Refresh' ? 'View' : label );
			}
		}
	}

	function previewToken( address ) {
		return ( /[?&]wpvibe_preview=([^&#]+)/.exec( address ) || [] )[1];
	}

	function showToast( summary, targetUrl, actionLabel ) {
		removeToast();
		lastToast = [ summary, targetUrl, actionLabel ];

		var btnLabel = actionLabel || ( targetUrl ? 'View' : 'Refresh' );
		var actionBtn = '';
		if ( targetUrl ) {
			actionBtn = '<a href="' + targetUrl + '" target="_blank" class="wpvibe-toast-btn">' + escHtml( btnLabel ) + '</a>';
		} else {
			actionBtn = '<button class="wpvibe-toast-btn" onclick="location.reload()">' + escHtml( btnLabel ) + '</button>';
		}

		var toast = document.createElement( 'div' );
		toast.id = 'wpvibe-reload-toast';
		toast.onclick = function ( event ) {
			if ( event.target.tagName === 'A' ) lastToast = null; // Used: not kept through a reload.
		};
		toast.innerHTML =
			'<span class="wpvibe-toast-dot"></span>' +
			'<span class="wpvibe-toast-text">' + escHtml( summary ) + '</span>' +
			actionBtn +
			'<button class="wpvibe-toast-dismiss" onclick="this.parentElement.remove()">&times;</button>';
		document.body.appendChild( toast );

		if ( ! targetUrl ) {
			toastTimer = setTimeout( removeToast, toastDuration );
		}
	}

	function removeToast() {
		var existing = document.getElementById( 'wpvibe-reload-toast' );
		if ( existing ) {
			existing.remove();
		}
		if ( toastTimer ) {
			clearTimeout( toastTimer );
			toastTimer = null;
		}
	}

	function escHtml( str ) {
		var d = document.createElement( 'div' );
		d.textContent = str;
		return d.innerHTML;
	}

	// Our own reload must not take away a link the user has not used yet: a new post is often followed by a change with no link.
	window.addEventListener( 'pagehide', function () {
		if ( ! reloading || ! lastToast || ! lastToast[1] || ! document.getElementById( 'wpvibe-reload-toast' ) ) return;
		try {
			window.sessionStorage.setItem( toastKey, JSON.stringify( lastToast ) );
		} catch ( e ) {}
	} );
	try {
		var kept = JSON.parse( window.sessionStorage.getItem( toastKey ) );
		window.sessionStorage.removeItem( toastKey );
		if ( kept ) showToast( kept[0], kept[1], kept[2] );
	} catch ( e ) {}

	// Mark that the full script loaded (prevents head fallback from running).
	window.__wpvibe_live_reload = true;

	window.WPVibePoller.start( { url: pollUrl, nonce: nonce, interval: pollInterval, onData: receiveChanges } );
})();
