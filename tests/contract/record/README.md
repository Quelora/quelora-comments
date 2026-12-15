# Contract normalizer

The golden fixtures in `tests/contract/fixtures/` were recorded from the original Quelora stack by the maintainers'
recorder, which needs that stack and is not part of this repository. What stays here is the part the tests use:

| File | Purpose |
|---|---|
| `normalize.mjs` | Masking rules applied to every recorded body; the JavaScript twin of `Harness/Normalizer.php`. |
| `verify-normalizer.mjs` | Checks `normalize.mjs` against `../normalizer-vectors.json` (`npm run test:js:contract`). |
| `assets/` | Synthetic upload files (a 1×1 PNG) the recorded upload cases used; the PHP tests upload the same file. |

Fixtures store the request **template** (with `{{VARIABLES}}`), never resolved values, and only synthetic data: the
synthetic posts and fixture users created for the recording, no seed content, no secrets.

Normalization masks:

- ids → `<oid:n>`
- 64-hex hashes → `<hex:n>`
- dates → `<datetime>`
- JWTs → `<jwt>`
- AES blobs → `<aes-cbc>`
- `timestamp`, `uptime`, `iat`, `exp`… → `<number>` or `<volatile>`
- the fixture e-mails → `<fixture-email>`, `<fixture-email-2>`
- the run id → `<run>`
- the client id → `<cid>`

Numbering follows the order of first appearance, with object keys visited in sorted order. `normalize.mjs` and the
PHP normalizer must agree: change both, and add a vector to `../normalizer-vectors.json`.

A changed fixture is a contract change with the widget and with Quelora Cloud: explain it in the pull request.
