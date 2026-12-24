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

	const SOURCES = {
		keyword: __( 'Keyword', domain ),
		seo: __( 'SEO keyword', domain ),
		title: __( 'Title', domain ),
		heading: __( 'Heading', domain ),
	};
	const ROUTE = '/performant-linking/v1/';

	// A block's content as a string of HTML: a rich-text value converts, a string stays (SPEC §15.5).
	function html( content ) {
		if ( content && typeof content.toHTMLString === 'function' ) {
			return content.toHTMLString();
		}
		return String( content || '' );
	}

	// Paragraphs and list items in document order, inner blocks included, 1,000 at most.
	function collect( blocks, out ) {
		for ( const block of blocks ) {
			if ( block.name === 'core/paragraph' || block.name === 'core/list-item' ) {
				out.push( { id: block.clientId, content: html( block.attributes.content ) } );
			}
			collect( block.innerBlocks || [], out );
		}
		return out;
	}

	function Suggestions() {
		const { useEffect } = wp.element;
		const { Button, Spinner } = wp.components;
		const [ result, setResult ] = useState( null );
		const [ failure, setFailure ] = useState( null );
		// Copy-only: the classic editor, or a post the plugin must not edit. Nothing is sent until asked.
		const copyOnly = data.editor === 'classic' || data.canEdit === false;
		const [ loading, setLoading ] = useState( ! copyOnly );
		const [ copied, setCopied ] = useState( {} );
		const [ manual, setManual ] = useState( '' );
		const [ changed, setChanged ] = useState( false );
		const [ building, setBuilding ] = useState( false );
		const sent = useRef( {} );

		function load() {
			let request = { path: ROUTE + 'suggestions?post_id=' + data.postId };
			if ( ! copyOnly ) {
				const found = collect( wp.data.select( 'core/block-editor' ).getBlocks(), [] );
				const blocks = found.slice( 0, 1000 );
				sent.current = {};
				blocks.forEach( ( b ) => ( sent.current[ b.id ] = b.content ) );
				request = {
					path: ROUTE + 'suggestions',
					method: 'POST',
					data: { post_id: data.postId, blocks, more: found.length > blocks.length },
				};
			}
			setLoading( true );
			setChanged( false );
			setCopied( {} );
			setManual( '' );
			return wp.apiFetch( request ).then(
				( r ) => {
					setFailure( null );
					setBuilding( false );
					setResult( r );
					setLoading( false );
				},
				( f ) => {
					setResult( null );
					setFailure( f || {} );
					setBuilding( !! ( f && f.data && f.data.building ) );
					setLoading( false );
				}
			);
		}

		// The slot may mount the sidebar content twice in a row; the first mount's request is cancelled.
		useEffect( () => {
			if ( copyOnly ) {
				return undefined;
			}
			const timer = setTimeout( load, 50 );
			return () => clearTimeout( timer );
		}, [] );

		function insert( item ) {
			const block = wp.data.select( 'core/block-editor' ).getBlock( item.block_id );
			if ( ! block || html( block.attributes.content ) !== sent.current[ item.block_id ] ) {
				setChanged( true );
				return;
			}
			wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( item.block_id, { content: item.html } );
			load();
		}

		function copy( item ) {
			const done = () => setCopied( ( old ) => ( { ...old, [ item.target_id + ':' + item.block_id ]: true } ) );
			const refused = () => setManual( item.url );
			if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
				refused();
				return;
			}
			navigator.clipboard.writeText( item.url ).then( done, refused );
		}

		function dismiss( item ) {
			wp.apiFetch( {
				path: ROUTE + 'dismiss',
				method: 'POST',
				data: { source_id: data.postId, target_id: item.target_id },
			} ).then( ( r ) =>
				setResult( ( old ) => ( {
					...old,
					dismissed: r.dismissed,
					suggestions: old.suggestions.filter( ( s ) => s.target_id !== item.target_id ),
				} ) )
			);
		}

		function restore() {
			wp.apiFetch( { path: ROUTE + 'dismiss', method: 'DELETE', data: { source_id: data.postId } } ).then( load );
		}

		function build() {
			wp.apiFetch( { path: ROUTE + 'index', method: 'POST' } ).then( () => setBuilding( true ), ( f ) => setFailure( f || {} ) );
		}

		const line = ( text ) => el( 'p', { className: 'perflinking-note', role: 'status' }, text );
		if ( loading && ! result ) {
			return line( __( 'Looking for links…', domain ) );
		}
		if ( copyOnly && ! result && ! failure ) {
			return el( Button, { variant: 'secondary', onClick: load }, __( 'Find link suggestions', domain ) );
		}
		if ( building ) {
			return line( __( 'The index is being built. Suggestions appear in a few minutes.', domain ) );
		}
		if ( failure && failure.code === 'perflinking_no_index' ) {
			return el(
				Fragment,
				null,
				line( __( "The link index hasn't been built yet.", domain ) ),
				data.canManage
					? el( Button, { variant: 'secondary', onClick: build }, __( 'Build index', domain ) )
					: line( __( 'Ask an administrator to build it under Tools → Internal Linking.', domain ) )
			);
		}
		if ( failure ) {
			return el(
				Fragment,
				null,
				el(
					'p',
					{ className: 'perflinking-error', role: 'alert' },
					/* translators: %s: the reason the suggestions failed */
					__( 'Suggestions could not be loaded: %s.', domain ).replace( '%s', failure.message || '' )
				),
				el( Button, { variant: 'secondary', onClick: load }, __( 'Retry', domain ) )
			);
		}

		const list = result.suggestions || [];
		let message = '';
		if ( result.state === 'left_out' ) {
			message = __( 'This post is left out of link suggestions.', domain );
		} else if ( result.state === 'at_limit' ) {
			/* translators: 1: links in the post, 2: the limit */
			message = __( 'This post already has %1$s internal links. The limit is %2$s.', domain )
				.replace( '%1$s', result.links )
				.replace( '%2$s', result.limit );
		} else if ( ! list.length ) {
			message = __( 'No suggestions for this post. Add keywords to the posts you want linked, and they are offered wherever those words appear.', domain );
		}
		const counts = Number.isInteger( result.in_links ) && Number.isInteger( result.out_internal )
			? __( 'Links to this post: %1$s. Links from this post: %2$s.', domain )
				.replace( '%1$s', result.in_links )
				.replace( '%2$s', result.out_internal )
			: '';
		const running = result.index && result.index.running;
		return el(
			'div',
			{ className: 'perflinking-suggestions' },
			counts ? el( 'p', { className: 'perflinking-counts' }, counts ) : null,
			running
				? line(
					__( 'The index is being built (%1$s of %2$s). Suggestions may be incomplete.', domain )
						.replace( '%1$s', result.index.progress.done )
						.replace( '%2$s', result.index.progress.total )
				)
				: null,
			result.partial ? line( __( 'Only the first part of this post was read.', domain ) ) : null,
			changed ? line( __( 'That text has changed. Refresh to see current suggestions.', domain ) ) : null,
			message ? line( message ) : null,
			el(
				'ul',
				{ className: 'perflinking-list' },
				list.map( ( item ) =>
					el(
						'li',
						{ key: item.target_id + ':' + item.block_id },
						el( 'strong', { className: 'perflinking-title' }, item.title ),
						el( 'div', { className: 'perflinking-meta' }, ( SOURCES[ item.source ] || item.source ) + ' · ' + item.in_links ),
						el( 'div', { className: 'perflinking-context' }, item.before, el( 'strong', null, item.anchor ), item.after ),
						el(
							'div',
							{ className: 'perflinking-actions' },
							item.html
								? el( Button, { variant: 'primary', size: 'small', onClick: () => insert( item ) }, __( 'Insert link', domain ) )
								: el(
									Button,
									{ variant: 'primary', size: 'small', onClick: () => copy( item ) },
									copied[ item.target_id + ':' + item.block_id ] ? __( 'Copied', domain ) : __( 'Copy link', domain )
								),
							el( Button, { variant: 'tertiary', size: 'small', onClick: () => dismiss( item ) }, __( 'Dismiss', domain ) )
						)
					)
				)
			),
			manual
				? el( 'input', {
					type: 'text',
					readOnly: true,
					className: 'perflinking-url',
					value: manual,
					'aria-label': __( 'Link to copy', domain ),
					ref: ( node ) => node && node.select(),
				} )
				: null,
			el(
				'div',
				{ className: 'perflinking-actions' },
				el( Button, { variant: 'secondary', onClick: load, isBusy: loading }, __( 'Refresh', domain ) ),
				result.dismissed > 0
					? el(
						Button,
						{ variant: 'link', onClick: restore },
						__( 'Restore dismissed (%s)', domain ).replace( '%s', result.dismissed )
					)
					: null
			)
		);
	}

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
