# Questions and answers in detail

The short version, for site owners, is the FAQ of `readme.txt`, shown on WordPress.org.

## Who can comment?

Members: visitors sign in with their WordPress account, and can register when the site allows it (Settings → General
→ Membership). Moderators (users who can moderate comments) hide comments and ban members from the Quelora screens;
administrators also manage the settings.

## Can I import my existing WordPress comments?

Yes, once, from the setup wizard's last step, from Quelora → Comments → Status or with WP-CLI
(`wp quelora-comments import run`). Approved comments of published posts are copied with their threads and dates;
pending, spam and trashed comments, pingbacks and trackbacks are not. Registered users' comments belong to their
profile; guests' comments become read-only history under a "Guest" profile, without their names, e-mail addresses or IP
addresses. The native comments are only read, never changed, and running the import again copies only comments added
since.

## Can the comments show in the page instead of a panel?

Yes. Comments open in a panel (drawer) by default; Quelora → Comments → Settings → General → "Show comments" can show
them in the page instead, below the post, on desktop screens. Mobile screens and post listings always use the panel.
Each video and audio service and the code highlighting can be turned off in Quelora → Comments → Settings → Embeds and
code.

## Is it translated?

The comment widget and the Quelora admin screens are in 12 languages (Arabic, Chinese, English, French, German,
Hebrew, Hindi, Italian, Japanese, Portuguese, Russian and Spanish), right-to-left languages included, and follow the
reader's or the site's language. The strings WordPress itself renders (menu, post editor panel, notices and the fixed
text of notification e-mails) are translated through WordPress.org language packs: the plugin ships no .po or .mo
file, and these strings stay in English until a language pack exists. Translations can be contributed on
translate.wordpress.org.

## Do I need Quelora Cloud?

