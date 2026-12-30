=== Quelora Comments ===
Contributors: quelora
Tags: comments, moderation, discussion, notifications, reactions
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.4
License: MIT
License URI: https://opensource.org/licenses/MIT

Self-hosted community comments: threads, mentions, member follows with an activity feed, moderation and optional gamification.

== Description ==

Quelora Comments makes a community of a site's commenters: members follow one another, see the activity of those they
follow and, optionally, earn XP, levels and quest rewards. It replaces the theme's comment area and keeps every
comment, reaction, follow and notification in the WordPress database, with no Quelora server. Nothing goes to another
service unless an administrator turns one on (see "External services"); visitors' browsers load members' avatars, GIF
images and, after a click on a placeholder, a video or audio player.

* Following between members, with optional approval and an activity feed.
* Optional gamification: XP, coins, levels, streaks, quests and a shop.
* Member profiles; optional audio comments and social accounts, off by default.
* Threaded comments with likes, mentions, quotes, emoji, edits and deletion, in a panel or in the page.
* Video and audio links as click-to-load placeholders; highlighted code blocks.
* Moderation, reports and blocks in wp-admin and, for moderators, in the thread.
* In-app, email and optional Web Push notifications.
* Per-post settings in the block and classic editors.
* The latest comments in the page's HTML, for search engines and readers without JavaScript.
* Three blocks: Recent comments, Most commented posts and Top commenters.
* A one-time import of the site's WordPress comments (WP-CLI too).
* Personal data export and erasure; a suggested privacy policy text.
* Twelve interface languages, including right-to-left ones.
* A usage screen and Site Health checks.
* Optional: Quelora Cloud can host the community data, with the way back.

Commenters sign in with their WordPress account; anyone else can read.

Requirements: PHP 8.0+, WordPress 6.6+, MySQL 5.7+ or MariaDB 10.3+.

== External services ==

The plugin works without any outside service. Each service below is contacted only in the case described, from the
site's server unless the text says the visitor's browser. Keys are the site's own, entered in Quelora → Settings, and
go only to their service. The provider tests in Quelora → Settings send the text an administrator
types to the chosen toxicity or moderation service. While the site is in cloud mode (see "Quelora Cloud"), Quelora
Cloud calls the captcha, toxicity, AI moderation, translation and GIF search services instead of the site, with the
settings and keys saved in Quelora → Settings (the AI key is entered in Quelora Cloud), and Akismet is not used.
Addresses in the code that nothing contacts: see the FAQ.

= Quelora Cloud availability =
Only when an administrator presses "Check availability" in Quelora → Cloud, or connects, the site reads
https://comments.quelora.org/cloud.json (whether the cloud takes new sites), kept 12 hours; the request carries no
site data (see the FAQ).

= Quelora Cloud (optional hosting of the community data) =
Quelora Cloud, an optional Quelora service, can host a site's community data instead of its database. Nothing is
sent to it until an administrator pastes the connection string the cloud issued in Quelora → Cloud (or WP-CLI) and
connects; disconnecting stops every call. The site calls the dashboard and public APIs that string names (listed in
Quelora → Status), signing requests with the site's key, which never reaches a browser.

* Connected, while the comments stay on the site (local mode): connecting and "Test connection" send the site's client
  identifier and check the key; connecting also saves the site's origin and its WordPress login, logout,
  registration and profile addresses in the cloud's settings for the site. Nothing else is sent. The move to the
  cloud makes a package of the site's community data (posts' metadata, profiles with names, e-mail addresses and
  avatars, comments, reactions, follows, reports, notifications and the settings with the providers' keys) that
  the site uploads to the cloud's dashboard API when an administrator starts the upload.
