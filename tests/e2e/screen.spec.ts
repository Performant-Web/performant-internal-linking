import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { outboundLogger, outboundRequests, testsCli } from './utils/debug-log';

// The screen's main flow (SPEC §8 F6): empty state, Build index, progress, green line, Rebuild index.
test.describe( 'Screen', () => {
	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' );
		testsCli( 'wp option delete perflinking_built' );
		outboundLogger( 'on' );
		outboundRequests();
	} );

	test.afterAll( () => {
		outboundLogger( 'off' );
	} );

	test( 'builds the index from Tools → Internal Linking', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		const status = page.locator( '[data-perflinking-status]' );
		await expect( status ).toContainText( 'No index yet' );

		await page.getByRole( 'button', { name: 'Build index' } ).click();
		await expect( page.getByText( 'The index is being built' ) ).toBeVisible();

		await expect( status ).toContainText( /Index built .*: 7 posts, 4 orphans\./, { timeout: 60_000 } );
		await expect( page.getByRole( 'button', { name: 'Rebuild index' } ) ).toBeVisible();

		const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( 'plugins/performant-internal-linking/' ) ) );
		expect( ours ).toEqual( [] );
	} );
} );
