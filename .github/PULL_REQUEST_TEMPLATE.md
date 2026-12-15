## What and why

<!-- What does this change do, and why? Link the issue it addresses (Fixes #123). -->

## How it was tested

<!-- Tests added or changed, and what you ran. -->

- [ ] `composer verify`
- [ ] `npm run verify`
- [ ] `npm run test:e2e` (when the change is visible in the browser)

## Checklist

- [ ] Tests cover the change.
- [ ] `build/` is rebuilt and committed if `admin-app/` or `blocks/` changed (`npm run build`).
- [ ] Translations: `npm run i18n:pot` for PHP/editor strings; admin app keys added in every language.
- [ ] No public or admin API shape, identifier or data model change, or it is explained above.
- [ ] Fixtures and examples use synthetic data only; no secrets.
- [ ] New source files carry `SPDX-License-Identifier: MIT`.
