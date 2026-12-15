# Translation and language detection answers

Answer bodies of Google Cloud Translation v2 (`translate` and `detect`) and of the Detect Language API v3
(`specs/services.md` §7, §22), replayed by the unit tests through a fake transport and by the integration tests through
`pre_http_request`, so no test reaches the network. They follow each provider's documented answer format; texts,
project numbers and keys are synthetic (decision D18).

| File | Status | Case |
|---|---|---|
| `google-translate.json` | 200 | a translation, with the detected source language |
| `google-translate-entities.json` | 200 | a translation with the HTML entities the original decoded, one double-encoded |
| `google-translate-markup.json` | 200 | a translation that carries tags |
| `google-translate-empty.json` | 200 | an answer without a translation |
| `google-detect.json` | 200 | a detection (`detections[0][0]`) |
| `google-detect-undetermined.json` | 200 | Google's `und`: no language recognized |
| `google-error-400.json` | 400 | an invalid key (`INVALID_ARGUMENT`) |
| `google-error-403.json` | 403 | the API is not enabled for the key's project (`PERMISSION_DENIED`) |
| `detectlanguage.json` | 200 | v3: candidates, best first |
| `detectlanguage-region.json` | 200 | v3: a code with a script subtag |
| `detectlanguage-empty.json` | 200 | v3: no candidate |
| `detectlanguage-v02.json` | 200 | the v0.2 shape the original read, which v3 does not answer |
| `detectlanguage-error-401.json` | 401 | an invalid key |
| `proxy-error.html` | 200 or 502 | an HTML page from a proxy in place of JSON |
