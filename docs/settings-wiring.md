# Settings wiring

Every setting the admin app saves, and what reads it. A setting either reaches a consumer (a step of the comment
pipeline, a key of `GET /config`, a key of a post's `config` in `GET /posts/stats`, a route) or has no field in the
admin app (decision D56: what the plugin does not implement is not offered). Stored values without a consumer are
kept as they are: the plugin neither shows nor deletes them.

`tests/integration/Api/SettingsWiringTest.php` saves each section through the admin API, as the settings screens do,
and checks that it reaches its consumer; it also checks that every path the admin API returns is listed here.

Status values:

- **wired**: the admin app edits it and the consumer reads it.
- **not shown**: no field in the admin app; the value is accepted and stored (or ignored), and the reason is given.
- **hidden**: the admin app had a field and the field was removed because nothing reads the value.

A path ending in `.*` covers every key under it.

## Site settings (`quelora_settings`, admin S1/S2, the Settings tab's sections)

Secrets (`apiKey`, `secretKey`) are write-only (D46): the admin API returns the mask and the server reads the
plaintext only where it calls the provider.

| Setting | Admin screen | Consumer | Status |
|---|---|---|---|
| `description` | Settings → General | `quelora_comments_description`: the site's label in the admin app (S1, status card) | wired |
| `config.entityConfig.*` | Settings → Content sources; setup wizard (S3) | `GET /config` `entityConfig` (widget placement) | wired |
| `config.authWidget.*` | Settings → Identity widget | `GET /config` `authWidget` | wired |
| `config.toxicity.enabled` | Settings → Toxicity | Comment pipeline, toxicity step (`SiteToxicityScorer`), when the post's `moderation.enable_toxicity_filter` is on | wired |
| `config.toxicity.provider` | none (`Detoxifi`, the one provider left) | Toxicity step: the provider (`ToxicityProviders`); `Perspective`, ended on 2026-12-31, scores nothing | wired |
| `config.toxicity.thresholds.*` | Settings → Toxicity → Thresholds | Toxicity step: a score at or above its threshold refuses the comment | wired |
| `config.toxicity.providerDetails.*` | Settings → Toxicity (key and endpoint) | Toxicity step: the provider's key and URL; also the toxicity test (S5) | wired |
| `config.toxicity.configJson` | none (was Settings → Toxicity → Advanced) | Only the legacy flat configuration (top-level `apiKey`/`url`, services.md §5.2) reads `languages` and `doNotStore` from it; with `providerDetails`, which the screen always writes, nothing reads it, and `requestedAttributes` was never read | **hidden** |
| `config.toxicity.apiKey`, `config.toxicity.threshold`, `config.toxicity.url` | none | Legacy flat configuration of migrated sites: read by the toxicity step when `providerDetails` has no key or URL for the provider. Returned only when stored | not shown (legacy) |
| `config.moderation.enabled` | Settings → Moderation | Comment pipeline, language-model step (`SiteContentModerator`), when the post's `moderation.enable_content_moderation` is on | wired |
| `config.moderation.provider` | none (was Settings → Moderation) | Nothing in local mode: the model is asked through WordPress's AI Client, whose provider is set up in Settings → Connectors (WordPress.org review of 2026-12-27). Kept in the stored shape for Quelora Cloud's document | not shown (cloud's document) |
| `config.moderation.apiKey` | none (was Settings → Moderation) | Nothing: never stored (dropped on save and on import from the cloud; migration 14 deletes a stored one). S1 returns `""` in local mode; in cloud mode it is the cloud's masked key, kept as it came | not shown (cloud's document) |
| `config.moderation.prompt` | Settings → Moderation → Prompt | Language-model step: the site prompt, followed by the post's `moderation_prompt` | wired |
| `config.moderation.configJson` | Settings → Moderation (Model field and Advanced JSON) | Language-model step: `max_tokens`, `timeout` and the preferred `model` of the request to the AI Client (`AiClientProvider`, `LlmOptions`) | wired |
| `config.moderation.failClosed` | Settings → Moderation | Language-model step: refuse a comment without a verdict (D24) | wired |
| `config.moderation.threadModeration` | Settings → Moderation | Moderation from the thread while AI moderation is on (always on while it is off): `/config` `moderation.frontend`, the moderator routes and the moderator's view of the thread (specs/frontend-moderation.md) | wired |
| `config.captcha.enabled`, `config.captcha.provider`, `config.captcha.siteKey` | Settings → CAPTCHA | `GET /config` `captcha` (the widget asks for a token), and the captcha check of new comments and replies (`SiteCaptcha`) | wired |
| `config.captcha.secretKey` | Settings → CAPTCHA | Captcha check: the provider's verification request | wired |
| `config.captcha.credentialsJson` | none | reCAPTCHA Enterprise, out of scope (D29): never stored, S1 returns `"{}"` | not shown (enterprise) |
| `config.giphy.apiKey` | Settings → GIF | `GET /giphy/search`, `GET /giphy/trending` (`GifSearch`); with `postConfig.comments.allowGif`, `GET /config` `comments.allowGif` | wired |
| `config.giphy.searchUrl`, `config.giphy.trendingUrl` | Settings → GIF | GIF routes: endpoint overrides | wired |
| `config.translation.enabled`, `config.translation.provider`, `config.translation.apiKey` | Settings → Translation | `GET /comments/{entity}/comment/{comment}/translate` (`CommentTranslator`), and `GET /posts/stats` `config.language.auto_translate`, which is true only while translation is set up | wired |
| `config.translation.configJson` | none | Nothing: the original's dashboard never edited it either. Kept as stored | not shown (original had none) |
| `config.language.enabled`, `config.language.provider`, `config.language.apiKey` | Settings → Translation → Language detection | Comment pipeline, language step (`SiteLanguageDetector`), when the post's `language.auto_translate` is on | wired |
| `config.language.default` | none | Written by S3 only when a request sends `language`; the wizard does not, and nothing reads it: the widget follows the site language (D13) | not shown (original had no reader) |
| `config.followers.enabled` | Settings → General ("Members can follow each other") | Plugin addition (D89), default on. `GET /config` `followers.enabled`; the follow routes (403 while off), the follow lists, counts and flags of the profile routes, the follower searches and the feed of followed members' activity (empty while off) | wired |
| `config.richContent.embeds.*`, `config.richContent.codeHighlighting` | Settings → Embeds and code | Plugin addition (D133), defaults YouTube, Vimeo, Spotify, SoundCloud and highlighting on, TikTok off. `GET /config` `richContent`: the widget renders a provider's links as click-to-load players and highlights fenced code (W23). In cloud mode S1 answers all off, read-only, and S2 drops the module | wired |
| `config.thread.display` | Settings → General ("Show comments": in a panel (drawer) / in the page on desktop) | Plugin addition (D146), default `drawer`; an unknown value reads as `drawer`. `inline_desktop`: `GET /config` `thread.inlineDesktop: true` (left out otherwise), the page container `[data-quelora-inline-thread]` around the active post's latest comments, and the anchor style that hides that list only at mobile widths. In cloud mode S1 and S2 read and write it in the local settings (never sent to the cloud) and the page sends `thread` as an override | wired |
| `config.thread.inlineMaxHeight` | Settings → General ("Maximum height of the comments box", under "Show comments" while in the page on desktop) | Plugin addition (D146), CSS pixels, an integer from 360 to 1200, default `640`; out of range or not an integer is refused on save, and a stored value written around the validators reads as `640`. While `thread.display` is `inline_desktop`: `GET /config` `thread.inlineMaxHeight` beside `thread.inlineDesktop` (both left out otherwise), the height within which the widget's in-page comments list scrolls. In cloud mode it is kept with `thread.display` in the local settings and sent in the page's `thread` override | wired |
| `config.profiles.socialLinks.enabled`, `config.profiles.socialLinks.networks.*`, `config.profiles.socialLinks.eligibility`, `config.profiles.socialLinks.minLevel`, `config.profiles.socialLinks.minComments` | Settings → Profiles | Plugin addition (D145, plan specs/social-accounts.md), default off with every network unchecked. While on with a network checked: `GET /config` `profile.socialLinks: true` (left out otherwise), `PUT /profile/social-links` (403 while off), and `socialLinks` / `socialLinksEdit` in the profile reads only, for the checked networks and the members the eligibility rule (everyone, a gamification level, a number of approved comments) lets show them. In cloud mode S1 shows the defaults, read-only, and S2 drops the module | wired |
| `config.login.*` | none | Synthetic: identity is WordPress (D1). `GET /config` `login` is built from the WordPress login, logout, registration and profile URLs (`profileUrl`, D89) | not shown (out of scope) |
| `config.cors.*` | none | Synthetic: the widget calls its own site | not shown (out of scope) |
| `config.geolocation.*` | none | Accepted by S2 and discarded (D48); `GET /config` `geolocation` is always off | not shown (out of scope) |
| `apiUrl`, `siteUrl`, `cid` | none (read-only) | Computed from WordPress; S2 ignores them | not shown (computed) |
| `vapid`, `email`, `turn`, `nostr`, `p2p`, `resilience`, `enterpriseModules`, `communityPlugins` | none | Dropped (admin-api §4.6): push (D34, `GET /config` `vapid.publicKey` is null), SMTP (WordPress sends mail), P2P and enterprise modules (Quelora Cloud). S1 returns empty values, S2 ignores them | not shown (enterprise / Quelora Cloud) |

## Post settings: comment defaults (`quelora_post_config`) and a post's own `config`

The same tree serves both. The Comment defaults section (Settings → Comment defaults) saves `postConfig` with S2; the
post form (Posts tab, and the post editors' dialog) saves a post's overrides with P3. Every post reads the defaults
with its own overrides over them (D71), so a path below reaches its consumer from either form.

| Setting | Admin screen | Consumer | Status |
|---|---|---|---|
| `postConfig.visibility` | Post form → General | Comment pipeline: a post that is not `public` refuses comments; `GET /posts/stats` `config.visibility`; the post page's server-rendered comments (none unless `public`) | wired |
| `postConfig.comment_status` | Post form → General (the editors' on/off switch is WordPress's "Allow comments", below) | Comment pipeline: `closed` refuses new comments (403); `GET /posts/stats` `config.comment_status` | wired |
| `postConfig.category`, `postConfig.tags` | Post form → General (admin variant only: WordPress owns them in the editors) | Admin post list (P1): category filter and search | wired |
| `postConfig.interaction.allow_comments`, `postConfig.interaction.allow_replies` | Comments tab (both forms) | Comment pipeline: refuses comments or replies; `GET /posts/stats` `config.interaction`; the post page's server-rendered comments (none without `allow_comments`) | wired |
| `postConfig.interaction.allow_likes` | Comments tab | Post and comment like routes refuse; `GET /posts/stats`; admin post list filter | wired |
| `postConfig.interaction.allow_shares` | Comments tab | Share route refuses; `GET /posts/stats` | wired |
| `postConfig.interaction.allow_bookmarks`, `postConfig.interaction.allow_quotes` | Comments tab | `GET /posts/stats` `config.interaction`: the widget hides the actions (the original had no server check) | wired |
| `postConfig.limits.comment_text`, `postConfig.limits.reply_text` | Comments tab | Comment pipeline: length limit; `GET /posts/stats` `config.limits` | wired |
| `postConfig.limits.post_text` | none | Only the post form's limit of the description field; nothing on the server | not shown (original had no reader) |
| `postConfig.editing.*` | Comments tab | Edit and delete routes (`OwnCommentsController`): permission and time limit; `GET /posts/stats` `config.editing` | wired |
| `postConfig.moderation.enable_toxicity_filter` | Advanced tab (both forms) | Comment pipeline: runs the toxicity step | wired |
| `postConfig.moderation.enable_content_moderation`, `postConfig.moderation.moderation_prompt` | Advanced tab | Comment pipeline: runs the language-model step, with the post's rules after the site prompt | wired |
| `postConfig.moderation.banned_words` | Advanced tab | Comment pipeline: banned words filter | wired |
| `postConfig.language.post_language` | Post form → General | `GET /posts/stats` `config.language.post_language` | wired |
| `postConfig.language.auto_translate` | Post form → General; comment defaults → Comments tab | Comment pipeline: language detection; `GET /posts/stats` `config.language.auto_translate` (with translation set up) | wired |
| `postConfig.comments.allowGif` | Settings → GIF | `GET /config` `comments.allowGif` (with a Giphy key) and the GIF routes' switch (403 when off) | wired |
| `postConfig.audio.*` | none | Audio comments are v2 (D35): `GET /config` `audio` is off, its microphone button too (`show_mic_button`, D89), and `GET /comments/audio/{comment}` answers 404. The comment defaults dialog sends the stored values back unchanged | not shown (v2) |
| `postConfig.liveMode.*` | none | Live mode is an enterprise feature (Quelora Cloud). `GET /posts/stats` passes the stored value through, `false` unless set | not shown (enterprise) |
| `postConfig.publish_schedule.*`, `postConfig.expiration.*` | none | WordPress owns publication; nothing reads them | not shown (WordPress owns it) |
| `postConfig.notifications.*` | none | Nothing: the original never set them from its UI | not shown (original had none) |

## Other settings the admin app saves

| Setting | Admin screen | Consumer | Status |
|---|---|---|---|
| `jobs.*` (`quelora_comments_jobs`, J3) | Jobs | Job switches: the scheduler does not schedule a disabled job (`JobScheduler`); J4 still runs it on demand | wired |

## Gamification settings (`quelora_gamification_config` and the extension switch)

Saved by the Gamification tab through `PUT /admin/gamification/config` (specs/gamification.md §3.2, §6.2), not by S2:
the option exists once gamification was turned on. Rules, levels, quests and shop items are data of their own tables,
edited on the same tab through their own admin routes; they are not settings. In cloud mode every `PUT` is refused
and the tab says the cloud manages it.

| Setting | Admin screen | Consumer | Status |
|---|---|---|---|
| `enabled` (the switch `quelora_comments_extensions.gamification.enabled`) | Gamification → the switch at the top | The extension registry (`ExtensionRegistry`): while on, the extension's listeners, jobs, routes, profile fields and `GET /config` `plugins.ui` entry; turning it on creates its tables and default rules and levels. The import from Quelora Cloud turns it on when the package's settings say `enabled: true` | wired |
| `currency.name`, `currency.singularName`, `currency.symbol` | Gamification → Currency | `GET /gamification/me` and `GET /gamification/shop` `currency`; the admin screens | wired |
| `currency.translations` (task 7.10) | Gamification → Currency → Translations | `GET /gamification/me`, `GET /gamification/shop` and a purchase's `currency`, the names in the member's language (specs/gamification.md §3.13); the admin screens; carried by the migration package (the cloud ignores it) | wired |
| `effects.gifRequiresItem` | Gamification → Shop ("GIFs need the GIF unlock") | `GET /config` `gamification.gifRequiresItem` and the core's GIF check (`checkGifs`, §9.4) | wired |
| `resetStrategy` | none | Nothing, in the cloud either (G9, Q4): stored, returned and carried by the migration package both ways | not shown (original had no reader) |
| `_id`, `updated_at` | none (read-only) | Written by the plugin; the migration package keeps `_id` | not shown (computed) |

## Settings that live in WordPress

Not Quelora settings, listed because a section depends on them:

| Setting | Where | Consumer |
|---|---|---|
| Akismet key (Akismet plugin) | Settings → Akismet | Comment pipeline, spam step (`AkismetSpamFilter`): new comments and replies are checked while the Akismet plugin is active with a key |
| Disallowed Comment Keys | Settings → Discussion | Comment pipeline, after the banned words (D82) |
| "Allow comments" of a post | Post editor | Whether the post shows the comments section: open, or closed with comments to show (`ActivePage`) |
| Site Title, Privacy Policy page | Settings → General, Settings → Privacy | Notification e-mails (`NotificationEmailJob`): the sender's name, the header and copyright line; the footer's privacy link when a page is set |
