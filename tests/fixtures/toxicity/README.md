# Toxicity provider answers

Answer bodies of the toxicity providers (`specs/services.md` §5.4, §5.5), replayed by the unit tests through a fake
transport and by the integration tests through `pre_http_request`, so no test reaches the network. They follow each
provider's documented answer format; the texts and scores are synthetic (decision D18).

| File | Provider | Status | Case |
|---|---|---|---|
| `perspective-polite.json` | Perspective | 200 | every attribute low |
| `perspective-toxic.json` | Perspective | 200 | `TOXICITY` 0.92, `INSULT` 0.88 |
| `perspective-partial.json` | Perspective | 200 | only `TOXICITY` scored, `INSULT` without a value |
| `perspective-error-400.json` | Perspective | 400 | an attribute does not support the language |
| `perspective-error-403.json` | Perspective | 403 | missing or invalid API key |
| `perspective-malformed.json` | Perspective | 200 | no `attributeScores` |
| `proxy-error.html` | either | 200 or 502 | an HTML page from a proxy in place of JSON |
| `detoxifi-polite.json` | Detoxifi | 200 | every metric low |
| `detoxifi-toxic.json` | Detoxifi | 200 | `toxicity` 0.97 |
| `detoxifi-loose.json` | Detoxifi | 200 | strings, null, a missing metric and values outside 0..1 |
| `detoxifi-error-503.json` | Detoxifi | 503 | the model is not ready |
| `detoxifi-list.json` | Detoxifi | 200 | a JSON list instead of an object |
