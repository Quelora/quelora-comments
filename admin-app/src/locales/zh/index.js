/**
 * The zh translations of the app and the date-fns locale of its date pickers.
 *
 * Every namespace except admin.json, gamification.json, cloud.json and usage.json is ported from quelora-dashboard
 * (src/assets/locales/zh/), trimmed to the keys the app uses, with the hide confirmations decision D77 corrected
 * (reports.confirmHideText, comments.deleteConfirmText). Keys the original lacked hold the English text until
 * translated (docs/i18n-missing.md). admin.json holds the strings of the plugin's own shell, gamification.json those
 * of the Gamification tab, cloud.json those of the Cloud tab, usage.json those of the Usage tab.
 *
 * SPDX-License-Identifier: MIT
 */
import { zhCN as dateLocale } from 'date-fns/locale/zh-CN';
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
	dateLocale,
};
