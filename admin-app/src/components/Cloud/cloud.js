/**
 * What the Cloud tab shows and decides, without React, so the unit tests read it (task 5.9): its sections per mode,
 * the steps of the guided move to Quelora Cloud read from what the site reports (specs/cloud-mode.md §6.5), the
 * checklist split between what blocks starting and what the switch needs, the acknowledgements kept in the browser,
 * the upload's slices, the promotion links (decision D101: no tracking) and the shell's one notice.
 *
 * SPDX-License-Identifier: MIT
 */
import links from '../../app/cloudLinks';

/** The tab's slug (src/Admin/App/AdminTabs.php). */
export const TAB = 'cloud';

/** The site's modes (`quelora_comments_mode`). */
export const MODES = Object.freeze( {
	local: 'local',
	migrating: 'migrating',
	cloud: 'cloud',
} );

/**
 * The sections, in the navigation's groups, for a mode. `key` is the `section` URL parameter. The move is offered
 * until the site is in cloud mode; the import from the cloud in local and cloud mode (not while moving: the server
 * refuses it), as the way back from cloud mode.
 *
 * @param {string} mode The site's mode.
 * @return {Array<{key: string, labelKey: string, sections: Array<{key: string, labelKey: string}>}>} The groups.
 */
export function sectionGroups( mode ) {
	const data = [];
	if ( mode !== MODES.cloud ) {
		data.push( { key: 'move', labelKey: 'cloud.move.title' } );
	}
	if ( mode !== MODES.migrating ) {
		data.push( {
			key: 'import',
			labelKey:
				mode === MODES.cloud
					? 'cloud.import.title_back'
					: 'cloud.import.title',
		} );
	}
	return [
		{
			key: 'account',
			labelKey: 'cloud.group_account',
			sections: [
				{ key: 'overview', labelKey: 'cloud.overview.title' },
				{ key: 'connection', labelKey: 'cloud.connection.title' },
			],
		},
		{ key: 'data', labelKey: 'cloud.group_data', sections: data },
	];
}

/**
 * The section a `section` parameter names in a mode; the overview for anything else.
 *
 * @param {string|undefined} key  The parameter.
 * @param {string}           mode The site's mode.
 * @return {{key: string, labelKey: string}} The section.
 */
export function sectionOf( key, mode ) {
	const sections = sectionGroups( mode ).flatMap(
		( group ) => group.sections
	);
	return sections.find( ( entry ) => entry.key === key ) || sections[ 0 ];
}

/**
 * The route of a section.
 *
 * @param {string} section The section.
 * @return {Object} The route's parameters.
 */
export function routeOf( section ) {
	return { tab: TAB, section };
}

/** The guided move's steps, in order. */
export const FLOW_STEPS = [
	'account',
	'connect',
	'checklist',
	'package',
	'switch',
];

/**
 * The checks the switch alone evaluates: the move must have started and the package must be ready first. The others
 * can be read before the move starts, so the checklist step shows them.
 */
export const LATER_CHECKS = [
	'migration',
	'export',
	'handover',
	'cloud_report',
	'cloud_skipped',
	'export_current',
];

/**
 * The guided move's steps and the one to work on, from what the site reports: each step is done when the site holds
 * its result, so a reload, another administrator or WP-CLI resume it at the same place.
 *
 * - `account`: a plan and an account in Quelora Cloud (a link out); done once the site is connected or the move has
 *   started, or when the administrator says they have one (`accountReady`, kept in the browser).
 * - `connect`: Connect and Test connection; done when the migration's `connect` step is.
 * - `checklist`: the checks that do not need the package, with the warnings to acknowledge; done once the move started
 *   (`migrating`).
 * - `package`: the export and its upload to Quelora Cloud, which imports it (the hand-over); done when both steps are.
 * - `switch`: done in cloud mode.
 *
 * @param {?Object} migration      `GET /cloud/migration`.
 * @param {boolean} [accountReady] Whether the administrator has an account.
 * @return {{steps: Array<{id: string, done: boolean}>, current: ?string}} The steps and the first not done.
 */