* In cloud mode, visitors' browsers send the comment traffic to the cloud's public API instead of the site (over a
  WebSocket while a post is live, and a notification stream): they read the threads and, for signed-in members, send comments, replies, edits, likes, bookmarks, shares, reports,
  follows, blocks and profile changes, with a token the site signs. The cloud receives the browser's IP address and
  user agent with each request, stores the community data and moderates new comments and edits (captcha, toxicity
  scoring and AI moderation as set in Quelora → Settings), and sends the notification e-mails. Plan modules add
  gamification actions, survey votes (a guest's vote carries a random browser-stored id) and sponsored comments
  (the browser reports their views and clicks).
* In cloud mode, the site's server sends, from its job queue: each public post's identifier, title, excerpt, address,
  tags, categories and language, and when it is trashed or restored; the account identifier, names, e-mail address,
  avatar address and language of every user account of the site, whether or not it ever comments (a value removed
  from the account is removed from the cloud too), when the site switches to cloud mode and whenever an account is
  created, updated or deleted; and the personal data export and erasure requests of Tools → Export and Erase Personal
  Data. The Quelora screens in wp-admin read and change the cloud's data (lists,
  statistics, moderation, settings and providers' keys) through the site's server, and the site reads each post's
  latest comments at most once an hour for the page's HTML.
* Back to local mode, the site downloads the cloud's export of its data when an administrator asks (or uploads it).

Terms of service: https://quelora.org/comments/terms. Privacy policy: https://quelora.org/comments/privacy.
Nothing is sent before an administrator accepts them in Quelora → Cloud.

= Gravatar (member pictures) =
A member's picture is the avatar WordPress gives their account (`get_avatar_url()`), as in WordPress's own comments:
on most sites Gravatar's, unless another plugin changes it, and none when Settings → Discussion → "Show Avatars" is
off. Browsers load the pictures from that address (secure.gravatar.com for Gravatar) wherever Quelora shows a
member; a Gravatar address holds a hash of the member's e-mail address. The site itself sends nothing to Gravatar. Service: https://gravatar.com.
Terms: https://automattic.com/tos/. Privacy policy: https://automattic.com/privacy/.

= Akismet (spam check) =
Used when the Akismet plugin is active with an API key. For each new comment and reply the site sends Akismet the text,
the author's display name, the visitor's IP address, user agent and referrer, the post's address, and the site's
address, language and charset, as Akismet does for WordPress comments. Service: https://akismet.com. Terms:
https://akismet.com/tos/. Privacy policy: https://automattic.com/privacy/.

= Cloudflare Turnstile (captcha) =
Used when the captcha is on with Turnstile. Visitors' browsers load Turnstile's script from challenges.cloudflare.com
with the comment widget; for each new comment and reply the site sends the captcha token, the site's secret key and
the visitor's IP address to Cloudflare's verification endpoint (challenges.cloudflare.com). Service:
https://www.cloudflare.com/products/turnstile/. Terms: https://www.cloudflare.com/terms/. Privacy policy:
https://www.cloudflare.com/privacypolicy/.

= Google reCAPTCHA (captcha) =
Used when the captcha is on with reCAPTCHA (classic v3). Visitors' browsers load reCAPTCHA's script from
www.google.com with the comment widget; for each new comment and reply the site sends the captcha token, the site's
secret key and the visitor's IP address to Google's verification endpoint (www.google.com). In cloud mode Quelora
Cloud verifies the token, and the browsers load reCAPTCHA Enterprise from www.google.com. Service:
https://www.google.com/recaptcha/. Terms: https://policies.google.com/terms. Privacy policy:
https://policies.google.com/privacy.

= Google Perspective API (toxicity scoring) =
Used when toxicity scoring is on with Perspective and a post's toxicity filter is on (the default). The text of each
new comment, reply and edit on that post, with its language and the site's key, is sent to
commentanalyzer.googleapis.com (or the endpoint the administrator entered), by default asking Google not to store
it. Terms: https://developers.google.com/terms. Privacy policy: https://policies.google.com/privacy.

= Detoxifi (toxicity scoring) =
Used when toxicity scoring is on with Detoxifi. Detoxifi is a scoring service the site runs or chooses itself: the
text and language of each new comment, reply and edit, with the key when one is set, go to the address the
administrator entered, and to no other service. Its terms and privacy policy are those of whoever runs that address.

= WordPress AI Client (AI moderation) =
Used when AI moderation is on for the site and the post, on WordPress 7.0 or later with an AI provider set up in
Settings → Connectors: the text of each new comment, reply and edit on that post, inside the site's moderation
prompt and the post's own rules, goes through WordPress's AI Client to that provider, whose terms and privacy
policy apply. The plugin holds no AI key and contacts no AI service of its own.

= Google Cloud Translation (translation and language detection) =
Used when translation is on: the text of a comment a member asks to translate, and the member's language, are sent
with the site's key to translation.googleapis.com once per comment and language. Also used for language detection when
it is on with Google and a post's auto-translation is on: the text of each new comment, reply and edit on that post.
And when an administrator presses "Translate automatically" in Quelora → Gamification: the names and descriptions of
that level, quest, shop item or currency, once per language they lack.
Service: https://cloud.google.com/translate. Terms: https://cloud.google.com/terms. Privacy policy:
https://policies.google.com/privacy.

= Detect Language (language detection) =
Used when language detection is on with Detect Language and a post's auto-translation is on: the text of each new
comment, reply and edit on that post is sent with the site's key to ws.detectlanguage.com. Service:
https://detectlanguage.com. Terms: https://detectlanguage.com/terms. Privacy policy:
https://detectlanguage.com/privacy_policy.

= Giphy (GIF search) =
Used when the GIF switch is on and the site's Giphy key is set. Each search text typed in the GIF picker, or a request
for trending GIFs, is sent from the site's server with the site's key to api.giphy.com (or the endpoints the
administrator entered). While the switch is on and a key is set, visitors' browsers load the images of the search
results, and of every GIF a comment holds, from Giphy's servers (media.giphy.com). Otherwise a GIF in a comment shows
as a "[GIF]" label and browsers load nothing from Giphy. The GIF picker credits GIPHY ("Powered by GIPHY"), as GIPHY's API terms ask.
Service: https://giphy.com. Terms: https://giphy.com/terms. Privacy policy:
https://giphy.com/privacy.

= Gamification packs (download from an address) =
Used only when an administrator imports a gamification pack from an address in Quelora → Gamification → Packs
(or WP-CLI). The site's server downloads that one `https` address, and the redirects it gives, with
WordPress's HTTP request (its user agent names the WordPress version and the site's address); nothing else is sent.
The address is the one the administrator entered, so the terms and privacy policy are those of the site that hosts
the pack. Uploading a pack file instead contacts nothing.

