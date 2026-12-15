/**
 * The en translations of the app. Its date pickers need no date-fns locale: their adapter defaults to `en-US`
 * (platform/dates/DatesProvider.jsx).
 *
 * Every namespace except admin.json, gamification.json, cloud.json and usage.json is ported from quelora-dashboard
 * (src/assets/locales/en/), trimmed to the keys the app uses, with the keys the original used but did not define
 * (specs/admin-ui-porting.md §2.7) and the hide confirmations decision D77 corrected (reports.confirmHideText,
 * comments.deleteConfirmText). admin.json holds the strings of the plugin's own shell, gamification.json those of the
 * Gamification tab, cloud.json those of the Cloud tab, usage.json those of the Usage tab. English is bundled with the
 * app: it is the fallback of every other language, and every key it has must be in every other language
 * (tools/check-i18n.mjs).
 *
 * SPDX-License-Identifier: MIT
 */
import client from './client.json';
import setup from './setup.json';
import postForm from './postForm.json';
import jobs from './jobs.json';
import dashboard from './dashboard.json';
import comments from './comments.json';
import users from './users.json';
import common from './common.json';
import clientPosts from './clientPosts.json';
import reports from './reports.json';
import trash from './trash.json';
import moderationAnalytics from './moderationAnalytics.json';
import sidebar from './sidebar.json';
import profileAnalytics from './profileAnalytics.json';
import admin from './admin.json';
import gamification from './gamification.json';
import cloud from './cloud.json';
import usage from './usage.json';

export default {
	translation: {
		client,
		setup,
		postForm,
		jobs,
		dashboard,
		comments,
		users,
		common,
		clientPosts,
		reports,
		trash,
		moderationAnalytics,
		sidebar,
		profileAnalytics,
		admin,
		gamification,
		cloud,
		usage,
	},
};
