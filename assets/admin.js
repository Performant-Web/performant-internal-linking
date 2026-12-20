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
}( window.wp ) );
