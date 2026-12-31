import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';

// Insert ticked links on a target's page (SPEC §7 v0.3, §8 F5).
test.describe( 'Insert ticked links', () => {
	let ids: Record< string, number >;
	let compost: number;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		compost = parseInt( testsCli( `wp post create --post_type=post --post_status=publish --post_title='Compost notes' --post_content='<!-- wp:paragraph --><p>Every garden needs a compost heap near the shed.</p><!-- /wp:paragraph -->' --porcelain` ).trim(), 10 );
		testsCli( 'wp performant-linking index' );
	} );

	test( 'tick two results, insert, undo one', async ( { admin, page } ) => {
		test.setTimeout( 360_000 );
		const batches: string[] = [];
		page.on( 'request', ( r ) => {
			if ( r.method() === 'POST' && decodeURIComponent( r.url() ).includes( 'links/batch' ) ) {
				batches.push( r.url() );
			}
		} );
		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await page.getByRole( 'button', { name: 'Search' } ).click();
		const lines = page.locator( '[data-perflinking-results] li' );
		await expect( lines ).toHaveCount( 2, { timeout: 120_000 } );

		const before = wpCli( `post get ${ ids.E } --field=post_content` );
		const button = page.getByRole( 'button', { name: /Insert ticked links/ } );
		await expect( button ).toBeDisabled();
		await lines.nth( 0 ).getByRole( 'checkbox' ).check();
		await lines.nth( 1 ).getByRole( 'checkbox' ).check();
		await expect( button ).toHaveText( 'Insert ticked links (2)' );
		await page.evaluate( () => {
			( window as any ).perflinkingNoReload = true;
		} );
		await button.click();
		await expect( lines.nth( 0 ) ).toContainText( 'Link added.' );
		await expect( lines.nth( 1 ) ).toContainText( 'Link added.' );
		await expect( lines.nth( 0 ).getByRole( 'button', { name: 'Undo' } ) ).toBeVisible();
		await expect( lines.nth( 1 ).getByRole( 'button', { name: 'Undo' } ) ).toBeVisible();
		expect( batches ).toHaveLength( 1 );
		expect( await page.evaluate( () => ( window as any ).perflinkingNoReload ) ).toBe( true );

		const eLine = page.locator( `[data-perflinking-line-source="${ ids.E }"]` );
		await eLine.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( eLine ).toContainText( 'Link removed.' );
		expect( wpCli( `post get ${ ids.E } --field=post_content` ) ).toBe( before );
		expect( wpCli( `post get ${ compost } --field=post_content` ) ).toContain( '</a>' );
	} );
} );
