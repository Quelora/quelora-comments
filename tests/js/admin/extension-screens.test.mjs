/**
 * The admin screen slot (specs/gamification.md §11.1 item 9; admin-app/src/app/extensionScreens.js): the tabs of
 * the extensions' sections and the screens their scripts register.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	screenOf,
	screenTabs,
} from '../../../admin-app/src/app/extensionScreens.js';

const OWN = [ 'dashboard', 'settings', 'setup' ];

test( 'the sections of the bootstrap become tabs after the app’s own', () => {
	assert.deepEqual(
		screenTabs(
			[
				{ slug: 'rewards', label: 'Rewards', cap: 'manage_options' },
				{ slug: 'leaders', label: 'Leaders', cap: 'moderate_comments' },
			],
			OWN
		),
		[
			{
				slug: 'rewards',
				label: 'Rewards',
				cap: 'manage_options',
				inBar: true,
				extension: true,
			},
			{
				slug: 'leaders',
				label: 'Leaders',
				cap: 'moderate_comments',
				inBar: true,
				extension: true,
			},
		]
	);
} );

test( 'taken, repeated and malformed sections are ignored', () => {
	const tabs = screenTabs(
		[
			{ slug: 'settings', label: 'Mine', cap: 'manage_options' },
			{ slug: 'rewards', label: 'Rewards', cap: 'manage_options' },
			{ slug: 'rewards', label: 'Again', cap: 'manage_options' },
			{ label: 'No slug', cap: 'manage_options' },
			{ slug: 'nocap', label: 'No capability' },
			null,
		],
		OWN
	);

	assert.deepEqual(
		tabs.map( ( tab ) => [ tab.slug, tab.label ] ),
		[ [ 'rewards', 'Rewards' ] ]
	);
	assert.deepEqual( screenTabs( undefined, OWN ), [] );
	assert.deepEqual( screenTabs( 'nonsense', OWN ), [] );
} );

test( 'a screen is the registered object with a mount function', () => {
	const mount = () => undefined;
	const host = {
		QueloraCommentsAdminScreens: {
			rewards: { mount },
			broken: { mount: 'no' },
		},
	};

	assert.equal( screenOf( 'rewards', host ).mount, mount );
	assert.equal( screenOf( 'broken', host ), null );
	assert.equal( screenOf( 'missing', host ), null );
	assert.equal( screenOf( 'toString', host ), null );
	assert.equal( screenOf( 'rewards', {} ), null );
	assert.equal( screenOf( 'rewards', undefined ), null );
} );
