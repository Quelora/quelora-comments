/**
 * The Cloud tab's logic (admin-app/src/components/Cloud/cloud.js, task 5.9): its sections per mode, the guided move's
 * steps read from the site, the checklist, the acknowledgements kept in the browser, the upload's slices, the
 * promotion links without tracking (decision D101) and the app shell's one notice.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

const {
	checklistSummary,
	cloudLinks,
	cloudUnavailable,
	cloudUnchecked,
	earlyChecks,
	enterpriseModules,
	failureOf,
	flowState,
	inLanguage,
	isPlainLink,
	isVerificationToken,
	nextSlice,
	percent,
	planOf,
	readAcknowledged,
	resumesUpload,
	sectionGroups,
	sectionOf,
	skippedSummary,
	shellNotice,
	tenantReadOnly,
	tenantSuspended,
	testOutcome,
	writeAcknowledged,
} = await import( '../../../admin-app/src/components/Cloud/cloud.js' );
const { default: buildLinks } =
	await import( '../../../admin-app/src/app/cloudLinks.js' );

/**
 * The section keys of a mode, by group.
 *
 * @param {string} mode The mode.
 * @return {Array<Array<string>>} The keys.
 */
const keys = ( mode ) =>
	sectionGroups( mode ).map( ( group ) =>
		group.sections.map( ( section ) => section.key )
	);

/**
 * A migration as `GET /cloud/migration` answers it.
 *
 * @param {string}                 mode   The mode.
 * @param {Object<string, string>} steps  Step id → status.
 * @param {Array<Object>}          checks The checks.
 * @return {Object} The migration.
 */
const migration = ( mode, steps = {}, checks = [] ) => ( {
	mode,
	steps: Object.entries( steps ).map( ( [ id, status ] ) => ( {
		id,
		status,
	} ) ),
	checks,
} );

test( 'the move is offered until cloud mode, the import outside the move', () => {
	assert.deepEqual( keys( 'local' ), [
		[ 'overview', 'connection' ],
		[ 'move', 'import' ],
	] );
	assert.deepEqual( keys( 'migrating' ), [
		[ 'overview', 'connection' ],
		[ 'move' ],
	] );
	assert.deepEqual( keys( 'cloud' ), [
		[ 'overview', 'connection' ],
		[ 'import' ],
	] );
	assert.equal(
		sectionGroups( 'cloud' )[ 1 ].sections[ 0 ].labelKey,
		'cloud.import.title_back',
		'In cloud mode the import is the way back.'
	);
	assert.equal( sectionOf( 'move', 'cloud' ).key, 'overview' );
	assert.equal( sectionOf( 'import', 'migrating' ).key, 'overview' );
	assert.equal( sectionOf( undefined, 'local' ).key, 'overview' );
	assert.equal( sectionOf( 'move', 'local' ).key, 'move' );
} );

test( 'the guided move resumes at the step the site reports', () => {
	const current = ( ...args ) => flowState( ...args ).current;

	assert.equal( current( null ), 'account', 'Nothing yet.' );
	assert.equal( current( migration( 'local' ), true ), 'connect' );
	assert.equal(
		current(
			migration( 'local', { connect: 'pending' }, [
				{ id: 'connection', status: 'pass' },
			] )
		),
		'connect',
		'Connected: an account exists; the test is still needed.'
	);
	assert.equal(
		current( migration( 'local', { connect: 'done' } ), true ),
		'checklist'
	);
	assert.equal(
		current(
			migration( 'migrating', { connect: 'done', export: 'running' } )
		),
		'package'
	);
	assert.equal(
		current(
			migration( 'migrating', {
				connect: 'done',
				export: 'done',
				upload: 'running',
			} )
		),
		'package',
		'The upload is part of the package step.'
	);
	assert.equal(
		current(
			migration( 'migrating', {
				connect: 'done',
				export: 'done',
				upload: 'done',
			} )
		),
		'switch'
	);
	const cloud = flowState( migration( 'cloud' ) );
	assert.equal( cloud.current, null );
	assert.ok( cloud.steps.every( ( step ) => step.done ) );
} );

