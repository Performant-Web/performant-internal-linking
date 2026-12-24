( function ( wp ) {
	const { createElement: el, Fragment } = wp.element;
	const { __ } = wp.i18n;
	const title = __( 'Internal Linking', 'performant-internal-linking' );

	const { useState, useRef } = wp.element;
	const { FormTokenField, CheckboxControl } = wp.components;
	const domain = 'performant-internal-linking';
	const data = window.perflinkingPanel || {};

	// A token is checked before it is added, in the route's order (SPEC §8 F2).
	function refusal( tokens ) {
		if ( tokens.length > 10 ) {
			return __( '10 keywords at most', domain );
		}
		if ( tokens.some( ( t ) => t.length > 80 ) ) {
			return __( '80 characters at most', domain );
		}
		if ( tokens.some( ( t ) => t.split( /\s+/ ).length > 6 ) ) {
			return __( 'Use 1 to 6 words', domain );
		}
		return '';
	}

	function Panel() {
		const [ keywords, setKeywords ] = useState( data.keywords || [] );
		const [ leftOut, setLeftOut ] = useState( !! data.leftOut );
		const [ note, setNote ] = useState( '' );
		const [ error, setError ] = useState( '' );
		const stored = useRef( { keywords: data.keywords || [], leftOut: !! data.leftOut } );

		// One request per change, carrying only the changed control.
		function save( field, value, revert ) {
			wp.apiFetch( {
				path: '/performant-linking/v1/post-settings',
				method: 'POST',
				data: { post_id: data.postId, [ field ]: value },
			} ).then(
				( result ) => {
					stored.current = { keywords: result.keywords, leftOut: !! result.left_out };
					// The route trims and drops repeats (SPEC §8 F2): show what was stored, not what was typed.
					if ( field === 'keywords' ) {
						setKeywords( result.keywords );
					}
					setNote( __( 'Saved. Changes apply within a few minutes.', domain ) );
				},
				( failure ) => {
					revert( stored.current );
					setNote(
						/* translators: %s: the reason the save failed */
						__( 'Could not save: %s.', domain ).replace( '%s', ( failure && failure.message ) || '' )
					);
				}
			);
		}

		function changeKeywords( next ) {
			const tokens = next.map( ( t ) => ( typeof t === 'string' ? t : t.value ).trim() );
			const refused = refusal( tokens );
			setNote( '' );
			setError( refused );
			if ( refused ) {
				return;
			}
			setKeywords( tokens );
			save( 'keywords', tokens, ( old ) => setKeywords( old.keywords ) );
		}

		function changeLeftOut( checked ) {
			setNote( '' );
			setError( '' );
			setLeftOut( checked );
			save( 'left_out', checked, ( old ) => setLeftOut( old.leftOut ) );
		}

		return el(
			'div',
			{ className: 'perflinking-panel' },
			el( FormTokenField, {
				label: __( 'Keywords', domain ),
				value: keywords,
				onChange: changeKeywords,
				__nextHasNoMarginBottom: true,
			} ),
			el(
				'p',
				{ className: 'description' },
				__( "Words people use for this post. Other posts that contain them are offered a link here. Very common words such as 'the' or 'about' are ignored.", domain )
			),
			error ? el( 'p', { className: 'perflinking-error', role: 'alert' }, error ) : null,
			el( CheckboxControl, {
				label: __( 'Leave this post out of link suggestions', domain ),
				checked: leftOut,
				onChange: changeLeftOut,
				__nextHasNoMarginBottom: true,
			} ),
			note ? el( 'p', { className: 'perflinking-note', role: 'status' }, note ) : null
		);
	}

	const Suggestions = window.perflinkingSuggestions;

	const classic = document.querySelector( '[data-perflinking-panel]' );
	if ( classic ) {
		wp.element.render( el( Fragment, null, el( Panel ), el( Suggestions ) ), classic );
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
				el( PluginSidebar, { name: 'performant-internal-linking', title: title, icon: 'admin-links' }, el( Panel ), el( Suggestions ) )
			);
		},
	} );
} )( window.wp );
