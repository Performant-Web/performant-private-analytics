/**
 * Show more on the Overview top lists (SPEC §8 F3), and Clear all data on Tools (F6). Without this script the buttons stay links and forms.
 */
( function ( wp ) {
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var _n = wp.i18n._n;

	function nameOf( list, row ) {
		var name = row.path !== undefined ? row.path : row.domain;
		if ( name === '(other)' ) {
			return list.dataset.other;
		}
		return name === '(direct)' ? list.dataset.direct : name;
	}

	function addRows( list, rows ) {
		var body = list.querySelector( 'tbody' );
		rows.forEach( function ( row ) {
			var tr = document.createElement( 'tr' );
			var name = document.createElement( 'td' );
			var views = document.createElement( 'td' );
			name.textContent = nameOf( list, row );
			views.textContent = Number( row.views ).toLocaleString( document.documentElement.lang || undefined );
			tr.appendChild( name );
			tr.appendChild( views );
			body.appendChild( tr );
		} );
	}

	function setup( list ) {
		var link = list.querySelector( '.perfanalytics-more' );
		if ( ! link ) {
			return;
		}
		var button = document.createElement( 'button' );
		var label = link.textContent;
		var error = list.querySelector( '.perfanalytics-more-error' );
		button.type = 'button';
		button.className = 'button perfanalytics-more';
		button.textContent = label;
		link.replaceWith( button );

		button.addEventListener( 'click', function () {
			var next = parseInt( list.dataset.page, 10 ) + 1;
			var query = new URLSearchParams( {
				section: list.dataset.section,
				range: list.dataset.range,
				page: String( next ),
				per_page: list.dataset.perPage,
			} );
			if ( list.dataset.range === 'custom' ) {
				query.set( 'from', list.dataset.from );
				query.set( 'to', list.dataset.to );
			}
			error.hidden = true;
			button.disabled = true;
			button.setAttribute( 'aria-busy', 'true' );
			button.textContent = __( 'Loading…', 'performant-private-analytics' );
			apiFetch( { path: '/performant-private-analytics/v1/report?' + query.toString() } )
				.then( function ( data ) {
					addRows( list, data.rows );
					list.dataset.page = String( next );
					wp.a11y.speak( sprintf( _n( '%d more row loaded', '%d more rows loaded', data.rows.length, 'performant-private-analytics' ), data.rows.length ) );
					if ( ! data.more ) {
						button.remove();
						return;
					}
					button.disabled = false;
					button.removeAttribute( 'aria-busy' );
					button.textContent = label;
				} )
				.catch( function () {
					error.hidden = false;
					button.disabled = false;
					button.removeAttribute( 'aria-busy' );
					button.textContent = label;
				} );
		} );
	}

	// Clear all data (SPEC §8 F6): confirm, then POST /clear. Without this script the form opens a confirmation page.
	function setupClear( form ) {
		var notice = document.querySelector( '.perfanalytics-clear-notice' );
		var button = form.querySelector( 'button' );
		function show( ok, text ) {
			notice.className = 'notice inline perfanalytics-clear-notice ' + ( ok ? 'notice-success' : 'notice-error' );
			notice.querySelector( 'p' ).textContent = text;
			notice.hidden = false;
			wp.a11y.speak( text );
		}
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( form.dataset.confirm ) ) {
				return;
			}
			button.disabled = true;
			apiFetch( { path: '/performant-private-analytics/v1/clear', method: 'POST' } )
				.then( function () {
					show( true, form.dataset.done );
				} )
				.catch( function ( error ) {
					show( false, ( error && error.message ) || __( 'The data could not be deleted.', 'performant-private-analytics' ) );
				} )
				.finally( function () {
					button.disabled = false;
				} );
		} );
	}

	// Copy diagnostics: the button appears only with JavaScript and a clipboard; the textarea works without.
	function setupCopy( button ) {
		var area = document.getElementById( button.dataset.target );
		if ( ! area || ! navigator.clipboard ) {
			return;
		}
		button.hidden = false;
		button.addEventListener( 'click', function () {
			navigator.clipboard.writeText( area.value ).then( function () {
				wp.a11y.speak( button.dataset.done );
			}, function () {
				area.focus();
				area.select();
			} );
		} );
	}

	document.querySelectorAll( '.perfanalytics-list' ).forEach( setup );
	document.querySelectorAll( 'form.perfanalytics-clear' ).forEach( setupClear );
	document.querySelectorAll( '.perfanalytics-copy' ).forEach( setupCopy );
}( window.wp ) );