= Embedded players: YouTube, Vimeo, Spotify, SoundCloud, TikTok =
Used when the service is on in Quelora → Settings → Embeds and code (YouTube, Vimeo, Spotify and SoundCloud are on by
default, TikTok off). A link to one of these services in a comment shows as a placeholder with the service's name and
the link; the site never fetches it, and the browser contacts nothing until the visitor clicks the placeholder. The browser then loads that service's player in a frame: the service receives the visitor's IP
address, browser data and the site's address, and may set cookies and record the playback under its own terms. In
cloud mode Quelora Cloud's
settings decide; it shows no players yet.

* YouTube: the player loads in privacy-enhanced mode from www.youtube-nocookie.com, which loads images, fonts and video
  from other Google hosts (i.ytimg.com, yt3.ggpht.com, www.gstatic.com, fonts.gstatic.com, www.google.com,
  jnn-pa.googleapis.com, googlevideo.com). Terms: https://www.youtube.com/t/terms. Privacy policy:
  https://policies.google.com/privacy.
* Vimeo: the player loads from player.vimeo.com with Do Not Track on, and the video and images from vimeocdn.com.
  Terms: https://vimeo.com/terms. Privacy policy: https://vimeo.com/privacy.
* Spotify: the player loads from open.spotify.com, with files from spotifycdn.com and scdn.co, and reports errors to
  sentry.io. Terms: https://www.spotify.com/legal/end-user-agreement/. Privacy policy:
  https://www.spotify.com/legal/privacy-policy/.
* SoundCloud: the player loads from w.soundcloud.com, with api-widget.soundcloud.com and sndcdn.com. Terms:
  https://soundcloud.com/terms-of-use. Privacy policy: https://soundcloud.com/pages/privacy.
* TikTok: the player loads from www.tiktok.com, with tiktokcdn.com, tiktokv.com, ttwstatic.com and byteoversea.com,
  including TikTok's monitoring and security services. Terms:
  https://www.tiktok.com/legal/page/global/terms-of-service/en. Privacy policy:
  https://www.tiktok.com/legal/page/row/privacy-policy/en (European Economic Area:
  https://www.tiktok.com/legal/page/eea/privacy-policy/en).

= Browser push services (Web Push notifications) =
Used only when an administrator turns on push notifications in Quelora → Settings → Push notifications, and only for
the members who then turn push on in the comment area and allow notifications in their browser. The browser then
subscribes with its vendor's push service (for example Google's fcm.googleapis.com for Chrome, Mozilla's
updates.push.services.mozilla.com for Firefox, Apple's web.push.apple.com for Safari, or Microsoft's
notify.windows.com for Edge) and gives the site the address of that subscription, which the site stores. For each
notification the member would get by email (replies, mentions, comments on their posts, new followers and follow
requests, as their notification settings allow), the site's server sends one request to that address: the
notification's text, encrypted end to end for that browser (RFC 8291), which the push service cannot read, signed
with the site's own VAPID key (RFC 8292). The push service learns the site's address, the time of each notification
and its size. The site sends to these push services only, over HTTPS (a filter adds others). Turning push off in the
comment area, logging out, or erasing the member's personal data ends the subscription. In cloud mode Quelora Cloud
sends push notifications instead.
Terms: https://policies.google.com/terms, https://www.mozilla.org/about/legal/terms/services/,
https://www.apple.com/legal/internet-services/terms/site.html, https://www.microsoft.com/servicesagreement.
Privacy policies: https://policies.google.com/privacy, https://www.mozilla.org/privacy/firefox/,
https://www.apple.com/legal/privacy/, https://privacy.microsoft.com/privacystatement.

