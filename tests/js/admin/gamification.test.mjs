/**
 * What the Gamification tab shows and sends (admin-app/src/components/Gamification/gamification.js, task 7.7): its
 * sections and their routes, the checks of each form against the admin API's limits (specs/gamification.md
 * §6.4–§6.8), and the request bodies, which change only what the screen shows.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	adjustmentErrors,
	assetUrl,
	changedRules,
	currencyErrors,
	isSupportedEffect,
	itemBody,
	itemErrors,
	itemForm,
	levelBody,
	levelErrors,
	levelForm,
	parseInteger,
	pointsAfterAssignment,
	questBody,
	questErrors,
	questForm,
	rangeStart,
	routeOf,
	rulesErrors,
	rulesForm,
	SECTION_GROUPS,
	packCodeKey,
	packStepKey,
	PACK_CODES,
	sectionOf,
	splitRules,
	fillTranslations,
	TRANSLATION_LANGUAGES,
	translationsBody,
	translationsErrors,
	translationsForm,
	translationState,
	untranslated,
} from '../../../admin-app/src/components/Gamification/gamification.js';

test( 'the cloud dashboard’s tabs are sections in three groups', () => {
	assert.deepEqual(
		SECTION_GROUPS.map( ( group ) => [
			group.key,
			group.sections.map( ( section ) => section.key ),
		] ),
		[
			[ 'economy', [ 'overview', 'members', 'currency' ] ],
			[ 'earning', [ 'rules', 'levels', 'quests' ] ],
			[ 'spending', [ 'shop', 'packs' ] ],
		]
	);
	assert.equal( sectionOf( undefined ).key, 'overview' );
	assert.equal( sectionOf( 'packs' ).key, 'packs' );
	assert.equal( sectionOf( 'nothing' ).key, 'overview' );
	assert.equal( sectionOf( 'shop' ).key, 'shop' );
	assert.equal( sectionOf( 'quests' ).key, 'quests' );
	assert.deepEqual( routeOf( 'levels', { level: 'new' } ), {
		tab: 'gamification',
		section: 'levels',
		level: 'new',
	} );
} );

test( 'numbers are whole and within bounds', () => {
	assert.equal( parseInteger( ' 42 ', 0, 100 ), 42 );
	assert.equal( parseInteger( '-5', -10, 10 ), -5 );
	for ( const text of [ '', '1.5', '1e3', 'abc', '101', '-1' ] ) {
		assert.equal( parseInteger( text, 0, 100 ), null, text );
	}
	assert.equal( parseInteger( '99999999999999999999', 0, 1e21 ), null );
} );

test( 'the currency needs every name, within the lengths the route takes', () => {
	assert.deepEqual(
		currencyErrors( { name: 'Coins', singularName: 'Coin', symbol: '🪙' } ),
		{}
	);
	assert.deepEqual(
		currencyErrors( {
			name: ' ',
			singularName: 'x'.repeat( 33 ),
			symbol: '123456789',
		} ),
		{
			name: 'gamification.errors.required',
			singularName: 'gamification.errors.too_long',
			symbol: 'gamification.errors.too_long',
		}
	);
} );

test( 'only supported rules are edited, and only changed ones are sent', () => {
	const rules = [
		{
			actionType: 'COMMENT_CREATED',
			xpReward: 150,
			coinReward: 2,
			dailyLimit: 20,
			active: true,
			supported: true,
		},
		{
			actionType: 'POST_CREATED',
			xpReward: 0,
			coinReward: 0,
			dailyLimit: 0,
			active: false,
			supported: false,
		},
		{
			actionType: 'LIKE_GIVEN',
			xpReward: 10,
			coinReward: 0,
			dailyLimit: 50,
			active: true,
			supported: true,
		},
	];
	const { supported, unsupported } = splitRules( rules );
	assert.deepEqual(
		[ supported, unsupported ].map( ( list ) =>
			list.map( ( rule ) => rule.actionType )
		),
		[ [ 'COMMENT_CREATED', 'LIKE_GIVEN' ], [ 'POST_CREATED' ] ]
	);
	const saved = rulesForm( rules );
	assert.deepEqual( Object.keys( saved ), [
		'COMMENT_CREATED',
		'LIKE_GIVEN',
	] );
	const form = {
		...saved,
		LIKE_GIVEN: { ...saved.LIKE_GIVEN, xpReward: '12', active: false },
	};
	assert.deepEqual( changedRules( saved, form ), [
		{
			actionType: 'LIKE_GIVEN',
			xpReward: 12,
			coinReward: 0,
			dailyLimit: 50,
			active: false,
		},
	] );
	assert.deepEqual( rulesErrors( form ), {} );
	assert.deepEqual(
		rulesErrors( {
			...form,
			COMMENT_CREATED: {
				...form.COMMENT_CREATED,
				coinReward: '1000001',
				dailyLimit: '-1',
			},
		} ),
		{
			COMMENT_CREATED: {
				coinReward: 'gamification.errors.whole_number',
				dailyLimit: 'gamification.errors.whole_number',
			},
		}
	);
} );

test( 'a level needs a name and a threshold no other level has', () => {
	const levels = [
		{ _id: 'a', name: 'Novice', minPoints: 0 },
		{ _id: 'b', name: 'Seed', minPoints: 100000 },
	];
	const fresh = levelForm( null, levels );
	assert.equal(
		fresh.minPoints,
		'101000',
		'A new level starts above the highest.'
	);
	assert.deepEqual(
		levelErrors( { ...fresh, name: 'Sprout' }, levels, null ),
		{}
	);
	assert.deepEqual(
		levelErrors( { ...fresh, name: '', minPoints: '0' }, levels, null ),
		{
			name: 'gamification.errors.required',
			minPoints: 'gamification.levels.same_threshold',
		}
	);
	const seed = levelForm( levels[ 1 ] );
	assert.deepEqual(
		levelErrors( seed, levels, 'b' ),
		{},
		'A level keeps its own threshold.'
	);
	assert.deepEqual(
		levelErrors( { ...seed, minPoints: '1.5', order: 'x' }, levels, 'b' ),
		{
			minPoints: 'gamification.errors.whole_number',
			order: 'gamification.errors.whole_number',
		}
	);
	assert.deepEqual(
		levelBody( { ...seed, name: ' Seedling ', description: '' }, 'b' ),
		{
			_id: 'b',
			name: 'Seedling',
			minPoints: 100000,
			description: '',
			avatarFrameUrl: null,
		},
		'No order unless given; the perks stay as stored; no frame is null.'
	);
	const framed = levelForm( {
		...levels[ 1 ],
		avatarFrameUrl: '/gamification/abc.png',
	} );
	assert.equal(
		levelBody( framed, 'b' ).avatarFrameUrl,
		'/gamification/abc.png'
	);
} );

test( 'a quest is checked as the route checks it and keeps what the screen does not show', () => {
	const stored = {
		_id: 'q',
		title: 'Comment 3 times',
		icon: 'forum',
		frequency: 'DAILY',
		active: true,
		criteria: {
			actionType: 'COMMENT_CREATED',
			targetCount: 3,
			metadataFilter: { kind: 'x' },
		},
		rewards: {
			xp: 30,
			coins: 10,
			reputation: 2,
			qualityCheck: { enabled: false },
		},
		order: 4,
	};
	const form = questForm( stored );
	assert.deepEqual( questErrors( form ), {} );
	assert.deepEqual( questBody( { ...form, targetCount: '5' }, stored ), {
		title: 'Comment 3 times',
		description: '',
		icon: 'forum',
		frequency: 'DAILY',
		active: true,
		startDate: null,
		endDate: null,
		criteria: {
			actionType: 'COMMENT_CREATED',
			targetCount: 5,
			metadataFilter: { kind: 'x' },
		},
		rewards: {
			xp: 30,
			coins: 10,
			reputation: 2,
			qualityCheck: { enabled: false },
		},
		order: 4,
	} );
	assert.deepEqual(
		questErrors( {
			...questForm( null ),
			title: '',
			icon: 'Star!',
			actionType: 'STREAK_BONUS',
			targetCount: '0',
			startDate: '2026-12-10T00:00:00.000Z',
			endDate: '2026-12-09T00:00:00.000Z',
		} ),
		{
			title: 'gamification.errors.required',
			icon: 'gamification.quests.icon_invalid',
			actionType: 'gamification.errors.required',
			targetCount: 'gamification.errors.whole_number',
			endDate: 'gamification.quests.end_before_start',
		}
	);
} );

test( 'an adjustment is a whole number of coins other than zero', () => {
	assert.deepEqual(
		adjustmentErrors( { amount: '-20', description: '' } ),
		{}
	);
	for ( const amount of [ '0', '', '2.5', '1000000001' ] ) {
		assert.deepEqual(
			adjustmentErrors( { amount, description: '' } ),
			{ amount: 'gamification.members.amount_invalid' },
			amount
		);
	}
} );

test( 'a level assignment moves the XP into the level’s range, as the route does', () => {
	const levels = [
		{ _id: 'b', minPoints: 100 },
		{ _id: 'a', minPoints: 0 },
		{ _id: 'c', minPoints: 500 },
	];
	assert.equal( pointsAfterAssignment( 20, levels[ 0 ], levels ), 100 );
	assert.equal( pointsAfterAssignment( 700, levels[ 0 ], levels ), 499 );
	assert.equal( pointsAfterAssignment( 250, levels[ 0 ], levels ), 250 );
	assert.equal( pointsAfterAssignment( 9000, levels[ 2 ], levels ), 9000 );
} );

test( 'a range of days ends today', () => {
	const now = new Date( 2026, 0, 5, 15, 30 );
	assert.equal( rangeStart( 7, now ), '2025-12-30' );
	assert.equal( rangeStart( 1, now ), '2026-01-05' );
} );

test( 'a shop item is checked per effect and sends only its effect’s metadata', () => {
	const fresh = itemForm( null );
	assert.equal( fresh.effectType, 'PROFILE_FRAME' );
	assert.deepEqual(
		itemErrors( { ...fresh, name: '', priceCoins: '-1', order: 'x' } ),
		{
			name: 'gamification.errors.required',
			priceCoins: 'gamification.errors.whole_number',
			order: 'gamification.errors.whole_number',
			assetUrl: 'gamification.shop.image_required',
		}
	);
	const frame = {
		...fresh,
		name: ' Gold ring ',
		priceCoins: '25',
		assetUrl: '/gamification/a.png',
		shape: 'SQUARED',
		value: '9999',
		color: 'nope',
	};
	assert.deepEqual(
		itemErrors( frame ),
		{},
		'Other effects’ fields are not checked.'
	);
	assert.deepEqual( itemBody( frame ), {
		name: 'Gold ring',
		description: '',
		icon: '',
		priceCoins: 25,
		effectType: 'PROFILE_FRAME',
		type: 'PERMANENT',
		category: 'COSMETIC',
		active: true,
		metadata: { assetUrl: '/gamification/a.png', shape: 'SQUARED' },
	} );

	const wide = { ...frame, effectType: 'CHAR_LIMIT_INCREASE', value: '5001' };
	assert.deepEqual( itemErrors( wide ), {
		value: 'gamification.errors.whole_number',
	} );
	assert.deepEqual(
		itemBody( { ...wide, value: '120', order: '3' } ).metadata,
		{
			value: 120,
		}
	);
	assert.equal( itemBody( { ...wide, value: '120', order: '3' } ).order, 3 );

	const color = { ...frame, effectType: 'NICKNAME_COLOR' };
	assert.deepEqual( itemErrors( color ), {
		color: 'gamification.shop.color_invalid',
	} );
	assert.deepEqual( itemBody( { ...color, color: '#a1b2c3' } ).metadata, {
		value: '#A1B2C3',
	} );
	const freeze = itemBody( { ...frame, effectType: 'STREAK_FREEZE' } );
	assert.deepEqual( [ freeze.type, freeze.metadata ], [ 'CONSUMABLE', {} ] );
	assert.deepEqual(
		itemBody( { ...frame, effectType: 'UNLOCK_MEDIA_GIF' } ).metadata,
		{ value: true }
	);

	const stored = itemForm( {
		_id: 'i',
		name: 'Teal',
		priceCoins: 5,
		type: 'PERMANENT',
		effectType: 'NICKNAME_COLOR',
		metadata: { value: '#119988' },
		category: 'SOCIAL',
		active: false,
		order: 2,
	} );
	assert.deepEqual(
		[ stored.color, stored.category, stored.active, stored.order ],
		[ '#119988', 'SOCIAL', false, '2' ]
	);
	assert.equal( isSupportedEffect( 'GHOST_MODE' ), false );
	assert.equal( isSupportedEffect( 'STREAK_FREEZE' ), true );
} );

test( 'stored image paths resolve against the asset folder; nothing else does', () => {
	const base = 'https://example.test/wp-content/uploads/quelora-comments/';
	assert.equal(
		assetUrl( '/gamification/a1.png', base ),
		'https://example.test/wp-content/uploads/quelora-comments/gamification/a1.png'
	);
	assert.equal(
		assetUrl( 'https://cdn.example.test/f.png', base ),
		'https://cdn.example.test/f.png'
	);
	for ( const path of [
		'',
		null,
		'/etc/passwd',
		'javascript:alert(1)',
		'/gamification/../x',
	] ) {
		assert.equal( assetUrl( path, base ), '', String( path ) );
	}
} );

test( 'a pack import names its step and explains every reason it gives', () => {
	assert.equal( packStepKey( null ), 'gamification.packs.step.queued' );
	assert.equal(
		packStepKey( { status: 'queued', step: 'scan' } ),
		'gamification.packs.step.queued'
	);
	assert.equal(
		packStepKey( { status: 'queued', step: 'download' } ),
		'gamification.packs.step.download'
	);
	assert.equal(
		packStepKey( { status: 'running', step: 'items' } ),
		'gamification.packs.step.items'
	);
	assert.equal(
		packStepKey( { status: 'running', step: 'other' } ),
		'gamification.packs.step.queued'
	);
	assert.equal(
		packCodeKey( 'link_entry' ),
		'gamification.packs.code.link_entry'
	);
	assert.equal( packCodeKey( 'something_new' ), null );
	assert.equal( packCodeKey( undefined ), null );
	assert.equal( new Set( PACK_CODES ).size, PACK_CODES.length );
} );

test( 'translations are edited per language and sent as the route takes them (task 7.10)', () => {
	assert.deepEqual( TRANSLATION_LANGUAGES, [
		'ar',
		'de',
		'en',
		'es',
		'fr',
		'he',
		'hi',
		'it',
		'ja',
		'pt',
		'ru',
		'zh',
	] );
	const form = translationsForm( 'quest', {
		es: { title: 'Comenta', description: 7 },
		ko: { title: '댓글' },
		de: 'Kommentiere',
	} );
	assert.deepEqual( Object.keys( form ), TRANSLATION_LANGUAGES );
	assert.deepEqual( form.es, { title: 'Comenta', description: '' } );
	assert.deepEqual( form.de, { title: '', description: '' } );
	assert.deepEqual( translationsForm( 'currency', null ).ja, {
		name: '',
		singularName: '',
	} );

	const typed = {
		...form,
		fr: { title: '  Commente ', description: ' ' },
		he: { title: 'x'.repeat( 101 ), description: '' },
	};
	assert.deepEqual( translationsErrors( 'quest', typed ), {
		he: { title: 'gamification.errors.too_long' },
	} );
	assert.deepEqual( translationsErrors( 'quest', form ), {} );
	assert.deepEqual( translationsBody( 'quest', typed ), {
		es: { title: 'Comenta' },
		fr: { title: 'Commente' },
		he: { title: 'x'.repeat( 101 ) },
	} );
	assert.deepEqual(
		translationsBody( 'level', translationsForm( 'level' ) ),
		{}
	);

	const base = { title: 'Comment twice', description: '' };
	assert.equal( translationState( 'quest', form.es, base ), 'complete' );
	assert.equal( translationState( 'quest', form.de, base ), 'none' );
	assert.equal(
		translationState(
			'quest',
			{ title: 'Kommentiere', description: '' },
			{ title: 'Comment', description: 'Twice' }
		),
		'partial'
	);
} );

test( 'automatic translation asks only for the empty texts and keeps what was typed (task 7.10)', () => {
	const form = translationsForm( 'item', {
		es: { name: 'Marco dorado' },
		de: { name: 'Goldrahmen', description: 'Glänzt' },
	} );
	const base = { name: 'Gold frame', description: 'Shines' };
	const requests = untranslated( 'item', form, base, 'en' );
	assert.deepEqual(
		requests.map( ( request ) => request.language ),
		[ 'ar', 'es', 'fr', 'he', 'hi', 'it', 'ja', 'pt', 'ru', 'zh' ],
		'Not the site language, not a language with every text.'
	);
	assert.deepEqual( requests[ 1 ], {
		language: 'es',
		texts: { description: 'Shines' },
	} );
	assert.deepEqual(
		untranslated(
			'item',
			form,
			{ name: 'Gold frame', description: ' ' },
			'fr'
		).find( ( request ) => request.language === 'en' ),
		{ language: 'en', texts: { name: 'Gold frame' } },
		'A field without a base text is not asked for.'
	);

	const typedMeanwhile = {
		...form,
		fr: { name: 'Cadre doré', description: '' },
	};
	const filled = fillTranslations( typedMeanwhile, 'fr', {
		name: 'Cadre en or',
		description: 'Brille',
		icon: 'ignored',
	} );
	assert.deepEqual( filled.fr, {
		name: 'Cadre doré',
		description: 'Brille',
	} );
	assert.equal( filled.es, typedMeanwhile.es );
} );
