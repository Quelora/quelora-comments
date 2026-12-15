/**
 * The navigation of a tab's sections, in groups: each group a caption and a list of links, the open section marked
 * (`aria-current="page"`) with wp-admin's accent. Each entry is a link to its route, so it also opens in a new browser
 * tab. The Settings tab (decision D117) and the Gamification tab use it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Typography } from '@mui/material';
import AdminLink from '../../platform/router/AdminLink';

/**
 * @typedef {{key: string, labelKey: string, sections: Array<{key: string, labelKey: string}>}} SectionGroup
 */

/**
 * @param {Object}                  props
 * @param {Array<SectionGroup>}     props.groups   The groups and their sections.
 * @param {string}                  props.current  The open section's key.
 * @param {(key: string) => Object} props.routeOf  The route of a section.
 * @param {string}                  props.label    The navigation's accessible name.
 * @param {string}                  props.idPrefix Prefix of the group captions' ids and of the test ids
 *                                                 (`<prefix>-nav`, `<prefix>-tab-<key>`).
 * @return {Element} The navigation.
 */
export default function SectionNav( {
	groups,
	current,
	routeOf,
	label,
	idPrefix,
} ) {
	const { t } = useTranslation();

	return (
		<Box
			component="nav"
			aria-label={ label }
			data-testid={ `${ idPrefix }-nav` }
		>
			{ groups.map( ( group ) => (
				<Box key={ group.key } sx={ { mb: 2 } }>
					<Typography
						id={ `${ idPrefix }-group-${ group.key }` }
						variant="caption"
						component="div"
						sx={ {
							display: 'block',
							fontWeight: 600,
							color: 'text.secondary',
							textTransform: 'uppercase',
							letterSpacing: '0.04em',
							px: 1.5,
							mb: 0.5,
						} }
					>
						{ t( group.labelKey ) }
					</Typography>
					<Box
						component="ul"
						aria-labelledby={ `${ idPrefix }-group-${ group.key }` }
						sx={ { listStyle: 'none', m: 0, p: 0 } }
					>
						{ group.sections.map( ( entry ) => {
							const open = entry.key === current;
							return (
								<Box
									component="li"
									key={ entry.key }
									sx={ { m: 0 } }
								>
									<Box
										component={ AdminLink }
										to={ routeOf( entry.key ) }
										aria-current={
											open ? 'page' : undefined
										}
										data-testid={ `${ idPrefix }-tab-${ entry.key }` }
										sx={ ( theme ) => ( {
											display: 'block',
											px: 1.5,
											py: 1,
											fontSize: 13,
											lineHeight: 1.4,
											textDecoration: 'none',
											color: 'text.primary',
											borderLeft: '3px solid transparent',
											'&:hover': {
												color: theme.wp.accentText,
												bgcolor: 'action.hover',
											},
											'&:focus-visible': {
												outline: 'none',
												boxShadow: `inset 0 0 0 1.5px ${ theme.wp.accentText }`,
											},
											...( open && {
												fontWeight: 600,
												borderLeftColor:
													theme.wp.accentText,
												bgcolor: 'background.paper',
											} ),
										} ) }
									>
										{ t( entry.labelKey ) }
									</Box>
								</Box>
							);
						} ) }
					</Box>
				</Box>
			) ) }
		</Box>
	);
}
