/* ==========================================================================
   Conflicts and availability, said while a booking is made (Karl, 1.226.0:
   "Availability conflicts should be disclosed immediately and we must be
   able to override per appointment").

   bftdAvail( box, read, cfg ) watches one booking. read() returns what the
   booking is ({ student_id, tutor, date, time, minutes, repeat, until }) or
   null when it is not complete yet. run() asks the server
   (bftd_availability) a moment after the last change and draws the answer
   in box: each conflict on its own line, and Book anyway for this booking
   when the conflicts are GoHighLevel's. A clash with another of the
   portal's own sessions cannot be overridden, so it has no tick box.
   cfg: { ajax, nonce, name } where name (a string or a function) is the
   form field the tick box posts as, when it is part of a form.
   ========================================================================== */
( function () {
	'use strict';

	function esc( s ) {
		return String( null == s ? '' : s ).replace( /[&<>"]/g, function ( c ) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ c ]; } );
	}

	window.bftdAvail = function ( box, read, cfg ) {
		var timer = null, seq = 0;
		box.classList.add( 'bftd-avail' );
		box.setAttribute( 'aria-live', 'polite' );
		box.hidden = true;

		function name() { return 'function' === typeof cfg.name ? cfg.name() : ( cfg.name || '' ); }

		function draw( d ) {
			if ( ! d ) { box.innerHTML = ''; box.hidden = true; box.classList.remove( 'is-warn' ); return; }
			var h = '';
			var list = d.conflicts || [];
			if ( list.length ) {
				h += '<p class="bftd-avail-h"><strong>' + ( d.hard ? 'This cannot be booked:' : 'Conflicts in GoHighLevel:' ) + '</strong></p><ul class="bftd-avail-list">';
				list.forEach( function ( c ) {
					h += '<li class="is-' + esc( c.kind ) + '"><span class="bftd-avail-when">' + esc( c.when ) + '</span> ' + esc( c.label ) + '</li>';
				} );
				h += '</ul>';
				if ( ! d.hard ) {
					var n = name();
					h += '<label class="bftd-avail-ok"><input type="checkbox" class="bftd-avail-override" value="1"' + ( n ? ' name="' + esc( n ) + '"' : '' ) + '> Book anyway, for this booking</label>';
				}
			} else if ( d.checked ) {
				h += '<p class="bftd-avail-clear">Free in GoHighLevel.</p>';
			}
			if ( d.note ) h += '<p class="description">' + esc( d.note ) + '</p>';
			box.innerHTML = h;
			box.hidden = '' === h;
			box.classList.toggle( 'is-warn', list.length > 0 );
		}

		function run() {
			clearTimeout( timer );
			timer = setTimeout( function () {
				var q = read();
				if ( ! q ) { draw( null ); return; }
				var my = ++seq;
				var fd = new FormData();
				fd.append( 'action', 'bftd_availability' );
				fd.append( 'nonce', cfg.nonce );
				Object.keys( q ).forEach( function ( k ) { fd.append( k, null == q[ k ] ? '' : q[ k ] ); } );
				box.hidden = false;
				box.classList.remove( 'is-warn' );
				box.innerHTML = '<p class="description">Checking availability&hellip;</p>';
				fetch( cfg.ajax, { method: 'POST', body: fd, credentials: 'same-origin' } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( my !== seq ) return;
						draw( res && res.success ? res.data : { conflicts: [], note: 'Availability could not be checked just now.' } );
					} )
					.catch( function () { if ( my === seq ) draw( { conflicts: [], note: 'Availability could not be checked just now.' } ); } );
			}, 400 );
		}

		return {
			run: run,
			clear: function () { clearTimeout( timer ); seq++; draw( null ); },
			override: function () { var c = box.querySelector( '.bftd-avail-override' ); return !! ( c && c.checked ); },
			rename: function () { var c = box.querySelector( '.bftd-avail-override' ); if ( c ) c.name = name(); }
		};
	};
}() );
