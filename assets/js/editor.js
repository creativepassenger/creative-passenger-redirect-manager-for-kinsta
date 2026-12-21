/**
 * Creative Passenger Redirect Manager for Kinsta – block editor integration.
 *
 * When a save starts that changes the slug of a published post, a progress
 * snackbar appears immediately. After the save succeeds, the script polls
 * the server (the request doubles as the background worker) and replaces
 * the progress with the confirmation snackbar, or a persistent error.
 *
 * Implementation note: dispatching inside a wp.data.subscribe callback
 * synchronously re-enters the callback, so state flags are committed first
 * and every dispatch is deferred to the next tick.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.data || 'undefined' === typeof window.cprmkEditorConfig ) {
		return;
	}

	var PROGRESS_ID = 'cprmk-redirect-progress';
	var wasSaving = false;
	var expectRedirect = false;

	// Retry moments for the worker call; the first call usually blocks
	// server-side until the redirect is done and returns the final result.
	var pollGaps = [ 400, 2200, 4000, 6000 ];

	/**
	 * Fetches the pending redirect notice; retries while another request
	 * may still be processing the queue.
	 *
	 * @param {number} attempt Zero-based poll attempt.
	 */
	function fetchPendingNotice( attempt ) {
		if ( ! window.ajaxurl || ! window.fetch ) {
			return;
		}

		var body = new window.FormData();
		body.append( 'action', 'cprmk_get_pending_notice' );
		body.append( '_ajax_nonce', window.cprmkEditorConfig.nonce );

		window
			.fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( response ) {
				if ( response && response.success && response.data && response.data.message ) {
					wp.data.dispatch( 'core/notices' ).removeNotice( PROGRESS_ID );

					if ( 'error' === response.data.type ) {
						wp.data.dispatch( 'core/notices' ).createErrorNotice( response.data.message );
					} else {
						wp.data.dispatch( 'core/notices' ).createSuccessNotice( response.data.message, { type: 'snackbar' } );
					}
					return;
				}

				if ( attempt + 1 < pollGaps.length ) {
					window.setTimeout( function () {
						fetchPendingNotice( attempt + 1 );
					}, pollGaps[ attempt + 1 ] );
					return;
				}

				wp.data.dispatch( 'core/notices' ).removeNotice( PROGRESS_ID );
			} )
			.catch( function () {} );
	}

	/**
	 * Shows the progress snackbar (deferred, outside the subscriber).
	 */
	function showProgressSnackbar() {
		window.setTimeout( function () {
			wp.data.dispatch( 'core/notices' ).createNotice(
				'info',
				window.cprmkEditorConfig.creating,
				{ id: PROGRESS_ID, type: 'snackbar', isDismissible: false }
			);
		}, 0 );
	}

	/**
	 * Removes the progress snackbar (deferred, outside the subscriber).
	 */
	function removeProgressSnackbar() {
		window.setTimeout( function () {
			wp.data.dispatch( 'core/notices' ).removeNotice( PROGRESS_ID );
		}, 0 );
	}

	wp.data.subscribe( function () {
		var editor = wp.data.select( 'core/editor' );

		if ( ! editor || 'function' !== typeof editor.isSavingPost ) {
			return;
		}

		var isSaving = editor.isSavingPost() && ! editor.isAutosavingPost();

		if ( isSaving === wasSaving ) {
			return;
		}

		var startedSaving = isSaving && ! wasSaving;

		// Commit the flag before doing anything else, so a re-entrant
		// notification can never run the same branch twice.
		wasSaving = isSaving;

		if ( startedSaving ) {
			// Save starting: will it change the slug of a published post?
			var saved = editor.getCurrentPost();
			var newSlug = editor.getEditedPostAttribute( 'slug' );
			var newStatus = editor.getEditedPostAttribute( 'status' );

			expectRedirect = !! (
				saved &&
				'publish' === saved.status &&
				'publish' === newStatus &&
				saved.slug &&
				newSlug &&
				saved.slug !== newSlug
			);

			if ( expectRedirect ) {
				showProgressSnackbar();
			}

			return;
		}

		// Save finished.
		var shouldPoll = expectRedirect && editor.didPostSaveRequestSucceed();
		expectRedirect = false;

		if ( shouldPoll ) {
			window.setTimeout( function () {
				fetchPendingNotice( 0 );
			}, pollGaps[ 0 ] );
		} else {
			removeProgressSnackbar();
		}
	}, 'core/editor' );
} )( window.wp );
