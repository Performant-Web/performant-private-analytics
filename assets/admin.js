/**
 * Show more on the Overview top lists (SPEC §8 F3). Without this script the buttons stay links.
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

	document.querySelectorAll( '.perfanalytics-list' ).forEach( setup );
}( window.wp ) );
