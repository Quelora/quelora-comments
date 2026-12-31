# Quelora Comments

Self-hosted community comments for WordPress: members follow one another and get an activity feed, with threaded
comments, mentions, moderation, reports, notifications, optional gamification and more, running on the site's own
hosting and database.
Licensed under [MIT](LICENSE).

- WordPress.org listing text, features and the external services the plugin can contact: [`readme.txt`](readme.txt)
- Detailed development reference (how each part works and what its tests check): [`docs/development.md`](docs/development.md)
- Contributing: [`CONTRIBUTING.md`](CONTRIBUTING.md) · Security reports: [`SECURITY.md`](SECURITY.md) ·
  Code of conduct: [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md)
- Project site: <https://quelora.org>

## What is in this repository

| Path | Content |
|---|---|
| `quelora-comments.php`, `src/` | The plugin's PHP (namespace `Quelora\Comments\`, PSR-4): REST API, domain rules, database, admin, cloud client, extensions. |
| `admin-app/` | The wp-admin screens, a React app (MUI), built with `@wordpress/scripts`. |
| `blocks/` | The three blocks (Recent comments, Most commented posts, Top commenters). |
| `build/` | The committed build of `admin-app/` and `blocks/`, so PHP-only checkouts and release zips work without Node. |
| `widget/` | The vendored build of the public comment widget (below). Never edited here. |
| `languages/` | The gettext template and the notification e-mail texts. |
| `tests/` | `unit/` (no WordPress), `integration/` (WordPress test suite), `contract/` (golden fixtures of the original API), `e2e/` (Playwright), `js/` (Node's test runner), `compat/`, `perf/`, `release/`. |
| `tools/` | Build, release and consistency checks. |
| `docs/` | The development reference, the license inventory, the performance notes, the settings wiring and the translators' list. |

## Requirements

- Runtime: PHP 8.0 or newer, WordPress 6.6 or newer, MySQL 5.7+ or MariaDB 10.3+.
- Development: PHP 8.0+ with Composer 2, Node.js 22.22.2+ with npm, and Docker (for
  [`wp-env`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) and the
  compatibility environment).

## Local development

```bash
composer install
npm ci

npm run env:start          # development site on PHP 8.5: http://localhost:8888 (admin / password)
npm run env:tests:start    # separate tests site on :8889 (.wp-env.tests.json), PHP 8.0, its own database
npm run start              # rebuild the admin app on every change (unminified; run `npm run build` before committing)
npm run env:stop && npm run env:tests:stop
```

The plugin is mounted from the checkout into both sites. To try another WordPress version, create the git-ignored
`.wp-env.override.json` (or `.wp-env.tests.override.json`), for example
`{ "core": "https://wordpress.org/wordpress-6.6.12.zip" }`.

## Tests and checks

```bash
composer verify                          # PHPCS, unprepared-SQL guard, PHPStan, unit tests (host PHP)
npm run verify                           # ESLint, committed build, bundle budget, notices, licenses, translations,
                                         # JS tests, then PHP unit + integration (single site and multisite) in wp-env

npm run test:php:unit                    # PHP unit tests inside the tests site
npm run test:php:integration             # PHP integration tests (WordPress test suite) inside the tests site
npm run test:php:integration:multisite   # the same with WordPress in multisite mode
npm run test:js:admin                    # admin app unit tests (Node's test runner)
npm run test:e2e                         # end-to-end suite (Playwright, Chromium) on the tests site
npm run test:e2e:min                     # the same on WordPress 6.6 + PHP 8.0, in a temporary site on :8891
npm run test:e2e:spec -- tests/e2e/<file>.spec.mjs   # one or more specs
npm run verify:compat                    # activation on PHP 8.0 + WordPress 6.6 with MySQL 5.7 and MariaDB 10.3
```

Install the browser once for the end-to-end suite with `npx playwright install chromium`. The suites never call an
outside service: providers (captcha, toxicity, AI moderation, translation, GIF search, Quelora Cloud) are answered
by recorded fixtures (`tests/fixtures/`) or mock doubles.

Run `composer verify` and `npm run verify` before opening a pull request, and the end-to-end suites when the change
touches the front end, the widget's routes or the admin screens. [`docs/development.md`](docs/development.md) lists
every individual check and how to run the integration tests against a specific WordPress version.

## Build

`npm run build` bundles the admin app and the blocks into `build/`, which is committed: after changing `admin-app/`
or `blocks/`, run it and commit `build/` with the change. `npm run build:check` (part of `verify`) fails when
`build/` is stale, and `npm run build:budget` when a script outgrows its gzip budget. When the bundled npm packages
change, `npm run notices` rewrites `THIRD-PARTY-NOTICES.txt`; `npm run i18n:pot` regenerates the gettext template after
a change to a PHP or editor string.

## The vendored widget

The comment widget that runs in visitors' browsers is developed in its own public repository,
[`Quelora/quelora-comments-widget`](https://github.com/Quelora/quelora-comments-widget) (MIT), and its WebAssembly
modules (Markdown parser, image processor) in
[`Quelora/quelora-comments-wasm`](https://github.com/Quelora/quelora-comments-wasm) (MIT). `widget/` holds the
widget's community build, copied unchanged from a tagged release (currently `v1.0.0`; `widget/BUILD-INFO.txt` records
the tag, commit and build command). To update it, build the new tag in the widget repository
(`npm ci && npm run build:community`, or take the `-dist.zip` attached to its release), replace everything in
`widget/` except `README.md` and `vendor/`, update `BUILD-INFO.txt`, `widget/README.md` and `tools/third-party/widget.json`
if the bundled third-party code changed, and run `npm run verify` (the translation and license checks cover the
widget's files). Changes to the widget itself go to the widget repository. See [`widget/README.md`](widget/README.md).

## Local mode and cloud mode

By default the plugin is entirely self-hosted (local mode): the site's own REST API (`/wp-json/quelora/v1`) serves
the widget and every comment, profile and notification is stored in the WordPress database. No Quelora server is
needed and nothing is sent anywhere unless an administrator turns on an outside service.

Quelora Cloud is an optional hosted service of the Quelora project for sites that would rather not host the
community data themselves. An administrator can connect a site with a connection string the cloud issues and move
the data there (and back); in cloud mode the widget talks to the cloud's API and the wp-admin screens work through
the site's server. The cloud client lives in `src/Cloud/`, and all its tests run against a mock
cloud. [`docs/external-services.md`](docs/external-services.md) lists exactly what is sent and when.

## Release zip

```bash
npm run release              # dist/quelora-comments-<version>.zip from the committed HEAD
npm run test:release:min     # that zip installed on a clean WordPress 6.6 + PHP 8.0 site, then the e2e suite
npm run test:release:latest  # the same on the latest WordPress + PHP 8.5
npm run plugin-check         # WordPress Plugin Check on the unpacked zip, in the tests site
```

The zip is `git archive HEAD` (the `export-ignore` rules of `.gitattributes` leave out tests, tools, development
configuration and documents) plus Composer's production autoloader. It ships the PHP, the committed `build/`, the
vendored widget, the admin app's source with its webpack config and `package.json` (the human-readable source of the
minified build), `readme.txt`, `LICENSE`, `THIRD-PARTY-NOTICES.txt` and the license inventory
[`docs/licenses.md`](docs/licenses.md). The build fails if a test, tool, hidden file, source map or lock file gets in.
Two builds of one commit produce the same zip.

## Continuous integration

`.github/workflows/ci.yml` runs on every pull request and every push to `main` (and by hand): PHPCS, ESLint, the
committed build, bundle budget, notices, licenses and translations checks, the JavaScript tests, PHPStan, unit tests
on PHP 8.0/8.5/8.6, integration tests on the minimum (PHP 8.0, WordPress 6.6, MySQL 5.7 and MariaDB 10.3) and current
versions in single-site and multisite mode, the wp-env suites, and the end-to-end suite on the latest WordPress and
on WordPress 6.6. It needs no secrets. `.github/workflows/compat.yml` (activation on the oldest supported stack) runs
by hand.

## License

MIT, see [`LICENSE`](LICENSE). Every source file says so in its first comment (`SPDX-License-Identifier: MIT`).
[`THIRD-PARTY-NOTICES.txt`](THIRD-PARTY-NOTICES.txt) lists the third-party software a release bundles, with their licenses.
