/**
 * The end-to-end site: WP-CLI inside its wp-env environment, and what the global setup prepared there.
 */
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
	closeSync,
	existsSync,
	mkdirSync,
	openSync,
	statSync,
	unlinkSync,
} from 'node:fs';
import { homedir, tmpdir, userInfo } from 'node:os';
import { basename, dirname, join, posix, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath( new URL( '../../../', import.meta.url ) );

/**
 * The wp-env config of the site under test.
 */
export const WP_ENV_CONFIG =
	process.env.QUELORA_E2E_WP_ENV || '.wp-env.tests.json';

/**
 * WP-CLI's working folder in that environment, relative to WordPress's: one that holds `tests/`. The plugin's folder
 * on the sites that mount the checkout; tests/release/run.sh moves it for a site where the plugin was installed from
 * the release zip, which has no `tests/`.
 */
const WP_CWD =
	process.env.QUELORA_E2E_WP_CWD || 'wp-content/plugins/quelora-comments';

/**
 * The md5 of a string, in hex, as wp-env hashes its config's path.
 *
 * @param {string} text The string.
 * @return {string} The hash.
 */
function md5( text ) {
	return createHash( 'md5' ).update( text ).digest( 'hex' );
}

/**
 * The name of the running `cli` container of WP_ENV_CONFIG's environment, or null when there is none to reach.
 *
 * wp-env (12.x, lib/config/load-config.js and get-cache-directory.js) keeps each config's Docker Compose project in
 * a folder of its home (WP_ENV_HOME, else `~/wp-env` where /snap exists, else `~/.wp-env`): the md5 of the config's
 * absolute path when such a folder exists from an older wp-env, otherwise `wp-env-<project folder>-<variant>-<first
 * eight characters of that md5>`, the variant being the config's name between `.wp-env.` and `.json`. Docker
 * Compose names the project after that folder, and the service's container `<project>-cli-1`.
 *
 * @return {?string} The container's name.
 */
function cliContainer() {
	const config = resolve( ROOT, WP_ENV_CONFIG );
	let home = resolve(
		homedir(),
		existsSync( '/snap' ) ? 'wp-env' : '.wp-env'
	);
	if ( process.env.WP_ENV_HOME ) {
		home = resolve( process.env.WP_ENV_HOME );
	}
	let folder = md5( config );
	if ( ! existsSync( resolve( home, folder ) ) ) {
		const name = basename( config, '.json' );
		const variant = (
			name === '.wp-env' ? '' : name.replace( /^\.wp-env\./, '' )
		)
			.replace( /[^a-zA-Z0-9._]+/g, '-' )
			.replace( /^-+|-+$/g, '' );
		folder = [
			'wp-env',
			basename( dirname( config ) ),
			...( variant ? [ variant ] : [] ),
			folder.slice( 0, 8 ),
		].join( '-' );
	}
	// Docker Compose's own normalization of a project name taken from a folder.
	const container = `${ folder
		.toLowerCase()
		.replace( /[^a-z0-9_-]/g, '' ) }-cli-1`;
	try {
		const running = execFileSync(
			'docker',
			[ 'inspect', '--format', '{{.State.Running}}', container ],
			{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
		).trim();
		return running === 'true' ? container : null;
	} catch {
		return null;
	}
}

/** The container once looked up: undefined before, null when WP-CLI goes through `wp-env run`. */
let container;

/**
 * The command that runs WP-CLI in the site's environment, from WP_CWD.
 *
 * `docker exec` in the environment's `cli` container, as the host's user, as `wp-env run cli` does through
 * `docker compose exec`, but without starting Node and wp-env for each call (about 0.7 s a call instead of 2.2 s).
 * `wp-env run` when the container cannot be found, such as when Docker names it otherwise.
 *
 * @return {string[]} The command and its arguments before WP-CLI's.
 */
function wpCommand() {
	if ( container === undefined ) {
		container = cliContainer();
	}
	if ( container ) {
		const { uid, gid } = userInfo();
		return [
			'docker',
			'exec',
			'--workdir',
			// The folder `wp-env run --env-cwd` resolves.
			posix.resolve(
				'/var/www/html',
				WP_CWD.trim().replace( /^'|'$/g, '' )
			),
			'--user',
			`${ uid === -1 ? 1000 : uid }:${ gid === -1 ? 1000 : gid }`,
			container,
			'wp',
		];
	}
	return [
		'npx',
		'wp-env',
		'run',
		'cli',
		`--config=${ WP_ENV_CONFIG }`,
		`--env-cwd=${ WP_CWD }`,
		'wp',
	];
}

/**
 * Runs WP-CLI in the site's wp-env environment, from WP_CWD, and returns its output.
 *
 * @param {string[]}               args  WP-CLI arguments.
 * @param {Object<string, string>} [env] Environment variables for WP-CLI, passed to `docker exec` by name only, so
 *                                       their values (a connection string) are never on a command line.
 * @return {string} What WP-CLI printed.
 */
export function wp( args, env = {} ) {
	const [ command, ...prefix ] = wpCommand();
	const names = Object.keys( env );
	if ( names.length > 0 && command !== 'docker' ) {
		throw new Error(
			'Environment variables need the cli container (docker exec).'
		);
	}
	const exec = names.flatMap( ( name ) => [ '--env', name ] );
	return execFileSync(
		command,
		[ ...prefix.slice( 0, 1 ), ...exec, ...prefix.slice( 1 ), ...args ],
		{
			cwd: ROOT,
			encoding: 'utf8',
			env: { ...process.env, ...env },
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		}
	).trim();
}

/**
 * The tag of tests that change or read what the whole site shares (playwright.config.mjs runs them alone, after the
 * others): site options, the plugin's settings and job switches, the run's post, the default category's archive.
 * Tests that only make posts, members and comments of their own, or change their own user, need none.
 */
export const GLOBAL_STATE = { tag: '@global-state' };

/**
 * What the global setup prepared: `{ wordpress, post: { id, url }, users, password }`, `users` holding `a`, `b`,
 * `admin`, `moderator`, `admin-prefs` and `admin-rtl` (tests/e2e/site/setup.php), each `{ login, id }`. Passed to
 * the test workers through the environment, as Playwright documents.
 *
 * @return {Object} The site.
 */
export function site() {
	const prepared = process.env.QUELORA_E2E_SITE;
	if ( ! prepared ) {
		throw new Error( 'The global setup did not run.' );
	}
	return JSON.parse( prepared );
}

/** The folder of the login locks, shared by the workers of every suite on this machine. */
const LOGIN_LOCKS = join( tmpdir(), 'quelora-e2e-logins' );

/**
 * Runs a login of a user of the site with no other login of the same user at the same time, in any worker.
 *
 * WordPress keeps a user's sessions in one user meta value (`session_tokens`), which each login reads, extends and
 * writes back. Two logins of one user at once can each write the list without the other's new session, and the
 * browser whose session is lost is sent to the login form on its next page. Spec files run in parallel and log in
 * the same test users, so their logins take turns, per site and user, through a lock file created exclusively.
 *
 * @template T
 * @param {string}                 login The user's login.
 * @param {function(): Promise<T>} logIn The login, done once its redirect has arrived.
 * @return {Promise<T>} What the login returned.
 */
export async function oneLoginAtATime( login, logIn ) {
	const url = process.env.QUELORA_E2E_URL || 'http://localhost:8889';
	const lock = join(
		LOGIN_LOCKS,
		createHash( 'md5' ).update( `${ url } ${ login }` ).digest( 'hex' )
	);
	mkdirSync( LOGIN_LOCKS, { recursive: true } );
	const deadline = Date.now() + 60 * 1000;
	for (;;) {
		try {
			closeSync( openSync( lock, 'wx' ) );
			break;
		} catch ( error ) {
			if ( error.code !== 'EEXIST' ) {
				throw error;
			}
		}
		try {
			// Left by a worker that stopped during a login: no login takes this long.
			if ( Date.now() - statSync( lock ).mtimeMs > 30 * 1000 ) {
				unlinkSync( lock );
			}
		} catch {
			// Released in the meantime.
		}
		if ( Date.now() > deadline ) {
			throw new Error(
				`Waited 60 s for another login of ${ login } to end.`
			);
		}
		await new Promise( ( done ) => setTimeout( done, 100 ) );
	}
	try {
		return await logIn();
	} finally {
		try {
			unlinkSync( lock );
		} catch {
			// Removed as stale by another worker.
		}
	}
}
