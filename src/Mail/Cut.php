<?php

namespace NeuroMomentum\Plexus\Mail;

/** A text cut to the length a mail shows. */
final class Cut
{
    /**
     * $text up to $limit characters, and what the view `mail.cut` says of the cut; null where nothing was cut.
     *
     * @return array{0: ?string, 1: array{shown: int, of: int}|null}
     */
    public static function at(?string $text, int $limit): array
    {
        $length = mb_strlen($text ?? '');

        return $length > $limit ? [mb_substr($text, 0, $limit), ['shown' => $limit, 'of' => $length]] : [$text, null];
    }
}
