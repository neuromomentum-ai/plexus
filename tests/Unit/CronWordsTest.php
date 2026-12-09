<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Queued\CronWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CronWordsTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function said(): array
    {
        return [
            'a day at an hour' => ['0 8 * * *', 'Every day at 08:00'],
            'a day at a minute' => ['30 7 * * *', 'Every day at 07:30'],
            'just after midnight' => ['5 0 * * *', 'Every day at 00:05'],
            'leading zeros' => ['05 08 * * *', 'Every day at 08:05'],
            'two hours' => ['0 8,18 * * *', 'Every day at 08:00 and 18:00'],
            'the same hour twice' => ['0 8,8 * * *', 'Every day at 08:00'],
            'hours given out of order' => ['0 18,8 * * *', 'Every day at 08:00 and 18:00'],
            'three hours' => ['0 8,12,18 * * *', 'Every day at 08:00, 12:00 and 18:00'],
            'a Monday' => ['0 8 * * 1', 'Every Monday at 08:00'],
            'a Monday by name' => ['0 8 * * MON', 'Every Monday at 08:00'],
            'a name in lower case' => ['0 8 * * mon', 'Every Monday at 08:00'],
            'two days' => ['0 8 * * 1,4', 'Every Monday and Thursday at 08:00'],
            'three days apart' => ['0 8 * * 1,3,5', 'Every Monday, Wednesday and Friday at 08:00'],
            'the working week' => ['0 8 * * 1-5', 'Every Monday to Friday at 08:00'],
            'the working week by name' => ['0 8 * * MON-FRI', 'Every Monday to Friday at 08:00'],
            'Sunday as 0' => ['0 8 * * 0', 'Every Sunday at 08:00'],
            'Sunday as 7' => ['0 8 * * 7', 'Every Sunday at 08:00'],
            'Sunday as 0 and as 7' => ['0 8 * * 0,7', 'Every Sunday at 08:00'],
            'the weekend, Sunday first' => ['0 8 * * 0,6', 'Every Saturday and Sunday at 08:00'],
            'Friday to Sunday' => ['0 8 * * 5-7', 'Every Friday to Sunday at 08:00'],
            'Sunday and Monday, not a run' => ['0 8 * * 0,1', 'Every Monday and Sunday at 08:00'],
            'every day of the week' => ['0 8 * * 0-6', 'Every day at 08:00'],
            'days and hours' => ['0 8,17 * * 1-5', 'Every Monday to Friday at 08:00 and 17:00'],
            'a day of the month' => ['0 7 1 * *', 'On day 1 of every month at 07:00'],
            'two days of the month' => ['0 7 15,1 * *', 'On days 1 and 15 of every month at 07:00'],
            'three days of the month' => ['0 7 1,10,20 * *', 'On days 1, 10 and 20 of every month at 07:00'],
            'every minute' => ['* * * * *', 'Every minute'],
            'every minute by step' => ['*/1 * * * *', 'Every minute'],
            'every 5 minutes' => ['*/5 * * * *', 'Every 5 minutes'],
            'every 15 minutes' => ['*/15 * * * *', 'Every 15 minutes'],
            'every hour' => ['0 * * * *', 'Every hour, on the hour'],
            'every hour at half past' => ['30 * * * *', 'Every hour, at 30 past'],
            'every hour by step' => ['0 */1 * * *', 'Every hour, on the hour'],
            'every 2 hours' => ['0 */2 * * *', 'Every 2 hours, on the hour'],
            'every 6 hours at a quarter past' => ['15 */6 * * *', 'Every 6 hours, at 15 past'],
        ];
    }

    #[DataProvider('said')]
    public function test_an_expression_of_the_grammar_is_said_in_words(string $cron, string $words)
    {
        $this->assertSame($words, CronWords::of($cron));
    }

    /** @return array<string, array{string}> */
    public static function unsaid(): array
    {
        return [
            'a step that does not divide the hour' => ['*/7 * * * *'], 'a step that does not divide the day' => ['0 */5 * * *'],
            'a range of hours' => ['0 9-17 * * *'], 'a step in a range' => ['*/5 9-17 * * 1-5'], 'a list of minutes' => ['0,30 8 * * *'],
            'a month named' => ['0 8 * 1 *'], 'both days' => ['0 8 1 * 1'], 'the last day' => ['0 8 L * *'], 'the second Monday' => ['0 8 * * 1#2'],
            'a question mark' => ['0 8 ? * MON'], 'hour 24' => ['0 24 * * *'], 'minute 60' => ['60 8 * * *'], 'day 32' => ['0 8 32 * *'], 'day 0' => ['0 8 0 * *'],
            'day of the week 8' => ['0 8 * * 8'], 'a backward range' => ['0 8 * * 5-1'], 'a macro' => ['@daily'], 'four fields' => ['0 8 * *'],
            'six fields' => ['0 0 8 * * *'], 'two spaces' => ['0  8 * * *'], 'empty' => [''], 'three digits' => ['000 8 * * *'],
            'a step with a leading zero' => ['*/05 * * * *'], 'an hour step with a leading zero' => ['0 */01 * * *'], 'a step of zero' => ['*/0 * * * *'],
        ];
    }

    #[DataProvider('unsaid')]
    public function test_an_expression_outside_the_grammar_has_no_words(string $cron)
    {
        $this->assertNull(CronWords::of($cron));
    }
}