test( 'the checklist shows the early checks and needs every warning acknowledged', () => {
	const checks = [
		{ id: 'migration', status: 'fail', code: 'not_migrating' },
		{ id: 'connection', status: 'pass', code: null },
		{ id: 'privacy', status: 'warn', code: 'privacy_unavailable' },
		{ id: 'export', status: 'fail', code: 'export_missing' },
	];
	const early = earlyChecks( checks );

	assert.deepEqual(
		early.map( ( check ) => check.id ),
		[ 'connection', 'privacy' ],
		'The move and the package are checked at the switch.'
	);
	assert.deepEqual( checklistSummary( early ), {
		blockers: [],
		warnings: [ 'privacy_unavailable' ],
		allowed: false,
	} );
	assert.equal(
		checklistSummary( early, [ 'privacy_unavailable' ] ).allowed,
		true
	);
	assert.deepEqual( checklistSummary( checks ).blockers, [
		'not_migrating',
		'export_missing',
	] );
} );

test( 'what Quelora Cloud skipped is summed per collection, its reasons grouped', () => {
	assert.deepEqual( skippedSummary( null ), {
		total: 0,
		collections: [],
		reasons: [],
	} );
	assert.deepEqual(
		skippedSummary( {
			collections: {
				profiles: { inserted: 5, skipped: 2 },
				comments: { inserted: 1, skipped: 4000 },
				posts: { inserted: 3, skipped: 0 },
			},
			skipped: [
				{ collection: 'profiles', reason: 'duplicate_key' },
				{ collection: 'comments', reason: 'not_in_tenant' },
				{ collection: 'comments', reason: 'duplicate_key' },
				{ collection: 'comments' },
			],
		} ),
		{
			total: 4002,
			collections: [
				[ 'profiles', 2 ],
				[ 'comments', 4000 ],
			],
			reasons: [
				[ 'duplicate_key', 2 ],
				[ 'not_in_tenant', 1 ],
				[ 'unknown', 1 ],
			],
		}
	);
} );

test( 'acknowledgements are kept per site in the browser', () => {
	const items = new Map();
	const storage = {
		getItem: ( key ) => ( items.has( key ) ? items.get( key ) : null ),
		setItem: ( key, value ) => items.set( key, value ),
		removeItem: ( key ) => items.delete( key ),
	};

	assert.deepEqual( readAcknowledged( storage, 'QU-A' ), [] );
	writeAcknowledged( storage, 'QU-A', [ 'privacy_unavailable' ] );
	assert.deepEqual( readAcknowledged( storage, 'QU-A' ), [
		'privacy_unavailable',
	] );
	assert.deepEqual( readAcknowledged( storage, 'QU-B' ), [] );
	writeAcknowledged( storage, 'QU-A', [] );
	assert.equal( items.size, 0 );

	items.set( 'qlc-cloud-acknowledged-QU-C', '{not json' );
	assert.deepEqual( readAcknowledged( storage, 'QU-C' ), [] );
	assert.deepEqual( readAcknowledged( null, 'QU-A' ), [] );
	const refusing = {
		setItem: () => {
			throw new Error( 'QuotaExceededError' );
		},
	};
	assert.doesNotThrow( () =>
		writeAcknowledged( refusing, 'QU-A', [ 'cors_at_switch' ] )
	);
} );

test( 'an upload goes in slices and resumes with the same file', () => {
	assert.deepEqual( nextSlice( 10, 0, 4 ), { start: 0, end: 4 } );
	assert.deepEqual( nextSlice( 10, 8, 4 ), { start: 8, end: 10 } );
	assert.equal( nextSlice( 10, 10, 4 ), null );
	assert.deepEqual( nextSlice( 3, undefined, 0 ), { start: 0, end: 1 } );

	const run = { status: 'uploading', file: 'site.zip', size: 10 };
	assert.equal( resumesUpload( { name: 'site.zip', size: 10 }, run ), true );
	assert.equal( resumesUpload( { name: 'site.zip', size: 11 }, run ), false );
	assert.equal(
		resumesUpload(
			{ name: 'site.zip', size: 10 },
			{ ...run, status: 'ready' }
		),
		false
	);
	assert.equal( percent( { done: 1, total: 3 } ), 33 );
	assert.equal( percent( { done: 5, total: 3 } ), 100 );
	assert.equal( percent( { done: 0, total: 0 } ), null );
} );

