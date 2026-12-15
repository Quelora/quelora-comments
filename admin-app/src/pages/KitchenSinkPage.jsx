/**
 * Every MUI component kind the ported screens use, on one page, to check the style isolation in wp-admin
 * (specs/admin-ui-porting.md T2): each must have the WordPress look (D79), and each popup must open inside the
 * app's root element. Below them, the app's own building blocks: the confirmations, prompts and toasts (T6), the
 * dashboard's common components (T7) and the post form (T11). A test fixture, not a screen: it has no tab and opens
 * only from its URL (`tab=components`) on sites with WP_DEBUG.
 *
 * Labels come from the dashboard's translations, so a language switch shows here too.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Autocomplete,
	Box,
	Button,
	Checkbox,
	Chip,
	Dialog,
	DialogActions,
	DialogContent,
	DialogTitle,
	Divider,
	FormControl,
	FormControlLabel,
	InputLabel,
	Menu,
	MenuItem,
	Paper,
	Select,
	Slider,
	Snackbar,
	Stack,
	Tab,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableRow,
	Tabs,
	TextField,
	ToggleButton,
	ToggleButtonGroup,
	Tooltip,
} from '@mui/material';
import { DatePicker } from '@mui/x-date-pickers/DatePicker';
import DatesProvider from '../platform/dates/DatesProvider';
import CommonSample from './kitchen-sink/CommonSample';
import NotifySample from './kitchen-sink/NotifySample';
import PostFormSample from './kitchen-sink/PostFormSample';

/**
 * @return {Element} The page.
 */
