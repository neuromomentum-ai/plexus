# Installation

This page lists what Plexus needs from PHP, Laravel and the database, the migrations it brings, the steps that install it, and what the updates to 0.7.0, 0.6.2, 0.6.0, 0.5.0, 0.4.1 and 0.4.0 ask of you. Read it before you install Plexus in an application, and again before you update it.

## Requirements and install

Plexus needs PHP 8.3 or later, Laravel 12 (12.62 or later) or Laravel 13 (13.15 or later), and `laravel/ai` 1.7 or later and `laravel/mcp` 1.4 or later, which Composer installs with it. The schedules (see [Schedules](../guides/schedules.md)) need the cron library `dragonmantank/cron-expression` (`^3.4`), the range the framework itself asks for, which Laravel installs already.

The suite runs on every push on SQLite under Laravel 12 and Laravel 13 (PHP 8.3 and 8.4), on MariaDB 11.4, once with the `mariadb` driver and once with the `mysql` driver (`utf8mb4` with Laravel's default collation, strict mode), on MySQL 8.4 and on PostgreSQL 18, each in a job of its own in the CI. `make test-pgsql` runs it on PostgreSQL 18, and exits with the suite's own status; `make test-mysql` runs it on MySQL 8.4. On MySQL a JSON column does not keep the order of an object's keys, so a case set's groups, the settings and the maps of an exported file come back in MySQL's own order; nothing Plexus compares or hashes depends on that order. A save of a flow's settings whose only difference is a number's type (`10` to `10.0`) is not always stored on MySQL: its JSON compares the two as equal, and MySQL writes a row only when a value in it changes. The save is stored when it changes another value of the row too, as it does in a later second than the one the row's `updated_at` holds, since a save writes `updated_at`. In that same second the stored number keeps its type, and each save of the float from a freshly read flow is a change again (another settings change is recorded and the host's settings check is asked). MariaDB, SQLite and PostgreSQL store it at once. A flow's cases are the same on MySQL: a group threshold that an earlier release stored as `1` becomes `1.0` when the equal set is given again in a later second than the one the row's `updated_at` holds and stays `1` in the same one, and no case change is recorded either way, since the hash of the cases has not moved. An option saved as `15` over a stored `15.0`, or the reverse, records a change; the number is stored there when the save also changes who set the option or by which way, or comes in a later second than the option's last, and until it is stored each such save records a change again. A version's layout is stricter on MySQL: the dashboard's save of one whose only difference is a number's type (`100.0` to `100`) is sent, the stored number keeps its type and each repeat from a freshly read version is sent again, in any second, since that save keeps the version's date and so changes nothing else in the row; a save that changes another value of the layout stores the numbers with the type given, and so does a save from code that writes `updated_at`, in a later second than the one stored. A classify node's classes and the case judge's list of knowledge bases are put back in key order before they are used, though the node's ports, and how the dashboard draws them, still follow the order the database gives. The dashboard's list of the evaluations of a version uses a window function, so MySQL needs 8.0 or newer and MariaDB 10.2 or newer (SQLite 3.25 or newer).

On a database other than SQLite, MariaDB, MySQL and PostgreSQL, such as SQL Server, an event that a trigger records or keeps can meet an activation of the same flow in a deadlock: Plexus takes the flow's row first only on MariaDB, MySQL and PostgreSQL.

A host on MariaDB before 10.10, or on MySQL, whose `explicit_defaults_for_timestamp` is `OFF` must turn it `ON` before it runs the package's migrations. With it off the server gives the first `TIMESTAMP NOT NULL` column of a table `ON UPDATE CURRENT_TIMESTAMP` whatever the migration says, and that column is `started_at` in `plexus_runs`, `plexus_steps` and `plexus_evaluations`: a run's start would then move at every later write to its row. The suite runs on MariaDB 11.4, where the setting is on by default, and has not run on an older server. To see the setting, ask `SELECT @@explicit_defaults_for_timestamp`; it is `1` when on. A database that was migrated with it off is mended in one session: `SET SESSION explicit_defaults_for_timestamp = ON;`, then `ALTER TABLE plexus_runs MODIFY started_at TIMESTAMP NOT NULL;`, `ALTER TABLE plexus_steps MODIFY started_at TIMESTAMP NOT NULL;` and `ALTER TABLE plexus_evaluations MODIFY started_at TIMESTAMP NOT NULL;`. The table of the hooks' tokens declares both its timestamps nullable and is not affected.

### Installing

```bash
composer require neuromomentum/plexus
php artisan plexus:install
php artisan migrate
```

`plexus:install` publishes `config/plexus.php` and copies the dashboard's built files to `public/vendor/plexus`; run it again after each update of the package (see [Where it lives](../guides/dashboard.md#where-it-lives)). To work on Plexus itself, install it from a checkout: see [Installing from a checkout](../../CONTRIBUTING.md#installing-from-a-checkout).

The service provider and the `Plexus` facade are discovered automatically. The migrations create thirty tables, all prefixed `plexus_`. They are twenty-five, and `php artisan migrate` runs those not yet run, so run it after every update of the package: until a migration has run, what needs it fails as the database fails it, except where this list says otherwise.

- `2026_11_27_000001_create_plexus_tables` makes the eight tables `plexus_flows`, `plexus_versions`, `plexus_threads`, `plexus_runs`, `plexus_messages`, `plexus_steps`, `plexus_evaluations` and `plexus_evaluation_results`.
- `2026_12_01_000001_add_limit_reason_and_turn_to_plexus_evaluations` adds the columns `limit_usd`, `ended_because` and `turn` to `plexus_evaluations`.
- `2026_12_02_000001_add_overrule_history_to_plexus_evaluation_results` adds the column `overrule_history` to `plexus_evaluation_results`; until it has run, a withdrawal of an overrule is refused with "The history of overrules is not there yet: run the migrations."
- `2026_12_03_000001_create_plexus_skills_and_add_skills_to_plexus_versions` makes the table `plexus_skills` and adds the column `skills` to `plexus_versions`; until it has run, the library of skills is empty (not even a `SKILL.md` of its directories is offered, since a version could not hold it), a version that would hold a skill, as an import of a file that carries one, is refused with "A version cannot hold skills here yet: run the migrations.", and nothing else changes: the dashboard works, and a graph whose agents name no skill is saved and imported as ever. Rows that exist need nothing: the column is null for every version.
- `2026_12_03_000002_create_plexus_knowledge_bases_and_documents` makes the tables `plexus_knowledge_bases` and `plexus_knowledge_documents`; until it has run, the library of knowledge is empty, every page works, and every write says "The library's tables are not there yet: run the migrations."
- `2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs` adds the columns `queued_at` and `request_key` to `plexus_runs`; until it has run, `Plexus::run()` does as it did, `plexus:prune` does what it did and says in one line that it left out the sweep of queued runs, and `Plexus::queue()` fails as the database fails it.
- `2026_12_04_000002_create_plexus_hook_tokens` makes the table `plexus_hook_tokens` and alters nothing that exists. Hooks are off until a path is named (see [Webhooks](../guides/webhooks.md)); until it has run, runs and chats do as they did, `plexus:hook-token` fails as the database fails it, and an address that a host has named answers 500 with the fixed sentence "The run could not be asked for.", the cause reported to the host.
- `2026_12_05_000001_create_plexus_settings_changes` makes the table `plexus_settings_changes`, the history of a flow's settings, and alters nothing that exists. Each change of a flow's settings is stored in one transaction with its row there; until it has run, such a save fails as the database fails it and leaves the settings as they were, while runs, chats and a save that does not change the settings do as they did.
- `2026_12_06_000001_create_plexus_case_changes` makes the table `plexus_case_changes`, the history of a flow's cases, and alters nothing that exists. Each change of a flow's cases is stored in one transaction with its row there; until it has run, such a save (`plexus:cases`, or an import that makes a flow with cases) fails as the database fails it and leaves the cases as they were, while runs, chats, evaluations and a save that does not change the cases do as they did.
- `2026_12_06_000002_create_plexus_knowledge_changes` makes the table `plexus_knowledge_changes`, the record of each delete of a knowledge base or a document, and alters nothing that exists. A delete writes its row in the same transaction; until it has run, a delete deletes as it did and records nothing.
- `2026_12_06_000003_create_plexus_thread_entries` makes the table `plexus_thread_entries`, what a thread holds besides its runs (a turn the fences refused, and the host's own entries), and alters nothing that exists. Until it has run, a refused run on a thread is still returned as refused and the entry that could not be written is reported, while `Plexus::entry()` fails as the database fails it; `plexus:prune` does what it did and says in one line that it left out the entries, and the dashboard reads a flow's conversations by their runs alone, with no box of them on the flow's page.
- `2026_12_07_000001_create_plexus_options` makes the tables `plexus_options`, `plexus_catalog_models` and `plexus_option_changes`, for the values set over `config/plexus.php`, the models added to the catalog, repriced or turned off, and the record of their changes, and alters nothing that exists. Until it has run, every such value is the config's.
- `2026_12_09_000001_create_plexus_version_copies` makes the table `plexus_version_copies`, one row for each copy a version holds of a skill or of a base of the library, by name, which the library's pages read to say which versions hold a skill or a base; it fills it from the versions there, reading each version's JSON once, 25 at a time, and alters nothing that exists. Running it again completes a fill that was stopped before the migration was recorded, as by a start killed during the fill. A group of versions whose rows cannot be written is reported to the application's exception handler and passed over, and the migration still ends: run `php artisan plexus:copies` then. Until it has run, those pages say no version holds a skill or a base.
- `2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs` adds one index to `plexus_runs`, of `flow_id`, `triggered_by` and `status`, and alters no column and no row. The dashboard counts the runs of the flows it lists from it; until it has run, every page answers the same and that count reads every run row those flows keep. On a table of many runs the index takes time to build. MariaDB and MySQL go on writing runs while they build it, but the build begins and ends by waiting for the transactions open on the table, and every read and write of the table waits behind it while it waits. PostgreSQL holds every write to the table until the index is built, and SQLite every write to the database. So migrate at a quiet hour where the table holds many runs.
- `2026_12_11_000001_create_plexus_waits_and_add_resumed_at_to_plexus_runs` makes the table `plexus_waits`, one row for each wait of a run at a node, and adds the columns `resumed_at`, `origin_run_id` and `origin_depth` to `plexus_runs`. Until it has run, runs do as they did, and a run that reaches a wait fails there. It locks `plexus_runs` and `plexus_flows` for a while: see [The migration and its locks](#the-migration-and-its-locks).
- `2026_12_12_000001_create_plexus_ticks` makes the table `plexus_ticks`, one row for each command that records when it last started, and alters nothing that exists. Only `plexus:schedule` writes one. Until it has run, the command records nothing and works as before, and the dashboard's Schedules page says that it cannot tell when the scheduler last ran.
- `2026_12_14_000001_create_plexus_listeners_and_firings_and_add_chain_run_id_to_plexus_runs` makes the tables `plexus_listeners` and `plexus_firings`, for a flow that starts at a record, an event, the end of a flow's run or a mail and for what a trigger records while it watches (see [Triggers](../guides/triggers.md)), and adds one nullable column, `chain_run_id`, with an index, to `plexus_runs`. It changes no column and no row that exists. Until it has run, a version that starts at a record, an event, the end of a flow's run or a mail cannot be activated ("A version that starts at a record, an event, the end of a flow's run or a mail cannot be activated here yet: run the migrations."), no event is heard, a mail handed over starts nothing, and `plexus:prune` says in one line that it left out the kept firings. Runs play as they did, and a run that another run starts stores no starter and meets no bound on its chain (see [What a run records](run-records.md#what-a-run-records)). Inside an evaluation such a start is refused all the same. On a table of many runs the index takes time to build, so migrate at a quiet hour. MariaDB and MySQL add the column and build the index in two steps, and go on writing runs during the build, but each step waits for the transactions open on the table, and every read and write of the table waits behind it while it waits. PostgreSQL adds the column and builds the index in one transaction, which holds every read and write of the table until it commits. SQLite holds every write to the database. The foreign keys of the two tables lock `plexus_flows` and `plexus_versions`, as [The migration and its locks](#the-migration-and-its-locks) says of those of `plexus_waits`. After rolling this migration back, or restoring a database from before it, run `php artisan cache:forget plexus:listeners-table`. Until you do, the cache says that the table is there, and no version of any flow can be activated, a chat flow's among them: the activation throws the database's error and leaves the flow as it was. A run asked for inside another run is not stored, since the call throws that error too, and `plexus:prune` stops at the kept firings, after it has deleted the old runs. The page of a flow that starts at a record, an event, the end of a flow's run or a mail answers 500, and its trigger cannot be set to watch. On MySQL, MariaDB and PostgreSQL the page of every run answers 500 too, and so does the list of runs narrowed to one chain (`?chain=`). Each event of a record, or Laravel event, that your code has named reports a failed database statement and starts nothing, while your own save goes on. `Plexus::received()` throws the database's error to your code.
- `2026_12_20_000001_add_temperature_to_plexus_catalog_models` adds one nullable column, `temperature`, to `plexus_catalog_models`, for the highest temperature a model takes as set on the Settings page. It changes no column and no row that exists. Until it has run, a model's highest temperature is what `config/plexus.php` and the SDK say of it. Models are still added and changed on the Settings page, and one given a highest temperature there is refused with "A model's temperature cannot be set here yet: run the migrations." Once seen, the column is remembered in the cache under `plexus:catalog-temperature`. After rolling the migration back, or restoring a database from before it, run `php artisan cache:forget plexus:catalog-temperature`: until you do, adding or changing a model on the Settings page fails as the database fails it.
- `2026_12_28_000001_add_failed_steps_to_plexus_runs` adds one column, `failed_steps`, with a default of 0, to `plexus_runs`, for how many steps of a run failed and were left by their port `error`. It changes no column and no row that exists, and a run stored before it reads 0. Until it has run, a step still leaves by `error` and its run goes on, and nothing counts it. Once seen, the column is remembered in the cache under `plexus:runs-failed-steps`. After rolling the migration back, or restoring a database from before it, run `php artisan cache:forget plexus:runs-failed-steps`: until you do, a run whose step leaves by `error` fails as the database fails it.
- `2026_12_29_000001_create_plexus_halts` makes the table `plexus_halts`, with what a run that failed or was stopped needs to go on (see [What a run records](run-records.md#what-a-run-records)). It changes no column and no row that exists. Until it has run, no such state is kept, and `plexus:prune` deletes old runs without it. The table has two foreign keys, one to `plexus_runs` and one to `plexus_flows`, which wait for transactions that are open on the two tables, as [The migration and its locks](#the-migration-and-its-locks) says of those of `plexus_waits`, so run it at a quiet hour where those tables are busy. Once seen, the table is remembered in the cache under `plexus:halts-table`. After rolling the migration back, or restoring a database from before it, run `php artisan cache:forget plexus:halts-table`: until you do, `plexus:prune`, the dashboard's list of runs, a run's page and a start of a flow with a budget fail as the database fails them.
- `2026_12_30_000001_create_plexus_failure_mails` makes the table `plexus_failure_mails`, one row for each flow whose failed run was mailed, with the runs of that flow that failed in the hour after it. It changes no column and no row that exists, and has no foreign key. Until it has run, no failed run is mailed. Once seen, the table is remembered in the cache under `plexus:failure-mails-table`. After rolling the migration back, or restoring a database from before it, run `php artisan cache:forget plexus:failure-mails-table`.
- `2026_12_31_000001_create_plexus_agent_tokens` makes the table `plexus_agent_tokens`, for the tokens of outside agents (see [Outside agents](../guides/outside-agents.md)), and alters nothing that exists. A token is stored as a hash, with its last four characters.
- `2026_12_31_000002_create_plexus_agent_calls` makes the table `plexus_agent_calls`, which records the token that started each run of an outside agent, and alters nothing that exists. Until both migrations have run, no token can be made, and an address that you have named for outside agents starts nothing: it answers a request that brings a token with 500 and the fixed sentence "The run could not be asked for.", and one without a token with 401. The table has two foreign keys, one to `plexus_agent_tokens` and one to `plexus_runs`; the second waits for transactions that are open on that table, as [The migration and its locks](#the-migration-and-its-locks) says of those of `plexus_waits`, so run it at a quiet hour where runs are busy. Once seen, the two tables are remembered in the cache under `plexus:agent-calls-table`. After rolling the two migrations back, or restoring a database from before them, run `php artisan cache:forget plexus:agent-calls-table`.
- `2027_01_01_000001_create_plexus_tool_limits` makes the table `plexus_tool_limits`, one row for each tool that has a limit, a price or a say on evaluations set on the dashboard, and alters nothing that exists. Until it has run, every tool is called with no limit of its own, and the dashboard says that no limit can be saved yet. Once seen, the table is remembered in the cache under `plexus:tool-limits-table`. After rolling the migration back, or restoring a database from before it, run `php artisan cache:forget plexus:tool-limits-table`.
- `2027_01_01_000002_create_plexus_tool_calls` makes the table `plexus_tool_calls`, one row for each call of a tool in a run, and alters nothing that exists. Until it has run, tools are called as before and no call is written down. The table has two foreign keys, one to `plexus_runs` and one to `plexus_steps`, which wait for transactions that are open on those tables, as [The migration and its locks](#the-migration-and-its-locks) says of those of `plexus_waits`, so run it at a quiet hour where runs are busy. Once seen, the table is remembered in the cache under `plexus:tool-calls-table`. After rolling the migration back, or restoring a database from before it, run `php artisan cache:forget plexus:tool-calls-table`.

A registered tool that is `laravel/ai`'s own `LoadSkill` (or a class of it), or that the model would see under the name `LoadSkill`, is refused wherever an agent's tools are made, before any model is asked, with "The tool "loader" is laravel/ai's skill loader: Plexus gives an agent its skills itself, so it cannot be registered as a tool." or "The tool "loader" is named LoadSkill, as the tool that loads a skill is: give it another name." (see [Running](../guides/skills.md#running)). The models, the facade and the console commands are the surface of the package, and the dashboard (see [The dashboard](../guides/dashboard.md)) is the one thing it routes by default: the address `plexus` and what lies beneath it. Where a host names a path for hooks it routes one address more, the webhook's (see [Webhooks](../guides/webhooks.md)), and where it names one for outside agents, theirs (see [Outside agents](../guides/outside-agents.md)). A second publish tag, `plexus-views`, copies the view of the digest mail into your application (see [Housekeeping](housekeeping.md#housekeeping)).

Configure at least one provider in the `config/ai.php` of `laravel/ai`, as that package describes. The dashboard's Settings page says of each provider named there whether it has a key, and never shows, stores or takes one (see [Settings](../guides/settings.md)). An agent node that names no provider and no model uses the SDK's defaults. A flow that holds no agent, judge or classify node needs no provider at all. The breaker and the digest use the application's cache store, and the digest its mailer: for the breaker to rest a flow for every process, the store must be one the processes share (the `array` store is not).

## Updating to 0.7.0

With 0.7.0 you can offer a flow as a tool to an agent outside your application, which calls it over MCP (see [Outside agents](../guides/outside-agents.md)). If you come from 0.5, read [Updating to 0.6.0](#updating-to-060) first.

An application that requires `^0.6` does not get 0.7.0 from `composer update`. When you have read this part, run `composer require neuromomentum/plexus:^0.7`. If Composer says that `laravel/ai` is locked to an older version, add `-W` to the command. Then run, in this order:

```bash
php artisan migrate
php artisan plexus:install
php artisan queue:restart
```

The first makes two tables, `plexus_agent_tokens` and `plexus_agent_calls`, and changes no column and no row that exists. One of them has a foreign key to `plexus_runs`, so run it at a quiet hour where runs are busy: [Installing](#installing) says what the key waits for and what to do after rolling the migrations back. The second command copies the dashboard's new files. The third is there because a worker keeps the code it started with.

If your application caches its routes, run `php artisan route:cache` again too. With the old cache the dashboard can neither save an offer nor make or delete a token.

**What starts paid runs.** The update by itself starts none. The address of outside agents is off until you name its path in `plexus.mcp.path` (`PLEXUS_MCP_PATH`), and no flow is offered until a person offers it. Those whom your gate `triggerPlexus` allows can offer a flow and make a token, and each call with a token may start a run that is paid for. So look at who has that gate (see [Who may open it](../guides/dashboard.md#who-may-open-it)).

**A run's `triggered_by`** may now be `mcp`. If your code chooses by this value, such as in a listener of `RunEnded`, give it a branch for `mcp`.

### The two packages

Plexus now needs `laravel/ai` 1.7 or later, where 1.4 was enough, and a package it did not need before, `laravel/mcp` 1.4 or later. If your own code uses either of them in an older version, read that package's changelog.

Laravel discovers the service provider of `laravel/mcp`, whether you name a path or not. In your application it does this:

- It loads the file `routes/ai.php` where there is one. If yours has a file of that name for something else, rename it.
- It adds two global middlewares. They change no answer of your own routes, except that the authorization pages of Laravel Passport get the headers `X-Frame-Options: DENY` and `Content-Security-Policy: frame-ancestors 'none'`, so they no longer open inside a frame.
- Where Passport is installed, it adds the scope `mcp:use` to Passport's.

### The arguments of a tool step

A step of the type `tool` used to give your tool each argument as a text. It now gives each as the type that the tool's `schema()` declares (see [`tool`](node-types.md#tool)). An agent that calls the tool gave typed values before, and still does.

**What happens without a change.**

- A tool that declares a number, a yes or no, a list or a group gets that from a tool step, where it got a text.
- A text that cannot be read as the declared type fails the step. So does one that is not among the values the tool allows for that argument.
- An argument of another type than a text, or one with allowed values, is left out of the call when it is empty and not required, and sent as null when it is empty, required and nullable. Your tool got an empty text for it before.
- A version whose fixed value does not fit still runs and fails at its tool step. It can no longer be saved, drafted or imported until the value is mended.

**How to find what to change.** Look at the `schema()` of each tool that your application registers with `Plexus::tool()`. One that declares only texts, with no allowed values, gets what it got before, and so does `read_feed`. For any other, check that its `handle()` takes the declared types, and look at the tool steps that use it.

## Updating to 0.6.2

With 0.6.2 Plexus can mail you when a run fails that nobody was watching (see [A mail when a run fails](../guides/background-runs.md#a-mail-when-a-run-fails)). If you come from 0.5, read [Updating to 0.6.0](#updating-to-060) first. After updating, run:

```bash
php artisan migrate
php artisan plexus:install
php artisan queue:restart
```

The first makes one table, `plexus_failure_mails`, and changes no column and no row that exists. The second copies the dashboard's new files, which have the field for the address. The third is there because a worker keeps the code it started with, and a worker of the old code mails nothing.

After the update `failures.to` is empty, and no mail goes out until you set an address: `PLEXUS_FAILURES_TO` in the environment, or "A run that fails is mailed to" on the Settings page. If your application caches its configuration, run `php artisan config:cache` again after a change in the environment. The mail holds the run's error, so give only the addresses of people who may read it. With an address set, schedule `plexus:schedule` every minute if you do not yet, since it sends the mail of the runs that were held for an hour (see [Housekeeping](housekeeping.md)).

If a listener of your own mails when a run fails, a run that Plexus mails too is told of twice.

## Updating to 0.6.0

An application that requires `^0.5` does not get 0.6.0 from `composer update`. When you have read this part, run `composer require neuromomentum/plexus:^0.6`. Then run, in this order:

```bash
php artisan migrate
php artisan plexus:install
php artisan queue:restart
```

**A node type's `form()`.** The `form()` of a node type of your own that extends `Node` runs as the type is registered. Where a service provider registers it, that is on every request and every command of the application, and a `form()` that asks the database or the network does so there.

**Names that are taken.** 0.6.0 takes some names that an application may use already. Read this if yours has one of these:

- a node type of its own registered as `fail`, `transform` or `foreach`;
- a node type of its own with a field or a config key `try_again` or `on_failure`;
- a guard of its own whose fields or `requires` name one of the two keys;
- a class that extends `Node` and has a method `canFail` or `canTryAgain`.

**What happens without a change.**

- Registering a type whose `form()` has a field of one of the two keys throws, and so does registering such a guard. Where a service provider registers it in `boot()`, the application does not start: every request and every command fails, `php artisan migrate` among them.
- A method of your class that does not match `canFail(): bool` or `canTryAgain(): bool` is a fatal error when the class is loaded. One that matches is asked by Plexus whether the step can fail or be tried again.
- A type registered as `fail` goes on running in place of Plexus's "End as failed", and the dashboard shows it with the words and the mark of that step. A type registered as `transform` goes on running in place of Plexus's "Transform", a step from 0.6.4, in the same way. One registered as `foreach` does so in place of Plexus's "For each", a step from 0.6.5. It repeats steps as Plexus's does only where it extends `ForEachNode`, but the rules of a loop are asked of it wherever it has a port `each`, at each run too. A stored version that breaks one, such as a version whose steps after `each` do not come back to it, no longer runs, and a run of it that waits fails when it goes on. With any of the three names, a setting that the type's `form()` does not describe can no longer be edited in the dashboard, only removed, so register the type under another name before the update that brings the step.
- A type whose form does not name the two keys no longer gets them. A stored version that holds one with a value Plexus does not take, such as an `on_failure` other than `error`, or `error` with no edge from that port, cannot be run. Where the value is one Plexus takes, Plexus acts on it.

**How to find what to change.** Look in your code for the names above. In the stored flows, search the files of [the versions that are still in use](#the-versions-that-are-still-in-use) for your type's or guard's name and for the two keys.

### The versions that are still in use

An active version is not the only one that can run. An older version is still used by a run that is queued or waits on it, and by a flow that calls it, since a caller stays pinned to the version it was drafted with. `php artisan plexus:export <flow> --out=<file>` writes the active version alone, and the file of a caller does not say which version it calls. So export the older versions too, with the number after the flow's name (`php artisan plexus:export <flow> <version> --out=<file>`). Where any version of a called flow holds what you are looking for, draft and activate each flow that calls it anew.

**The way, while 0.5.9 is still installed.** Rename a method of your class first; no flow changes for that. For a type, a field, a key or a guard:

1. Register the type or the guard under a new name beside the old one, with the key renamed where a key is the trouble. Deploy this and run `php artisan queue:restart`.
2. In each flow that uses the old name, draft a version with the new one, evaluate it if it calls a model, and activate it. Begin with the flows that are called. Then draft and activate each flow that calls one of them, and go on up to the last caller.
3. Let the queued and the waiting runs of the older versions end. A run that waits can also be stopped.
4. Only then take the old name out of your code and update the package.

After the update, do not activate one of the older versions again.

## Going back to 0.7.1

0.7.1 takes each argument of a `tool` step as a text. A version in which a list or a group was filled by hand on the dashboard holds such an argument in another form (see [`tool`](node-types.md#tool)): 0.7.1 refuses a save of it with `arguments must be a map of names to templates`, and a run of it fails at that step. Before you go back, activate a version without such an argument for each flow that has one.

0.7.1 knows no limits of tools. Every tool is then called as often as it is asked for, in evaluations too, and no price of a tool is counted. So look at the page Tools first, and take a tool that must not act out of the flows that are evaluated.

After you go back, run `php artisan plexus:install` and `php artisan queue:restart`, and `php artisan route:cache` if your application caches its routes. The tables `plexus_tool_limits` and `plexus_tool_calls` may stay.

## Going back to 0.7.0

0.7.0 does not set apart the runs whose `triggered_by` is `draft`, those of a version that was not the active one, asked for from the editor. Such a run that is queued, played or waiting when you go back raises `RunEnded` when it ends, as the runs it calls do, and starts the flows that listen for that flow's end. If its provider failed, that counts toward resting the flow. Let these runs end before you go back.

After you go back, do not send on a draft's run that failed: 0.7.0 treats it as any other run then. 0.7.0 also mails nobody when a draft's run fails, even one that had waited.

After you go back, run `php artisan plexus:install` and `php artisan queue:restart`, and `php artisan route:cache` if your application caches its routes.

## Going back to 0.6.5

Before you go back to 0.6.5, stop offering every flow that is offered to outside agents. The box "Outside agents" on the page Triggers lists them, and each is ended on its flow's page. 0.6.5 answers `settings.tool is not a known key` to every later save of such a flow's settings, and saves nothing.

0.6.5 has no address for outside agents, and its tool step gives a tool every argument as a text again.

After you go back, run `php artisan plexus:install` and `php artisan queue:restart`, and `php artisan route:cache` if your application caches its routes. The tables `plexus_agent_tokens` and `plexus_agent_calls` may stay.

## Going back to 0.6.4

0.6.4 has no node type `foreach`, so a version with such a step does not run there: a run of it fails, and so does one that waits when you go back. A save that holds the step is refused with `unknown type "foreach"`. A node type of your own registered under that name plays the step in its place. While 0.6.5 is still installed, take the three steps of [Going back to 0.5.9](#going-back-to-059) for every version that holds a `foreach` step.

After you go back, run `php artisan view:clear`, `php artisan plexus:install` and `php artisan queue:restart`. The views that Blade compiled from 0.6.5 are newer than the files of 0.6.4, so Blade goes on using them. Those of the mail about a failed run read the variable `$at_item`, which 0.6.4 does not give them, so that mail can fail until you clear them. If you have a `failed.blade.php` or a `failed_text.blade.php` of your own that you began as a copy of the file of 0.6.5, put back the one you had with 0.6.4.

## Going back to 0.6.3

0.6.3 has no node type `transform`, so a version with such a step does not run there: a run of it fails, and a save that holds the step is refused with `unknown type "transform"`. A node type of your own registered under that name plays the step in its place. While 0.6.4 is still installed, take the three steps of [Going back to 0.5.9](#going-back-to-059) for every version that holds a `transform` step.

After you go back, run `php artisan plexus:install` and `php artisan queue:restart`.

## Going back to 0.6.1

After you go back, run `php artisan view:clear`, `php artisan plexus:install` and `php artisan queue:restart`. The views that Blade compiled from 0.6.2 are newer than the files of 0.6.1, so Blade goes on using them. Those of the mail about a waiting run include views that 0.6.1 does not have, and call `Pages::openRun()` and `Pages::offFor()` of `NeuroMomentum\Plexus\Mail\Pages`, a class it does not have either, so that mail can fail until you clear them. The run waits all the same, and the failure is reported to your exception handler.

If you have a `waiting.blade.php` or a `waiting_text.blade.php` of your own that you began as a copy of the file of 0.6.2, put back the one you had with 0.6.1.

0.6.1 mails nobody about a failed run. An address of `failures.to` saved on the Settings page stays stored, and 0.6.1 does not read it. The table `plexus_failure_mails` may stay. The failed runs held in it are not mailed by 0.6.1. If you update again and an address is set, the next `plexus:schedule` mails those that are still failed.

## Going back to 0.6.0

0.6.0 cannot send a run on. Before you go back:

1. Take the calls of `Plexus::goOn()` and the uses of `CannotGoOn` out of your application's code.
2. Stop sending runs on, and let the queue's workers finish the jobs that are on it. 0.6.0 does not have the job `GoOnRun`, and it counts the minutes of a `queued` run from its `started_at`. A run still waiting for that job is never played there. Once its start is older than `plexus.queued.expire_minutes` it reads as expired, and `plexus:prune` closes it.

A stopped run that went back to wait goes on under 0.6.0 as any waiting run does. After you go back, run `php artisan plexus:install` and `php artisan queue:restart`. The table `plexus_halts` may stay. 0.6.0 removes its rows with their runs only where the database enforces foreign keys, and what they hold is not masked.

## Going back to 0.5.9

First take out of your application's code what 0.5.9 does not have. It has no `RunEnded::$failedSteps`, so a listener that reads it fails at every run that ends. It has no `$run->failedSteps()`, and its API gives no `failed_steps` or `tried_again` and refuses the status `done_failed_step`.

0.5.9 has no node type `fail` and no port `error`, so a version with such a step or such an edge does not run there. It passes the keys `try_again` and `on_failure` to a type's own checks: a built-in type pays them no heed, and a type of your own may refuse them. Then, while 0.6.0 is still installed, look through [the versions that are still in use](#the-versions-that-are-still-in-use):

1. In each flow whose active version holds a step of the type `fail`, an edge from `error`, or one of the two keys on a step of a type of your own, activate a version without them. A version that calls a model needs its evaluation first.
2. Begin with the flows that are called. Then draft and activate anew each flow that calls a flow of which any version holds one of these, and go on up to the last caller.
3. Let the queued and the waiting runs of every version that holds one of them end. A run that waits can also be stopped.

After you go back, run `php artisan plexus:install` and `php artisan queue:restart`. The column `failed_steps` may stay.

## Going back to 0.5.8

After you go back, run `php artisan view:clear` and `php artisan plexus:install`. The page that Blade compiled from 0.5.9 is newer than the file of 0.5.8, so Blade goes on using it. Until you clear it, the loading mark shows without its styles while the dashboard's files load.

## Going back to 0.5.7

After you go back, run `php artisan view:clear`, `php artisan plexus:install` and `php artisan queue:restart`. The views that Blade compiled from 0.5.8 are newer than the files of 0.5.7, so Blade goes on using them. They ask for a class and for values that 0.5.7 does not have, so the mail about a waiting run and the weekly digest can fail until you clear them.

If you have a `waiting.blade.php` or a `digest.blade.php` of your own that reads `cut`, `flow_name` or `app_name`, or includes one of the package's views from `mail/`, put back the one you had with 0.5.7.

The mail about a waiting run is cut at 2000 characters again. A value of `waits.shown_characters` saved on the Settings page stays stored, and 0.5.7 does not read it.

## Going back to 0.5.6

0.5.6 has no node `trigger.mail`, and every run of a version that holds one fails there. It has no `Plexus::mailbox()` and no `Plexus::received()` either. Before you go back:

1. Take the calls of these two out of your application's code.
2. In each flow whose active version starts at a mail, activate a version that does not.
3. Let the queued runs of every version that starts at a mail end.

A trigger with a condition that uses `contains` or `not_contains` starts no run in 0.5.6, and no error is reported.

## Going back to 0.5.5

0.5.5 has no node `subflow`, and every run of a version that holds one fails there. Before you go back:

1. In each flow whose active version holds a `subflow` node, activate a version without one.
2. Let the queued and the waiting runs of every version that holds one end. A run that waits can also be stopped.

A run that still waits for a run it called fails in 0.5.5 once `plexus:schedule` has run. If the called run had ended and no job had taken the waiting run on, that run stays `waiting`, and 0.5.5 cannot stop it.

## Going back to 0.5.4

Before you go back to 0.5.4, take the chain budget away from every flow that has one, in the form of its fences. 0.5.4 answers `settings.chain_budget is not a known key` to every later save of such a flow's settings, and saves nothing.

## Updating to 0.5.0

With 0.5.0 a flow can start when a record of your application is created, updated or deleted, or when a Laravel event is raised (see [Triggers](../guides/triggers.md)). If you come from 0.4.0, read [Updating to 0.4.1](#updating-to-041) first, and if you come from 0.3, [Updating to 0.4.0](#updating-to-040) before that. Read [What starts paid runs, and what no longer does](#what-starts-paid-runs-and-what-no-longer-does) before you update.

An application that requires `^0.4` does not get 0.5.0 from `composer update`. When you are ready, run `composer require neuromomentum/plexus:^0.5`. Then run, in this order:

```bash
php artisan plexus:install
php artisan migrate
php artisan queue:restart
```

The first copies the dashboard's new files. Without it the old pages stay. They have no button for a trigger's mode, and their "Activate" turns on a trigger that the console or an imported file set on, with no warning in its dialog.

The second makes two tables and adds one nullable column with an index to `plexus_runs`, so run it at a quiet hour where that table holds many runs. [Installing](#installing) says what the migration locks, what holds until it has run and what to do after rolling it back.

The third ends each of the queue's workers after the job it is playing, so that your process manager starts it again with the new code. A worker that is not restarted goes on with the old one.

If your application caches its routes, run `php artisan route:cache` again too. With the old cache the dashboard cannot set a trigger's mode, and says `The trigger could not be set.`

### What starts paid runs, and what no longer does

- A trigger at a record, an event, the end of a flow's run or a mail only watches at first. Once it is on, it starts runs with no one pressing anything. Those whom your gate `triggerPlexus` allows can turn it on, so look at who has that gate before you update (see [Who may open it](../guides/dashboard.md#who-may-open-it)).
- Going back to a version whose trigger was turned on before can start runs at once. [When it watches again](../guides/triggers.md#when-it-watches-again) says when.
- While an evaluation plays a run, or a check of a case is called, `Plexus::run()` and `Plexus::queue()` start nothing and return a refused run. Look at your tools and checks that start a flow: one that uses the flow's answer no longer gets it there (see [Playing an evaluation](../guides/evaluating.md#playing-an-evaluation)).
- Outside an evaluation, a run that would be deeper than 5 in a chain of runs that start one another is refused too, unless you set another bound (see [A tool that starts a flow](extending.md#a-tool-that-starts-a-flow)).

## Updating to 0.4.1

0.4.1 adds a Schedules page to the dashboard (see [The Schedules page](../guides/dashboard.md#the-schedules-page)). If you come from 0.3, read [Updating to 0.4.0](#updating-to-040) first. After updating, run:

```bash
php artisan plexus:install
php artisan migrate
```

The first copies the dashboard's new files. Without it the old pages stay, with no Schedules section.

The second makes one small table, `plexus_ticks`, and alters none. `plexus:schedule` records there when it last started. Until the migration has run, the Schedules page says that it cannot tell when the scheduler last ran. Everything else on the page works, and the command does what it did before.

If your application caches its routes, run `php artisan route:cache` again too. With the old cache the Schedules page says `There is no such thing here.`, because the cache lacks the address the page reads.

To roll this migration back alone, run `php artisan migrate:rollback --step=1` while no later migration has run. Then run `php artisan cache:forget plexus:ticks-table`. Until you do, the cache says that the table is there, and each run of `plexus:schedule` and each read of the Schedules page reports a database error to your application's exception handler. Apart from that report, the command and the page do what they did before the migration ran.

## Updating to 0.4.0

With 0.4.0 a run can stop at a node to wait for a person's answer or for a time (see [Waiting for a person or a time](../guides/waiting.md)). Read [What may start, and spend money](#what-may-start-and-spend-money) before you update.

An application that requires `^0.3` does not get 0.4.0 from `composer update`. When you are ready, run `composer require neuromomentum/plexus:^0.4`.

### What may start, and spend money

Plexus starts an evaluation, a schedule, a webhook and "Run now" only where the queue plays a job later. It now asks this of another connection in two cases, so what it used to refuse may start:

- `PLEXUS_QUEUE_CONNECTION` is set but empty, or set to `false` or `0`. It now names your application's default queue connection (`queue.default`), as it already did for a queued run.
- `PLEXUS_QUEUE_CONNECTION` is null, and your application routes one of Plexus's jobs with Laravel 13's `Queue::route()` or `Queue::forward()`. The connection the route names is now the one asked, where the default connection was. Laravel 12 has no queue routes, and nothing changes there.

If that connection is one a worker plays, such as `database` or `redis`, the runs start, and a flow that calls a model spends money.

A schedule and a webhook start runs with no one pressing anything, so take away the schedules and the webhook tokens you do not want started before you update. Switch a schedule off or delete it on its flow's page (see [Schedules](../guides/schedules.md)), and revoke a token with `php artisan plexus:hook-token <flow> <name> --revoke` (see [Webhooks](../guides/webhooks.md)). An evaluation and "Run now" start only when someone presses them in the dashboard.

Do not set the variable to another connection to keep them off. The runs your own code asks for with `Plexus::queue()` go to that connection too, and on `sync` they play, and spend, inside the call (see [A queue worker for Plexus](../guides/background-runs.md#a-queue-worker-for-plexus)).

A queue route can also stop what used to run. Plexus now refuses a route to `sync`, or to another connection that plays nothing later, where the job used to play inside the request or the scheduler.

### The dashboard's new files

`php artisan plexus:install` copies the new files to `public/vendor/plexus`. Without it the old pages stay. They show a run that waits as if it had been answered with nothing, so nobody can answer it there.

If people are to answer or stop waiting runs from the dashboard, define the gate `approvePlexus` too (see [Who may open it](../guides/dashboard.md#who-may-open-it)).

### The migration and its locks

`2026_12_11_000001_create_plexus_waits_and_add_resumed_at_to_plexus_runs` makes one table, `plexus_waits`, and adds three columns at the end of `plexus_runs`, the table every run and every chat turn writes: `resumed_at` and `origin_run_id`, both nullable, and `origin_depth`, NOT NULL with the default 0. It rewrites no row and changes no existing column.

Run it at a quiet hour. The columns are added by ALTERs of `plexus_runs`, and `plexus_waits` has two foreign keys, one to `plexus_runs` and one to `plexus_flows`. These wait for transactions that are open on the two tables, and other queries wait behind them:

- On MariaDB each of the three ALTERs, an instant one too, waits for every transaction open on `plexus_runs`, and every read and write of the table waits behind it. The foreign keys wait for open write transactions on both tables and hold new writes back; reads go on (seen on MariaDB 11.4).
- On MySQL the ALTERs do the same. The foreign keys also wait for open reads, and new reads of both tables wait behind them (seen on MySQL 8.4).
- On PostgreSQL each ALTER takes an ACCESS EXCLUSIVE lock, which holds every read and write of `plexus_runs` until the migration's transaction commits. The foreign keys wait for open write transactions on both tables and hold new writes back, and reads of `plexus_flows` go on (seen on PostgreSQL 18).
- On SQLite the lock is on the database: every write to it waits.

If the migration is stopped half-way, run `php artisan migrate` again: it adds what is missing.

In one rare case that fails on MariaDB and MySQL, with the foreign key error 1452: a row of `plexus_waits` names a run or a flow that no longer exists. The key cannot be added while such a row is there. It can come about only if the first start died before the keys were added, a run then waited, and your application deleted that run or flow itself. Delete those rows and run `php artisan migrate` again:

```sql
DELETE FROM plexus_waits WHERE run_id NOT IN (SELECT id FROM plexus_runs);
DELETE FROM plexus_waits WHERE flow_id NOT IN (SELECT id FROM plexus_flows);
```

Until the migration has run, runs play as they did, and a run that reaches a wait fails with "A run cannot wait until the migrations are run."

### Rolling the migration back

1. First answer or stop every run that waits, and let the answered ones end. The rollback drops what a waiting run needs to go on: a run left waiting can then neither go on nor be stopped.
2. Roll the migration back.
3. Then run `php artisan cache:forget plexus:waits-table`.

Until you forget the key, the cache says the table is there, and these fail with the database's error:

- a run of a flow with `limits` or a budget, which is not stored;
- `plexus:prune`;
- a queued run's job that the queue gives up, whose run is not closed as abandoned;
- `GET api/runs/{id}`, `GET api/waits` and the sweep of `plexus:schedule`.

[Settings](../guides/settings.md) says why, under "The table of waits".

### A node type of your own named `approval` or `delay`

`approval` and `delay` are now the names of two node types Plexus brings. If your application registers a type under one of them, yours is the one that runs, and Plexus's own cannot be used beside it.

The dashboard knows both types by name, so it shows yours with the words and the icon of Plexus's own, as a node that waits. If you gave your type a version of its own, that is all that changes. Without one it now has the version Plexus gave its own, `1`. The versions of your flows that use it were made without it, so they say "A component this version uses has changed since it was made". They can be neither evaluated nor activated. The active version goes on running.

From 0.5.6 on the same holds for a type of your own named `subflow`. If its config has a key `flow` that reads as a slug, Plexus takes it for the flow to call, and refuses a draft when no flow with that slug has an active version.

To go on changing such a flow:

1. First register your type with a version of its own (see [Extending](extending.md#extending)). Without one, a later release that raises Plexus's own version would change your flows' versions again, and a version you give it after step 2 does the same.
2. Export the flow and import its file again (`php artisan plexus:export`, `php artisan plexus:import`). This makes a new version.
3. Evaluate the new version if it calls a model, then activate it.

To use Plexus's node as well, register yours under another name and change it in your flows.

From 0.5.7 on a type of your own named `trigger.mail` is the one that runs, and where it is a trigger and its config has a key `mailbox` that holds a name, Plexus reads it as a mail trigger with a mode.