test( 'promotion links carry no tracking (decision D101)', () => {
	assert.equal( isPlainLink( 'https://cloud.example.test/plans' ), true );
	for ( const url of [
		'https://cloud.example.test/plans?utm_source=wordpress',
		'https://cloud.example.test/plans?ref=plugin',
		'https://cloud.example.test/plans?',
		'https://cloud.example.test/plans#from-plugin',
		'http://cloud.example.test/plans',
		'https://user:secret@cloud.example.test/plans',
		'javascript:alert(1)',
		'',
		null,
	] ) {
		assert.equal( isPlainLink( url ), false, String( url ) );
	}
	assert.deepEqual(
		cloudLinks( {
			productUrl: 'https://cloud.example.test/',
			signUpUrl: 'https://cloud.example.test/sign-up?utm_medium=plugin',
		} ),
		{ productUrl: 'https://cloud.example.test/', signUpUrl: null }
	);
	for ( const url of Object.values( buildLinks ) ) {
		assert.ok(
			url === '' || isPlainLink( url ),
			`The build's link ${ url } is plain.`
		);
	}
} );

test( "the sign-up page comes from the availability switch, in the administrator's language (decision D165)", () => {
	const switchOpen = {
		available: true,
		signUpUrl: 'https://comments.quelora.org/en/sign-up',
		checked: true,
	};
	const empty = { productUrl: '', signUpUrl: '' };
	assert.equal(
		cloudLinks( empty, switchOpen, 'es' ).signUpUrl,
		'https://comments.quelora.org/es/sign-up'
	);
	assert.equal(
		cloudLinks( empty, switchOpen, 'pt-BR' ).signUpUrl,
		'https://comments.quelora.org/pt/sign-up'
	);
	for ( const language of [ 'en', 'en-US', 'ja', 'he', '' ] ) {
		assert.equal(
			cloudLinks( empty, switchOpen, language ).signUpUrl,
			'https://comments.quelora.org/en/sign-up',
			language
		);
	}
	// The build's link comes first; a switch link that is not plain is left out.
	assert.equal(
		cloudLinks(
			{ productUrl: '', signUpUrl: 'https://cloud.example.test/join' },
			switchOpen,
			'es'
		).signUpUrl,
		'https://cloud.example.test/join'
	);
	assert.equal(
		cloudLinks(
			empty,
			{
				...switchOpen,
				signUpUrl: 'https://comments.quelora.org/en/sign-up?ref=x',
			},
			'es'
		).signUpUrl,
		null
	);
	assert.equal( cloudLinks( empty, null, 'es' ).signUpUrl, null );
	// Only a path that starts with the English segment changes.
	assert.equal(
		inLanguage( 'https://comments.quelora.org/sign-up/en/', 'fr' ),
		'https://comments.quelora.org/sign-up/en/'
	);
	assert.equal(
		inLanguage( 'https://comments.quelora.org/en/sign-up', 'de_DE' ),
		'https://comments.quelora.org/de/sign-up'
	);
} );

test( 'the Cloud tab tells a closed cloud from an open or unknown one (decision D165)', () => {
	assert.equal(
		cloudUnavailable( { availability: { available: false } } ),
		true
	);
	assert.equal(
		cloudUnavailable( {
			availability: { available: false, checked: true },
		} ),
		true
	);
	assert.equal(
		cloudUnavailable( { availability: { available: true } } ),
		false
	);
	assert.equal( cloudUnavailable( { availability: null } ), false );
	assert.equal( cloudUnavailable( null ), false );
} );

test( 'an answer nobody asked for is neither a closed nor an open cloud: the tab offers to ask', () => {
	const unasked = { availability: { available: false, checked: false } };
	assert.equal( cloudUnchecked( unasked ), true );
	assert.equal( cloudUnavailable( unasked ), false );
	// A kept answer, open or closed, and a connected site (never asked, never cut off) are not waiting for the click.
	assert.equal(
		cloudUnchecked( { availability: { available: false, checked: true } } ),
		false
	);
	assert.equal(
		cloudUnchecked( { availability: { available: true, checked: true } } ),
		false
	);
	assert.equal(
		cloudUnchecked( { availability: { available: true, checked: false } } ),
		false
	);
	assert.equal( cloudUnchecked( { availability: null } ), false );
	assert.equal( cloudUnchecked( null ), false );
} );

