[Plexus](../README.md) › [Docs](README.md) › Getting started

# Getting started

By the end of this page your application holds a flow, has run it, and you have read the run in the dashboard: every step, what its node was given and what it gave. Then you add a model and see that a version that calls one has to pass an evaluation first.

> You know Laravel: an application, its `.env`, its gates and `php artisan`. This page does not teach them.

On this page: [1. Install](#1-install) · [2. Open the dashboard](#2-let-someone-open-the-dashboard) · [3. Bring in a flow](#3-bring-in-a-flow) · [4. Run it](#4-run-it) · [5. Read the run](#5-read-the-run) · [6. Add a model](#6-add-a-model) · [Next](#next)

## 1. Install

```bash
composer require neuromomentum/plexus
php artisan plexus:install
php artisan migrate
```

Laravel finds the service provider and the `Plexus` facade by itself. `plexus:install` publishes `config/plexus.php` and copies the dashboard's built files to `public/vendor/plexus`: without them the dashboard has no files. `migrate` makes Plexus's tables, each prefixed `plexus_`. Run both again after every update of the package. What Plexus needs from PHP, Laravel and the database is in [Installation](reference/installation.md).

## 2. Let someone open the dashboard

The dashboard is at `/plexus` in your application, and gates your application defines decide who may do what there. Define three, in the `boot()` method of your `App\Providers\AppServiceProvider`:

- `viewPlexus`, to open the dashboard at all;
- `runPlexus`, to run a flow from it with "Run now", or a version, a draft too, from the editor;
- `editPlexus`, to edit a version on the canvas and save it, as step 6 does.

The `use` line goes at the top of the file, and the `Gate::define` lines go inside `boot()`.

<!-- sample: getting-started-gates -->
```php
<?php

use Illuminate\Support\Facades\Gate;

Gate::define('viewPlexus', fn ($user = null) => app()->environment('local') || $user?->email === 'you@example.com');
Gate::define('runPlexus', fn ($user = null) => app()->environment('local') || $user?->email === 'you@example.com');
Gate::define('editPlexus', fn ($user = null) => app()->environment('local') || $user?->email === 'you@example.com');
```

A gate you define decides in every environment, `local` included. These three let everyone in while `APP_ENV` is `local`, so you can try the dashboard before your application has a sign-in. Anywhere else, only the address they name gets in. A gate that is not defined lets everyone in while the environment is `local`, and nobody anywhere else, so on a server this step is what opens the dashboard. The other gates, and whom each should be given to, are in [Who may open it](guides/dashboard.md#who-may-open-it).

## 3. Bring in a flow

Plexus ships three example flows. Start with `examples/hello.json`: import it and activate its version 1.

<!-- sample: getting-started -->
```bash
php artisan plexus:import vendor/neuromomentum/plexus/examples/hello.json
php artisan plexus:activate hello 1
```

`hello` has two nodes: a chat trigger and an output that answers with fixed text. It calls no model, so it needs no key, and may be activated at once, without an evaluation. `plexus:import` stores the file as version 1 of the flow `hello`, a draft, and prints its number and hash. `plexus:activate` makes that version the one the flow runs.

`php artisan plexus:examples` brings in every example flow at once, activates the one that calls no model, and leaves a flow that is already there as it is. The example `news` waits until its tool is registered.

## 4. Run it

**From the console.** `plexus:run` runs the flow in the process that calls it and prints the answer:

<!-- sample: getting-started-run -->
```bash
php artisan plexus:run hello --input="Hi"
```

```text
Hello from Plexus.
```

**From the dashboard.** "Run now" puts a run on your application's queue, and a queue worker plays it: the dashboard never plays a run inside the request. Laravel's default `database` queue connection is enough; start a worker for it in a terminal of its own:

```bash
php artisan queue:work
```

With the worker running, open `/plexus`, go to the Versions of the flow `hello`, and press "Run now" at the head of the box "How this flow is started". Type a text, press "Run now" in the dialog, and the page takes you to the run. [A queue worker for Plexus](guides/background-runs.md#a-queue-worker-for-plexus) says how to set up a worker for a real application.

On a connection that plays a job inside the request that hands it over, such as `sync`, the dashboard refuses the run and says "Nothing can be run from here: this host's queue would play the run inside the request." On the console `plexus:run` needs no worker, since it plays the run in its own process.

**From code.** `Plexus::run()` runs the flow's active version in the process that calls it, as the console did:

<!-- sample: getting-started-from-code -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

$run = Plexus::run('hello', ['text' => 'Hi']);

$run->status;          // 'done'
$run->output['text'];  // 'Hello from Plexus.'
```

`Plexus::queue()` asks for the same run on the queue instead (see [Background runs](guides/background-runs.md)).

A flow's trigger may name the fields a run is given (see [`trigger.manual`](reference/node-types.md#triggermanual)). Then both calls check the input against them first. An input that does not fit throws `NeuroMomentum\Plexus\Exceptions\InputDoesNotFit`, and nothing runs. If your code catches exceptions by name, name this one too. The trigger of `hello` names no field, so its input is not checked.

## 5. Read the run

Open "Runs" in the dashboard's head: every run of `hello` is there, newest first. A run's page says what was asked and what was answered, draws the route the run took on the graph, and lists its steps. Choose a step to read what its node was given and what it returned, and, for a step that called a model, its tokens and cost.

![A run's page in the Plexus dashboard: what was asked and answered, the route on the graph from start through reply to answered, the table of its three steps, and what the reply step was given and returned.](images/run.png)

The picture shows a run from the repository's demo data, of a flow whose step `reply` is an agent. Your run of `hello` has two steps, `start` and `end`, and no tokens or cost; a trigger and an output record nothing as given, so each says "Nothing recorded." there and shows only what it returned. What a run stores is described in [What a run records](reference/run-records.md).

## 6. Add a model

The flow `hello` calls no model. To give it one:

1. Put a provider's key in `.env`, as `laravel/ai` reads it, for example `ANTHROPIC_API_KEY` for Anthropic. The dashboard's Settings page then says that the provider has a key.
2. Open the canvas of version 1 (the flow's name on the Flows page opens it). Add an `agent` node between `start` and `end`, give it instructions, choose its provider and model (left empty, `laravel/ai`'s defaults are used), and set the output's text to `{{ last.text }}`, so that it says what the agent answered. [Building a flow](guides/building-a-flow.md) describes each of these edits.
3. Save. The edit is stored as version 2, a draft, and version 1 stays the one the flow runs.
4. Run the draft from the console by its number:

```bash
php artisan plexus:run hello 2 --input="Hi"
```

Version 2 cannot be activated yet. A version whose graph calls a model goes live only after an evaluation of that exact version has passed. An evaluation runs your own example questions, the flow's cases, against that version and checks the answers. Until one passes, `plexus:activate hello 2` refuses with "A version that calls a model needs a passed evaluation." and the version runs only as a draft. [Evaluating a flow](guides/evaluating.md) describes how to write the cases and run the evaluation. For a finished set of cases, look in the second example flow, `examples/decide.json`. The third, `examples/news.json`, is started by a schedule, reads a news feed, has a judge check the draft and waits for a person's yes; [Waiting for a person or a time](guides/waiting.md#the-two-nodes) says what it needs before it runs.

## Next

- [The ideas](the-ideas.md): flows, versions, nodes, runs and threads, in one page.
- [Building a flow](guides/building-a-flow.md) on the canvas.
- [Running in the background](guides/background-runs.md), by a [schedule](guides/schedules.md) or a [webhook](guides/webhooks.md).

[← README](../README.md) | [The ideas →](the-ideas.md)
