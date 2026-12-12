<h1><img src="docs/images/plexus.svg" width="34" height="34" alt="" align="absmiddle"> Plexus</h1>

[![Latest version on Packagist](https://img.shields.io/packagist/v/neuromomentum/plexus)](https://packagist.org/packages/neuromomentum/plexus)
[![Downloads on Packagist](https://img.shields.io/packagist/dt/neuromomentum/plexus)](https://packagist.org/packages/neuromomentum/plexus)
[![Tests](https://github.com/neuromomentum-ai/plexus/actions/workflows/tests.yml/badge.svg)](https://github.com/neuromomentum-ai/plexus/actions/workflows/tests.yml)
[![PHP version](https://img.shields.io/packagist/dependency-v/neuromomentum/plexus/php)](https://packagist.org/packages/neuromomentum/plexus)
[![Laravel 12 or 13](https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20)](https://laravel.com)
[![MIT license](https://img.shields.io/packagist/l/neuromomentum/plexus)](LICENSE)

Plexus helps you add AI to the Laravel application you already have, without first building a stack around it. Think of an assistant that answers from your documents, or a sorter of incoming requests. The official `laravel/ai` SDK makes the call to a model. Plexus adds what you need around those calls: a flow you can see, a test on your own examples before it goes live, limits on what it may spend, and a record of what each run did.

We built it for our own Laravel site, and it runs there in production: the site's assistant and the collecting of news from RSS feeds. It is young (version 0.x) and still growing.

![A version of the flow decide on the dashboard's canvas: a chat trigger, the agent decide, the condition route, and the two outputs answered and declined.](docs/images/canvas.png)

This is a flow on the dashboard's canvas. A question comes in at `start`. The agent `decide` chooses whether to answer it, and the condition `route` follows that choice. An answer is passed on by the output `answered`, and a refusal is said by the output `declined` in fixed words, so the model cannot rephrase it.

## What it does

You draw a flow on a dashboard inside your application, at `/plexus`, behind your own gates. A flow is a graph of steps: calls to a model, choices between routes, fixed answers. Each change you save to the graph is a new version, kept in your database next to the earlier ones. Changing a flow needs no deploy.

Before a version that calls a model can be switched on, you test it. You write a few example questions and what a good answer must do. Plexus runs them against that version, which is what Plexus calls an evaluation, and will not switch the version on until the evaluation passes.

When it runs, from your code, the queue, a schedule or a webhook, Plexus first checks the limits you set. They say how many runs one caller or one conversation may start, how much the flow may spend in a day and a month, and whether its provider has failed too often. Each run that starts is stored with its steps, so you can read what the model was given, what it answered and what it cost.

## What it does not do yet

Plexus is young, and some things are not there yet:

- It does not stream an answer word by word.
- It does not search across many documents; an agent reads the documents it is given whole.
- It does not switch to another provider when one fails. If you set a breaker, it rests the flow after repeated failures.
- It cannot continue a failed run from the step that failed; you run it again.
- It ships one tool, which reads a feed; other tools are your application's own code.

Streaming, search over many documents, retrying one failed step and more ready-made tools are on the [roadmap](ROADMAP.md). If you need something that is missing, [open an issue](https://github.com/neuromomentum-ai/plexus/issues): the order of the work can change with what people ask for.

## Do you need it?

Plexus fits when you are about to put your first feature that calls a model into a Laravel application and want the checks in place before it meets your users. If your application has one agent that rarely changes, `laravel/ai` alone is less to learn. If you have already built the check before release, the limits and the record of each run yourself, and they work, you do not need Plexus. [Why Plexus](docs/why-plexus.md) says why we built it and how it sits beside the tools you may already have.

## Requirements

- PHP 8.3 or later.
- Laravel 12 (12.62 or later) or Laravel 13 (13.15 or later), and `laravel/ai` 1.4 or later, which Composer installs with Plexus.
- A database Laravel supports. Its suite runs on SQLite, on MariaDB 11.4, the database of its first host, on MySQL 8.4, and on PostgreSQL 18, each in its own job of the CI on every push.
- A provider's key for `laravel/ai`, only once a flow calls a model.

The full list, with what an older MariaDB or MySQL needs, is in [Installation](docs/reference/installation.md).

## Installation

```bash
composer require neuromomentum/plexus
php artisan plexus:install
php artisan migrate
```

`plexus:install` publishes `config/plexus.php` and copies the dashboard's built files to `public/vendor/plexus`: without them the dashboard has no files. Run it again after each update of the package.

## Quick start

A flow that answers with fixed text, so no model is called and no key is needed. Five minutes from here to a run on the screen.

<!-- sample: quick-start-gate -->
```php
<?php

// 1. app/Providers/AppServiceProvider.php: who may open the dashboard
use Illuminate\Support\Facades\Gate;

Gate::define('viewPlexus', fn ($user = null) => app()->environment('local') || $user?->email === 'you@example.com');
```

<!-- sample: quick-start -->
```bash
# 2. bring in the example flow that ships with the package
php artisan plexus:import vendor/neuromomentum/plexus/examples/hello.json
php artisan plexus:activate hello 1

# 3. run it from the console
php artisan plexus:run hello --input="Hi"
```

Step 1 can wait while you try Plexus on your own machine: in the `local` environment a gate your application has not defined lets everyone in. In step 1 the `use` line goes at the top of the file and the `Gate::define` line inside `boot()`. A gate you define decides in every environment, `local` included, so this one lets everyone in while `APP_ENV` is `local`, and you can open the dashboard before your application has a sign-in; anywhere else only the address it names gets in.

The last command prints `Hello from Plexus.`. Open `/plexus` in your browser: the flow `hello` is under Flows, and its run under Runs, with its two steps and what each returned. [Getting started](docs/getting-started.md) takes the same steps one at a time, runs the flow from the dashboard and from code, and adds a model.

![A run's page in the Plexus dashboard: what was asked and answered, the route on the graph from start through reply to answered, the table of its three steps, and what the reply step was given and returned.](docs/images/run.png)

The picture is a run from the repository's demo data, of a flow whose step `reply` is an agent. A run of `hello` has two steps, `start` and `end`, and calls no model.

<!-- sample: quick-start-gate-refused -->
```bash
# 4. a flow that calls a model cannot go live untested
php artisan plexus:import vendor/neuromomentum/plexus/examples/decide.json
php artisan plexus:activate decide 1
```

The second command refuses with "A version that calls a model needs a passed evaluation." Nothing is called and no key is needed for it.

To get it through, put a key for `laravel/ai`'s default provider (OpenAI, unless your `config/ai.php` names another) in `.env` and run `php artisan plexus:eval decide 1`. It shows an estimate and asks before it spends: each of the four example questions, the flow's cases, is run three times. If the evaluation passes, `plexus:activate decide 1` goes through; if not, version 1 stays a draft. [Evaluating a flow](docs/guides/evaluating.md) says how cases and the gate work.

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
[Schedules](docs/guides/schedules.md)<br>
[Webhooks](docs/guides/webhooks.md)<br>
[Skills](docs/guides/skills.md)<br>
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

What each page describes is in [the documentation's index](docs/README.md).

## Contributing, security and changes

[CONTRIBUTING.md](CONTRIBUTING.md) says how Plexus is developed and tested and how to send a change, [SECURITY.md](SECURITY.md) how to report a vulnerability privately, [CHANGELOG.md](CHANGELOG.md) what each version changed, and [ROADMAP.md](ROADMAP.md) what comes next.

## License

MIT. See [LICENSE](LICENSE). The built dashboard carries libraries and fonts under licences of their own: see [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).
