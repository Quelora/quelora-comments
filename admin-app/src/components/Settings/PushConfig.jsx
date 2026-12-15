/**
 * Settings → Push notifications (decision D141): the site's Web Push switch, its VAPID keys and a test notification.
 * Plugin addition, not ported (the dashboard's clients had VAPID keys the cloud made; the plugin makes its own).
 *
 * Like UninstallDataSwitch, the section is not part of the settings form: each action applies at once through
 * `/settings/push`, so Save and Cancel never change it. Rotating the keys asks first, since it removes every
 * subscription. Exporting the keys (decision D153) asks first too, since the file holds the private key, and
 * downloads it; importing a file asks first, since other keys remove every subscription. Import is offered also when
 * the private key no longer decrypts (a move to a server with other salts), which it repairs. The test is offered
 * only when the administrator has a subscription of their own (turned on in the widget). In cloud mode Quelora Cloud
 * sends push with its own keys: the section says so and offers nothing.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	FormControlLabel,
	Stack,
	Switch,
	Typography,
} from '@mui/material';
import {
	exportPushKeys,
	fetchPushSettings,
	importPushKeys,
	rotatePushKeys,
	savePushEnabled,
	sendPushTest,
} from '../../api/push';
import {
	importErrorKey,
	importOutcome,
	keyFileName,
	keyFileText,
	readKeyFile,
} from './pushKeyFile';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';

/**
 * The failure's text: the API's message when it has one.
 *
 * @param {Object} failure The rejected request.
 * @return {string} The text.
 */
function detailOf( failure ) {
	return failure?.response?.data?.error || failure?.message || '';
}

/**
 * Saves text as a file through the browser's download.
 *
 * @param {string} name The file name.
 * @param {string} text The contents.
 */
function download( name, text ) {
	const url = window.URL.createObjectURL(
		new window.Blob( [ text ], { type: 'application/json' } )
	);
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = name;
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
}

/**
 * @return {Element} The section.
 */
