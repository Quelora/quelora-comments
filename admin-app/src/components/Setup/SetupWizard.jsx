/**
 * The setup wizard (`tab=setup`, specs/admin-ui-porting.md T19): Basics, Authentication, Selectors and Done, the
 * current step in the URL (`&step=`), so a reload or the browser's back and forward keep it. The entered values live
 * here, above the steps, so Back and Next keep them. Ported from quelora-dashboard
 * (src/components/Setup/SetupWizard.jsx); the rules and the port changes are in ./setupWizard.js.
 *
 * wp-admin draws the page frame, so the original's own app bar, animated background, language menu and footer are
 * gone; the stepper heads the card instead.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	CircularProgress,
	Divider,
	Paper,
	Step,
	StepLabel,
	Stepper,
} from '@mui/material';
import { fetchSessionClients } from '../../api/settings';
import { completeSetup } from '../../api/setup';
import { SITE_CID } from '../../platform/site';
import { navigate } from '../../platform/router/navigate';
import { useAdminRoute } from '../../platform/router/useAdminRoute';
import BasicsStep from './steps/BasicsStep';
import AuthStep from './steps/AuthStep';
import SelectorsStep from './steps/SelectorsStep';
import DoneStep from './steps/DoneStep';
import {
	initialForm,
	LAST_INPUT_STEP,
	setupFields,
	stepOf,
	STEPS,
	validateStep,
} from './setupWizard';

/**
 * @param {Object}     props
 * @param {Object}     props.bootstrap    The bootstrap object (platform/bootstrap.js).
 * @param {boolean}    props.configured   Whether the site is set up.
 * @param {() => void} props.onConfigured Called once the wizard saved.
 * @return {Element} The wizard.
 */
export default function SetupWizard( { bootstrap, configured, onConfigured } ) {
	const { t } = useTranslation();
	const route = useAdminRoute();
	const step = stepOf( route.step, configured );
	const [ formData, setFormData ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );
	const [ saved, setSaved ] = useState( false );

	useEffect( () => {
		let active = true;
		fetchSessionClients()
			.then( ( clients ) => clients[ 0 ] || null )
			// Without the saved settings the wizard starts from WordPress's values; the save still works.
			.catch( () => null )
			.then( ( client ) => {
				if ( active ) {
					setFormData( initialForm( client, bootstrap ) );
				}
			} );
		return () => {
			active = false;
		};
	}, [ bootstrap ] );

	// An unknown or not yet reachable step is replaced in the URL by the one shown.
	useEffect( () => {
		if ( route.step !== String( step ) ) {
			navigate( { tab: 'setup', step }, { replace: true } );
		}
	}, [ route.step, step ] );

	// The last step opens once the app knows the site is set up: navigating in the same tick as onConfigured() would
	// render the new URL with the old state, and the effect above would send it back to the selectors.
	useEffect( () => {
		if ( saved && configured ) {
			setSaved( false );
			setErrors( {} );
			navigate( { tab: 'setup', step: LAST_INPUT_STEP + 1 } );
		}
	}, [ saved, configured ] );

	if ( ! formData ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }>
				<CircularProgress />
			</Box>
		);
	}

	const updateForm = ( updates ) =>
		setFormData( ( previous ) => ( { ...previous, ...updates } ) );

	const goTo = ( next ) => {
		setErrors( {} );
		navigate( { tab: 'setup', step: next } );
	};

	const handleNext = async () => {
		const problems = validateStep( step, formData, t );
		if ( Object.keys( problems ).length > 0 ) {
			setErrors( problems );
			return;
		}
		if ( step !== LAST_INPUT_STEP ) {
			goTo( step + 1 );
			return;
		}
		setSaving( true );
		setSaveError( '' );
		try {
			await completeSetup( SITE_CID, setupFields( formData ) );
			onConfigured();
			setSaved( true );
		} catch ( error ) {
			setSaveError(
				typeof error === 'string' ? error : t( 'common.error' )
			);
		} finally {
			setSaving( false );
		}
	};

	const stepProps = { formData, errors, onChange: updateForm, bootstrap };

	return (
		<Box
			sx={ { display: 'flex', justifyContent: 'center' } }
			data-testid="qlc-setup-wizard"
		>
			<Paper
				elevation={ 2 }
				sx={ {
					width: '100%',
					maxWidth: step === STEPS.length ? 720 : 600,
					p: { xs: 3, sm: 4 },
				} }
			>
				<Stepper
					activeStep={ step - 1 }
					alternativeLabel
					sx={ { mb: 4 } }
				>
					{ STEPS.map( ( key, index ) => (
						<Step key={ key }>
							<StepLabel>
								{ t( `setup.wizard_steps.step${ index + 1 }` ) }
							</StepLabel>
						</Step>
					) ) }
				</Stepper>

				<Box data-testid={ `qlc-setup-step-${ STEPS[ step - 1 ] }` }>
					{ step === 1 && <BasicsStep { ...stepProps } /> }
					{ step === 2 && <AuthStep { ...stepProps } /> }
					{ step === 3 && <SelectorsStep { ...stepProps } /> }
					{ step === 4 && (
						<DoneStep
							formData={ formData }
							onDashboard={ () => navigate( {} ) }
							onSettings={ () => navigate( { tab: 'settings' } ) }
						/>
					) }
				</Box>

				{ saveError && (
					<Alert
						severity="error"
						sx={ { mt: 3 } }
						data-testid="qlc-setup-error"
					>
						{ saveError }
					</Alert>
				) }

				{ step <= LAST_INPUT_STEP && (
					<>
						<Divider sx={ { mt: 4, mb: 2 } } />
						<Box
							sx={ {
								display: 'flex',
								justifyContent: 'space-between',
							} }
						>
							<Button
								variant="outlined"
								onClick={ () => goTo( step - 1 ) }
								disabled={ step === 1 || saving }
								data-testid="qlc-setup-back"
							>
								{ t( 'setup.nav.back' ) }
							</Button>
							<Button
								variant="contained"
								onClick={ handleNext }
								disabled={ saving }
								startIcon={
									saving ? (
										<CircularProgress
											size={ 16 }
											color="inherit"
										/>
									) : null
								}
								data-testid="qlc-setup-next"
							>
								{ step === LAST_INPUT_STEP
									? t( 'setup.nav.finish' )
									: t( 'setup.nav.next' ) }
							</Button>
						</Box>
					</>
				) }
			</Paper>
		</Box>
	);
}
