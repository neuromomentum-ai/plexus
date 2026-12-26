<?php

namespace NeuroMomentum\Plexus\Mail;

/** The styles the views of the mails repeat: printed on each element, or once as the rules of the digest's cards. */
class Look
{
    public const FONT = '-apple-system, Segoe UI, Helvetica, Arial, sans-serif';

    /** A muted line under or beside what a mail holds. */
    public const NOTE = 'font:400 13px/1.5 '.self::FONT.';color:#52525b;';

    /** The heading of a mail. */
    public const HEADING = 'font:600 22px/1.3 '.self::FONT.';color:#18181b;word-break:break-word;';

    /** The line under the heading. */
    public const LEAD = 'font:400 15px/1.5 '.self::FONT.';color:#52525b;padding-top:8px;';

    /** A short word on a grey ground. */
    public const PILL = 'display:inline-block;white-space:nowrap;border-radius:999px;padding:3px 9px;font:600 12px/1.4 '.self::FONT.';background:#f4f4f5;color:#18181b;border:1px solid #f4f4f5;';

    /** The name over a part of a mail. */
    public const LABEL = 'font:600 12px/1.4 '.self::FONT.';color:#52525b;padding-bottom:6px;';

    /** The ground and the edge of a block that holds a text a run wrote. */
    public const BOX = 'background:#fafafa;border:1px solid #e4e4e7;border-radius:8px;';

    /** The text inside such a block. */
    public const BOX_TEXT = 'color:#18181b;word-break:break-word;';

    /** The block in the smaller size of the digest's cards. */
    public const SMALL_BLOCK = self::BOX.'padding:10px 12px;font:400 13px/1.55 '.self::FONT.';'.self::BOX_TEXT;

    public const TABLE = 'border-collapse:separate;';
}
