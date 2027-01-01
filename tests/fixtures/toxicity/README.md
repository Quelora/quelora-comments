# Toxicity provider answers

Answer bodies of the toxicity providers (`specs/services.md` §5.4, §5.5), replayed by the unit tests through a fake
transport and by the integration tests through `pre_http_request`, so no test reaches the network. They follow each
provider's documented answer format; the texts and scores are synthetic (decision D18).

| File | Provider | Status | Case |
|---|---|---|---|
| `proxy-error.html` | either | 200 or 502 | an HTML page from a proxy in place of JSON |
| `detoxifi-polite.json` | Detoxifi | 200 | every metric low |
| `detoxifi-toxic.json` | Detoxifi | 200 | `toxicity` 0.97 |
| `detoxifi-loose.json` | Detoxifi | 200 | strings, null, a missing metric and values outside 0..1 |
| `detoxifi-error-503.json` | Detoxifi | 503 | the model is not ready |
| `detoxifi-list.json` | Detoxifi | 200 | a JSON list instead of an object |
