# Development reference

The detailed reference for contributors: how each part of the plugin works, where its code is, and what its tests
check. Start with the [README](../README.md) for setup, the test commands and the build.

Decision ids (`D62`, `W20`) and spec references (`specs/<name>.md §n`) in this document and in code comments cite the
maintainers' design notes, which are not published; each comment or section is meant to stand on its own.

## Checks

`composer verify` and `npm run verify` together run everything the CI workflow runs except the version matrix.
Run both before every push. Without Docker, the individual checks also run on the host:

| Command | What it does |
|---|---|
| `composer lint` | PHPCS: PSR-12, `WordPress.Security`, `WordPress.DB`, `WordPress.WP.I18n`, `PHPCompatibilityWP` (PHP 8.0+) |
| `composer lint:guard` | Checks that the ruleset rejects unprepared SQL (`tests/phpcs/fixtures/`) |
| `composer analyse` | PHPStan level 6 with the WordPress extension |
| `composer test:unit` | Unit tests, no WordPress |
| `composer test:integration` | Integration tests; needs a disposable database and WordPress core, configured through the variables documented in `tests/integration/wp-tests-config.php` |
| `composer test:integration:multisite` | The same tests with WordPress in multisite mode (`WP_MULTISITE=1`) |
| `npm run lint:js` | ESLint with the `@wordpress/scripts` configuration |
| `npm run build:check` | Rebuilds the admin app and fails when `build/` differs from the committed build |
| `npm run build:budget` | Fails when the admin app's initial script or a post editor script outgrows its gzip budget |
| `npm run notices:check` | Fails when `THIRD-PARTY-NOTICES.txt` does not match the packages of the last build (`npm run notices` rewrites it) |
| `npm run licenses:check` | Fails when a shipped file is missing from the license inventory (`docs/licenses.md`), a bundled component's license is not one a release may bundle, a source file lacks its `SPDX-License-Identifier: MIT` header, or a license field is not MIT |
| `npm run i18n:check` | Fails when a translation set lacks a key of its English file in one of the 12 languages, or the admin app's English keys and the keys its code names differ ([Translations](#translations)) |
| `npm run test:js:admin` | Unit tests of the admin app's API client, hooks, settings, post form, checklist rules, post list helpers, setup wizard rules and the post editors' summary and save (`tests/js/admin/`, Node's test runner; hooks run on a minimal React stand-in, `tests/js/admin/support/`) |

`wp-env` 12 deprecates the built-in tests environment (`env.tests`), so tests use a second config file started
with `--config`. To test against a WordPress version other than the latest, create the git-ignored
`.wp-env.override.json` (development) or `.wp-env.tests.override.json` (tests), for example
`{ "core": "https://wordpress.org/wordpress-6.6.12.zip" }` (`latest-6.6.zip` is 6.6.0, not the newest 6.6.x).
That is how to reproduce the CI integration jobs on WordPress 6.6 locally: pin the test suite with
`composer update wp-phpunit/wp-phpunit --with 'wp-phpunit/wp-phpunit:6.6.*'`, point `core` at the same version
(`composer show wp-phpunit/wp-phpunit`), start the tests site with `--update`, and restore `composer.lock` afterwards.

## Admin app

The wp-admin screens are a React app ported from the Quelora dashboard, in `admin-app/` (sources in
`admin-app/src/`, build configuration in `admin-app/webpack.config.js`). `npm run build` bundles it with
`@wordpress/scripts` into `build/`: `admin-app.js`, `admin-app.css`, `admin-app.asset.php` (the WordPress scripts it
needs and a version hash) and chunks loaded on demand, and the two post editor entries
(`editor-panel.*`, `editor-metabox.*`, below). `admin-app.js` holds only what the app needs to paint its tab bar
(MUI's core, emotion, i18next and English); each section, each other language, the confirmations and toasts, the
date pickers with date-fns and the charts are chunks loaded when first needed. `build/` is committed, like `widget/`,
so release zips and PHP-only checkouts work without Node: after changing `admin-app/`, run `npm run build` and commit
`build/` with the change. `npm run verify` rebuilds and fails when `build/` is stale, and `npm run build:budget`
(`tools/check-bundle-budget.mjs`, part of `verify`) fails when `admin-app.js` passes 350 KB or an editor script
10 KB, gzip-compressed (about 94 KB and 4 KB today). `npm run start` rebuilds on every change while developing
(unminified; build again before committing).

- React, ReactDOM and the JSX runtime are WordPress's own (WordPress 6.6 or newer), not bundled.
- The app is enqueued only on its page (Quelora → Comments → Dashboard) and renders into `#quelora-comments-root`. Every
  style rule it brings is scoped to that element: MUI's at run time by the emotion cache
  (`admin-app/src/platform/emotion/`), the dashboard's CSS at build time (`admin-app/src/styles/`). wp-admin rules that
  reach into MUI's components are undone in `admin-app/src/styles/wp-reset.css`. Popups render inside the root, above
  the admin bar.
- Translations are the dashboard's i18next JSON files in `admin-app/src/locales/<language>/`, keyed
  `t('<file>.<key>')`; the user's WordPress language picks one of the 12 languages, loaded as one chunk, and Arabic
  and Hebrew are mirrored. Left-to-right content keeps its own direction there: fields and comments take the
  direction of their text, and the charts are drawn left to right. Strings printed by PHP use gettext with the
  `quelora-comments` text domain, and so do the post editor scripts (`wp.i18n`, below). Their template is
  `languages/quelora-comments.pot`: `npm run i18n:pot` regenerates it with `wp i18n make-pot` in the tests site
  (`tools/make-pot.sh`), from the PHP and from `build/editor-panel.js` and `build/editor-metabox.js` (the built
  files, so the JSON files `wp i18n make-json` makes from a translation carry the hash of the script WordPress
  loads). Run it after changing a gettext string and commit the result; see [Translations](#translations).
- Sections are tabs of one page, `admin.php?page=quelora-comments&tab=<slug>`, limited to what the user may do
  (`manage_options` for Settings, Jobs and the setup wizard, `moderate_comments` for the rest). The registry is
  `admin-app/src/app/tabs.js`. The app changes section without a reload and keeps the URL and the browser history in
  step (`admin-app/src/platform/router/`); an opened section the user may not see says so. The WordPress menu has one
  entry, Quelora → Comments (`src/Admin/AdminMenu.php`): Quelora Smart Search adds the same menu and, while both
  plugins are active, moves the entry into its own, for which it relies on the page slugs. The tab bar links the Status
  page, which PHP prints.
- The app calls the admin API, `/wp-json/quelora/v1/admin/…` (`src/Infrastructure/Http/Admin/`, controllers in
  `src/Api/Admin/`), through `admin-app/src/platform/http/` with the REST nonce and the WordPress cookies; the
  modules in `admin-app/src/api/` keep the dashboard's function names and paths. Every request of the namespace needs
  a logged-in user and the nonce, and each route a capability; an expired nonce is refreshed once, an expired session
  shows a notice.
- Confirmations, prompts and notices go through `useConfirm`, `usePrompt` and `useNotify`
  (`admin-app/src/platform/notify/`), which replace the dashboard's SweetAlert2 dialogs. They take text only and
  print it as text, never as HTML; each dialog resolves once (OK, Cancel, Escape or a click outside) and gives the
  focus back to the element that opened it.
- Components shared by the screens are in `admin-app/src/components/Common/` (paginated table, text field, date
  range selector, theme switch) and hooks in `admin-app/src/hooks/` (`usePaginatedList`, `useDebounce`, `usePolling`,
  which pauses while the tab is hidden and never polls more often than every 30 seconds). The plugin serves one
  site, so lists use the constant pseudo-client `local` (`admin-app/src/platform/site.js`).
- The Settings tab (`admin-app/src/pages/SettingsPage.jsx`, panels in `admin-app/src/components/Settings/`) edits
  the site's description, its module settings (`quelora_settings`) and the post defaults (`quelora_post_config`)
  through `GET /admin/user/clients` and `PUT /admin/client/update-cid` (`src/Api/Admin/Settings/`). Every section is
  on the tab, listed in one navigation (Basics; Moderation and security; Rich content; Notifications), and edited
  in place, without a dialog; the open one is in the URL (`&section=toxicity`; none opens the first). The sections
  are one form: switching keeps unsaved values, one Save bar at the bottom of the window saves them all and Cancel
  puts them all back, and leaving the tab with something unsaved asks first. The form rules (defaults, checks before saving, field errors named by the server)
  are in `admin-app/src/hooks/siteConfig.js`, the state in `useSiteConfig`. Secrets reach the browser as `********`;
  sending the mask back keeps the stored value, an empty value clears it and a new value is stored encrypted. The
  moderation and toxicity test dialogs call `POST /admin/client/moderation` and
  `POST /admin/client/local/test-toxicity` with the site's language; both use the stored keys when the form holds
  the mask. Moderators read the site's description only; the settings routes need `manage_options`. The description
  is its own option, `quelora_comments_description`, which falls back to the site title. `docs/settings-wiring.md`
  lists every saved setting with what reads it, or why nothing does and the screen has no field for it;
  `tests/integration/Api/SettingsWiringTest.php` checks that each section reaches its consumer and that the list is
  complete.
- While an essential setup item is missing (the content sources; rules in `setupChecklist.js`), one warning
  (`SetupAlert`) above the settings and on the Dashboard names it, with a link to its section and, on the Dashboard,
  to the setup wizard; nothing is shown once the setup is complete. The optional features' state is in their own
  sections (decision D147; the cloud dashboard's status card is not ported). The Comment defaults section
  (`&section=defaults`) is the post form's tabs in general mode: a save sends the interaction, moderation, limit,
  editing, audio and language sections over the saved post defaults, so the GIF switch and other sections stay as
  they are.
- The post form (`admin-app/src/components/Post/`, rules in `admin-app/src/hooks/postForm.js`, state in
  `usePostForm`) has General, Comments and Advanced tabs; its `editor` variant hides the fields WordPress owns
  (entity, title, description, link, category, tags). It reads a post with `GET /admin/client/post/local/<entity>`
  and saves with `PUT /admin/client/upsert-post` (`src/Api/Admin/Posts/`): both need `edit_posts`, and `edit_post`
  on the WordPress post the entity belongs to. A post stores only the settings that differ from the site's post
  defaults; the widget gets the defaults with the post's own settings over them.
- The setup wizard (`tab=setup&step=<1-4>`, `admin-app/src/components/Setup/`, rules in `setupWizard.js`) has four
  steps: Basics (the site name, pre-filled with the saved one or the site title; the address and the language are
  WordPress's and only shown), Authentication (commenters sign in with their WordPress account: it shows the login
  screen and whether visitors may register, and saves nothing), Selectors (the anchors the plugin places, the
  default, or the theme's CSS selectors from a WordPress preset) and Done. Finishing the selectors step saves the
  name and the placement with `PATCH /admin/client/local/quick-setup` (`manage_options`, `src/Api/Admin/Settings/`).
  The step is in the URL, so a reload or the browser's back and forward keep it, and Back and Next keep what was
  entered. A site is *configured* unless it waits for the wizard (`src/Infrastructure/Settings/SetupState.php`): the
  plugin adds the option `quelora_comments_setup_pending` when it creates the schema of a site that never had one (a
  new installation, or a new site of a network) and the wizard's save deletes it. Sites installed before the wizard
  existed have a schema and never get the option, so updating the plugin does not send them to the wizard. The
  bootstrap object carries the state (`configured`); while it is false, an administrator gets the wizard, without the
  tab bar, whatever section the URL names; moderators are never sent there. Afterwards the wizard opens from a link
  on the Settings tab.
- A post's comment settings are also in the post editors (`src/Admin/Editor/PostEditor.php`, scripts in
  `admin-app/src/entries/editor-*` and `admin-app/src/editor/`), for posts of the types that take comments and users
  who may edit the post. The block editor gets a panel in the post's settings, titled "Comments" as the meta box is,
  made of WordPress components: a "Show comments" switch bound to WordPress's "Allow comments" (which decides
  whether the post shows Quelora, and is saved with the post), a summary of the post's settings and a "Comment
  settings…" button. The classic editor gets a meta box with the
  same three, whose switch mirrors the Discussion box's checkbox. The button opens the post form, `editor` variant,
  in a dialog that saves at once with `PUT /admin/client/upsert-post`, without the editor's Update button. The
  dialog, MUI and the translations are a chunk (`build/editor-dialog.*` and the chunks it shares with the app)
  that loads on the first click; the editor scripts themselves are about 8 KB. The dialog renders in its own React
  root on a `#quelora-comments-root` element appended to `<body>`, with WordPress's React, so the app's scoping
  applies and its layer covers the editor's header and the admin bar. Their summary strings are translated with
  WordPress's own `wp.i18n` (`quelora-comments` text domain, `languages/`), the dialog with the app's files. A
  draft's settings can be saved before it is published: the first save creates its Quelora post, linked to the
  draft, and publishing it completes that post (its address, title and content) and keeps the settings.
- The Posts tab (`admin-app/src/pages/PostsPage.jsx`) lists the site's posts with `GET /admin/client/posts`: search
  (reference, title, description, category, tags), category filter, sort by column and pages (the route also takes
  a creation date range and the post settings as filters, and pages of at most 100). Edit opens the post form for the post; View opens its comments view. The Trash
  tab (`TrashPage.jsx`) lists the trashed posts with the same route. Both, and `PATCH /admin/client/trash` and
  `PATCH /admin/client/restore` (`src/Api/Admin/Posts/`), need `moderate_comments`. Following decision D9, the
  Quelora trash hides a post's comments and counters from the widget and leaves the WordPress post as it is; a
  post trashed in WordPress is in the Quelora trash too, and comes back only with the WordPress post: the restore
  route answers 409 for it. A post whose WordPress post was deleted can be restored.
- A post's comments (`tab=posts&view=comments&post=<_id>`, `admin-app/src/pages/PostCommentsPage.jsx`) lists its
  visible comments, newest first, each with its two newest replies, with `GET /admin/client/posts/<_id>/` (search,
  author and pages), with the post's comment settings above. This search, like those of the Users tab and of a
  profile's lists in the widget, takes any text (accents, typographic quotes, emoji) and ignores case and accents:
  the text reaches the database hex-encoded (`src/Infrastructure/Database/Repository/SearchText.php`), because wpdb
  refuses non-ASCII text in a query on the plugin's tables. Delete hides the comment with
  `PATCH /admin/client/comments/<id>/hide` and Ban user bans its author with `PATCH /admin/client/users/<author>/ban`
  (`/unhide` and `/unban` undo them; `src/Api/Admin/Moderation/`, `src/Api/Admin/Users/`, rules in
  `src/Domain/Moderation/`). All need `moderate_comments`. A hidden comment leaves the widget, the author's activity
  and the counters as if its author had deleted it, or stays as "removed" while it has visible replies; showing it
  again does not mark it edited. Each invisible comment records who removed it (`quelora_comments.hidden_by`,
  `author` or `moderator`, added by migration 2, which marks comments already invisible as deleted by their author):
  `/unhide` only undoes a moderator's hide and answers 409 `Comment deleted by its author` otherwise, so a comment
  its author deleted never comes back from the admin. A banned member cannot comment, reply, edit, like or report until unbanned; what
  they wrote stays. User names and comments that contain markup show as text, in the confirmations too
  (`admin-app/src/components/Moderation/moderationText.js`).
- The Reports tab (`admin-app/src/pages/ReportsPage.jsx`) lists the pending reports, most reported or most recent
  first, with `GET /admin/client/reports`: the reported comment or profile, its post, the number and types of reports
  and the date. A report is resolved, with an optional reason of at most 300 characters, with
  `PATCH /admin/client/reports/<id>/resolve`, which leaves the comment and its author as they are; the row's other
  actions hide or show the comment, ban or unban its author and open the comment in its post's comments. An
  invisible comment comes with `hiddenBy`; one its author deleted shows as deleted, without "unhide". Both routes
  (`src/Api/Admin/Moderation/ReportsController.php`) need `moderate_comments`. A report whose post and reported
  profile are both gone is not listed.
- The Users tab (`admin-app/src/pages/UserPage.jsx`) lists the site's members, the profiles of its WordPress users
  (not those of deleted users), with `GET /admin/client/users`: search
  on the user name and the first and last names, sort by date, name, comments or likes, and pages. Each row shows the
  member's names, e-mail address, counters, ban state and join date, and bans or unbans them (the routes of the post
  comments view, so a ban made there shows here). Its modal
  (`admin-app/src/components/User/UserCommentsModal.jsx`) shows the member's comment statistics over a date range
  with `GET /admin/client/users/<author>/stats` (totals and a chart per UTC day; in real-time mode they refresh every
  30 seconds while the browser tab is visible) and their comments, hidden ones included, with
  `GET /admin/client/users/<author>/comments-list` (search and pages); a comment opens its post's comments. The
  routes (`src/Api/Admin/Users/`) need `moderate_comments` and answer the profile without its password, tokens or
  push keys. The chart uses recharts (MIT), loaded with the Users tab only.
- The Dashboard tab (`admin-app/src/pages/Dashboard.jsx`, components in `admin-app/src/components/Dashboard/`)
  shows the site's totals and its likes, shares, comments and replies per hour over a date range, today by default,
  with `GET /admin/stats/get`. The Analytics tab (`AnalyticsPage.jsx`) has two sections that share one date range:
  post analytics (`&section=posts`, `GET /admin/stats/get/posts/list` and `GET /admin/stats/get/post/<entity>`: the
  posts created in the range and the hourly interactions of up to five compared posts) and moderation analytics
  (`&section=moderation`, `GET /admin/stats/get/moderation-analytics`: the language models' token usage). The chart
  rules are in `statsData.js`. In real-time mode the screens refresh every 30 seconds while the browser tab is
  visible. The routes (`src/Api/Admin/Stats/`) need `moderate_comments`. The plugin keeps no hourly counters: the
  hours are counted from the stored comments, likes and shares (`HourlyActivityQuery`; a like taken back is no
  longer counted, and `likesRemoved` is always 0), indexed by `created_at` (migration 3). A range longer than 366
  days is cut to its last 366. Token usage is kept per UTC day, provider, model and task in the
  `quelora_comments_token_usage` option for 400 days (`src/Domain/Moderation/TokenUsage.php`); the AI moderation
  records it after every request that reports tokens. There is no geographic data and no map.
- The Jobs tab (`admin-app/src/pages/JobsPage.jsx`, components in `admin-app/src/components/Jobs/`) lists the
  plugin's background jobs with `GET /admin/jobs`: the daily activity purge, which a switch turns off and on
  (`PATCH /admin/jobs/activity-purge`; off, its WP-Cron event is removed and the `quelora_comments_jobs` option
  remembers it), and the posts backfill, which the plugin queues itself and the screen only runs. "Run now"
  (`POST /admin/jobs/<key>/trigger`) puts one run of the job in the queue and asks WP-Cron to run the queue at its
  next spawn; the request does no other work. The execution log (`GET /admin/jobs/logs`, filters by job and status,
  pages) shows the queue's runs, newest start first, kept seven days; the start of a run is stored by migration 4. The
  routes (`src/Api/Admin/Jobs/`) need `manage_options`. Schedules are WP-Cron recurrences and cannot be edited; no job
  has parameters, so the parameters dialog never opens.
- With `WP_DEBUG` on, a Components tab shows a sample of every MUI component the screens use, the dialogs, the
  shared components and the post form in both variants, to check the styles
  (`admin-app/src/pages/KitchenSinkPage.jsx`).

## End-to-end suite

`tests/e2e/` drives the widget, the loader and the public API together in Chromium with Playwright. It is too slow
for `npm run verify`; run it before a release or after a change to the front end, the widget build or the routes the
widget calls. Install the browser once with `npx playwright install chromium` (on a fresh Linux machine also
`sudo npx playwright install-deps chromium` for its system libraries).

- `npm run test:e2e` starts the tests site if needed and runs the suite against it (latest WordPress).
- `npm run test:e2e:min` starts the temporary site of `.wp-env.min.json` (PHP 8.0, WordPress 6.6.12, port 8891),
  runs the suite and stops the site, also on failure (`tests/e2e/run-min.sh`).
- Arguments after `--` go to Playwright. While working on a change, run only the specs it concerns:
  `npm run test:e2e:spec -- tests/e2e/admin-jobs.spec.mjs` (several files, or `-g <title>`, also work), or on
  WordPress 6.6 `npm run test:e2e:min -- --no-deps --workers=1 tests/e2e/admin-jobs.spec.mjs`. `test:e2e:spec`
  adds `--no-deps --workers=1`: without them, a spec of the `global-state` project (below) first waits for the whole
  `parallel` project, which Playwright runs in full for its dependents. Run the full checks once, on the final
  commit: `composer verify`, `npm run verify`, then `npm run test:e2e` and `npm run test:e2e:min`.
- Spec files run in parallel, four at a time (`QUELORA_E2E_WORKERS`), each in one worker with its tests in order.
  Tests that change or read what the whole site shares are tagged `@global-state` (`GLOBAL_STATE` in
  `tests/e2e/lib/site.mjs`): the settings, setup wizard, setup alert and post form, jobs and analytics screens, the
  scenario's run with services, the widget's feature switches (which turn following off and on), and the page and
  listing checks, which read the run's post and the default
  category's archive. They form the `global-state` project, which runs one test at a time after the `parallel`
  project has finished, and not at all when a test there fails. The tests that change an administrator's language
  or color scheme do it on administrators of their own (`admin-prefs`, `admin-rtl`), and logins of one user take
  turns (a lock file per site and user): WordPress keeps a user's sessions in one meta value, which two logins at
  once can each overwrite without the other's session.
- WP-CLI runs through `docker exec` in the environment's `cli` container, found by the name wp-env gives it
  (`tests/e2e/lib/site.mjs`), and through `npx wp-env run cli` when no running container has that name.
- Results go to `tests/e2e/.results/` for the tests site and `tests/e2e/.results-<variant>/` for another wp-env
  config (`.results-min/` for `.wp-env.min.json`), so the suites of both sites can run at the same time.
- Other sites: `QUELORA_E2E_URL` and `QUELORA_E2E_WP_ENV` (its wp-env config) select them, and
  `QUELORA_E2E_WP_CWD` the folder WP-CLI runs in when `tests/` is not inside the plugin's folder (a site where the
  release zip was installed: `npm run test:release:min` and `test:release:latest`, see the README).
- `npm run test:perf` measures a post's Core Web Vitals, requests, bytes and database queries with and without the
  plugin on the tests site (`tests/perf/`, same global setup); `docs/performance.md` holds the method, the results
  and the query budgets that `tests/integration/Performance/` enforces.

The global setup creates the subscribers `quelora-e2e-a` and `quelora-e2e-b`, the administrators
`quelora-e2e-admin`, `quelora-e2e-admin-prefs` and `quelora-e2e-admin-rtl` and the editor `quelora-e2e-moderator` (once; their password is new on every run), a new post per
run, marks the site as set up, gives the users' widget the language a new profile gets, turns avatars off and
installs a must-use plugin that turns off WordPress's emoji script, because every test
fails on a request to a host other than the site's. The teardown removes the must-use plugin and
turns avatars back on; users and posts stay for inspection. The scenario: A logs in and comments, B replies with a
mention, likes, reports and bookmarks, A reads the notifications, edits within the window and deletes, including a
comment with a reply, which stays as a placeholder over the reply. The scenario runs a second time, on a post of its
own, with the outside services turned on through the admin API (`tests/e2e/lib/services.mjs`): a Turnstile captcha
with Cloudflare's test keys, Detoxifi scoring and AI moderation (through WordPress's AI Client, with a provider
that lives in the tests; on a WordPress older than 7.0 the model is not asked). Every comment then passes the
captcha and is scored and moderated; a toxic text and one the model rejects are not published and the widget shows
why; the reply
and the mention reach A by e-mail when the job queue runs, and B, who acted, gets none; a comment sent without a
captcha token is refused. Nothing leaves the machine: the must-use plugin answers each provider with the recorded
answers of `tests/fixtures/`, lists the requests and catches every e-mail (`pre_wp_mail`) in options the test reads,
and the test serves the browsers a stand-in for Turnstile's script. The suite also checks that anonymous visitors
make no token request, that the plugin's part of the page and of an archive is the same for every visitor, that an
archive shows the listed posts' counters from one stats request and, when it lists more than 40 posts, anchors only
the first 40 (the most one stats request accepts), that sharing a post from an archive shares the post's
permalink rather than the archive, that the anchor reserves the interaction bar's
height and nothing inside the bar moves as it renders (no layout shift), that a failed write is not sent again, that
the widget requests nothing until the visitor nears the comments of a long post, that the emoji picker loads from the
site alone, that the widget shows none of the features `/config` switches off (decision D89: no microphone, password
section or "Remember my session", and a link to the WordPress profile screen in the profile form; with following
turned off in the settings, no Follow button, Followers or Following tab, "Pending requests" or "Search accounts",
all of which come back when it is turned on) and shows a GIF comment's preview in the profile as an image, that two
members of the test's own follow each other in the widget (`followers.spec.mjs`: A asks from B's profile, B approves
under "Pending requests", A's button says Following and both counts show it, A unfollows, and B's block ends the
follow), and that
a post's page carries its latest comments as escaped text (the ones the API shows a guest) that a browser without
JavaScript shows and that stay hidden while the widget works as before. `admin.spec.mjs`, `admin-components.spec.mjs`,
`admin-settings.spec.mjs`, `admin-post-form.spec.mjs`, `admin-posts.spec.mjs`, `admin-post-comments.spec.mjs`,
`admin-reports.spec.mjs`, `admin-users.spec.mjs`, `admin-analytics.spec.mjs`, `admin-jobs.spec.mjs`,
`admin-setup.spec.mjs`, `admin-editor.spec.mjs`, `admin-keyboard.spec.mjs` and `admin-rtl-dark.spec.mjs` check the
admin app: no console error or request
to another host, wp-admin's styles unchanged around it, popups inside its root and above the admin bar, dark mode,
dialogs and notices that print markup as text and give the focus back, the shared table (sort, search, pages),
three languages (Hebrew mirrored), the sections and menu entries of an administrator and of a moderator,
sections that survive a reload and follow the browser's back and forward, and the settings: sub-tabs in the URL, a
save that survives a reload, the messages of an empty selector, the provider test dialogs and a field error named by
the server, the setup alert and its links, a comment defaults save that keeps the GIF switch, the post
form's tabs in both variants, and the posts and trash screens: filters, sort and pages sent to the API, the post
form and comments view of a row, a post to the trash and back, a post in the WordPress trash that the screen does
not restore, and a post's comments: replies, search, a comment hidden and its author banned (who then cannot
comment), with a user name and a comment holding markup shown as text, and the reports: a comment and a profile
reported by a member, hidden and shown, their author banned and unbanned, opened in the post's comments and
resolved with and without a reason, with markup shown as text in the rows and the confirmations, and a reported
comment its author deleted, which the screen does not offer to show again, and the users: a member found by name,
banned and unbanned from the list, a ban from a post's comments shown in the list, the modal's statistics and
comments with a comment opening its post, and statistics that refresh only in real-time mode while the browser tab
is visible, and the statistics: the dashboard's cards and charts for a member's comments, like and share, a new date
range loaded again, a post listed and compared in post analytics, a range kept across the analytics sections, and
recorded token usage in moderation analytics, with no map code loaded, and the jobs: a switch that survives a reload
and removes the purge's WP-Cron event, and a run started by hand that WP-Cron runs (the test calls `wp-cron.php`
itself, since the spawn cannot reach the site from inside its container) and the log shows, and the setup wizard on a site waiting for it: an administrator sent there from another section,
values kept by Back and Next, the step kept by a reload and the browser's history, a save that lands on the
dashboard, and a moderator who is never sent there, and the post editors: the block editor's panel and the classic
editor's meta box (opened with `quelora-e2e-classic` in the address, which the must-use plugin turns into the classic
editor), with no dialog code downloaded before the button is clicked, the dialog over the editor's header and the
admin bar, a save that needs no Update on a new draft, kept when the draft is published, and on a published post,
and the switch bound to "Allow comments", and the keyboard alone: wp-admin's skip link to the tab bar, whose tabs
move with the arrows, Home and End and open with Enter or Space, the post form's dialog that keeps the focus inside,
closes with Escape and gives the focus back, a confirmation that focuses its safe answer, a table sorted and resized
from its header and page-size select, a help popover, and a name on every icon-only control, and, with DOM checks
rather than screenshots, every screen in dark mode with no text under a 3:1 contrast and every screen in Arabic and
Hebrew mirrored without overflowing, with fields, comments, the checklist's score and the charts in their own
direction. A step blocked by a widget defect is
marked `test.fixme` with the widget source reference. Failures leave screenshots and traces in `tests/e2e/.results/`
(`tests/e2e/.results-min/` on WordPress 6.6; `npx playwright show-trace <file>`).

