import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { testsCli, wpCli } from './utils/debug-log';

// SPEC §12 P4: on a fresh activation the main flows work and nothing asks for an account, a key or a
// card; the plugin's own files hold no licence code.
const ASKING = /sign up|create an account|log in to your account|api key|licen[cs]e key|activate (your )?licen[cs]e|credit card|enter your card|upgrade to|buy (now|pro)/i;
const LICENCE_CODE = /licen[cs]e_?key|license_server|edd_sl_|freemius|activate_license|check_license/i;

async function expectNothingAsks( page: Page, scope = 'body' ): Promise< void > {
	const text = await page.locator( scope ).first().innerText();
	expect( text, `no account, key or card wording on ${ page.url() }` ).not.toMatch( ASKING );
	await expect( page.locator( `${ scope } input[type=password]` ) ).toHaveCount( 0 );
	await expect( page.locator( `${ scope } :is(input, textarea)[name*=key i], ${ scope } :is(input, textarea)[name*=license i], ${ scope } :is(input, textarea)[name*=licence i], ${ scope } :is(input, textarea)[name*=token i]` ) ).toHaveCount( 0 );
}

test.describe( 'Fresh install (SPEC §12 P4)', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( () => {
		wpCli( 'plugin activate performant-internal-linking' );
	} );

	test( 'fresh activation: the flows work and nothing asks for an account, key or card', async ( { admin, page, editor } ) => {
		wpCli( 'plugin deactivate performant-internal-linking' );
		wpCli( 'plugin uninstall performant-internal-linking --skip-delete' );
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		// Between uninstall and activation nothing of ours may be left, or the "fresh" install proves nothing.
		expect( wpCli( "db query \"SHOW TABLES LIKE '%perflinking%'\" --skip-column-names" ).trim(), 'tables left after uninstall' ).toBe( '' );
		expect( wpCli( 'option get perflinking_db_version' ).trim(), 'db version left after uninstall' ).toBe( '' );
		expect( wpCli( 'plugin activate performant-internal-linking' ) ).toContain( 'Success' );
		const ids: Record< string, number > = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );

		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking' );
		await expectNothingAsks( page, '#wpbody-content' );
		await page.getByRole( 'button', { name: 'Build index' } ).click();
		await expect( page.locator( '[data-perflinking-status]' ) ).toContainText( /Index built .*: 7 posts, 4 orphans\./, { timeout: 60_000 } );
		await expectNothingAsks( page, '#wpbody-content' );

		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking&view=orphans' );
		await expect( page.locator( '.wp-list-table .row-title' ) ).toHaveText( [ 'Tool Care', 'Spring Garden Jobs', 'Composting', 'How to Choose the Best Secateurs for Your Garden' ] );
		await expectNothingAsks( page, '#wpbody-content' );

		await admin.visitAdminPage( 'tools.php', 'page=performant-internal-linking&tab=settings' );
		await expectNothingAsks( page, '#wpbody-content' );

		await admin.visitAdminPage( 'post.php', `post=${ ids.E }&action=edit` );
		await editor.setPreferences( 'core/edit-post', { welcomeGuide: false, fullscreenMode: false } );
		await page.getByRole( 'button', { name: 'Internal Linking' } ).first().click();
		await expect( page.locator( '.perflinking-list li' ) ).toHaveCount( 4 );
		await expectNothingAsks( page, '.interface-complementary-area' );

		await admin.visitAdminPage( 'tools.php', `page=performant-internal-linking&tab=links&target=${ ids.C }` );
		await page.getByRole( 'button', { name: 'Search' } ).click();
		const lines = page.locator( '[data-perflinking-results] li' );
		await expect( lines.first() ).toContainText( 'Spring Garden Jobs', { timeout: 120_000 } );
		await lines.first().getByRole( 'button', { name: 'Insert link' } ).click();
		await expect( lines.first() ).toContainText( 'Link added.' );
		await expect( lines.first().getByRole( 'button', { name: 'Undo' } ) ).toBeVisible();
		await expectNothingAsks( page, '#wpbody-content' );
	} );

	test( 'no licence code in the build', () => {
		const root = resolve( __dirname, '../..' );
		const files: string[] = [ join( root, 'performant-internal-linking.php' ), join( root, 'uninstall.php' ) ];
		const walk = ( dir: string ): void => {
			for ( const name of readdirSync( dir ) ) {
				const path = join( dir, name );
				if ( statSync( path ).isDirectory() ) {
					walk( path );
				} else {
					files.push( path );
				}
			}
		};
		walk( join( root, 'src' ) );
		walk( join( root, 'assets' ) );
		expect( files.length ).toBeGreaterThan( 10 );
		for ( const file of files ) {
			expect( readFileSync( file, 'utf8' ), file ).not.toMatch( LICENCE_CODE );
		}
	} );
} );
