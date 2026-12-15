/**
 * The Settings tab's sections (admin-app/src/components/Settings/settingsSections.js, specs/admin-ui-porting.md
 * §4.4, decision D117): every section is listed in the navigation, the comment defaults among them, and every
 * `section` parameter the app or an older link has used opens its section.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	SECTION_GROUPS,
	SECTIONS,
	sectionOf,
} from '../../../admin-app/src/components/Settings/settingsSections.js';

/** The `section` values of the settings dialog and the comment defaults dialog before D117. */
const OLD_KEYS = [
	'general',
	'entity',
	'widget',
	'toxicity',
	'moderation',
	'captcha',
	'giphy',
	'translation',
	'defaults',
];

/**
 * The sections added after D117: "Embeds and code" (stage 8, specs/rich-content.md §6.2), "Access protection"
 * (task 6.9, D140), "Push notifications" (stage 9, D141), "Audio" (task 11.3), "Profiles" (task 11.4,
 * D145) and "E-mail notifications" (task 4.12, D155).
 */
const NEW_KEYS = [ 'embeds', 'audio', 'access', 'push', 'profiles', 'email' ];

test( 'every section is in one group of the navigation, none hidden', () => {
	assert.deepEqual(
		SECTION_GROUPS.map( ( group ) => [
			group.labelKey,
			group.sections.map( ( section ) => section.key ),
		] ),
		[
			[
				'admin.settings.group_basics',
				[ 'general', 'entity', 'widget', 'defaults', 'profiles' ],
			],
			[
				'admin.settings.group_security',
				[ 'toxicity', 'moderation', 'captcha', 'access' ],
			],
			[
				'admin.settings.group_content',
				[ 'giphy', 'embeds', 'audio', 'translation' ],
			],
			[ 'admin.settings.group_notifications', [ 'email', 'push' ] ],
		]
	);
	assert.deepEqual(
		[ ...SECTIONS.map( ( section ) => section.key ) ].sort(),
		[ ...OLD_KEYS, ...NEW_KEYS ].sort()
	);
} );

test( 'a section parameter opens its section; none or an unknown one the first', () => {
	for ( const key of [ ...OLD_KEYS, ...NEW_KEYS ] ) {
		assert.equal( sectionOf( key ).key, key );
	}
	assert.equal( sectionOf( undefined ).key, 'general' );
	assert.equal( sectionOf( '' ).key, 'general' );
	assert.equal( sectionOf( 'cors' ).key, 'general' );
} );
