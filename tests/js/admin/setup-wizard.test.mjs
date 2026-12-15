/**
 * The setup wizard's rules (admin-app/src/components/Setup/setupWizard.js, specs/admin-ui-porting.md T19): the step
 * a URL names, the form the saved settings pre-fill, each step's checks and what the wizard sends to S3 through
 * api/setup.js.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

const ORIGIN = 'http://example.test';

// The app's HTTP client reads the page's URL and the bootstrap object when it loads.
globalThis.location = {
	href: `${ ORIGIN }/wp-admin/admin.php?page=quelora-comments&tab=setup`,
};
globalThis.window = {
	QueloraCommentsAdmin: {
		restRoot: '/wp-json/quelora/v1/admin/',
		nonce: 'abc123',
	},
};

const {
	initialForm,
	LAST_INPUT_STEP,
	MODES,
	setupFields,
	stepOf,
	STEPS,
	validateStep,
	WORDPRESS_PRESET,
} = await import( '../../../admin-app/src/components/Setup/setupWizard.js' );
const { completeSetup } = await import( '../../../admin-app/src/api/setup.js' );

/**
 * The translator: the key itself.
 *
 * @param {string} key A translation key.
 * @return {string} The key.
 */
const t = ( key ) => key;

const BOOTSTRAP = {
	site: {
		name: 'Example &amp; Co',
		url: 'https://example.test',
		locale: 'es_ES',
	},
};

/**
 * S1's client with a placement.
 *
 * @param {Object} entityConfig `config.entityConfig`.
 * @return {Object} The client.
 */
const client = ( entityConfig ) => ( {
	cid: 'local',
	description: 'Saved label',
	config: { entityConfig },
} );

test( 'four steps; the URL names one from 1, unknown ones open the first', () => {
	assert.deepEqual( STEPS, [ 'basics', 'auth', 'selectors', 'done' ] );
	assert.equal( LAST_INPUT_STEP, 3 );
	assert.equal( stepOf( undefined, false ), 1 );
	assert.equal( stepOf( '2', false ), 2 );
	assert.equal( stepOf( '3', true ), 3 );
	for ( const wrong of [ '0', '5', '-1', 'abc', '' ] ) {
		assert.equal( stepOf( wrong, false ), 1, wrong );
	}
} );

test( 'the last step opens only once the site is set up', () => {
	assert.equal( stepOf( '4', false ), 3 );
	assert.equal( stepOf( '4', true ), 4 );
} );

test( 'the form starts from the saved label and the plugin anchors', () => {
	const form = initialForm(
		client( {
			selector: 'article',
			interactionPlacement: { deterministic: true },
		} ),
		BOOTSTRAP
	);

	assert.deepEqual( form, {
		siteName: 'Saved label',
		siteUrl: 'https://example.test',
		selectorMode: MODES.anchors,
		...WORDPRESS_PRESET,
	} );
} );

test( 'saved theme selectors pre-fill the selectors mode', () => {
	const form = initialForm(
		client( {
			selector: '.post',
			entityIdAttribute: 'data-id',
			interactionPlacement: {
				position: 'inside',
				relativeTo: '.meta',
				deterministic: false,
			},
		} ),
		BOOTSTRAP
	);

	assert.equal( form.selectorMode, MODES.selectors );
	assert.equal( form.entitySelector, '.post' );
	assert.equal( form.entityIdAttribute, 'data-id' );
	assert.equal( form.interactionPosition, 'inside' );
	assert.equal( form.interactionRelativeTo, '.meta' );
} );

test( 'without the saved settings the form starts from WordPress', () => {
	const form = initialForm( null, {
		site: { name: 'x'.repeat( 60 ), url: 'https://example.test' },
	} );

	assert.equal( form.siteName, 'x'.repeat( 50 ) );
	assert.equal( form.selectorMode, MODES.anchors );
	assert.equal( form.entitySelector, 'article' );
} );

test( 'basics need a site name of at most 50 characters', () => {
	const form = initialForm( null, BOOTSTRAP );

	assert.deepEqual( validateStep( 1, form, t ), {} );
	assert.deepEqual( validateStep( 1, { ...form, siteName: '  ' }, t ), {
		siteName: 'setup.basics.err_site_name_required',
	} );
	assert.deepEqual(
		validateStep( 1, { ...form, siteName: 'y'.repeat( 51 ) }, t ),
		{ siteName: 'admin.setup.site_name_too_long' }
	);
} );

test( 'the authentication step asks for nothing', () => {
	assert.deepEqual(
		validateStep(
			2,
			{ ...initialForm( null, BOOTSTRAP ), siteName: '' },
			t
		),
		{}
	);
} );

test( 'theme selectors are checked as in the settings; the anchors need none', () => {
	const form = {
		...initialForm( null, BOOTSTRAP ),
		entitySelector: '',
		entityIdAttribute: ' ',
		interactionRelativeTo: '',
	};

	assert.deepEqual( validateStep( 3, form, t ), {} );
	assert.deepEqual(
		validateStep( 3, { ...form, selectorMode: MODES.selectors }, t ),
		{
			entitySelector: 'setup.selectors.err_selector_required',
			entityIdAttribute: 'client.entity_id_attribute_required',
			interactionRelativeTo: 'client.interaction_relative_to_required',
		}
	);
	assert.deepEqual(
		validateStep(
			3,
			{
				...form,
				selectorMode: MODES.selectors,
				entitySelector: 'div article',
				entityIdAttribute: 'id',
				interactionRelativeTo: '.footer',
			},
			t
		),
		{ entitySelector: 'client.entity_selector_invalid' }
	);
} );

test( 'S3 gets the name and the placement, never the address or a language', async () => {
	let sent = null;
	globalThis.fetch = async ( url, init ) => {
		sent = { url: new URL( url, ORIGIN ), init };
		return new Response(
			JSON.stringify( { success: true, client: { cid: 'local' } } ),
			{ status: 200, headers: { 'Content-Type': 'application/json' } }
		);
	};
	const anchors = { ...initialForm( null, BOOTSTRAP ), siteName: ' Mine ' };

	await completeSetup( 'ignored', setupFields( anchors ) );

	assert.equal( sent.init.method, 'PATCH' );
	assert.equal(
		sent.url.pathname,
		'/wp-json/quelora/v1/admin/client/local/quick-setup'
	);
	assert.equal( sent.init.headers[ 'X-WP-Nonce' ], 'abc123' );
	assert.deepEqual( JSON.parse( sent.init.body ), {
		siteName: 'Mine',
		config: {
			entityConfig: {
				selector: 'article',
				entityIdAttribute: 'id',
				interactionPlacement: {
					position: 'after',
					relativeTo: '.entry-footer',
					deterministic: true,
				},
			},
		},
	} );

	await completeSetup(
		'ignored',
		setupFields( {
			...anchors,
			selectorMode: MODES.selectors,
			entitySelector: ' .post ',
			entityIdAttribute: 'data-id',
			interactionPosition: 'before',
			interactionRelativeTo: '.meta',
		} )
	);

	assert.deepEqual( JSON.parse( sent.init.body ).config.entityConfig, {
		selector: '.post',
		entityIdAttribute: 'data-id',
		interactionPlacement: {
			position: 'before',
			relativeTo: '.meta',
			deterministic: false,
		},
	} );
} );
