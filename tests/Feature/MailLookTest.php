<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Blade;
use NeuroMomentum\Plexus\Mail\Mark;
use NeuroMomentum\Plexus\Tests\TestCase;
use Symfony\Component\Mime\Email;

/** What both mails share: the mark's PNG, the layout with its head and foot, and the block for a text a run wrote. */
class MailLookTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function mail(array $data = []): string
    {
        return Blade::render(<<<'BLADE'
            @component('plexus::mail.layout', ['pill' => 'Approval needed', 'why' => 'You were asked.', 'app_name' => $app_name, 'message' => $message ?? null])
            What the mail holds.
            @endcomponent
            BLADE, ['app_name' => 'Acme & Sons', ...$data], deleteCachedView: true);
    }

    // Fails without: the file the layout embeds.
    public function test_the_mark_is_a_png_of_56_pixels(): void
    {
        $size = getimagesize(Mark::PNG);

        $this->assertSame([56, 56, 'image/png'], [$size[0], $size[1], $size['mime']]);
    }

    // Fails without: the head and the foot of the layout, or `$app_name` printed unescaped.
    public function test_the_layout_says_plexus_names_the_kind_of_mail_and_says_who_sent_it(): void
    {
        $this->assertMatchesRegularExpression(
            '/>Plexus<.*>Approval needed<.*What the mail holds\..*>Sent by Plexus in Acme &amp; Sons\.<.*>You were asked\.</s',
            $this->mail(),
        );
        $this->assertStringContainsString('<meta name="color-scheme" content="light">', $this->mail());
    }

    // Fails without: `isset($message)` around the embedded mark.
    public function test_the_layout_renders_with_no_message_and_then_has_no_picture(): void
    {
        $this->assertStringNotContainsString('<img', $this->mail());
    }

    // Fails without: the layout's `$message->embed(Mark::PNG)`, under the class's full name.
    public function test_the_layout_embeds_the_mark_when_there_is_a_message(): void
    {
        $email = new Email;

        $this->assertMatchesRegularExpression(
            '/<img src="cid:[^"]+" width="28" height="28" alt=""/',
            $this->mail(['message' => new Message($email)]),
        );
        $this->assertSame(file_get_contents(Mark::PNG), $email->getAttachments()[0]->getBody());
    }

    // Fails without: the text printed with `{{ }}` and with no space around it, which a `pre-wrap` block would show.
    public function test_the_block_keeps_line_breaks_and_escapes_what_it_holds(): void
    {
        $html = Blade::render("@include('plexus::mail.block', ['text' => \$draft])", ['draft' => "<b>one</b>\ntwo"], deleteCachedView: true);

        $this->assertMatchesRegularExpression('/<td [^>]*white-space:pre-wrap;">&lt;b&gt;one&lt;\/b&gt;\ntwo<\/td>/', $html);
    }
}
