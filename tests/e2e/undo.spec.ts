import { test, expect, type Admin } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { postRevisions, testsCli, wpCli } from './utils/debug-log';

// SPEC §12, Must never 3 (F5 Undo): Undo puts the post back byte for byte, with revisions kept on
// both sides of the insert, and also when revisions are off for the post type.
type Revision = { ID: number; post_content: string };

test.describe( 'Undo', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	test.afterAll( () => postRevisions( 'on' ) );

	const content = () => wpCli( `post get ${ ids.E } --field=post_content` );
	const revisions = (): Revision[] =>
		JSON.parse( wpCli( `post list --post_type=revision --post_status=inherit --post_parent=${ ids.E } --orderby=ID --order=ASC --fields=ID,post_content --format=json` ) || '[]' );

	/** On C's page, search, insert E→C and return E's line. */
	async function insert( page: Page, admin: Admin ) {
		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await page.getByRole( 'button', { name: 'Search' } ).click();
		const line = page.locator( '[data-perflinking-results] li', { hasText: 'Spring Garden Jobs' } );
		await expect( line ).toHaveCount( 1, { timeout: 120_000 } );
		await line.getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( line ).toContainText( 'Link added.' );
		return line;
	}

	test( 'restores the content byte for byte, with revisions on and off', async ( { admin, page } ) => {
		test.setTimeout( 360_000 );
		const before = content();
		const seen = new Set( revisions().map( ( r ) => r.ID ) );

		const line = await insert( page, admin );
		await expect( line ).not.toContainText( 'Revisions are off' );
		const inserted = content();
		expect( inserted ).toContain( 'compost heap</a>' );
		await line.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( line ).toContainText( 'Link removed.' );
		expect( content() ).toBe( before );

		const kept = revisions();
		const beforeAt = kept.findIndex( ( r ) => ! seen.has( r.ID ) && r.post_content === before.replace( /\n$/, '' ) );
		const afterAt = kept.findIndex( ( r ) => r.post_content === inserted.replace( /\n$/, '' ) );
		expect( beforeAt, 'a revision from before the insert' ).toBeGreaterThanOrEqual( 0 );
		expect( afterAt, 'a revision from after the insert, newer than the one from before' ).toBeGreaterThan( beforeAt );

		postRevisions( 'off' );
		const count = revisions().length;
		const again = await insert( page, admin );
		await expect( again ).toContainText( 'Revisions are off for this content type: Undo here is the way back.' );
		expect( content() ).toContain( 'compost heap</a>' );
		await again.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( again ).toContainText( 'Link removed.' );
		expect( content() ).toBe( before );
		expect( revisions().length, 'no revision is made while revisions are off' ).toBe( count );
	} );
} );
