# Performance

What the plugin costs a post's page and its REST routes, how it was measured, and the budgets the test suite holds it
to (stage 6.1). The widget loads lazily near the comments area (specs/widget-integration.md §5.3, decision D42) and
the server caches through the WordPress object cache when the site has a persistent one (decision D70).

Measured on 2026-12-08 on the wp-env tests site (WordPress 7.1.5, PHP 8.0 with OPcache, MySQL, Twenty Twenty-Five,
`WP_DEBUG` and `SCRIPT_DEBUG` on, no page cache, no compression), on the maintainers' development machine. Absolute times depend on
that machine; the comparisons are what matter.

## Summary

- **No LCP regression on first paint.** Median LCP of a post whose comments are below the first screen: 176 ms with
  the plugin and 172 ms without on desktop, 524 ms and 528 ms on the throttled phone. The desktop difference is
  server time (TTFB 104 ms against 92 ms); from the first byte to LCP the page takes the same 76–78 ms with and without
  the plugin. CLS 0 and TBT 0 ms in both variants. Lighthouse agrees (LCP 1654 ms against 1653 ms on its mobile
  preset).
- **Nothing of the widget loads before the visitor nears the comments**: 0 widget requests on the first screen in
  every load, and the end-to-end suite asserts it (`tests/e2e/page.spec.mjs`, "lazy loading").
- **No N+1 query on the public routes.** Every main route runs the same number of statements on a thread with 2 and
  with 14 commenters (and 14 likers, notifications and posts); the integration suite fails when a count grows with
  the data or passes its budget (`tests/integration/Performance/`).
- **Object cache**: with a persistent one, a guest thread costs 1 statement instead of 5 and another member's
  profile 2 instead of 10; the cached contract tests pass with WordPress's object cache acting as a drop-in.
- Fixed in this stage: one query for every rate-limit window of a write, one query for the plugin's unsaved options,
  REST controllers built only when the REST API starts. Widget-side findings are listed under follow-ups.

## Web vitals

### Method

`npm run test:perf` (`tests/perf/web-vitals.spec.mjs`) creates a
synthetic article of 12 paragraphs (about 840 words; the comments area starts several screens down) with 6 comments,
so the page carries the anchor, the server-rendered list of the latest comments (stage 4.7), the inline config and the
loader. "Without the plugin" is the same URL requested with the `quelora_e2e_off` cookie: the end-to-end site's
must-use plugin then leaves the plugin out of the active plugins for that request, and WordPress renders its own
comments area. Nothing else on the site changes between the variants.

Every load is a new browser context (empty cache), anonymous, in Chromium. Two profiles:

- **desktop**: 1280 × 900, no throttling;
- **mobile**: 412 × 823 at 1.75×, CPU slowed 4×, 150 ms round trip and 1.6 Mbit/s down (Lighthouse's mobile
  preset; the network throttling applies to the page's requests, not to the widget's worker).

Seven loads per profile and variant, alternating the variants; the tables give medians. Each load has two phases:

