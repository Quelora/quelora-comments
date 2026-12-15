/**
 * Audio comments (stage 11.3, plan specs/audio-comments.md), in Chromium with a fake microphone and, for the
 * transcription, a fake `SpeechRecognition` that hears one sentence: the browser vendor's service is never reached.
 *
 * - Off (the default): the widget draws no microphone and never asks for one.
 * - On, through Settings → Audio: a member records, the transcript fills the voice dialog, and the comment is sent
 *   with its recording. Every audio comment waits for a moderator, whoever posts it: nobody else sees it, until a
 *   moderator plays it next to its text in Quelora → Reports and approves it. Then readers play it, and its author's
 *   delete removes the recording.
 * - Without transcription the member writes the text in the voice dialog; held the same way.
 * - The seal: a transcript edited after recording is refused; a forgery re-sealed in the page is held, never
 *   published; a forged hash is refused; a recording longer than allowed is refused.
 * - Privacy: the exporter lists the recordings and the eraser deletes them.
 *
 * Settings → Audio is the site's, so the file is `@global-state`; it puts the audio settings back afterwards. It
 * makes its own post and members, and removes them.
 */
import { test, expect } from '@playwright/test';
import { logIn, openScreen } from './lib/admin.mjs';
import {
	asMember,
	newMember,
	newPost,
	removeMember,
	sql,
} from './lib/moderation.mjs';
import { GLOBAL_STATE, wp } from './lib/site.mjs';

test.use( {
	launchOptions: {
		args: [
			'--use-fake-device-for-media-stream',
			'--use-fake-ui-for-media-stream',
		],
	},
	permissions: [ 'microphone' ],
} );

/** What the fake speech recognition hears. */
const SPOKEN = 'Hello from the microphone';

