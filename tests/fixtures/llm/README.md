# Language model provider answers

Answer bodies of the LLM moderation providers (`specs/services.md` §6.4), replayed by the unit tests through a fake
transport and by the integration tests through `pre_http_request`, so no test reaches the network. They follow each
service's documented answer format (Chat Completions for OpenAI, Grok and DeepSeek; `generateContent` for Gemini);
ids, texts and token counts are synthetic (decision D18).

| File | Provider | Status | Case |
|---|---|---|---|
| `openai-approved.json` | OpenAI | 200 | structured verdict `Comment Approved`, 208 + 12 tokens |
| `openai-rejected.json` | OpenAI | 200 | structured verdict `Comment Rejected` with a reason, 212 + 14 tokens |
| `openai-bare-phrase.json` | OpenAI | 200 | the bare phrase `Comment Rejected.` (a model that ignores the format) |
| `openai-prose.json` | OpenAI | 200 | prose that mentions `Comment Rejected` (no verdict) |
| `openai-truncated.json` | OpenAI | 200 | JSON cut by the token limit (`finish_reason: length`) |
| `openai-refusal.json` | OpenAI | 200 | `content: null` and a `refusal` (structured outputs) |
| `openai-no-usage.json` | OpenAI | 200 | approval without `usage` |
| `openai-wrong-verdict.json` | OpenAI | 200 | a JSON verdict that is not one of the two phrases |
| `openai-no-choices.json` | OpenAI | 200 | an empty `choices` list |
| `openai-error-401.json` | OpenAI | 401 | invalid key; the message echoes a masked key |
| `openai-error-429.json` | OpenAI | 429 | rate limited |
| `openai-error-500.json` | OpenAI | 500 | server error |
| `grok-approved.json` | Grok | 200 | structured verdict `Comment Approved` |
| `grok-rejected.json` | Grok | 200 | structured verdict `Comment Rejected` with a Spanish reason |
| `grok-error-400.json` | Grok | 400 | unknown model |
| `deepseek-approved.json` | DeepSeek | 200 | JSON mode verdict with surrounding line breaks |
| `deepseek-rejected.json` | DeepSeek | 200 | JSON mode verdict with an extra key |
| `deepseek-list.json` | DeepSeek | 200 | a JSON list instead of an object |
| `deepseek-error-402.json` | DeepSeek | 402 | insufficient balance |
| `gemini-approved.json` | Gemini | 200 | structured verdict `Comment Approved` in one part |
| `gemini-rejected.json` | Gemini | 200 | a thought part, then the verdict split over two parts; thinking tokens |
| `gemini-blocked.json` | Gemini | 200 | `promptFeedback.blockReason`, no candidate |
| `gemini-max-tokens.json` | Gemini | 200 | a candidate without parts (`finishReason: MAX_TOKENS`) |
| `gemini-error-400.json` | Gemini | 400 | invalid key |
| `gemini-error-503.json` | Gemini | 503 | model overloaded |
| `proxy-error.html` | any | 502 | an HTML page from a proxy in place of JSON |