1. **First screen**: load, then one second without a request, no scrolling. FCP, LCP, CLS (every shift without
   recent input, summed) and TBT (the part above 50 ms of each long task after FCP) from PerformanceObserver;
   requests and transferred bytes (headers and encoded bodies, the worker's requests included).
2. **Comments**: scroll to the anchor (to WordPress's comments without the plugin), wait for the bar to show the
   post's counts, then for three seconds without a request, so the widget's preloads are counted. Totals of both
   phases, and the time from the scroll to the ready bar.

Results: commit 443f758 (the code of every fix below).

### First screen

| Median | Desktop, plugin | Desktop, none | Mobile, plugin | Mobile, none |
|---|---|---|---|---|
| TTFB | 104 ms | 92 ms | 151 ms | 151 ms |
| FCP | 148 ms | 140 ms | 444 ms | 460 ms |
| LCP | 176 ms | 172 ms | 524 ms | 528 ms |
| LCP − TTFB (per load) | 76 ms | 79 ms | 373 ms | 376 ms |
| CLS | 0 | 0 | 0 | 0 |
| TBT | 0 ms | 0 ms | 0 ms | 0 ms |
| HTML | 16 363 B | 14 976 B | 16 363 B | 14 976 B |
| Requests | 5 | 6 | 5 | 6 |
| Transferred | 106 128 B | 108 800 B | 106 129 B | 108 802 B |
| Widget requests | 0 | 0 | 0 | 0 |

The LCP element is a paragraph of the article in every load. The plugin adds 1.4 KB of HTML (the anchor's style, the
server-rendered list, `QUELORA_CONFIG` and the loader) and replaces WordPress's comment form, whose
`comment-reply.js` it no longer loads, so the first screen makes one request and 2.7 KB fewer. The mobile TTFB is the
emulated round trip, which hides the server time.

### After scrolling to the comments

| Median | Desktop, plugin | Desktop, none | Mobile, plugin | Mobile, none |
|---|---|---|---|---|
| Requests (both phases) | 19 | 6 | 19 | 6 |
| Transferred (both phases) | 720 131 B | 108 800 B | 720 132 B | 108 802 B |
| Widget requests / bytes | 14 / 614 003 B | 0 | 14 / 614 003 B | 0 |
| Bar ready after the scroll | 211 ms | – | 1764 ms | – |
| CLS | 0 | 0 | 0 | 0 |
| TBT after the scroll | 0 ms | 0 ms | 213 ms | 0 ms |

The widget loads its stylesheet, its module and shared chunk (about 125 KB), its worker, two locale files and asks
`GET /health` and `GET /posts/stats`. About a second after it starts it preloads the emoji picker's data
(`vendor/emoji-mart/native.json`, 433 KB uncompressed on this server, and `browser.js`, 34 KB), which is most of the
bytes and, on the throttled phone, the 213 ms of blocking time (parsing the JSON). See the follow-ups: this is the
widget's doing, the visitor has not opened the picker.

### Lighthouse cross-check

Lighthouse 13.7 (installed with `@wordpress/scripts`) on the same site, five runs per preset and variant, with
`Cookie: quelora_e2e_off=1` for the variant without the plugin. The post was a short one, whose anchor is on the first
screen, so the widget starts right after load (in `requestIdleCallback`, as §5.3 specifies): the case the scrolling
measurement does not cover. Commit 24287d7.

| Median | Mobile, plugin | Mobile, none | Desktop, plugin | Desktop, none |
|---|---|---|---|---|
| Performance score | 100 | 100 | 100 | 100 |
| FCP | 907 ms | 904 ms | 253 ms | 252 ms |
| LCP | 1654 ms | 1653 ms | 405 ms | 404 ms |
| TBT | 28 ms | 0 ms | 0 ms | 0 ms |
| CLS | 0 | 0 | 0 | 0 |
| Speed Index | 1169 ms | 908 ms | 338 ms | 294 ms |
| Total bytes | 243 517 B | 112 512 B | 711 518 B | 112 511 B |

With the comments on the first screen, LCP is still unchanged; the widget's bar arrives after it (Speed Index), and
on desktop the trace is long enough to include the emoji data preload.

### Server time

`curl` from the same machine, 40 alternating requests per variant: median time to first byte 84 ms with the plugin and 74 ms
without. Split by WordPress phase on the same page (6 views each):

- loading the plugin and building its services (to `plugins_loaded`): 3.6 ms instead of 1.0 ms; 178 plugin classes
  loaded per page view, 274 before the REST controllers were made lazy;
- rendering the post (anchor, server-rendered list with its 3 queries, config): about 3–4 ms;
- the rest (schedule check on `init`, loader in the footer): under 1 ms.

## Database queries

Statements counted with WordPress's `query` filter. Route counts are statements on the plugin's tables only
(WordPress's own option, user and post queries are not the plugin's to budget); page-view counts are all queries.

### A post's page

Measured by the end-to-end site's must-use plugin (`quelora_e2e_queries` cookie) on the measured article:

| | Total queries | On the plugin's tables |
|---|---|---|
| Without the plugin | 30 | 0 |
| With the plugin (before this stage) | 36 | 3 |
| With the plugin | 34 | 3 |

The three statements are the post, the first thread page and its authors' profiles, read for the server-rendered
list. With a persistent object cache, the thread page comes from the same cached guest body as `GET /thread`, so one
remains (the post). The other query is the plugin's options: this test site never saved the job switches, the post
types or the site settings, and WordPress autoloads only options that exist, so each was looked up on its own on every
request (three queries); they are now primed together (`OptionPrimer`). On a site that saved them, they cost nothing.
`tests/integration/Performance/PageQueryBudgetTest.php` holds the page to 3 statements (1 with a persistent cache) for
2 and for 22 commenters.

The front page alone also reads the site verification option (decision D156, `quelora_comments_site_verification`)
for its meta tag, at no cost: the option exists only while it holds a live token and is autoloaded then (a write keeps
only the live tokens and a read that finds them all expired deletes it), so the front page looks for it among the
autoloaded options only and a site without a token pays no query
(`tests/integration/Frontend/SiteVerificationProofTest.php`). Other pages never read it; a request for
`/.well-known/quelora-site-verification.txt` reads it once, on `parse_request`, and ends there.

A theme that prints comment counts (`get_comments_number`, task 3.15) adds one statement to a page, whatever the
number of posts it lists: the counts of the posts the page's queries returned are read together, on the first count
asked for (`tests/integration/Frontend/CommentsNumberTest.php`). In cloud mode that statement reads the thread
snapshots from the options table, and none is needed with a persistent object cache. The posts list in wp-admin pays
the same single statement for its "Comments" column.

### WordPress blocks

The three blocks (task 11.2; `specs/blocks.md`) are rendered on the server. Each costs **one statement on the
plugin's tables** per render, whatever the site holds, and **none with a persistent object cache** until a write
bumps the blocks' tag or five minutes pass. Without a persistent cache the statement runs on every page that shows
the block. `tests/integration/Blocks/SiteBlocksTest.php` holds both counts for every block.

- The all-time lists read in the order of an index: posts by `commentCount` and profiles by `commentsCount` (migration
  12), recent comments by `created_at`. A period's list counts the comments written since its start through the
  `created_at` index and groups them, so its cost grows with the comments of that period, not of the site.
- Each statement reads at most three times the number of items the block shows (60 rows for the largest block),
  because posts whose settings close their comments are dropped in PHP; the posts kept are then primed together
  (`_prime_post_caches`), so their links and titles add at most one WordPress query.
- In cloud mode a block reads nothing and prints nothing for visitors.

### Public routes

`tests/integration/Performance/QueryBudgetTest.php` measures each route as a new request on the contract scenario
grown to 2 extra members, then to 14 (each comments, likes the post and a comment, replies to member 1, who gets a
notification, and to a reply, and adds a published post to the stats request). Both counts must be equal and within
the budget. With a persistent cache, a read is measured on its second request. `QUELORA_QUERY_REPORT=1` prints the
counts.

| Route | No persistent cache | Persistent cache |
|---|---|---|
| `GET /config` | 0 | 0 |
| `GET /posts/{entity}/thread`, guest | 5 at most, 4 usually (3 before the read limits) | 1 |
| `GET /posts/{entity}/thread`, member | 7 | 5 |
| `GET /posts/{entity}/replies/{id}`, member | 6 | 4 |
| `GET /posts/{entity}/nested`, member | 8 | 4 |
| `GET /posts/stats`, guest (4 and 16 posts) | 1 | 1 |
| `GET /posts/stats`, member | 4 | 4 |
| `GET /profile/get` (own) | 14 (12 before followers) | 5 (4 before) |
| `GET /profile/{author}/get` (another member) | 12 (10 before followers) | 3 (2 before) |
| `GET /profile/following/activities` (notifications) | 2 | 2 |
| `POST /comments/{entity}/comment` | 12 (13 before) | 10 |
| `POST /comments/{entity}/comment/{id}/reply` | 17 (18 before) | 15 |
| `PUT /comments/{entity}/comment/{id}/like` | 16 (17 before) | 14 |
| `PATCH /comments/{entity}/comment/{id}/edit` | 11 | 8 |
| `POST /comments/{entity}/comment`, refused | 4 | 1 |

The same counts hold with WordPress's object cache acting as a drop-in (third test of the class). A change that needs
more statements raises the budget in the test and here, with the reason.

The read limits (task 6.9, decision D140) count a guest's comment list reads (thread, replies, nested) per address.
Without a persistent object cache or APCu, every read costs one read of the address's minute and hour on the rate
events table's primary key, and an admitted read may add one upsert of the address's row of the minute (a refused
read writes nothing). While the address is below half of its limits (the first 150 reads of a minute under the
default 300) the upsert is sampled: one read in 10, drawn at random, writes and adds 10, so the expected count stays
exact and an ordinary reader costs about 0.1 writes per read. From half of a limit on (when a step of 10 would pass
half) every admitted read writes 1, so the last half of a limit is counted read by read; the sampled half is an
estimate (about 37 reads either way at the default limits), which carries into the total. The filter
`quelora_comments_read_count_sample` sets the rate (1–100; 1 writes every admitted read and makes the limits exact).
The budget above is the worst case, measured with every read written. With a persistent object cache or APCu the
counters live there and cost no statement, except one upsert when an address's count of the minute reaches a
multiple of 10 (the per-address list of reads).

Extensions (stage 7.1, specs/gamification.md §11): with the extension points built and no extension on, the counts are
the same (fourth test of the class); the page view reads nothing more either. While an extension listens to domain
events, an event that names a member the write did not load (a reply's parent author, a liked comment's author, the
author of a comment a moderator hides or shows, the owner of a deleted comment) reads that profile once by primary
key, after the commit; what the extension's own callbacks query is its budget.

Gamification on (stage 7.2, specs/gamification.md §11.5; fifth test of the class): a member write adds one
`INSERT IGNORE` into the event queue per write, after the commit, plus the profile read above when the event names a
member the write did not load. The engine itself runs in the `gamification-tick` job, never in the request. Since the
shop (stage 7.4), a response with profile objects reads their frames, level names and name colors in one statement
for every profile of the page (cached a minute per profile with a persistent cache, so none then), and a new comment,
reply or edit reads the writer's length increases once.

| Route | Gamification off | Gamification on |
|---|---|---|
| `GET /posts/{entity}/thread` (guest, member) | 5, 7 | 6, 8 (the profiles' frames and levels) |
| `GET /posts/{entity}/replies/{id}`, `GET /posts/{entity}/nested` (member) | 6, 8 | 7, 9 (the same) |
| `GET /profile/get` (own), `GET /profile/{author}/get` | 14, 12 | 15, 13 (the same) |
| `POST /comments/{entity}/comment` | 12 | 15 (the length increases, the written comment's profile, the queue insert) |
| `POST /comments/{entity}/comment/{id}/reply` | 17 | 21 (the same, the parent author's profile) |
| `PUT /comments/{entity}/comment/{id}/like` | 16 | 18 (the liked comment's author, the queue insert) |
| `PATCH /comments/{entity}/comment/{id}/edit` | 11 | 13 (the length increases, the edited comment's profile) |

The gamification routes exist only while it is on (stage 7.3, same test). A claim is measured twice, the second time
with more quests, progress rows and ledger rows, and costs the same both times:

| Route | Statements | Made of |
|---|---|---|
| `POST /gamification/claim` (quest) | 15 | the write rate limit's two (the member's profile id, their recent rows), the member's profile again, the levels; in one transaction the member's locked gamification row, the quest, its locked progress row, the claim mark, the ledger row, the totals; then the new state: the member's row, the streak rule, the active quests, their progress, the active effects |
| `POST /gamification/claim` (streak) | 13 | the same without the quest and its progress row, with the streak rule read under the lock |

The members' reads (stage 7.6) are measured the same way, the second time also with every grown member ranked, and
the shared ones again on their second request with a persistent cache. The leaderboard list (per period, month and
limit) and a member's public stats are cached 60 s (decision D70); without a persistent cache that is a per-request
memo, so each request reads them. Since task 7.10 the level names are in the caller's language (specs/gamification.md
§3.13): each of these reads starts with the caller's profile row (their language), and the cached list and public
stats are kept per language.

| Route | No persistent cache | Persistent cache | Made of |
|---|---|---|---|
| `GET /gamification/me` | 7 | 7 | the member's profile id and language (one row), the levels, then the state as in a claim's `newState` (the member's row, the streak rule, the active quests, their progress, the active effects) |
| `GET /gamification/leaderboard`, caller listed | 3 | 1 | the caller's language; the list (one join of the gamification and core profiles, on the `monthly` or `lifetime` key) and the levels |
| `GET /gamification/leaderboard`, caller ranked but not listed | 5 | 4 | the same, then the caller's row and rank (one `COUNT`) and the levels for their entry, never cached: they are the caller's |
| `GET /gamification/user/{author}/public` | 4 | 2 | the caller's language, the member's profile id (the cache key, with the language), their gamification row, the levels (one read fewer when members read their own) |

The shop's routes (stage 7.4) are measured the same way, the second time with more items for sale and in the
member's inventory. A purchase, equip or use runs under the member's locked gamification row, as a claim does, so two
of them never interleave and a balance never goes below zero.

| Route | Statements | Made of |
|---|---|---|
| `GET /gamification/shop` | 2 | the member's language, the items for sale (the currency is in an autoloaded option) |
| `GET /gamification/inventory` | 3 | the member's profile id and language (one row), their rows, those rows' items (one `IN`) |
| `POST /gamification/buy` | 9 | the write rate limit's two, the member's profile id, the item; in one transaction the member's locked row, the locked inventory row, the conditional debit, the row written, the `SPEND` ledger row |
| `POST /gamification/equip` | 11 | the write rate limit's two, the member's profile id; in one transaction the member's locked row, the locked inventory row, its item, the other item of the effect taken off, this one put on, the frame (frames only); then the row and its item read back |
| `POST /gamification/use` | 8 | the write rate limit's two, the member's profile id; in one transaction the member's locked row, the locked inventory row, its item, one taken, the freeze added |

The admin routes (§6) are an administrator's screens, not page views, and have no budget; each reads or writes a
bounded number of rows with one statement per table it touches (the economy: one statement summing the balances and one grouped scan of the
period's ledger rows on the `created_at` key; a member's ledger: one count and one page).

With gamification never turned on, the counts are those of the first table: the extension's switch option is
autoloaded (written on activation, or at the first boot that finds it missing) and no listener or job is registered.
An idle minute of the tick costs one indexed `SELECT` (its due check) and writes no job row.

What the counts are made of:

- Lists (thread pages, replies, likers, profile lists, stats) read their rows with one query and the related
  profiles, posts and the reader's likes and bookmarks with one `IN (…)` query each; none reads per item.
- `nested` reads the descendants one level per query (at most `ThreadQuery::NESTED_LEVELS`, 11): MySQL 5.7 and
  MariaDB 10.3 have no recursive queries. The scenario has 3 levels.
- A profile reads its first followers, followed members and pending requests with one statement (cached with the
  profile's other lists), and the reader's follow flags for every member it shows (the header, those lists, the
  likers of the activity) with one more, never cached because they belong to the reader (decision D89). Hence the
  two statements `GET /profile/get` and `GET /profile/{author}/get` gained with followers, one with a persistent
  cache.
- A member's request finds their profile by WordPress user id; a write looks it up up to three times (the ban check,
  the disallowed keys' author name, the profile refresh), each an indexed lookup.
- Every write and `GET /profile/get` refresh the member's profile (`lastActivityDate`, an update and a re-read), as
  the original did on every authenticated action.
- Without a persistent cache, a write counts the member's recent rows for the rate limits: one lookup of the profile
  and one query for both windows (it was one per window). With a persistent cache the limits count in the cache.
- Without a persistent cache, a request that creates no row but can cost a provider call (decision D88: an edit, a
  refused comment or reply, a translation, a GIF page) is also counted in the `quelora_rate_events` table. The
  member's events are read in the statement that looks up the profile, so the check costs nothing more, and each
  counted request adds one upsert (`INSERT … ON DUPLICATE KEY UPDATE`) for both windows: the edit and the refused
  comment are the two rows measured for it, 3 statements more than with a persistent cache (the row count, the
  profile lookup and the upsert). A stored comment or reply is counted by its row only, so their budgets did not
  change. An anonymous GIF request without a persistent cache costs one read and one upsert of that table.
- An authenticated request also reads the token signing secret, an option kept out of the autoloaded set on purpose
  (decision D3: page views never load it); it is not in the counts above.

## Usage measures

Since stage 10 (decision D142) the plugin measures its own cost to the site for the Usage tab and the Site Health
checks (`specs/usage-capacity.md`). What it adds to a request:

- **Every plugin REST request**: one call of the `quelora_comments_usage_sample_rate` filter and one random draw.
  Requests outside `/quelora/v1` and page views pay nothing.
- **One request in ten** (the default rate) is measured: two `hrtime` readings, `$wpdb->num_queries`, the peak
  memory and the overdue of the job runner's WP-Cron event (read from the autoloaded `cron` option), then one upsert
  of the `quelora_usage` table on `shutdown`, the only statement the measures add.
- **Outside calls** (translation, Giphy, captcha, moderation, e-mail, push) add an action and an in-memory counter;
  the request that made at least one writes them in the same single upsert.
- **Hourly**: one WP-Cron event reads the job queue's backlog and waits (two indexed queries), writes one upsert and
  deletes the rows older than 90 days.

Measured on 2026-12-10 on the wp-env tests site (`UsageMeasuresTest`, 2,000 calls of each path, five runs):

| Path | Cost |
|---|---|
| A request not drawn | 1.0–1.1 µs |
| A drawn request, before the write | 7.4–8.1 µs |
| The write (one upsert of one or two rows) | 0.33–0.52 ms |

With one request in ten drawn, the average plugin REST request pays about 1.7 µs of PHP and 0.04 ms of database
time, far below what WordPress spends booting for any REST request. The test fails above 50 µs, 500 µs and
50 ms: the budgets leave room for slower machines and catch a query or a write on the path of a request that is not
drawn. A site can measure every request (rate 1) while it investigates, or none (rate 0).

## Object cache

The plugin caches through `wp_cache_*` in the group `quelora` when `wp_using_ext_object_cache()` is true (decision
D70). Two ways of testing it:

- The contract tests run three times: without a persistent cache (the test site has no drop-in), on the in-memory
  persistent double (`*PersistentCacheTest`, which also checks lifetimes on the test clock), and with WordPress's own
  object cache reported as external (`*DropInCacheTest`, through `WordPressObjectCache` and `wp_cache_*`, as Redis
  or Memcached are used). Every variant passes, so version keys invalidate thread pages, replies, profiles and stats
  after likes, comments, edits, deletes, reports, blocks, profile edits and moderation, and members' own marks never
  enter the cached guest bodies.
- `CacheInvalidationTest` checks the invalidation in the same request and in later ones on both persistent caches;
  `QueryBudgetTest` and `PageQueryBudgetTest` measure their counts on both.

WordPress's object cache ignores lifetimes, so expiry is only covered by the double. No drop-in was installed on the
wp-env site: it is shared with the integration suite, and page measurements there run without one.

## Findings and changes

Changed in this stage:

1. **Rate limits**: one query counts the member's rows for every window (`RecentWrites`), one statement less per
   write without a persistent cache.
2. **Unsaved options**: when the job switches (read on every request) are not autoloaded, they are read together with
   the post types, the site settings and the post defaults in one query on `plugins_loaded` (`OptionPrimer`). Two
   queries fewer per page view on a site that never saved them; nothing changes on one that did.
3. **Lazy REST controllers**: the public and admin controllers, with the moderation, translation and provider services
   behind them, are built on `rest_api_init` (`RouteRegistrar::addLater()`), so page views load 178 plugin classes
   instead of 274.
4. **Budgets in the suite**: route and page query budgets, the cached contract tests on WordPress's object cache, and
   the lazy-loading end-to-end test.

Not changed, with the reason:

- The whole service graph of the admin, the importer, the jobs and the status screen is still built on every request
  (about 2.6 ms of the server time above). Making it lazy touches every hook registration of `Plugin`; it is listed as
  a follow-up rather than done in a measurement stage.
- The repeated profile lookups of a write (above) could share a request-scoped copy; profile rows change within the
  request (counters, activity date), and a stale read would cost more than the indexed lookups it saves.
- Nothing is compressed by the test server. Hosts usually compress JS, CSS and JSON; the emoji data then shrinks to a
  fraction of its 433 KB.

## Follow-ups

Widget (Quelora/quelora-comments-widget; the vendored `widget/` is not changed here):

- Load the emoji picker's data when the picker opens, not about a second after the widget starts: 467 KB of the 614 KB
  the widget transfers when a visitor only looks at the bar, and 213 ms of blocking time on a mid-range phone.
- `GET /health` on every start costs a REST request (WordPress boot) per page view that reaches the comments; in LOCAL
  mode the site is the API, so the check could be dropped or deferred.
- Locale files load as separate requests (`common`, `profile`, later `notifications`); bundling the visitor's
  language would save round trips.

Plugin:

- Build the remaining services lazily (`Plugin::create()`), and ship the release build with a classmap-authoritative
  autoloader (stage 6.5).
- Consider refreshing a member's activity date at most once a minute instead of on every request.