export function flowState( migration, accountReady = false ) {
	const mode = migration?.mode || MODES.local;
	const server = Object.fromEntries(
		( migration?.steps || [] ).map( ( step ) => [ step.id, step.status ] )
	);
	const connected =
		( migration?.checks || [] ).find(
			( check ) => check.id === 'connection'
		)?.status === 'pass';
	const inCloud = mode === MODES.cloud;
	const started = mode !== MODES.local;
	const done = {
		account: inCloud || started || connected || Boolean( accountReady ),
		connect: inCloud || server.connect === 'done',
		checklist: started,
		package:
			inCloud || ( server.export === 'done' && server.upload === 'done' ),
		switch: inCloud,
	};
	const steps = FLOW_STEPS.map( ( id ) => ( { id, done: done[ id ] } ) );
	const current = steps.find( ( step ) => ! step.done )?.id || null;
	return { steps, current };
}

/**
 * The checks of the checklist step: those that can be read before the move starts.
 *
 * @param {Array<{id: string, status: string, code: ?string}>} checks The migration's checks.
 * @return {Array<Object>} The checks.
 */
export function earlyChecks( checks ) {
	return ( checks || [] ).filter(
		( check ) => ! LATER_CHECKS.includes( check.id )
	);
}

/**
 * What a list of checks lets the administrator do: the codes that block, the warnings to acknowledge and whether the
 * acknowledged ones cover them.
 *
 * @param {Array<{id: string, status: string, code: ?string}>} checks       The checks.
 * @param {Array<string>}                                      acknowledged The warnings acknowledged.
 * @return {{blockers: Array<string>, warnings: Array<string>, allowed: boolean}} The summary.
 */
export function checklistSummary( checks, acknowledged = [] ) {
	const blockers = ( checks || [] )
		.filter( ( check ) => check.status === 'fail' )
		.map( ( check ) => check.code );
	const warnings = ( checks || [] )
		.filter( ( check ) => check.status === 'warn' )
		.map( ( check ) => check.code );
	return {
		blockers,
		warnings,
		allowed:
			blockers.length === 0 &&
			warnings.every( ( code ) => acknowledged.includes( code ) ),
	};
}

/**
 * What a connection test means for the move (as the server's checklist reads it, specs/cloud-mode.md §6.5): every
 * step passed (`complete`), none failed (`success`), only the CORS step failed, which the switch sets
 * (`cors_at_switch`), or something else failed (`failed`).
 *
 * @param {?{success: boolean, complete: boolean, steps: Array<{id: string, status: string}>}} test The test.
 * @return {string} The outcome.
 */
export function testOutcome( test ) {
	const failed = ( Array.isArray( test?.steps ) ? test.steps : [] )
		.filter( ( step ) => step.status === 'fail' )
		.map( ( step ) => step.id );
	if ( failed.length === 0 ) {
		return test?.complete ? 'complete' : 'success';
	}
	return failed.length === 1 && failed[ 0 ] === 'cors'
		? 'cors_at_switch'
		: 'failed';
}

/**
 * The browser storage key of the acknowledgements of a site's move.
 *
 * @param {string} cid The site's `cid`.
 * @return {string} The key.
 */
export const ackStorageKey = ( cid ) => `qlc-cloud-acknowledged-${ cid }`;

/**
 * The warnings acknowledged for a site's move, as kept in the browser (they are sent with the switch, which checks
 * them again).
 *
 * @param {?Storage} storage The storage (`window.localStorage`).
 * @param {string}   cid     The site's `cid`.
 * @return {Array<string>} The codes.
 */
export function readAcknowledged( storage, cid ) {
	try {
		const value = JSON.parse( storage?.getItem( ackStorageKey( cid ) ) );
		return Array.isArray( value )
			? value.filter( ( code ) => typeof code === 'string' )
			: [];
	} catch {
		return [];
	}
}

/**
 * Keeps the acknowledged warnings of a site's move.
 *
 * @param {?Storage}      storage The storage.
 * @param {string}        cid     The site's `cid`.
 * @param {Array<string>} codes   The codes; an empty list forgets them.
 */
