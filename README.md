<h1><img src="docs/images/plexus.svg" width="34" height="34" alt="" align="absmiddle"> Plexus</h1>

[![Latest version on Packagist](https://img.shields.io/packagist/v/neuromomentum/plexus)](https://packagist.org/packages/neuromomentum/plexus)
[![Downloads on Packagist](https://img.shields.io/packagist/dt/neuromomentum/plexus)](https://packagist.org/packages/neuromomentum/plexus)
[![Tests](https://github.com/neuromomentum-ai/plexus/actions/workflows/tests.yml/badge.svg)](https://github.com/neuromomentum-ai/plexus/actions/workflows/tests.yml)
[![PHP version](https://img.shields.io/packagist/dependency-v/neuromomentum/plexus/php)](https://packagist.org/packages/neuromomentum/plexus)
[![Laravel 12 or 13](https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20)](https://laravel.com)
[![MIT license](https://img.shields.io/packagist/l/neuromomentum/plexus)](LICENSE)

![Plexus: visual AI agent flows for Laravel, installed with composer require neuromomentum/plexus. Below, the flow decide on the dashboard's canvas: a chat trigger, the agent decide, the condition route, and the two outputs answered and declined.](docs/images/banner.png)

Plexus helps you add AI to the Laravel application you already have, without first building a stack around it. That could be an assistant that answers from your documents, or something that sorts incoming requests. The official `laravel/ai` SDK makes the call to a model. Plexus adds what you need around those calls: a flow you can see, a test on your own examples before it goes live, limits on what it may spend, and a record of what each run did.

We built it for our own Laravel site, where it runs the site's assistant and collects news from RSS feeds in production. It is still young (version 0.x).

The picture above shows a flow on the dashboard's canvas. A question comes in at `start`, the agent `decide` chooses whether to answer it, and the condition `route` follows that choice. An answer goes out through `answered`. A refusal goes out through `declined`, which always uses the same fixed words, so the model cannot rephrase it.

## What it does

You draw a flow on a dashboard inside your application, at `/plexus`, and your own gates decide who may open it. A flow is a graph of steps: calls to a model, choices between routes, fixed answers. Each change you save to the graph is a new version, kept in your database next to the earlier ones. Changing a flow needs no deploy.

Before a version that calls a model can be switched on, you test it. You write a few example questions and describe what a good answer must do. Plexus runs the questions against that version and checks the answers. This is called an evaluation, and the version cannot be switched on until it passes.

When your code, the queue, a schedule, a webhook, an event in your application, the end of another flow's run, a mail or an agent outside your application starts a flow, Plexus first checks the limits you set. You can limit how many runs one caller or one conversation may start, and how much the flow may spend in a day and a month. You can also have the flow pause for a while when its provider keeps failing. Each run that starts is stored with its steps, so you can read what the model was given, what it answered and what it cost.

Something that happens in your application can start a flow too: a record (an Eloquent model) is created, updated or deleted, or a Laravel event is raised. Your code names the record or the event, and the fields that may go into a run. The end of a flow's run can start another flow, with the fields of its output that you choose. So can a mail: your application receives it and hands it over with `Plexus::received()`, and its sender, recipient, subject and text go into the run. A new trigger only watches. It shows what it would have started, and starts nothing until a person turns it on. See [Triggers](docs/guides/triggers.md).

One flow can call another at one of its steps and go on with what that flow returns. The called flow's own limits are checked first. See [A flow that calls a flow](docs/guides/building-a-flow.md#a-flow-that-calls-a-flow).

You can offer a flow as a tool to an agent outside your application, such as an assistant in an editor. The agent calls it over MCP with a token you made, and gets what the run returned. See [Outside agents](docs/guides/outside-agents.md).

A flow can also stop and wait for a person's yes or no, or for a set time, and go on later. Use it when someone should approve a draft before it is published, for example. See [Waiting](docs/guides/waiting.md).

A failed run can be sent on from the step that failed. See [A failed run goes on](docs/guides/background-runs.md#a-failed-run-goes-on).

## What it does not do yet

- Answers are not streamed word by word. They arrive in one piece.
- There is no search over many documents. An agent reads the documents you give it, whole.
- It does not switch to another provider when one fails. If you set a breaker, it pauses the flow after repeated failures.
- It comes with one tool, which reads a feed. Any other tool is code you write in your application.

Streaming, search over many documents and more ready-made tools are on the [roadmap](ROADMAP.md). If you need something that is missing, [open an issue](https://github.com/neuromomentum-ai/plexus/issues): the order of the work can change with what people ask for.

## Do you need it?

Plexus fits when you are about to put your first feature that calls a model into a Laravel application and want the checks in place before your users see it. If your application has one agent that rarely changes, `laravel/ai` alone is less to learn. If you have already built the check before release, the limits and the record of each run yourself, and they work, you do not need Plexus. [Why Plexus](docs/why-plexus.md) explains why we built it and how it fits next to tools you may already have.

## Requirements

- PHP 8.3 or later.
- Laravel 12 (12.62 or later) or Laravel 13 (13.15 or later), and `laravel/ai` 1.7 or later and `laravel/mcp` 1.4 or later, which Composer installs with Plexus.
- A database Laravel supports. Plexus is tested on SQLite, MariaDB 11.4, MySQL 8.4 and PostgreSQL 18.
- An API key for a provider `laravel/ai` supports, but only once a flow calls a model.

The full list, with what an older MariaDB or MySQL needs, is in [Installation](docs/reference/installation.md).

## Installation

```bash
composer require neuromomentum/plexus
php artisan plexus:install
php artisan migrate
```

`plexus:install` publishes `config/plexus.php` and copies the dashboard's built files to `public/vendor/plexus`; the dashboard does not work without them. Run it again after each update of the package.

## Quick start

It takes about five minutes to see your first run. The flow `hello` answers with fixed text, so no model is called and no key is needed.

<!-- sample: quick-start-gate -->
```php
<?php

// 1. app/Providers/AppServiceProvider.php: who may open the dashboard
use Illuminate\Support\Facades\Gate;

Gate::define('viewPlexus', fn ($user = null) => app()->environment('local') || $user?->email === 'you@example.com');
```

<!-- sample: quick-start -->
```bash
# 2. bring in the example flows that ship with the package
php artisan plexus:examples

# 3. run one from the console
php artisan plexus:run hello --input="Hi"
```

You can skip step 1 while you try Plexus on your own machine: in the `local` environment a gate your application has not defined lets everyone in. When you do add it, the `use` line goes at the top of the file and the `Gate::define` line inside `boot()`.

A gate you define decides in every environment, `local` included. This one lets everyone in while `APP_ENV` is `local`, so you can open the dashboard before your application has a sign-in. Anywhere else, only the address it names gets in.

Step 2 brings in `hello` and `decide`, and says that the third example, `news`, is left out until you register its tool. The last command prints `Hello from Plexus.`. Open `/plexus` in your browser: the flow `hello` is under Flows, and its run is under Runs, with its two steps and what each returned. [Getting started](docs/getting-started.md) brings in `hello` by hand, one command at a time, runs it from the dashboard and from code, and adds a model.

![A run's page in the Plexus dashboard: what was asked and answered, the route on the graph from start through reply to answered, the table of its three steps, and what the reply step was given and returned.](docs/images/run.png)

The picture shows a run from the repository's demo data, of a flow whose step `reply` is an agent. Your run of `hello` has two steps, `start` and `end`, and calls no model.

<!-- sample: quick-start-gate-refused -->
```bash
# 4. a flow that calls a model cannot go live untested
php artisan plexus:activate decide 1
```

The command refuses with "A version that calls a model needs a passed evaluation." It calls no model and needs no key.

With a key for `laravel/ai`'s default provider (OpenAI, unless your `config/ai.php` names another) in `.env`, `php artisan plexus:run decide 1 --input="What do you build?"` plays version 1 as a draft and prints its answer. It calls the model without asking first, and your provider charges for the call. To get past the refusal, run `php artisan plexus:eval decide 1`. The command asks before it spends anything, but it cannot estimate the cost of a flow's first evaluation. If you agree, it runs each of the four example questions, the flow's cases, three times. If the evaluation passes, `plexus:activate decide 1` goes through; if not, version 1 stays a draft. [Evaluating a flow](docs/guides/evaluating.md) explains how cases and the gate work.

A third example, `examples/news.json`, is a flow that a schedule starts: it reads a news feed, drafts a digest, has a judge check it and waits for a person's yes. [Waiting for a person or a time](docs/guides/waiting.md#the-two-nodes) says how to set it up. `plexus:examples` brings it in once its tool is registered.

## Documentation

<table>
<tr>
<td valign="top">

**Start**

[Why&nbsp;Plexus](docs/why-plexus.md)<br>
[Getting&nbsp;started](docs/getting-started.md)<br>
[The&nbsp;ideas](docs/the-ideas.md)<br>
[A&nbsp;worked&nbsp;example](docs/a-worked-example.md)

</td>
<td valign="top">

**Guides**

[The&nbsp;dashboard](docs/guides/dashboard.md)<br>
[Building&nbsp;a&nbsp;flow](docs/guides/building-a-flow.md)<br>
[Evaluating&nbsp;a&nbsp;flow](docs/guides/evaluating.md)<br>
[Running&nbsp;in&nbsp;the&nbsp;background](docs/guides/background-runs.md)<br>
[Waiting](docs/guides/waiting.md)<br>
[Schedules](docs/guides/schedules.md)<br>
[Webhooks](docs/guides/webhooks.md)<br>
[Triggers](docs/guides/triggers.md)<br>
[Outside&nbsp;agents](docs/guides/outside-agents.md)<br>
[Skills](docs/guides/skills.md)<br>
[Tools](docs/guides/tools.md)<br>
[Knowledge](docs/guides/knowledge.md)<br>
[Fences](docs/guides/fences.md)<br>
[Settings](docs/guides/settings.md)

</td>
<td valign="top">

**Reference**

[Node&nbsp;types](docs/reference/node-types.md)<br>
[The&nbsp;flow&nbsp;file&nbsp;format](docs/reference/flow-file.md)<br>
[Extending](docs/reference/extending.md)<br>
[The&nbsp;console](docs/reference/console.md)<br>
[What&nbsp;a&nbsp;run&nbsp;records](docs/reference/run-records.md)<br>
[Housekeeping](docs/reference/housekeeping.md)<br>
[Installation](docs/reference/installation.md)<br>
[Configuration](docs/reference/configuration.md)<br>
[Beside&nbsp;`laravel/ai`](docs/reference/beside-laravel-ai.md)

</td>
</tr>
</table>

The [documentation index](docs/README.md) says what each page covers.

## Contributing, security and changes

- [CONTRIBUTING.md](CONTRIBUTING.md): how Plexus is developed and tested, and how to send a change.
- [SECURITY.md](SECURITY.md): how to report a vulnerability privately.
- [CHANGELOG.md](CHANGELOG.md): what changed in each version.
- [ROADMAP.md](ROADMAP.md): what comes next.

## License

MIT. See [LICENSE](LICENSE). The built dashboard includes libraries and fonts under their own licences: see [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).
