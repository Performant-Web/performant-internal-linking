import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [
	'/performant-linking/v1', // the namespace's index, which WordPress adds
	'/performant-linking/v1/changes/(?P<id>\\d+)/undo', // POST, #108
	'/performant-linking/v1/dismiss',
	'/performant-linking/v1/index',
	'/performant-linking/v1/jobs/cancel',
	'/performant-linking/v1/links', // POST, #106
	'/performant-linking/v1/links/remove', // POST, #192
	'/performant-linking/v1/links/batch', // POST, #207
	'/performant-linking/v1/post-settings',
	'/performant-linking/v1/scan',
	'/performant-linking/v1/settings',
	'/performant-linking/v1/status',
	'/performant-linking/v1/suggestions', // POST and GET, #98
];
// The routes that change something, and the one that only reads, as [ method, route ].
const ROUTES: [ string, string ][] = [
	[ 'POST', '/performant-linking/v1/index' ],
	[ 'POST', '/performant-linking/v1/jobs/cancel' ],
	[ 'GET', '/performant-linking/v1/status' ],
	[ 'POST', '/performant-linking/v1/scan' ],
	[ 'POST', '/performant-linking/v1/dismiss' ],
	[ 'DELETE', '/performant-linking/v1/dismiss' ],
	[ 'POST', '/performant-linking/v1/settings' ],
	[ 'POST', '/performant-linking/v1/post-settings' ],
	[ 'POST', '/performant-linking/v1/links' ],
	[ 'POST', '/performant-linking/v1/links/remove' ],
	[ 'POST', '/performant-linking/v1/links/batch' ],
	[ 'POST', '/performant-linking/v1/changes/1/undo' ],
	[ 'POST', '/performant-linking/v1/suggestions' ],
	[ 'GET', '/performant-linking/v1/suggestions' ],
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( [ ...found.rest ].sort(), 'REST routes of ours (add them to this spec)' ).toEqual( [ ...REST ].sort() );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	// Anonymous: no cookie, so no user; every route answers 401 and nothing runs. Through ?rest_route=, so
	// the test does not depend on the site's permalinks. The body is valid for every route, as WordPress
	// checks the arguments before the permission callback.
	for ( const [ method, route ] of ROUTES ) {
		test( `${ method } ${ route } refuses an anonymous visitor`, async ( { browser, baseURL } ) => {
			const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			const response = await visitor.request.fetch( `${ baseURL }/?rest_route=${ route }`, { method, data: { post_id: 1, source_id: 1, target_id: 2, anchor: 'a link', blocks: [ { id: 'b1', content: 'text' } ], lines: [ { source_id: 1, anchor: 'a link' } ] } } );
			expect( response.status() ).toBe( 401 );
			await visitor.close();
		} );
	}

	// The administrator's cookie with a wrong nonce is treated as logged out (WordPress ignores the cookie user).
	test( 'POST /performant-linking/v1/index refuses the administrator with a wrong nonce', async ( { page } ) => {
		const response = await page.request.post( '/?rest_route=/performant-linking/v1/index', { headers: { 'X-WP-Nonce': 'wrong-nonce' } } );
		expect( [ 401, 403 ] ).toContain( response.status() );
	} );
} );
