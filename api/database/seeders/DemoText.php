<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Locale;
use LogicException;

/**
 * The demo season's words in the seeded account's language. Each seeder writes its text in
 * Serbian, where it is used, and keeps the English of every such line in its own table (Serbian
 * line => English line); this picks one of the two. Only words change with the language: the
 * seeders draw the same random numbers in the same order whatever it is.
 *
 *   $t = new DemoText($user->locale, self::EN);
 *   $t('Lagano.')                          'Lagano.' or 'Easy.'
 *   $t('Tempo :km km', [':km' => '6'])     placeholders are replaced after the pick
 *
 * Any language but English is Serbian. A line missing from the English table is an error, not a
 * Serbian word on an English screen.
 */
final class DemoText
{
    public readonly string $locale;

    /** @param array<string, string> $english Serbian line => English line */
    public function __construct(Locale|string|null $locale, private readonly array $english)
    {
        $value = $locale instanceof Locale ? $locale->value : $locale;
        $this->locale = $value === Locale::En->value ? Locale::En->value : Locale::Sr->value;
    }

    /** @param array<string, string|int|float> $with placeholder => value */
    public function __invoke(string $sr, array $with = []): string
    {
        $text = $this->locale === Locale::En->value
            ? ($this->english[$sr] ?? throw new LogicException("The demo season has no English for '{$sr}'."))
            : $sr;

        return $with === [] ? $text : strtr($text, array_map('strval', $with));
    }
}