export default function KitchenSinkPage() {
	const { t } = useTranslation();
	const [ tab, setTab ] = useState( 0 );
	const [ view, setView ] = useState( 'today' );
	const [ menuAnchor, setMenuAnchor ] = useState( null );
	const [ dialogOpen, setDialogOpen ] = useState( false );
	const [ snackbarOpen, setSnackbarOpen ] = useState( false );
	const [ date, setDate ] = useState( null );
	const [ status, setStatus ] = useState( 'restore' );

	const options = [
		t( 'sidebar.posts' ),
		t( 'sidebar.reports' ),
		t( 'sidebar.trash' ),
	];

	return (
		<Paper sx={ { p: 3, mt: 3 } } data-testid="qlc-kitchen-sink">
			<Stack spacing={ 3 }>
				<Tabs
					value={ tab }
					onChange={ ( e, value ) => setTab( value ) }
				>
					<Tab label={ t( 'sidebar.posts' ) } />
					<Tab label={ t( 'sidebar.reports' ) } />
					<Tab label={ t( 'sidebar.trash' ) } />
				</Tabs>
				<Stack direction="row" spacing={ 2 } alignItems="center">
					<TextField
						label={ t( 'common.user' ) }
						defaultValue="Ada"
						data-testid="qlc-text-field"
					/>
					<FormControl sx={ { minWidth: 160 } }>
						<InputLabel id="qlc-ks-select">
							{ t( 'common.actions' ) }
						</InputLabel>
						<Select
							labelId="qlc-ks-select"
							label={ t( 'common.actions' ) }
							value={ status }
							onChange={ ( event ) =>
								setStatus( event.target.value )
							}
							data-testid="qlc-select"
						>
							<MenuItem value="restore">
								{ t( 'common.restore' ) }
							</MenuItem>
							<MenuItem value="delete">
								{ t( 'common.delete' ) }
							</MenuItem>
						</Select>
					</FormControl>
					<Autocomplete
						options={ options }
						sx={ { width: 220 } }
						renderInput={ ( params ) => (
							<TextField
								{ ...params }
								label={ t( 'common.view' ) }
								data-testid="qlc-autocomplete"
							/>
						) }
					/>
					<DatesProvider>
						<DatePicker
							label={ t( 'common.from' ) }
							value={ date }
							onChange={ setDate }
						/>
					</DatesProvider>
				</Stack>
				<Stack direction="row" spacing={ 2 } alignItems="center">
					<FormControlLabel
						control={ <Checkbox defaultChecked /> }
						label={ t( 'common.realtime' ) }
					/>
					<Slider
						defaultValue={ 40 }
						sx={ { width: 200 } }
						aria-label={ t( 'common.zoom' ) }
					/>
					<ToggleButtonGroup
						exclusive
						value={ view }
						onChange={ ( e, value ) => value && setView( value ) }
					>
						<ToggleButton value="today">
							{ t( 'common.today' ) }
						</ToggleButton>
						<ToggleButton value="last_week">
							{ t( 'common.last_week' ) }
						</ToggleButton>
					</ToggleButtonGroup>
					<Chip label={ t( 'common.success' ) } color="success" />
					<Chip label={ t( 'common.deleted' ) } variant="outlined" />
				</Stack>
				<Stack direction="row" spacing={ 2 }>
					<Button
						variant="contained"
						onClick={ () => setDialogOpen( true ) }
						data-testid="qlc-open-dialog"
					>
						{ t( 'common.view' ) }
					</Button>
					<Button
						variant="outlined"
						onClick={ ( event ) =>
							setMenuAnchor( event.currentTarget )
						}
						data-testid="qlc-open-menu"
					>
						{ t( 'common.actions' ) }
					</Button>
					<Tooltip title={ t( 'common.copy_to_clipboard' ) }>
						<Button data-testid="qlc-tooltip-target">
							{ t( 'common.copy' ) }
						</Button>
					</Tooltip>
					<Button
						onClick={ () => setSnackbarOpen( true ) }
						data-testid="qlc-open-snackbar"
					>
						{ t( 'common.send' ) }
					</Button>
				</Stack>
				<Alert severity="info">
					{ t( 'common.no_data_available' ) }
				</Alert>
				<Table size="small">
					<TableHead>
						<TableRow>
							<TableCell>{ t( 'common.user' ) }</TableCell>
							<TableCell>{ t( 'common.actions' ) }</TableCell>
						</TableRow>
					</TableHead>
					<TableBody>
						<TableRow>
							<TableCell>Ada</TableCell>
							<TableCell>{ t( 'common.restore' ) }</TableCell>
						</TableRow>
					</TableBody>
				</Table>
				<Divider />
				<NotifySample />
				<Divider />
				<CommonSample />
				<Divider />
				<PostFormSample />
			</Stack>

			<Menu
				anchorEl={ menuAnchor }
				open={ Boolean( menuAnchor ) }
				onClose={ () => setMenuAnchor( null ) }
			>
				<MenuItem onClick={ () => setMenuAnchor( null ) }>
					{ t( 'common.restore' ) }
				</MenuItem>
				<MenuItem onClick={ () => setMenuAnchor( null ) }>
					{ t( 'common.delete' ) }
				</MenuItem>
			</Menu>
			<Dialog
				open={ dialogOpen }
				onClose={ () => setDialogOpen( false ) }
			>
				<DialogTitle>{ t( 'common.are_you_sure' ) }</DialogTitle>
				<DialogContent>
					<Box sx={ { pt: 1 } }>
						<TextField label={ t( 'common.user' ) } fullWidth />
					</Box>
				</DialogContent>
				<DialogActions>
					<Button onClick={ () => setDialogOpen( false ) }>
						{ t( 'common.cancel' ) }
					</Button>
					<Button
						variant="contained"
						onClick={ () => setDialogOpen( false ) }
					>
						{ t( 'common.ok' ) }
					</Button>
				</DialogActions>
			</Dialog>
			<Snackbar
				open={ snackbarOpen }
				autoHideDuration={ 4000 }
				onClose={ () => setSnackbarOpen( false ) }
			>
				<Alert severity="success">{ t( 'common.success' ) }</Alert>
			</Snackbar>
		</Paper>
	);
}