## Minimum-version environment

`tests/compat/docker-compose.yml` runs PHP 8.0 + WordPress 6.6 with MySQL 5.7 or MariaDB 10.3.
`tests/compat/smoke.sh` (`npm run verify:compat`) brings it up for each database in turn, updates WordPress to the
latest 6.6.x (the PHP 8.0 images stop at 6.4.x), activates and deactivates the plugin, fails on any PHP notice, and
removes the containers and volumes. Pass database images to test only some of them:
`bash tests/compat/smoke.sh mariadb:10.3`.

## Toxicity scoring

With toxicity on in the settings and a key or a URL for Detoxifi, every new comment, reply and edit
on a post whose toxicity filter is on (the default) is scored before it is stored (`src/Domain/Moderation/Toxicity/`:
Detoxifi, through `wp_remote_post`; Google's Perspective API, the original's default, ended on 2026-12-31, and a
configuration that still names it scores nothing). A score at or above its threshold refuses the text with the
original 500 `Your comment has been blocked due to inappropriate content.`; an accepted text keeps its `toxicity`
score and the six scores in `quelora_comments.toxicity_score` and `toxicity_scores` (local columns, never in an API
answer). When the provider fails (no key, timeout, HTTP error, unreadable answer) the comment is accepted unscored,
as the original did, and one line naming the provider's failure (no text, author or key) goes to the PHP error log;
a provider the plugin does not know refuses the comment with `Error analyzing toxicity`. Providers get 5 seconds,
adjustable with the `quelora_comments_toxicity_timeout` filter (1 to 10 seconds). The settings test reports a
provider failure as no scores ("Test Failed"). The key travels in the `Authorization` header,
never in the URL (finding S-13), so no proxy or server log on the way records it. A stored key is never sent to a URL it was not
saved with (finding S-12): saving the settings, the provider test, and in cloud mode the cloud's settings and test
refuse a masked key (`********`) whose provider URL changed with 400 `Enter the API key again to use it with a new
URL.`, and the settings screen empties the key field when its URL changes (`SecretEndpoints`; the Giphy key and its
search and trending URLs alike). Tests replay the provider's answers from `tests/fixtures/toxicity/` and never reach
them.

