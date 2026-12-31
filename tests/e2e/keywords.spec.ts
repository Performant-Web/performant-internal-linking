import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from './utils/debug-log';

const MU = 'wp-content/mu-plugins/perflinking-classic.php';

// The keywords and "Leave this post out" controls (SPEC §8 F2), in both editors.
test.describe( 'Keywords panel', () => {
	let postId = 0;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		const ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		postId = ids.A;
		// `/suggestions` answers 409 `perflinking_no_index` until the index is built (SPEC §8 F3), and the block
		// editor test asserts its one request is ok; the classic meta box test does not depend on it.
		testsCli( 'wp performant-linking index' );
	} );

	test.afterAll( () => {
		testsCli( `rm -f ${ MU }` );
	} );

	async function exercise( page: import( '@playwright/test' ).Page ) {
		const keywords = page.getByRole( 'combobox', { name: 'Keywords' } );
		await keywords.fill( 'garden tools' );
		await keywords.press( 'Enter' );
		await expect( page.getByText( 'Saved. Changes apply within a few minutes.' ) ).toBeVisible();
		expect( wpCli( `post meta get ${ postId } _perflinking_keywords --format=json` ) ).toContain( 'garden tools' );

		// The route drops a repeat of a stored keyword (SPEC §8 F2): after the save the field shows what was stored.
		const repeatSaved = page.waitForResponse( ( r ) => r.url().includes( 'post-settings' ) && r.request().method() === 'POST' );
		await keywords.fill( 'Garden Tools' );
		await keywords.press( 'Enter' );
		await repeatSaved;
		const stored: string[] = JSON.parse( wpCli( `post meta get ${ postId } _perflinking_keywords --format=json` ) );
		expect( stored ).toContain( 'garden tools' );
		await expect( page.locator( '.components-form-token-field__token' ) ).toHaveCount( stored.length );

		await keywords.fill( 'one two three four five six seven' );
		await keywords.press( 'Enter' );
		// The panel's own refusal (the error paragraph), not the route's "Could not save" note.
		await expect( page.locator( '.perflinking-error' ) ).toHaveText( 'Use 1 to 6 words' );
		await expect( page.getByText( 'one two three four five six seven' ) ).toHaveCount( 0 );

		for ( let i = 1; i <= 9; i++ ) {
			await keywords.fill( `word${ i }` );
			await keywords.press( 'Enter' );
		}
		await keywords.fill( 'eleventh' );
		await keywords.press( 'Enter' );
		await expect( page.locator( '.perflinking-error' ) ).toHaveText( '10 keywords at most' );

		await page.getByLabel( 'Leave this post out of link suggestions' ).check();
		await expect( page.getByText( 'Saved. Changes apply within a few minutes.' ) ).toBeVisible();
		expect( wpCli( `post meta get ${ postId } _perflinking_left_out` ).trim() ).toBe( '1' );
	}

	test( 'block editor sidebar', async ( { admin, page, editor } ) => {
		const requests: string[] = [];
		page.on( 'request', ( r ) => requests.push( `${ r.method() } ${ decodeURIComponent( r.url() ) }` ) );
		const ours = () => requests.filter( ( u ) => u.includes( 'performant-linking' ) );
		await admin.visitAdminPage( 'post.php', `post=${ postId }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		// Wait for the editor to finish loading (its title field), so a request fired by editor load is caught.
		await expect( editor.canvas.getByRole( 'textbox', { name: 'Add title' } ) ).toBeVisible();
		const opener = page.getByRole( 'button', { name: 'Internal Linking' } ).first();
		await expect( opener ).toBeVisible();
		// Opening an editor asks nothing; the suggestions request comes when the sidebar is opened (SPEC §8 F2, F3).
		expect( ours() ).toEqual( [] );
		const suggested = page.waitForResponse( ( r ) => r.request().method() === 'POST' && decodeURIComponent( r.url() ).includes( 'performant-linking/v1/suggestions' ) );
		await opener.click();
		expect( ( await suggested ).ok() ).toBe( true );
		// After the sidebar opens, the one request of ours is the suggestions POST, and nothing else.
		expect( ours() ).toHaveLength( 1 );
		expect( ours()[ 0 ] ).toMatch( /^POST .*performant-linking\/v1\/suggestions/ );
		await expect( page.getByRole( 'combobox', { name: 'Keywords' } ) ).toBeVisible();
		await exercise( page );
	} );

	test( 'classic editor meta box', async ( { admin, page } ) => {
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-internal-linking/tests/e2e/fixtures/classic-editor.php ${ MU }` );
		testsCli( `wp post meta delete ${ postId } _perflinking_keywords; wp post meta delete ${ postId } _perflinking_left_out` );
		const requests: string[] = [];
		page.on( 'request', ( r ) => requests.push( r.url() ) );
		await admin.visitAdminPage( 'post.php', `post=${ postId }&action=edit` );
		await expect( page.locator( '#perflinking' ) ).toBeVisible();
		expect( requests.filter( ( u ) => u.includes( 'performant-linking' ) ) ).toEqual( [] );
		await exercise( page );
	} );
} );
