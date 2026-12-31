import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';

// SPEC §8 F4/F5, Remove link: the row action in "Links out", its Undo and the History tab.
test.describe( 'Remove link', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	const content = () => wpCli( `post get ${ ids.B } --field=post_content` );
	const links = ( html: string ) => ( html.match( /<a href=/g ) || [] ).length;

	test( 'removes one link from B, shows it in History and puts it back', async ( { admin, page } ) => {
		const before = content();
		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&links_from=${ ids.B }` );
		const row = page.locator( 'tr', { hasText: 'Rose Pruning Guide' } );
		const posts = page.waitForResponse( ( r ) => decodeURIComponent( r.url() ).includes( '/links/remove' ) );
		await row.hover();
		await row.getByRole( 'button', { name: 'Remove link' } ).click();
		expect( ( await posts ).status() ).toBe( 201 );
		await expect( row ).toContainText( /Link removed: “.+”\. Undo/ );
		expect( links( content() ) ).toBe( links( before ) - 1 );

		// The History tab, in a second page so the row above keeps its Undo.
		const other = await page.context().newPage();
		await other.goto( page.url().replace( /&tab=links.*/, '&tab=history' ) );
		await expect( other.locator( '[data-perflinking-history]' ) ).toContainText( 'Removed' );
		await other.close();

		await row.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row ).toContainText( 'Link put back.' );
		expect( content() ).toBe( before );
	} );
} );
