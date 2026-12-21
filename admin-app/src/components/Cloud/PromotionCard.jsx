/**
 * "About Quelora Cloud" on the Cloud tab in local mode (decision D101; survey §7.4): what the hosted service adds, in a
 * few honest lines, that the plugin keeps working without it (WordPress.org guidelines 5 and 6), the way into the
 * guided move and, when the build names one, a plain link to the product page (no tracking parameter, no remote
 * image: the icon is bundled). A line says when to move (a site that has outgrown its hosting, not to unlock features)
 * and points to the Usage tab (stage 10).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Button, Card, CardContent, Typography } from '@mui/material';
import {
	Cloud as CloudIcon,
	OpenInNew as OpenInNewIcon,
} from '@mui/icons-material';
import AdminLink from '../../platform/router/AdminLink';
import UsageLine from '../Usage/UsageLine';
import { cloudLinks, routeOf } from './cloud';

/** The service's selling points (survey §1.2), in order. */
const POINTS = [ 'hosting', 'moderation', 'realtime', 'push', 'way_back' ];

/** Hides text from the eye but not from screen readers. */
export const visuallyHidden = {
	position: 'absolute',
	width: 1,
	height: 1,
	overflow: 'hidden',
	clip: 'rect(0 0 0 0)',
	whiteSpace: 'nowrap',
};

/**
 * @param {Object}  props
 * @param {Object}  [props.links]   The links out (cloudLinks()); the build's by default.
 * @param {boolean} [props.moving]  Whether the move has started (the button resumes it).
 * @param {boolean} [props.canMove] Whether Quelora Cloud takes new sites (decision D165): without it, no move button.
 * @return {Element} The card.
 */
export default function PromotionCard( {
	links = cloudLinks(),
	moving = false,
	canMove = true,
} ) {
	const { t } = useTranslation();
	return (
		<Card
			component="section"
			aria-labelledby="qlc-cloud-promotion-title"
			data-testid="qlc-cloud-promotion"
		>
			<CardContent
				sx={ {
					display: 'flex',
					gap: 2,
					alignItems: 'flex-start',
				} }
			>
				<CloudIcon
					aria-hidden="true"
					sx={ ( theme ) => ( {
						fontSize: 40,
						color: theme.wp.accentText,
						flexShrink: 0,
					} ) }
				/>
				<Box sx={ { minWidth: 0 } }>
					<Typography
						variant="h6"
						component="h3"
						id="qlc-cloud-promotion-title"
						sx={ { fontWeight: 600, mb: 0.5 } }
					>
						{ t( 'cloud.promotion.title' ) }
					</Typography>
					<Typography variant="body2" sx={ { mb: 1 } }>
						{ t( 'cloud.promotion.lead' ) }
					</Typography>
					<Box component="ul" sx={ { m: 0, mb: 1.5, pl: 2.5 } }>
						{ POINTS.map( ( point ) => (
							<Typography
								component="li"
								variant="body2"
								key={ point }
							>
								{ t( `cloud.promotion.point_${ point }` ) }
							</Typography>
						) ) }
					</Box>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mb: 1 } }
					>
						{ t( 'cloud.promotion.optional' ) }
					</Typography>
					<Box sx={ { mb: 2 } }>
						<UsageLine
							text={ t( 'usage.cloud_tab' ) }
							link={ t( 'usage.cloud_tab_link' ) }
							testId="qlc-cloud-promotion-usage"
						/>
					</Box>
					<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 1 } }>
						{ canMove && (
							<Button
								variant="contained"
								component={ AdminLink }
								to={ routeOf( 'move' ) }
								data-testid="qlc-cloud-promotion-move"
							>
								{ moving
									? t( 'cloud.promotion.resume' )
									: t( 'cloud.promotion.move' ) }
							</Button>
						) }
						{ links.productUrl && (
							<Button
								href={ links.productUrl }
								target="_blank"
								rel="noopener noreferrer"
								endIcon={ <OpenInNewIcon fontSize="small" /> }
								data-testid="qlc-cloud-promotion-learn"
							>
								{ t( 'cloud.promotion.learn' ) }
								<Box component="span" sx={ visuallyHidden }>
									{ t( 'cloud.new_tab' ) }
								</Box>
							</Button>
						) }
					</Box>
				</Box>
			</CardContent>
		</Card>
	);
}
