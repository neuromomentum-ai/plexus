<?php

namespace NeuroMomentum\Plexus\Tools\Feeds;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * The sink of a feed's body: held in memory, and refusing any write that would take it past its bound. The HTTP client
 * writes the body into it decoded, so a small gzip body that decodes to much more is refused as it is written, and
 * no more than the bound is ever held.
 */
final class BoundedBody implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $written = 0;

    private bool $overflowed = false;

    public function __construct(private readonly int $max)
    {
        $this->stream = self::empty();
    }

    /**
     * Empties the body and starts its count again. The HTTP client writes every answer of a redirect into the same
     * sink and only rewinds it between them, so each answer must begin with an empty one.
     */
    public function reset(): void
    {
        $this->stream->close();
        $this->stream = self::empty();
        $this->written = 0;
        $this->overflowed = false;
    }

    public function write(string $string): int
    {
        if ($this->written + strlen($string) > $this->max) {
            $this->overflowed = true;

            throw new RuntimeException('The body is larger than its bound.');
        }

        $this->written += strlen($string);

        return $this->stream->write($string);
    }

    /** Whether a write was refused for taking the body past its bound. */
    public function overflowed(): bool
    {
        return $this->overflowed;
    }

    private static function empty(): StreamInterface
    {
        return Utils::streamFor(Utils::tryFopen('php://memory', 'r+'));
    }
}