/** The site settings store, through WP-CLI ("Show comments": the drawer, or the box in the page on desktop). */
const STORE =
	'( new \\Quelora\\Comments\\Infrastructure\\Settings\\Site\\SiteSettingsStore(' +
	' new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore(),' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\SecretCipher(' +
	' new \\Quelora\\Comments\\Infrastructure\\Crypto\\WordPressKeySource() ) ) )';

/** @return {string} The stored "Show comments" value. */
function display() {
	return wp( [ 'eval', `echo ${ STORE }->load()->thread()->display();` ] );
}

/** @param {string} value `drawer` or `inline_desktop`. */
function setDisplay( value ) {
	wp( [
		'eval',
		`${ STORE }->saveThread( [ 'display' => '${ value }' ] );`,
	] );
}

/** The site's post defaults, through WP-CLI. */
const DEFAULTS =
	'( new \\Quelora\\Comments\\Infrastructure\\Settings\\Post\\SitePostConfigStore(' +
	' new \\Quelora\\Comments\\Infrastructure\\Settings\\WordPressOptionStore() ) )';

/**
 * Saves the site's audio settings.
 *
 * @param {Object} audio `postConfig.audio`.
 */
function saveAudio( audio ) {
	const json = JSON.stringify( audio ).replace( /'/g, '' );
	wp( [
		'eval',
		`${ DEFAULTS }->save( [ 'audio' => json_decode( '${ json }', true ) ] );`,
	] );
}

/** @return {Object} The site's audio settings. */
const currentAudio = () =>
	JSON.parse(
		wp( [
			'eval',
			`echo wp_json_encode( ${ DEFAULTS }->current()['audio'] );`,
		] )
	);

/**
 * A comment's row.
 *
 * @param {string} id The comment id.
 * @return {string} `visible`, `hidden_by` (`NULL` for none) and `hasAudio`, tab-separated; empty when there is none.
 */
const row = ( id ) =>
	sql(
		`SELECT visible, IFNULL(hidden_by, 'NULL'), hasAudio FROM wp_quelora_comments WHERE _id = '${ id }'`
	);

/**
 * Recordings stored for a comment.
 *
 * @param {string} id The comment id.
 * @return {number} How many.
 */
const recordings = ( id ) =>
	Number(
		sql(
			`SELECT COUNT(*) FROM wp_quelora_comment_audios WHERE comment_id = '${ id }'`
		)
	);

/**
 * The fake microphone's companions, before the page's scripts: a counter of microphone requests and, for
 * transcription, a recognizer that hears SPOKEN 1.5 s after it starts.
 *
 * @param {string} spoken What the recognizer hears.
 */
function fakeSpeech( spoken ) {
	window.__qlcMicRequests = 0;
	const devices = navigator.mediaDevices;
	if ( devices && devices.getUserMedia ) {
		const original = devices.getUserMedia.bind( devices );
		devices.getUserMedia = ( constraints ) => {
			window.__qlcMicRequests++;
			return original( constraints );
		};
	}
	window.SpeechRecognition = class {
		start() {
			this.timer = setTimeout( () => {
				const result = [ { transcript: spoken } ];
				result.isFinal = true;
				this.onresult?.( { results: [ result ] } );
			}, 1500 );
		}

		stop() {
			clearTimeout( this.timer );
			setTimeout( () => this.onend?.(), 0 );
		}

		abort() {
			this.stop();
		}
	};
}

/** @type {{ id: number, title: string, entity: string, url: string }} */
let post;

/** @type {import('./lib/browser.mjs').Visitor} */
let speaker;

/** @type {import('./lib/browser.mjs').Visitor} */
let reader;

/** The site's audio settings before the file. */
let before;

/**
 * Opens the post again with the fakes in place, and the thread.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The member.
 */
async function openFresh( visitor ) {
	await visitor.page.goto( post.url );
	await visitor.openPost();
	await visitor.openThread();
}

/**
 * Records with the microphone button held, until the voice dialog opens.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor    The member.
 * @param {boolean}                             transcribe Whether the fake recognizer ends the recording.
 */
async function record( visitor, transcribe ) {
	const { page } = visitor;
	const button = page.locator( '.ql-voice-button' ).first();
	await expect( button ).toBeVisible();
	await button.hover();
	await page.mouse.down();
	if ( transcribe ) {
		await expect( page.locator( '.ql-modal .transcript-text' ) ).toHaveText(
			SPOKEN
		);
		await page.mouse.up();
	} else {
		await page.waitForTimeout( 1500 );
		await page.mouse.up();
		await expect(
			page.locator( '.ql-modal #ql-voice-text' )
		).toBeVisible();
	}
}

/**
 * Clicks Send in the voice dialog and returns the create answer.
 *
 * @param {import('./lib/browser.mjs').Visitor} visitor The member.
 * @return {Promise<{status: number, body: Object}>} The answer.
 */
async function sendVoice( visitor ) {
	const response = await visitor.answerTo(
		'POST',
		/\/comments\/[^/]+\/comment(\/[^/]+\/reply)?$/,
		() => visitor.page.locator( '.ql-modal .send-button' ).click()
	);
	return { status: response.status(), body: await response.json() };
}

test.describe( 'audio comments', GLOBAL_STATE, () => {
	test.beforeAll( async ( { browser } ) => {
		before = currentAudio();
		const stamp = Date.now();
		post = newPost( `Quelora e2e audio ${ stamp }` );
		post.url = wp( [ 'eval', `echo get_permalink( ${ post.id } );` ] );
		speaker = await newMember( browser, `quelora-e2e-aus-${ stamp }` );
		reader = await newMember( browser, `quelora-e2e-aur-${ stamp }` );
		for ( const visitor of [ speaker, reader ] ) {
			visitor.post = { id: post.id, url: post.url };
			await visitor.context.addInitScript( fakeSpeech, SPOKEN );
		}
		saveAudio( {
			save_comment_audio: false,
			enable_mic_transcription: false,
			max_recording_seconds: 60,
			bitrate: 16000,
		} );
	} );

	test.afterAll( async () => {
		if ( before ) {
			saveAudio( before );
		}
		await removeMember( speaker );
		await removeMember( reader );
		if ( post ) {
			wp( [ 'post', 'delete', String( post.id ), '--force' ] );
		}
	} );

	test( 'off by default: no microphone is drawn or asked for', async () => {
		await openFresh( speaker );
		await expect( speaker.page.locator( '#ql-input' ) ).toBeVisible();
		await expect( speaker.page.locator( '.ql-voice-button' ) ).toHaveCount(
			0
		);
		expect(
			await speaker.page.evaluate( () => window.__qlcMicRequests )
		).toBe( 0 );
		expect( speaker.errors ).toEqual( [] );
	} );

	test( 'Settings → Audio turns them on and says where transcription sends the voice', async ( {
		page,
	} ) => {
		await logIn( page, 'admin' );
		await openScreen(
			page,
			'&tab=settings&section=audio',
			'qlc-settings-audio'
		);
		await expect( page.getByTestId( 'qlc-settings-heading' ) ).toHaveText(
			'Audio'
		);
		await page.getByTestId( 'qlc-settings-audio-allow' ).check();
		await expect( page.getByTestId( 'qlc-settings-audio' ) ).toContainText(
			'sends the voice to the browser'
		);
		await page.getByTestId( 'qlc-settings-audio-transcribe' ).check();
		await page.getByTestId( 'qlc-settings-audio-seconds' ).fill( '30' );
		await page.getByTestId( 'qlc-settings-save' ).click();
		await expect( page.getByTestId( 'qlc-toast' ).first() ).toBeVisible();
		await expect
			.poll( () => currentAudio() )
			.toMatchObject( {
				save_comment_audio: true,
				enable_mic_transcription: true,
				max_recording_seconds: 30,
			} );
	} );

	test( 'a transcribed comment is held until a moderator plays and approves it', async ( {
		page,
	} ) => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: true,
			max_recording_seconds: 30,
		} );
		await openFresh( speaker );
		await record( speaker, true );
		const answer = await sendVoice( speaker );
		expect( answer.status ).toBe( 201 );
		expect( answer.body.pending ).toBe( true );
		expect( answer.body.comment.text ).toBe( SPOKEN );
		const id = answer.body.comment._id;
		await expect(
			speaker.page.locator( '.ql-toast' ).last()
		).toContainText( 'once a moderator approves it' );
		await expect( speaker.comment( id ) ).toHaveCount( 0 );
		expect( row( id ) ).toBe( '0\tpending\t1' );
		expect( recordings( id ) ).toBe( 1 );

		// Nobody else sees or hears it.
		await openFresh( reader );
		await expect( reader.comment( id ) ).toHaveCount( 0 );
		const hidden = await asMember(
			reader,
			'GET',
			`comments/audio/${ id }`
		);
		expect( hidden.status ).toBe( 404 );

		// The moderator hears it next to its text in Reports, and approves it.
		await logIn( page, 'admin' );
		await openScreen( page, '&tab=reports', 'qlc-reports' );
		const held = page.locator(
			`[data-testid="qlc-held-comment"][data-comment-id="${ id }"]`
		);
		await expect( held.getByTestId( 'qlc-held-text' ) ).toHaveText(
			SPOKEN
		);
		await held.getByTestId( 'qlc-held-play' ).click();
		await expect( held.getByTestId( 'qlc-held-player' ) ).toHaveAttribute(
			'src',
			/^data:audio\/webm;base64,GkXf/
		);
		await held.getByTestId( 'qlc-held-approve' ).click();
		await expect( held ).toHaveCount( 0 );
		expect( row( id ) ).toBe( '1\tNULL\t1' );

		// Published: a reader plays it.
		await openFresh( reader );
		await expect( reader.commentBody( id ) ).toContainText( SPOKEN );
		const player = reader.comment( id ).locator( '.ql-audio-play' ).first();
		const played = await reader.answerTo(
			'GET',
			/\/comments\/audio\/[^/]+$/,
			() => player.click()
		);
		expect( played.status() ).toBe( 200 );

		// Its author deletes it, and the recording with it.
		const deleted = await asMember(
			speaker,
			'DELETE',
			`comments/${ post.entity }/comment/${ id }/delete`
		);
		expect( deleted.status ).toBe( 200 );
		expect( row( id ) ).toBe( '0\tauthor\t0' );
		expect( recordings( id ) ).toBe( 0 );
		expect( speaker.errors ).toEqual( [] );
		expect( reader.errors ).toEqual( [] );
		expect( speaker.foreignRequests() ).toEqual( [] );
	} );

	test( 'without transcription the member writes the text, and the comment is held the same way', async () => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: false,
		} );
		await openFresh( speaker );
		await record( speaker, false );
		const send = speaker.page.locator( '.ql-modal .send-button' );
		await expect( send ).toBeDisabled();
		await speaker.page
			.locator( '.ql-modal #ql-voice-text' )
			.fill( 'Typed after recording' );
		const answer = await sendVoice( speaker );
		expect( answer.status ).toBe( 201 );
		expect( answer.body.pending ).toBe( true );
		const id = answer.body.comment._id;
		expect( row( id ) ).toBe( '0\tpending\t1' );
		await openFresh( reader );
		await expect( reader.comment( id ) ).toHaveCount( 0 );
	} );

	test( 'the seal: an edited transcript and a forged hash are refused, a re-sealed forgery is held', async () => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: true,
		} );
		const input = '#ql-input';

		// The transcript edited after recording: the seal no longer matches.
		await openFresh( speaker );
		await record( speaker, true );
		await speaker.page.evaluate( ( selector ) => {
			document.querySelector( selector ).textContent =
				'Something I never said';
		}, input );
		let answer = await sendVoice( speaker );
		expect( answer.status ).toBe( 500 );
		expect( answer.body.message ).toBe(
			'Invalid hash: Audio and text do not match.'
		);

		// A hash that seals nothing.
		await openFresh( speaker );
		await record( speaker, true );
		await speaker.page.evaluate( ( selector ) => {
			document
				.querySelector( selector )
				.setAttribute( 'ql-audio-hash', 'f'.repeat( 40 ) );
		}, input );
		answer = await sendVoice( speaker );
		expect( answer.status ).toBe( 500 );

		// Text changed and the seal recomputed in the page: accepted, but held, so a moderator hears the difference.
		await openFresh( speaker );
		await record( speaker, true );
		await speaker.page.evaluate( async ( selector ) => {
			const field = document.querySelector( selector );
			const text = 'A forged transcript';
			field.textContent = text;
			const digest = await crypto.subtle.digest(
				'SHA-1',
				new TextEncoder().encode(
					field.getAttribute( 'ql-audio-data' ) + text
				)
			);
			field.setAttribute(
				'ql-audio-hash',
				[ ...new Uint8Array( digest ) ]
					.map( ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) )
					.join( '' )
			);
		}, input );
		answer = await sendVoice( speaker );
		expect( answer.status ).toBe( 201 );
		expect( answer.body.pending ).toBe( true );
		const forged = answer.body.comment._id;
		expect( row( forged ) ).toBe( '0\tpending\t1' );
		await openFresh( reader );
		await expect( reader.comment( forged ) ).toHaveCount( 0 );

		// The refused ones stored nothing.
		expect(
			Number(
				sql(
					"SELECT COUNT(*) FROM wp_quelora_comments WHERE text = 'Something I never said'"
				)
			)
		).toBe( 0 );
	} );

	test( 'a recording longer than allowed is refused', async () => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: false,
			max_recording_seconds: 5,
			bitrate: 16000,
		} );
		await openFresh( speaker );
		// 48 kB at 16 kbit/s are 24 s, more than 5 s and its 20% margin.
		const answer = await speaker.page.evaluate(
			async ( { entity, clientId } ) => {
				const header = [
					0x1a, 0x45, 0xdf, 0xa3, 0x9f, 0x42, 0x86, 0x81, 0x01, 0x42,
					0x82, 0x84, 0x77, 0x65, 0x62, 0x6d,
				];
				const bytes = new Uint8Array( 48000 );
				bytes.set( header );
				let binary = '';
				bytes.forEach(
					( byte ) => ( binary += String.fromCharCode( byte ) )
				);
				const audio = btoa( binary );
				const text = 'Too long';
				const digest = await crypto.subtle.digest(
					'SHA-1',
					new TextEncoder().encode( audio + text )
				);
				const hash = [ ...new Uint8Array( digest ) ]
					.map( ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) )
					.join( '' );
				const minted = await (
					await fetch( '/wp-admin/admin-ajax.php', {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/x-www-form-urlencoded',
						},
						body: 'action=quelora_refresh_token',
					} )
				).json();
				const response = await fetch(
					`/wp-json/quelora/v1/comments/${ entity }/comment`,
					{
						method: 'POST',
						headers: {
							Authorization: `Bearer ${ minted.data.token }`,
							'Content-Type': 'application/json',
							'X-Client-Id': clientId,
						},
						body: JSON.stringify( { text, audio, hash } ),
					}
				);
				return { status: response.status, body: await response.json() };
			},
			{
				entity: post.entity,
				clientId: wp( [ 'option', 'get', 'quelora_client_id' ] ),
			}
		);
		expect( answer.status ).toBe( 500 );
		expect( answer.body.message ).toBe(
			'Audio duration (24.0s) exceeds maximum allowed.'
		);
	} );

	test( 'in the box shown in the page on desktop, the countdown sits in the recording composer', async ( {}, testInfo ) => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: false,
		} );
		const shown = display();
		setDisplay( 'inline_desktop' );
		try {
			const { page } = speaker;
			await page.goto( post.url );
			await expect(
				page.locator( '[data-quelora-inline-state="active"]' )
			).toHaveCount( 1 );
			const body = page.locator(
				'#ql-inline-root .ql-box__compose .ql-box__composer-body'
			);
			await body.locator( '.ql-box__field' ).click();
			const button = body.locator( '.ql-voice-button' );
			await expect( button ).toBeVisible();
			await button.hover();
			const held = await button.boundingBox();
			await page.mouse.down();
			const strip = body.locator( '.ql-box__recording' );
			await expect(
				strip.locator( '.quelora_base-timer' )
			).toBeVisible();
			await expect(
				strip.locator( '.ql-timer-language-info' )
			).toBeVisible();
			// The held microphone stays under the pointer, so the recording goes on.
			expect( await button.boundingBox() ).toEqual( held );
			await expect( button ).toHaveClass( /\brecording\b/ );
			// Nothing floats where the drawer would be.
			await expect(
				page.locator(
					'#ql-root > .quelora_base-timer, #ql-root > .ql-timer-language-info'
				)
			).toHaveCount( 0 );
			const outer = await body.boundingBox();
			const timer = await strip
				.locator( '.quelora_base-timer' )
				.boundingBox();
			expect( timer.x ).toBeGreaterThanOrEqual( outer.x );
			expect( timer.y ).toBeGreaterThanOrEqual( outer.y );
			expect( timer.x + timer.width ).toBeLessThanOrEqual(
				outer.x + outer.width
			);
			expect( timer.y + timer.height ).toBeLessThanOrEqual(
				outer.y + outer.height
			);
			await testInfo.attach( 'recording-in-box', {
				body: await body.screenshot(),
				contentType: 'image/png',
			} );
			await page.mouse.up();
			await expect( strip ).toHaveCount( 0 );
		} finally {
			setDisplay( shown );
		}
	} );

	test( 'a post can turn audio comments off', async () => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: true,
		} );
		wp( [
			'eval',
			`global $wpdb; $wpdb->update( $wpdb->prefix . 'quelora_posts', [ 'config' => '{"audio":{"save_comment_audio":false}}' ], [ 'entity' => '${ post.entity }' ] ); wp_cache_flush();`,
		] );
		try {
			await openFresh( speaker );
			await expect( speaker.page.locator( '#ql-input' ) ).toBeVisible();
			await expect(
				speaker.page.locator( '.ql-voice-button:visible' )
			).toHaveCount( 0 );
			expect(
				await speaker.page.evaluate( () => window.__qlcMicRequests )
			).toBe( 0 );
		} finally {
			wp( [
				'eval',
				`global $wpdb; $wpdb->update( $wpdb->prefix . 'quelora_posts', [ 'config' => '{}' ], [ 'entity' => '${ post.entity }' ] ); wp_cache_flush();`,
			] );
		}
	} );

	test( 'the privacy tools export the recordings and erase them', async () => {
		saveAudio( {
			save_comment_audio: true,
			enable_mic_transcription: true,
			max_recording_seconds: 30,
		} );
		await openFresh( speaker );
		await record( speaker, true );
		const answer = await sendVoice( speaker );
		const id = answer.body.comment._id;
		expect( recordings( id ) ).toBe( 1 );
		const email = `${ speaker.user.login }@example.test`;

		const exported = JSON.parse(
			wp( [
				'eval',
				`echo wp_json_encode( apply_filters( 'wp_privacy_personal_data_exporters', [] )['quelora-comments-audio']['callback']( '${ email }', 1 ) );`,
			] )
		);
		const item = exported.data.find(
			( entry ) =>
				entry.item_id.startsWith( 'quelora-comments-audio-' ) &&
				entry.data.some( ( datum ) => datum.value === id )
		);
		expect( item ).toBeTruthy();
		expect(
			item.data.find( ( datum ) => datum.name === 'Recording' ).value
		).toMatch( /^data:audio\/webm;base64,GkXf/ );

		const policy = wp( [
			'eval',
			'echo \\Quelora\\Comments\\Integrations\\Privacy\\PrivacyPolicyText::html();',
		] );
		expect( policy ).toContain( 'Audio comments' );

		wp( [
			'eval',
			`foreach ( apply_filters( 'wp_privacy_personal_data_erasers', [] ) as $key => $eraser ) { if ( str_starts_with( $key, 'quelora-comments' ) ) { for ( $page = 1; $page < 20; $page++ ) { $result = call_user_func( $eraser['callback'], '${ email }', $page ); if ( ! empty( $result['done'] ) ) { break; } } } }`,
		] );
		expect( recordings( id ) ).toBe( 0 );
		expect( row( id ) ).toBe( '0\tauthor\t0' );
	} );
} );
