# Vendored Quelora widget

This folder is the community build of the Quelora widget, copied unchanged from the build output, plus the emoji
picker in `vendor/emoji-mart/` (below). The plugin serves it from its own folder; nothing is loaded from a CDN
(decision D44).

- Source: [`Quelora/quelora-comments-widget`](https://github.com/Quelora/quelora-comments-widget), tag
  [`v1.0.0`](https://github.com/Quelora/quelora-comments-widget/releases/tag/v1.0.0), commit
  `366e2fd8fc59fd92315901e954777a9ecf189565`. The release attaches the same build as
  `quelora-comments-widget-1.0.0-dist.zip` (with `SHA256SUMS`); a clean clone of the tag builds byte-identical files.
  Widget 1.0.0 is the widget's first public release. Since 1.0.0 the community build has, among the rest of the
  widget's features (its README): the plugin's local mode, the feature switches read from `/config` (followers,
  audio, notifications, profile, `thread.inlineDesktop` and `thread.inlineMaxHeight` for the comments box in the page
  on desktop, `moderation.frontend`, `profile.socialLinks`, `richContent` for embeds, code highlighting and the
  parser's fidelity mode), the redesigned modals and drawers, right-to-left layout, the service worker `sw.js` for
  push notifications, the session invariants of task 2.9, the parser output put into the page only through an
  allow-list of the parser's own tags, and the optional chunks the widget loads only when `/config` lists them in
  `plugins.ui` (`extensions/gamification.js`, `live.js`, `survey.js`, `spotlight.js`, `sse.js` with its worker side
  `worker/modules/sse/sseWorker.js`, each with its stylesheet and translations). The community build leaves out the
  editions' third-party loaders and default hosts (no social sign-in SDKs, IP geolocation lookup, default API address
  or peer-to-peer relays), has no chat, call, P2P or resilience code (D160), and shows one neutral message
  ("Comments are temporarily unavailable.") for a suspended Quelora Cloud tenant.
- Build: `npm ci && npm run build:community` in that repository (Rollup config `js/rollup.community.config.js`, CSS
  from `scripts/build-community-css.mjs`). `BUILD-INFO.txt` records the repository, the tag, the commit, the command with
  the Node.js version, and the build time. The plugin adds the commit's first seven characters to its version for the
  asset version (`?ver=` and the widget's `buildVersion`, `src/Frontend/WidgetAssets.php`), so browsers fetch a new
  build's files and translations even when the plugin version stays the same.
- WebAssembly: `worker/pkg/*.wasm` are the prebuilt binaries committed in the widget repository, built from
  [`Quelora/quelora-comments-wasm`](https://github.com/Quelora/quelora-comments-wasm), tag
  [`v0.1.0`](https://github.com/Quelora/quelora-comments-wasm/tree/v0.1.0), with its `build.sh`
  (`wasm-pack build --release --target web`, then `wasm-opt -Oz`). SHA-256:
  - `quelora_markdown_parser_bg.wasm` `4fe8160f1ef5e1b8e56a65e8eddec7aaeda62f5547c7810c22993c51e0270fa5`
  - `quelora_image_processor_bg.wasm` `1891179de0867edc092426b8cb80a2099e1053abb48a029918048cdedc57c731`

Do not edit these files: change the widget repository, rebuild, and replace the whole folder except `README.md` and
`vendor/`.

## Emoji picker (`vendor/emoji-mart/`)

The widget's emoji picker is [Emoji Mart](https://github.com/missive/emoji-mart), which the widget otherwise loads
from jsDelivr. It is vendored here (decision D36) and the page configuration points the widget's `emoji.scriptUrl`,
`emoji.dataUrl` and `emoji.i18nUrl` at it, so the picker makes no request to another host. The files are copied
unchanged from the npm packages:

| File | Package | Source file | Bytes | SHA-256 |
|---|---|---|---|---|
| `browser.js` | `emoji-mart` 5.6.0 | `dist/browser.js` | 98,110 | `dd59b205b2ff0def13f50a622de004088ae64e958ae99ca6ff10630f1eb55d28` |
| `native.json` | `@emoji-mart/data` 1.2.1 | `sets/15/native.json` | 432,733 | `e1e7d657dba21af5904ffecf043f313852f5495833fc7bff6b1f0c5c4906d148` |
| `i18n/<lang>.json` | `@emoji-mart/data` 1.2.1 | `i18n/<lang>.json` | 700–1,131 each | — |

The labels are those of the widget's languages that Emoji Mart translates (`ar de en es fr hi it ja pt ru zh`); the
page asks for the site language's file, or `en`. `browser.js` keeps its `sourceMappingURL` comment here, which the release zip drops
(`tools/build-release.sh`, no map file ships); the readable source is the Emoji Mart repository, release 5.6.0. Script, data and one label file are about 532 KB (about
115 KB gzip); the widget loads them on desktop when its full app starts, and the browser caches them.

## Licenses

The widget and the WebAssembly crates are under the MIT license, in their own public repositories as well (decisions
D63 and D80): `Quelora/quelora-comments-widget` and `Quelora/quelora-comments-wasm`. The `.wasm` binaries also contain
compiled Rust crates of third parties (`image`, `png`, `gif`, `jpeg-decoder`, `pulldown-cmark`, `regex-lite`,
`wasm-bindgen` and their dependencies), each under its own permissive license (MIT and/or Apache-2.0; some also
offer Zlib or 0BSD). Emoji Mart and its data (`vendor/emoji-mart/`) are under the MIT license, copyright Missive
(`vendor/emoji-mart/LICENSE`). The widget's icons are SVG paths of Google's Material Icons, under the Apache
License 2.0, which the license line of its built files credits. No other third-party code is bundled.

## Serving

The files are static and need no server configuration. `.js` must be served as JavaScript (module scripts check the
MIME type), which every web server does. `.wasm` is best served as `application/wasm`; a server that sends another
type still works, because the WebAssembly loader then falls back to a slower compile.
