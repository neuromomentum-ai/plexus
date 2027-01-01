<?php

namespace NeuroMomentum\Plexus\Runs;

/**
 * The words a run's `triggered_by` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class StartedBy
{
    public const string MANUAL = 'manual';

    /** A version that is not the active one, run from the editor. */
    public const string DRAFT = 'draft';

    public const string CHAT = 'chat';

    public const string SCHEDULE = 'schedule';

    public const string WEBHOOK = 'webhook';

    public const string EVALUATION = 'evaluation';

    public const string RECORD = 'record';

    public const string EVENT = 'event';

    public const string FLOW = 'flow';

    public const string SUBFLOW = 'subflow';

    public const string MAIL = 'mail';

    public const string MCP = 'mcp';

    /** Every kind of start a run's row can hold, in the order the runs' filter accepts them. */
    public const array ALL = [
        self::MANUAL, self::DRAFT, self::CHAT, self::EVALUATION, self::SCHEDULE, self::WEBHOOK, self::RECORD, self::EVENT,
        self::FLOW, self::SUBFLOW, self::MAIL, self::MCP,
    ];

    /** The kinds a queued run can be asked by. */
    public const array QUEUED = [
        self::MANUAL, self::DRAFT, self::SCHEDULE, self::WEBHOOK, self::RECORD, self::EVENT, self::FLOW, self::MAIL, self::MCP,
    ];

    /** The kinds no one was watching. */
    public const array UNATTENDED = [
        self::SCHEDULE, self::WEBHOOK, self::RECORD, self::EVENT, self::FLOW, self::SUBFLOW, self::MAIL, self::MCP,
    ];

    /**
     * A kind of start in words, after "started by". `subflow`, `draft` and `evaluation` have none: the mail names a
     * call by its flow and says a draft's run in its own words, and an evaluation's failure is not mailed.
     */
    public const array WORDS = [
        self::CHAT => 'a chat', self::MANUAL => 'hand', self::SCHEDULE => 'a schedule', self::WEBHOOK => 'a webhook',
        self::RECORD => "a record's event", self::EVENT => 'an event', self::FLOW => "the end of a flow's run",
        self::MAIL => 'a mail', self::MCP => 'an outside agent',
    ];
}
