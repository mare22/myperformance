<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Catalogue;

use App\Domain\Nutrition\Support\Text;
use Generator;
use RuntimeException;

/**
 * Reads the Open Food Facts CSV export (tab-separated, one product per line, gzip) as a stream:
 * the multi-GB file is inflated and filtered on the fly, line by line, and never kept. A product
 * becomes a catalogue row when it is sold in one of the configured countries (countries_tags),
 * has a name, an energy per 100 g (kcal, else the kJ figure / 4.184) and protein, carbohydrate
 * and fat per 100 g. Everything else it states per 100 g comes along (saturated fat, fibre,
 * sugars, salt - else sodium x 2.5 -, alcohol: OFF gives % vol, stored as g = % x 0.789); what it
 * does not state stays null.
 *
 * Source: `label` when the product's nutrition facts are marked complete by its contributors
 * (states en:nutrition-facts-completed), a photo of the nutrition table is selected
 * (en:nutrition-photo-selected) and all seven figures of the EU nutrition label are there
 * (energy, fat, saturates, carbohydrate, sugars, protein, salt); `web` otherwise. The figures are
 * as sold, per 100 g (a drink's are per 100 ml as labelled, read as 100 g).
 *
 * The serving (serving_quantity, with serving_size as its note) becomes the portion `porcija`,
 * the package (product_quantity) the portion `pakovanje`. A name written in Cyrillic is stored in
 * Latin (the original stays in name_original). The language of a product name is not in the
 * export, so it is left unstated (null).
 */
final class OffReader
{
    /** @var array<string, int> */
    public array $stats = ['lines' => 0, 'in_region' => 0, 'unreadable' => 0, 'no_code' => 0, 'macros_missing' => 0, 'label' => 0, 'web' => 0];

    /** Bytes of the stream before and after inflating (when it was gzip). */
    public int $bytesIn = 0;

    public int $bytesOut = 0;

    /** @var array<string, int>|null column name => index */
    private ?array $columns = null;

    /** @param list<string> $countries countries_tags values, e.g. en:serbia */
    public function __construct(
        private readonly array $countries,
        private readonly string $version,
        private readonly string $licence = 'ODbL-1.0',
        private readonly string $attribution = 'Open Food Facts',
    ) {}

    /**
     * The chunks of a file on disk.
     *
     * @return Generator<int, string>
     */
    public static function fileChunks(string $path, int $size = 1 << 20): Generator
    {
        $h = fopen($path, 'rb');
        if ($h === false) {
            throw new RuntimeException('Cannot read '.basename($path));
        }
        try {
            while (! feof($h)) {
                $chunk = fread($h, $size);
                if ($chunk === false) {
                    throw new RuntimeException('Read error on '.basename($path));
                }
                if ($chunk !== '') {
                    yield $chunk;
                }
            }
        } finally {
            fclose($h);
        }
    }

    /**
     * Lines of a stream of chunks, inflated on the fly when it is gzip (also a file of several
     * gzip members, one after the other). A gzip stream that stops inside a member is an error,
     * never a shorter catalogue.
     *
     * @param  iterable<string>  $chunks
     * @return Generator<int, string>
     */
    public function lines(iterable $chunks, bool $gzip): Generator
    {
        $buffer = '';
        $ctx = null;
        $fed = 0;
        foreach ($chunks as $chunk) {
            $this->bytesIn += strlen($chunk);
            while ($chunk !== '') {
                if (! $gzip) {
                    $out = $chunk;
                    $chunk = '';
                } else {
                    if ($ctx === null) {
                        $ctx = inflate_init(ZLIB_ENCODING_GZIP);
                        $fed = 0;
                        if ($ctx === false) {
                            throw new RuntimeException('zlib is not available');
                        }
                    }
                    $out = inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
                    if ($out === false) {
                        throw new RuntimeException('The dump is not valid gzip.');
                    }
                    $fed += strlen($chunk);
                    if (inflate_get_status($ctx) === ZLIB_STREAM_END) {
                        $left = $fed - inflate_get_read_len($ctx);
                        $chunk = $left > 0 ? substr($chunk, -$left) : '';
                        $ctx = null;
                    } else {
                        $chunk = '';
                    }
                }
                $this->bytesOut += strlen($out);
                $buffer .= $out;
                if (! str_contains($out, "\n")) {
                    continue;
                }
                $parts = explode("\n", $buffer);
                $buffer = (string) array_pop($parts);
                foreach ($parts as $line) {
                    yield rtrim($line, "\r");
                }
            }
        }
        if ($gzip && $ctx !== null) {
            // a gzip member that never reached its end: the download was cut short
            throw new RuntimeException('The dump ends in the middle of its gzip stream (a truncated download?).');
        }
        if ($buffer !== '') {
            yield rtrim($buffer, "\r");
        }
    }

