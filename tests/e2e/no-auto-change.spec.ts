import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { runDueCron, testsCli } from './utils/debug-log';

// SPEC §12, Must never 2: an index, a drain, a save, a search and the suggestions request leave every
// post's content byte for byte the same; one Insert changes exactly one post.
function contents(): Record< string, string > {
	return JSON.parse(
		testsCli(
			`wp eval '$out = array(); foreach ( get_posts( array( "post_type" => "any", "post_status" => "any", "numberposts" => -1, "orderby" => "ID", "order" => "ASC" ) ) as $p ) { $out[ $p->ID ] = $p->post_content; } echo wp_json_encode( $out );'`
		)
	);
}

test.describe( 'Nothing changes content on its own', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	test( 'index, drain, save, search and suggestions change no post; one Insert changes one', async ( { admin, page, editor } ) => {
		test.setTimeout( 360_000 );
		const before = contents();
		expect( Object.keys( before ).length ).toBeGreaterThan( 1 );

		// Index, from the screen's button (POST /index), then drain the jobs.
		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		const indexed = page.waitForResponse( ( r ) => r.request().method() === 'POST' && decodeURIComponent( r.url() ).includes( 'performant-linking/v1/index' ) );
		// The screen polls /status and reloads itself once the job is done (assets/admin.js).
		const reloaded = page.waitForEvent( 'load', { timeout: 120_000 } );
		await page.getByRole( 'button', { name: /^(Build|Rebuild) index$/ } ).click();
		expect( ( await indexed ).ok() ).toBe( true );
		await reloaded;
		await expect( page.locator( '[data-perflinking-status]' ) ).toContainText( /Index built/, { timeout: 120_000 } );
		await expect( page.getByRole( 'button', { name: 'Rebuild index' } ) ).toBeVisible();
		// The drain is recurring and may not be due (or scheduled) yet: run one drain directly, then what's due.
		testsCli( `wp eval '\\Performant\\InternalLinking\\Jobs\\Drain::run();'` );
		runDueCron();
		expect( contents() ).toEqual( before );

		// Open E, ask for suggestions, then save with no edit.
		await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		const suggested = page.waitForResponse( ( r ) => r.request().method() === 'POST' && decodeURIComponent( r.url() ).includes( 'performant-linking/v1/suggestions' ) );
		await page.getByRole( 'button', { name: 'Internal Linking' } ).first().click();
		expect( ( await suggested ).ok() ).toBe( true );
		await expect( page.locator( '.perflinking-list li' ).first() ).toBeVisible();
		const saved = page.waitForResponse( ( r ) => [ 'POST', 'PUT' ].includes( r.request().method() ) && new RegExp( `wp/v2/(posts|pages)/${ ids.E }(\\D|$)` ).test( decodeURIComponent( r.url() ) ) );
		await page.evaluate( () => ( window as any ).wp.data.dispatch( 'core/editor' ).savePost() );
		expect( ( await saved ).ok() ).toBe( true );
		expect( contents() ).toEqual( before );

		// Search for posts that could link to C (POST /scan).
		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await page.getByRole( 'button', { name: 'Search' } ).click();
		const lines = page.locator( '[data-perflinking-results] li' );
		await expect( lines ).toHaveCount( 1, { timeout: 120_000 } );
		runDueCron();
		expect( contents() ).toEqual( before );

		// One Insert changes E, and only E.
		await lines.first().getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( lines.first() ).toContainText( 'Link added.' );
		const after = contents();
		const changed = Object.keys( after ).filter( ( id ) => after[ id ] !== before[ id ] );
		expect( changed ).toEqual( [ String( ids.E ) ] );
		expect( Object.keys( after ) ).toEqual( Object.keys( before ) );
	} );
} );
