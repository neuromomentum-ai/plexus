<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** Starts a run when an application hands over a mail for a mailbox it registered. */
class MailTrigger extends TriggerNode
{
    public const string TYPE = 'trigger.mail';

    /** The texts a mail holds, under `fields`. */
    public const FIELDS = ['from', 'to', 'subject', 'text'];

    public function __construct(private readonly Registry $registry) {}

    /** @return list<array{name: string, type: string, list: bool}> the fields, each a text */
    public static function typed(): array
    {
        return RecordSource::typedAll(self::FIELDS, array_fill_keys(self::FIELDS, 'string'));
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Starts the flow for each mail your application receives for the mailbox you choose here.';
    }

    public function uses(array $config): array
    {
        return is_string($config['mailbox'] ?? null) ? [Trigger::prefix(StartedBy::MAIL).":{$config['mailbox']}"] : [];
    }

    public function problems(array $config): array
    {
        $mailbox = is_string($config['mailbox'] ?? null) ? $config['mailbox'] : '';
        $problems = $mailbox !== '' && $this->registry->hasMailbox($mailbox) ? [] : ['no mailbox is registered as "'.$mailbox.'"'];

        if (array_key_exists('when', $config)) {
            array_push($problems, ...Conditions::problems($config['when'], self::FIELDS, null, "the mail's fields"));
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, options?: string}> */
    public function form(): array
    {
        return [
            ['key' => 'mailbox', 'label' => 'Mailbox', 'kind' => 'choice',
                'help' => 'The mailbox whose mail starts the flow. '
                    .'The list holds the mailboxes your application registered in its code. Required.',
                'options' => 'mailboxes'],
            self::conditionsField('mail'),
        ];
    }

    /**
     * The mailbox and the four texts; null where the mailbox is not registered here.
     *
     * @return ?list<array{path: string, type: string, list?: true}>
     */
    public function gives(array $config): ?array
    {
        $mailbox = $config['mailbox'] ?? null;
        if (! is_string($mailbox) || ! $this->registry->hasMailbox($mailbox)) {
            return null;
        }

        return [
            ['path' => 'mailbox', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'group'],
            ...InputFields::rows(self::typed(), 'fields.'),
        ];
    }

    /** The mailbox and the four texts at every start, each that the input holds no text for as ''. */
    public function run(array $config, RunContext $context): Outcome
    {
        $text = fn (string $path): string => is_string($value = $context->get($path)) ? $value : '';

        $fields = [];
        foreach (self::FIELDS as $field) {
            $fields[$field] = $text("input.fields.{$field}");
        }

        return new Outcome('out', ['mailbox' => $text('input.mailbox'), 'fields' => $fields]);
    }
}
