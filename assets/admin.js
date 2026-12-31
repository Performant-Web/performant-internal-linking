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

	// The target's page (SPEC §8 F5): search, progress and the line actions.
	const page = document.querySelector( '[data-perflinking-target]' );
	if ( page ) {
		const targetId = parseInt( page.getAttribute( 'data-perflinking-target' ), 10 );
		const tNotice = page.querySelector( '[data-perflinking-target-notice]' );
		const say = function ( box, text ) {
			box.textContent = text;
			box.hidden = false;
		};
		const message = function ( error ) {
			return ( error && error.message ) || __( 'The request failed.', 'performant-internal-linking' );
		};
		let scanTimer = null;
		const scanPoll = function () {
			apiFetch( { path: base + '/status' } ).then( function ( status ) {
				if ( status.scan.running && status.scan.target_id === targetId ) {
					const out = page.querySelector( '[data-perflinking-scan-progress]' );
					if ( out ) {
						// Until the search has counted its posts, a total of 0 would read as "nothing to search".
						out.textContent = status.scan.progress.total
							? sprintf( /* translators: 1: posts read, 2: total posts. */ __( 'Reading posts: %1$d of %2$d', 'performant-internal-linking' ), status.scan.progress.done, status.scan.progress.total )
							: __( 'Reading posts…', 'performant-internal-linking' );
					}
					scanTimer = window.setTimeout( scanPoll, 2000 );
				} else {
					window.location.reload();
				}
			}, function ( error ) {
				say( tNotice, message( error ) );
			} );
		};
		const startScan = function () {
			tNotice.hidden = true;
			return apiFetch( { path: base + '/scan', method: 'POST', data: { target_id: targetId } } ).then( function () {
				window.location.reload();
			}, function ( error ) {
				say( tNotice, message( error ) );
			} );
		};
		const dropScan = function () {
			const url = new URL( window.location.href );
			url.searchParams.delete( 'scan' );
			window.history.replaceState( null, '', url.toString() );
		};
		if ( page.hasAttribute( 'data-perflinking-autoscan' ) ) {
			dropScan();
			startScan();
		} else if ( page.hasAttribute( 'data-perflinking-searching' ) ) {
			dropScan();
			scanPoll();
		}
		const startButton = page.querySelector( '[data-perflinking-scan-start]' );
		if ( startButton ) {
			startButton.addEventListener( 'click', function () {
				startButton.disabled = true;
				startScan().then( function () {
					startButton.disabled = false;
				} );
			} );
		}
		const stop = page.querySelector( '[data-perflinking-scan-cancel]' );
		if ( stop ) {
			stop.addEventListener( 'click', function () {
				stop.disabled = true;
				window.clearTimeout( scanTimer );
				apiFetch( { path: base + '/jobs/cancel', method: 'POST' } ).then( scanPoll, function ( error ) {
					stop.disabled = false;
					say( tNotice, message( error ) );
				} );
			} );
		}

		const lineText = function ( line, text, extra ) {
			const holder = line.querySelector( '[data-perflinking-actions-line]' );
			holder.textContent = text + ' ';
			if ( extra ) {
				holder.appendChild( extra );
			}
			return holder;
		};
		const lineError = function ( line, error ) {
			let box = line.querySelector( '[data-perflinking-line-error]' );
			if ( ! box ) {
				box = document.createElement( 'div' );
				box.setAttribute( 'data-perflinking-line-error', '' );
				box.setAttribute( 'role', 'alert' );
				box.className = 'notice notice-error inline';
				line.appendChild( box );
			}
			box.textContent = message( error );
		};
		const undone = function ( line ) {
			const holder = line.querySelector( '[data-perflinking-actions-line]' );
			holder.textContent = __( 'Link removed.', 'performant-internal-linking' );
		};
		const added = function ( line, answer ) {
			const undo = document.createElement( 'button' );
			undo.type = 'button';
			undo.className = 'button-link';
			undo.textContent = __( 'Undo', 'performant-internal-linking' );
			const holder = lineText( line, __( 'Link added.', 'performant-internal-linking' ), undo );
			if ( answer && answer.revision === false ) {
				const note = document.createElement( 'em' );
				note.textContent = ' ' + __( 'Revisions are off for this content type: Undo here is the way back.', 'performant-internal-linking' );
				holder.appendChild( note );
			}
			undo.addEventListener( 'click', function () {
				undo.disabled = true;
				apiFetch( { path: base + '/changes/' + answer.id + '/undo', method: 'POST' } ).then( function () {
					undone( line );
				}, function ( error ) {
					undo.disabled = false;
					lineError( line, error );
				} );
			} );
		};
		const ticked = function () {
			return Array.prototype.slice.call( page.querySelectorAll( '[data-perflinking-tick]:checked' ) );
		};
		const batchButton = page.querySelector( '[data-perflinking-insert-ticked]' );
		const batchNote = page.querySelector( '[data-perflinking-batch-note]' );
		const recount = function () {
			const n = ticked().length;
			batchButton.textContent = sprintf( /* translators: %s: the number of ticked lines. */ __( 'Insert ticked links (%s)', 'performant-internal-linking' ), n );
			batchButton.disabled = n < 1 || n > 20;
			batchButton.classList.toggle( 'button-primary', n >= 1 );
			batchNote.textContent = n > 20 ? __( 'Tick 20 or fewer.', 'performant-internal-linking' ) : '';
		};
		const setBoxes = function ( off ) {
			page.querySelectorAll( '[data-perflinking-tick]' ).forEach( function ( box ) {
				box.disabled = off;
			} );
		};
		const applyResult = function ( line, result ) {
			const box = line.querySelector( '[data-perflinking-tick]' );
			if ( result.status === 201 ) {
				box.remove();
				added( line, result );
			} else if ( result.code === 'perflinking_not_started' ) {
				lineError( line, { message: __( 'Not inserted yet: press again', 'performant-internal-linking' ) } );
			} else {
				lineError( line, { message: result.message || ( result.code === 'rest_forbidden' ? __( 'You cannot edit this post.', 'performant-internal-linking' ) : '' ) } );
			}
		};
		if ( batchButton ) {
			page.addEventListener( 'change', function ( event ) {
				if ( event.target.hasAttribute( 'data-perflinking-tick' ) ) {
					recount();
				}
			} );
			batchButton.addEventListener( 'click', function () {
				const lines = ticked().map( function ( box ) {
					return box.closest( '[data-perflinking-line-source]' );
				} );
				tNotice.hidden = true;
				batchButton.disabled = true;
				setBoxes( true );
				apiFetch( {
					path: base + '/links/batch',
					method: 'POST',
					data: {
						target_id: targetId,
						lines: lines.map( function ( line ) {
							return { source_id: parseInt( line.getAttribute( 'data-perflinking-line-source' ), 10 ), anchor: line.getAttribute( 'data-perflinking-anchor' ) };
						} ),
					},
				} ).then( function ( answer ) {
					lines.forEach( function ( line, i ) {
						if ( answer.results[ i ] ) {
							applyResult( line, answer.results[ i ] );
						}
					} );
				}, function ( error ) {
					say( tNotice, message( error ) );
				} ).then( function () {
					setBoxes( false );
					recount();
				} );
			} );
		}
		page.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( 'button' );
			const line = button && button.closest( '[data-perflinking-line-source]' );
			if ( ! line ) {
				return;
			}
			const source = parseInt( line.getAttribute( 'data-perflinking-line-source' ), 10 );
			if ( button.hasAttribute( 'data-perflinking-insert' ) ) {
				button.disabled = true;
				apiFetch( { path: base + '/links', method: 'POST', data: { source_id: source, target_id: targetId, anchor: line.getAttribute( 'data-perflinking-anchor' ) } } ).then( function ( answer ) {
					added( line, answer );
				}, function ( error ) {
					button.disabled = false;
					lineError( line, error );
				} );
			} else if ( button.hasAttribute( 'data-perflinking-dismiss' ) ) {
				button.disabled = true;
				apiFetch( { path: base + '/dismiss', method: 'POST', data: { source_id: source, target_id: targetId } } ).then( function () {
					line.remove();
				}, function ( error ) {
					button.disabled = false;
					lineError( line, error );
				} );
			} else if ( button.hasAttribute( 'data-perflinking-copy' ) ) {
				window.navigator.clipboard.writeText( button.getAttribute( 'data-perflinking-copy' ) ).then( function () {
					button.textContent = __( 'Copied.', 'performant-internal-linking' );
				} );
			}
		} );
	}

	// Shows a route's message in a box inside `holder`, with a Revisions link when the route gives one.
	const showError = function ( holder, error ) {
		let box = holder.querySelector( '[data-perflinking-line-error]' );
		if ( ! box ) {
			box = document.createElement( 'div' );
			box.setAttribute( 'data-perflinking-line-error', '' );
			box.setAttribute( 'role', 'alert' );
			holder.appendChild( box );
		}
		box.textContent = ( error && error.message ) || __( 'The request failed.', 'performant-internal-linking' );
		if ( error && error.data && error.data.revisions ) {
			const link = document.createElement( 'a' );
			link.href = error.data.revisions;
			link.textContent = ' ' + __( 'Revisions', 'performant-internal-linking' );
			box.appendChild( link );
		}
	};

	// The Links tab (SPEC §8 F4): "Remove link" in "Links out", and its Undo, rewrite the row's actions.
	const links = document.querySelector( '.wp-list-table' );
	if ( links ) {
		links.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-perflinking-remove]' );
			if ( ! button ) {
				return;
			}
			const holder = button.closest( '.row-actions' );
			button.disabled = true;
			apiFetch( { path: base + '/links/remove', method: 'POST', data: { source_id: parseInt( button.getAttribute( 'data-perflinking-remove-source' ), 10 ), target_id: parseInt( button.getAttribute( 'data-perflinking-remove' ), 10 ) } } ).then( function ( answer ) {
				const undo = document.createElement( 'button' );
				undo.type = 'button';
				undo.className = 'button-link';
				undo.textContent = __( 'Undo', 'performant-internal-linking' );
				holder.className = 'row-actions visible';
				holder.textContent = sprintf( /* translators: %s: the words that were linked. */ __( 'Link removed: “%s”.', 'performant-internal-linking' ), answer.anchor ) + ' ';
				holder.appendChild( undo );
				undo.addEventListener( 'click', function () {
					undo.disabled = true;
					apiFetch( { path: base + '/changes/' + answer.id + '/undo', method: 'POST' } ).then( function () {
						holder.textContent = __( 'Link put back.', 'performant-internal-linking' );
					}, function ( error ) {
						undo.disabled = false;
						showError( holder, error );
					} );
				} );
			}, function ( error ) {
				button.disabled = false;
				showError( holder, error );
			} );
		} );
	}

	// The History tab (SPEC §8 F5): Undo rewrites the cell, no reload.
	const history = document.querySelector( '[data-perflinking-history]' );
	if ( history ) {
		history.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '[data-perflinking-history-undo]' );
			if ( ! button ) {
				return;
			}
			const cell = button.closest( '[data-perflinking-history-status]' );
			button.disabled = true;
			apiFetch( { path: base + '/changes/' + button.getAttribute( 'data-perflinking-history-undo' ) + '/undo', method: 'POST' } ).then( function () {
				cell.textContent = sprintf( /* translators: %s: date and time. */ __( 'Undone %s', 'performant-internal-linking' ), new Date().toLocaleString() );
			}, function ( error ) {
				button.disabled = false;
				showError( cell, error );
			} );
		} );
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
