( function ( wp ) {
	const { createElement: el, Fragment } = wp.element;
	const { __ } = wp.i18n;
	const title = __( 'Internal Linking', 'performant-internal-linking' );

	// The shell: the controls and the suggestions arrive in later changes.
	function Panel() {
		return el( 'div', { className: 'perflinking-panel' } );
	}

	const classic = document.querySelector( '[data-perflinking-panel]' );
	if ( classic ) {
		wp.element.render( el( Panel ), classic );
		return;
	}

	if ( ! wp.plugins || ! wp.editor || ! wp.editor.PluginSidebar ) {
		return;
	}
	const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor;
	wp.plugins.registerPlugin( 'performant-internal-linking', {
		icon: 'admin-links',
		render: function () {
			return el(
				Fragment,
				null,
				el( PluginSidebarMoreMenuItem, { target: 'performant-internal-linking' }, title ),
				el( PluginSidebar, { name: 'performant-internal-linking', title: title, icon: 'admin-links' }, el( Panel ) )
			);
		},
	} );
} )( window.wp );
