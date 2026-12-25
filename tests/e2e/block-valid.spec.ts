import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import type { Editor } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// SPEC §12, Must never 7: the block editor reports no invalid block after a server-side insert (F5) and
// after the sidebar's Insert (F3), saved and reloaded.
async function invalidBlocks( page: Page ): Promise< string[] > {
	return page.evaluate( () => {
		type Block = { name: string; isValid: boolean; innerBlocks: Block[] };
		const walk = ( blocks: Block[] ): string[] => blocks.flatMap( ( b ) => [ ...( b.isValid ? [] : [ b.name ] ), ...walk( b.innerBlocks ) ] );
		return walk( ( window as any ).wp.data.select( 'core/block-editor' ).getBlocks() );
	} );
}

async function expectValid( page: Page, editor: Editor ): Promise< void > {
	await expect( page.getByRole( 'button', { name: 'Internal Linking' } ).first() ).toBeVisible();
	await expect.poll( () => page.evaluate( () => ( window as any ).wp.data.select( 'core/block-editor' ).getBlockCount() ) ).toBeGreaterThan( 0 );
	expect( await invalidBlocks( page ), 'blocks the editor reports invalid' ).toEqual( [] );
	await expect( editor.canvas.getByText( 'This block contains unexpected or invalid content' ) ).toHaveCount( 0 );
	await expect( editor.canvas.locator( '.block-editor-warning' ) ).toHaveCount( 0 );
}

test.describe( 'Blocks stay valid', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
	} );

	test( 'after a server-side insert and after the sidebar’s Insert', async ( { admin, page, editor } ) => {
		test.setTimeout( 300_000 );
		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await page.getByRole( 'button', { name: 'Search' } ).click();
		const lines = page.locator( '[data-perflinking-results] li' );
		await expect( lines ).toHaveCount( 1, { timeout: 120_000 } );
		await lines.first().getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( lines.first() ).toContainText( 'Link added.' );

		await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		await expectValid( page, editor );

		await page.getByRole( 'button', { name: 'Internal Linking' } ).first().click();
		const items = page.locator( '.perflinking-list li' );
		await expect( items.first() ).toBeVisible();
		const count = await items.count();
		await items.first().getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( items ).toHaveCount( count - 1 );
		await page.getByRole( 'region', { name: 'Editor top bar' } ).getByRole( 'button', { name: /^(Update|Save)$/ } ).click();
		await expect( page.locator( '.components-snackbar' ).filter( { hasText: /updated/ } ) ).toBeVisible();

		await page.reload();
		await expectValid( page, editor );
	} );
} );
