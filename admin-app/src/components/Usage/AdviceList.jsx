/**
 * The Usage tab's advice (stage 10, specs/usage-capacity.md §5), always in the same order, from the cheapest change
 * to the last resort: a persistent object cache, a real cron, less optional work, Quelora Cloud. Each item says
 * where the site stands and what to do.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Chip, Paper, Typography } from '@mui/material';
import { ADVICE } from './usageData';

/** The chip color of each status. */
const COLORS = Object.freeze( {
	good: 'success',
	info: 'default',
	recommended: 'warning',
	critical: 'error',
} );

/**
 * The values an item's text names, formatted.
 *
 * @param {Object}                                    values The item's `values`.
 * @param {(key: string, options?: Object) => string} t      Translates.
 * @return {Object} The interpolation values.
 */
function textValues( values, t ) {
	const services = ( values.services || [] )
		.slice( 0, 3 )
		.map(
			( entry ) =>
				`${ t( `usage.service.${ entry.service }` ) } (${
					entry.callsPerDay
				})`
		)
		.join( ', ' );
	return {
		requests: values.requestsPerDay ?? 0,
		ms: values.timeMs ?? 0,
		minutes: Math.round(
			( values.overduePeak ?? values.overdue ?? 0 ) / 60
		),
		jobs: values.backlog ?? 0,
		calls: values.callsPerDay ?? 0,
		services: services || t( 'usage.advice.no_services' ),
		share: Math.round( ( values.memoryShare ?? 0 ) * 100 ),
	};
}

/**
 * @param {Object}        props
 * @param {Array<Object>} props.items The API's `advice`.
 * @return {Element} The list.
 */
export default function AdviceList( { items } ) {
	const { t } = useTranslation();
	const byId = Object.fromEntries(
		( items || [] ).map( ( item ) => [ item.id, item ] )
	);
	return (
		<Paper elevation={ 0 } sx={ { p: 2 } } data-testid="qlc-usage-advice">
			<Typography variant="h6" component="h2" sx={ { mb: 1 } }>
				{ t( 'usage.advice.title' ) }
			</Typography>
			<Box component="ol" sx={ { m: 0, pl: 0, listStyle: 'none' } }>
				{ ADVICE.filter( ( id ) => byId[ id ] ).map( ( id ) => {
					const item = byId[ id ];
					const values = textValues( item.values || {}, t );
					return (
						<Box
							component="li"
							key={ id }
							data-testid={ `qlc-usage-advice-${ id }` }
							data-status={ item.status }
							sx={ {
								py: 1.5,
								borderTop: 1,
								borderColor: 'divider',
								'&:first-of-type': { borderTop: 0 },
							} }
						>
							<Box
								sx={ {
									display: 'flex',
									alignItems: 'center',
									gap: 1,
									flexWrap: 'wrap',
								} }
							>
								<Typography
									variant="subtitle1"
									component="h3"
									sx={ { fontWeight: 600 } }
								>
									{ t( `usage.advice.${ id }.title` ) }
								</Typography>
								<Chip
									size="small"
									color={ COLORS[ item.status ] || 'default' }
									label={ t(
										`usage.advice.status.${ item.status }`
									) }
								/>
							</Box>
							<Typography variant="body2" sx={ { mt: 0.5 } }>
								{ t(
									`usage.advice.${ id }.${ item.status }`,
									values
								) }
							</Typography>
							{ item.status !== 'good' && (
								<Typography
									variant="body2"
									color="text.secondary"
									sx={ { mt: 0.5 } }
								>
									{ t(
										`usage.advice.${ id }.action`,
										values
									) }
								</Typography>
							) }
						</Box>
					);
				} ) }
			</Box>
		</Paper>
	);
}