## LLM moderation

The model is asked through WordPress's own AI Client (`wp_ai_client_prompt()`, WordPress 7.0 or later;
`src/Integrations/AiClient/WordPressAiClient.php` behind the `AiClient` interface of `src/Domain/Moderation/Llm/`).
The plugin has no AI provider, no AI key and no AI address of its own (WordPress.org review of 2026-12-27): the site
owner sets a provider up in Settings → Connectors (`wp-admin/options-connectors.php`), and the request goes to the
provider the AI Client chooses among those that generate text. The stored `moderation` module keeps the shape of
Quelora Cloud's document, so `provider` is still there and selects nothing; an `apiKey` is never stored: it is
dropped on save and on import from the cloud, and migration 14 (`DropModerationApiKey`) deletes the one an earlier
version stored.

With moderation on in the settings, every new comment, reply and edit on a post whose content moderation is on is
sent to the model before it is stored. The prompt is the site's (the settings screen's default when empty), every
`{text}` replaced by the comment, followed by the post's own rules as `\nAdditional rules for this article: …` when
the post has some. The model is asked for a structured verdict,
`{"verdict": "Comment Approved" | "Comment Rejected", "reason": "…"}`, through a system instruction and a JSON
response with a schema (`VerdictFormat`); the bare phrase `Comment Approved` or `Comment Rejected` is also accepted,
anything else is no verdict. A rejection refuses the text with the original 500 and the model's reason as the message
(or `Comment Rejected` when it gave none). Without a verdict (the provider's error, a timeout, an unreadable answer)
the comment is accepted and one line naming the failure (no text, author, key or provider message) goes to the PHP
error log; with "Reject comments without a verdict" (`moderation.failClosed`) it is refused with
`Error analyzing moderation` instead. An edit's permission and time limit are checked before the model is asked.

Where the AI Client cannot answer, the text passes unchecked: it is not a failure, so nothing is logged and
`failClosed` does not apply. The states (`AiClient`): `needs_wordpress` (WordPress older than 7.0), `disabled` (AI
turned off: `WP_AI_SUPPORT` or the `wp_supports_ai` filter), `no_provider` (no provider with text generation and
JSON output set up) and `prevented` (the `wp_ai_client_prevent_prompt` filter). The settings screen shows the state
(`GET /admin/settings/ai-moderation`, `manage_options`), with a link to Settings → Connectors when no provider is set
up, and Quelora → Comments → Status says when AI moderation is on but nothing can answer. `ModerationSettings::active()`
is the cheap check the widget's configuration uses: the module is on and the AI Client exists with AI turned on.

Parameters come from `configJson`: `max_tokens` (1000 by default), `timeout` in milliseconds (5000 by default, at
most 10 seconds: a visitor waits for the answer) and, optionally, `model`, the Model field: the model the AI Client
is asked to prefer; when the site has no such model, or the field is empty, the AI Client chooses. A request is sent
once. The tokens of every answered request are counted per UTC day under the provider and model the AI Client
reports, and each request sent counts as one call of the Usage tab. The settings test
(`POST /admin/client/moderation`) asks the site's real provider with the unsaved form and shows its verdict and
reason, or `Error moderating with the provider.` followed by what went wrong; when nothing can answer, the answer
says so and carries `unavailable` with the state. The integration tests run against the real AI Client of the
WordPress under test with a provider that lives in the tests
(`tests/integration/Integrations/AiClient/FakeAiProvider.php`); the end-to-end site sets the same provider up, and
the integration bootstrap fails any request a test did not answer, so no test can reach the network.
On a WordPress without the AI Client (the oldest supported, 6.6, is one of CI's) the tests that ask a model skip
themselves (`FakeAiProvider::available()`), and `AiModerationWithoutAiClientTest` and
`LlmModerationWithoutAiClientTest` run in their place: the state is `needs_wordpress`, nothing is asked and comments
pass unchecked. The provider's class for the AI Client's registry is `RegisteredFakeAiProvider`, apart from
`FakeAiProvider` so that such a WordPress never loads a class of the AI Client's SDK.

## Disallowed comment keys

WordPress's Disallowed Comment Keys (Settings → Discussion) apply to Quelora comments as they apply to native ones
(decision D82, `src/Domain/Moderation/DisallowedKeys.php`): every new comment, reply and edit is checked by
WordPress's own `wp_check_comment_disallowed_list()` right after the banned words, so the site's list, WordPress's
matching rules (each line, trimmed, is a case-insensitive substring of any field; blank lines and `0` are skipped;
accents are matched as written) and any plugin hooked to its `wp_check_comment_disallowed_list` action apply
unchanged. The fields are those WordPress checks for a logged-in commenter: the author's name as their comments show
it (first and last name, else the handle), the e-mail address of their WordPress account, the text, and the client's
address (the one the rate limits count) and user agent; the URL is empty, as Quelora comments carry none. An edit is
checked with its author, the only one who can edit it, and the edit request's address and user agent. As in
WordPress, the site's moderators (`moderate_comments`) and the author of the commented post are not checked. A match
refuses the text with the original 500 `Your comment has been blocked due to inappropriate content.`, the banned-words
message; native WordPress moves such a comment to the trash, but Quelora has no trash for refused text. The check is
local and runs before Akismet, toxicity and LLM moderation, so a listed text never leaves the site, and before an
edit's permission and time limit, as the banned words do. An empty list refuses nothing.

## Akismet

When the site runs the Akismet plugin with an API key, every new comment and reply is sent to Akismet's `comment-check`
before it is stored (`src/Domain/Moderation/Akismet/AkismetSpamFilter.php`), through the Akismet plugin's own
`Akismet::http_post()`, so the request uses the site's key and Akismet's transport. Without the plugin, or without a
key, nothing is asked and there is nothing to set up. The check runs after the local checks (length, banned words,
disallowed comment keys), so a text they refuse never leaves the site, and before toxicity and LLM moderation, so spam
spends no provider request or tokens. Edits are not checked, as Akismet does not check edits of native comments. The
request carries what Akismet sends for a native comment, and no more: the site's address (`home`), locale and charset,
the client's address (the one the rate limits count), user agent and referrer, the post's permalink, `comment_type`
`comment` or `reply`, the author's name as their profile shows it (first and last name, else the handle) and the text;
`is_test` is added when `AKISMET_TEST_MODE` is on, as Akismet does. A spam answer (`true`) refuses the text with the
original 500 `Your comment has been blocked due to inappropriate content.`, the message banned words and toxicity
already use, so the widget needs no new string. Any other answer (a network error, a key Akismet rejects, an answer that
is not `true` or `false`) accepts the comment and writes one line naming the failure (no text, author or key) to the PHP
error log; `moderation.failClosed` is the language model's setting and does not apply. Integration tests use an
`Akismet` stand-in (`tests/integration/akismet.php`) in test mode and answer its requests as Akismet's test mode does
(the author `akismet-guaranteed-spam` is spam); nothing reaches Akismet.

## Captcha

With the captcha on in the settings (Settings → CAPTCHA: Cloudflare Turnstile or classic Google reCAPTCHA v3, a site
key and a secret key), every new comment and reply needs a token in the `X-Captcha-Token` header, which the widget
gets from the provider's script and sends when `captcha.enabled` is true in `/config` (`src/Integrations/Captcha/`).
`/config` carries only `enabled`, `provider` and `siteKey`; the secret key stays encrypted in `quelora_settings` and
is only sent to the provider's `siteverify` endpoint (`wp_remote_post`, a form with `secret`, `response` and
`remoteip`). `remoteip` is the address the rate limits count (`REMOTE_ADDR`, or the `quelora_comments_client_ip`
filter behind a trusted proxy), never a client header. Without a token the request gets the original 400
`{"message":"CAPTCHA token is required"}`; a token the provider refuses gets 403 (decision D5, the original's 401
would log the widget out) `{"message":"CAPTCHA verification failed","error":"…"}` with the provider's error codes
(`invalid-input-response`, `timeout-or-duplicate`, …). reCAPTCHA answers below the minimum score, 0.3 by default
(adjustable from 0 to 1 with the `quelora_comments_recaptcha_min_score` filter), are refused with `low-score`; the
action is not checked. The `hostname` of a reCAPTCHA or Turnstile answer must be the host of the site's home or
WordPress address (finding S-18), or one added with the `quelora_comments_captcha_hostnames` filter (a list of
host names, compared without case); another host is refused with `hostname-mismatch`, and an answer without a
`hostname` is not compared. The check fails closed: without a secret key (or with one that cannot be decrypted) the
error is `<provider> secret key is required.`, and without a verdict (timeout, HTTP error,
unreadable answer) `<provider> verification failed`; both write one line naming the failure (no token, key or
address) to the PHP error log. Providers get 5 seconds, adjustable with the `quelora_comments_captcha_timeout` filter
(1 to 10 seconds). Edits, likes and the other routes are not checked, as in the original. Tests replay the providers'
answers from `tests/fixtures/captcha/` and never reach them.

The bundled widget shows the server's message when a comment or reply is refused (the counter does not change and
the text goes back to the input), with its own translated message when the captcha fails. For `recaptcha` the plugin
sends the widget `provider: "recaptcha_v3"`, so it loads Google's classic v3 script (`api.js`) and its tokens are the
ones classic siteverify accepts.

