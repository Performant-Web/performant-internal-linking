import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';
import { setPluginStatus } from './utils/main-flow';

// SPEC §12, P5 and Must never 9: a link the plugin added stays in the post, as a plain `<a href>`, after
// the plugin is deactivated and removed. Removal runs uninstall.php through WP-CLI with --skip-delete,
// as org/lifecycle.spec.ts does: the plugin's folder is this checkout, which deleting would remove.
test.describe( 'Links survive the plugin’s removal', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'insert, deactivate, uninstall: the link stays, with only an href', async ( { admin, page } ) => {
		test.setTimeout( 300_000 );
		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await page.getByRole( 'button', { name: 'Search' } ).click();
		const lines = page.locator( '[data-perflinking-results] li' );
		await expect( lines ).toHaveCount( 1, { timeout: 120_000 } );
		await lines.first().getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( lines.first() ).toContainText( 'Link added.' );

		const permalink = wpCli( `post list --post__in=${ ids.C } --field=url` ).trim();
		const link = `<a href="${ permalink }">compost heap</a>`;
		expect( wpCli( `post get ${ ids.E } --field=post_content` ) ).toContain( link );

		await admin.visitAdminPage( 'plugins.php' );
		await page.getByRole( 'link', { name: 'Deactivate Performant Internal Linking' } ).click();
		await expect( page.getByRole( 'link', { name: 'Activate Performant Internal Linking' } ) ).toBeVisible();
		expect( wpCli( 'plugin uninstall performant-internal-linking --skip-delete' ) ).toContain( 'Success' );

		const content = wpCli( `post get ${ ids.E } --field=post_content` );
		expect( content ).toContain( link );
		const anchors = content.match( /<a\b[^>]*>compost heap<\/a>/g ) ?? [];
		expect( anchors, 'the link has an href and no other attribute' ).toEqual( [ link ] );
	} );
} );