export default function PushConfig() {
	const { t, i18n } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const [ state, setState ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const fileInput = useRef( null );

	useEffect( () => {
		let active = true;
		fetchPushSettings()
			.then( ( value ) => active && setState( value ) )
			.catch(
				( failure ) => active && setLoadError( detailOf( failure ) )
			);
		return () => {
			active = false;
		};
	}, [] );

	const run = async ( action, success ) => {
		setBusy( true );
		try {
			const next = await action();
			if ( success ) {
				notify( success( next ), 'success' );
			}
			return next;
		} catch ( failure ) {
			notify(
				t( 'admin.settings.push_error', {
					detail: detailOf( failure ),
				} ),
				'error'
			);
			return null;
		} finally {
			setBusy( false );
		}
	};

	const toggle = async ( enabled ) => {
		const next = await run(
			() => savePushEnabled( enabled ),
			( saved ) =>
				t(
					saved.enabled
						? 'admin.settings.push_on'
						: 'admin.settings.push_off'
				)
		);
		if ( next ) {
			setState( next );
		}
	};

	const rotate = async () => {
		if (
			! ( await confirm( {
				title: t( 'admin.settings.push_rotate_confirm_title' ),
				text: t( 'admin.settings.push_rotate_confirm_text' ),
				confirmText: t( 'admin.settings.push_rotate' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		const next = await run( rotatePushKeys, () =>
			t( 'admin.settings.push_rotated' )
		);
		if ( next ) {
			setState( next );
		}
	};

	const exportKeys = async () => {
		if (
			! ( await confirm( {
				title: t( 'admin.settings.push_export_confirm_title' ),
				text: t( 'admin.settings.push_export_confirm_text' ),
				confirmText: t( 'admin.settings.push_export' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		const file = await run( exportPushKeys );
		if ( file ) {
			download(
				keyFileName( window.location.hostname, file.createdAt ),
				keyFileText( file )
			);
			notify( t( 'admin.settings.push_exported' ), 'success' );
		}
	};

	const importKeys = async ( event ) => {
		const chosen = event.target.files?.[ 0 ];
		// The same file can be chosen again.
		event.target.value = '';
		if ( ! chosen ) {
			return;
		}
		const read = readKeyFile( await chosen.text() );
		if ( read.error ) {
			notify( t( importErrorKey( read.error ) ), 'error' );
			return;
		}
		if (
			! ( await confirm( {
				title: t( 'admin.settings.push_import_confirm_title' ),
				text: t( 'admin.settings.push_import_confirm_text' ),
				confirmText: t( 'admin.settings.push_import' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		setBusy( true );
		try {
			const next = await importPushKeys( read.file );
			const outcome = importOutcome( next );
			notify( t( outcome.key, outcome.values ), outcome.severity );
			setState( next );
		} catch ( failure ) {
			const key = importErrorKey( failure?.response?.data?.code );
			notify(
				key
					? t( key )
					: t( 'admin.settings.push_error', {
							detail: detailOf( failure ),
						} ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	const test = async () => {
		const counts = await run( sendPushTest, ( result ) =>
			t( 'admin.settings.push_test_sent', {
				sent: result.sent,
				failed: result.failed,
				removed: result.removed,
			} )
		);
		if ( counts && counts.removed > 0 ) {
			setState( await fetchPushSettings().catch( () => state ) );
		}
	};

	if ( loadError ) {
		return (
			<Alert severity="error" data-testid="qlc-settings-push-error">
				{ t( 'admin.settings.push_load_error', { detail: loadError } ) }
			</Alert>
		);
	}
	if ( ! state ) {
		return null;
	}
	if ( state.cloud ) {
		return (
			<Alert severity="info" data-testid="qlc-settings-push-cloud">
				{ t( 'admin.settings.push_cloud_note' ) }
			</Alert>
		);
	}

	const created = state.createdAt
		? new Date( state.createdAt * 1000 ).toLocaleDateString( i18n.language )
		: '';

	return (
		<Box data-testid="qlc-settings-push">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'admin.settings.push_lead' ) }
			</Typography>
			<FormControlLabel
				control={
					<Switch
						checked={ state.enabled === true }
						disabled={ busy }
						onChange={ ( e ) => toggle( e.target.checked ) }
						slotProps={ {
							input: {
								'data-testid': 'qlc-settings-push-enabled',
							},
						} }
					/>
				}
				label={ t( 'admin.settings.push_enable' ) }
			/>
			<Typography variant="caption" color="textSecondary" display="block">
				{ t( 'admin.settings.push_enable_help' ) }
			</Typography>

			<Box sx={ { mt: 3, pt: 2, borderTop: 1, borderColor: 'divider' } }>
				<Typography variant="subtitle1" component="h3">
					{ t( 'admin.settings.push_keys_heading' ) }
				</Typography>
				<Typography
					variant="body2"
					sx={ { mt: 1 } }
					data-testid="qlc-settings-push-key-status"
				>
					{ state.publicKey
						? t( 'admin.settings.push_keys_ready', {
								date: created,
							} )
						: t( 'admin.settings.push_keys_none' ) }
				</Typography>
				{ state.keyUnreadable && (
					<Alert
						severity="warning"
						sx={ { mt: 1 } }
						data-testid="qlc-settings-push-key-unreadable"
					>
						{ t( 'admin.settings.push_key_unreadable' ) }
					</Alert>
				) }
				<Typography
					variant="body2"
					sx={ { mt: 1 } }
					data-testid="qlc-settings-push-count"
				>
					{ t( 'admin.settings.push_subscriptions', {
						number: state.subscriptions,
					} ) }
				</Typography>
				<Typography
					variant="caption"
					color="textSecondary"
					display="block"
					sx={ { mt: 1 } }
				>
					{ t( 'admin.settings.push_transfer_help' ) }
				</Typography>
				<Stack
					direction="row"
					spacing={ 1 }
					useFlexGap
					sx={ { mt: 2, flexWrap: 'wrap' } }
				>
					{ state.publicKey && ! state.keyUnreadable && (
						<Button
							variant="outlined"
							disabled={ busy }
							onClick={ exportKeys }
							data-testid="qlc-settings-push-export"
						>
							{ t( 'admin.settings.push_export' ) }
						</Button>
					) }
					<Button
						variant="outlined"
						disabled={ busy }
						onClick={ () => fileInput.current?.click() }
						data-testid="qlc-settings-push-import"
					>
						{ t( 'admin.settings.push_import' ) }
					</Button>
					<input
						ref={ fileInput }
						type="file"
						accept=".json,application/json"
						hidden
						onChange={ importKeys }
						data-testid="qlc-settings-push-import-file"
					/>
					{ state.publicKey && (
						<Button
							variant="outlined"
							color="error"
							disabled={ busy }
							onClick={ rotate }
							data-testid="qlc-settings-push-rotate"
						>
							{ t( 'admin.settings.push_rotate' ) }
						</Button>
					) }
				</Stack>
			</Box>

			<Box sx={ { mt: 3, pt: 2, borderTop: 1, borderColor: 'divider' } }>
				<Typography variant="subtitle1" component="h3">
					{ t( 'admin.settings.push_test_heading' ) }
				</Typography>
				<Typography
					variant="caption"
					color="textSecondary"
					display="block"
				>
					{ state.enabled && state.mySubscriptions > 0
						? t( 'admin.settings.push_test_help' )
						: t( 'admin.settings.push_test_not_subscribed' ) }
				</Typography>
				<Button
					variant="outlined"
					sx={ { mt: 1 } }
					disabled={
						busy || ! state.enabled || state.mySubscriptions < 1
					}
					onClick={ test }
					data-testid="qlc-settings-push-test"
				>
					{ t( 'admin.settings.push_test' ) }
				</Button>
			</Box>

			<Typography
				variant="caption"
				color="textSecondary"
				display="block"
				sx={ { mt: 3 } }
			>
				{ t( 'admin.settings.push_cron_note' ) }
			</Typography>
		</Box>
	);
}