= Browser speech recognition (audio comments) =
Used only when an administrator allows audio comments and turns on transcription in Quelora → Settings → Audio, and
only when a member records a voice comment. The member's browser then turns the recording into the comment's text with
its own speech recognition service (the Web Speech API), which sends the voice to the browser's vendor (for example
Google for Chrome, Microsoft for Edge, Apple for Safari). The site's server sends nothing to these services. Without transcription the browser
records the voice only, with no outside service. Recordings are stored on the site, and every audio comment waits for
a moderator's approval before it is published.
Terms: https://policies.google.com/terms, https://www.microsoft.com/servicesagreement,
https://www.apple.com/legal/internet-services/terms/site.html. Privacy policies: https://policies.google.com/privacy,
https://privacy.microsoft.com/privacystatement, https://www.apple.com/legal/privacy/.

== Installation ==

1. In wp-admin, go to Plugins → Add New Plugin and search for "Quelora Comments", or upload the plugin's zip file
   with "Upload Plugin". Install and activate it.
2. Open Quelora in the admin menu. A setup wizard asks for the site's name in the widget, shows how commenters sign
   in, and lets you choose where the comments appear: the plugin's default placement or the CSS selectors of the
   theme.
3. Optional: to keep the site's existing comments, start "Import WordPress comments" on the wizard's last step,
   or later in Quelora → Status (or run `wp quelora-comments import run`).
4. Optional: turn on and configure moderation, captcha, translation or GIF search in Quelora → Settings. Each one
   that contacts another service is described under "External services".

Comments appear on every post whose comments are open. The post editor (block or classic) has a Quelora panel for
the post's own settings.

== Frequently Asked Questions ==

= Do I need Quelora Cloud? =

