/**
 * The outside services of the scenario's second run (tests/e2e/scenario.spec.mjs): captcha, toxicity scoring, the
 * language model and the notification e-mails turned on through the admin API, as the settings screens save them,
 * with nothing leaving the machine.
 *
 * - The site answers every provider request with a recorded answer (tests/e2e/site/mu-plugin.php) and lists it in
 *   the `quelora_e2e_outbound` option; it catches every e-mail in `quelora_e2e_mails`.
 * - The language model is asked through WordPress's AI Client, whose provider on the site is one that lives in the
 *   tests. A WordPress older than 7.0 has no AI Client: there the AI moderation asks nothing and lets every text
 *   pass (hasAiClient()).
 * - The browsers get Cloudflare Turnstile's script from the test, never from Cloudflare: a stand-in with Turnstile's
 *   client API that answers each challenge with Cloudflare's dummy token, as its test site keys do.
 */
import { expect } from '@playwright/test';
import { APP_PATH, logIn } from './admin.mjs';
import { wp } from './site.mjs';

/**
 * Cloudflare's documented test keys (developers.cloudflare.com/turnstile/troubleshooting/testing/): a site key whose
 * challenge always passes, a secret key that accepts the dummy token, and that token.
 */
export const TURNSTILE = {
	siteKey: '1x00000000000000000000AA',
	secretKey: '1x0000000000000000000000000000000AA',
	token: 'XXXX.DUMMY.TOKEN.XXXX',
	script: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
};

/** Words that make the recorded providers refuse a text (tests/e2e/site/mu-plugin.php). */
export const TOXIC = 'e2e-toxic';
export const INSULT = 'e2e-insult';

/** The name of the tests' AI provider, as the token usage records it (FakeAiProvider::NAME). */
export const AI_PROVIDER = 'Tests AI';

/** The service the language model's requests are listed under. */
export const AI_CLIENT = 'ai-client';

/** What the providers' recorded refusals make the API answer. */
export const BLOCKED =
	'Your comment has been blocked due to inappropriate content.';
export const INSULT_REASON = 'The comment insults another reader.';

/** The options the run changes, and the lists of the site's stand-ins. */
const OPTIONS = [ 'quelora_settings', 'quelora_post_config' ];
const OUTBOUND = 'quelora_e2e_outbound';
const MAILS = 'quelora_e2e_mails';

/** The WP-Cron hook of the job queue (src/Infrastructure/Jobs/JobScheduler.php). */
const RUN_JOBS = 'quelora_comments_run_jobs';

/**
 * Turnstile's client API (`render`, `execute`, `reset`, `remove`, `getResponse`) as the widget uses it: `execute`
 * calls the widget's callback with the dummy token.
 */
const TURNSTILE_STAND_IN = `( () => {
	const widgets = new Map();
	let next = 0;
	window.turnstile = {
		render( container, options ) {
			next += 1;
			const id = 'qlc-e2e-turnstile-' + next;
			widgets.set( id, options );
			return id;
		},
		execute( id ) {
			const options = widgets.get( id );
			setTimeout( () => options && options.callback( ${ JSON.stringify(
				TURNSTILE.token
			) } ), 0 );
		},
		reset() {},
		remove( id ) {
			widgets.delete( id );
		},
		getResponse() {
			return ${ JSON.stringify( TURNSTILE.token ) };
		},
	};
} )();`;

/**
 * Serves the Turnstile stand-in to a browser context in place of Cloudflare's script.
 *
 * @param {import('@playwright/test').BrowserContext} context The context.
 */
export async function routeTurnstile( context ) {
	await context.route( `${ TURNSTILE.script }*`, ( route ) =>
		route.fulfill( {
			status: 200,
			contentType: 'text/javascript',
			body: TURNSTILE_STAND_IN,
		} )
	);
}

/**
 * An option as JSON, or null when it does not exist.
 *
 * @param {string} name The option.
 * @return {?(Object|Array|string)} Its value.
 */
function option( name ) {
	try {
		return JSON.parse( wp( [ 'option', 'get', name, '--format=json' ] ) );
	} catch {
		return null;
	}
}

/**
 * The site's settings before the run, to put back afterwards.
 *
 * @return {Object} The options' values by name, null for a missing one.
 */
export function saveOptions() {
	return Object.fromEntries(
		OPTIONS.map( ( name ) => [ name, option( name ) ] )
	);
}

/**
 * Puts the settings back and empties the stand-ins' lists.
 *
 * @param {Object} saved What saveOptions() returned.
 */
