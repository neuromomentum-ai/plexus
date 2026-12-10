<h1><img src="docs/images/plexus.svg" width="34" height="34" alt="" align="absmiddle"> Plexus</h1>

[![Latest version on Packagist](https://img.shields.io/packagist/v/neuromomentum/plexus)](https://packagist.org/packages/neuromomentum/plexus)
[![Downloads on Packagist](https://img.shields.io/packagist/dt/neuromomentum/plexus)](https://packagist.org/packages/neuromomentum/plexus)
[![Tests](https://github.com/neuromomentum-ai/plexus/actions/workflows/tests.yml/badge.svg)](https://github.com/neuromomentum-ai/plexus/actions/workflows/tests.yml)
[![PHP version](https://img.shields.io/packagist/dependency-v/neuromomentum/plexus/php)](https://packagist.org/packages/neuromomentum/plexus)
[![Laravel 12 or 13](https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20)](https://laravel.com)
[![MIT license](https://img.shields.io/packagist/l/neuromomentum/plexus)](LICENSE)

Visual AI agent flows for Laravel, built on the official `laravel/ai` SDK. Draw a flow as a graph of nodes, keep every version of it in your own database, prove a version with an evaluation before it goes live, and run it inside your application, with no second server.

![A version of the flow decide on the dashboard's canvas: a chat trigger, the agent decide, the condition route, and the two outputs answered and declined.](docs/images/canvas.png)

## Why Plexus

<table>
<tr>
<td width="50%" valign="top"><b>Flows are data, versions are hashed</b><br>A flow lives in your database. Each version is immutable and hashed; compare two, export one as a file, import it elsewhere.</td>
<td width="50%" valign="top"><b>Evaluated before it goes live</b><br>A version that calls a model is activated only after an evaluation of that exact version has passed its gate.</td>
</tr>
</table>
<table>
<tr>
<td width="50%" valign="top"><b>A dashboard to build and watch</b><br>Draw and edit the graph, run it now, follow a run step by step, read conversations, set models and limits.</td>
<td width="50%" valign="top"><b>Fences in front of every run</b><br>Rate limits, a day and a month budget, and a breaker that rests a flow while its provider keeps failing.</td>
</tr>
</table>
<table>
<tr>
<td width="50%" valign="top"><b>Started your way</b><br>From your code, on the queue, by a schedule or by a webhook, each run recorded with every step.</td>
<td width="50%" valign="top"><b>Skills and knowledge</b><br>Give agents instructions for occasional tasks and whole documents to answer from, kept with each version.</td>
</tr>
</table>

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

## Documentation

<table>
<tr>
<td valign="top">

**Start**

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
