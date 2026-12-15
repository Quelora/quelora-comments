/**
 * The dashboard's date range bar: quick ranges (today, yesterday, last week, last month), two date pickers with an
 * apply button, and the real-time switch. Ported from quelora-dashboard (src/components/Common/DateRangeSelector.jsx).
 *
 * Port change: the pickers' LocalizationProvider had no `adapterLocale` and showed English dates in every
 * language; the app's DatesProvider (platform/dates/) gives them the date-fns locale of the interface language.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState, useEffect, useCallback } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	Button,
	ButtonGroup,
	Stack,
	Switch,
	FormControlLabel,
} from '@mui/material';
import { DatePicker } from '@mui/x-date-pickers/DatePicker';
import DatesProvider from '../../platform/dates/DatesProvider';

const isSameDay = ( date1, date2 ) => {
	return (
		date1 &&
		date2 &&
		date1.getFullYear() === date2.getFullYear() &&
		date1.getMonth() === date2.getMonth() &&
		date1.getDate() === date2.getDate()
	);
};

const isTodayRange = ( from, to ) => {
	if ( ! from || ! to ) {
		return false;
	}

	const today = new Date();

	if ( ! isSameDay( from, today ) || ! isSameDay( to, today ) ) {
		return false;
	}

	const startOfToday = new Date( today );
	startOfToday.setHours( 0, 0, 0, 0 );

	const endOfDay = new Date( today );
	endOfDay.setHours( 23, 59, 59, 999 );

	return (
		from.getTime() === startOfToday.getTime() &&
		to.getTime() === endOfDay.getTime()
	);
};

/**
 * @param {Object}                         props
 * @param {(range: Object) => void}        [props.onRangeChange]     Receives `{ dateFrom, dateTo }`.
 * @param {(from: Date, to: Date) => void} [props.onDateRangeChange] Receives `( dateFrom, dateTo )`.
 * @param {Date}                           [props.dateFrom]          Start of the range.
 * @param {Date}                           [props.dateTo]            End of the range.
 * @param {boolean}                        [props.isRealTimeActive]  Whether real-time mode is on.
 * @param {(active: boolean) => void}      [props.onRealTimeToggle]  Receives the new real-time state.
 * @return {Element} The bar.
 */
