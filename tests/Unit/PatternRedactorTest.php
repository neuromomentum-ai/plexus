<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Redaction\PatternRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PatternRedactorTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function masked(): array
    {
        return [
            'an e-mail address' => ['jonas@example.com', '[e-mail]'],
            'an e-mail address with dots, a plus and a subdomain' => ['Rašykite jonas.petraitis+plexus@mail.example.lt.', 'Rašykite [e-mail].'],
            'an e-mail address with letters outside ASCII' => ['jūratė@paštas.lt', '[e-mail]'],
            'a Lithuanian mobile, international' => ['+370 612 34567', '[phone]'],
            'a Lithuanian mobile, international, in one run' => ['+37061234567', '[phone]'],
            'a Lithuanian mobile, the country code in brackets' => ['(+370) 612-34567', '[phone]'],
            'a Lithuanian mobile, with 00 for the plus' => ['00370 612 34567', '[phone]'],
            'a Vilnius line, international' => ['+370 5 212 3456', '[phone]'],
            'a British number, international' => ['+44 20 7946 0958', '[phone]'],
            'a British number, with its trunk 0 in brackets' => ['+44 (0)20 7946 0958', '[phone]'],
            'a Lithuanian mobile, national' => ['8 612 34567', '[phone]'],
            'a Lithuanian mobile, national, in one run' => ['861234567', '[phone]'],
            'a Lithuanian mobile, national, with hyphens' => ['8-612-34567', '[phone]'],
            'a Lithuanian mobile, national, its code in brackets' => ['8 (612) 34567', '[phone]'],
            'a Lithuanian mobile, national, 8 and its code in brackets' => ['(8 612) 34567', '[phone]'],
            'a Vilnius line, national' => ['8 5 212 3456', '[phone]'],
            'a British number, national' => ['020 7946 0958', '[phone]'],
            'a North American number' => ['(555) 123-4567', '[phone]'],
            'a North American number with hyphens' => ['555-123-4567', '[phone]'],
            'a phone and an e-mail address in a sentence' => [
                'Skambinkite 8 612 34567 arba rašykite jonas@example.com, ačiū.',
                'Skambinkite [phone] arba rašykite [e-mail], ačiū.',
            ],
            'after a label and before a comma' => ['Tel.: +370 612 34567, el. p.: a@b.lt', 'Tel.: [phone], el. p.: [e-mail]'],
            'a phone followed by a sentence\'s full stop' => ['Mano numeris 861234567.', 'Mano numeris [phone].'],
            'a phone ahead of a count' => ['8 612 34567, 2 vnt.', '[phone], 2 vnt.'],
            'two of each' => ['a@b.lt, c@d.lt; +370 612 34567 / 8 612 76543', '[e-mail], [e-mail]; [phone] / [phone]'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function untouched(): array
    {
        return [
            'a price' => ['Kaina 12.50 EUR'],
            'a price with a decimal comma' => ['12,50 €'],
            'a price in thousands' => ['1 200 EUR'],
            'a price in millions' => ['1 200 000 EUR'],
            'a large round sum starting with 8' => ['800 000 000 EUR'],
            'a sum starting with 8' => ['8 000 EUR'],
            'a rise with a plus' => ['+12.50 EUR, +5 %'],
            'a rise in thousands with a plus' => ['+1 200 EUR'],
            'a date, ISO' => ['2026-12-08'],
            'a date, Lithuanian' => ['08.12.2026'],
            'a date with spaces' => ['8 12 2026'],
            'a date and a time' => ['2026-12-08 14:30'],
            'a time with seconds' => ['14:30:15'],
            'a time at eight' => ['8:30'],
            'a count' => ['42 vnt.'],
            'counts in a sentence' => ['3 kambariai, 2 vonios, 8 langai'],
            'a version' => ['1.2.3'],
            'a version with a v' => ['v2.10.4'],
            'a PHP version' => ['PHP 8.4.28'],
            'an IP address' => ['192.168.0.1'],
            'a short digit run' => ['12345'],
            'an order number' => ['Užsakymas 123456'],
            'an ISBN' => ['ISBN 978-3-16-148410-0'],
            'a year' => ['2026'],
            'a phone-like run inside a longer one' => ['18612345678'],
            'an at sign that is no address' => ['@jonas, 5 @ 3 EUR'],
            'no digits and no at sign' => ['Labas, kaip sekasi?'],
            'an empty text' => [''],
        ];
    }

    #[DataProvider('masked')]
    public function test_masks_e_mail_addresses_and_phone_numbers(string $text, string $expected)
    {
        $this->assertSame($expected, (new PatternRedactor)->redact($text));
    }

    #[DataProvider('untouched')]
    public function test_leaves_ordinary_numbers_alone(string $text)
    {
        $this->assertSame($text, (new PatternRedactor)->redact($text));
    }

    public function test_is_a_redactor()
    {
        $this->assertInstanceOf(Redactor::class, new PatternRedactor);
    }

    public function test_a_text_it_cannot_read_throws_rather_than_coming_back_unmasked()
    {
        // A pattern that gives up (PCRE's backtracking limit) must not hand the text back as it was.
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->expectException(\RuntimeException::class);
            (new PatternRedactor)->redact(str_repeat('a', 200).'@example.com');
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }
}
