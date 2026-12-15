/**
 * The post form's tabs: General (not for the comment defaults), Comments, Audio (not for the comment defaults: Settings
 * → Audio edits the site's values; plan specs/audio-comments.md §2.3) and Advanced, over a form state that the
 * caller keeps (usePostForm). Split out of PostForm (quelora-dashboard src/components/Post/PostForm.jsx, the
 * `visibleTabs` and their panels) so the Settings tab's Comment defaults section shows the same tabs inline, with
 * the tab's own Save and Cancel bar in place of the form's buttons.
 *
 * The tabs' paper has no border of its own: the theme draws papers as wp-admin panels (decision D79), and this one
 * sits inside a dialog or a settings section.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Box, Paper, Tabs, Tab } from '@mui/material';
import {
	Settings as SettingsIcon,
	RateReview as RateReviewIcon,
	Mic as MicIcon,
	Security as SecurityIcon,
} from '@mui/icons-material';
import GeneralTab from './GeneralTab';
import CommentsTab from './CommentsTab';
import AdvancedTab from './AdvancedTab';
import AudioTab from './AudioTab';

/**
 * @param {Object}                  props
 * @param {Object}                  props.formData           The form state.
 * @param {(event: Object) => void} props.handleChange       A field change.
 * @param {(event: Object) => void} props.handleNumberChange A number field change.
 * @param {Object<string, string>}  props.validationErrors   The problems, by field.
 * @param {string}                  [props.mode]             `create` or `edit`.
 * @param {boolean}                 [props.isGeneralConfig]  Whether the form edits the comment defaults.
 * @param {string}                  [props.variant]          `admin` or `editor`.
 * @return {Element} The tabs.
 */
export default function PostFormTabs( {
	formData,
	handleChange,
	handleNumberChange,
	validationErrors,
	mode = 'create',
	isGeneralConfig = false,
	variant = 'admin',
} ) {
	const { t } = useTranslation();
	const [ activeTab, setActiveTab ] = useState( 0 );

	const visibleTabs = [
		...( isGeneralConfig
			? []
			: [
					{
						key: 'general',
						icon: <SettingsIcon />,
						label: t( 'postForm.general' ),
						component: GeneralTab,
						props: { validationErrors, mode, variant, t },
					},
				] ),
		{
			key: 'comments',
			icon: <RateReviewIcon />,
			label: t( 'postForm.comments' ),
			component: CommentsTab,
			props: {
				handleNumberChange,
				validationErrors,
				showLanguage: isGeneralConfig,
				t,
			},
		},
		...( isGeneralConfig
			? []
			: [
					{
						key: 'audio',
						icon: <MicIcon />,
						label: t( 'postForm.audio' ),
						component: AudioTab,
						props: { t },
					},
				] ),
		{
			key: 'advanced',
			icon: <SecurityIcon />,
			label: t( 'postForm.advanced' ),
			component: AdvancedTab,
			props: { validationErrors, t },
		},
	];

	return (
		<Box className="full-width-tabs">
			<Paper
				elevation={ 0 }
				className="settings-paper"
				sx={ { border: 0 } }
			>
				<Tabs
					value={ activeTab }
					onChange={ ( _event, next ) => setActiveTab( next ) }
					className="settings-tabs"
					variant="scrollable"
					scrollButtons="auto"
					sx={ {
						minHeight: 'unset',
						'& .MuiTab-root': { minHeight: 'unset' },
					} }
				>
					{ visibleTabs.map( ( tab ) => (
						<Tab
							key={ tab.key }
							icon={ tab.icon }
							iconPosition="start"
							label={ tab.label }
							className="settings-tab"
							id={ `qlc-post-tab-${ tab.key }` }
							aria-controls={ `qlc-post-tabpanel-${ tab.key }` }
							data-testid={ `qlc-post-tab-${ tab.key }` }
						/>
					) ) }
				</Tabs>

				{ visibleTabs.map( ( tab, index ) => (
					<div
						key={ tab.key }
						role="tabpanel"
						hidden={ activeTab !== index }
						id={ `qlc-post-tabpanel-${ tab.key }` }
						aria-labelledby={ `qlc-post-tab-${ tab.key }` }
					>
						{ activeTab === index && (
							<tab.component
								formData={ formData }
								handleChange={ handleChange }
								{ ...tab.props }
							/>
						) }
					</div>
				) ) }
			</Paper>
		</Box>
	);
}
