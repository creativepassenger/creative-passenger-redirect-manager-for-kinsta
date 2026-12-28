/**
 * Creative Passenger Redirect Manager for Kinsta – admin script.
 *
 * Handles the settings screen: connection testing, the Kinsta redirects
 * table (sorting, pagination, bulk actions, inline editing, CSV export)
 * and the WordPress redirects table (convert/delete).
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.cprmkConfig === 'undefined' ) {
		return;
	}

	var config = window.cprmkConfig;
	var i18n = config.i18n;
	var nonces = config.nonces;

	/**
	 * Escapes a value for safe insertion into HTML strings.
	 *
	 * @param {*} text Value to escape.
	 * @return {string} Escaped string.
	 */
	function escapeHtml( text ) {
		var map = {
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#039;'
		};
		return text || 0 === text
			? text.toString().replace( /[&<>"']/g, function ( m ) {
					return map[ m ];
			  } )
			: '';
	}

	/**
	 * Announces a message to assistive technology.
	 *
	 * @param {string} message Message to announce.
	 */
	function speak( message ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}
	}

	/**
	 * Extracts the error message from a failed AJAX response.
	 *
	 * Handles WordPress' bare -1/0 replies (expired nonce, logged out).
	 *
	 * @param {*} response Parsed response.
	 * @return {string} Message to show.
	 */
	function errorMessage( response ) {
		if ( response && response.data && response.data.message ) {
			return i18n.error + ' ' + response.data.message;
		}

		return i18n.ajaxError;
	}

	/**
	 * Compares two values for Array.prototype.sort.
	 *
	 * @param {*}      a         First value.
	 * @param {*}      b         Second value.
	 * @param {string} direction 'asc' or 'desc'.
	 * @return {number} Sort order.
	 */
	function compareValues( a, b, direction ) {
		var result = 0;

		if ( a > b ) {
			result = 1;
		} else if ( a < b ) {
			result = -1;
		}

		return 'asc' === direction ? result : -result;
	}

	/**
	 * Shows an inline admin notice above the active tab.
	 *
	 * @param {string}  message  Notice text.
	 * @param {string}  type     Notice type: success, error, warning or info.
	 * @param {boolean} autoHide Whether to fade the notice out automatically.
	 * @return {jQuery} The notice element.
	 */
	function showNotice( message, type, autoHide ) {
		type = type || 'info';
		if ( 'undefined' === typeof autoHide ) {
			autoHide = true;
		}

		var duration = parseInt( config.noticeDuration, 10 );
		if ( isNaN( duration ) ) {
			duration = 5;
		}

		// Errors and warnings always stay visible until dismissed;
		// success and info notices follow the configured duration.
		if ( 'error' === type || 'warning' === type || 0 === duration ) {
			autoHide = false;
		}

		var $container = $( '#cprmk-inline-notices' );
		var $notice = $(
			'<div class="notice notice-' +
				escapeHtml( type ) +
				' is-dismissible"><p></p>' +
				'<button type="button" class="notice-dismiss"><span class="screen-reader-text">' +
				escapeHtml( i18n.dismiss ) +
				'</span></button></div>'
		);

		$notice.find( 'p' ).text( message );
		$notice.find( '.notice-dismiss' ).on( 'click', function () {
			$notice.fadeOut( 200, function () {
				$notice.remove();
			} );
		} );

		$container.append( $notice );
		speak( message );

		if ( autoHide ) {
			setTimeout( function () {
				$notice.fadeOut( 300, function () {
					$notice.remove();
				} );
			}, duration * 1000 );
		}

		return $notice;
	}

	/**
	 * Shows a persistent progress notice that stays visible until cleared.
	 *
	 * @param {string} message Progress text.
	 * @return {jQuery} The notice element.
	 */
	function showProgressNotice( message ) {
		var $notice = showNotice( message, 'info', false );
		$notice.addClass( 'cprmk-progress-notice' );
		return $notice;
	}

	/**
	 * Removes all progress notices.
	 */
	function clearProgressNotices() {
		$( '#cprmk-inline-notices .cprmk-progress-notice' ).remove();
	}

	/**
	 * Applies the configured notice duration to success/info notices that
	 * WordPress itself renders on this screen (e.g. "Settings saved.").
	 *
	 * Error and warning notices are never touched. Structural inline boxes
	 * and notices with their own lifecycle are excluded.
	 */
	function initPageNotices() {
		var duration = parseInt( config.noticeDuration, 10 );

		if ( isNaN( duration ) || duration <= 0 ) {
			return;
		}

		// Core relocates admin notices below the page title on DOM ready,
		// so schedule the scan just after that has happened.
		window.setTimeout( function () {
			$( '#wpbody-content .notice-success, #wpbody-content .notice-info, #wpbody-content div.updated' )
				.not( '.inline, .cprmk-transient-notice, .cprmk-progress-notice' )
				.not( '#cprmk-inline-notices .notice' )
				.each( function () {
					var $el = $( this );

					window.setTimeout( function () {
						$el.fadeOut( 300, function () {
							$el.remove();
						} );
					}, duration * 1000 );
				} );
		}, 200 );
	}

	/**
	 * Formats a Unix timestamp with the site's date and time format and timezone
	 * (Settings → General).
	 *
	 * @param {number} timestamp Unix timestamp in seconds.
	 * @return {string} Formatted date, or a dash when unknown.
	 */
	function formatDate( timestamp ) {
		var seconds = parseInt( timestamp, 10 );

		if ( ! seconds || ! window.wp || ! window.wp.date ) {
			return '—';
		}

		var formats = window.wp.date.getSettings().formats;

		return window.wp.date.dateI18n( formats.date + ' ' + formats.time, seconds * 1000 );
	}

	/**
	 * Marks a table row as busy with the core spinner.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function setRowBusy( $row ) {
		$row.addClass( 'cprmk-busy' );
		if ( ! $row.find( '.spinner' ).length ) {
			$row.find( 'td' ).first().prepend( '<span class="spinner is-active"></span>' );
		}
	}

	/**
	 * Restores a busy row to its normal state.
	 *
	 * @param {jQuery} $row Row element.
	 */
	function clearRowBusy( $row ) {
		$row.removeClass( 'cprmk-busy' );
		$row.find( '.spinner' ).remove();
	}

	/**
	 * Whether the row of a clicked element is busy with a request.
	 *
	 * @param {Element} el Clicked element.
	 * @return {boolean} True when the row is busy.
	 */
	function isRowBusy( el ) {
		return $( el ).closest( 'tr' ).hasClass( 'cprmk-busy' );
	}

	/**
	 * Builds the sortable-column header markup used by both tables.
	 *
	 * @param {string} id      Column id (doubles as the sort key).
	 * @param {string} label   Column label.
	 * @param {string} classes Extra column classes.
	 * @return {string} Header cell HTML.
	 */
	function sortableHeader( id, label, classes ) {
		return (
			'<th scope="col" id="' + escapeHtml( id ) + '" class="manage-column column-' + escapeHtml( id ) + ( classes ? ' ' + escapeHtml( classes ) : '' ) + ' sortable" abbr="' + escapeHtml( label ) + '">' +
			'<a href="#">' +
			'<span>' + escapeHtml( label ) + '</span>' +
			'<span class="sorting-indicators">' +
			'<span class="sorting-indicator asc" aria-hidden="true"></span>' +
			'<span class="sorting-indicator desc" aria-hidden="true"></span>' +
			'</span>' +
			'</a>' +
			'</th>'
		);
	}

	/**
	 * Sets up the Settings tab: URL parsing and connection testing.
	 */
	function initSettingsTab() {
		var $parseButton = $( '#cprmk-parse-kinsta-url' );
		var $testButton = $( '#cprmk-test-connection' );

		if ( ! $parseButton.length && ! $testButton.length ) {
			return;
		}

		function updateTestButtonState() {
			var removing = $( '#cprmk_remove_api_key' ).is( ':checked' );
			var hasKey = '' !== $( '#api_key' ).val().trim() || ( config.hasKey && ! removing );
			var hasEnv = '' !== $( '#environment_id' ).val().trim();

			$testButton.prop( 'disabled', ! ( hasKey && hasEnv ) );
		}

		$( '#api_key, #environment_id, #cprmk_remove_api_key' ).on( 'input change', updateTestButtonState );

		$parseButton.on( 'click', function () {
			var url = $( '#cprmk_kinsta_url' ).val();

			if ( ! url ) {
				showNotice( i18n.enterUrlFirst, 'error' );
				return;
			}

			var $button = $( this );
			$button.prop( 'disabled', true ).text( i18n.parsing );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_parse_kinsta_url',
					url: url,
					_ajax_nonce: nonces.parse_kinsta_url
				},
				function ( response ) {
					if ( response.success ) {
						$( '#environment_id' ).val( response.data.environment_id ).trigger( 'input' );
						$( '#cprmk_kinsta_url' ).val( '' );
						showNotice( i18n.parsed, 'success' );
					} else {
						showNotice( errorMessage( response ), 'error' );
					}
				}
			)
				.fail( function () {
					showNotice( i18n.ajaxError, 'error' );
				} )
				.always( function () {
					$button.prop( 'disabled', false ).text( i18n.parseBtn );
				} );
		} );

		$testButton.on( 'click', function () {
			var $button = $( this );

			$button.prop( 'disabled', true ).text( i18n.testing );
			showProgressNotice( i18n.testingConnection );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_test_connection',
					_ajax_nonce: nonces.test_connection
				},
				function ( response ) {
					clearProgressNotices();
					if ( response && response.success ) {
						showNotice( response.data.message, 'success' );
					} else {
						showNotice( errorMessage( response ), 'error' );
					}
				}
			)
				.fail( function () {
					clearProgressNotices();
					showNotice( i18n.ajaxError, 'error' );
				} )
				.always( function () {
					$button.text( i18n.testBtn );
					updateTestButtonState();
				} );
		} );
	}

	/**
	 * Builds the native pagination markup for a list table.
	 *
	 * @param {number} totalItems  Total items after filtering.
	 * @param {number} totalPages  Total number of pages.
	 * @param {number} currentPage Current page number.
	 * @return {string} Pagination HTML.
	 */
	function buildPaginationHtml( totalItems, totalPages, currentPage ) {
		var itemsLabel = 1 === totalItems ? i18n.item : i18n.items;
		var pageClass = '';

		// Core CSS hides .no-pages entirely and the arrow links inside .one-page,
		// matching the native list tables on edit.php.
		if ( 0 === totalItems ) {
			pageClass = ' no-pages';
		} else if ( totalPages < 2 ) {
			pageClass = ' one-page';
		}

		var html =
			'<div class="tablenav-pages' + pageClass + '">' +
			'<span class="displaying-num">' + totalItems + ' ' + escapeHtml( itemsLabel ) + '</span>' +
			'<span class="pagination-links">';

		if ( 1 === currentPage ) {
			html += '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span> ';
			html += '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span> ';
		} else {
			html += '<a class="first-page button page-numbers" href="#" data-page="1"><span class="screen-reader-text">' + escapeHtml( i18n.firstPage ) + '</span><span aria-hidden="true">&laquo;</span></a> ';
			html += '<a class="prev-page button page-numbers" href="#" data-page="' + ( currentPage - 1 ) + '"><span class="screen-reader-text">' + escapeHtml( i18n.prevPage ) + '</span><span aria-hidden="true">&lsaquo;</span></a> ';
		}

		html +=
			'<span class="screen-reader-text">' + escapeHtml( i18n.currentPage ) + '</span>' +
			'<span class="paging-input">' +
			'<span class="tablenav-paging-text">' + currentPage + ' ' + escapeHtml( i18n.of ) + ' <span class="total-pages">' + totalPages + '</span></span>' +
			'</span> ';

		if ( currentPage === totalPages ) {
			html += '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span> ';
			html += '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>';
		} else {
			html += '<a class="next-page button page-numbers" href="#" data-page="' + ( currentPage + 1 ) + '"><span class="screen-reader-text">' + escapeHtml( i18n.nextPage ) + '</span><span aria-hidden="true">&rsaquo;</span></a> ';
			html += '<a class="last-page button page-numbers" href="#" data-page="' + totalPages + '"><span class="screen-reader-text">' + escapeHtml( i18n.lastPage ) + '</span><span aria-hidden="true">&raquo;</span></a>';
		}

		html += '</span></div>';

		return html;
	}

	/**
	 * Renders pagination into every tablenav of a list-table container.
	 *
	 * @param {jQuery} $container  Tab container element.
	 * @param {number} totalItems  Total items after filtering.
	 * @param {number} totalPages  Total number of pages.
	 * @param {number} currentPage Current page number.
	 * @return {void}
	 */
	function renderPaginationInto( $container, totalItems, totalPages, currentPage ) {
		var html = buildPaginationHtml( totalItems, totalPages, currentPage );

		$container.find( '.tablenav' ).each( function () {
			var $nav = $( this );
			$nav.children( '.tablenav-pages' ).remove();
			$nav.children( 'br.clear' ).before( html );
		} );
	}

	/**
	 * Sets up the Kinsta Redirects tab.
	 */
	function initKinstaTab() {
		if ( ! $( '#cprmk-kinsta-redirects' ).length ) {
			return;
		}

		var $tab = $( '#cprmk-kinsta-redirects' );
		var currentSort = { column: 'created_at', direction: 'desc' };
		var redirectsData = [];
		var searchTerm = '';
		var currentPage = 1;
		var itemsPerPage = parseInt( config.perPage, 10 ) || 25;
		var lastChecked = null;

		loadKinstaRedirects( false );

		$( '#cprmk-redirects-list' ).on( 'change', '#cprmk-select-all-kinsta', function () {
			$( '.cprmk-redirect-checkbox:visible' ).prop( 'checked', $( this ).prop( 'checked' ) );
		} );

		$( document ).on( 'click', '.cprmk-redirect-checkbox', function ( e ) {
			var $checkboxes = $( '.cprmk-redirect-checkbox:visible' );

			if ( e.shiftKey && lastChecked ) {
				var start = $checkboxes.index( lastChecked );
				var end = $checkboxes.index( this );
				var isChecked = lastChecked.checked;

				$checkboxes.slice( Math.min( start, end ), Math.max( start, end ) + 1 ).prop( 'checked', isChecked );
			}

			lastChecked = this;
		} );

		// Live search over the loaded rules.
		$tab.on( 'input', '#cprmk-search-input', function () {
			searchTerm = $( this ).val().toLowerCase();
			currentPage = 1;
			displayKinstaRedirects();
		} );

		$tab.on( 'click', '#cprmk-search-submit', function () {
			displayKinstaRedirects();
		} );

		// Native bulk actions (top and bottom).
		$tab.on( 'click', '.cprmk-do-bulk-action', function () {
			var action = $( this ).closest( '.bulkactions' ).find( 'select' ).val();

			if ( 'delete' === action ) {
				bulkDeleteSelected();
			}
		} );

		function bulkDeleteSelected() {
			var $checked = $( '.cprmk-redirect-checkbox:checked' );

			if ( 0 === $checked.length ) {
				return;
			}

			if ( ! window.confirm( i18n.confirmBulkDelete ) ) {
				return;
			}

			var pairs = [];
			$checked.each( function () {
				setRowBusy( $( this ).closest( 'tr' ) );
				pairs.push( {
					from: $( this ).attr( 'data-from' ),
					domain: $( this ).attr( 'data-domain' )
				} );
			} );

			// One request deletes the whole selection, duplicates included.
			showProgressNotice( i18n.deletingProgress );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_bulk_delete_redirects',
					pairs: JSON.stringify( pairs ),
					_ajax_nonce: nonces.bulk_delete_redirects
				},
				function ( response ) {
					clearProgressNotices();
					if ( response && response.success ) {
						showNotice( response.data.message, 'success' );
					} else {
						showNotice( errorMessage( response ), 'error' );
					}
					loadKinstaRedirects( true );
				}
			).fail( function () {
				clearProgressNotices();
				showNotice( i18n.ajaxError, 'error' );
				loadKinstaRedirects( true );
			} );
		}

		$tab.on( 'click', '.tablenav a.page-numbers', function ( e ) {
			e.preventDefault();
			var page = $( this ).data( 'page' );
			if ( page ) {
				currentPage = page;
				displayKinstaRedirects();
				$( 'html, body' ).animate( { scrollTop: 0 }, 300 );
			}
		} );

		$tab.on( 'click', '.sortable a', function ( e ) {
			e.preventDefault();
			var $th = $( this ).parent();
			var column = $th.attr( 'id' );

			$( '.sortable' ).removeClass( 'sorted asc desc' );

			if ( currentSort.column === column ) {
				currentSort.direction = 'asc' === currentSort.direction ? 'desc' : 'asc';
			} else {
				currentSort.column = column;
				currentSort.direction = 'asc';
			}

			$th.addClass( 'sorted ' + currentSort.direction );

			currentPage = 1;
			sortAndDisplayRedirects();
		} );

		function sortAndDisplayRedirects() {
			if ( ! currentSort.column ) {
				return;
			}

			redirectsData.sort( function ( a, b ) {
				var aVal = a[ currentSort.column ] || '';
				var bVal = b[ currentSort.column ] || '';

				if ( 'status' === currentSort.column ) {
					aVal = 'permanent' === a.type ? 301 : 302;
					bVal = 'permanent' === b.type ? 301 : 302;
				}

				if ( 'created_at' === currentSort.column || 'updated_at' === currentSort.column ) {
					aVal = parseInt( aVal, 10 ) || 0;
					bVal = parseInt( bVal, 10 ) || 0;
				}

				return compareValues( aVal, bVal, currentSort.direction );
			} );

			displayKinstaRedirects();
		}

		$( '#cprmk-add-redirect-btn' ).on( 'click', function ( e ) {
			e.preventDefault();
			$( '#cprmk-add-redirect-form' ).removeAttr( 'hidden' ).hide().slideDown();
			$( '#cprmk-new-from' ).trigger( 'focus' );
		} );

		$( '#cprmk-cancel-redirect' ).on( 'click', function () {
			$( '#cprmk-add-redirect-form' ).slideUp();
			clearForm();
		} );

		function clearForm() {
			$( '#cprmk-new-from, #cprmk-new-to' ).val( '' );
			$( '#cprmk-new-type' ).val( 'permanent' );
		}

		$( '#cprmk-save-redirect' ).on( 'click', function () {
			var from = $( '#cprmk-new-from' ).val();
			var to = $( '#cprmk-new-to' ).val();
			var type = $( '#cprmk-new-type' ).val();

			if ( ! from || ! to ) {
				showNotice( i18n.fillAllFields, 'error' );
				return;
			}

			var $button = $( this );
			$button.prop( 'disabled', true ).addClass( 'updating-message' ).text( i18n.saving );
			showProgressNotice( i18n.creating );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_add_redirect',
					from: from,
					to: to,
					type: type,
					_ajax_nonce: nonces.add_redirect
				},
				function ( response ) {
					if ( response && response.success ) {
						showNotice( response.data.message, 'success' );
						$( '#cprmk-add-redirect-form' ).slideUp();
						clearForm();
						loadKinstaRedirects( true );
					} else {
						showNotice( errorMessage( response ), 'error' );
					}
				}
			)
				.fail( function () {
					showNotice( i18n.ajaxError, 'error' );
				} )
				.always( function () {
					clearProgressNotices();
					$button.prop( 'disabled', false ).removeClass( 'updating-message' ).text( i18n.saveRedirect );
				} );
		} );

		$( '#cprmk-export-redirects' ).on( 'click', function () {
			if ( 0 === redirectsData.length ) {
				showNotice( i18n.noExport, 'error' );
				return;
			}

			var $button = $( this );
			$button.prop( 'disabled', true ).text( i18n.exporting );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_export_redirects',
					_ajax_nonce: nonces.export_redirects
				},
				function ( response ) {
					if ( response && response.success ) {
						var blob = new Blob( [ response.data.csv ], { type: 'text/csv' } );
						var url = window.URL.createObjectURL( blob );
						var a = document.createElement( 'a' );
						a.href = url;
						a.download = 'kinsta-redirects-' + new Date().toISOString().split( 'T' )[ 0 ] + '.csv';
						document.body.appendChild( a );
						a.click();
						window.URL.revokeObjectURL( url );
						document.body.removeChild( a );

						showNotice( i18n.exported, 'success' );
					} else {
						showNotice( errorMessage( response ), 'error' );
					}
				}
			)
				.fail( function () {
					showNotice( i18n.ajaxError, 'error' );
				} )
				.always( function () {
					$button.prop( 'disabled', false ).text( i18n.exportBtn );
				} );
		} );

		$( '#cprmk-refresh-kinsta-redirects' ).on( 'click', function () {
			showProgressNotice( i18n.refreshing );
			loadKinstaRedirects( true );
		} );

		$( document ).on( 'click', '.cprmk-edit-redirect', function ( e ) {
			e.preventDefault();
			if ( isRowBusy( this ) ) {
				return;
			}
			var from = $( this ).attr( 'data-from' );
			var domain = $( this ).attr( 'data-domain' );

			var redirect = null;
			var redirectIndex = -1;
			for ( var i = 0; i < redirectsData.length; i++ ) {
				if ( redirectsData[ i ].from === from && ( redirectsData[ i ].domain || '' ) === domain ) {
					redirect = redirectsData[ i ];
					redirectIndex = i;
					break;
				}
			}

			if ( ! redirect ) {
				showNotice( i18n.redirectNotFound, 'error' );
				return;
			}

			var $row = $( this ).closest( 'tr' );
			$row.addClass( 'cprmk-edit-row' );

			var html =
				'<tr class="cprmk-edit-form-row">' +
				'<td></td>' +
				'<td><input type="text" class="widefat code" value="' + escapeHtml( redirect.from ) + '" id="cprmk-edit-from-' + redirectIndex + '"></td>' +
				'<td><input type="text" class="widefat code" value="' + escapeHtml( redirect.to ) + '" id="cprmk-edit-to-' + redirectIndex + '"></td>' +
				'<td><select id="cprmk-edit-type-' + redirectIndex + '">' +
				'<option value="permanent" ' + ( 'permanent' === redirect.type ? 'selected' : '' ) + '>301</option>' +
				'<option value="redirect" ' + ( 'redirect' === redirect.type ? 'selected' : '' ) + '>302</option>' +
				'</select></td>' +
				'<td colspan="3">' +
				'<button type="button" class="button button-primary cprmk-save-edit" data-index="' + redirectIndex + '">' + escapeHtml( i18n.update ) + '</button> ' +
				'<button type="button" class="button cprmk-cancel-edit">' + escapeHtml( i18n.cancel ) + '</button>' +
				'</td>' +
				'</tr>';

			$row.after( html );
			$row.hide();
		} );

		$( document ).on( 'click', '.cprmk-save-edit', function () {
			var index = $( this ).data( 'index' );
			var oldRedirect = redirectsData[ index ];

			var newFrom = $( '#cprmk-edit-from-' + index ).val();
			var newTo = $( '#cprmk-edit-to-' + index ).val();
			var newType = $( '#cprmk-edit-type-' + index ).val();

			var $button = $( this );
			$button.closest( 'td' ).find( 'button' ).prop( 'disabled', true );
			$button.addClass( 'updating-message' ).text( i18n.saving );
			showProgressNotice( i18n.updating );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_update_redirect',
					old_redirect: JSON.stringify( oldRedirect ),
					new_from: newFrom,
					new_to: newTo,
					new_type: newType,
					_ajax_nonce: nonces.update_redirect
				},
				function ( response ) {
					clearProgressNotices();
					if ( response && response.success ) {
						showNotice( response.data.message, 'success' );
						loadKinstaRedirects( true );
					} else {
						showNotice( errorMessage( response ), 'error' );
						resetButton();
					}
				}
			).fail( function () {
				clearProgressNotices();
				showNotice( i18n.ajaxError, 'error' );
				resetButton();
			} );

			function resetButton() {
				$button.closest( 'td' ).find( 'button' ).prop( 'disabled', false );
				$button.removeClass( 'updating-message' ).text( i18n.update );
			}
		} );

		$( document ).on( 'click', '.cprmk-cancel-edit', function () {
			$( '.cprmk-edit-form-row' ).remove();
			$( '.cprmk-edit-row' ).removeClass( 'cprmk-edit-row' ).show();
		} );

		$( document ).on( 'click', '.cprmk-delete-redirect', function ( e ) {
			e.preventDefault();
			if ( isRowBusy( this ) ) {
				return;
			}
			if ( ! window.confirm( i18n.confirmDelete ) ) {
				return;
			}

			var from = $( this ).attr( 'data-from' );
			var domain = $( this ).attr( 'data-domain' );
			var $button = $( this );
			var $row = $button.closest( 'tr' );

			$button.text( i18n.deleting );
			setRowBusy( $row );
			showProgressNotice( i18n.deletingRedirect );

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_delete_redirect',
					from: from,
					domain: domain,
					_ajax_nonce: nonces.delete_redirect
				},
				function ( response ) {
					clearProgressNotices();
					if ( response && response.success ) {
						showNotice( response.data.message, 'success' );
						loadKinstaRedirects( true );
					} else {
						showNotice( errorMessage( response ), 'error' );
						clearRowBusy( $row );
						$button.text( i18n.delete );
					}
				}
			).fail( function () {
				clearProgressNotices();
				showNotice( i18n.ajaxError, 'error' );
				clearRowBusy( $row );
				$button.text( i18n.delete );
			} );
		} );

		function loadKinstaRedirects( force ) {
			$( '#cprmk-redirects-loading' ).show();
			$( '#cprmk-redirects-list' ).hide();
			lastChecked = null;

			var data = {
				action: 'cprmk_get_redirects',
				_ajax_nonce: nonces.get_redirects
			};

			if ( force ) {
				data.force = 1;
			}

			$.post( window.ajaxurl, data, function ( response ) {
				clearProgressNotices();
				$( '#cprmk-redirects-loading' ).hide();

				if ( response && response.success ) {
					redirectsData = response.data.redirects;

					redirectsData.sort( function ( a, b ) {
						var aVal = parseInt( a.created_at, 10 ) || 0;
						var bVal = parseInt( b.created_at, 10 ) || 0;
						return bVal - aVal;
					} );

					displayKinstaRedirects();
					$( '#cprmk-redirects-list' ).removeAttr( 'hidden' ).show();
				} else {
					$( '#cprmk-redirects-loading' )
						.html( '<div class="notice notice-error inline"><p>' + escapeHtml( i18n.loadError ) + ' ' + escapeHtml( errorMessage( response ) ) + '</p></div>' )
						.show();
				}
			} ).fail( function ( xhr, status, error ) {
				clearProgressNotices();
				$( '#cprmk-redirects-loading' )
					.html( '<div class="notice notice-error inline"><p>' + escapeHtml( i18n.ajaxError ) + ' ' + escapeHtml( error ) + '</p></div>' )
					.show();
			} );
		}

		function getVisibleRedirects() {
			if ( ! searchTerm ) {
				return redirectsData;
			}

			return redirectsData.filter( function ( redirect ) {
				return -1 !== String( redirect.from ).toLowerCase().indexOf( searchTerm ) ||
					-1 !== String( redirect.to ).toLowerCase().indexOf( searchTerm ) ||
					-1 !== String( redirect.domain ).toLowerCase().indexOf( searchTerm );
			} );
		}

		function displayKinstaRedirects() {
			var visible = getVisibleRedirects();
			var totalItems = visible.length;
			var totalPages = Math.max( 1, Math.ceil( totalItems / itemsPerPage ) );

			if ( currentPage > totalPages ) {
				currentPage = totalPages;
			}

			var startIndex = ( currentPage - 1 ) * itemsPerPage;
			var endIndex = Math.min( startIndex + itemsPerPage, totalItems );
			var paginatedRedirects = visible.slice( startIndex, endIndex );

			var html =
				'<table class="wp-list-table widefat fixed striped table-view-list">' +
				'<thead>' +
				'<tr>' +
				'<td id="cb" class="manage-column column-cb check-column">' +
				'<input type="checkbox" id="cprmk-select-all-kinsta">' +
				'<label for="cprmk-select-all-kinsta"><span class="screen-reader-text">' + escapeHtml( i18n.selectAll ) + '</span></label>' +
				'</td>' +
				sortableHeader( 'from', i18n.colFrom ) +
				sortableHeader( 'to', i18n.colTo ) +
				sortableHeader( 'status', i18n.colStatus ) +
				'<th scope="col" id="domain" class="manage-column column-domain">' + escapeHtml( i18n.colDomain ) + '</th>' +
				sortableHeader( 'created_at', i18n.colCreated, 'column-date' ) +
				sortableHeader( 'updated_at', i18n.colUpdated, 'column-date' ) +
				'</tr>' +
				'</thead>' +
				'<tbody id="cprmk-redirects-tbody">';

			if ( 0 === paginatedRedirects.length ) {
				html += '<tr><td colspan="7">' + escapeHtml( i18n.noRedirects ) + '</td></tr>';
			} else {
				$.each( paginatedRedirects, function ( i, redirect ) {
					var statusCode = 'permanent' === redirect.type ? '301' : '302';


					html +=
						'<tr>' +
						'<th scope="row" class="check-column"><input type="checkbox" class="cprmk-redirect-checkbox" data-from="' + escapeHtml( redirect.from ) + '" data-domain="' + escapeHtml( redirect.domain ) + '"></th>' +
						'<td class="column-from">' +
						'<strong>' + escapeHtml( redirect.from ) + '</strong>' +
						'<div class="row-actions">' +
						'<span class="edit"><a href="#" class="cprmk-edit-redirect" data-from="' + escapeHtml( redirect.from ) + '" data-domain="' + escapeHtml( redirect.domain ) + '">' + escapeHtml( i18n.edit ) + '</a> | </span>' +
						'<span class="delete"><a href="#" class="cprmk-delete-redirect" data-from="' + escapeHtml( redirect.from ) + '" data-domain="' + escapeHtml( redirect.domain ) + '">' + escapeHtml( i18n.delete ) + '</a></span>' +
						'</div>' +
						'</td>' +
						'<td class="column-to">' + escapeHtml( redirect.to ) + '</td>' +
						'<td class="column-status">' + escapeHtml( statusCode ) + '</td>' +
						'<td class="column-domain">' + escapeHtml( redirect.domain ) + '</td>' +
						'<td class="column-created_at column-date">' + escapeHtml( formatDate( redirect.created_at ) ) + '</td>' +
						'<td class="column-updated_at column-date">' + escapeHtml( formatDate( redirect.updated_at ) ) + '</td>' +
						'</tr>';
				} );
			}

			html += '</tbody></table>';
			$( '#cprmk-redirects-list' ).html( html );

			if ( currentSort.column ) {
				$( '#' + currentSort.column ).addClass( 'sorted ' + currentSort.direction );
			}

			renderPaginationInto( $tab, totalItems, totalPages, currentPage );
		}
	}

	/**
	 * Sets up the WordPress Redirects tab.
	 */
	function initWpTab() {
		if ( ! $( '#cprmk-wp-redirects' ).length ) {
			return;
		}

		var $tab = $( '#cprmk-wp-redirects' );
		var currentSort = { column: null, direction: 'asc' };
		var wpRedirectsData = [];
		var wpSearchTerm = '';
		var wpCurrentPage = 1;
		var itemsPerPage = parseInt( config.perPage, 10 ) || 25;
		var lastCheckedWP = null;

		loadWPRedirects();

		$( '#cprmk-wp-redirects-list' ).on( 'change', '#cprmk-select-all-wp', function () {
			$( '.cprmk-wp-redirect-checkbox' ).prop( 'checked', $( this ).prop( 'checked' ) );
			lastCheckedWP = null;
		} );

		$( document ).on( 'click', '.cprmk-wp-redirect-checkbox', function ( e ) {
			var $checkboxes = $( '.cprmk-wp-redirect-checkbox:visible' );

			if ( e.shiftKey && lastCheckedWP ) {
				var start = $checkboxes.index( lastCheckedWP );
				var end = $checkboxes.index( this );
				var isChecked = lastCheckedWP.checked;

				$checkboxes.slice( Math.min( start, end ), Math.max( start, end ) + 1 ).prop( 'checked', isChecked );
			}

			lastCheckedWP = this;
		} );

		// Live search over the loaded redirects.
		$tab.on( 'input', '#cprmk-wp-search-input', function () {
			wpSearchTerm = $( this ).val().toLowerCase();
			wpCurrentPage = 1;
			displayWPRedirects();
		} );

		$tab.on( 'click', '#cprmk-wp-search-submit', function () {
			displayWPRedirects();
		} );

		// Native bulk actions (top and bottom).
		$tab.on( 'click', '.cprmk-do-bulk-action', function () {
			var action = $( this ).closest( '.bulkactions' ).find( 'select' ).val();

			if ( 'convert' === action ) {
				bulkConvertSelected();
			} else if ( 'delete' === action ) {
				bulkDeleteWpSelected();
			}
		} );

		$tab.on( 'click', '.tablenav a.page-numbers', function ( e ) {
			e.preventDefault();
			var page = $( this ).data( 'page' );
			if ( page ) {
				wpCurrentPage = page;
				displayWPRedirects();
				$( 'html, body' ).animate( { scrollTop: 0 }, 300 );
			}
		} );

		$tab.on( 'click', '.sortable a', function ( e ) {
			e.preventDefault();
			var $th = $( this ).parent();
			var column = $th.attr( 'id' );

			$( '.sortable' ).removeClass( 'sorted asc desc' );

			if ( currentSort.column === column ) {
				currentSort.direction = 'asc' === currentSort.direction ? 'desc' : 'asc';
			} else {
				currentSort.column = column;
				currentSort.direction = 'asc';
			}

			$th.addClass( 'sorted ' + currentSort.direction );

			wpCurrentPage = 1;
			sortAndDisplayWPRedirects();
		} );

		function sortAndDisplayWPRedirects() {
			if ( ! currentSort.column ) {
				return;
			}
			wpRedirectsData.sort( function ( a, b ) {
				return compareValues( a[ currentSort.column ], b[ currentSort.column ], currentSort.direction );
			} );
			displayWPRedirects();
		}

		$( '#cprmk-refresh-wp-redirects' ).on( 'click', function () {
			showProgressNotice( i18n.refreshingWp );
			loadWPRedirects();
		} );

		/**
		 * Converts or deletes WordPress redirects in a single request.
		 *
		 * @param {string} action   'convert' or 'delete'.
		 * @param {jQuery} $sources Elements carrying data-post-id and data-old-slug.
		 */
		function runWpAction( action, $sources ) {
			var items = [];
			var $rows = $();

			$sources.each( function () {
				items.push( {
					post_id: $( this ).attr( 'data-post-id' ),
					old_slug: $( this ).attr( 'data-old-slug' )
				} );
				$rows = $rows.add( $( this ).closest( 'tr' ) );
			} );

			if ( ! items.length ) {
				return;
			}

			$rows.each( function () {
				setRowBusy( $( this ) );
			} );

			showProgressNotice( 'convert' === action ? i18n.convertingRedirect : i18n.deletingRedirect );

			$.post(
				window.ajaxurl,
				{
					action: 'convert' === action ? 'cprmk_convert_wp_redirect' : 'cprmk_delete_wp_redirect',
					items: JSON.stringify( items ),
					_ajax_nonce: 'convert' === action ? nonces.convert_wp_redirect : nonces.delete_wp_redirect
				},
				function ( response ) {
					if ( response && response.success ) {
						showNotice( response.data.message, 'success' );
					} else {
						showNotice( errorMessage( response ), 'error' );
					}
				}
			)
				.fail( function () {
					showNotice( i18n.ajaxError, 'error' );
				} )
				.always( function () {
					loadWPRedirects();
				} );
		}

		$( document ).on( 'click', '.cprmk-convert-wp-redirect', function ( e ) {
			e.preventDefault();
			if ( isRowBusy( this ) ) {
				return;
			}
			runWpAction( 'convert', $( this ) );
		} );

		$( document ).on( 'click', '.cprmk-delete-wp-redirect', function ( e ) {
			e.preventDefault();
			if ( isRowBusy( this ) ) {
				return;
			}
			if ( window.confirm( i18n.confirmDeleteWp ) ) {
				runWpAction( 'delete', $( this ) );
			}
		} );

		function bulkConvertSelected() {
			var $checked = $( '.cprmk-wp-redirect-checkbox:checked' );
			if ( $checked.length && window.confirm( i18n.confirmBulkConvert ) ) {
				runWpAction( 'convert', $checked );
			}
		}

		function bulkDeleteWpSelected() {
			var $checked = $( '.cprmk-wp-redirect-checkbox:checked' );
			if ( $checked.length && window.confirm( i18n.confirmBulkDeleteWp ) ) {
				runWpAction( 'delete', $checked );
			}
		}

		function loadWPRedirects() {
			$( '#cprmk-wp-redirects-loading' ).show();
			$( '#cprmk-wp-redirects-list' ).hide();
			lastCheckedWP = null;

			$.post(
				window.ajaxurl,
				{
					action: 'cprmk_get_wp_redirects',
					_ajax_nonce: nonces.get_wp_redirects
				},
				function ( response ) {
					clearProgressNotices();
					$( '#cprmk-wp-redirects-loading' ).hide();
					if ( response && response.success ) {
						wpRedirectsData = response.data.redirects;
						displayWPRedirects();
						$( '#cprmk-wp-redirects-list' ).removeAttr( 'hidden' ).show();
					} else {
						$( '#cprmk-wp-redirects-loading' )
							.html( '<div class="notice notice-error inline"><p>' + escapeHtml( i18n.loadErrorWp ) + ' ' + escapeHtml( errorMessage( response ) ) + '</p></div>' )
							.show();
					}
				}
			).fail( function () {
				clearProgressNotices();
				$( '#cprmk-wp-redirects-loading' )
					.html( '<div class="notice notice-error inline"><p>' + escapeHtml( i18n.loadErrorWp ) + ' ' + escapeHtml( i18n.ajaxError ) + '</p></div>' )
					.show();
			} );
		}

		function getVisibleWPRedirects() {
			if ( ! wpSearchTerm ) {
				return wpRedirectsData;
			}

			return wpRedirectsData.filter( function ( redirect ) {
				return -1 !== String( redirect.from ).toLowerCase().indexOf( wpSearchTerm ) ||
					-1 !== String( redirect.old_slug ).toLowerCase().indexOf( wpSearchTerm ) ||
					-1 !== String( redirect.to ).toLowerCase().indexOf( wpSearchTerm ) ||
					-1 !== String( redirect.post_type ).toLowerCase().indexOf( wpSearchTerm );
			} );
		}

		function displayWPRedirects() {
			var visible = getVisibleWPRedirects();
			var totalItems = visible.length;
			var totalPages = Math.max( 1, Math.ceil( totalItems / itemsPerPage ) );

			if ( wpCurrentPage > totalPages ) {
				wpCurrentPage = totalPages;
			}

			var startIndex = ( wpCurrentPage - 1 ) * itemsPerPage;
			var endIndex = Math.min( startIndex + itemsPerPage, totalItems );
			var paginatedRedirects = visible.slice( startIndex, endIndex );

			var html =
				'<table class="wp-list-table widefat fixed striped table-view-list">' +
				'<thead>' +
				'<tr>' +
				'<td id="cb" class="manage-column column-cb check-column">' +
				'<input type="checkbox" id="cprmk-select-all-wp">' +
				'<label for="cprmk-select-all-wp"><span class="screen-reader-text">' + escapeHtml( i18n.selectAll ) + '</span></label>' +
				'</td>' +
				sortableHeader( 'from', i18n.colOldSlug ) +
				sortableHeader( 'to', i18n.colCurrentUrl ) +
				'<th scope="col" id="post_type" class="manage-column column-post_type">' + escapeHtml( i18n.colPostType ) + '</th>' +
				sortableHeader( 'modified', i18n.colModified, 'column-date' ) +
				'</tr>' +
				'</thead>' +
				'<tbody id="cprmk-wp-redirects-tbody">';

			if ( 0 === paginatedRedirects.length ) {
				html += '<tr><td colspan="5">' + escapeHtml( i18n.noWpRedirects ) + '</td></tr>';
			} else {
				$.each( paginatedRedirects, function ( i, redirect ) {
					html +=
						'<tr>' +
						'<th scope="row" class="check-column"><input type="checkbox" class="cprmk-wp-redirect-checkbox" data-post-id="' + escapeHtml( redirect.post_id ) + '" data-old-slug="' + escapeHtml( redirect.old_slug ) + '"></th>' +
						'<td class="column-from">' +
						'<strong><code>' + escapeHtml( redirect.from ) + '</code></strong>' +
						'<div class="row-actions">' +
						'<span class="convert"><a href="#" class="cprmk-convert-wp-redirect" data-post-id="' + escapeHtml( redirect.post_id ) + '" data-old-slug="' + escapeHtml( redirect.old_slug ) + '">' + escapeHtml( i18n.convertToKinsta ) + '</a> | </span>' +
						'<span class="delete"><a href="#" class="cprmk-delete-wp-redirect" data-post-id="' + escapeHtml( redirect.post_id ) + '" data-old-slug="' + escapeHtml( redirect.old_slug ) + '">' + escapeHtml( i18n.delete ) + '</a></span>' +
						'</div>' +
						'</td>' +
						'<td class="column-to"><code>' + escapeHtml( redirect.to ) + '</code></td>' +
						'<td class="column-post_type">' + escapeHtml( redirect.post_type ) + '</td>' +
						'<td class="column-modified column-date">' + escapeHtml( formatDate( redirect.modified ) ) + '</td>' +
						'</tr>';
				} );
			}

			html += '</tbody></table>';
			$( '#cprmk-wp-redirects-list' ).html( html );

			if ( currentSort.column ) {
				$( '#' + currentSort.column ).addClass( 'sorted ' + currentSort.direction );
			}

			renderPaginationInto( $tab, totalItems, totalPages, wpCurrentPage );
		}
	}

	$( function () {
		initPageNotices();
		initSettingsTab();
		initKinstaTab();
		initWpTab();
	} );
} )( jQuery );
