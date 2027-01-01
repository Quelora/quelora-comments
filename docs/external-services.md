# External services in detail

What each outside service receives, when, and from where. The FAQ of `readme.txt` holds the summary shown on WordPress.org; keep both in step when a service is added or changes.

Quelora Cloud is not open to new sites yet (expected around mid-2027).

The plugin works without any outside service. Each service below is contacted only in the case described, from the
site's server unless the text says the visitor's browser. Keys are the site's own, entered in Quelora → Settings, and
go only to their service. The provider tests in Quelora → Settings send the text an administrator
types to the chosen toxicity or moderation service. While the site is in cloud mode (see "Quelora Cloud"), Quelora
Cloud calls the captcha, toxicity, AI moderation, translation and GIF search services instead of the site, with the
settings and keys saved in Quelora → Settings (the AI key is entered in Quelora Cloud), and Akismet is not used.
Addresses in the code that nothing contacts: see [`faq.md`](faq.md).

## Quelora Cloud availability
Only when an administrator presses "Check availability" in Quelora → Cloud, or connects, the site reads
https://comments.quelora.org/cloud.json (whether the cloud takes new sites), kept 12 hours; the request carries no
site data (see the FAQ).

## Quelora Cloud (optional hosting of the community data)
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

## Gravatar (member pictures)
A member's picture is the avatar WordPress gives their account (`get_avatar_url()`), as in WordPress's own comments:
on most sites Gravatar's, unless another plugin changes it, and none when Settings → Discussion → "Show Avatars" is
off. Browsers load the pictures from that address (secure.gravatar.com for Gravatar) wherever Quelora shows a
member; a Gravatar address holds a hash of the member's e-mail address. The site itself sends nothing to Gravatar. Service: https://gravatar.com.
Terms: https://automattic.com/tos/. Privacy policy: https://automattic.com/privacy/.

## Akismet (spam check)
Used when the Akismet plugin is active with an API key. For each new comment and reply the site sends Akismet the text,
the author's display name, the visitor's IP address, user agent and referrer, the post's address, and the site's
address, language and charset, as Akismet does for WordPress comments. Service: https://akismet.com. Terms:
https://akismet.com/tos/. Privacy policy: https://automattic.com/privacy/.

## Cloudflare Turnstile (captcha)
Used when the captcha is on with Turnstile. Visitors' browsers load Turnstile's script from challenges.cloudflare.com
with the comment widget; for each new comment and reply the site sends the captcha token, the site's secret key and
the visitor's IP address to Cloudflare's verification endpoint (challenges.cloudflare.com). Service:
https://www.cloudflare.com/products/turnstile/. Terms: https://www.cloudflare.com/terms/. Privacy policy:
https://www.cloudflare.com/privacypolicy/.

## Google reCAPTCHA (captcha)
Used when the captcha is on with reCAPTCHA (classic v3). Visitors' browsers load reCAPTCHA's script from
www.google.com with the comment widget; for each new comment and reply the site sends the captcha token, the site's
secret key and the visitor's IP address to Google's verification endpoint (www.google.com). In cloud mode Quelora
Cloud verifies the token, and the browsers load reCAPTCHA Enterprise from www.google.com. Service:
https://www.google.com/recaptcha/. Terms: https://policies.google.com/terms. Privacy policy:
https://policies.google.com/privacy.

## Google Perspective API (toxicity scoring)
Google ended this service on December 31, 2026 (https://perspectiveapi.com/): leave the option off. With it on, comments are
published without a toxicity score.

Used when toxicity scoring is on with Perspective and a post's toxicity filter is on (the default). The text of each
new comment, reply and edit on that post, with its language and the site's key, is sent to
commentanalyzer.googleapis.com (or the endpoint the administrator entered), by default asking Google not to store
it. Terms: https://developers.google.com/terms. Privacy policy: https://policies.google.com/privacy.

## Detoxifi (toxicity scoring)
Used when toxicity scoring is on with Detoxifi. Detoxifi is a scoring service the site runs or chooses itself: the
text and language of each new comment, reply and edit, with the key when one is set, go to the address the
administrator entered, and to no other service. Its terms and privacy policy are those of whoever runs that address.

## WordPress AI Client (AI moderation)
Used when AI moderation is on for the site and the post, on WordPress 7.0 or later with an AI provider set up in
Settings → Connectors: the text of each new comment, reply and edit on that post, inside the site's moderation
prompt and the post's own rules, goes through WordPress's AI Client to that provider, whose terms and privacy
policy apply. The plugin holds no AI key and contacts no AI service of its own.

## Google Cloud Translation (translation and language detection)
Used when translation is on: the text of a comment a member asks to translate, and the member's language, are sent
with the site's key to translation.googleapis.com once per comment and language. Also used for language detection when
it is on with Google and a post's auto-translation is on: the text of each new comment, reply and edit on that post.
And when an administrator presses "Translate automatically" in Quelora → Gamification: the names and descriptions of
that level, quest, shop item or currency, once per language they lack.
Service: https://cloud.google.com/translate. Terms: https://cloud.google.com/terms. Privacy policy:
https://policies.google.com/privacy.

## Detect Language (language detection)
Used when language detection is on with Detect Language and a post's auto-translation is on: the text of each new
comment, reply and edit on that post is sent with the site's key to ws.detectlanguage.com. Service:
https://detectlanguage.com. Terms: https://detectlanguage.com/terms. Privacy policy:
https://detectlanguage.com/privacy_policy.

## Giphy (GIF search)
Used when the GIF switch is on and the site's Giphy key is set. Each search text typed in the GIF picker, or a request
for trending GIFs, is sent from the site's server with the site's key to api.giphy.com (or the endpoints the
administrator entered). While the switch is on and a key is set, visitors' browsers load the images of the search
results, and of every GIF a comment holds, from Giphy's servers (media.giphy.com). Otherwise a GIF in a comment shows
as a "[GIF]" label and browsers load nothing from Giphy. The GIF picker credits GIPHY ("Powered by GIPHY"), as GIPHY's API terms ask.
Service: https://giphy.com. Terms: https://giphy.com/terms. Privacy policy:
https://giphy.com/privacy.

## Gamification packs (download from an address)
Used only when an administrator imports a gamification pack from an address in Quelora → Gamification → Packs
(or WP-CLI). The site's server downloads that one `https` address, and the redirects it gives, with
WordPress's HTTP request (its user agent names the WordPress version and the site's address); nothing else is sent.
The address is the one the administrator entered, so the terms and privacy policy are those of the site that hosts
the pack. Uploading a pack file instead contacts nothing.

## Embedded players: YouTube, Vimeo, Spotify, SoundCloud, TikTok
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

## Browser push services (Web Push notifications)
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

## Browser speech recognition (audio comments)
Used only when an administrator allows audio comments and turns on transcription in Quelora → Settings → Audio, and
only when a member records a voice comment. The member's browser then turns the recording into the comment's text with
its own speech recognition service (the Web Speech API), which sends the voice to the browser's vendor (for example
Google for Chrome, Microsoft for Edge, Apple for Safari). The site's server sends nothing to these services. Without transcription the browser
records the voice only, with no outside service. Recordings are stored on the site, and every audio comment waits for
a moderator's approval before it is published.
Terms: https://policies.google.com/terms, https://www.microsoft.com/servicesagreement,
https://www.apple.com/legal/internet-services/terms/site.html. Privacy policies: https://policies.google.com/privacy,
https://privacy.microsoft.com/privacystatement, https://www.apple.com/legal/privacy/.