No, and it is not open yet: we expect to launch it around mid-2027. Everything runs on the site's own hosting and
database: comments, reactions, reports and notifications, with no Quelora account or server. The widget's files are served by the site itself, never from a CDN. Quelora Cloud is
optional: it can host the community data while moderation stays in wp-admin, and a site that moves to it can come
back with its data (Quelora → Comments → Cloud). Nothing is sent to it unless an administrator connects the site. No
feature is kept for the cloud: it is there for when a community has grown past what its hosting can serve (see "How do I
know the comments are too much for my hosting?").

## Can members follow each other?

Yes. A member follows another from their profile in the widget, and sees the activity of the members they follow
under notifications. A member who approves followers (the default, in the widget's privacy settings) gets a request
to accept or reject first, and can show their activity to followers only. New followers, follow requests and
approved requests are notified in the widget and by e-mail, according to each member's notification settings.
Blocking a member ends the follows between both members and their pending requests. To turn following off for the
whole site, turn off "Members can follow each other" in Quelora → Comments → Settings → General: the widget hides it and
follow requests are refused; the follows are kept and come back if it is turned on again.

## What is gamification?

An optional part of the plugin that rewards members for taking part: they earn XP and coins when they comment,
reply, share and receive likes, XP moves them up levels, daily streaks and quests give extra rewards, a leaderboard
shows the most active members, and coins buy items in a shop (avatar frames, name colors, longer comments, the GIF
picker when the site requires it, streak freezes). It is off until an administrator turns it on in Quelora → Comments →
Gamification, which creates its tables with default rules and levels; everything is then managed on that screen.
Turning it off keeps its data. Its data stays on the site; the only outside requests it makes are the download of a
pack from an address an administrator enters and, when the administrator asks for it, the translation of its texts.

## Does it send data to other services?

Not by default. A service is contacted only when an administrator turns it on and enters the site's own key (for AI
moderation, sets up a provider in WordPress's Settings → Connectors), connects the site to Quelora Cloud or imports a
gamification pack from an address, or when the Akismet plugin is active with a key. Whether Quelora Cloud takes new
sites is read only when an administrator presses "Check availability" in Quelora → Comments → Cloud or connects, a
request that carries no site data (see "Quelora Cloud availability"). Visitors' browsers load members' avatars as
WordPress shows them (usually from Gravatar) and the images of GIFs in comments from Giphy, and, after a visitor clicks
a video or audio placeholder, the player of that service. Push notifications, once an administrator turns them on, go
through the push services of the browsers of the members who turn them on. If an administrator allows audio comments
with transcription, members' browsers transcribe their recordings with the browser vendor's speech service. Each
service, what it receives and when, is listed in [`external-services.md`](external-services.md).

## What happens to my data when I delete the plugin?

Deleting the plugin keeps its tables and options, so installing it again restores the comments. Its keys always go:
the Quelora Cloud connection's site key and widget secret, the secret that signs members' sign-in tokens, and the
service keys of the settings (translation, language detection, toxicity, Turnstile, Giphy), and the push
notification keys with the browsers' subscriptions made with them. After installing it again, connect to Quelora Cloud
again with the connection string, enter the keys again and turn push notifications on again. To remove
everything on deletion, turn on "Delete all data when the plugin is deleted" in Quelora → Comments → Settings → General
(it asks for confirmation and applies at once), or set the option:
`wp option update quelora_comments_delete_data_on_uninstall 1`.

## What does the site verification publish?

To prove to the Quelora portal that you control the site's address, the site can publish a token at
`/.well-known/quelora-site-verification.txt` and in a meta tag of the home page, for up to 30 days. The token is the
one an administrator pasted in Quelora → Comments → Cloud (pasting sends nothing), or one that "Test connection" reads
from Quelora Cloud for a connected site. It is public by design and holds no personal data. Remove it in Quelora →
Comments → Cloud; purge a page cache afterwards so the home page drops the tag.

## How do I know the comments are too much for my hosting?

Quelora → Comments → Usage shows, for the last 90 days, how many requests the comments answer, how long they take, the
database statements and memory they use, how late the job queue and WP-Cron run, and how many calls the plugin makes to
paid services (translation, GIFs, captcha, moderation, e-mail and push). Each chart has a trend line, so a growing site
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

## Is a persistent object cache needed?

No, but it is recommended for busy sites. With a persistent object cache (a Redis or Memcached drop-in), thread pages,
profiles and statistics are cached between requests (a guest's thread page costs one database statement instead of
five) and the rate limits count per address on every public request. Without one, the plugin works the same and
counts its rate limits in the database (the read limits in APCu when the server has it).

## Why does Quelora → Comments → Cloud say Quelora Cloud is not available?

Quelora Cloud is not open to new sites yet; we expect to launch it around mid-2027. Whether it takes them is a switch the Quelora team publishes as a small
static file, so the cloud opens without a plugin update. Opening Quelora → Comments → Cloud contacts nothing: on a site
that is not connected, the tab says what the check contacts and waits for the "Check availability" button. Only then, or
when an administrator connects the site after accepting the cloud's terms, the site's server reads
https://comments.quelora.org/cloud.json with a plain GET that carries no site data: no query, no cookie, and the
plugin's own User-Agent (`Quelora-Comments`, without a version) instead of WordPress's, which would name the site's
address. Quelora's server sees the address of the site's server, as any server does. The answer is kept for 12 hours
(1 hour after a failure) and is not read again until an administrator asks. While the file says the cloud is not
open, or cannot be read, the tab says so and offers no connection; nothing else changes. The file is never read on
activation, on the public site, by a scheduled job or by a site that is already connected, which keeps working
whatever the file says. The Dashboard tab mentions Quelora Cloud only once the kept answer says it is open.

## Which addresses in the code are never contacted?

The bundled comment widget is built without the default addresses of Quelora's other editions (API, IP
geolocation, social sign-in, peer-to-peer). The bundled Emoji Mart holds its CDN's address, cdn.jsdelivr.net, which
the plugin replaces with its own copy, so no browser contacts it. The other addresses in the code are
documentation, license and privacy policy links, the pages where an administrator gets a Giphy key,
and the original addresses of embedded videos and tracks (www.youtube.com, vimeo.com, soundcloud.com), which open
only when a visitor follows the link, the services' terms and privacy policy links, and the link prefixes of
members' social accounts (instagram.com, x.com, www.tiktok.com, www.youtube.com, www.linkedin.com, wa.me), which
also open only when a visitor follows a link in a member's profile.

## Where is the source code of the minified files?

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

## How do I report a bug, contribute or report a security issue?

Bugs and feature requests: https://github.com/Quelora/quelora-comments/issues. Contributions are welcome as pull
requests; the repository's CONTRIBUTING.md explains how to set up, test and build the plugin. Please report security
vulnerabilities privately to security@quelora.org, never in a public issue.

## How does it handle personal data?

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

## Are requests rate limited?

Yes, as the Quelora server limited them: 600 requests per minute and 10 requests per 2 seconds, answered with HTTP
429 above that. With a persistent object cache the limits count per address on every public request; without one,
they count per member for comments and other writes, and per member or address for the requests that can cost an
outside service (edits, translations, GIF searches). The address is the connection's (`REMOTE_ADDR`). Behind a
reverse proxy or CDN that address is the proxy's, so every visitor shares one limit: name the visitor's address with
the `quelora_comments_client_ip` filter, trusting a forwarding header only when the request came from your proxy:

```php
add_filter( 'quelora_comments_client_ip', function ( $address ) {
    if ( '10.0.0.5' === $address && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
        return sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
    }
    return $address;
} );
```

Replace `10.0.0.5` with your proxy's address and the header with the one it sets. The filter must return a valid IP
address; anything else counts as no address. Quelora → Comments → Status shows where the address comes from, and warns
when a request carries a forwarding header (X-Forwarded-For, Forwarded, CF-Connecting-IP and the like) while no filter
is set.

Reading is limited too, so the site's comments cannot be copied wholesale: an address without a member login may load
300 comment pages (threads, replies) a minute and 6,000 an hour, far more than readers make, even many behind one
shared address. Members and administrators keep the limits above. The limits are set, or turned off, in Quelora →
Comments → Settings → Access protection. They count in the persistent object cache, else in APCu when the server has it,
else in the database (one small row per address and minute).

## Can I block an address or keep other sites from using the comment API?

Yes. Quelora → Comments → Settings → Access protection keeps a block list of IPv4 and IPv6 addresses and CIDR ranges
(for example `203.0.113.7` or `2001:db8::/32`, no wider than /8 and /16), each with a note; requests from them to the
comment API answer HTTP 403. wp-admin is not affected. The screen shows the address the site sees for you, so you do not
block yourself. To find the addresses worth blocking, Quelora → Comments → Usage → Top readers lists those that read the
most comments without signing in over the last hour or day, with a "Block" button.

Browsers let only the site's own pages read the comment API (`/wp-json/quelora/v1`): WordPress normally allows any
site there, the plugin sends its cross-origin headers only to the site's home and site addresses. A front end on
another domain can be allowed with a filter:

```php
add_filter( 'quelora_comments_allowed_origins', function ( $origins ) {
    $origins[] = 'https://app.example.com';
    return $origins;
} );
```

The number of comment pages each address read is kept for 24 hours to apply the limits (the
`quelora_comments_read_counts_retention` filter changes that, from 1 hour to 7 days), then deleted.

## Can members show their social accounts?

Only when an administrator turns it on in Quelora → Comments → Settings → Profiles: Instagram, X, TikTok, YouTube,
LinkedIn, a website and WhatsApp. Members type a handle, never a link; the accounts show only in the profile, follow its
privacy settings and carry nofollow. An administrator can clear a member's accounts in Quelora → Comments → Profiles.

## How do members change their password?

On their WordPress profile screen. The password and the session belong to the WordPress account, so the widget's
profile form shows a link to that screen instead of a password section, and no "Remember my session" setting. The
widget also leaves out what this version does not offer: follow suggestions and new-post notifications.

## Can members read the levels, quests and shop items in their language?

Yes. Each level, quest, shop item and the currency has a Translations part in Quelora → Comments → Gamification with the
widget's twelve languages; members read the texts in the language their widget shows, and the texts as written where
a language has none. The default levels and currency come translated. "Translate automatically" fills the empty
languages with the translation provider set up for comments (Quelora → Comments → Settings → Translation), sending the
texts to that provider only when the administrator presses it; the administrator reviews the result before saving.
Nothing is translated while members read.

## Where do the images of frames and shop items come from?

From the administrator: each item's image is uploaded in Quelora → Comments → Gamification, or arrives with a pack (a
`.gpack` file of ready-made items, imported from a file or an address in Quelora → Comments → Gamification → Packs). The
plugin ships no item images. The images are stored in `wp-content/uploads/quelora-comments/gamification/`. Images from a
pack keep the license its author gave them; the Packs section lists each pack imported with its author and license.

