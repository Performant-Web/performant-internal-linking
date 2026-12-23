( function ( wp ) {
	const { apiFetch } = wp;
	const { __, sprintf } = wp.i18n;
	const root = document.querySelector( '[data-perflinking-actions]' );
	if ( ! root ) {
		return;
	}
	const base = '/performant-linking/v1';
	const build = root.querySelector( '[data-perflinking-build]' );
	const cancel = root.querySelector( '[data-perflinking-cancel]' );
	const progress = root.querySelector( '[data-perflinking-progress]' );
	const notice = document.querySelector( '[data-perflinking-notice]' );
	let timer = null;

	function fail( error ) {
		notice.textContent = ( error && error.message ) || __( 'The request failed.', 'performant-internal-linking' );
		notice.hidden = false;
	}

	function show( status ) {
		const done = status.index.progress.done;
		const total = status.index.progress.total;
		build.hidden = true;
		cancel.hidden = false;
		progress.hidden = false;
		progress.textContent = total
			? /* translators: 1: posts read, 2: total posts. */ sprintf( __( 'The index is being built (%1$d of %2$d).', 'performant-internal-linking' ), done, total )
			: __( 'The index is being built.', 'performant-internal-linking' );
	}

	function poll() {
		apiFetch( { path: base + '/status' } ).then( function ( status ) {
			if ( status.index.running ) {
				show( status );
				timer = window.setTimeout( poll, 2000 );
			} else {
				window.location.reload();
			}
		}, fail );
	}

	build.addEventListener( 'click', function () {
		notice.hidden = true;
		build.disabled = true;
		apiFetch( { path: base + '/index', method: 'POST' } ).then( poll, function ( error ) {
			build.disabled = false;
			fail( error );
		} );
	} );

	cancel.addEventListener( 'click', function () {
		cancel.disabled = true;
		window.clearTimeout( timer );
		apiFetch( { path: base + '/jobs/cancel', method: 'POST' } ).then( poll, function ( error ) {
			cancel.disabled = false;
			fail( error );
		} );
	} );

	if ( root.hasAttribute( 'data-perflinking-running' ) ) {
		poll();
	}

	// Settings tab and the Keep data box (SPEC §8 F6). Controls are rendered disabled until this runs.
	document.querySelectorAll( '[data-perflinking-settings] [disabled], [data-perflinking-keep]' ).forEach( function ( el ) {
		el.disabled = false;
	} );

	const keep = document.querySelector( '[data-perflinking-keep]' );
	const keepStatus = document.querySelector( '[data-perflinking-keep-status]' );
	if ( keep ) {
		keep.addEventListener( 'change', function () {
			const wanted = keep.checked;
			keepStatus.textContent = '';
			apiFetch( { path: base + '/settings', method: 'POST', data: { keep_data: wanted } } ).then( function () {
				keepStatus.textContent = __( 'Saved.', 'performant-internal-linking' );
			}, function ( error ) {
				keep.checked = ! wanted;
				keepStatus.textContent = ( error && error.message ) || __( 'The request failed.', 'performant-internal-linking' );
			} );
		} );
	}

	const form = document.querySelector( '[data-perflinking-settings]' );
	if ( form ) {
		// The server names the wrong field (SPEC F6); the browser's own bubble would hide that message.
		form.noValidate = true;
		const message = form.querySelector( '[data-perflinking-settings-notice]' );
		const fields = function ( name ) {
			return Array.prototype.slice.call( form.querySelectorAll( '[data-perflinking-field="' + name + '"]' ) );
		};
		let stored = fields( 'excluded_types' ).filter( function ( box ) {
			return ! box.checked;
		} ).map( function ( box ) {
			return box.value;
		} ).sort().join();
		const say = function ( text, ok ) {
			message.className = ok ? 'notice notice-success inline' : 'notice notice-error inline';
			message.setAttribute( 'role', ok ? 'status' : 'alert' );
			message.innerHTML = '';
			const p = document.createElement( 'p' );
			p.textContent = text;
			message.appendChild( p );
			message.hidden = false;
		};
		const fill = function ( saved ) {
			fields( 'excluded_types' ).forEach( function ( box ) {
				box.checked = saved.excluded_types.indexOf( box.value ) === -1;
			} );
			fields( 'link_limit' )[ 0 ].value = saved.link_limit;
			fields( 'ignored' )[ 0 ].value = saved.ignored.join( '\n' );
		};
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			fields( 'link_limit' ).concat( fields( 'ignored' ) ).forEach( function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
			const data = {
				excluded_types: fields( 'excluded_types' ).filter( function ( box ) {
					return ! box.checked;
				} ).map( function ( box ) {
					return box.value;
				} ),
				link_limit: parseInt( fields( 'link_limit' )[ 0 ].value, 10 ),
				ignored: fields( 'ignored' )[ 0 ].value.split( '\n' ),
			};
			if ( isNaN( data.link_limit ) ) {
				data.link_limit = fields( 'link_limit' )[ 0 ].value;
			}
			apiFetch( { path: base + '/settings', method: 'POST', data } ).then( function ( saved ) {
				fill( saved );
				const changed = saved.excluded_types.join() !== stored;
				stored = saved.excluded_types.join();
				say( __( 'Settings saved.', 'performant-internal-linking' ), true );
				if ( changed && root.hasAttribute( 'data-perflinking-built' ) ) {
					window.setTimeout( function () {
						window.location.reload();
					}, 800 );
				}
			}, function ( error ) {
				say( ( error && error.data && error.data.phrase ? '“' + error.data.phrase + '”: ' : '' ) + ( ( error && error.message ) || __( 'The request failed.', 'performant-internal-linking' ) ), false );
				const field = error && error.data && error.data.field;
				const target = field && fields( field )[ 0 ];
				if ( target ) {
					target.setAttribute( 'aria-invalid', 'true' );
					target.focus();
				}
			} );
		} );
	}
}( window.wp ) );
