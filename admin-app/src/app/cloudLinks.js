/**
 * The build's settings of the links out to Quelora Cloud (task 5.9, decision D101): where "Learn more" leads (the
 * product page) and where the guided move sends an administrator to choose a plan and create an account. They are set
 * here, at build time, until the cloud publishes its pages and the plugin can read them from the cloud; a site cannot
 * change them. Each must be a plain `https` URL without a query string or fragment, so no link can carry tracking
 * or referral parameters (components/Cloud/cloud.js isPlainLink(); a link that is not plain is not shown). Empty: not
 * published yet, and the screens tell the administrator to ask the Quelora team instead.
 *
 * SPDX-License-Identifier: MIT
 */
export default Object.freeze( {
	productUrl: '',
	signUpUrl: '',
} );
