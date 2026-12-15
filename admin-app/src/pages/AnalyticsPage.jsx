/**
 * The Analytics tab (`tab=analytics`, specs/admin-ui-porting.md T17): post analytics (`section=posts`, the default)
 * and moderation analytics (`section=moderation`), which the dashboard had as two sidebar entries. The date range is
 * the tab's, so switching section keeps it; it starts as the first section's default (the last 30 days for posts,
 * the last seven for moderation, as the original screens).
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Box, Tab, Tabs } from '@mui/material';
import {
	ANALYTICS_SECTIONS,
	analyticsSection,
	lastDaysRange,
} from '../components/Dashboard/statsData';
import { navigate } from '../platform/router/navigate';
import { useAdminRoute } from '../platform/router/useAdminRoute';
import ModerationAnalyticsPage from './ModerationAnalyticsPage';
import PostStatsPage from './PostStatsPage';

/** Each section's label and default range (days before today). */
const SECTIONS = {
	posts: { label: 'sidebar.post_analytics', days: 30 },
	moderation: { label: 'sidebar.moderation_analytics', days: 6 },
};

/**
 * @return {Element} The tab.
 */
export default function AnalyticsPage() {
	const { t } = useTranslation();
	const route = useAdminRoute();
	const section = analyticsSection( route.section );
	const [ dateRange, setDateRange ] = useState( () =>
		lastDaysRange( SECTIONS[ section ].days )
	);

	return (
		<Box data-testid="qlc-analytics">
			<Tabs
				value={ section }
				onChange={ ( event, value ) =>
					navigate( { tab: 'analytics', section: value } )
				}
				sx={ { mb: 3, borderBottom: 1, borderColor: 'divider' } }
			>
				{ ANALYTICS_SECTIONS.map( ( value ) => (
					<Tab
						key={ value }
						value={ value }
						label={ t( SECTIONS[ value ].label ) }
						data-testid={ `qlc-analytics-section-${ value }` }
					/>
				) ) }
			</Tabs>
			{ section === 'posts' ? (
				<PostStatsPage
					dateRange={ dateRange }
					onDateRangeChange={ setDateRange }
				/>
			) : (
				<ModerationAnalyticsPage
					dateRange={ dateRange }
					onDateRangeChange={ setDateRange }
				/>
			) }
		</Box>
	);
}
