/**
 * GEE2 Bridge — Admin JavaScript.
 *
 * Handles click events for test connection, full sync, and incremental sync buttons.
 * Uses wp.apiFetch for authenticated requests with automatic nonce handling.
 *
 * @package GEE2_Bridge
 */

( function () {
	'use strict';

	/**
	 * Polling interval in milliseconds for sync status checks.
	 *
	 * @type {number}
	 */
	const POLL_INTERVAL = 2000;

	/**
	 * Reference to the status polling timer.
	 *
	 * @type {number|null}
	 */
	let pollTimer = null;

	/**
	 * Whether a sync operation is currently running.
	 *
	 * @type {boolean}
	 */
	let isSyncing = false;

	/**
	 * DOM element references (populated on DOMContentLoaded).
	 */
	let els = {};

	/**
	 * Initialize after DOM is ready.
	 */
	document.addEventListener( 'DOMContentLoaded', function () {
		els = {
			testBtn:          document.getElementById( 'gee2-test-connection' ),
			testResult:       document.getElementById( 'gee2-test-result' ),
			fullSyncBtn:      document.getElementById( 'gee2-full-sync' ),
			incSyncBtn:       document.getElementById( 'gee2-incremental-sync' ),
			progressWrap:     document.getElementById( 'gee2-sync-progress' ),
			progressFill:     document.getElementById( 'gee2-progress-fill' ),
			statusText:       document.getElementById( 'gee2-sync-status-text' ),
			resultWrap:       document.getElementById( 'gee2-sync-result' ),
			resultTitle:      document.getElementById( 'gee2-result-title' ),
			resultDetails:    document.getElementById( 'gee2-result-details' ),
		};

		if ( els.testBtn ) {
			els.testBtn.addEventListener( 'click', handleTestConnection );
		}

		if ( els.fullSyncBtn ) {
			els.fullSyncBtn.addEventListener( 'click', function () {
				handleSync( 'full' );
			} );
		}

		if ( els.incSyncBtn ) {
			els.incSyncBtn.addEventListener( 'click', function () {
				handleSync( 'incremental' );
			} );
		}
	} );

	/**
	 * Test the connection to the GEE2 API.
	 */
	function handleTestConnection() {
		if ( ! els.testBtn || ! els.testResult ) {
			return;
		}

		els.testBtn.disabled = true;
		els.testResult.textContent = 'Testing...';
		els.testResult.className = 'gee2-bridge-status gee2-status-pending';

		wp.apiFetch( {
			path: 'gee2-bridge/v1/test-connection',
			method: 'POST',
		} )
			.then( function ( response ) {
				if ( response.ok ) {
					els.testResult.textContent = 'Connected successfully.';
					els.testResult.className = 'gee2-bridge-status gee2-status-success';
				} else {
					els.testResult.textContent = 'Connection failed: ' + ( response.error || 'Unknown error' );
					els.testResult.className = 'gee2-bridge-status gee2-status-error';
				}
			} )
			.catch( function ( err ) {
				els.testResult.textContent = 'Connection failed: ' + ( err.message || 'Unknown error' );
				els.testResult.className = 'gee2-bridge-status gee2-status-error';
			} )
			.finally( function () {
				els.testBtn.disabled = false;
			} );
	}

	/**
	 * Trigger a sync operation (full or incremental).
	 *
	 * @param {string} mode - 'full' or 'incremental'.
	 */
	function handleSync( mode ) {
		if ( isSyncing ) {
			return;
		}

		isSyncing = true;
		setSyncButtonsDisabled( true );
		showProgress( true );
		hideResult();
		updateProgress( 0, 'Starting ' + mode + ' sync...' );

		// Start polling for status updates.
		startPolling();

		wp.apiFetch( {
			path: 'gee2-bridge/v1/sync',
			method: 'POST',
			data: { mode: mode },
		} )
			.then( function ( response ) {
				stopPolling();

				if ( response.ok ) {
					updateProgress( 100, 'Sync complete.' );
					showResult( true, response.data );
				} else {
					updateProgress( 0, 'Sync failed.' );
					showResult( false, response );
				}
			} )
			.catch( function ( err ) {
				stopPolling();
				updateProgress( 0, 'Sync failed.' );
				showResult( false, { error: err.message || 'Unknown error' } );
			} )
			.finally( function () {
				isSyncing = false;
				setSyncButtonsDisabled( false );
			} );
	}

	/**
	 * Start polling the status endpoint.
	 */
	function startPolling() {
		stopPolling();

		pollTimer = setInterval( function () {
			wp.apiFetch( {
				path: 'gee2-bridge/v1/status',
				method: 'GET',
			} )
				.then( function ( response ) {
					if ( response.ok && response.data ) {
						var data = response.data;
						if ( data.inProgress ) {
							var tracked = data.trackedPages || 0;
							var needSync = data.pagesNeedSync || 0;
							var total = tracked + needSync;
							var pct = total > 0 ? Math.round( ( tracked / total ) * 100 ) : 50;
							updateProgress( Math.min( pct, 95 ), 'Syncing pages... (' + tracked + ' tracked)' );
						}
					}
				} )
				.catch( function () {
					// Silently ignore polling errors.
				} );
		}, POLL_INTERVAL );
	}

	/**
	 * Stop the status polling timer.
	 */
	function stopPolling() {
		if ( pollTimer ) {
			clearInterval( pollTimer );
			pollTimer = null;
		}
	}

	/**
	 * Show or hide the progress bar section.
	 *
	 * @param {boolean} show - Whether to show the progress section.
	 */
	function showProgress( show ) {
		if ( els.progressWrap ) {
			els.progressWrap.style.display = show ? 'block' : 'none';
		}
	}

	/**
	 * Update the progress bar and status text.
	 *
	 * @param {number} percent - Progress percentage (0-100).
	 * @param {string} text    - Status message.
	 */
	function updateProgress( percent, text ) {
		if ( els.progressFill ) {
			els.progressFill.style.width = percent + '%';
		}
		if ( els.statusText ) {
			els.statusText.textContent = text;
		}
	}

	/**
	 * Hide the result display.
	 */
	function hideResult() {
		if ( els.resultWrap ) {
			els.resultWrap.style.display = 'none';
		}
	}

	/**
	 * Show the sync result.
	 *
	 * @param {boolean} success - Whether the sync was successful.
	 * @param {Object}  data    - Result data from the API.
	 */
	function showResult( success, data ) {
		if ( ! els.resultWrap || ! els.resultTitle || ! els.resultDetails ) {
			return;
		}

		els.resultWrap.style.display = 'block';
		els.resultWrap.className = 'gee2-bridge-result ' + ( success ? 'gee2-result-success' : 'gee2-result-error' );

		if ( success ) {
			els.resultTitle.textContent = 'Sync Completed Successfully';

			var html = '<ul>';
			html += '<li><strong>Mode:</strong> ' + escapeHtml( data.mode || 'unknown' ) + '</li>';
			html += '<li><strong>Pages sent:</strong> ' + ( data.pagesSent || 0 ) + ' / ' + ( data.totalPages || 0 ) + '</li>';
			html += '<li><strong>Job ID:</strong> <code>' + escapeHtml( data.jobId || '' ) + '</code></li>';

			if ( data.errors && data.errors.length > 0 ) {
				html += '<li><strong>Warnings:</strong><ul>';
				data.errors.forEach( function ( err ) {
					html += '<li>' + escapeHtml( err ) + '</li>';
				} );
				html += '</ul></li>';
			}

			html += '</ul>';
			els.resultDetails.innerHTML = html;
		} else {
			els.resultTitle.textContent = 'Sync Failed';
			els.resultDetails.innerHTML = '<p>' + escapeHtml( data.error || 'An unknown error occurred.' ) + '</p>';
		}
	}

	/**
	 * Enable or disable the sync buttons.
	 *
	 * @param {boolean} disabled - Whether to disable the buttons.
	 */
	function setSyncButtonsDisabled( disabled ) {
		if ( els.fullSyncBtn ) {
			els.fullSyncBtn.disabled = disabled;
		}
		if ( els.incSyncBtn ) {
			els.incSyncBtn.disabled = disabled;
		}
	}

	/**
	 * Escape HTML entities in a string for safe insertion.
	 *
	 * @param {string} str - Raw string.
	 * @return {string} Escaped string.
	 */
	function escapeHtml( str ) {
		var div = document.createElement( 'div' );
		div.appendChild( document.createTextNode( str ) );
		return div.innerHTML;
	}
} )();
