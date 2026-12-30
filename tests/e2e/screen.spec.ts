import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { outboundLogger, outboundRequests, testsCli } from './utils/debug-log';

// The screen's main flow (SPEC §8 F6): empty state, Build index, progress, green line, Rebuild index.
test.describe( 'Screen', () => {
	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' );
		testsCli( 'wp option delete perflinking_built' );
		testsCli( 'wp option delete perflinking_state; wp option delete perflinking_settings' );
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
		await expect( page.locator( '[data-perflinking-cancel]' ) ).toBeHidden();
		await expect( page.getByRole( 'button', { name: 'Build index' } ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Build index' } ).click();
		await expect( page.getByText( 'The index is being built' ) ).toBeVisible();
		await expect( page.locator( '[data-perflinking-cancel]' ) ).toBeVisible();
		await expect( page.locator( '[data-perflinking-build]' ) ).toBeHidden();

		await expect( status ).toContainText( /Index built .*: 7 posts, 4 orphans\./, { timeout: 60_000 } );
		await expect( page.getByRole( 'button', { name: 'Rebuild index' } ) ).toBeVisible();

		const ours = outboundRequests().filter( ( request ) => ! request.loopback && request.callers.some( ( file ) => file.startsWith( 'plugins/performant-internal-linking/' ) ) );
		expect( ours ).toEqual( [] );
	} );

	test( 'saves the Settings tab and names the wrong field', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking&tab=settings' );
		const limit = page.getByLabel( 'Link limit per post' );
		await limit.fill( '101' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByRole( 'alert' ).filter( { hasText: '1 to 100' } ) ).toBeVisible();
		await expect( limit ).toHaveAttribute( 'aria-invalid', 'true' );
		await page.reload();
		await expect( page.getByLabel( 'Link limit per post' ) ).toHaveValue( '10' );

		await page.getByLabel( 'Link limit per post' ).fill( '5' );
		await page.getByLabel( 'Pages' ).uncheck();
		await page.getByLabel( 'Ignored phrases' ).fill( 'shipping policy' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await expect( page.locator( '[data-perflinking-status]' ) ).toContainText( 'Content types changed. Rebuild the index to apply.' );
		await expect( page.getByLabel( 'Link limit per post' ) ).toHaveValue( '5' );
		await expect( page.getByLabel( 'Pages' ) ).not.toBeChecked();
		await expect( page.getByLabel( 'Ignored phrases' ) ).toHaveValue( 'shipping policy' );
		testsCli( 'wp option delete perflinking_settings; wp option delete perflinking_state' );
	} );
} );