export function writeAcknowledged( storage, cid, codes ) {
	try {
		if ( codes.length === 0 ) {
			storage?.removeItem( ackStorageKey( cid ) );
		} else {
			storage?.setItem( ackStorageKey( cid ), JSON.stringify( codes ) );
		}
	} catch {
		// Private browsing: the administrator acknowledges again at the switch.
	}
}

/**
 * The next slice of an upload: where it starts and ends (exclusive), or null when everything is sent.
 *
 * @param {number} size     The file's size.
 * @param {number} received Bytes the site has.
 * @param {number} maxChunk The largest slice the site takes.
 * @return {?{start: number, end: number}} The slice.
 */
export function nextSlice( size, received, maxChunk ) {
	const start = Math.max( 0, Number( received ) || 0 );
	if ( start >= size ) {
		return null;
	}
	const chunk = Math.max( 1, Number( maxChunk ) || 1 );
	return { start, end: Math.min( size, start + chunk ) };
}

/**
 * Whether a file is the one an interrupted upload was sending: same name and size.
 *
 * @param {{name: string, size: number}}  file The chosen file.
 * @param {?{file: string, size: number}} run  The import (`GET /cloud/import`).
 * @return {boolean} Whether the upload can continue with it.
 */
export function resumesUpload( file, run ) {
	return Boolean(
		file &&
		run &&
		run.status === 'uploading' &&
		run.file === file.name &&
		run.size === file.size
	);
}

/**
 * A progress as a whole percentage, or null when unknown.
 *
 * @param {?{done: number, total: number}} progress The progress.
 * @return {?number} 0–100.
 */
export function percent( progress ) {
	const total = Number( progress?.total ) || 0;
	if ( total <= 0 ) {
		return null;
	}
	return Math.min(
		100,
		Math.round( ( 100 * ( Number( progress.done ) || 0 ) ) / total )
	);
}

/**
 * A byte count for people (binary units, as the package sizes are shown elsewhere in wp-admin).
 *
 * @param {number} bytes    The count.
 * @param {string} [locale] The language of the numbers.
 * @return {string} For example "12.3 MB".
 */
export function formatBytes( bytes, locale ) {
	const units = [ 'B', 'KB', 'MB', 'GB' ];
	let value = Math.max( 0, Number( bytes ) || 0 );
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) {
		value /= 1024;
		unit += 1;
	}
	const digits = unit === 0 || value >= 100 ? 0 : 1;
	return `${ new Intl.NumberFormat( locale, {
		maximumFractionDigits: digits,
	} ).format( value ) } ${ units[ unit ] }`;
}

/**
 * Whether a link may be a promotion link (decision D101): `https`, with no query string or fragment, so it can carry
 * no tracking or referral parameter.
 *
 * @param {unknown} url The link.
 * @return {boolean} Whether it may.
 */
export function isPlainLink( url ) {
	if ( typeof url !== 'string' || url === '' ) {
		return false;
	}
	try {
		const parsed = new URL( url );
		return (
			parsed.protocol === 'https:' &&
			parsed.search === '' &&
			parsed.hash === '' &&
			! url.includes( '?' ) &&
			! url.includes( '#' ) &&
			parsed.username === '' &&
			parsed.password === ''
		);
	} catch {
		return false;
	}
}

/** The languages of the portal's pages (`/<language>/sign-up`); the switch names the English one. */
export const PORTAL_LANGUAGES = Object.freeze( [
	'en',
	'es',
	'pt',
	'fr',
	'de',
] );

/**
 * The portal page in the administrator's language: `/en/` at the start of the path becomes the language's, when the
 * portal has it (PORTAL_LANGUAGES); otherwise the page as given.
 *
 * @param {string} url      A plain link (isPlainLink()).
 * @param {string} language The admin app's language, such as `pt-BR`.
 * @return {string} The link.
 */
export function inLanguage( url, language ) {
	const base = String( language || '' )
		.split( /[-_]/ )[ 0 ]
		.toLowerCase();
	if ( base === 'en' || ! PORTAL_LANGUAGES.includes( base ) ) {
		return url;
	}
	const parsed = new URL( url );
	if ( ! parsed.pathname.startsWith( '/en/' ) ) {
		return url;
	}
	parsed.pathname = `/${ base }/${ parsed.pathname.slice( 4 ) }`;
	return parsed.toString();
}

