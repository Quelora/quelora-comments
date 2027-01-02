=== Quelora Comments – Community Comment System ===
Contributors: quelora
Tags: comments, comment system, reactions, gamification, moderation
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.6
License: MIT
License URI: https://opensource.org/licenses/MIT

Turn your readers into a community: replies, likes, followers, notifications and easy moderation. Free, and on your own site.

== Description ==

**Turn your readers into a community.** Swap the plain WordPress comment form for a lively conversation. No code needed.

* 💬 **Replies, likes and mentions**, with emoji, GIFs and videos
* 👥 **Profiles and followers**, so readers come back
* 🔔 **Notifications** on your site, by e-mail or push
* 🏆 **Points, levels and rewards**, if you want them
* 🛡️ **Easy moderation**, with help against spam and insults
* 📱 **Great on phones**
* 🌍 **12 languages**
* 🔒 **Free, and your data stays on your site**

Readers take part with an account on your site. You can bring in the comments you already have.

☁️ **Coming soon: Quelora Cloud**, an optional service for very large communities, expected around mid-2027.

https://www.youtube.com/watch?v=tII7KOkLYOA

== Installation ==

1. In your WordPress dashboard, go to Plugins → Add New Plugin and search for "Quelora Comments".
2. Install it and activate it.
3. Open Quelora in the menu and follow the wizard: a name, where the comments appear and, if you like, bringing in the
   comments you already have.

The comments now appear on every post that allows them.

== Frequently Asked Questions ==

= Who can comment? =

Anyone can read. To comment, readers sign in with their account on your site; turn on registration in Settings → General
if you want new members to join.

= Is it a full comment system? =

Yes. It is a self-hosted comment system with social features: nested replies, reactions (likes), member profiles,
followers and email notifications take the place of your theme's comment form.

= Does it help against spam? =

Yes. Readers need an account, and you can turn on anti-spam help: Akismet, Cloudflare Turnstile or Google reCAPTCHA.

= Is it an alternative to Disqus or Facebook comments? =

Yes. Readers use their account on your site, there are no ads, and the comments stay in your own database. There is no
importer for Disqus or Facebook: the wizard copies the comments that are already in WordPress.

= Can I keep the comments I already have? =

Yes. The wizard copies your approved WordPress comments, with their threads and dates. The originals are never changed.

= Can the comments show in the page instead of a panel? =

Yes, on computers: Quelora → Comments → Settings → General → "Show comments". Phones always use the panel.

= What are the points and rewards? =

An optional game for your community: members earn points and coins when they take part, level up, and spend the coins in a
shop. It is off until you turn it on in Quelora → Comments → Gamification.

= Will my hosting cope? =

Quelora → Comments → Usage shows how much work the comments give your hosting and, if it grows, what to do first.

= Do I need Quelora Cloud? =

No, and it is not open yet: we expect to launch it around mid-2027. The plugin runs on your own hosting.

= What about my readers' privacy? =

Comments and profiles stay in your database, and WordPress's own tools export or erase a member's data. Settings → Privacy
→ Policy Guide has a text you can use.

= What happens if I delete the plugin? =

The comments are kept, so you can install it again. To remove everything, first turn on "Delete all data when the plugin
is deleted" in Quelora → Comments → Settings → General.

= Which outside services does it use, and what does each one receive? =

