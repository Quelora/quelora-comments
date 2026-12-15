/**
 * Fails when a script the plugin enqueues outgrows its budget (specs/admin-ui-porting.md T21): the admin app's
 * initial script, which wp-admin downloads before the app can paint (its sections, languages, dialogs and charts are
 * chunks loaded on demand), and the post editor scripts (the panel, the meta box and the blocks' script), which load
 * with every post editor.
 *
 * Sizes are gzip-compressed with zlib's default level, as web servers serve them. Run it after `npm run build`:
 * `node tools/check-bundle-budget.mjs` (part of `npm run verify`).
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';

const BUILD = fileURLToPath( new URL( '../build/', import.meta.url ) );

/** Budgets in bytes, gzip-compressed. */
const BUDGETS = {
	'admin-app.js': 350 * 1024,
	'editor-panel.js': 10 * 1024,
	'editor-metabox.js': 10 * 1024,
	'blocks.js': 10 * 1024,
};

const kb = ( bytes ) => `${ ( bytes / 1024 ).toFixed( 1 ) } KB`;

let failed = false;
for ( const [ file, budget ] of Object.entries( BUDGETS ) ) {
	const source = readFileSync( BUILD + file );
	const gzip = gzipSync( source ).length;
	const over = gzip > budget;
	failed ||= over;
	console.log(
		`${ over ? 'OVER' : 'ok  ' } build/${ file }: ${ kb(
			source.length
		) } minified, ${ kb( gzip ) } gzip (budget ${ kb( budget ) } gzip)`
	);
}

if ( failed ) {
	console.error(
		'A script is over its budget: move what it does not need at first paint into a chunk loaded on demand.'
	);
	process.exit( 1 );
}
