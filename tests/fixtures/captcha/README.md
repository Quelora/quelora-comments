# Captcha provider answers

Answer bodies of the `siteverify` endpoints of Cloudflare Turnstile and classic Google reCAPTCHA v3
(`specs/services.md` §12, decision D29), replayed by the unit tests through a fake transport and by the integration
tests through `pre_http_request`, so no test reaches the network. They follow each provider's documented answer
format; hostnames, timestamps and identifiers are synthetic (decision D18).

| File | Provider | Status | Case |
|---|---|---|---|
| `turnstile-success.json` | Turnstile | 200 | valid token |
| `turnstile-invalid.json` | Turnstile | 200 | `invalid-input-response` |
| `turnstile-duplicate.json` | Turnstile | 200 | `timeout-or-duplicate`: the token was already used or expired |
| `turnstile-bad-secret.json` | Turnstile | 200 | `invalid-input-secret` and `invalid-input-response` |
| `turnstile-no-codes.json` | Turnstile | 200 | refused without error codes |
| `turnstile-error-400.json` | Turnstile | 400 | `bad-request` |
| `recaptcha-success.json` | reCAPTCHA | 200 | valid token, score 0.9, action `submit` |
| `recaptcha-low-score.json` | reCAPTCHA | 200 | valid token, score 0.1 |
| `recaptcha-at-threshold.json` | reCAPTCHA | 200 | valid token, score 0.3 (the default minimum) |
| `recaptcha-other-action.json` | reCAPTCHA | 200 | valid token, action `login`, another hostname |
| `recaptcha-no-score.json` | reCAPTCHA | 200 | valid token without a score (a v2 key) |
| `recaptcha-invalid.json` | reCAPTCHA | 200 | `invalid-input-response` |
| `recaptcha-duplicate.json` | reCAPTCHA | 200 | `timeout-or-duplicate` |
| `malformed.json` | either | 200 | no `success` flag |
| `list.json` | either | 200 | a JSON list instead of an object |
| `proxy-error.html` | either | 200 or 502 | an HTML page from a proxy in place of JSON |
