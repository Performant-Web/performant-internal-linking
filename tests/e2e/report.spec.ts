import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// The Links tab's main flow (SPEC §8 F4) on the indexed linking fixture.
test.describe( 'Links report', () => {
	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' );
		testsCli( 'wp option delete perflinking_built' );
	} );

	test( 'lists orphans and the posts that link to one', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		await page.getByRole( 'button', { name: 'Build index' } ).click();
		await expect( page.locator( '[data-perflinking-status]' ) ).toContainText( /Index built .*: 7 posts, 4 orphans\./, { timeout: 60_000 } );

		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking&view=orphans' );
		await expect( page.locator( '.subsubsub .current' ) ).toContainText( '(4)' );
		const titles = page.locator( '.wp-list-table .row-title' );
		await expect( titles ).toHaveText( [ 'Tool Care', 'Spring Garden Jobs', 'Composting', 'How to Choose the Best Secateurs for Your Garden' ] );

		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		const row = page.locator( 'tr', { hasText: 'Rose Pruning Guide' } );
		await row.locator( 'td.in_links a' ).click();
		await expect( titles ).toHaveText( [ 'How to Choose the Best Secateurs for Your Garden' ] );
		await expect( page.getByText( 'Not counted: links in menus' ) ).toBeVisible();

		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		await page.locator( '#perflinking-type' ).selectOption( { label: 'Page' } );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.locator( '.wp-list-table' ) ).toBeVisible();
		await expect( page.getByText( 'Cannot load performant-internal-linking' ) ).toHaveCount( 0 );
		await expect( titles ).toHaveText( [ 'Shipping Policy' ] );
	} );
} );
