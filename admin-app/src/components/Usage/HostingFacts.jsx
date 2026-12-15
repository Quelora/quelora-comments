/**
 * The hosting as the plugin sees it now (stage 10, specs/usage-capacity.md §4.2): the object cache, APCu, how WP-Cron
 * runs, the job queue, and the memory limit of the widget's requests against the last week's peak.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Paper,
	Table,
	TableBody,
	TableCell,
	TableRow,
	Typography,
} from '@mui/material';
import { megabytes } from './usageData';

/**
 * How WP-Cron runs: by the server's cron, on visits, or disabled with nothing running it.
 *
 * @param {Object} facts The API's `facts`.
 * @return {string} The key's last part.
 */
function cronState( facts ) {
	if ( facts.realCron === true ) {
		return 'server';
	}
	if ( facts.cronDisabled ) {
		return 'stopped';
	}
	return 'visits';
}

/**
 * @param {Object} props
 * @param {Object} props.facts       The API's `facts`.
 * @param {Object} props.queue       The API's `queue`.
 * @param {Object} props.week        The API's `week`.
 * @param {number} props.memoryShare The API's `memoryShare`.
 * @param {Object} [props.storage]   The API's `storage`: the stored recordings of audio comments (stage 11.3).
 * @return {Element} The facts.
 */
export default function HostingFacts( {
	facts,
	queue,
	week,
	memoryShare,
	storage = {},
} ) {
	const { t } = useTranslation();
	const limit = megabytes( facts.memoryLimit );
	const peak = megabytes( ( week.memoryKb || 0 ) * 1024 );
	const rows = [
		[
			'object_cache',
			t(
				facts.objectCache ? 'usage.facts.present' : 'usage.facts.absent'
			),
		],
		[
			'apcu',
			t(
				facts.apcu ? 'usage.facts.available' : 'usage.facts.unavailable'
			),
		],
		[ 'cron', t( `usage.facts.cron_${ cronState( facts ) }` ) ],
		[
			'queue',
			t( 'usage.facts.queue_value', {
				due: queue.due || 0,
				minutes: Math.round( ( queue.oldestSeconds || 0 ) / 60 ),
			} ),
		],
		[
			'memory',
			limit === null
				? t( 'usage.facts.memory_unlimited', { peak } )
				: t( 'usage.facts.memory_value', {
						limit,
						peak,
						share: Math.round( ( memoryShare || 0 ) * 100 ),
					} ),
		],
		[
			'audio',
			t( 'usage.facts.audio_value', {
				count: storage.audio?.recordings || 0,
				size: megabytes( storage.audio?.bytes || 0 ) ?? 0,
			} ),
		],
	];
	return (
		<Paper elevation={ 0 } sx={ { p: 2 } } data-testid="qlc-usage-facts">
			<Typography variant="h6" component="h2" sx={ { mb: 1 } }>
				{ t( 'usage.facts.title' ) }
			</Typography>
			<Table size="small">
				<TableBody>
					{ rows.map( ( [ key, value ] ) => (
						<TableRow
							key={ key }
							data-testid={ `qlc-usage-fact-${ key }` }
						>
							<TableCell component="th" scope="row">
								{ t( `usage.facts.${ key }` ) }
							</TableCell>
							<TableCell>{ value }</TableCell>
						</TableRow>
					) ) }
				</TableBody>
			</Table>
		</Paper>
	);
}
