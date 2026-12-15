# Giphy answers

Answer bodies of Giphy's search and trending endpoints (`specs/services.md` §13), replayed by the unit tests through
a fake transport and by the integration tests through `pre_http_request`, so no test reaches the network. They follow
Giphy's documented answer format (`data`, `pagination`, `meta`); ids, URLs and the key are synthetic (decision D18).
The key the tests store is `synthetic-giphy-key-0001`; `search-mixed.json` echoes it on purpose.

| File | Status | Case |
|---|---|---|
| `search-full.json` | 200 | a full page of 40 search results |
| `trending-full.json` | 200 | a full page of 40 trending GIFs |
| `search-mixed.json` | 200 | 13 items: kept with each rendition, without a title or with a `null` one; dropped without an id, with an empty id, without images, without a URL, not an object, with a `javascript:` URL, with the key in the title; a preview URL and the pagination that echo the key |
| `empty.json` | 200 | no result |
| `no-data.json` | 200 | an answer without `data`: no result, as in the original |
| `data-object.json` | 200 | `data` is an object, not a list |
| `error-401.json` | 401 | an invalid key |
| `error-429.json` | 429 | Giphy's rate limit |
| `proxy-error.html` | 200 or 502 | an HTML page from a proxy in place of JSON |
