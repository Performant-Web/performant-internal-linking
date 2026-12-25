import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { testsCli, wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

// SPEC §8 F6 and §12: a subscriber is refused our screen and, with their own valid nonce, our writes
// (403); a logged-out request gets 401; the administrator gets 409 for a post left out. The anonymous
// refusal of every route is in org/security.spec.ts.
const SUBSCRIBER = 'perflinking-e2e-subscriber';
const PASSWORD = `e2e-${ Date.now() }-subscriber`;

test.describe( 'Permissions', () => {
	let ids: Record< string, number >;

	test.beforeAll( () => {
		testsCli( 'wp post delete $(wp post list --post_type=any --post_status=any --format=ids) --force || true' );
		ids = JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-internal-linking/tests/fixtures/linking/create.php' ) );
		testsCli( 'wp performant-linking index' );
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		wpCli( `user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.com --role=subscriber --user_pass=${ PASSWORD }` );
	} );

	test.afterAll( () => {
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
	} );

	const content = () => wpCli( `post get ${ ids.E } --field=post_content` );
	const post = ( request: APIRequestContext, route: string, nonce: string, data: object = {} ) =>
		request.post( `/?rest_route=/performant-linking/v1${ route }`, { headers: { 'X-WP-Nonce': nonce }, data } );

	test( 'a subscriber gets 403, a logged-out request 401, the administrator 409', async ( { browser, baseURL, requestUtils } ) => {
		const change = ( await requestUtils.rest( {
			method: 'POST',
			path: '/performant-linking/v1/links',
			data: { source_id: ids.E, target_id: ids.C, anchor: 'compost heap' },
		} ) ) as { id: number };
		const inserted = content();
		expect( inserted ).toContain( 'compost heap</a>' );

		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, SUBSCRIBER, PASSWORD );
		await page.goto( '/wp-admin/tools.php?page=performant-internal-linking' );
		await expect( page.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();

		const nonceAnswer = await context.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
		expect( nonceAnswer.status(), 'the subscriber has a wp_rest nonce' ).toBe( 200 );
		const nonce = ( await nonceAnswer.text() ).trim();
		const links = await post( context.request, '/links', nonce, { source_id: ids.E, target_id: ids.C, anchor: 'compost heap' } );
		expect( links.status() ).toBe( 403 );
		const undo = await post( context.request, `/changes/${ change.id }/undo`, nonce );
		expect( undo.status() ).toBe( 403 );
		expect( content(), 'E is unchanged' ).toBe( inserted );
		await context.close();

		const visitor = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		expect( ( await visitor.request.get( '/?rest_route=/performant-linking/v1/status' ) ).status() ).toBe( 401 );
		await visitor.close();

		const refused = await requestUtils
			.rest( { method: 'POST', path: '/performant-linking/v1/scan', data: { target_id: ids.F } } )
			.then( () => null, ( error: { code?: string; data?: { status?: number } } ) => error );
		expect( refused?.code ).toBe( 'perflinking_nothing_to_match' );
		expect( refused?.data?.status ).toBe( 409 );

		await requestUtils.rest( { method: 'POST', path: `/performant-linking/v1/changes/${ change.id }/undo` } );
	} );
} );
