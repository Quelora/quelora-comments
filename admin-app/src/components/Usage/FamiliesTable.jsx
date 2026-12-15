/**
 * The plugin's REST requests of the last week by route family (stage 10, specs/usage-capacity.md §3.1): estimated
 * reads and writes, and per measured request its average time and queries and the peak memory.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Paper,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	Typography,
} from '@mui/material';
import { megabytes } from './usageData';

const COLUMNS = [ 'reads', 'writes', 'time', 'queries', 'memory' ];

/**
 * @param {Object}        props
 * @param {Array<Object>} props.families The API's `families`.
 * @return {Element} The table.
 */
export default function FamiliesTable( { families } ) {
	const { t } = useTranslation();
	return (
		<Paper elevation={ 0 } sx={ { p: 2 } } data-testid="qlc-usage-families">
			<Typography variant="h6" component="h2" sx={ { mb: 1 } }>
				{ t( 'usage.families.title' ) }
			</Typography>
			{ families.length === 0 ? (
				<Typography variant="body2" color="text.secondary">
					{ t( 'usage.families.none' ) }
				</Typography>
			) : (
				<TableContainer>
					<Table size="small">
						<TableHead>
							<TableRow>
								<TableCell>
									{ t( 'usage.families.family' ) }
								</TableCell>
								{ COLUMNS.map( ( column ) => (
									<TableCell key={ column } align="right">
										{ t( `usage.families.${ column }` ) }
									</TableCell>
								) ) }
							</TableRow>
						</TableHead>
						<TableBody>
							{ families.map( ( row ) => (
								<TableRow
									key={ row.family }
									data-testid={ `qlc-usage-family-${ row.family }` }
								>
									<TableCell>
										{ t( `usage.family.${ row.family }` ) }
									</TableCell>
									<TableCell align="right">
										{ row.reads }
									</TableCell>
									<TableCell align="right">
										{ row.writes }
									</TableCell>
									<TableCell align="right">
										{ row.timeMs }
									</TableCell>
									<TableCell align="right">
										{ row.queries }
									</TableCell>
									<TableCell align="right">
										{ megabytes( row.memoryKb * 1024 ) }
									</TableCell>
								</TableRow>
							) ) }
						</TableBody>
					</Table>
				</TableContainer>
			) }
		</Paper>
	);
}
