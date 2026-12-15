# Contract tests

The plugin reimplements the public and admin APIs of the original Quelora stack. Contract tests prove that it
answers what the original answers, using golden fixtures recorded from the reference stack
by the maintainers' recorder, which needs that stack and is not part of this repository.

## Layout

| Path | Content |
|---|---|
| `fixtures/` | Golden fixtures, one JSON file per case (`public/<area>/<case>.json`, `admin/<area>/<case>.json`), and `export/shapes.json`, the cloud documents' shapes for the export round trip (stage 5.6). |
| `record/` | The JavaScript normalizer the recorder applied, its vector test and the synthetic upload assets (`record/README.md`). |
| `Harness/` | The PHP side: load a fixture, dispatch its request against the plugin, normalize, compare; `ExtendedJsonShape` reads a package document as strict canonical Extended JSON. |
| `normalizer-vectors.json` | Inputs and expected outputs that the PHP normalizer and the recorder's `normalize.mjs` must both satisfy. |

The gamification fixtures (`public/gamification/`, `admin/gamification/`, stage 7.6) are not part of the recorder's
regular cases: the reference stack's seed has no gamification scenario. They were recorded from the
reference cloud with read-only `GET` requests for a synthetic member, normalized with `normalize.mjs`, and each says
so in its `note`; the member's name and picture are replaced with synthetic values the test gives the member.
`tests/integration/Extensions/Gamification/GamificationContractTest.php` sets up the recorded state through the
admin routes and lists the documented differences it applies.

## Writing a contract test

In an integration test (it needs WordPress):

```php
$fixture = Fixture::fromFile(dirname(__DIR__, 2) . '/contract/fixtures/public/comments/create.json');
$dispatcher = new RestDispatcher([
    'user' => fn (WP_REST_Request $request) => $request->set_header('Authorization', 'Bearer ' . $token),
]);
$response = $dispatcher->dispatch(
    $fixture,
    ['ENTITY' => $entity],                                            // fills {{ENTITY}} in the request template
    ['X-Client-Id' => ClientId::LOCAL]                                // headers the fixture does not store
);
ContractAssert::matches($fixture, $response, ['RUN' => $run]);         // literals masked as in the recorder
```

The dispatcher serves the request the way `WP_REST_Server::serve_request()` does where it matters for a contract:
request headers (such as `Authorization` or `X-WP-Nonce`) are visible in `$_SERVER` during the dispatch, the current
user is determined again through `determine_current_user`, and `rest_authentication_errors` runs first, so an
invalid or expired token answers with the error the plugin's authentication produces instead of reaching the route.
An authenticator may also log a user in directly with `wp_set_current_user()`.
Fixtures do not store the `X-Client-Id` header the recorder sent with every public request (except the
`*-missing-client-id` cases): pass it, and any other header a case needs, as the third argument. Query values are
converted to text as the recorder does (`String(v)` in JavaScript: `true` becomes `"true"`, lists are joined with commas).

`ContractAssert` checks these things and lists every difference on failure:

- the **status** code equals the recorded one;
- the **envelope** is `plain`: the plugin never uses the original's `{data, dictionary}` compression; fixtures
  store the expanded body whatever the original sent, so bodies compare directly;
- the fixture is not one the widget would read differently when answered plain: the widget unwraps a top-level
  `data` object from any response without `posts`, so a compressed original whose expanded body itself has a
  top-level `data` object cannot be reproduced by a plain answer. Such a fixture always fails; resolve it with a
  spec decision for that route, not by editing the fixture;
- the **body**, normalized with the recorder's masking rules (ids, hashes, dates, tokens, run literals), equals the
  fixture's body. Object key order is ignored; array order is not. A renamed field is reported on both sides:

```
Response does not match fixture public/comments/create (POST /comments/{{ENTITY}}/comment):
  body.comment.author: missing (expected "<hex:1>")
  body.comment.authorId: unexpected (got "<hex:1>")
```

Placeholders such as `<oid:1>` are numbered in order of first appearance, visiting object keys in sorted order,
so the numbering does not depend on the order in which the plugin emits keys.