No. Everything runs on the site's own hosting and database: comments, reactions, reports and notifications, with no
Quelora account or server. The widget's files are served by the site itself, never from a CDN. Quelora Cloud is
optional: it can host the community data while moderation stays in wp-admin, and a site that moves to it can come
back with its data (Quelora → Cloud). Nothing is sent to it unless an administrator connects the site. No feature is
kept for the cloud: it is there for when a community has grown past what its hosting can serve (see "How do I know
the comments are too much for my hosting?").

= What does the site verification publish? =

To prove to the Quelora portal that you control the site's address, the site can publish a token at
`/.well-known/quelora-site-verification.txt` and in a meta tag of the home page, for up to 30 days. The token is the
one an administrator pasted in Quelora → Cloud (pasting sends nothing), or one that "Test connection" reads from
Quelora Cloud for a connected site. It is public by design and holds no personal data. Remove it in Quelora → Cloud;
purge a page cache afterwards so the home page drops the tag.

= How do I know the comments are too much for my hosting? =

Quelora → Usage shows, for the last 90 days, how many requests the comments answer, how long they take, the database
statements and memory they use, how late the job queue and WP-Cron run, and how many calls the plugin makes to paid
services (translation, GIFs, captcha, moderation, e-mail and push). Each chart has a trend line, so a growing site
sees the curve before it becomes a problem. The same screen lists the hosting facts that matter (persistent object
cache, APCu, a real cron, PHP's memory limit) and, when a limit comes near, what to do, cheapest first:

1. Add a persistent object cache (Redis or Memcached).
2. Run WP-Cron from the server's cron instead of page visits.
3. Turn off or narrow the optional work the site can do without (automatic translation, toxicity scoring or AI
   moderation, GIF search).
4. Only when all that is in place and the site still outgrows its server: move the comments to Quelora Cloud, or to
   bigger hosting.

The same limits appear in Tools → Site Health. The figures are sampled: one plugin request in ten is measured (the
`quelora_comments_usage_sample_rate` filter changes it, 0 turns measuring off), and the samples are kept by the hour
without addresses, member ids or paths. Measuring costs a few microseconds on a sampled request; rows older than
90 days are deleted every hour.

= Is a persistent object cache needed? =

No, but it is recommended for busy sites. With a persistent object cache (a Redis or Memcached drop-in), thread pages,
profiles and statistics are cached between requests (a guest's thread page costs one database statement instead of
five) and the rate limits count per address on every public request. Without one, the plugin works the same and
counts its rate limits in the database (the read limits in APCu when the server has it).

= Why does Quelora → Cloud say Quelora Cloud is not available? =

Quelora Cloud is not open to new sites yet. Whether it takes them is a switch the Quelora team publishes as a small
static file, so the cloud opens without a plugin update. Opening Quelora → Cloud contacts nothing: on a site that is
not connected, the tab says what the check contacts and waits for the "Check availability" button. Only then, or when
an administrator connects the site after accepting the cloud's terms, the site's server reads
https://comments.quelora.org/cloud.json with a plain GET that carries no site data: no query, no cookie, and the
plugin's own User-Agent (`Quelora-Comments`, without a version) instead of WordPress's, which would name the site's
address. Quelora's server sees the address of the site's server, as any server does. The answer is kept for 12 hours
(1 hour after a failure) and is not read again until an administrator asks. While the file says the cloud is not
open, or cannot be read, the tab says so and offers no connection; nothing else changes. The file is never read on
activation, on the public site, by a scheduled job or by a site that is already connected, which keeps working
whatever the file says. The Dashboard tab mentions Quelora Cloud only once the kept answer says it is open.

= Does it send data to other services? =

Not by default. A service is contacted only when an administrator turns it on and enters the site's own key (for AI
moderation, sets up a provider in WordPress's Settings → Connectors), connects the site to Quelora Cloud or imports a
gamification pack from an address, or when the Akismet plugin is active with a key. Whether Quelora Cloud takes new
sites is read only when an administrator presses "Check availability" in Quelora → Cloud or connects, a request that
carries no site data (see "Quelora Cloud availability"). Visitors' browsers load members' avatars as WordPress shows
them (usually from Gravatar) and the images of GIFs in comments from Giphy, and, after a visitor clicks a video or
audio placeholder, the player of that service. Push notifications, once an administrator turns them on, go through the
push services of the browsers of the members who turn them on. If an administrator allows audio comments with
transcription, members' browsers transcribe their recordings with the browser vendor's speech service. Each service,
what it receives and when, is listed under "External services".

= Which addresses in the code are never contacted? =

The bundled comment widget is built without the default addresses of Quelora's other editions (API, IP
geolocation, social sign-in, peer-to-peer). The bundled Emoji Mart holds its CDN's address, cdn.jsdelivr.net, which
the plugin replaces with its own copy, so no browser contacts it. The other addresses in the code are
documentation, license and privacy policy links, the pages where an administrator gets a Giphy or Perspective key,
and the original addresses of embedded videos and tracks (www.youtube.com, vimeo.com, soundcloud.com), which open
only when a visitor follows the link, the services' terms and privacy policy links, and the link prefixes of
members' social accounts (instagram.com, x.com, www.tiktok.com, www.youtube.com, www.linkedin.com, wa.me), which
also open only when a visitor follows a link in a member's profile.

= Where is the source code of the minified files? =

The plugin ships minified JavaScript. Its human-readable source:

* The wp-admin screens, the post editor panels and the blocks' editor script: included in the plugin, in
  `admin-app/src/` and `blocks/src/`, with the build configuration `admin-app/webpack.config.js` and the dependencies
  in `package.json`. `npm install && npm run build`
  (Node.js 22 or newer) builds them into `build/`. Repository: https://github.com/Quelora/quelora-comments.
* The comment widget in `widget/`: https://github.com/Quelora/quelora-comments-widget, tag v1.0.0 (the tag and
  commit are recorded in `widget/BUILD-INFO.txt`), built with `npm ci && npm run build:community`; the same build is
  attached to the tag's release as quelora-comments-widget-1.0.0-dist.zip. Its WebAssembly modules
  (`widget/worker/pkg/`) are built from https://github.com/Quelora/quelora-comments-wasm, tag v0.1.0, with its
  `build.sh` (`wasm-pack build --release --target web` in `markdown-parser/` and `image-processor/`, then
  `wasm-opt -Oz`). The SHA-256 of each module is in `widget/README.md`.
* The emoji picker in `widget/vendor/emoji-mart/`: Emoji Mart 5.6.0, https://github.com/missive/emoji-mart, unchanged
  except that the release drops its `sourceMappingURL` comment (the map is not shipped).

The versions and licenses of the bundled third-party packages are listed in `THIRD-PARTY-NOTICES.txt`.

= How do I report a bug, contribute or report a security issue? =

Bugs and feature requests: https://github.com/Quelora/quelora-comments/issues. Contributions are welcome as pull
requests; the repository's CONTRIBUTING.md explains how to set up, test and build the plugin. Please report security
vulnerabilities privately to security@quelora.org, never in a public issue.

= How does it handle personal data? =

The plugin adds its data to WordPress's personal data tools (Tools → Export Personal Data and Tools → Erase Personal
Data): profile, comments, likes, bookmarks, reports, blocks, follows, follow requests, notifications and push
subscriptions, and, once gamification was turned on, the member's points, coins, level, streaks, items, quest progress
and history. Erasure
keeps the threads readable: an erased member's comments become "This comment was removed." and their profile an
anonymous placeholder; their gamification data is deleted. A suggested
privacy policy text is added to Settings → Privacy → Policy Guide. Guests' comments imported from WordPress stay in
WordPress's own comment table, where its privacy tools handle them.
The comment pages each IP address reads are counted to apply the read limits; these counts are tied to no member, are
not part of the export or erasure, and are deleted after 24 hours.

