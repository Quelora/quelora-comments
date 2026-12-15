/**
 * Prepares the site once per run (tests/e2e/site/setup.php): the suite's must-use plugin, avatars off, users A and B
 * and the admin app's administrators and moderator with a password made for this run, and a new post.
 *
 * First it brings the site's database up to its WordPress: the tests site follows the latest release (`core: null`),
 * and a release that arrives while the environment is running leaves wp-admin on "Database Update Required" until
 * the database is updated. Then it prints the WordPress version under test.
 */
import { wp } from './lib/site.mjs';

/**
 * Updates the database to the installed WordPress, every site's on a network, and returns what WP-CLI said.
 *
 * @return {string} WP-CLI's last line.
 */
function updateDatabase() {
	const multisite =
		wp( [ 'eval', 'echo is_multisite() ? "yes" : "no";' ] )
			.split( '\n' )
			.pop() === 'yes';
	const output = wp( [
		'core',
		'update-db',
		...( multisite ? [ '--network' ] : [] ),
	] );
	return output.split( '\n' ).pop();
}

export default function globalSetup() {
	const database = updateDatabase();
	const run = new Date().toISOString().replace( /\D/g, '' ).slice( 0, 14 );
	const output = wp( [ 'eval-file', 'tests/e2e/site/setup.php', run ] );
	const prepared = JSON.parse( output.split( '\n' ).pop() );
	process.env.QUELORA_E2E_SITE = JSON.stringify( {
		...prepared,
		run,
	} );
	// eslint-disable-next-line no-console
	console.log(
		`WordPress ${ prepared.wordpress } (wp core update-db: ${ database }), post ${ prepared.post.url }`
	);
}