    /**
     * Catalogue rows from the export's lines (the first one is the header). $keep receives the
     * header and every line of a product sold in the region, verbatim (the filtered extract).
     *
     * @param  iterable<string>  $lines
     * @param  (callable(string): void)|null  $keep
     * @return Generator<int, CatalogueRow>
     */
    public function read(iterable $lines, ?callable $keep = null): Generator
    {
        $countryIndex = null;
        foreach ($lines as $line) {
            if ($this->columns === null) {
                $this->columns = array_flip(array_map('trim', explode("\t", $line)));
                foreach (['code', 'product_name', 'countries_tags', 'proteins_100g', 'carbohydrates_100g', 'fat_100g'] as $required) {
                    if (! isset($this->columns[$required])) {
                        throw new RuntimeException("The export has no {$required} column.");
                    }
                }
                $countryIndex = $this->columns['countries_tags'];
                if ($keep !== null) {
                    $keep($line);
                }

                continue;
            }
            if ($line === '') {
                continue;
            }
            $this->stats['lines']++;
            // only the columns up to countries_tags are split for every product: cheap
            $head = explode("\t", $line, $countryIndex + 2);
            if (! $this->inRegion($head[$countryIndex] ?? '')) {
                continue;
            }
            $this->stats['in_region']++;
            $cells = explode("\t", $line);
            if (count($cells) < count($this->columns)) {
                $this->stats['unreadable']++;

                continue;
            }
            if ($keep !== null) {
                $keep($line);
            }
            $row = $this->row($cells);
            if ($row !== null) {
                yield $row;
            }
        }
    }

    private function inRegion(string $tags): bool
    {
        if ($tags === '') {
            return false;
        }
        foreach ($this->countries as $country) {
            if (str_contains($tags, $country)) {
                // exact tag, not a prefix of a longer one
                return count(array_intersect(explode(',', $tags), $this->countries)) > 0;
            }
        }

        return false;
    }

    /** @param list<string> $cells */
    private function row(array $cells): ?CatalogueRow
    {
        $get = function (string $column) use ($cells): string {
            $i = $this->columns[$column] ?? null;

            return $i === null ? '' : trim((string) ($cells[$i] ?? ''));
        };
        $num = fn (string $column) => CatalogueRow::number($get($column));

        $code = $get('code');
        if ($code === '' || mb_strlen($code) > 64) {
            $this->stats['no_code']++;

            return null;
        }
        // the product's name, else its generic name when that one reads and the name does not
        // (a name of a few signs, or in a script the app does not read, is no name: junk() says so)
        $clean = fn (string $text) => trim((string) preg_replace('/\s+/u', ' ', $text));
        $original = $clean($get('product_name'));
        $generic = $clean($get('generic_name'));
        if (! CatalogueRow::readableName($original) && CatalogueRow::readableName($generic)) {
            $original = $generic;
        }
        $name = Text::isCyrillic($original) ? Text::latin($original) : $original;

        $kj = $num('energy-kj_100g') ?? $num('energy_100g');
        $kcal = $num('energy-kcal_100g') ?? ($kj === null ? null : $kj / 4.184);
        $protein = $num('proteins_100g');
        $carb = $num('carbohydrates_100g');
        $fat = $num('fat_100g');
        if ($protein === null || $carb === null || $fat === null) {
            $this->stats['macros_missing']++;

            return null;
        }
        $sodium = $num('sodium_100g');
        $salt = $num('salt_100g') ?? ($sodium === null ? null : $sodium * 2.5);
        $alcohol = $num('alcohol_100g');
        $per100 = [
            'kcal' => $kcal,
            'protein_g' => $protein,
            'carb_g' => $carb,
            'fat_g' => $fat,
            'saturated_fat_g' => $num('saturated-fat_100g'),
            'fiber_g' => $num('fiber_100g'),
            'sugar_g' => $num('sugars_100g'),
            'salt_g' => $salt,
            'ethanol_g' => $alcohol === null ? null : $alcohol * 0.789,
        ];

        $states = explode(',', $get('states_tags'));
        $complete = in_array('en:nutrition-facts-completed', $states, true) && in_array('en:nutrition-photo-selected', $states, true);
        $euLabel = $kcal !== null && $per100['saturated_fat_g'] !== null && $per100['sugar_g'] !== null && $salt !== null;
        $source = $complete && $euLabel ? 'label' : 'web';
        $this->stats[$source]++;

        $brand = trim((string) explode(',', $get('brands'))[0]);
        $barcode = preg_match('/^\d{8,14}$/', $code) ? $code : null;
        $portions = [];
        $serving = $num('serving_quantity');
        if ($serving !== null && $serving >= 1 && $serving <= 2000) {
            $portions[] = ['unit' => 'porcija', 'grams' => $serving, 'note' => $get('serving_size') !== '' ? mb_substr($get('serving_size'), 0, 200) : null, 'external_id' => 'serving'];
        }
        $package = $num('product_quantity');
        if ($package !== null && $package >= 1 && $package <= 5000) {
            $portions[] = ['unit' => 'pakovanje', 'grams' => $package, 'note' => $get('quantity') !== '' ? mb_substr($get('quantity'), 0, 200) : null, 'external_id' => 'package'];
        }

        return new CatalogueRow(
            dataset: 'off',
            externalId: $code,
            version: $this->version,
            name: mb_substr($name, 0, 255),
            per100: $per100,
            source: $source,
            sourceNote: "{$this->attribution} (ODbL), dump {$this->version}, barcode {$code}",
            licence: $this->licence,
            attribution: $this->attribution,
            nameEn: null,
            nameOriginal: $original === '' ? null : $original,
            language: null,
            brand: $brand === '' ? null : (Text::isCyrillic($brand) ? Text::latin($brand) : $brand),
            barcode: $barcode,
            aliases: [],
            portions: $portions,
        );
    }
}
