import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { copyOnlyMode, testsCli, wpCli } from './utils/debug-log';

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