= Can I import my existing WordPress comments? =

Yes, once, from the setup wizard's last step, from Quelora → Status or with WP-CLI (`wp quelora-comments import run`).
Approved comments of published posts are copied with their threads and dates; pending, spam and trashed comments,
pingbacks and trackbacks are not. Registered users' comments belong to their profile; guests' comments become
read-only history under a "Guest" profile, without their names, e-mail addresses or IP addresses. The native comments
are only read, never changed, and running the import again copies only comments added since.

= Is it translated? =

The comment widget and the Quelora admin screens are in 12 languages (Arabic, Chinese, English, French, German,
Hebrew, Hindi, Italian, Japanese, Portuguese, Russian and Spanish), right-to-left languages included, and follow the
reader's or the site's language. The strings WordPress itself renders (menu, post editor panel, notices and the fixed
text of notification e-mails) are translated through WordPress.org language packs: the plugin ships no .po or .mo
file, and these strings stay in English until a language pack exists. Translations can be contributed on
translate.wordpress.org.

= Are requests rate limited? =

Yes, as the Quelora server limited them: 600 requests per minute and 10 requests per 2 seconds, answered with HTTP
429 above that. With a persistent object cache the limits count per address on every public request; without one,
they count per member for comments and other writes, and per member or address for the requests that can cost an
outside service (edits, translations, GIF searches). The address is the connection's (`REMOTE_ADDR`). Behind a
reverse proxy or CDN that address is the proxy's, so every visitor shares one limit: name the visitor's address with
the `quelora_comments_client_ip` filter, trusting a forwarding header only when the request came from your proxy:

    add_filter( 'quelora_comments_client_ip', function ( $address ) {
        if ( '10.0.0.5' === $address && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
            return sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
        }
        return $address;
    } );

Replace `10.0.0.5` with your proxy's address and the header with the one it sets. The filter must return a valid IP
address; anything else counts as no address. Quelora → Status shows where the address comes from, and warns when a
request carries a forwarding header (X-Forwarded-For, Forwarded, CF-Connecting-IP and the like) while no filter is
set.

Reading is limited too, so the site's comments cannot be copied wholesale: an address without a member login may load
300 comment pages (threads, replies) a minute and 6,000 an hour, far more than readers make, even many behind one
shared address. Members and administrators keep the limits above. The limits are set, or turned off, in Quelora →
Settings → Access protection. They count in the persistent object cache, else in APCu when the server has it, else
in the database (one small row per address and minute).

= Can I block an address or keep other sites from using the comment API? =

Yes. Quelora → Settings → Access protection keeps a block list of IPv4 and IPv6 addresses and CIDR ranges (for example
`203.0.113.7` or `2001:db8::/32`, no wider than /8 and /16), each with a note; requests from them to the comment API
answer HTTP 403. wp-admin is not affected. The screen shows the address the site sees for you, so you do not block
yourself. To find the addresses worth blocking, Quelora → Usage → Top readers lists those that read the most comments
without signing in over the last hour or day, with a "Block" button.

Browsers let only the site's own pages read the comment API (`/wp-json/quelora/v1`): WordPress normally allows any
site there, the plugin sends its cross-origin headers only to the site's home and site addresses. A front end on
another domain can be allowed with a filter:

    add_filter( 'quelora_comments_allowed_origins', function ( $origins ) {
        $origins[] = 'https://app.example.com';
        return $origins;
    } );

The number of comment pages each address read is kept for 24 hours to apply the limits (the
`quelora_comments_read_counts_retention` filter changes that, from 1 hour to 7 days), then deleted.

= Who can comment? =

Members: visitors sign in with their WordPress account, and can register when the site allows it (Settings → General
→ Membership). Moderators (users who can moderate comments) hide comments and ban members from the Quelora screens;
administrators also manage the settings.

= Can the comments show in the page instead of a panel? =

Yes. Comments open in a panel (drawer) by default; Quelora → Settings → General → "Show comments" can show them in the
page instead, below the post, on desktop screens. Mobile screens and post listings always use the panel. Each video
and audio service and the code highlighting can be turned off in Quelora → Settings → Embeds and code.

= Can members show their social accounts? =

Only when an administrator turns it on in Quelora → Settings → Profiles: Instagram, X, TikTok, YouTube, LinkedIn, a
website and WhatsApp. Members type a handle, never a link; the accounts show only in the profile, follow its privacy
settings and carry nofollow. An administrator can clear a member's accounts in Quelora → Profiles.

= How do members change their password? =