## GIF search (Giphy)

GIFs are off until an administrator turns them on in the settings (Settings → GIF: the switch, which is the post
default `postConfig.comments.allowGif`, and the site's own Giphy key; decision D35). The plugin has no key of its own:
`/config` sends `comments.allowGif: true`, and the bundled widget shows its GIF button, only while the switch is on
and a key is stored (and can be decrypted). The key stays encrypted in `quelora_settings`, is never in `/config`, the
page or an answer, and is only sent to Giphy (`src/Integrations/Giphy/`, `src/Api/Public/GiphyController.php`).

The widget's picker calls `GET /giphy/search?q=<text>&offset=<0|40|80>` and `GET /giphy/trending?offset=<0|40|80>`,
which answer `{"gifs":[{"id","url","title"}],"hasMore":bool}` as the original did: the text is trimmed, lowercased
and cut at 100 characters, Giphy gets `api_key`, `q`, `limit=40`, `offset`, `rating=g` and `lang=en` (no `q` or
`lang` for trending), items without an id, images or preview URL are dropped, and `hasMore` is true for a full page
before the third. Only these three fields of each item are returned, the preview URL without any `api_key`
parameter, and an item that still names the key is dropped. Errors keep the original bodies: 400 `Missing required
query parameter: q` and `Invalid offset. Allowed values: 0, 40, 80`, 503 `GIF service unavailable` without a key,
502 `Failed to fetch GIFs` / `Failed to fetch trending GIFs` when Giphy gives no usable answer (one line naming the
failure, never the key, URL or search text, goes to the PHP error log). New: while the switch is off both routes
answer 403 `{"error":"GIF service disabled"}` without asking Giphy, so the key and its quota serve only a site that
offers GIFs. The routes have the original's global and strict rate limits, counted per address in a persistent object
cache (decision D70) or, without one, in the `quelora_rate_events` table (decision D88), and need no login.

Pages are cached in transients for the original's times, one hour for a search and 15 minutes for trending, per
text (as its MD5) and offset (`quelora_giphy:search:<md5>:offset:<n>`, `quelora_giphy:trending:offset:<n>`);
failures are not cached. Without a persistent object cache each cached page is an expiring row of the options table,
which WordPress removes daily. Giphy gets 5 seconds, adjustable with the `quelora_comments_giphy_timeout` filter (1 to
10 seconds). Custom endpoints in the settings (`searchUrl`, `trendingUrl`) are honored as in the original, for a
Giphy-compatible service, but only as https URLs (an http one answers 502 and is logged, as it would carry the key in
clear text); requests go through `wp_safe_remote_get`, which refuses private and loopback hosts (the
`http_request_host_is_external` filter can allow one), and follow no redirect. The browser loads the GIF images
themselves from Giphy's servers (`media*.giphy.com`): the picker shows the returned preview URLs, and comments render
`![GIF](giphy|<id>)` as `https://media.giphy.com/media/<id>/giphy.gif`.

GIFs off (decision D132): while the switch is off or no key is stored, or the post's own `comments.allowGif` is not
true, a new comment, reply or edit whose text holds a GIF in any form the widget renders (the notation, a
`media.giphy.com` URL or a `giphy.com/gifs|stickers` page, `GifTokens`) answers 403 `{"message":"GIFs are not allowed
for this post."}`, before the banned words and any provider. Stored comments keep their text; the bundled widget
renders and previews their GIFs only while `comments.allowGif` is on, and a `[GIF]` label otherwise, so a reader's
browser loads nothing from Giphy.

Tests replay Giphy's answers from `tests/fixtures/giphy/` and never reach it.

## Translation and language detection

Readers can have a comment translated into their language (decision D83) once an administrator sets up a translation
provider (Settings → Translation: Google Translate, the site's own Cloud Translation API key, enabled) and a
post asks for it (`language.auto_translate`, a comment default and a per-post setting). `GET /posts/stats` sends the
widget `language.auto_translate: true` only while both hold, so the bundled widget shows its Translate link only when
the route can answer. The keys stay encrypted in `quelora_settings` and are never in `/config`, the page or an answer
(`src/Integrations/Translation/`).

`GET /comments/{entity}/comment/{comment}/translate` (login required) answers `{"translation":"<plain text>"}` in the
reader's language: the language their widget shows (`settings.interface.defaultLanguage` of the profile), else the
profile's locale, else the language a new profile gets, always two letters. Google gets `{q, target, format: "text"}`
at `https://translation.googleapis.com/language/translate/v2`, with the key in the `X-Goog-Api-Key` header (never in
the URL); the original's `&amp; &quot; &#39; &lt; &gt;` are decoded once, and the answer is cleaned like a comment's
text (no tags, no control characters), so it is always plain text, which the widget shows as text. Each translation
is stored in `quelora_comment_translates` (migration 6), one row per comment and language, and served from there
afterwards without asking Google; an edit or the author's delete clears the comment's rows, and an opted-in uninstall
drops the table. Errors: 400 `Invalid comment ID.`, 404 `Comment not found.` (also for a deleted or hidden comment,
whose text the original would still translate), 503 `Translation is not available.` without a provider set up, and
500 `{"error":{"message":"Translation failed.","status":500}}` when Google gives no usable answer (nothing is stored;
one line naming the failure, never the key or the text, goes to the PHP error log). Google has 5 seconds, adjustable
with the `quelora_comments_translation_timeout` filter (1 to 10 seconds).

Language detection (Settings → Translation → Language detection: the Detect Language API or Google Translate, with its
own key, enabled) labels each new comment, reply and edit of a post with `language.auto_translate` on with the detected
language, after the other checks accepted it; otherwise a comment carries the site's language (decision D13). The
Detect Language API is asked at `https://ws.detectlanguage.com/v3/detect` (`Authorization: Bearer <key>`), Google at
`.../language/translate/v2/detect`. Detection fails open: a timeout (3 seconds by default, the
`quelora_comments_language_detection_timeout` filter), an HTTP error or an unreadable answer accepts the comment with
the language `un` and logs one line without the key or the text. Tests replay the providers' answers from
`tests/fixtures/translation/` and never reach them.

## Email notifications

Members get an e-mail when someone replies to their comment, mentions them with `@name`, or comments on a post they
wrote (decision D67); likes and their own actions send nothing, nor does anything from a member they blocked
(`src/Domain/Notifications/Email/`). The comment request only queues a `notification-email` job with ids; the queue
runner (WP-Cron, every minute) renders and sends it with `wp_mail()`, so the site's mailer and its SMTP plugins apply,
and a mailer that refuses it is retried after 1 and 2 minutes, then failed (the jobs screen shows the error, never an
address or text). The member's profile settings decide: nothing is sent while `notifications.email` or
`notifications.comments` is off, both read again when the job runs, nor to a member without a WordPress account.

The texts are the original's server locale files, shipped as they were in `languages/quelora/` (12 languages, English
as fallback), in the recipient's language: their widget language, else their account's, else the site's. Values from
members are escaped and names are in `<strong>` (decision D33); the template's own strings ("Unsubscribe", the
copyright line) are gettext strings of the plugin's text domain. The sender is WordPress's address with the site's
name, unless a plugin already chose a name. The button opens the comment on the post's page (`#QUELORA-Q-…`).