test( 'the shell shows one notice: the cloud refusal, then what is new, then the promotion', () => {
	const admin = {
		caps: { manage_options: true },
		mode: 'local',
		cloudOpen: true,
		configured: true,
		notices: {
			promotionDismissed: false,
			whatsNew: { unseen: false },
		},
	};
	const id = ( bootstrap, tab = 'dashboard', dismissed = {} ) =>
		shellNotice( { bootstrap, tab, dismissed } )?.id ?? null;

	assert.equal( id( admin ), 'cloud-promotion' );
	assert.equal( id( admin, 'posts' ), null, 'The Dashboard tab only.' );
	assert.equal(
		id( { ...admin, cloudOpen: false } ),
		null,
		'Not while Quelora Cloud takes no new site, or before the Cloud tab learned it does (D165).'
	);
	assert.equal( id( { ...admin, cloudOpen: undefined } ), null );
	assert.equal( id( admin, 'dashboard', { 'cloud-promotion': true } ), null );
	assert.equal(
		id( {
			...admin,
			notices: { ...admin.notices, promotionDismissed: true },
		} ),
		null,
		'Dismissed for good.'
	);
	assert.equal( id( { ...admin, caps: { manage_options: false } } ), null );
	assert.equal( id( { ...admin, configured: false } ), null );
	assert.equal( id( { ...admin, mode: 'migrating' } ), null );
	assert.equal( id( { ...admin, mode: 'cloud' } ), null );
	assert.equal( id( { ...admin, notices: undefined } ), null );

	const due = {
		...admin,
		cloudOpen: false,
		notices: { ...admin.notices, reviewDue: true },
	};
	assert.equal( id( due ), 'review' );
	assert.equal( id( due, 'posts' ), null, 'The Dashboard tab only.' );
	assert.equal( id( due, 'dashboard', { review: true } ), null );
	assert.equal( id( { ...due, caps: { manage_options: false } } ), null );
	assert.equal(
		id( { ...due, cloudOpen: true } ),
		'cloud-promotion',
		'One notice at a time.'
	);

	const updated = {
		...admin,
		notices: { ...admin.notices, whatsNew: { unseen: true } },
	};
	assert.equal( id( updated, 'posts' ), 'whats-new' );
	assert.equal(
		id( updated, 'dashboard', { 'whats-new': true } ),
		'cloud-promotion'
	);
	assert.equal(
		id( { ...updated, mode: 'cloud', cloudProblem: 'quelora_cloud_auth' } ),
		'cloud-problem'
	);
	assert.equal(
		id( {
			...updated,
			mode: 'cloud',
			cloudProblem: 'quelora_cloud_auth',
			caps: { manage_options: false },
		} ),
		'whats-new',
		'Moderators cannot fix the connection.'
	);
	const suspended = {
		...updated,
		mode: 'cloud',
		cloudSuspended: true,
		cloudProblem: 'quelora_cloud_auth',
	};
	assert.equal(
		id( suspended ),
		'cloud-suspended',
		'First: every screen fails.'
	);
	assert.equal(
		id( { ...suspended, caps: { manage_options: false } } ),
		'cloud-suspended',
		'Moderators see why their screens fail.'
	);
	assert.equal(
		id( { ...suspended, mode: 'local' }, 'posts' ),
		'whats-new',
		'Only in cloud mode.'
	);
	const readOnly = { ...updated, mode: 'cloud', cloudReadOnly: true };
	assert.equal(
		id( readOnly ),
		'cloud-read-only',
		'Before what is new: readers cannot comment.'
	);
	assert.equal(
		shellNotice( { bootstrap: readOnly, tab: 'posts' } ).kind,
		'warning'
	);
	assert.equal(
		id( { ...readOnly, caps: { manage_options: false } } ),
		'cloud-read-only',
		'Moderators see why no new comments arrive.'
	);
	assert.equal(
		id( readOnly, 'posts', { 'cloud-read-only': true } ),
		'cloud-read-only',
		'It cannot be dismissed.'
	);
	assert.equal(
		id( { ...readOnly, cloudProblem: 'quelora_cloud_auth' } ),
		'cloud-problem',
		'An error first.'
	);
	assert.equal(
		id( { ...readOnly, cloudSuspended: true } ),
		'cloud-suspended'
	);
	assert.equal(
		id( { ...readOnly, mode: 'local' }, 'posts' ),
		'whats-new',
		'Only in cloud mode.'
	);
} );