/**
 * Whether Quelora Cloud is known to take no new site (decision D165): the Cloud tab then shows a notice instead of
 * the connection and the move. An answer that was never asked for is not a closed cloud (cloudUnchecked()).
 *
 * @param {?Object} status `GET /cloud/status`.
 * @return {boolean} Whether the cloud is not offered.
 */
export function cloudUnavailable( status ) {
	return (
		status?.availability?.available === false &&
		status.availability.checked !== false
	);
}

/**
 * Whether the site has not asked yet if Quelora Cloud takes new sites: nothing is read until an administrator
 * presses "Check availability", so the tab offers that button instead of the connection and the move.
 *
 * @param {?Object} status `GET /cloud/status`.
 * @return {boolean} Whether the answer is unknown.
 */
export function cloudUnchecked( status ) {
	return (
		status?.availability?.available === false &&
		status.availability.checked === false
	);
}

/**
 * The links out of the promotion and the move: the product page (`productUrl`, from the build's settings,
 * app/cloudLinks.js) and the cloud's plans and sign-up page (`signUpUrl`): the build's, or else the one Quelora
 * Cloud's availability switch names (decision D165), in the administrator's language. A link that is not plain is left
 * out, and the screens say what to do without it.
 *
 * @param {Object}  [settings]     The settings; the build's by default.
 * @param {?Object} [availability] `GET /cloud/status` `availability`.
 * @param {string}  [language]     The admin app's language.
 * @return {{productUrl: ?string, signUpUrl: ?string}} The links.
 */
export function cloudLinks(
	settings = links,
	availability = null,
	language = ''
) {
	let signUpUrl = isPlainLink( settings?.signUpUrl )
		? settings.signUpUrl
		: null;
	if ( ! signUpUrl && isPlainLink( availability?.signUpUrl ) ) {
		signUpUrl = inLanguage( availability.signUpUrl, language );
	}
	return {
		productUrl: isPlainLink( settings?.productUrl )
			? settings.productUrl
			: null,
		signUpUrl,
	};
}

/**
 * The capabilities the cloud reports (cloud item C12) the account card lists, in order.
 */
export const CAPABILITIES = [ 'push', 'sse', 'geo', 'reputation', 'privacy' ];

/**
 * The enterprise modules the cloud reports, for the links out of decision D100 (names as the cloud gives them).
 *
 * @param {?Object} capabilities The recorded capabilities.
 * @return {Array<string>} The modules.
 */
export function enterpriseModules( capabilities ) {
	const modules = capabilities?.enterpriseModules;
	return Array.isArray( modules )
		? modules
				.filter(
					( name ) => typeof name === 'string' && name.trim() !== ''
				)
				.slice( 0, 20 )
		: [];
}

/** Plan modules with a translated name (`cloud.plan.module.<key>`); others show their key. */
export const PLAN_MODULES = [
	'advertising',
	'surveys',
	'live_mode',
	'liveMode',
	'realtime',
	'network',
	'geo_stats',
	'transcription',
	'hosted_moderation',
];

/** Plan limits with a translated name (`cloud.plan.limit.<key>`); others show their key. */
export const PLAN_LIMITS = [
	'sites_max',
	'comments_monthly',
	'reads_monthly',
	'storage_mb',
	'ad_impressions_monthly',
	'survey_responses_monthly',
	'live_connections',
	'realtime_connections',
	'transcription_minutes_monthly',
	'toxicity_checks_monthly',
];

/**
 * The plan's modules and limits the integration config reported (`status.plan` of `GET /cloud/status`, bridge
 * contract v1 §6), shown read-only: nothing in the plugin depends on them (decision D148).
 *
 * @param {?Object} status The recorded status (`status.status`).
 * @return {?{modules: Array<string>, limits: Array<[string, number]>}} The plan, or null when none was reported.
 */
