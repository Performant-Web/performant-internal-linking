import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';

// The target's page: search, Insert, Undo and Dismiss (SPEC §8 F5) on the indexed linking fixture.
test.describe( 'Posts that could link to a page', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	test( 'search, Insert, Undo, Dismiss', async ( { admin, page, context } ) => {
		test.setTimeout( 360_000 );
		const calls: string[] = [];
		page.on( 'request', ( r ) => {
			if ( r.method() === 'POST' && decodeURIComponent( r.url() ).includes( 'performant-linking/v1/' ) ) {
				calls.push( decodeURIComponent( r.url() ).replace( /^.*performant-linking\/v1\//, '' ).replace( /[?&].*$/, '' ) );
			}
		} );
		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		const row = page.locator( 'tr', { hasText: 'Composting' } );
		await row.hover();
		await row.getByRole( 'link', { name: 'Find posts that could link here' } ).click();
		const lines = page.locator( '[data-perflinking-results] li' );
		await expect( lines ).toHaveCount( 1, { timeout: 120_000 } );
		expect( calls.filter( ( c ) => c.startsWith( 'scan' ) ) ).toHaveLength( 1 );
		await expect( lines.first() ).toContainText( 'Spring Garden Jobs' );
		await expect( lines.first() ).toContainText( 'compost heap' );
		await expect( lines.first() ).toContainText( 'SEO keyword' );
		await expect( lines.first() ).toContainText( '90' );

		await lines.first().getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( lines.first() ).toContainText( 'Link added.' );
		expect( calls.filter( ( c ) => c.startsWith( 'links' ) ) ).toHaveLength( 1 );
		expect( wpCli( `post get ${ ids.E } --field=post_content` ) ).toContain( '</a>' );

		const editor = await context.newPage();
		await editor.goto( `/wp-admin/post.php?post=${ ids.E }&action=edit` );
		const canvas = editor.frameLocator( 'iframe[name="editor-canvas"]' );
		await expect( canvas.locator( 'a', { hasText: 'compost heap' } ) ).toBeVisible();
		await expect( canvas.locator( '.has-warning, .block-editor-warning' ) ).toHaveCount( 0 );
		await editor.close();

		await lines.first().getByRole( 'button', { name: 'Undo' } ).click();
		await expect( lines.first() ).toContainText( 'Link removed.' );
		expect( wpCli( `post get ${ ids.E } --field=post_content` ) ).not.toContain( 'compost heap</a>' );

		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await expect( page.getByText( 'No results stored for this post.' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Search' } ).click();
		await expect( lines ).toHaveCount( 1, { timeout: 120_000 } );
		await lines.first().getByRole( 'button', { name: 'Dismiss' } ).click();
		await expect( lines ).toHaveCount( 0 );

		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await expect( page.getByText( 'No results stored for this post.' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Search' } ) ).toBeVisible();
	} );
} );