Every e-mail carries an unsubscribe link (also as `List-Unsubscribe`, with one-click `List-Unsubscribe-Post`):
the home URL with `quelora_unsubscribe=<profile id>&quelora_sig=<HMAC-SHA256>`, keyed from the WordPress `auth` salt.
Opening it asks for confirmation; the confirmation (or a mail client's one-click POST) turns `notifications.email`
off, without a login. A wrong signature is refused before any lookup, and a signed link answers the same whether the
member exists or not. Rotating the salts invalidates the links of e-mails already sent.

New followers, follow requests and approved requests are e-mailed too (see Followers), under the member's
`notifications.newFollowers` setting instead of `notifications.comments`. These e-mails have no button: the widget has
no address that opens a profile. When the job runs, nothing is sent if following was turned off or the follow, the
request or the approval no longer holds.

Settings → E-mail notifications (decision D155, `src/Api/Admin/Email/EmailSettingsController.php`) has an optional
brand color (the header and the button) and a switch that puts the site's logo (the theme's custom logo, else the
site icon) in the header instead of its name; both are kept in `quelora_comments_email`, and without them the e-mail
is the original's, byte for byte. The section previews each e-mail kind in each of the 12 languages with sample data,
in a sandboxed frame (`srcdoc`, no scripts), and sends that preview as a test to the administrator's own address (5
per 10 minutes per administrator, counted in their user meta). The job, the preview and the test all compose through
`NotificationEmailComposer`, which applies the branding and then four filters, each with `$context = ['type',
'language', 'locale', 'user_id']`:

| Filter | Value | Checked |
|---|---|---|
| `quelora_comments_email_colors` | `array $colors` (`primary`, `text`, `background`, `container`, `secondaryText`, `border`) | `#rgb`/`#rrggbb` of known names only |
| `quelora_comments_email_html` | `string $html`, the finished document | a non-empty string, used as returned |
| `quelora_comments_email_subject` | `string $subject` | line breaks become spaces; empty is ignored |
| `quelora_comments_email_headers` | `list<string> $headers` | one `Name: value` line each; `List-Unsubscribe`, `List-Unsubscribe-Post` and `Content-Type` stay the plugin's |

## Followers

Members follow each other (decision D89; `src/Domain/Follows/`, `src/Api/Public/Profiles/FollowsController.php`):
`POST` and `DELETE /profile/{author}/follow`, `DELETE /profile/{author}/cancel-follow`, `PATCH
/profile/{author}/follow/approve` (`{"approve": false}` rejects), `GET /profile/mutuals`, the `follower` and
`followed` types of `GET /profile/{author}/search`, and the first followers, followed members and (for the owner)
pending requests of `GET /profile/get`. Every profile shape the widget shows carries the reader's `isFollowing`,
`isFollower` and `isFollowRequestSent`, read with one statement per response.

- **Storage**: `quelora_profile_followers` (one row per follow, unique per pair) and
  `quelora_profile_follow_requests` (pending, approved or rejected), added by migration 9 and dropped on uninstall
  with the other tables. A follow updates `followersCount` and `followingCount` of both members in its transaction.
- **Approval**: a member whose `privacy.followerApproval` is on (the default) gets a request; the follow exists once
  they approve it. Following oneself, a member one blocked or who blocked one, or while banned is refused; an unknown
  member is 404.