export function planOf( status ) {
	const plan = status?.plan;
	if ( ! plan || typeof plan !== 'object' ) {
		return null;
	}
	const modules = Array.isArray( plan.modules )
		? plan.modules.filter( ( name ) => typeof name === 'string' )
		: [];
	const limits =
		plan.limits &&
		typeof plan.limits === 'object' &&
		! Array.isArray( plan.limits )
			? Object.entries( plan.limits ).filter(
					( [ , value ] ) => Number.isInteger( value ) && value >= 0
				)
			: [];
	return { modules, limits };
}

/**
 * Whether the site's Quelora Cloud tenant was last known to be suspended (decision D150).
 *
 * @param {?Object} status The recorded status (`status.status`).
 * @return {boolean} Whether it is.
 */
export const tenantSuspended = ( status ) =>
	status?.tenant?.status === 'suspended';

/**
 * Whether the site's Quelora Cloud tenant was last known to be read-only: its plan ended, and the cloud takes no new
 * comments or replies (decision D154).
 *
 * @param {?Object} status The recorded status (`status.status`).
 * @return {boolean} Whether it is.
 */
export const tenantReadOnly = ( status ) =>
	status?.tenant?.status === 'read_only';

/**
 * The one notice of the app shell (survey §8: one slot, one notice at a time, errors first): a suspended Quelora
 * Cloud account in cloud mode (decision D150, every user of the app: their screens fail), a refused cloud key in
 * cloud mode, a read-only account in cloud mode (decision D154, every user of the app: readers cannot comment), then
 * "What's new" after an update, then, on the Dashboard tab only, the line about Quelora Cloud
 * (decision D101: local mode, a set-up site, administrators, until dismissed; decision D165: once the Cloud tab
 * learned that Quelora Cloud takes new sites, `cloudOpen`), then, on the same tab, the line about a review in the
 * WordPress.org directory (administrators, once `reviewDue`, until dismissed).
 *
 * @param {Object}                  options
 * @param {Object}                  options.bootstrap The bootstrap object.
 * @param {string}                  options.tab       The open section's slug.
 * @param {Object<string, boolean>} options.dismissed Notices dismissed in this page (`cloud-promotion`, `whats-new`, `review`).
 * @return {?{id: string, kind: string}} The notice, or null.
 */
export function shellNotice( { bootstrap, tab, dismissed = {} } ) {
	if ( bootstrap?.mode === MODES.cloud && bootstrap?.cloudSuspended ) {
		return { id: 'cloud-suspended', kind: 'error' };
	}
	const notices = bootstrap?.notices || {};
	const admin = Boolean( bootstrap?.caps?.manage_options );
	if ( bootstrap?.mode === MODES.cloud && bootstrap?.cloudProblem && admin ) {
		return { id: 'cloud-problem', kind: 'error' };
	}
	if ( bootstrap?.mode === MODES.cloud && bootstrap?.cloudReadOnly ) {
		return { id: 'cloud-read-only', kind: 'warning' };
	}
	if ( notices.whatsNew?.unseen && ! dismissed[ 'whats-new' ] ) {
		return { id: 'whats-new', kind: 'info' };
	}
	if (
		tab === 'dashboard' &&
		admin &&
		( bootstrap?.mode || MODES.local ) === MODES.local &&
		bootstrap?.cloudOpen === true &&
		bootstrap?.configured !== false &&
		bootstrap?.notices &&
		! notices.promotionDismissed &&
		! dismissed[ 'cloud-promotion' ]
	) {
		return { id: 'cloud-promotion', kind: 'info' };
	}
	if (
		tab === 'dashboard' &&
		admin &&
		bootstrap?.configured !== false &&
		notices.reviewDue === true &&
		! dismissed.review
	) {
		return { id: 'review', kind: 'info' };
	}
	return null;
}

/**
 * Whether a value is a site verification token (decision D156): base64url without padding, 22 to 64 characters, the
 * rule the server applies (`SiteVerification::TOKEN_PATTERN`).
 *
 * @param {string} value The value, trimmed.
 * @return {boolean} Whether it is a token.
 */
