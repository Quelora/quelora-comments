/**
 * Runs the shared normalizer vectors against normalize.mjs (the PHP Normalizer runs the same file).
 * Run with: npm run test:js:contract (named so ESLint does not take it for a Vitest file).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { makeNormalizer } from './normalize.mjs';

const vectors = JSON.parse(
	readFileSync(
		new URL( '../normalizer-vectors.json', import.meta.url ),
		'utf8'
	)
);

for ( const vector of vectors ) {
	test( vector.name, () => {
		assert.deepEqual(
			makeNormalizer( vector.context )( vector.input ),
			vector.expected
		);
	} );
}

test( 'object key order is kept in the output', () => {
	const output = makeNormalizer()( { b: 1, a: 2 } );
	assert.deepEqual( Object.keys( output ), [ 'b', 'a' ] );
} );
