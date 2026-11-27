/**
 * The Kothok admin page: the post pickers. "Hide on pages" on the Messenger
 * tab, and "Leave out pages" on the Knowledge tab (Kothok_Admin::picker()).
 *
 * Searches the site's own pages, posts and products through core's REST
 * search route (/wp/v2/search), signed in as the administrator: wp-api-fetch
 * adds core's REST nonce. Each choice is a chip with a hidden input, named by
 * the picker's data-name; the server checks the form's own nonce and
 * capability on save, as for every other field.
 *
 * Without this script, the chips stay read-only and the IDs field in the
 * noscript block carries the list instead.
 *
 * @package Kothok
 */
( function () {
	'use strict';

	if ( ! window.wp || ! wp.apiFetch ) {
		return;
	}
	document.querySelectorAll( '.kothok-picker' ).forEach( setup );

	function setup( picker ) {
		var __ = wp.i18n.__;
		var sprintf = wp.i18n.sprintf;
		var decode = wp.htmlEntities.decodeEntities;
		var chips = picker.querySelector( '.kothok-chips' );
		var search = picker.querySelector( '.kothok-picker-search' );
		var input = picker.querySelector( 'input[type="search"]' );
		var list = picker.querySelector( '.kothok-results' );
		var empty = picker.parentNode.querySelector( '.kothok-picker-empty' );
		var fieldName = picker.getAttribute( 'data-name' ) || 'hide_pages[]';
		var subtype = picker.getAttribute( 'data-subtype' ) || 'any';
		/* translators: %s: page title */
		var removeLabel = picker.getAttribute( 'data-remove' ) || __( 'Show on %s again', 'kothok' );
		var types = {};
		try {
			types = JSON.parse( picker.getAttribute( 'data-types' ) ) || {};
		} catch ( e ) {}

		var results = [];
		var active = -1;
		var timer = 0;
		var request = 0;

		// The chips' inputs were sent disabled, for the no-script case.
		chips.querySelectorAll( 'input' ).forEach( function ( hidden ) {
			hidden.disabled = false;
		} );
		search.hidden = false;
		picker.classList.add( 'is-ready' );

		function chosen() {
			return Array.prototype.map.call( chips.querySelectorAll( 'input' ), function ( hidden ) {
				return parseInt( hidden.value, 10 );
			} );
		}

		function syncEmpty() {
			if ( empty ) {
				empty.hidden = chips.children.length > 0;
			}
		}

		function addChip( id, title, kind ) {
			var item = document.createElement( 'li' );
			var hidden = document.createElement( 'input' );
			var name = document.createElement( 'span' );
			var type = document.createElement( 'small' );
			var remove = document.createElement( 'button' );
			item.className = 'kothok-chip';
			hidden.type = 'hidden';
			hidden.name = fieldName;
			hidden.value = String( id );
			name.textContent = title;
			type.textContent = kind;
			remove.type = 'button';
			remove.className = 'kothok-chip-remove';
			remove.setAttribute( 'aria-label', sprintf( removeLabel, title ) );
			remove.textContent = '×';
			item.append( hidden, name, type, remove );
			chips.appendChild( item );
			syncEmpty();
		}

		function close() {
			list.hidden = true;
			list.textContent = '';
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
			results = [];
			active = -1;
		}

		function highlight( index ) {
			var options = list.querySelectorAll( '[role="option"]' );
			if ( ! options.length ) {
				return;
			}
			active = ( index + options.length ) % options.length;
			options.forEach( function ( option, i ) {
				option.setAttribute( 'aria-selected', i === active ? 'true' : 'false' );
			} );
			input.setAttribute( 'aria-activedescendant', options[ active ].id );
			options[ active ].scrollIntoView( { block: 'nearest' } );
		}

		function choose( index ) {
			var result = results[ index ];
			if ( ! result ) {
				return;
			}
			addChip( result.id, result.title, result.kind );
			input.value = '';
			close();
			input.focus();
		}

		function message( text ) {
			var item = document.createElement( 'li' );
			item.className = 'kothok-results-note';
			item.textContent = text;
			list.textContent = '';
			list.appendChild( item );
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
		}

		function render() {
			list.textContent = '';
			if ( ! results.length ) {
				message( __( 'Nothing found.', 'kothok' ) );
				return;
			}
			results.forEach( function ( result, i ) {
				var option = document.createElement( 'li' );
				var name = document.createElement( 'span' );
				var type = document.createElement( 'small' );
				option.id = list.id + '-option-' + i;
				option.setAttribute( 'role', 'option' );
				option.setAttribute( 'aria-selected', 'false' );
				name.textContent = result.title;
				type.textContent = result.kind;
				option.append( name, type );
				// mousedown, not click: the input's blur would close the list first.
				option.addEventListener( 'mousedown', function ( event ) {
					event.preventDefault();
					choose( i );
				} );
				list.appendChild( option );
			} );
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			active = -1;
		}

		function find( term ) {
			var mine = ++request;
			wp.apiFetch( {
				path: '/wp/v2/search?' + new URLSearchParams( {
					search: term,
					type: 'post',
					subtype: subtype,
					per_page: '10',
					_fields: 'id,title,subtype',
				} ).toString(),
			} ).then( function ( found ) {
				if ( mine !== request ) {
					return; // A newer search is under way.
				}
				var taken = chosen();
				results = ( found || [] ).filter( function ( result ) {
					return taken.indexOf( result.id ) === -1;
				} ).map( function ( result ) {
					var title = decode( String( result.title || '' ) );
					return {
						id: result.id,
						/* translators: %d: post ID */
						title: title || sprintf( __( '#%d', 'kothok' ), result.id ),
						kind: types[ result.subtype ] || result.subtype,
					};
				} );
				render();
			} ).catch( function () {
				if ( mine === request ) {
					message( __( 'Search is not available right now. Try again in a moment.', 'kothok' ) );
				}
			} );
		}

		input.addEventListener( 'input', function () {
			var term = input.value.trim();
			clearTimeout( timer );
			if ( term.length < 2 ) {
				request++;
				close();
				return;
			}
			timer = setTimeout( function () {
				find( term );
			}, 250 );
		} );

		input.addEventListener( 'keydown', function ( event ) {
			if ( 'ArrowDown' === event.key && ! list.hidden ) {
				event.preventDefault();
				highlight( active + 1 );
			} else if ( 'ArrowUp' === event.key && ! list.hidden ) {
				event.preventDefault();
				highlight( active - 1 );
			} else if ( 'Enter' === event.key ) {
				// Never submit the whole form from the search box.
				event.preventDefault();
				if ( active > -1 ) {
					choose( active );
				} else if ( 1 === results.length ) {
					choose( 0 );
				}
			} else if ( 'Escape' === event.key ) {
				close();
			}
		} );

		input.addEventListener( 'blur', close );

		chips.addEventListener( 'click', function ( event ) {
			var remove = event.target.closest( '.kothok-chip-remove' );
			if ( ! remove ) {
				return;
			}
			remove.closest( '.kothok-chip' ).remove();
			syncEmpty();
			input.focus();
		} );
	}
}() );

