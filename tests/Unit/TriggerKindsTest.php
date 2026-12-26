<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** The table of the kinds of trigger, and what each kind of it answers. */
class TriggerKindsTest extends TestCase
{
    /** The trigger of a version whose graph and components are stored so. */
    private function trigger(string $type, array $config, array $host = []): Trigger
    {
        $graph = ['nodes' => [['id' => 'start', 'type' => $type, 'config' => $config]]];

        return Trigger::of((new Version)->setRawAttributes(['graph' => json_encode($graph), 'host' => json_encode($host)], true));
    }

    // Fails without: a row of Trigger::KINDS holding the four keys, with a word and a prefix no other row has.
    public function test_every_kind_names_its_word_its_key_and_its_prefix(): void
    {
        foreach (Trigger::KINDS as $type => $row) {
            $this->assertSame(['word', 'key', 'prefix', 'lists'], array_keys($row), $type);
        }

        $words = Trigger::words();
        $this->assertSame($words, array_values(array_unique($words)));
        $this->assertSame([], array_diff($words, StartedBy::QUEUED));
        $prefixes = array_map(Trigger::prefix(...), $words);
        $this->assertSame($prefixes, array_unique($prefixes));
    }

    // Fails without: record, event and flow written before the source's name.
    public function test_the_built_kinds_keep_their_callers(): void
    {
        $this->assertSame(['record:orders', 'event:order-paid', 'flow:intake'], [
            $this->trigger('trigger.record', ['record' => 'orders', 'on' => ['created']])->caller(),
            $this->trigger('trigger.event', ['event' => 'order-paid'])->caller(),
            $this->trigger('trigger.flow', ['flow' => 'intake', 'on' => ['done']])->caller(),
        ]);
    }

    // Fails without: mark() finding the node type by the row's word; a setting holds a mark, so none may ever change.
    public function test_the_built_kinds_keep_their_marks(): void
    {
        $this->assertSame([
            '9abce41aab993221cdb4f81c9100add6a4d235046e64741d0de7b61460bc460d',
            '82a9dcb5995ccf8f00c9e31d759790f08404d2ea92b792a69990c1764861ab6b',
        ], [
            $this->trigger('trigger.event', ['event' => 'order-paid'], ['event:order-paid' => '2'])->mark(),
            $this->trigger('trigger.flow', ['flow' => 'intake', 'on' => ['done']])->mark(),
        ]);
    }

    // Fails without: the mail's row, whose prefix writes the caller.
    public function test_a_mail_triggers_caller_is_its_mailbox(): void
    {
        $this->assertSame('mailbox:support', $this->trigger('trigger.mail', ['mailbox' => 'support'])->caller());
    }

    // Fails without: Trigger::of() leaving the gathering window null for a mail.
    public function test_a_mail_trigger_has_no_gathering_window_whatever_its_config_holds(): void
    {
        $this->assertNull($this->trigger('trigger.mail', ['mailbox' => 'support', 'coalesce_seconds' => 60])->coalesce);
    }

    // Fails without: Trigger::of() leaving a mail's `held` null beside a host's global spelt like its caller.
    public function test_a_hosts_global_named_as_a_mailbox_leaves_the_mails_mark_as_it_is(): void
    {
        $config = ['mailbox' => 'support'];

        $this->assertSame(
            $this->trigger('trigger.mail', $config)->mark(),
            $this->trigger('trigger.mail', $config, ['mailbox:support' => '2'])->mark(),
        );
    }

    // Fails without: the row of an event saying that its trigger lists nothing it hears, and the other two that they do.
    public function test_the_built_kinds_list_events_as_before(): void
    {
        $this->assertSame([true, false, true], array_map(Trigger::lists(...), [StartedBy::RECORD, StartedBy::EVENT, StartedBy::FLOW]));
    }
}