On their WordPress profile screen. The password and the session belong to the WordPress account, so the widget's
profile form shows a link to that screen instead of a password section, and no "Remember my session" setting. The
widget also leaves out what this version does not offer: follow suggestions and new-post notifications.

= Can members follow each other? =

Yes. A member follows another from their profile in the widget, and sees the activity of the members they follow
under notifications. A member who approves followers (the default, in the widget's privacy settings) gets a request
to accept or reject first, and can show their activity to followers only. New followers, follow requests and
approved requests are notified in the widget and by e-mail, according to each member's notification settings.
Blocking a member ends the follows between both members and their pending requests. To turn following off for the
whole site, turn off "Members can follow each other" in Quelora → Settings → General: the widget hides it and follow
requests are refused; the follows are kept and come back if it is turned on again.

= What is gamification? =

An optional part of the plugin that rewards members for taking part: they earn XP and coins when they comment,
reply, share and receive likes, XP moves them up levels, daily streaks and quests give extra rewards, a leaderboard
shows the most active members, and coins buy items in a shop (avatar frames, name colors, longer comments, the GIF
picker when the site requires it, streak freezes). It is off until an administrator turns it on in Quelora →
Gamification, which creates its tables with default rules and levels; everything is then managed on that screen.
Turning it off keeps its data. Its data stays on the site; the only outside requests it makes are the download of a
pack from an address an administrator enters and, when the administrator asks for it, the translation of its texts.

= Can members read the levels, quests and shop items in their language? =

Yes. Each level, quest, shop item and the currency has a Translations part in Quelora → Gamification with the
widget's twelve languages; members read the texts in the language their widget shows, and the texts as written where
a language has none. The default levels and currency come translated. "Translate automatically" fills the empty
languages with the translation provider set up for comments (Quelora → Settings → Translation), sending the texts to
that provider only when the administrator presses it; the administrator reviews the result before saving. Nothing is
translated while members read.

= Where do the images of frames and shop items come from? =

From the administrator: each item's image is uploaded in Quelora → Gamification, or arrives with a pack (a `.gpack`
file of ready-made items, imported from a file or an address in Quelora → Gamification → Packs). The plugin ships no
item images. The images are stored in `wp-content/uploads/quelora-comments/gamification/`. Images from a pack keep
the license its author gave them; the Packs section lists each pack imported with its author and license.

= Does gamification move to Quelora Cloud and back? =

Yes. The site's export to Quelora Cloud carries the gamification settings, balances, history, levels, rules, quests,
shop items, inventories and the images they use, and the import from Quelora Cloud brings them back, turning
gamification on when it was on in the cloud. Members' balances are kept as they were; the import report lists what
could not be imported.

= How do push notifications work? =

Turn them on in Quelora → Settings → Push notifications. The plugin makes the site's own VAPID keys (the private key
is stored encrypted, like the providers' keys) and the widget then offers a "Push notifications" switch in each
member's notification settings. Nothing is asked of members until they turn it on; their browser then asks for
permission. Members get the same notifications as by email, as their notification settings allow. The settings
section also rotates the keys (every member must turn push on again, which the widget does by itself for those who
already allowed notifications), exports and imports them (see the next question) and sends a test notification to
your own browser. Push needs the site to be served
over HTTPS, and the widget's files from the site's own address.

Notifications are sent by the plugin's background jobs, which run on WordPress's scheduled events. Those run when
someone visits the site, so on a quiet site a notification can wait for the next visit. For prompt delivery, run
WordPress's cron from the server (for example `*/5 * * * * wp cron event run --due-now`) and set
`define( 'DISABLE_WP_CRON', true );`.

Developers can count deliveries: after each batch the plugin calls
`do_action( 'quelora_comments_push_batch_sent', $counts )`, where `$counts` is an array with the keys `sent`, `failed`
(the service could not take the notification now, or refused it) and `removed` (subscriptions the service reported
gone, which the plugin deletes). The VAPID contact sent to the push services is the site's address, never an email
address; the `quelora_comments_push_subject` filter changes it (an `https:` or `mailto:` URL). The site sends only to
the browsers' push services (Google, Mozilla, Apple and Microsoft); the `quelora_comments_push_services` filter adds
hosts (`push.example.com`, or `*.example.com` for its subdomains). When a member logs out, their browser drops its
subscription, so a shared computer does not keep receiving their notifications.

= How do I move a site without losing its push subscribers? =

