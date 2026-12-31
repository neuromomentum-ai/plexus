<?php

return [
    // Database connection for the plexus_ tables; null uses the application's default.
    'connection' => null,

    // Upper bound on the steps one run may take, so a loop in a flow cannot run forever.
    'max_steps' => 50,

    // The most bytes of text a model call may send in its first request (instructions, history, skills loaded on
    // earlier turns, prompt); null turns the cap off, and so does any value that is not a whole number above zero, a whole float of at
    // least 1 or a string of its digits.
    'max_prompt_bytes' => 1048576,

    // Model id => ['input', 'output', 'cache_read', 'cache_write'], in USD per million tokens. A key may be the id
    // a flow names or the dated id a provider answers with. A flow with a budget refuses to run a model that has
    // no price here, because spending that cannot be priced cannot be counted.
    'prices' => [],

    // Model id => ['values' => [...], 'provider' => null]: the efforts a node's form offers for that model, over those
    // the catalog Plexus brings (resources/models); an entry of null offers none. 'provider' counts only for a model
    // the catalog gives no provider. Anthropic's efforts are written to options.output_config.effort, OpenAI's to
    // options.reasoning.effort; a model of any other provider has no choice.
    'efforts' => [],

    // Model id => the highest temperature the model takes, or null for none: a node's form offers "Temperature" for a
    // model named here or in Settings, and a call sends it. Settings' own value counts first. A model of Anthropic is
    // not named here: the SDK says which of them take one.
    'temperatures' => [],

    // A setting of a model beyond its effort and its temperature, drawn under the model's choice for the models named:
    // key => ['label', 'kind' (number with 'min' and 'max', choice with 'options', toggle, text), 'help', 'path' (the
    // keys under the node's options it is stored at, as ['text', 'verbosity']), 'models' => [...]].
    'model_settings' => [],

    // Days to keep runs (with their steps), evaluations (with their results), messages and empty threads; null keeps
    // everything. Read by plexus:prune.
    'retention_days' => 90,

    // Whether each run step's stored input and error are redacted (Plexus::redactUsing(), else e-mails and phones masked).
    'redact_steps' => env('PLEXUS_REDACT_STEPS', false),

    // Minutes after which a run still `running`, or a running evaluation with no new result, counts as abandoned
    // (its process died) and plexus:prune closes it. An evaluation waits the longer of this and its worker's timeout.
    'abandoned_minutes' => 15,

    // Seconds the dashboard keeps what each registered source gives, so a page asks a source at most once in that
    // time; a version may show as behind its source, or not, up to that long after the source changes. 0 asks on every
    // request, and so does any value that is not a whole number above zero. "Draft with the current documents" always
    // asks afresh.
    'source_cache_seconds' => 60,

    // The weekly digest (plexus:digest): `to` is one address or a comma-separated list, null mails nobody; `per_mail`
    // is how many exchanges one mail holds and `mails` the most mails one run of the command sends.
    'digest' => [
        'to' => env('PLEXUS_DIGEST_TO'),
        'per_mail' => 50,
        'mails' => 20,
    ],

    // Who is mailed when a run starts to wait for a person's answer: `to` is one address or a comma-separated list, null
    // mails nobody. The mail names the question and the time limit and links to the run's page when the dashboard is on.
    // `shown_characters` is how many characters of the text that mail holds, 20000 unless a whole
    // number above zero; the Settings page can change it.
    'waits' => [
        'to' => env('PLEXUS_WAITS_TO'),
        'shown_characters' => 20000,
    ],

    // Who is mailed when a run that no one was watching fails: `to` is one address or a comma-separated list, null mails
    // nobody. The mail names the flow, the step and the error, and links to the run's page when the dashboard is on.
    'failures' => [
        'to' => env('PLEXUS_FAILURES_TO'),
    ],

    // The URL prefix of the dashboard; null turns the dashboard off.
    'path' => env('PLEXUS_PATH', 'plexus'),

    // The domain the dashboard answers on; null answers on every domain of the application.
    'domain' => env('PLEXUS_DOMAIN'),

    // The middleware groups or classes every dashboard route runs through.
    'middleware' => ['web'],

    // A way back from the dashboard to a place of the application's own, such as its admin panel: a link in the
    // dashboard's head, with this label, to this address. The address is a path of the application ("/admin") or a
    // whole http or https address. With either left null the dashboard shows none.
    'back' => [
        'label' => env('PLEXUS_BACK_LABEL'),
        'url' => env('PLEXUS_BACK_URL'),
    ],

    // Whether the dashboard keeps a person's unsaved edits in their browser's storage, for 30 days from the last write,
    // and offers them when the page is opened again. The text lies there in clear. False keeps nothing, and leaving a
    // page with edits unsaved asks first.
    'unsaved_edits' => true,

    // The most the evaluations started from the dashboard may cost in a calendar month, in USD; null for no ceiling.
    // The console is not bound by it.
    'evaluations' => [
        'monthly_limit_usd' => env('PLEXUS_EVALUATIONS_MONTHLY_LIMIT_USD'),
    ],

    // The queue that runs the work the dashboard starts, such as an evaluation; null or empty uses the application's
    // default connection and that connection's default queue.
    'queue' => [
        'connection' => env('PLEXUS_QUEUE_CONNECTION'),
        'name' => env('PLEXUS_QUEUE'),
    ],

    // Runs played on the queue (Plexus::queue()): `expire_minutes` is how long a run may wait for a job before it is
    // closed as expired; `time_limit` is the seconds a queued run, and a run that a flow calls, may be played for when
    // its flow sets no time_limit of its own; `queue` is the name of the queue their jobs go to, null (or empty) using
    // `queue.name`. The connection is `queue.connection`'s.
    'queued' => [
        'expire_minutes' => 15,
        'time_limit' => 240,
        'queue' => env('PLEXUS_RUNS_QUEUE'),
    ],

    // How deep a chain of runs may be, where one run starts another: a run started by another run is one deeper than
    // its starter, and a start deeper than `max_depth` is refused with the reason `chain`. A whole number from 1 to 20:
    // one outside them is read as the nearest of them, and a value that is no whole number, such as 5.5 or '7.0', as 5.
    // `budget` is what a chain a run begins may spend in US dollars, for a flow that sets no `chain_budget` of its own;
    // null for no bound.
    'chain' => [
        'max_depth' => 5,
        'budget' => null,
    ],

    // The public address another service starts a flow at (POST {path}/{slug}, with a token the flow's owner made): it
    // is off, and registers no route, until `path` names one. `path` is a URL prefix of segments of letters, digits, -
    // and _ (it may not be the dashboard's path or lie under it); `domain` limits the address to one domain; `middleware`
    // lists the host's own, such as a throttle, and none is run by default; `max_bytes` is the longest body it takes.
    // Each sub-key is defaulted by itself where it is read, so setting one leaves the others at their defaults.
    'hooks' => [
        'path' => env('PLEXUS_HOOKS_PATH'),
        'domain' => env('PLEXUS_HOOKS_DOMAIN'),
        'middleware' => [],
        'max_bytes' => 65536,
    ],

    // The address an agent outside the application calls a flow at, over MCP, with a token made on the page Triggers.
    // Off until `path` names it: no address answers, so nothing is started by the upgrade. `path` may not be the
    // dashboard's or the hooks' path or lie under it. `domain` limits it to one domain; `middleware` lists your own,
    // such as a throttle, and none by default. `wait` is the seconds a call waits for its run to end, 0 to 120.
    'mcp' => [
        'path' => env('PLEXUS_MCP_PATH'),
        'domain' => env('PLEXUS_MCP_DOMAIN'),
        'middleware' => [],
        'wait' => 50,
    ],

    // The directories of the library's skills that are read from files: each holds one directory a skill with a
    // SKILL.md in it, as laravel/ai reads them, and a directory that does not exist holds none. A skill of a file wins
    // its name over one saved in the dashboard. Of two files of one name the first one read wins: the directories are
    // read in the order listed (one named twice, once), and the skills of one directory in the order of their
    // directories' names.
    'skills' => [
        'paths' => [resource_path('skills')],
    ],

    // The feeds the tool `read_feed` may read, by name: ['hn' => 'https://hnrss.org/frontpage']. A model is given
    // the names and never the addresses. An address must be https, and a redirect to one that is not is refused. A
    // host that lists no feed has none to read; the tool does nothing until it is registered, with its version:
    // Plexus::tool('read_feed', ReadFeed::class, '1').
    'feeds' => [],
];
