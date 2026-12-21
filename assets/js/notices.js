/**
 * Creative Passenger Redirect Manager for Kinsta – live notices on every admin screen.
 *
 * The page tells the script whether a redirect job is queued or running for
 * the current user; right after a Quick Edit (inline) save it asks the
 * server. While a job runs it shows a progress notice; the worker request
 * then processes the queue server-side and the notice is replaced by the
 * confirmation (or a persistent error) — no matter which admin screen the
 * user is on. Results that are already known are rendered by PHP.
 */
( function ( $ ) {
	'use strict';

	if ( 'undefined' === typeof window.cprmkNoticesConfig ) {
		return;
	}

	var config = window.cprmkNoticesConfig;

	// Retry moments for the worker call; the first call usually blocks
	// server-side until the redirect is done and returns the final result.
	var retryGaps = [ 400, 2000, 3000, 4000, 6000 ];

	var $progress = null;
	var peekRunning = false;

	/**
	 * Builds and shows a core-style admin notice in the default location.
	 *
	 * @param {string}  message  Notice text.
	 * @param {string}  type     Notice type: success, error or info.
	 * @param {boolean} autoFade Whether success notices may fade out.
	 * @return {jQuery} The notice element.
	 */
	function showNotice( message, type, autoFade ) {
		type = 'error' === type || 'info' === type ? type : 'success';

		var $notice = $(
			'<div class="notice notice-' + type + ' is-dismissible">' +
				'<p><strong></strong><span></span></p>' +
				'<button type="button" class="notice-dismiss"><span class="screen-reader-text"></span></button>' +
				'</div>'
		);

		$notice.find( 'strong' ).text( config.prefix );
		$notice.find( 'p span' ).text( ' ' + message );
		$notice.find( '.notice-dismiss .screen-reader-text' ).text( config.dismiss );
		$notice.find( '.notice-dismiss' ).on( 'click', function () {
			$notice.fadeOut( 200, function () {
				$notice.remove();
			} );
		} );

		var $container = $( '#cprmk-inline-notices' );

		if ( $container.length ) {
			$container.append( $notice );
		} else {
			var $anchor = $( '.wp-header-end' );

			if ( ! $anchor.length ) {
				$anchor = $( '.wrap h1' ).first();
			}

			$anchor.after( $notice );
		}

		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}

		var duration = parseInt( config.noticeDuration, 10 );

		if ( autoFade && 'success' === type && ! isNaN( duration ) && duration > 0 ) {
			window.setTimeout( function () {
				$notice.fadeOut( 300, function () {
					$notice.remove();
				} );
			}, duration * 1000 );
		}

		return $notice;
	}

	/**
	 * Shows the persistent progress notice once.
	 */
	function showProgress() {
		if ( ! $progress ) {
			$progress = showNotice( config.creating, 'info', false );
		}
	}

	/**
	 * Removes the progress notice.
	 */
	function clearProgress() {
		if ( $progress ) {
			$progress.remove();
			$progress = null;
		}
	}

	/**
	 * Worker call: processes the queue server-side and shows the result.
	 *
	 * @param {number} attempt Zero-based retry attempt.
	 */
	function runWorker( attempt ) {
		$.post(
			window.ajaxurl,
			{
				action: 'cprmk_get_pending_notice',
				_ajax_nonce: config.nonce
			},
			function ( response ) {
				if ( response && response.success && response.data && response.data.message ) {
					clearProgress();
					showNotice( response.data.message, response.data.type, true );
					return;
				}

				if ( attempt + 1 < retryGaps.length ) {
					window.setTimeout( function () {
						runWorker( attempt + 1 );
					}, retryGaps[ attempt + 1 ] );
					return;
				}

				clearProgress();
			}
		).fail( function () {
			clearProgress();
		} );
	}

	/**
	 * Peeks at the job status and starts progress + worker when needed.
	 */
	function peekAndHandle() {
		if ( peekRunning ) {
			return;
		}

		peekRunning = true;

		$.post(
			window.ajaxurl,
			{
				action: 'cprmk_get_pending_notice',
				peek: '1',
				_ajax_nonce: config.nonce
			},
			function ( response ) {
				peekRunning = false;

				if ( ! response || ! response.success || ! response.data ) {
					return;
				}

				if ( response.data.message ) {
					showNotice( response.data.message, response.data.type, true );
					return;
				}

				if ( response.data.pending ) {
					showProgress();
					runWorker( 0 );
				}
			}
		).fail( function () {
			peekRunning = false;
		} );
	}

	$( function () {
		if ( config.pending ) {
			showProgress();
			runWorker( 0 );
		}
	} );

	$( document ).ajaxComplete( function ( event, xhr, settings ) {
		if ( settings && 'string' === typeof settings.data && -1 !== settings.data.indexOf( 'action=inline-save' ) ) {
			peekAndHandle();
		}
	} );
} )( jQuery );