export function restoreOptions( saved ) {
	for ( const [ name, value ] of Object.entries( saved ) ) {
		if ( value === null ) {
			wp( [ 'option', 'delete', name ] );
		} else {
			wp( [
				'option',
				'update',
				name,
				JSON.stringify( value ),
				'--format=json',
			] );
		}
	}
	clearCaptures();
}

/**
 * Empties the lists of provider requests and e-mails.
 */
export function clearCaptures() {
	wp( [ 'option', 'delete', OUTBOUND ] );
	wp( [ 'option', 'delete', MAILS ] );
}

/**
 * The provider requests the site answered: `{ service, text }` or `{ service: 'turnstile', token }`.
 *
 * @param {?string} service Only those of one service.
 * @return {Object[]} The requests, oldest first.
 */
export function outbound( service = null ) {
	return ( option( OUTBOUND ) || [] ).filter(
		( entry ) => ! service || entry.service === service
	);
}

/**
 * The e-mails the site sent: `{ to, subject, message, headers, queue }`.
 *
 * @return {Object[]} The e-mails, oldest first.
 */
export function mails() {
	return option( MAILS ) || [];
}

/** Whether the site's WordPress has the AI Client, once known. */
let aiClient;

/**
 * Whether the site's WordPress has the AI Client (7.0 or later). Without it the AI moderation asks nothing and lets
 * every text pass.
 *
 * @return {boolean} Whether a language model can be asked.
 */
export function hasAiClient() {
	aiClient ??=
		wp( [
			'eval',
			'echo function_exists( "wp_ai_client_prompt" ) ? "yes" : "no";',
		] ) === 'yes';
	return aiClient;
}

/**
 * The language model requests a provider's moderation counted so far (src/Domain/Moderation/TokenUsage.php: per
 * day, `<provider>\t<model>\t<task>` → `[prompt, completion, total, calls]`).
 *
 * @param {string} provider The provider's name, as the AI Client gives it (AI_PROVIDER).
 * @return {number} The number of calls over all the days kept.
 */
export function modelCalls( provider ) {
	const usage = option( 'quelora_comments_token_usage' ) || {};
	let calls = 0;
	for ( const day of Object.values( usage ) ) {
		for ( const [ key, counts ] of Object.entries( day ) ) {
			if (
				key.startsWith( `${ provider }\t` ) &&
				key.endsWith( '\tmoderation' )
			) {
				calls += counts[ 3 ];
			}
		}
	}
	return calls;
}

/**
 * Runs the job queue once, as WP-Cron does every minute.
 */
export function runJobs() {
	wp( [ 'cron', 'event', 'run', RUN_JOBS ] );
}

/**
 * Turns the services on as an administrator, through the admin API as the settings screens do (S1, changed, sent
 * back to S2): Turnstile with Cloudflare's test keys; Perspective scoring, with a synthetic key, and AI moderation,
 * which has no key of its own, on every post through the comment defaults. E-mail notifications need no switch:
 * members receive them unless they turn them off.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 */
export async function enableServices( browser ) {
	const context = await browser.newContext();
	const page = await context.newPage();
	try {
		await logIn( page, 'admin' );
		await page.goto( APP_PATH );
		const answer = await page.evaluate( async ( keys ) => {
			const { restRoot, nonce } = window.QueloraCommentsAdmin;
			const call = async ( method, path, body ) => {
				const response = await window.fetch( restRoot + path, {
					method,
					headers: {
						'X-WP-Nonce': nonce,
						'Content-Type': 'application/json',
					},
					body: body ? JSON.stringify( body ) : undefined,
				} );
				return { status: response.status, body: await response.json() };
			};
			const { body } = await call( 'GET', 'user/clients' );
			const client = body.clients[ 0 ];
			const { config, postConfig } = client;
			config.captcha = {
				...config.captcha,
				enabled: true,
				provider: 'turnstile',
				siteKey: keys.siteKey,
				secretKey: keys.secretKey,
			};
			config.toxicity = {
				...config.toxicity,
				enabled: true,
				provider: 'Perspective',
				providerDetails: {
					...( config.toxicity.providerDetails || {} ),
					Perspective: {
						apiKey: 'e2e-perspective-key',
						url: 'https://commentanalyzer.googleapis.com/v1alpha1/comments:analyze',
					},
				},
			};
			config.moderation = {
				...config.moderation,
				enabled: true,
				failClosed: false,
			};
			postConfig.moderation = {
				...postConfig.moderation,
				enable_toxicity_filter: true,
				enable_content_moderation: true,
			};
			return call( 'PUT', 'client/update-cid', client );
		}, TURNSTILE );
		expect( answer.status, JSON.stringify( answer.body ) ).toBe( 200 );
	} finally {
		await context.close();
	}
}
