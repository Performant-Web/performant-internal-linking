import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { copyOnlyMode, testsCli, wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// Suggestions in the block editor's sidebar (SPEC §8 F3): the main flow on the indexed linking fixture.
test.describe( 'Suggestions in the block editor', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	test( 'list, Insert, Dismiss, Restore, text changed', async ( { admin, page, editor } ) => {
		const posts: string[] = [];
		page.on( 'request', ( r ) => {
			if ( r.url().includes( 'performant-linking' ) || r.url().includes( 'performant-linking'.replace( '-', '%2F' ) ) ) {
				posts.push( r.method() + ' ' + r.url() );
			}
		} );
		const suggestionPosts = () => posts.filter( ( p ) => p.startsWith( 'POST' ) && p.includes( 'suggestions' ) );

		await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		await expect( page.getByRole( 'button', { name: 'Internal Linking' } ).first() ).toBeVisible();
		expect( posts ).toEqual( [] );

		await page.getByRole( 'button', { name: 'Internal Linking' } ).first().click();
		const items = page.locator( '.perflinking-list li' );
		await expect( items ).toHaveCount( 4 );
		await expect( items.locator( '.perflinking-title' ) ).toHaveText( [
			'Rose Pruning Guide',
			'Composting',
			'Shipping Policy',
			'How to Choose the Best Secateurs for Your Garden',
		] );
		await expect( items.nth( 0 ).locator( '.perflinking-meta' ) ).toHaveText( 'Keyword · Links in: 1' );
		await expect( items.nth( 1 ) ).toContainText( 'SEO keyword' );
		await expect( items.nth( 2 ) ).toContainText( 'Title' );
		expect( suggestionPosts() ).toHaveLength( 1 );

		// Typing makes no request.
		await editor.canvas.getByRole( 'document', { name: /Block: Paragraph/ } ).nth( 1 ).click();
		await page.keyboard.type( 'abc' );
		await expect( editor.canvas.getByText( 'abc' ).first() ).toBeVisible();
		expect( suggestionPosts() ).toHaveLength( 1 );

		// Undo the typing, then refresh to match the saved text.
		await page.keyboard.press( 'ControlOrMeta+z' );
		await page.getByRole( 'button', { name: 'Refresh' } ).click();
		await expect( items ).toHaveCount( 4 );
		expect( suggestionPosts() ).toHaveLength( 2 );

		// Insert on A.
		await items.nth( 0 ).getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( items ).toHaveCount( 3 );
		const first = ( await editor.getBlocks() )[ 0 ].attributes.content;
		const permalink = wpCli( `post list --post__in=${ ids.A } --field=url` ).trim();
		expect( String( first ) ).toBe( `Good <a href="${ permalink }">pruning of roses</a> starts with sharp tools.` );
		expect( wpCli( `post get ${ ids.E } --field=post_content` ) ).not.toContain( 'pruning of roses</a>' );

		await page.keyboard.press( 'ControlOrMeta+z' );
		await expect( page.locator( '.has-warning, .block-editor-warning' ) ).toHaveCount( 0 );
		expect( String( ( await editor.getBlocks() )[ 0 ].attributes.content ) ).toBe( 'Good pruning of roses starts with sharp tools.' );

		// Dismiss D, then restore.
		await page.getByRole( 'button', { name: 'Refresh' } ).click();
		await expect( items ).toHaveCount( 4 );
		await items.filter( { has: page.locator( '.perflinking-title', { hasText: /^Shipping Policy$/ } ) } ).getByRole( 'button', { name: 'Dismiss' } ).click();
		await expect( items ).toHaveCount( 3 );
		await page.getByRole( 'button', { name: 'Restore dismissed (1)' } ).click();
		await expect( items ).toHaveCount( 4 );

		// Text changed after loading: Insert changes nothing.
		await page.evaluate( () => {
			const data = ( window as any ).wp.data;
			const [ block ] = data.select( 'core/block-editor' ).getBlocks();
			data.dispatch( 'core/block-editor' ).updateBlockAttributes( block.clientId, { content: 'Good pruning of roses starts with sharp tools.!' } );
		} );
		await items.nth( 0 ).getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( page.getByText( 'That text has changed. Refresh to see current suggestions.' ) ).toBeVisible();
		expect( String( ( await editor.getBlocks() )[ 0 ].attributes.content ) ).toBe( 'Good pruning of roses starts with sharp tools.!' );
	} );

	// SPEC §8 F3's states table, one line at a time. The two states that come from data (at the limit, left out)
	// are real; the others are the JSON the route answers in that state. "Text changed" is the first test's.
	test( 'panel states', async ( { admin, page, editor, requestUtils, browser, baseURL } ) => {
		const SUGGESTIONS = /performant-linking(%2F|\/)v1(%2F|\/)suggestions/;
		const AUTHOR = 'perflinking-e2e-states-author';
		const PASSWORD = `e2e-${ Date.now() }-author`;
		const ok = {
			state: 'ok',
			links: 0,
			limit: 10,
			partial: false,
			suggestions: [] as object[],
			mode: 'insert',
			dismissed: 0,
			in_links: 1,
			out_internal: 1,
			index: { running: false, progress: { done: 0, total: 0 } },
		};
		type Answer = { status: number; body: object };
		const failure = ( status: number, code: string, message: string, data: object = {} ): Answer => ( { status, body: { code, message, data: { status, ...data } } } );
		let answer: Answer = { status: 200, body: ok };
		let hold: Promise< void > | null = null;
		const handler = async ( route: import( '@playwright/test' ).Route ) => {
			if ( hold ) {
				await hold;
			}
			await route.fulfill( { status: answer.status, contentType: 'application/json', body: JSON.stringify( answer.body ) } );
		};
		const button = page.getByRole( 'button', { name: 'Internal Linking' } ).first();
		const openSidebar = async ( target = page ) => {
			const toggle = target.getByRole( 'button', { name: 'Internal Linking' } ).first();
			await expect( toggle ).toBeVisible();
			if ( ( await toggle.getAttribute( 'aria-pressed' ) ) !== 'true' ) {
				await toggle.click();
			}
		};
		const show = async ( next: Answer ) => {
			answer = next;
			await page.reload();
			await openSidebar();
		};

		const settings = wpCli( 'option get perflinking_settings --format=json' ).trim(); // empty when never saved
		const original = ( await requestUtils.rest( { path: `/wp/v2/posts/${ ids.E }`, params: { context: 'edit' } } ) ) as { content: { raw: string } };
		const permalink = wpCli( `post list --post__in=${ ids.A } --field=url` ).trim();
		try {
			// At the limit, for real: E holds one internal link and the limit is 1.
			wpCli( `option update perflinking_settings '${ JSON.stringify( { ...( settings ? JSON.parse( settings ) : {} ), link_limit: 1 } ) }' --format=json` );
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ ids.E }`,
				data: { content: original.content.raw.replace( 'A compost heap helps,', `A compost heap helps, see <a href="${ permalink }">roses</a>,` ) },
			} );
			await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
			await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
			await openSidebar();
			await expect( page.getByText( 'This post already has 1 internal links. The limit is 1.', { exact: true } ) ).toBeVisible();
			await expect( page.locator( '.perflinking-list li' ) ).toHaveCount( 0 );
		} finally {
			wpCli( settings ? `option update perflinking_settings '${ settings }' --format=json` : 'option delete perflinking_settings' );
			await requestUtils.rest( { method: 'POST', path: `/wp/v2/posts/${ ids.E }`, data: { content: original.content.raw } } );
			testsCli( 'wp performant-linking index' ); // the saves above queued E; leave the index as it was found
		}

		try {
			// Left out, for real.
			wpCli( `post meta update ${ ids.E } _perflinking_left_out 1` );
			await page.reload();
			await openSidebar();
			await expect( page.getByText( 'This post is left out of link suggestions.', { exact: true } ) ).toBeVisible();
			await expect( page.locator( '.perflinking-list li' ) ).toHaveCount( 0 );
		} finally {
			wpCli( `post meta delete ${ ids.E } _perflinking_left_out` );
		}

		// The rest, from the route's own JSON.
		await page.route( SUGGESTIONS, handler );

		await show( failure( 409, 'perflinking_no_index', "The link index hasn't been built yet.", { building: false } ) );
		await expect( page.getByText( "The link index hasn't been built yet.", { exact: true } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Build index' } ) ).toBeVisible();

		await show( failure( 409, 'perflinking_no_index', "The link index hasn't been built yet.", { building: true } ) );
		await expect( page.getByText( 'The index is being built. Suggestions appear in a few minutes.', { exact: true } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Build index' } ) ).toHaveCount( 0 );
		await expect( page.locator( '.perflinking-list li' ) ).toHaveCount( 0 );

		await show( { status: 200, body: { ...ok, index: { running: true, progress: { done: 3, total: 12 } } } } );
		await expect( page.getByText( 'The index is being built (3 of 12). Suggestions may be incomplete.', { exact: true } ) ).toBeVisible();

		await show( { status: 200, body: { ...ok, partial: true } } );
		await expect( page.getByText( 'Only the first part of this post was read.', { exact: true } ) ).toBeVisible();

		await show( { status: 200, body: ok } );
		await expect( page.getByText( 'No suggestions for this post. Add keywords to the posts you want linked, and they are offered wherever those words appear.', { exact: true } ) ).toBeVisible();

		// Loading: the route is held until the text is asserted.
		let release: () => void = () => undefined;
		hold = new Promise< void >( ( resolve ) => ( release = resolve ) );
		answer = { status: 200, body: ok };
		await page.reload();
		await openSidebar();
		await expect( page.getByText( 'Looking for links…', { exact: true } ) ).toBeVisible();
		release();
		hold = null;
		await expect( page.getByText( 'Looking for links…' ) ).toHaveCount( 0 );

		// The request failed, with Retry; Retry then gets the next answer.
		await show( failure( 500, 'perflinking_error', 'Something broke' ) );
		await expect( page.getByText( 'Suggestions could not be loaded: Something broke.', { exact: true } ) ).toBeVisible();
		answer = { status: 200, body: ok };
		await page.getByRole( 'button', { name: 'Retry' } ).click();
		await expect( page.getByText( 'No suggestions for this post.', { exact: false } ) ).toBeVisible();
		await expect( button ).toBeVisible();

		// No index yet, without our capability: an author on their own draft.
		wpCli( `user delete ${ AUTHOR } --yes` );
		wpCli( `user create ${ AUTHOR } ${ AUTHOR }@example.com --role=author --user_pass=${ PASSWORD }` );
		const draft = wpCli( `post create --post_status=draft --post_title=States --post_author=$(wp user get ${ AUTHOR } --field=ID) --porcelain` ).trim();
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		try {
			const authorPage = await context.newPage();
			await authorPage.route( SUGGESTIONS, async ( route ) => {
				const f = failure( 409, 'perflinking_no_index', "The link index hasn't been built yet.", { building: false } );
				await route.fulfill( { status: f.status, contentType: 'application/json', body: JSON.stringify( f.body ) } );
			} );
			await submitLoginForm( authorPage, AUTHOR, PASSWORD );
			await authorPage.goto( `/wp-admin/post.php?post=${ draft }&action=edit` );
			await authorPage.waitForFunction( () => ( window as any ).wp?.data?.dispatch );
			await authorPage.evaluate( () => {
				const prefs = ( window as any ).wp.data.dispatch( 'core/preferences' );
				prefs.set( 'core/edit-post', 'welcomeGuide', false );
				prefs.set( 'core/edit-post', 'fullscreenMode', false );
			} );
			await openSidebar( authorPage );
			await expect( authorPage.getByText( "The link index hasn't been built yet.", { exact: true } ) ).toBeVisible();
			await expect( authorPage.getByText( 'Ask an administrator to build it under Tools → Internal Linking.', { exact: true } ) ).toBeVisible();
			await expect( authorPage.getByRole( 'button', { name: 'Build index' } ) ).toHaveCount( 0 );
		} finally {
			await context.close();
			wpCli( `post delete ${ draft } --force` );
			wpCli( `user delete ${ AUTHOR } --yes` );
		}
	} );

	test( 'a closed sidebar makes no request', async ( { admin, page, editor } ) => {
		const seen: string[] = [];
		page.on( 'request', ( r ) => {
			if ( r.url().includes( 'performant-linking' ) ) {
				seen.push( r.url() );
			}
		} );
		await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		await expect( page.getByRole( 'button', { name: 'Internal Linking' } ).first() ).toBeVisible();
		expect( seen ).toEqual( [] );
	} );

	test.describe( 'copy-only mode', () => {
		test.afterEach( () => copyOnlyMode( 'off' ) );

		const titles = [ 'Rose Pruning Guide', 'Composting', 'Shipping Policy', 'How to Choose the Best Secateurs for Your Garden' ];

		test( 'classic editor: Find link suggestions, Copy link, no Insert; block editor when the plugin must not edit', async ( { admin, page, editor } ) => {
			const seen: string[] = [];
			page.on( 'request', ( r ) => {
				if ( r.url().includes( 'performant-linking' ) ) {
					seen.push( r.method() + ' ' + r.url() );
				}
			} );
			const items = page.locator( '.perflinking-list li' );

			copyOnlyMode( 'classic' );
			await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
			await expect( page.getByRole( 'button', { name: 'Find link suggestions' } ) ).toBeVisible();
			expect( seen ).toEqual( [] );
			await page.getByRole( 'button', { name: 'Find link suggestions' } ).click();
			await expect( items ).toHaveCount( 4 );
			await expect( items.locator( '.perflinking-title' ) ).toHaveText( titles );
			await expect( items.getByRole( 'button', { name: 'Copy link' } ) ).toHaveCount( 4 );
			await expect( items.getByRole( 'button', { name: 'Dismiss' } ) ).toHaveCount( 4 );
			await expect( page.getByRole( 'button', { name: 'Insert link' } ) ).toHaveCount( 0 );
			expect( seen.filter( ( u ) => u.startsWith( 'GET' ) && u.includes( 'suggestions' ) ) ).toHaveLength( 1 );
			expect( seen.filter( ( u ) => u.startsWith( 'POST' ) ) ).toEqual( [] );

			seen.length = 0;
			copyOnlyMode( 'cannot-edit' );
			await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
			await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
			await page.getByRole( 'button', { name: 'Internal Linking' } ).first().click();
			await page.getByRole( 'button', { name: 'Find link suggestions' } ).click();
			await expect( items.locator( '.perflinking-title' ) ).toHaveText( titles );
			await expect( page.getByRole( 'button', { name: 'Insert link' } ) ).toHaveCount( 0 );
			expect( seen.filter( ( u ) => u.startsWith( 'POST' ) && u.includes( 'suggestions' ) ) ).toEqual( [] );
		} );
	} );
} );
