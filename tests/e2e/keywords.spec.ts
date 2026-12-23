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

		await keywords.fill( 'one two three four five six seven' );
		await keywords.press( 'Enter' );
		await expect( page.getByText( 'Use 1 to 6 words' ) ).toBeVisible();
		await expect( page.getByText( 'one two three four five six seven' ) ).toHaveCount( 0 );

		for ( let i = 1; i <= 9; i++ ) {
			await keywords.fill( `word${ i }` );
			await keywords.press( 'Enter' );
		}
		await keywords.fill( 'eleventh' );
		await keywords.press( 'Enter' );
		await expect( page.getByText( '10 keywords at most' ) ).toBeVisible();

		await page.getByLabel( 'Leave this post out of link suggestions' ).check();
		await expect( page.getByText( 'Saved. Changes apply within a few minutes.' ) ).toBeVisible();
		expect( wpCli( `post meta get ${ postId } _perflinking_left_out` ).trim() ).toBe( '1' );
	}

	test( 'block editor sidebar', async ( { admin, page, editor } ) => {
		const requests: string[] = [];
		page.on( 'request', ( r ) => requests.push( r.url() ) );
		await admin.visitAdminPage( 'post.php', `post=${ postId }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		await page.getByRole( 'button', { name: 'Internal Linking' } ).first().click();
		await expect( page.getByRole( 'combobox', { name: 'Keywords' } ) ).toBeVisible();
		expect( requests.filter( ( u ) => u.includes( 'performant-linking' ) ) ).toEqual( [] );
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