/**
 * Live sync progress on the Kothok page.
 *
 * While pages or products wait (a .kothok-live line has data-busy), the page
 * runs the due Kothok jobs through POST /kothok/v1/run and reads the counts
 * from GET /kothok/v1/progress. So "Send all pages again" completes while the
 * merchant watches, also on a site without WP-Cron. Both routes go through
 * core's api-fetch, which adds the REST nonce: the merchant is signed in.
 *
 * When the work is done, the line says so and offers a link that loads the
 * page again, for the final counts and any page that Kothok did not add. The
 * page does not load again by itself: the merchant can be busy on it.
 */
( function () {
	'use strict';

	var lines = document.querySelectorAll( '.kothok-live' );
	var live = window.kothokLive;
	if ( ! lines.length || ! live || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var __ = wp.i18n.__;
	var busy = false;
	lines.forEach( function ( line ) {
		busy = busy || line.hasAttribute( 'data-busy' );
	} );
	if ( ! busy ) {
		return;
	}

	var rounds = 0;
	function show( progress ) {
		lines.forEach( function ( line ) {
			var kind = progress[ line.getAttribute( 'data-kind' ) ];
			if ( ! kind ) {
				return;
			}
			line.querySelector( '.kothok-live-text' ).textContent = kind.line;
			if ( kind.busy ) {
				line.setAttribute( 'data-busy', '1' );
			} else {
				line.removeAttribute( 'data-busy' );
			}
		} );
	}

	// One "Show details" link, after the first line.
	function done() {
		if ( document.querySelector( '.kothok-live-done' ) ) {
			return;
		}
		var link = document.createElement( 'a' );
		link.className = 'kothok-live-done';
		link.href = window.location.href.replace( /([?&])syncing=1(&|$)/, '$1' );
		link.textContent = __( 'Show details', 'kothok' );
		lines[ 0 ].appendChild( document.createTextNode( ' ' ) );
		lines[ 0 ].appendChild( link );
	}

	function tick() {
		rounds++;
		wp.apiFetch( { path: live.run, method: 'POST' } )
			.catch( function () {} )
			.then( function () {
				return wp.apiFetch( { path: live.progress } );
			} )
			.then( function ( progress ) {
				show( progress );
				if ( ! progress.busy ) {
					done();
					return;
				}
				// Stop after about an hour of an open page; the background jobs go on.
				if ( rounds < 600 ) {
					var wait = null === progress.next ? 5 : Math.min( 30, Math.max( 3, progress.next ) );
					window.setTimeout( tick, wait * 1000 );
				}
			} )
			.catch( function () {
				// Offline for a moment, or signed out: try again later, slowly.
				if ( rounds < 600 ) {
					window.setTimeout( tick, 30000 );
				}
			} );
	}
	window.setTimeout( tick, 1500 );
}() );
