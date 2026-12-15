/**
 * A write is never sent twice (widget change W10): when the server answers with an error or the network fails, the
 * widget reports it and does not repeat the request on its own, which could post a comment twice.
 */
import { test, expect } from '@playwright/test';
import { Visitor } from './lib/browser.mjs';

/**
 * Long enough for the worker's retries of a read (three attempts, half a second apart) to have happened.
 */
const RETRY_WINDOW_MS = 4000;

const CREATE_COMMENT = /\/comments\/[^/]+\/comment$/;

test( 'a comment whose request fails is not sent again', async ( {
	browser,
} ) => {
	const visitor = await Visitor.create( browser, 'a' );
	await visitor.logIn();
	await visitor.openPost();
	await visitor.openThread();

	const failures = [
		( route ) =>
			route.fulfill( {
				status: 503,
				contentType: 'application/json',
				body: '{"message":"Service unavailable"}',
			} ),
		( route ) => route.abort( 'failed' ),
	];
	await visitor.context.route( CREATE_COMMENT, ( route ) =>
		route.request().method() === 'POST'
			? failures[
					visitor.requestsTo( CREATE_COMMENT, 'POST' ).length - 1
				]( route )
			: route.continue()
	);

	for ( const [ index, failure ] of [
		'server error',
		'network error',
	].entries() ) {
		await visitor.page.locator( '#ql-input' ).click();
		await visitor.page.keyboard.press( 'ControlOrMeta+A' );
		await visitor.page.keyboard.type(
			`A comment that fails (${ failure })`
		);
		await visitor.page.locator( '#ql-send' ).click();
		await expect
			.poll( () => visitor.requestsTo( CREATE_COMMENT, 'POST' ).length )
			.toBe( index + 1 );
		await visitor.page.waitForTimeout( RETRY_WINDOW_MS );

		expect(
			visitor.requestsTo( CREATE_COMMENT, 'POST' ),
			`After a ${ failure }`
		).toHaveLength( index + 1 );
	}
	expect( visitor.foreignRequests() ).toEqual( [] );
	await visitor.close();
} );