Members' browsers subscribe with the site's own VAPID keys, and a subscription only works with those keys. Before
moving the site to another server or database, reinstalling it with its data deleted, or copying it to another site
of a network (each site has its own keys), export the keys in Quelora → Settings → Push notifications → Export keys.
The file holds the private key: keep it like a password. Import it on the new site in the same section. If the
database moved but the WordPress salts changed (without `QUELORA_COMMENTS_ENCRYPTION_KEY`), the section says the
private key can no longer be read: importing the file fixes that and keeps every subscription. On a new database,
each member's browser sends its subscription again on their next visit, without asking them anything. Importing
other keys than the site's removes the subscriptions made with the old keys, as rotating does. Using another
service's keys does not bring its subscribers: each browser subscribed to that service, not to this site.

= Can I change the look of the notification emails? =

Quelora → Settings → E-mail notifications sets a brand color for the header and the button, and can show the site's
logo (or, without one, its site icon) instead of its name. The same section previews every notification email in each
of the 12 languages with sample content, exactly as members receive it, and sends that preview to your own address as
a test (up to 5 tests every 10 minutes). If the test fails, WordPress could not send mail: most hosts need an SMTP
plugin connected to a mail provider. Emails are sent with WordPress's `wp_mail()`, so those plugins apply to them.

Developers can change the emails with filters, each called with the email and an array `$context` holding `type`
(`reply`, `comment`, `mention`, `follower`, `follow_request` or `follow_approved`), `language` (two letters), `locale`
and `user_id` (the recipient's account):

* `quelora_comments_email_colors` ( `$colors`, `$context` ): the template's colors by name (`primary`, `text`,
  `background`, `container`, `secondaryText`, `border`). Only `#rgb` or `#rrggbb` values of those names are used.
* `quelora_comments_email_html` ( `$html`, `$context` ): the finished HTML document. Escape what you add.
* `quelora_comments_email_subject` ( `$subject`, `$context` ): the subject line, kept on one line.
* `quelora_comments_email_headers` ( `$headers`, `$context` ): extra headers as `Name: value` strings. The unsubscribe
  headers (`List-Unsubscribe`, `List-Unsubscribe-Post`) and the content type cannot be removed or replaced.

The settings apply first and the filters after them; the preview and the test go through the same filters.

= How do audio comments work? =

They are off until you turn them on in Quelora → Settings → Audio, where you also choose the longest recording and
its quality, and whether the browser transcribes the voice into the comment's text (which sends the voice to the
browser's vendor; without it, members write the text). The comment box then shows a microphone. Every audio comment
waits for a moderator, whoever posts it: approve it from the thread or from Quelora → Reports, where you can play the
recording next to its text. The site checks that the recording and the text are the ones the member sent, and that
the recording is not longer than allowed. Recordings are stored in the site's database, served only through the
comment API, and deleted with their comment. A member can have at most five audio comments waiting at a time (filter
`quelora_comments_audio_held_limit`). Each post's Audio tab can turn audio comments off for that post.

= Where does the plugin report errors? =

A failed provider, a database error or an unexpected exception is written to the server's PHP error log while
`WP_DEBUG` is on, as WordPress does, with no personal data. The filter `quelora_comments_log_errors` (true or false)
turns these lines on or off whatever `WP_DEBUG` says. A failed database update also shows a notice in wp-admin.

= What happens to my data when I delete the plugin? =

Deleting the plugin keeps its tables and options, so installing it again restores the comments. Its keys always go:
the Quelora Cloud connection's site key and widget secret, the secret that signs members' sign-in tokens, and the
service keys of the settings (translation, language detection, toxicity, Turnstile, Giphy), and the push
notification keys with the browsers' subscriptions made with them. After installing it again, connect to Quelora Cloud
again with the connection string, enter the keys again and turn push notifications on again. To remove
everything on deletion, turn on "Delete all data when the plugin is deleted" in Quelora → Settings → General (it asks
for confirmation and applies at once), or set the option:
`wp option update quelora_comments_delete_data_on_uninstall 1`.

== Screenshots ==

1. The comment widget beside a post: threads, replies and likes, with the member's composer.
2. The thread in the page on desktop, in place of the theme's comment area (Settings → General → Show comments).
3. The widget on a phone: the comments open as a drawer from the bottom of the screen.
4. A video link shown as a click-to-load placeholder, and a highlighted code block, in a comment.
5. A member's notifications: new followers, likes and replies.
6. A member's profile: their comments, likes, level and followers.
7. Optional gamification in the widget: level, points, streak, quests and the leaderboard.
8. Reporting a comment from the widget: the reasons in a dialog.
9. The Quelora dashboard in wp-admin: members, posts, comments, likes and shares, and the day's activity.
10. The posts screen: each post's likes, shares and comments, and its settings.
11. A post's comments in wp-admin, with the moderation actions.
12. The settings: toxicity scoring, one of the optional moderation providers.
13. Gamification in wp-admin: the overview of the XP and coins members earn.
14. The usage screen: how much the site's hosting serves, and when Quelora Cloud would help.

== Changelog ==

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
