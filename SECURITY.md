# Security policy

## Reporting a vulnerability

Please report security vulnerabilities privately by e-mail to **security@quelora.org**. Do not open a public issue,
discussion or pull request for a vulnerability.

Include what you can of:

- the affected version of Quelora Comments (and of WordPress and PHP);
- the component (a REST route, an admin screen, the widget, an import, a setting);
- the steps to reproduce, or a proof of concept;
- the impact as you understand it.

We acknowledge reports as soon as we can, keep you informed while we investigate and fix, and credit you in the
release notes unless you prefer otherwise. Please give us a reasonable time to release a fix before disclosing the
issue publicly.

## Supported versions

Security fixes are made for the latest released version of the plugin. Please update to it before reporting.

## Scope

This policy covers this repository, the plugin released on WordPress.org, and the vendored comment widget in
`widget/`, whose source is [`Quelora/quelora-comments-widget`](https://github.com/Quelora/quelora-comments-widget) and
[`Quelora/quelora-comments-wasm`](https://github.com/Quelora/quelora-comments-wasm). Issues in WordPress core, in
other plugins or themes, or in third-party services the plugin can connect to should be reported to their maintainers.