The plugin works without any of these services. Each one is used only in the case described, and most need you to turn
them on with your own key in Quelora → Comments → Settings. [Full
detail](https://github.com/Quelora/quelora-comments/blob/main/docs/external-services.md).

* **Quelora Cloud** (coming soon): Not open yet; expected around mid-2027. It will be able to host your community data instead of your site. Nothing is sent until an administrator accepts its terms and connects the site. While connected, it receives the site's identifier and addresses; if you move the community to it, it stores the comments, posts' titles and excerpts, and accounts' names, e-mail addresses and avatars, and visitors' browsers contact it directly, with their IP address. [Terms](https://quelora.org/comments/terms), [privacy](https://quelora.org/comments/privacy).
* **Quelora Cloud availability**: When an administrator presses "Check availability" or connects, the site reads https://comments.quelora.org/cloud.json and sends no site data. [Terms](https://quelora.org/comments/terms), [privacy](https://quelora.org/comments/privacy).
* **Gravatar** (profile pictures): Visitors' browsers load members' pictures as WordPress does, usually from secure.gravatar.com, with a hash of the member's e-mail address. Turn it off in Settings → Discussion. [Terms](https://automattic.com/tos/), [privacy](https://automattic.com/privacy/).
* **Akismet** (spam): Only if the Akismet plugin is active with a key. For each comment it receives the text, the author's name, and the visitor's IP address and browser. [Terms](https://akismet.com/tos/), [privacy](https://automattic.com/privacy/).
* **Cloudflare Turnstile** (captcha): If you choose it. Browsers load its script and the site checks each comment's captcha, with the visitor's IP address, at challenges.cloudflare.com. [Terms](https://www.cloudflare.com/terms/), [privacy](https://www.cloudflare.com/privacypolicy/).
* **Google reCAPTCHA** (captcha): If you choose it. Browsers load its script and the site checks each comment's captcha, with the visitor's IP address, at www.google.com. [Terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy).
* **Detoxifi** (toxicity filter): If you turn it on. The text and language of each comment go to the address you enter, a service you run or choose, under its own terms.
* **WordPress AI Client** (AI moderation): If you turn it on, on WordPress 7.0 or later. The text of each comment goes, through WordPress, to the AI provider you set up in Settings → Connectors, under that provider's terms.
* **Google Cloud Translation**: If you turn it on. The text to translate, or whose language to detect, goes to translation.googleapis.com. [Terms](https://cloud.google.com/terms), [privacy](https://policies.google.com/privacy).
* **Detect Language**: If you turn it on. The text of each comment goes to ws.detectlanguage.com. [Terms](https://detectlanguage.com/terms), [privacy](https://detectlanguage.com/privacy_policy).
* **Giphy** (GIFs): If you turn it on. The site sends GIF searches to api.giphy.com, and browsers load the images from media.giphy.com. [Terms](https://giphy.com/terms), [privacy](https://giphy.com/privacy).
* **Gamification packs**: If an administrator imports a pack from an address, the site downloads that address, under the terms of whoever hosts it.
* **Embedded players**: Nothing loads until a visitor clicks. The browser then contacts that service, which receives the visitor's IP address and may set cookies. Each one can be turned off; TikTok is off by default. YouTube (www.youtube-nocookie.com) ([terms](https://www.youtube.com/t/terms), [privacy](https://policies.google.com/privacy)), Vimeo (player.vimeo.com) ([terms](https://vimeo.com/terms), [privacy](https://vimeo.com/privacy)), Spotify (open.spotify.com) ([terms](https://www.spotify.com/legal/end-user-agreement/), [privacy](https://www.spotify.com/legal/privacy-policy/)), SoundCloud (w.soundcloud.com) ([terms](https://soundcloud.com/terms-of-use), [privacy](https://soundcloud.com/pages/privacy)) and TikTok (www.tiktok.com) ([terms](https://www.tiktok.com/legal/page/global/terms-of-service/en), [privacy](https://www.tiktok.com/legal/page/row/privacy-policy/en)).
* **Browser push services** (Web Push notifications): If you turn push on, and only for members who accept it. Each notification goes, encrypted, through the push service of the member's browser: Google ([Terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy)), Mozilla ([Terms](https://www.mozilla.org/about/legal/terms/services/), [privacy](https://www.mozilla.org/privacy/firefox/)), Apple ([Terms](https://www.apple.com/legal/internet-services/terms/site.html), [privacy](https://www.apple.com/legal/privacy/)) or Microsoft ([Terms](https://www.microsoft.com/servicesagreement), [privacy](https://privacy.microsoft.com/privacystatement)).
* **Browser speech recognition** (voice comments): If you allow voice comments with transcription. The member's browser sends the recording to its maker (Google, Microsoft or Apple, linked above) to turn it into text.

= Where is the source code of the minified files? =

* The WordPress screens and blocks: in the plugin, in `admin-app/src/` and `blocks/src/`, and at
  https://github.com/Quelora/quelora-comments. Build with `npm install && npm run build`.
* The comment widget in `widget/`: https://github.com/Quelora/quelora-comments-widget, tag v1.0.0. Build with
  `npm ci && npm run build:community`.
* Its WebAssembly modules: https://github.com/Quelora/quelora-comments-wasm, tag v0.1.0. Build with its `build.sh`.
* The emoji picker: Emoji Mart 5.6.0, https://github.com/missive/emoji-mart.

Licenses are in `THIRD-PARTY-NOTICES.txt`.

= Where can I read more, or report a problem? =

Questions and problems: the [support forum](https://wordpress.org/support/plugin/quelora-comments/). More answers, for
developers too: [detailed answers](https://github.com/Quelora/quelora-comments/blob/main/docs/faq.md). The code is on
[GitHub](https://github.com/Quelora/quelora-comments). Security issues, in private: security@quelora.org.

== Screenshots ==

1. Conversations worth joining: replies, likes, mentions and quotes.
2. Made for phones: the comments slide up from the bottom of the screen.
3. Every member has a profile, with their comments, likes and followers.
4. Notifications of new replies, likes and followers.
5. Points, levels, streaks and quests, if you turn them on.
6. The comments in the page, in place of your theme's.
7. Moderate comments from WordPress.
8. See your community grow, day by day.

== Changelog ==

= 1.0.6 =
* The WordPress menu is now Quelora → Comments, with every section in the tabs at the top of the screen. With Quelora
  Smart Search active, both plugins share the Quelora menu.
* The Status page opens from a link next to the tabs, for administrators.
* New warning on the Dashboard and Settings tabs and at the end of the setup wizard when WordPress keeps comments closed,
  which leaves the plugin out of the posts, with links to where they are opened.

= 1.0.5 =
* The toxicity filter no longer uses Google Perspective: Google ended that service on December 31, 2026. On a site that
  used it the filter is now off and the stored key is deleted. Detoxifi, a service you run or choose, is still there.
* New line on the Dashboard tab, for administrators of a site with an active community: a link to review the plugin in
  the WordPress directory. Once closed, it does not come back.
* The plugin's name now says what it is: Quelora Comments – Community Comment System.

= 1.0.4 =
* A member's session request always carries a WordPress nonce, which the page's script asks WordPress for right before;
  a request without a valid one is refused.
* The third-party notices and the widget's build record are `.txt` files.

= 1.0.3 =
* Quelora → Cloud contacts Quelora only when an administrator asks: whether Quelora Cloud takes new sites is read with
  the "Check availability" button, or when the site is connected after accepting the service's terms. The request
  carries no site data and no plugin version.
* AI moderation asks the WordPress AI Client (WordPress 7.0 or later), with the provider set up in Settings →
  Connectors. The plugin's own connections to OpenAI, Gemini, Grok and DeepSeek are removed, and the AI key an earlier
  version stored is deleted: enter it again in Settings → Connectors.
* The description leads with the community features: follows, the activity feed and gamification.

= 1.0.2 =
* Quelora Cloud is offered only while it takes new sites: Quelora → Cloud reads a switch the Quelora team publishes
  (no site data is sent) and, until the cloud opens, says it is not available yet. A connected site is never cut off.

= 1.0.1 =
* Fix: on MySQL 8 the post list, a member's statistics and the activity of followed members answered with an error.

= 1.0.0 =
* First release: threaded comments with likes, mentions, edits and deletion; moderation, reports and bans;
  following members; notifications in the widget and by e-mail; per-post settings in the post editor; statistics; import of WordPress
  comments; personal data export and erasure; 12 languages.

== Upgrade Notice ==

= 1.0.4 =
Clear the page cache and the CDN after updating, so that visitors load the new script: with the old one members read
as guests.

= 1.0.3 =
AI moderation now uses the provider set up in Settings → Connectors (WordPress 7.0 or later). A site that moderated
with its own AI key must set a provider up there: the stored key is deleted.

= 1.0.2 =
Quelora Cloud is offered only once it takes new sites; nothing changes for sites on their own hosting.

= 1.0.1 =
Fixes errors on MySQL 8 in the post list, member statistics and followed members' activity.

= 1.0.0 =
First release.