- **Lists**: a profile's `followers` and `following` are the first page (25) of the `follower` and `followed`
  searches, newest relation first, each item with its `rel_id`, so the widget's "load more" continues after them.
  The searches page by `rel_id` (`lastId`, then each page's `last_id`); a `lastId` that is the `_id` of a member of
  the list stands for that member's relation, because the widget's first "load more" sends the last item's `_id`
  (`src/Infrastructure/Database/Repository/Follows/FollowRepository.php`). The original sent the oldest 25 without
  `rel_id`, so the widget never loaded more.
- **Blocking** ends the follows between both members and their pending requests, in the block's transaction.
- **Activity**: `follower`, `follower-request` and `follow-approval` rows (and e-mails) go to the member concerned
  when their `notifications.newFollowers` is on, at most one of each kind per member and day, so following and
  unfollowing again does not flood anyone. `showActivity: followers` shows a profile's activity to its followers.
  `GET /profile/following/activities` adds what followed members did themselves (comments, likes and shares of
  posts), unless they show their activity to nobody.
- **The switch**: `config.followers.enabled` (Quelora → Comments → Settings → General, on by default). Off,
  `GET /config` sends `followers.enabled: false` and the widget hides following; the follow routes answer 403
  `{"status": "error", "message": "Following is turned off on this site."}`; lists are empty, counts 0 and flags false;
  the feed has no followed activity, and `followers` activity is shown to nobody but the owner. The rows are kept.
  `followers.suggestions` is always false: there is no suggestion engine.

## Bookmarks and profile searches

- **Bookmarks** (`POST /profile/{entity}/bookmark`, a toggle) follow `interaction.allow_bookmarks` of the post
  (decision D132): while it is off a new bookmark answers 403 `{"message":"Bookmarks are not allowed."}`, as likes
  and shares do; removing an existing bookmark is still allowed, so a member can clear their list.
- **Search length** (decision D132): the `query` of a profile's `comments`, `likes`, `shares` and `bookmarks`
  searches and of `GET /profile/search-followers` holds at most 100 characters; a longer one answers 400
  `{"status":"error","message":"Search query is too long (max 100 chars)"}` before any statement runs. The follower,
  followed and mutuals searches keep the original's pattern (letters, digits and spaces, at most 15).

## Rate limits and the client address

The rate limits, the captcha's `remoteip` and the providers' address fields use the connection's address
(`REMOTE_ADDR`). Behind a reverse proxy that address is the proxy's: a site names the visitor's address with the
`quelora_comments_client_ip` filter (an example is in `docs/faq.md`; anything but a valid IP counts as no
address). Quelora → Comments → Status shows, under "Rate limits", where the address comes from, and warns when the
request carries a forwarding header (`X-Forwarded-For`, `Forwarded`, `CF-Connecting-IP` and the like) while no filter is
set (finding S-10; `ClientIp::forwardingHeaders()`).

## Data on uninstall

Deleting the plugin keeps its tables and options unless `quelora_comments_delete_data_on_uninstall` is `1`. Quelora
→ Settings → General has the switch ("Delete all data when the plugin is deleted"): turning it on asks for
confirmation, and both directions apply at once through `GET` and `PUT /admin/settings/uninstall`
(`{"deleteDataOnUninstall": true}`, administrators only, local even in cloud mode, `UninstallController`).

## Comment order

The widget sends no `sort`, so threads, replies and nested trees use the default `smart` order: a hot score computed
in SQL at the moment the page is built (decision D26, `ThreadQuery` in `src/Infrastructure/Database/Repository/`),
then `_id`, both descending:

```
(1 + likes × 1.5 + replies × 2 + log10(max(trust, 0) + 1)) / (hours since creation + 2)^1.8
```

The baseline of 1 is decision D90; the original's formula had none. Without it a comment without likes, replies or
trust (and trust is 0 for everyone until reputation arrives in version 2) scored 0 at any age, so such comments tied,
fell back to `_id`, and sat below every older comment with a single reply. With it every comment decays with age: a
thread without engagement reads newest first, and a like or a reply lifts a comment only for a while (a comment with
one like outranks one half an hour newer when it is an hour old, and falls below a new comment when it is a few hours
old). The next page's cursor is the score of `lastCommentId` computed by the same expression in the same statement,
so pages read at the same moment neither repeat nor skip a comment.

The stored `ranking_score` column is only the score at creation, `(1 + log10(trust + 1)) / 2^1.8`
(`src/Domain/Comments/HotScore.php`), shown in the creation answer and the admin documents. No order or cursor reads
it, so rows created before D90 keep the value they were created with (0 without trust) and need no migration. The
other orders are unchanged: `newest` and `oldest` (creation time, then `_id`) and `top` (likes, then `_id`).

## Server-rendered comments

A post's page carries its latest comments as plain HTML, for search engines and readers without JavaScript
(`src/Frontend/RecentComments.php`). They are the first page of `GET /posts/{entity}/thread?sort=newest` for a guest,
read through the body the API caches (60 s under the post's version, so every write shows at once), and follow its
rules: nothing on a post the API does not serve (in the trash, not published, password-protected), nothing where the
widget would not open the comments (the post's `visibility` is not `public`, or `interaction.allow_comments` is off),
top-level comments only, newest first, without the placeholders of removed comments. A post whose comments are
closed keeps its list. Each comment shows its author's display name, its date in the site's format and its text as
written, escaped (markdown is the widget's), never an e-mail address; the list is the same for every visitor, so the
page stays cacheable. Ten comments are listed, from 0 (no list) to 15 with the `quelora_comments_recent_comments_count`
filter.

The list sits in the widget's anchor, after its marker, as `<section class="quelora-recent-comments">` with a
heading, an `<ol>`, a "Show all comments" link that opens the widget's comments (`#QUELORA-E-{entity}`) and a
`<noscript>` notice. The plugin's inline style hides it wherever scripting is on (`@media (scripting: enabled)`), so
visitors with JavaScript see the widget's bar exactly as before and nothing moves; a browser without that media
feature hides it once the widget draws its bar. Without scripting the link is hidden and the notice shown. To check a
site: `curl -s <post URL> | grep -o '<section class="quelora-recent-comments">.*</section>'`.

## Comment counts

Where WordPress shows a post's comment count, it shows Quelora's (task 3.15, decision D139):

- **Posts lists** (`src/Admin/Posts/CommentsColumn.php`): on `edit.php` of an enabled post type, WordPress's comments
  column becomes one with Quelora's count (`commentCount` of the post's active Quelora post), under WordPress's own
  header ("Comments" in the user's language) and in WordPress's speech bubble. The bubble links to the post's
  comments in the admin app (`tab=posts&view=comments&post=<_id>`) for users with `moderate_comments`; others see
  the number. A post without comments shows "—", as WordPress prints it. There is no red "pending" bubble: a Quelora
  comment is published or refused when it is sent, never held for approval. The column sorts by the count (a join on
  `quelora_posts` by entity, through its unique index); a user who hid WordPress's column does not see it either.
- **Themes** (`src/Frontend/CommentsNumber.php`): `get_comments_number` gives Quelora's count for the posts Quelora
  shows comments on (comments open, or Quelora comments already there); elsewhere WordPress's own count stays.
  Themes that read `$post->comment_count` directly are not covered.

Counts are read in batches (`src/Domain/Posts/CommentCounts.php`): the posts a query returns wait together, and the
first count asked for reads all of them in one statement, so a list page or an archive costs one query. In cloud mode
the counts are the totals of the thread snapshots the server-rendered list keeps (up to a day old), primed in one
query; the cloud is never called, and its public `/posts/stats` never, because it counts a view for every post it is
asked about. A post without a snapshot shows "—" in the list and keeps WordPress's count in themes; in cloud mode the
column links nowhere and does not sort. Nothing changes while the original `quelora-wp-plugin` is active.

## Importing WordPress comments

A site that already has native WordPress comments can copy them into Quelora once
(`src/Integrations/NativeComments/`). Approved comments of type `comment` (or the empty type of WordPress before
5.5) on published posts of the enabled post types are imported; pending, spam and trashed comments, pingbacks,
trackbacks and other plugins' types are not, and the native comments are only read, never changed.

- **Text** becomes plain text as every Quelora comment is stored: line-break tags become newlines, entities are
  decoded, tags are removed and the comment text filter applies. A comment with nothing left (an image only) is
  skipped. The length limits of new comments do not apply to history.
- **Dates** come from `comment_date_gmt` (or `comment_date` in the site's time zone when it is empty), and each `_id`
  carries its comment's date, so threads sorted by `_id` read in order. The language is the site's (D13).
- **Threads**: `comment_parent` becomes `parent`, and `root` the parent's root. When the parent is not imported
  (pending, spam, trashed, empty, deleted), the reply hangs from its nearest imported ancestor, or becomes a top-level
  comment. A parent with a higher id than its reply is imported first.
- **Authors**: a registered user's comments belong to their profile, created as on a first interaction when they
  have none (an existing profile's activity date is not touched). Guests' comments, and those of deleted accounts
  without a profile, are read-only history under one placeholder profile, `guest` (display name "Guest", no account,
  notifications off, `author` = `sha256("guest")`). Guests' names, e-mail addresses, URLs, IP addresses and user
  agents are never read nor copied: they stay in `wp_comments`, where WordPress's privacy tools find them.
- **Counters**: each comment is stored with its counters in one transaction (post `commentCount`, author
  `commentsCount`, parent `repliesCount`), so they match the recount formulas. No activity or e-mail is created.
- **Idempotency**: `quelora_comment_imports` (migration 7) maps each handled `comment_ID` to its Quelora comment (NULL
  when skipped), written in the same transaction. Running the import again, or two runs at once, never stores a
  comment twice; a later run imports only comments added since.
- **Batches**: the `comments-import` job reads 100 comments per batch until the queue runner's budget is spent, then
  queues its continuation. A failed batch keeps what it committed and is retried with backoff; the caches of the posts
  and profiles a batch changed are bumped.

Start it from **Quelora → Comments → Status** ("Import WordPress comments", administrators only, nonce-checked), from
**Quelora → Comments → Jobs** (`comments-import`, run now), or with WP-CLI:

```sh
wp quelora-comments import run [--batch=<n>]   # import now, in this process
wp quelora-comments import start               # queue the background job
wp quelora-comments import status              # importable, imported, skipped, remaining; the job's state
```

The Status page shows the same progress. On multisite, run the command per site (`--url=`).

## Personal data: export and erasure

The plugin adds its data to **Tools → Export Personal Data** and **Tools → Erase Personal Data**
(`src/Integrations/Privacy/`, `src/Domain/Privacy/`). A request's e-mail address names a WordPress account, and the
account its profile (the `wp_user_id` link, or the `author` derived from the account id). Guests' data stays in
`wp_comments`, where WordPress's own comment exporter and eraser handle it; the guests' placeholder profile holds none.

**Export.** One exporter per group, each paged by 100 rows in creation order: the profile (handle, names, e-mail,
images, locale, settings, ban, dates), comments and replies whatever their visibility (text, type, status, language,
date, post title and address), likes, bookmarks, shares, blocked members (by handle), reports filed (what was
reported, reason, the member's explanation, post), follows both ways and follow requests sent or received (the other
member's handle, status, dates) and notifications received (kind, the other member's handle, the quoted preview,
date). Other members' comment texts are never copied.

**Erasure.** One eraser, 100 rows per page, resuming from what is left (a failed page can be run again):

| Data | Erasure |
|---|---|
| Comments and replies | Kept as rows, so threads keep their shape: a visible one is removed as its author's delete removes it (counters decremented); the text becomes the removal placeholder ("This comment was removed.", D28, in the language of the request), `author` the erased profile's new hash, toxicity scores cleared. Other members' replies stay visible under the placeholder. |
| Stored translations of those comments | Deleted. |
| Likes given, bookmarks, shares | Deleted with their counters (a post's share total is kept, as its recount is `GREATEST(stored, rows)`). |
| Blocks made and blocks of the member | Deleted; each blocker's `blockedCount` follows. |
| Report entries the member filed | Deleted; a report left without entries is deleted. Reports about the member's comments stay (the comments are placeholders by then). |
| Follows both ways, follow requests sent or received | Deleted; the other members' `followersCount` and `followingCount` follow. |
| Activities the member made or received | Deleted. |
| Profile | Kept as an anonymous placeholder: names, e-mail, images (and uploaded files), locale cleared; handle replaced by a generated `user` handle; settings reset with notifications off; `isDeleted`; `author` replaced by `sha256("erased:{_id}")`, so nothing points back to the account, and the link to the account dropped. A banned member keeps the link, so the ban still applies; the eraser reports it as retained. |
| Native-import map, job payloads | Kept: they hold ids only (the map stops a re-import of comments WordPress anonymized). Queued notification e-mails of an erased profile are not sent. |

Counters keep matching the §12.3 recount formulas. A second run finds nothing and reports nothing. An account that
comes back after the erasure starts a new profile. The suggested privacy policy text (Settings → Privacy → Policy
Guide) lists what the plugin stores and each outside service that can receive data when an administrator turns it
on.

## Quelora Cloud connection

Quelora Cloud is an optional hosted service of the Quelora project (`specs/cloud-mode.md`); the plugin never needs it.
`src/Cloud/` holds the client side: the connection, the switch between local mode (the default: everything in the
site's database) and cloud mode (the widget talks to the cloud's public API; wp-admin's Quelora screens read and change
the cloud's data through the site's server), the sync of posts and accounts, and the move of the community data in
both directions as a migration package. `readme.txt` ("Quelora Cloud") says exactly what is sent and when. The plugin
sends no request to the cloud before an administrator accepts the terms and connects with the connection string the
cloud issued.

Connection routes (`manage_options`, under `/wp-json/quelora/v1/admin`; the Cloud tab uses them):

| Route | What it does |
|---|---|
| `GET /cloud/status` | Mode, `cid`, saved URLs, the site key and widget secret as `"********"` plus `hasValue`, the last call and test. Calls nothing. |
| `POST /cloud/connect` `{"connectionString", "dashboardApiUrl"}` | Parses a version 2 string (`quelora://host/<cid>?k=<keyId>.<secret>`) or the older `URL:CID:SECRET`, fetches the integration config (and the widget secret with a site key), and saves the connection only when that worked. |
| `POST /cloud/test` | Whoami with the site key, the integration config, CORS for the site's origin on the public API, and the widget token signature; each step `pass`, `fail` or `skip` with a code. |
| `DELETE /cloud/connect` | Deletes the key, the widget secret and the URLs (local mode only). `quelora_client_id` stays. |

The secrets are stored encrypted (`SecretCipher`) and never reach a response, a page or the log. On a `local` or
`development` environment, `quelora_comments_cloud_dev` (`{"dashboardApiUrl", "publicApiUrl",
"allowIntegrationJwt"}`, set with `wp option update --format=json`) overrides the URLs and allows `http` and private
hosts, for a cloud running on a developer's machine; elsewhere it is ignored.

Every test of the cloud client runs against a mock cloud (`tests/unit/Doubles/MockCloud.php`, and the e2e suite's
`tests/e2e/site/cloud.php`): no test needs the real service or the network.

### Site verification

Decision D156 (`specs/cloud-mode.md` §1.6): the Quelora portal checks that whoever adopts a site's `cid` controls
its address by fetching a token from the site. The Cloud tab's "Site verification" card (Connection section) stores
the token an administrator pastes (`GET`/`PUT`/`DELETE /settings/site-verification`, served 30 days), and Test
connection reads the one the cloud relays for an existing tenant (`GET /client/<cid>/v1/integration/site-verification`,
which wins until its `expiresAt`). Either is published, in every mode, at `/.well-known/quelora-site-verification.txt`
under the home URL's path (answered on `parse_request`, no rewrite rule) and in a `quelora-site-verification` meta tag
on the front page. The web server must pass that path to WordPress: Apache's rules do, and so does nginx's usual
`try_files $uri $uri/ /index.php?$args;` unless a `location` block serves or denies `/.well-known/` itself.

## Extensions

Optional features plug into the core through `src/Extensions/` (specs/gamification.md §11).
The plugin ships one, gamification ([below](#gamification)); `tests/unit/Doubles/RecordingExtension.php` is a
test-only one that proves each point. An extension implements `Quelora\Comments\Extensions\Extension`; another plugin adds it with the
`quelora_comments_extensions` filter (an `Extension`, or the list with it appended). With none on, the core reads
nothing more, runs no more queries and its `/config` body and `configVersion` stay byte for byte the same.

1. **Registry** (`ExtensionRegistry`): the switches are the autoloaded `quelora_comments_extensions` option, read only
   when some extension is known. Turning one on (`ExtensionSwitch::enable()`, from the extension's settings routes)
   runs its own migrations, counted in `quelora_comments_ext_<id>_schema` under a lock of their own, then its
   defaults (`install()`); a newer version's migrations run on `plugins_loaded`, retried after 5 minutes on failure.
   Uninstalling with "Delete all data on uninstall" calls each extension's `uninstall()` first.
2. **Domain events** (`ExtensionHooks::on()`, `Events\DomainEvent`): `comment.created` (with the mentioned
   profiles), `comment.removed` (owner's delete), `comment.hidden`, `comment.unhidden` (moderator), `like.added`,
   `like.removed` (with the like row's id), `post.shared`, `post.bookmarked`, `profile.erased`, `account.deleted`.
   Each has a unique id and is delivered once, after the commit (`Transaction::afterCommit()`), never for work that
   rolled back; writes that changed nothing, edits and follows raise none.
3. **Routes**: public and admin controllers (`publicRoutes()`, `adminRoutes()`) behind the core's pipelines, built on
   `rest_api_init` while the extension is on; `Extension::settingsControllers()` are registered on or off.
4. **Jobs** (`job()`): job types of the queue; a recurring one (`every minute`, `hourly`, `daily`) gets its own WP-Cron
   event `quelora_comments_job_<type>`, which queues it unless its switch on the jobs screen is off or its optional
   due check finds no work; the jobs screen lists both kinds.
5. **Configuration**: `filterConfig()` changes the `/config` body before `configVersion` is computed (e.g. a
   `plugins.ui` entry), `filterPageConfig()` the page's `window.QUELORA_CONFIG` (e.g. `assetBaseUrl`).
6. **Profile decorator** (`decorateProfiles()`, `ProfileDecorator`): fields added to the profile objects of threads,
   replies, nested replies, written comments and profile reads, after the caches, one call per response.
7. **Comment pipeline**: `filterCommentLimit()` changes a member's length limit; `checkGifs()` refuses GIFs with
   `403 {"message": "…"}` on the GIF routes and on a comment that holds one.
8. **Privacy** (`personalData()`, `PersonalDataHandler`): an exporter of its own (`quelora-comments-ext-<id>`) and an
   erasure step before the profile is anonymized, also when the account is deleted.
9. **Admin screen** (`adminScreen()`, `AdminScreen`): a tab after the plugin's; its script registers
   `window.QueloraCommentsAdminScreens[slug] = { mount( element, context ) }` (`admin-app/src/app/ExtensionScreen.jsx`).

A callback that throws is logged (class and place, no message) and skipped; the member's request goes on.

### Gamification

Points (XP), coins, levels, streaks and quests earned from what members do in the comments (`src/Extensions/
Gamification/`, specs/gamification.md), off until an administrator turns it on. While off,
or while the site is in cloud mode, the routes below other than the settings do not exist (`404 rest_no_route`) or
answer the core's cloud-mode refusal, and nothing is recorded. Members' activity is recorded after each commit and
applied by the `gamification-tick` job every minute; a level change queues `gamification-relevel`.

Public routes (`/wp-json/quelora/v1`, the member's token required, answers `private, no-store`):

| Route | Answer |
|---|---|
| `GET /gamification/me` | The member's state: coins, XP, level and next level, progress, streak, daily quests, active effects. |
| `GET /gamification/leaderboard?period=monthly\|lifetime&limit=10` | The first members (`limit` 1–50) and the caller's own entry as `userRank` when ranked but not listed. Members whose activity is private (`onlyme`), banned or erased are left out. The list is cached 60 s. |
| `GET /gamification/user/{author}/public` | A member's level, streak, XP and equipped frame, cached 60 s. |
| `POST /gamification/claim` | Claims a completed quest or the day's streak reward. |
| `GET /gamification/shop` | The items for sale and the currency. |
| `GET /gamification/inventory` | The member's items. |
| `POST /gamification/buy` `{itemId}` | Buys an item with coins; a balance never goes below zero. |
| `POST /gamification/equip`, `/unequip`, `/use` `{inventoryId}` | Puts an item on or takes it off (one frame, one name color), or uses a streak freeze. |

Admin routes (`/wp-json/quelora/v1/admin`, `manage_options` and the REST nonce):

| Route | Purpose |
|---|---|
| `GET`, `PUT /gamification/config` | The switch (`enabled`, through the extension registry), the currency, `resetStrategy`, `effects.gifRequiresItem`. Exist while off; in cloud mode reads only. |
| `GET /gamification/economy?from=&to=` | Coins in circulation, XP minted, and the coins minted and burned per site day (default: the last 30 days). |
| `GET`, `PUT /gamification/rules` | The 17 action types' rewards and daily limits; `supported` marks the ones that earn locally. |
| `GET`, `POST /gamification/levels`, `DELETE /gamification/levels/{id}` | Levels (`_id` in the body updates); each change queues the relevel. |
| `GET`, `POST /gamification/quests`, `PUT`, `DELETE /gamification/quests/{id}` | Quests; a new target applies at once, a deletion keeps claimed progress. |
| `GET /gamification/ledger/{author}?page=&limit=` | A member's ledger, newest first. |
| `POST /gamification/adjustment`, `POST /gamification/level/assign` | Adds or removes coins; moves a member to a level (their XP becomes its threshold). |
| `GET /gamification/status/{author}` | A member's state, as `/gamification/me` answers it. |
| `GET`, `POST /gamification/shop/items`, `PUT`, `DELETE /gamification/shop/items/{id}` | Shop items. An owned item keeps its effect and cannot be deleted (deactivate it instead); a frame's new image reaches the members who wear it. |
| `POST /gamification/upload/asset`, `POST /gamification/upload/thumb` | An image for an item or a level frame (multipart `media`): PNG, GIF, WebP or JPEG by content, at most 5 MB and 2048×2048 px, never SVG. |

While on, `/config` lists the widget's module in `plugins.ui` (`widget/extensions/gamification.js`) only when the
vendored build has that file and says whether GIFs need the unlock item (`gamification.gifRequiresItem`), and the
page configuration gets `assetBaseUrl` (the uploads folder `quelora-comments/`). Images are stored in
`uploads/quelora-comments/gamification/`, which refuses every file that is not one of those images (`.htaccess`,
`web.config`), and are deleted once no item, level or worn frame names them.

What items do in the comments: an equipped frame (else the member's level frame), the level name and a name color
are added to the profile objects of threads and profiles; length increases add up to the comment and reply limits;
with `effects.gifRequiresItem` on, only members with the GIF unlock on may search and post GIFs (`403 GIFs are
locked`). Packs and privacy come later.

## Translations

The plugin has three translation sets in the same 12 languages (ar, de, en, es, fr, he, hi, it, ja, pt, ru, zh), and
the strings WordPress renders (decision D60):

- **Admin app**: i18next JSON in `admin-app/src/locales/<language>/`, one file per namespace, English bundled as the
  fallback. Every key of English is in every language; a key a translator has not reached holds the English text
  and is listed in `tools/i18n-untranslated.json`. English holds only the keys the code names.
- **Widget**: `widget/locales/<language>/`, part of the vendored build: changed in the widget repository, never here.
  The widget's build fills a key a language lacks with the English text, so every key is in every language; the keys
  that hold English until translated are listed in `tools/i18n-untranslated.json`.
- **E-mail messages**: `languages/quelora/<language>.json`, the Quelora server's notification texts
  ([Email notifications](#email-notifications)).
- **WordPress strings**: gettext with the `quelora-comments` text domain, in PHP and the post editor scripts, with
  the template `languages/quelora-comments.pot`. The plugin ships no `.po` or `.mo` file: translations come from the
  WordPress.org language packs (translate.wordpress.org), which WordPress downloads into `wp-content/languages/`.
  Until a language has a pack these strings are in English, the fixed strings of the notification e-mail among them.

[`docs/i18n-missing.md`](i18n-missing.md) is the list for translators: the admin app's and the widget's keys
that still hold English text, the keys missing from the e-mail messages' languages, and the e-mail's gettext strings.
It is written by `npm run i18n:doc` from `tools/i18n-untranslated.json`.

Two checks keep the sets complete, both part of `npm run verify` (`tools/check-i18n.mjs`):

- `npm run i18n:check` (offline, under a second): every key of each English file is in each language of the admin
  app; no language has a key English lacks; every key the admin code names (a `'file.key'` literal, or a template
  literal such as `` `jobs.status.${ value }` ``, which names every English key it can produce) is in English, and
  every English key is named; every English key is in each language of the widget, and the widget keys that hold
  the English text are exactly those `tools/i18n-untranslated.json` lists, as untranslated (`widget`) or as
  translated by the English text itself (`widgetSameAsEnglish`: language names, "Info"), so a new widget build that
  brings a key without its translation fails until it is listed (and one that translates a listed key asks for the
  list to shrink); the keys missing from the e-mail messages' languages are exactly those the file lists; the admin
  keys listed as untranslated still hold English; and `docs/i18n-missing.md` is current. The widget's untranslated
  keys are follow-ups for the widget repository, because its files are vendored.
- `npm run i18n:check:pot` (in the tests site): generates the template to a temporary file with the same
  `wp i18n make-pot` call and fails when it differs from `languages/quelora-comments.pot` other than by its creation
  date, so a gettext string added or changed without `npm run i18n:pot` is caught.

Arabic and Hebrew are written right to left. The admin app mirrors itself in them (above) and the widget sets
`dir="rtl"` on its root; `tests/e2e/admin-rtl-dark.spec.mjs` and `tests/e2e/widget-rtl.spec.mjs` check both, and
save screenshots of the screens they check in the end-to-end suite's results (`tests/e2e/.results/`) for review.