## Does gamification move to Quelora Cloud and back?

Yes. The site's export to Quelora Cloud carries the gamification settings, balances, history, levels, rules, quests,
shop items, inventories and the images they use, and the import from Quelora Cloud brings them back, turning
gamification on when it was on in the cloud. Members' balances are kept as they were; the import report lists what
could not be imported.

## How do push notifications work?

Turn them on in Quelora → Comments → Settings → Push notifications. The plugin makes the site's own VAPID keys (the
private key is stored encrypted, like the providers' keys) and the widget then offers a "Push notifications" switch in
each member's notification settings. Nothing is asked of members until they turn it on; their browser then asks for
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

## How do I move a site without losing its push subscribers?

Members' browsers subscribe with the site's own VAPID keys, and a subscription only works with those keys. Before
moving the site to another server or database, reinstalling it with its data deleted, or copying it to another site
of a network (each site has its own keys), export the keys in Quelora → Comments → Settings → Push notifications →
Export keys. The file holds the private key: keep it like a password. Import it on the new site in the same section. If
the database moved but the WordPress salts changed (without `QUELORA_COMMENTS_ENCRYPTION_KEY`), the section says the
private key can no longer be read: importing the file fixes that and keeps every subscription. On a new database,
each member's browser sends its subscription again on their next visit, without asking them anything. Importing
other keys than the site's removes the subscriptions made with the old keys, as rotating does. Using another
service's keys does not bring its subscribers: each browser subscribed to that service, not to this site.