test( 'the plan and the tenant are read defensively', () => {
	assert.equal( planOf( {} ), null );
	assert.equal( planOf( null ), null );
	assert.deepEqual(
		planOf( {
			plan: {
				modules: [ 'surveys', 3, 'liveMode' ],
				limits: { sites_max: 3, bad: -1, float: 1.5, text: '2' },
			},
		} ),
		{ modules: [ 'surveys', 'liveMode' ], limits: [ [ 'sites_max', 3 ] ] }
	);
	assert.deepEqual( planOf( { plan: { limits: [] } } ), {
		modules: [],
		limits: [],
	} );
	assert.equal(
		tenantSuspended( { tenant: { status: 'suspended' } } ),
		true
	);
	assert.equal( tenantSuspended( { tenant: { status: 'active' } } ), false );
	assert.equal( tenantSuspended( null ), false );
	assert.equal(
		tenantSuspended( { tenant: { status: 'read_only' } } ),
		false,
		'Read-only is not a suspension.'
	);
	assert.equal( tenantReadOnly( { tenant: { status: 'read_only' } } ), true );
	assert.equal( tenantReadOnly( { tenant: { status: 'active' } } ), false );
	assert.equal(
		tenantReadOnly( { tenant: { status: 'suspended' } } ),
		false
	);
	assert.equal( tenantReadOnly( null ), false );
} );

test( 'enterprise modules and failures are read defensively', () => {
	assert.deepEqual(
		enterpriseModules( {
			enterpriseModules: [ 'sso', '', 3, 'audit' ],
		} ),
		[ 'sso', 'audit' ]
	);
	assert.deepEqual( enterpriseModules( null ), [] );
	assert.deepEqual(
		failureOf( {
			response: { data: { code: 'blocked', error: 'Blocked.' } },
		} ).code,
		'blocked'
	);
	assert.deepEqual( failureOf( new Error( 'offline' ) ), {
		code: null,
		text: null,
		data: {},
	} );
} );

test( 'a test whose only failure is CORS is enough for the move, as the checklist reads it', () => {
	const steps = ( cors, token = 'pass' ) => [
		{ id: 'whoami', status: 'pass' },
		{ id: 'config', status: 'pass' },
		{ id: 'cors', status: cors },
		{ id: 'token', status: token },
	];
	assert.equal(
		testOutcome( { complete: true, steps: steps( 'pass' ) } ),
		'complete'
	);
	assert.equal(
		testOutcome( { complete: false, steps: steps( 'skip' ) } ),
		'success'
	);
	assert.equal( testOutcome( { steps: steps( 'fail' ) } ), 'cors_at_switch' );
	assert.equal( testOutcome( { steps: steps( 'fail', 'fail' ) } ), 'failed' );
	assert.equal( testOutcome( null ), 'success' );
} );

test( 'a site verification token follows the server rule (decision D156)', () => {
	for ( const token of [
		'a'.repeat( 22 ),
		'Z'.repeat( 64 ),
		'abc-DEF_123-abc-DEF_123',
	] ) {
		assert.equal( isVerificationToken( token ), true, token );
	}
	for ( const value of [
		'a'.repeat( 21 ),
		'a'.repeat( 65 ),
		`${ 'a'.repeat( 22 ) }=`,
		`abc+def/${ 'a'.repeat( 20 ) }`,
		` ${ 'a'.repeat( 22 ) }`,
		'',
		null,
		undefined,
	] ) {
		assert.equal( isVerificationToken( value ), false, String( value ) );
	}
} );