export const isVerificationToken = ( value ) =>
	/^[A-Za-z0-9_-]{22,64}$/.test( String( value ?? '' ) );

/**
 * The translation key of a code the cloud routes answer, under `cloud.code`.
 *
 * @param {?string} code The code.
 * @return {string} The key.
 */
export const codeKey = ( code ) => `cloud.code.${ code || 'unknown' }`;

/** Codes of Quelora Cloud that the app names by its own key. */
const CODE_ALIASES = {
	tenant_suspended: 'quelora_cloud_suspended',
	tenant_read_only: 'quelora_cloud_read_only',
};

/**
 * The codes to look up, in order, for a problem an upload or a download stopped with: the package refusal of that
 * name (`package_<code>`, as the import names its refusals), then the code itself or the app's name for it.
 *
 * @param {?string} code The problem's code.
 * @return {Array<string>} The codes.
 */
export function problemCodes( code ) {
	if ( ! code ) {
		return [];
	}
	return [ `package_${ code }`, CODE_ALIASES[ code ] || code ];
}

/**
 * The documents Quelora Cloud skipped, from its report: the total, each collection that has some, and the reasons of
 * the report's sample grouped, most frequent first (the sample holds at most 100 entries; the counts are whole).
 *
 * @param {?Object} report The cloud's report (`collections`, `skipped`).
 * @return {{total: number, collections: Array<[string, number]>, reasons: Array<[string, number]>}} The summary.
 */
export function skippedSummary( report ) {
	const collections = Object.entries( report?.collections || {} )
		.map( ( [ name, counts ] ) => [ name, Number( counts?.skipped ) || 0 ] )
		.filter( ( [ , count ] ) => count > 0 );
	const reasons = new Map();
	for ( const entry of report?.skipped || [] ) {
		const reason = entry?.reason || 'unknown';
		reasons.set( reason, ( reasons.get( reason ) || 0 ) + 1 );
	}
	return {
		total: collections.reduce( ( sum, [ , count ] ) => sum + count, 0 ),
		collections,
		reasons: [ ...reasons.entries() ].sort( ( a, b ) => b[ 1 ] - a[ 1 ] ),
	};
}

/**
 * Where the upload of the migration's package stands (`GET /cloud/migration` `upload`): not started (`todo`), sending
 * (`sending`, the share of the package Quelora Cloud holds in `percent`), Quelora Cloud importing it (`importing`),
 * held by another package's upload the administrator may cancel (`blocked`), stopped (`failed`, with or without a
 * problem: a refusal, the cloud's import refused or failed, or jobs that gave up) or done.
 *
 * @param {?Object} upload The upload.
 * @return {{state: string, percent: number}} The state.
 */
export function uploadState( upload ) {
	if ( ! upload ) {
		return { state: 'todo', percent: 0 };
	}
	const size = Number( upload.size ) || 0;
	const sent =
		size > 0
			? Math.min(
					100,
					Math.round(
						( 100 * ( Number( upload.received ) || 0 ) ) / size
					)
				)
			: 0;
	if ( upload.status === 'done' ) {
		return { state: 'done', percent: 100 };
	}
	if ( upload.status === 'running' ) {
		return {
			state: [ 'open', 'send' ].includes( upload.phase )
				? 'sending'
				: 'importing',
			percent: sent,
		};
	}
	if ( upload.problem?.code === 'import_running' && upload.blocking?.id ) {
		return { state: 'blocked', percent: sent };
	}
	return { state: 'failed', percent: sent };
}

/**
 * The code and English text of a failed request to the cloud routes.
 *
 * @param {Object} error The client's error.
 * @return {{code: ?string, text: ?string, data: Object}} What the server said.
 */
export function failureOf( error ) {
	const data = error?.response?.data;
	if ( data && typeof data === 'object' ) {
		return {
			code: typeof data.code === 'string' ? data.code : null,
			text: typeof data.error === 'string' ? data.error : null,
			data,
		};
	}
	return { code: null, text: null, data: {} };
}

/** Milliseconds between two reads of a long operation's progress. */
export const PROGRESS_INTERVAL = 3000;
