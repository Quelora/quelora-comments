# Contributing to Quelora Comments

Thank you for helping. Bug reports, fixes, translations, tests and documentation are all welcome.

## Before you start

- **Security issues**: do not open an issue or a pull request. Follow [`SECURITY.md`](SECURITY.md).
- **Bugs**: open an issue with the bug report template: WordPress, PHP and plugin versions, the theme, what you did,
  what you expected and what happened. Remove personal data and secrets (API keys, connection strings) from logs.
- **Features**: open an issue with the feature request template first, so the approach can be agreed on before you
  write code. Changes to the public or admin REST API shapes, to identifier derivation or to the data model affect
  the widget, existing sites and Quelora Cloud, and need that discussion.
- **The comment widget** (the JavaScript in `widget/`) is a vendored build: changes go to
  [`Quelora/quelora-comments-widget`](https://github.com/Quelora/quelora-comments-widget), and its WebAssembly
  modules to [`Quelora/quelora-comments-wasm`](https://github.com/Quelora/quelora-comments-wasm).
- Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Making a change

1. Fork the repository and create a branch from `main` (`fix/<topic>`, `feat/<topic>`, `docs/<topic>`).
2. Set up the development sites as described in the [README](README.md#local-development).
3. Keep the change focused: one fix or feature per pull request.
4. Add or update tests: unit tests in `tests/unit/` for logic without WordPress, integration tests in
   `tests/integration/` for anything that touches WordPress or the database, an end-to-end spec in `tests/e2e/` for
   browser-visible behavior. Fixtures and examples use synthetic data only: no real names, e-mail addresses,
   addresses or secrets (`example.org`, `example.test` and the like).
5. If you changed `admin-app/` or `blocks/`, run `npm run build` and commit `build/` with the change. If you changed a
   translatable PHP or editor string, run `npm run i18n:pot`. If you added an admin app text, add its key to every
   language in `admin-app/src/locales/` (English text where you cannot translate, listed in
   `tools/i18n-untranslated.json`) and run `npm run i18n:doc`.
6. Run the checks: `composer verify` and `npm run verify`, plus `npm run test:e2e` when the change is visible in the
   browser. CI runs the same checks on your pull request.
7. Open a pull request and fill in the template.

## Conventions

- **Commits**: [Conventional Commits](https://www.conventionalcommits.org/) in English (`fix(api): …`,
  `feat(admin): …`, `docs: …`), small and focused.
- **PHP**: PSR-12 with the WordPress security, database and i18n sniffs (`composer lint`), PHPStan level 6
  (`composer analyse`), PHP 8.0 compatible. Every SQL statement goes through `$wpdb->prepare()`; input is validated
  in the controllers and output escaped late.
- **JavaScript**: the `@wordpress/scripts` ESLint and Prettier configuration (`npm run lint:js`, `npm run format`).
- **License headers**: every new PHP, JavaScript and CSS file starts with a comment holding
  `SPDX-License-Identifier: MIT` (`npm run licenses:check` enforces it).
- **Strings**: PHP and editor strings use gettext with the `quelora-comments` text domain; admin app strings use the
  i18next files in `admin-app/src/locales/`.
- **Comments in the code** often cite decision ids (`D62`, `W20`) and design spec sections (`specs/<name>.md §n`) of
  the maintainers' design notes, which are not published. You do not need them: each comment is meant to stand on
  its own. New code does not need such references.
- **Dependencies**: a new bundled npm package must have a license a WordPress.org plugin may bundle (MIT, ISC, BSD,
  Apache-2.0 and similar); `npm run notices` updates `THIRD-PARTY-NOTICES.txt` and `npm run licenses:check` verifies it.

## License

By contributing, you agree that your contributions are licensed under the [MIT License](LICENSE) of this project.
