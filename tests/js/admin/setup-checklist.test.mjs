/**
 * The essential setup items (admin-app/src/components/Settings/setupChecklist.js, task 3.16, decision D147; the rule
 * comes from D119): only the essential items make the setup alert, and the optional features never do.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	essentialSetupItems,
	missingSetupItems,
} from '../../../admin-app/src/components/Settings/setupChecklist.js';

/**
 * A site with the given settings modules.
 *
 * @param {Object} config The modules.
 * @return {Object} The site, as S1 returns it.
 */
const site = ( config = {} ) => ( {
	cid: 'local',
	description: 'Site',
	config,
	postConfig: {},
} );

/** Every optional feature on. */
const OPTIONAL_ON = {
	authWidget: { enabled: true },
	captcha: { enabled: true },
	toxicity: { enabled: true },
	translation: { enabled: true },
};

/** Content sources in deterministic mode, the default (D17). */
const ANCHORS = {
	entityConfig: { interactionPlacement: { deterministic: true } },
};

/** Content sources in selector mode with no selector: the essential item missing. */
const NO_SOURCES = {
	entityConfig: {
		selector: '',
		interactionPlacement: { deterministic: false },
	},
};

test( 'the essential items, their names and the sections they open', () => {
	assert.deepEqual(
		essentialSetupItems( site() ).map( ( item ) => [
			item.key,
			item.section,
			item.labelKey,
		] ),
		[ [ 'content_sources', 'entity', 'client.checklist.content_sources' ] ]
	);
} );

test( 'a bare site misses the content sources', () => {
	for ( const client of [ site(), null, undefined, {} ] ) {
		assert.deepEqual(
			missingSetupItems( client ).map( ( item ) => item.key ),
			[ 'content_sources' ]
		);
	}
} );

test( 'content sources count in deterministic mode or with a selector', () => {
	for ( const config of [
		ANCHORS,
		{ entityConfig: { selector: 'article' } },
		{
			entityConfig: {
				selector: '',
				interactionPlacement: { deterministic: true },
			},
		},
	] ) {
		assert.deepEqual( missingSetupItems( site( config ) ), [] );
	}
	assert.equal(
		missingSetupItems( site( { entityConfig: { selector: '  ' } } ) )
			.length,
		1
	);
} );

test( 'the optional features neither complete nor break the setup', () => {
	assert.deepEqual( missingSetupItems( site( ANCHORS ) ), [] );
	assert.deepEqual(
		missingSetupItems( site( { ...ANCHORS, ...OPTIONAL_ON } ) ),
		[]
	);
	assert.deepEqual(
		missingSetupItems( site( { ...NO_SOURCES, ...OPTIONAL_ON } ) ).map(
			( item ) => item.key
		),
		[ 'content_sources' ]
	);
} );
