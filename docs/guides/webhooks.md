# Webhooks

This page describes how a flow is started by a call from another service: how a hook is turned on, its address, its tokens, the answers it gives and what it never lets out. It is for the developer who connects another service to a flow.

## Webhooks

Another service can start a flow with a request to an address of your application. It sends `POST {path}/{slug}` with a token of the flow, and the address asks for a queued run of the flow's active version, as `Plexus::queue()` does (see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)), and answers at once with the run's id. A worker plays the run later, and its result is not returned: the caller is told that a run was asked for, never what it said. **A request sent twice without an `Idempotency-Key` header is two runs.** A hook needs a path named for it (below), a token made with `php artisan plexus:hook-token`, a queue and a worker for it (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)), and the migration `2026_12_04_000002_create_plexus_hook_tokens` (see [Requirements and install](../reference/installation.md)).

**When a hook answers.** A flow's hook answers only while its active version starts at `trigger.webhook`: the one trigger its graph holds is of that type. Tokens held by a flow whose active version starts elsewhere, or that has no active version, are kept, asleep, and its address answers 409. Nothing else is tightened: code (`Plexus::run()`, `Plexus::queue()`), the console and a schedule start a flow as before, whatever its trigger. Changing a flow to start at a webhook is a new version, evaluated and activated like any other.

**Turning hooks on.** Hooks are off until a path is named: `plexus.hooks.path`, or `PLEXUS_HOOKS_PATH`. With none (`null`, `false` or an empty text) the package registers no route at all, and the address answers whatever the host's own routes answer. The key as a host's `config/plexus.php` would hold it, with a throttle (see "What a host should throttle"):

<!-- sample: hooks-config -->
```php
<?php

return ['hooks' => ['path' => 'hooks', 'middleware' => ['throttle:60,1']]];
```

The other two sub-keys, `domain` and `max_bytes`, are read at their defaults: each sub-key is defaulted by itself where it is read, so setting one leaves the others.

A path is segments of letters, digits, `-` and `_` with one slash between them, at most 100 characters (`hooks`, `api/v1/hooks`, `0`). It is read exactly as written and never mended: a slash at either end, a dot, a brace, a blank or a letter outside ASCII is a fault. A fault turns hooks off. No route is registered and nothing is thrown, since a throw at boot would take every page of a running host down; `plexus:hook-token` says why in one line (see "Tokens"). The faults, in the order they are looked for, as that line says them:

- `plexus.hooks.path must be a string.`
- `plexus.hooks.path must be segments of letters, digits, - or _ with one slash between them, at most 100 characters.`
- `plexus.hooks.domain must be a host name, as hooks.example.com, or null.`
- `plexus.hooks.path may not be the dashboard's path or lie under it.`