const DateRangeSelector = ( {
	onRangeChange,
	onDateRangeChange,
	dateFrom: propDateFrom,
	dateTo: propDateTo,
	isRealTimeActive,
	onRealTimeToggle,
} ) => {
	const { t } = useTranslation();

	const initialDateFrom = propDateFrom ?? null;
	const initialDateTo = propDateTo ?? null;

	const [ dateFrom, setDateFrom ] = useState( initialDateFrom );
	const [ dateTo, setDateTo ] = useState( initialDateTo );
	const [ activeButton, setActiveButton ] = useState(
		isTodayRange( initialDateFrom, initialDateTo ) ? 'today' : null
	);
	const [ isInternalRealTimeActive, setIsInternalRealTimeActive ] =
		useState( isRealTimeActive );

	const dispatchChange = useCallback(
		( from, to ) => {
			if ( onRangeChange ) {
				onRangeChange( { dateFrom: from, dateTo: to } );
			}
			if ( onDateRangeChange ) {
				onDateRangeChange( from, to );
			}
		},
		[ onRangeChange, onDateRangeChange ]
	);

	useEffect( () => {
		const newDateFrom = propDateFrom ?? null;
		const newDateTo = propDateTo ?? null;

		setDateFrom( newDateFrom );
		setDateTo( newDateTo );
		setActiveButton(
			isTodayRange( newDateFrom, newDateTo ) ? 'today' : null
		);
		setIsInternalRealTimeActive( isRealTimeActive );
	}, [ propDateFrom, propDateTo, isRealTimeActive ] );

	const handleRealTimeSwitch = ( event ) => {
		const isActive = event.target.checked;
		setIsInternalRealTimeActive( isActive );

		if ( onRealTimeToggle ) {
			onRealTimeToggle( isActive );
		}

		if ( isActive ) {
			setActiveButton( null );
		}
	};

	const handleQuickRangeSelect = ( range ) => {
		if ( isInternalRealTimeActive && onRealTimeToggle ) {
			onRealTimeToggle( false );
		}
		setIsInternalRealTimeActive( false );

		const today = new Date();
		let fromDate, toDate;

		const startOfDay = new Date( today );
		startOfDay.setHours( 0, 0, 0, 0 );
		const endOfDay = new Date( today );
		endOfDay.setHours( 23, 59, 59, 999 );

		switch ( range ) {
			case 'today':
				fromDate = startOfDay;
				toDate = endOfDay;
				break;
			case 'yesterday': {
				const yesterday = new Date( today );
				yesterday.setDate( yesterday.getDate() - 1 );
				fromDate = new Date( yesterday );
				fromDate.setHours( 0, 0, 0, 0 );
				toDate = new Date( yesterday );
				toDate.setHours( 23, 59, 59, 999 );
				break;
			}
			case 'lastWeek':
				fromDate = new Date( today );
				fromDate.setDate( fromDate.getDate() - 7 );
				fromDate.setHours( 0, 0, 0, 0 );
				toDate = endOfDay;
				break;
			case 'lastMonth':
				fromDate = new Date( today );
				fromDate.setMonth( fromDate.getMonth() - 1 );
				fromDate.setHours( 0, 0, 0, 0 );
				toDate = endOfDay;
				break;
			default:
				return;
		}

		setDateFrom( fromDate );
		setDateTo( toDate );
		setActiveButton( range );

		dispatchChange( fromDate, toDate );
	};

	const handleDateFromChange = ( newValue ) => {
		if ( isInternalRealTimeActive && onRealTimeToggle ) {
			onRealTimeToggle( false );
		}
		setIsInternalRealTimeActive( false );
		setActiveButton( null );
		if ( newValue && dateTo && newValue > dateTo ) {
			setDateFrom( newValue );
			setDateTo( newValue );
		} else {
			setDateFrom( newValue );
		}
	};

	const handleDateToChange = ( newValue ) => {
		if ( isInternalRealTimeActive && onRealTimeToggle ) {
			onRealTimeToggle( false );
		}
		setIsInternalRealTimeActive( false );
		setActiveButton( null );
		if ( newValue && dateFrom && newValue < dateFrom ) {
			setDateTo( newValue );
			setDateFrom( newValue );
		} else {
			setDateTo( newValue );
		}
	};

	const handleCustomRangeSelect = () => {
		if ( dateFrom && dateTo ) {
			if ( isInternalRealTimeActive && onRealTimeToggle ) {
				onRealTimeToggle( false );
			}
			setIsInternalRealTimeActive( false );

			setActiveButton( 'custom' );
			dispatchChange( dateFrom, dateTo );
		}
	};

	const quickButton = ( range, labelKey ) => (
		<Button
			onClick={ () => handleQuickRangeSelect( range ) }
			variant={ activeButton === range ? 'contained' : 'outlined' }
			data-testid={ `qlc-range-${ range }` }
			sx={ {
				flex: { xs: '1 1 45%', sm: 'auto' },
				m: { xs: 0.5, sm: 0 },
			} }
		>
			{ t( labelKey ) }
		</Button>
	);

	return (
		<Box
			sx={ {
				display: 'flex',
				justifyContent: 'flex-end',
				mb: 2,
				width: '100%',
				flexDirection: { xs: 'column', md: 'row' },
				gap: { xs: 1, md: 0 },
			} }
		>
			<FormControlLabel
				control={
					<Switch
						checked={ Boolean( isInternalRealTimeActive ) }
						onChange={ handleRealTimeSwitch }
						color="primary"
						data-testid="qlc-realtime-switch"
					/>
				}
				label={ t( 'common.realtime' ) || 'Real-Time' }
				sx={ {
					mr: { sm: 2 },
					alignSelf: { xs: 'flex-start', sm: 'center' },
					order: { xs: 3, md: 1 },
				} }
			/>

			<Stack
				direction={ { xs: 'column', sm: 'row' } }
				alignItems={ { xs: 'stretch', sm: 'center' } }
				spacing={ { xs: 1, sm: 1 } }
				sx={ {
					width: { xs: '100%', md: 'auto' },
					order: { xs: 1, md: 2 },
				} }
			>
				<ButtonGroup
					variant="outlined"
					size="small"
					sx={ {
						mr: { sm: 1 },
						mb: { xs: 1, sm: 0 },
						flexWrap: { xs: 'wrap', sm: 'nowrap' },
						justifyContent: { xs: 'center', sm: 'flex-start' },
					} }
				>
					{ quickButton( 'today', 'common.rangedate.today' ) }
					{ quickButton( 'yesterday', 'common.rangedate.yesterday' ) }
					{ quickButton( 'lastWeek', 'common.rangedate.last_week' ) }
					{ quickButton(
						'lastMonth',
						'common.rangedate.last_month'
					) }
				</ButtonGroup>

				<DatesProvider>
					<Stack
						direction={ { xs: 'column', sm: 'row' } }
						spacing={ { xs: 1, sm: 1 } }
						sx={ { width: { xs: '100%', sm: 'auto' } } }
					>
						<DatePicker
							value={ dateFrom }
							onChange={ handleDateFromChange }
							slotProps={ {
								textField: {
									size: 'small',
									sx: {
										width: { xs: '100%', sm: 160 },
									},
									placeholder: t( 'common.rangedate.from' ),
									disabled: isInternalRealTimeActive,
								},
							} }
						/>
						<DatePicker
							value={ dateTo }
							onChange={ handleDateToChange }
							slotProps={ {
								textField: {
									size: 'small',
									sx: {
										width: { xs: '100%', sm: 160 },
									},
									placeholder: t( 'common.rangedate.to' ),
									disabled: isInternalRealTimeActive,
								},
							} }
						/>
						<Button
							variant="contained"
							size="small"
							onClick={ handleCustomRangeSelect }
							disabled={
								! dateFrom ||
								! dateTo ||
								isInternalRealTimeActive
							}
							sx={ {
								minWidth: { xs: '100%', sm: 80 },
								mt: { xs: 1, sm: 0 },
							} }
						>
							{ t( 'common.rangedate.apply' ) }
						</Button>
					</Stack>
				</DatesProvider>
			</Stack>
		</Box>
	);
};

export default DateRangeSelector;
