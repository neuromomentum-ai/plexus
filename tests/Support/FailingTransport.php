<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/** A mail transport that delivers nothing and throws on one chosen send, counting from 1. */
class FailingTransport extends AbstractTransport
{
    private int $sends = 0;

    public function __construct(private int $failOn)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if (++$this->sends === $this->failOn) {
            throw new \RuntimeException('The mail server is down.');
        }
    }

    public function __toString(): string
    {
        return 'failing://';
    }
}