`domain` (`PLEXUS_HOOKS_DOMAIN`) limits the address to one domain, as the dashboard's does. It is a host name of letters, digits, dots and hyphens, or `null` (an empty text is none too); anything else is the third fault. The last fault is looked for only while the dashboard is on, and not when the two are given different domains (compared without regard to case): the dashboard's catch-all would answer a path under its own. The route is registered before the host's own, as the dashboard's are (see [Where it lives](dashboard.md#where-it-lives)), so a path is to be one the host uses for nothing else. A host that has cached its routes has the hook's route in the cache as it was when the cache was made: it caches again, `php artisan route:cache`, after it names or changes a path.

The address is outside the `web` group and outside the dashboard's `middleware`: it has no session, no check against forged requests and no cookie, and none of the dashboard's gates (see [Who may open it](dashboard.md#who-may-open-it)). The token is the one thing it asks. The framework's own global middleware still runs, and so does `hooks.middleware`, the host's own list, which holds none by default.

**The address.** `POST {path}/{slug}`, with the header `Authorization: Bearer <token>` and a body that is a JSON object sent as JSON:

<!-- sample: hook-call -->
```bash
curl -X POST https://example.com/hooks/decide \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: order-1042-paid' \
  -d '{"text":"Order 1042 was paid."}'
```

`<token>` stands for a token the console printed. The scheme is read in any case, and the token follows it after one space or more, and nothing follows the token. The slug is one segment: `{path}/a/b` is a 404. Any other method is the framework's 405 with `Allow: POST`, and `OPTIONS` is its bare 200 with the same header. The package sends no CORS header, since a token does not belong in a browser. A web server that does not pass the `Authorization` header on to PHP leaves every call a 401: check that yours does. Call the address over HTTPS: the package cannot see behind a proxy whether a request came so, and does not enforce it.

**Tokens.** `php artisan plexus:hook-token <flow> <name>` makes a token of the flow and prints it. A token is `plx_` and 40 characters of `0-9A-Za-z`, drawn one by one by PHP's `random_int`: about 238 bits, so a token cannot be guessed. It is printed once. What is stored, in `plexus_hook_tokens`, is its SHA-256 and its last four characters, and the token itself is kept nowhere, so it cannot be shown again, only replaced. A flow may hold several, so that one is replaced without a gap: make the second, give it to the caller, then revoke the first. The dashboard makes and deletes tokens by the same calls, for one whom `triggerPlexus` allows (see [A webhook's tokens](dashboard.md)): the row is the same, made under the name `Plexus::actor()` gives and not `console`, and a token made in either place is listed and deleted in both. The command prints these lines, with `{name}`, `{flow}` and `{address}` in place of what varies, the token on a line of its own after the first:

- `Token {name} of {flow}, shown only now and stored nowhere in clear:`
- `Send it as the header "Authorization: Bearer <token>" with POST {address}.` The address is the one the route has on this host, with the application's URL.
- `Hooks are off on this host: no address answers until plexus.hooks.path names a path.` in the place of the line above while no path is named, and `Hooks are off on this host: {fault}` while one is named with a fault (one of the four above).
- `The hook of {flow} answers 409 until its active version starts at a webhook trigger.` Said when it is so, after the line about the address.

A name is 1 to 64 letters, digits, `-` and `_`, and each name of a flow is its own: two names that differ only by the case of their letters are one name, since the caller of a run is compared as the database compares it (see [The key](background-runs.md#running-a-flow-in-the-background)). `--by=<who>` says who made the token; without it, or with a blank, it is `console`. With no name, `php artisan plexus:hook-token <flow>` lists the flow's tokens, as a table with the columns `Name`, `Ends in` (an ellipsis and the token's last four characters), `Made by`, `Made` and `Last used` (a time in UTC, or `never`), and none of the secret, and then the lines about the address; a flow with none says `{flow} has no hook tokens.` `--revoke` deletes the flow's token of that name, exactly as it was written, and says `Revoked the token {name} of {flow}.` A revocation holds for calls that arrive after it: a call that is already past the token's lookup is still asked for. A flow's tokens go with the flow. A token is in no flow file and no version, so a flow imported elsewhere has none there. `Last used` is written when a call is let in, whatever is answered after, and at most once a minute.

The command exits 0 when it made, listed or revoked, and exits 1 with one line, and changes nothing, in each of these cases:

- `There is no flow {flow}.`
- `A token's name must be 1 to 64 letters, digits, - or _.`
- `The flow {flow} already has a token named {name}, whatever the case of its letters.`
- `The flow {flow} has no token named {name}.` Said of `--revoke`.
- `Name the token to revoke.` Said of `--revoke` with no name.

**The answers.** A call is answered in this order, and the first answer that fits is the one given. Every body is JSON, and every answer carries `Cache-Control: no-store`; a 401 also carries `WWW-Authenticate: Bearer`.

| Status | Body | When |
| --- | --- | --- |
| 401 | `{"message":"Unauthenticated."}` | The header is missing or misshapen, or the token is unknown, revoked or another flow's. |
| 413 | `{"message":"The body is larger than 65536 bytes."}` | The body is longer than `max_bytes`, which the sentence names (here the default). |
| 415 | `{"message":"The body must be JSON."}` | The body is not sent as JSON. |
| 422 | `{"message":"The body may nest at most 32 levels deep."}` | The body is nested deeper than that. |
| 422 | `{"message":"The body must be a JSON object."}` | The body is a list, a text, a number, or does not parse. |
| 422 | `{"message":"A number in the body is not finite."}` | A number in it is too large to be one, as `1e999`. |
| 422 | `{"message":"Idempotency-Key must be 1 to 128 visible ASCII characters with no space, sent once."}` | The header is sent twice, or is empty, or longer, or holds a blank or a character that is not visible ASCII. |
| 200 | `{"run":<run>,"status":"<status>"}` | The request names itself with a header this token has used: the first sending's run, as it stands now, and nothing is started. |
| 409 | `{"message":"The flow has no active version."}` | The flow has no active version. |
| 409 | `{"message":"The flow's active version does not start at a webhook trigger."}` | The hook is asleep. |
| 503 | `{"message":"Nothing was started: this host's queue would play the run inside the request."}` | The queue would play the run inside the request (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)). |
| 422 | `{"message":"The input does not fit what the flow takes.","problems":{"order":["order is required"]}}` | The body does not fit the fields the active version's trigger names (see [`trigger.webhook`](../reference/node-types.md#triggerwebhook)). `problems` holds the sentences by the field's path. |
| 503 | `{"message":"The flow cannot be run: a model it calls has no price.","reason":"unpriced"}` | A fence refuses: the flow has a budget and a model it calls has no price. |
| 503 | `{"message":"The flow is resting after repeated failures of its provider.","reason":"resting"}` | A fence refuses: the breaker rests the flow. |
| 503 | `{"message":"The flow's budget is spent.","reason":"budget"}` | A fence refuses: the day's or the month's budget is spent. |
| 429 | `{"message":"Too many runs of this flow were asked for. Try again later.","reason":"rate"}` | A fence refuses: a limit of the flow is reached. |
| 202 | `{"run":<run>,"status":"queued"}` | The run was stored and handed to the queue. |
| 500 | `{"message":"The run could not be asked for."}` | Something was thrown on the way. |

`<run>` is the run's id, a whole number. Under the table:

- **The 401 tells a stranger nothing.** It is the same for a missing header, a misshapen one, a wrong token, a revoked one and another flow's token, and the same whether or not the flow exists; no answer says which flows exist. Nothing of the body or of `Content-Length` is read before the caller is known, and the slug is in no statement the database is asked.
- **The 200 comes before the 409 and the refusals,** so a caller that sends again is told of its run while the flow sleeps, rests, is spent or its queue would play inside the request. `status` is the run's as the answer was written: a run that waits is `queued`, and a repeat sent later is told how the run stands then (`running`, `done`, `failed` or `refused`).
- **A fence's `message` is words the flow's own `refused` setting gives that reason** (see [A refused run](fences.md#a-refused-run)), which are written, perhaps, for a user and are given to the calling service as they are, or, when the setting gives none, the fixed sentence of the table. A reason that a host's own fences give, with neither, is a 503 with `The flow refused the run.` and that reason. The `reason` is `unpriced`, `resting`, `budget` or `rate`, the four of [A refused run](fences.md#a-refused-run); the fences are looked at in that order, and a limit alone is a 429.
- **The body is checked once, as it is.** Where the active version's trigger names the fields a run is given, the body must fit them: a required field given, and each field of its type. A key the trigger does not name passes, and the run is given the body unchanged. A request sent again with a key that holds a run gets its 200 before the check. A trigger that names no field checks nothing.
- **A refusal stores no run and holds no key.** A request refused when the run is asked for (the 422 of the input, the 429 and the 503s) is answered and not stored: the same key sent again once the fence has lifted is asked for.
- **No answer carries `Retry-After`,** since the package cannot tell the caller when a limit or a rest will end.
- **A caller gets the run's id and no more.** Its outcome is read on the dashboard's page of runs, narrowed to the runs of `webhook`, or heard in your code by `RunEnded` (see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)). There is no address to ask a run's result at.
- **The 500 is the answer to anything thrown,** whatever threw it. The exception is passed to Laravel's `report()` and the answer holds no word of it, so that a debug page never renders the request's `Authorization` header. When the queue refused the job, the run is stored `failed`, failure `queue` (see [A queue that cannot take the job](background-runs.md#running-a-flow-in-the-background)).

**Sent again.** `Idempotency-Key` names a request. It is 1 to 128 visible ASCII characters with no space, sent once; anything else is the fourth 422 of the table, since read as none it would make a second run of a request that named itself. The run's key is then `hook:<the token's id>:<the header>`, so two tokens never share a name (see [The key](background-runs.md#running-a-flow-in-the-background)). The same header from the same token answers 200 with the first sending's run as it stands now, and starts nothing; another token's same header is another key. The header is not required: a service that sends its notices again rarely sends it, and one that cannot is not shut out. **Without it a request sent twice is two runs.**

A run keeps its key whatever becomes of it. One that a fence refused when the job took it (the second asking), that expired on the queue or that was not handed to the queue still holds it, so the same header answers 200 with that run, `refused` or `failed`, until `plexus:prune` deletes the run after `retention_days`; after that the same header starts a new run. Keys are compared as the database compares them: on MariaDB and MySQL two headers that differ only by the case of their letters are one key, and SQLite counts them apart. The body of a repeat is not compared with the first's, though it must still be one the address takes: a 413, 415 or 422 is answered before the key is looked at.

**The body.** The body is the run's input. It is decoded once, to arrays, and stored as the run's `input` and, since the trigger passes its input on, as its first step's output. It is a stranger's words, as a chat user's message is: a flow that puts it in a prompt gives a model a stranger's words, and is written to take them so. `{}` is an input like another. An object whose keys are `0`, `1`, … is stored as a list, as PHP reads it. A body's whole float (`10.0`) is a float in the run's input, so a condition's `equals` or `in` of whole numbers does not hold for it (see [Condition](../reference/node-types.md#condition)).

`max_bytes` is `65536` by default and is read as at least 1 and at most `262144` (256 KiB), whatever is configured: the body is decoded to arrays and stored twice. A body longer than that is a 413, by the `Content-Length` header when it says so, with nothing read, and else by what is read: the package reads at most `max_bytes` + 1 bytes of the body, and only after the token is known, so a stranger's body is read by nobody. That is all the package bounds. Before any of its code, the host's own web server and PHP answer for a body past their own limits (a body past PHP's `post_max_size` is answered by the framework's `ValidatePostSize` with its own 413, an HTML page), and the framework's global middleware, `TrimStrings` and `ConvertEmptyStringsToNull`, decodes a JSON body sent to any address of a host before a route is chosen. What bounds a stranger's body here, as everywhere in an application, is the host's web server and `post_max_size`, not the package. A body may nest 32 levels, the top object being the first.

**What a host should throttle.** The route has no throttle of its own. Laravel's counts by the address a request comes from, which behind a proxy that the host has not told it to trust is one address for every caller, and the right number is the calling service's. A host adds its own to `hooks.middleware`, as the sample above does, and should. A token cannot be guessed, so a throttle guards load and not the secret. What bounds spending is the flow's own `limits` and `budget` (see [Fences](fences.md)): a limit `by: caller` counts each token apart, as `hook:<name>`. A limit holds for calls that come at once too (see [Rate limits](fences.md#rate-limits)). A budget holds to the runs in flight (see [The fences, twice](background-runs.md#running-a-flow-in-the-background)), so a flow with a hook should have a limit `by: caller` as well as a budget.

**What a hook's run is.** A queued run, so everything said of one in [Running a flow in the background](background-runs.md#running-a-flow-in-the-background) holds: it is a row stored `queued`, a worker plays it on the runs' queue, it expires after `expire_minutes` when no worker takes it, the fences that speak of the flow are asked a second time when the job takes it, it has the flow's deadline, and it raises `RunEnded`. Its `triggered_by` is `webhook`, its `caller` is `hook:<the token's name>`, its `input` is the body, its key is the one above or none, and it has no thread and no tag: a caller cannot choose either. Its version is the one active when it was asked for. It is inside the flow's own limits, budget and breaker, and outside any ceiling of your own that a host keeps for its chats, since nothing of the host asks. On a queue that would play a job inside the request (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)) nothing is started and the answer is the 503.

**What never leaves.** The token is in no log line the package writes, in no row but its hash and its last four characters, in no job, no flow file, no export and no answer after the console's and the dashboard's (the one answer of `POST api/flows/{slug}/hook-tokens`, which carries `Cache-Control: no-store`). Where Laravel Telescope or Debugbar is installed, the package itself leaves the address of `POST …/hook-tokens` out of both (`telescope.ignore_paths`, `debugbar.except`), so neither keeps that token in clear (but a host that sets `telescope.only_paths` makes Telescope skip `ignore_paths`, so it must keep the dashboard's path out of `only_paths` itself). The address of `POST …/agent-tokens`, which answers the token of an outside agent, is left out of both in the same way. A logging middleware of your own that writes bodies is yours to set: leave the paths of `POST …/hook-tokens` and `POST …/agent-tokens` out of it. The address reads a token from the header and from nowhere else: not from the path, the query or the body. A host's own error reporter may attach a request's headers to what it reports, and is to be told to leave `Authorization` out. A failed statement's message, which a host may log, can hold a token's SHA-256, since the framework writes a statement's bindings into it, and never the token.

An agent that needs the flow's answer can call it as a tool in place of a webhook (see [Outside agents](outside-agents.md)). That address has a path, tokens and a configuration group of its own.

What a webhook does not do: wait for the run, return its output, verify a service's signature, accept a token in the address, or let a caller choose a tag or a thread. The dashboard shows a flow's hook: the address or why none answers, each token's name, last four characters, maker, day and last use, and when the hook is asleep or its queue would play a run inside the request (see [How a flow is started](dashboard.md)); and one whom `triggerPlexus` allows makes and deletes its tokens there, on a flow whose active version starts at a webhook trigger and, to make one, while an address answers (see [A webhook's tokens](dashboard.md)); a flow whose active version is started some other way keeps its tokens asleep, and one whom `triggerPlexus` allows can delete them in the box under "Tokens, asleep" (see "What sleeps" on [the dashboard's page](dashboard.md)). A token made there is shown once, in the dialog that made it, and the page does not show a token again or its hash; the console (`php artisan plexus:hook-token`) is the way to make one for a flow whose active version starts elsewhere.