## Can I change the look of the notification emails?

Quelora → Comments → Settings → E-mail notifications sets a brand color for the header and the button, and can show the
site's logo (or, without one, its site icon) instead of its name. The same section previews every notification email in
each of the 12 languages with sample content, exactly as members receive it, and sends that preview to your own address
as a test (up to 5 tests every 10 minutes). If the test fails, WordPress could not send mail: most hosts need an SMTP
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

## How do audio comments work?

They are off until you turn them on in Quelora → Comments → Settings → Audio, where you also choose the longest
recording and its quality, and whether the browser transcribes the voice into the comment's text (which sends the voice
to the browser's vendor; without it, members write the text). The comment box then shows a microphone. Every audio
comment waits for a moderator, whoever posts it: approve it from the thread or from Quelora → Comments → Reports, where
you can play the recording next to its text. The site checks that the recording and the text are the ones the member
sent, and that the recording is not longer than allowed. Recordings are stored in the site's database, served only
through the comment API, and deleted with their comment. A member can have at most five audio comments waiting at a time
(filter `quelora_comments_audio_held_limit`). Each post's Audio tab can turn audio comments off for that post.

## Where does the plugin report errors?

A failed provider, a database error or an unexpected exception is written to the server's PHP error log while
`WP_DEBUG` is on, as WordPress does, with no personal data. The filter `quelora_comments_log_errors` (true or false)
turns these lines on or off whatever `WP_DEBUG` says. A failed database update also shows a notice in wp-admin.
