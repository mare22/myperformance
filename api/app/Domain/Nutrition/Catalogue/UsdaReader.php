<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Catalogue;

use Generator;
use RuntimeException;
use ZipArchive;

/**
 * Reads a USDA FoodData Central release (Foundation Foods, SR Legacy) into catalogue rows, from
 * the official download: the CSV zip (food.csv, food_nutrient.csv, food_portion.csv,
 * measure_unit.csv; the release's own list of its foods, foundation_food.csv or
 * sr_legacy_food.csv, picks the foods) or the JSON zip ({"FoundationFoods": [...]}). A folder with
 * the CSV files unpacked reads the same.
 *
 * Per 100 g, nutrients by FDC nutrient id:
 * - energy (kcal): the stated energy (1008); else Atwater with specific factors (2048), else with
 *   general factors (2047) - both stated by FDC; else the kJ figure (1062) / 4.184; else the
 *   macros' own Atwater energy (4/4/9/7) when protein, carbohydrate and fat are all stated;
 * - protein 1003; fat 1004 (else total fat NLEA 1085); carbohydrate by difference 1005 (else
 *   100 - water - protein - fat - ash - alcohol when all of those are stated); saturated fat 1258;
 *   fibre 1079; sugars 2000 (else 1063); sodium 1093 (mg) -> salt = sodium x 2.5 / 1000;
 *   alcohol 1018 -> ethanol_g.
 * A nutrient the release does not state stays null. Household measures become portions
 * (UsdaUnits). The Serbian name, a short English name and aliases come from the committed mapping
 * (database/catalogue/usda-sr.json); a food without one keeps its English name (language en).
 */
final class UsdaReader
{
    private const N = [
        'kcal' => 1008, 'atwater_specific' => 2048, 'atwater_general' => 2047, 'kj' => 1062,
        'protein' => 1003, 'fat' => 1004, 'fat_nlea' => 1085, 'carb' => 1005, 'saturated' => 1258,
        'fiber' => 1079, 'sugar' => 2000, 'sugar_nlea' => 1063, 'sodium' => 1093, 'alcohol' => 1018,
        'water' => 1051, 'ash' => 1007,
    ];

    /** The largest JSON release read whole (SR Legacy's JSON is ~200 MB: read its CSV instead). */
    private const MAX_JSON_BYTES = 64 * 1024 * 1024;

    /** @var array<string, int> how the energy was found, for the report */
    public array $energy = [];

    /**
     * @param  array<string, array{name: string, en?: string, aliases?: list<string>}>  $mapping  FDC id => names
     */
    public function __construct(
        private readonly string $label,
        private readonly string $version,
        private readonly array $mapping,
        private readonly string $licence = 'CC0-1.0',
        private readonly string $attribution = 'USDA FoodData Central',
    ) {}

    /**
     * The committed mapping: {"foods": {"<fdc id>": {"name": "...", "en": "...", "aliases": [...]}}}.
     *
     * @return array<string, array{name: string, en?: string, aliases?: list<string>}>
     */
    public static function mapping(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);

        return is_array($data['foods'] ?? null) ? $data['foods'] : [];
    }

    /** @return Generator<int, CatalogueRow> */
    public function read(string $path): Generator
    {
        if (is_dir($path)) {
            yield from $this->fromCsv(fn (string $name) => is_file("{$path}/{$name}") ? fopen("{$path}/{$name}", 'r') : null);

            return;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Not a readable zip: '.basename($path));
        }
        try {
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat !== false && ! str_ends_with($stat['name'], '/')) {
                    $entries[basename($stat['name'])] = $stat;
                }
            }
            $json = array_values(array_filter($entries, fn ($s) => str_ends_with($s['name'], '.json')));
            if (isset($entries['food.csv'])) {
                yield from $this->fromCsv(fn (string $name) => isset($entries[$name]) ? $zip->getStream($entries[$name]['name']) : null);
            } elseif ($json !== []) {
                if ($json[0]['size'] > self::MAX_JSON_BYTES) {
                    throw new RuntimeException('The JSON release is too large to read whole; use its CSV download.');
                }
                $data = json_decode((string) $zip->getFromName($json[0]['name']), true, 64, JSON_THROW_ON_ERROR);
                yield from $this->fromJson(is_array($data) ? $data : []);
            } else {
                throw new RuntimeException('The zip holds neither food.csv nor a JSON release: '.basename($path));
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string, mixed>  $data  {"FoundationFoods": [...]} or {"SRLegacyFoods": [...]}
     * @return Generator<int, CatalogueRow>
     */
    public function fromJson(array $data): Generator
    {
        foreach ($data as $foods) {
            if (! is_array($foods)) {
                continue;
            }
            foreach ($foods as $food) {
                if (! is_array($food) || ! isset($food['fdcId'], $food['description'])) {
                    continue;
                }
                $nutrients = [];
                foreach ((array) ($food['foodNutrients'] ?? []) as $n) {
                    $id = (int) ($n['nutrient']['id'] ?? 0);
                    $amount = CatalogueRow::number($n['amount'] ?? null);
                    if ($id > 0 && $amount !== null) {
                        $nutrients[$id] = $amount;
                    }
                }
                $portions = [];
                $list = (array) ($food['foodPortions'] ?? []);
                usort($list, fn ($a, $b) => ($a['sequenceNumber'] ?? 0) <=> ($b['sequenceNumber'] ?? 0));
                foreach ($list as $p) {
                    $portion = UsdaUnits::portion(
                        CatalogueRow::number($p['amount'] ?? $p['value'] ?? null),
                        $p['measureUnit']['name'] ?? null, $p['modifier'] ?? null, $p['portionDescription'] ?? null,
                        CatalogueRow::number($p['gramWeight'] ?? null),
                    );
                    if ($portion !== null) {
                        $portions[] = $portion + ['external_id' => isset($p['id']) ? (string) $p['id'] : null];
                    }
                }
                yield $this->row((string) $food['fdcId'], (string) $food['description'], $nutrients, $portions);
            }
        }
    }

    /**
     * @param  callable(string): (resource|null|false)  $open  a CSV file of the release by name
     * @return Generator<int, CatalogueRow>
     */
    private function fromCsv(callable $open): Generator
    {
        $only = null;
        foreach (['foundation_food.csv', 'sr_legacy_food.csv'] as $list) {
            if (($h = $open($list)) !== null && $h !== false) {
                $only = [];
                foreach ($this->csv($h) as $r) {
                    $only[(string) $r['fdc_id']] = true;
                }
            }
        }
        $foods = [];
        $h = $open('food.csv');
        if ($h === null || $h === false) {
            throw new RuntimeException('food.csv is missing from the release.');
        }
        foreach ($this->csv($h) as $r) {
            $id = (string) ($r['fdc_id'] ?? '');
            if ($id !== '' && ($only === null || isset($only[$id]))) {
                $foods[$id] = (string) ($r['description'] ?? '');
            }
        }
        $wanted = array_flip(array_values(self::N));
        $nutrients = [];
        if (($h = $open('food_nutrient.csv')) !== null && $h !== false) {
            foreach ($this->csv($h) as $r) {
                $id = (string) ($r['fdc_id'] ?? '');
                $nid = (int) ($r['nutrient_id'] ?? 0);
                if (isset($foods[$id], $wanted[$nid]) && ($v = CatalogueRow::number($r['amount'] ?? null)) !== null) {
                    $nutrients[$id][$nid] = $v;
                }
            }
        }
        $units = [];
        if (($h = $open('measure_unit.csv')) !== null && $h !== false) {
            foreach ($this->csv($h) as $r) {
                $units[(string) $r['id']] = (string) ($r['name'] ?? '');
            }
        }
        $portions = [];
        if (($h = $open('food_portion.csv')) !== null && $h !== false) {
            foreach ($this->csv($h) as $r) {
                $id = (string) ($r['fdc_id'] ?? '');
                if (isset($foods[$id])) {
                    $portions[$id][] = $r;
                }
            }
        }
        foreach ($foods as $id => $description) {
            $list = $portions[$id] ?? [];
            usort($list, fn ($a, $b) => (int) ($a['seq_num'] ?? 0) <=> (int) ($b['seq_num'] ?? 0));
            $out = [];
            foreach ($list as $p) {
                $portion = UsdaUnits::portion(
                    CatalogueRow::number($p['amount'] ?? null), $units[(string) ($p['measure_unit_id'] ?? '')] ?? null,
                    $p['modifier'] ?? null, $p['portion_description'] ?? null, CatalogueRow::number($p['gram_weight'] ?? null),
                );
                if ($portion !== null) {
                    $out[] = $portion + ['external_id' => isset($p['id']) ? (string) $p['id'] : null];
                }
            }
            yield $this->row((string) $id, $description, $nutrients[$id] ?? [], $out);
        }
    }

    /**
     * @param  resource  $handle
     * @return Generator<int, array<string, string>>
     */
    private function csv($handle): Generator
    {
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if (! is_array($header)) {
                return;
            }
            $header = array_map(fn ($h) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h)), $header);
            while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($line === [null] || count($line) < count($header)) {
                    continue;
                }
                yield array_combine($header, array_slice($line, 0, count($header)));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<int, float>  $n  nutrient id => amount per 100 g
     * @param  list<array{unit: string, grams: float, note: string, external_id: ?string}>  $portions
     */
    private function row(string $fdcId, string $description, array $n, array $portions): CatalogueRow
    {
        $g = fn (string $k) => $n[self::N[$k]] ?? null;
        $protein = $g('protein');
        $fat = $g('fat') ?? $g('fat_nlea');
        $alcohol = $g('alcohol');
        $carb = $g('carb');
        if ($carb !== null && $carb < 0 && $carb > -2) {
            $carb = 0.0; // "by difference" a hair under zero (analytical error) is none
        }
        $carbNote = null;
        if ($carb === null && $g('water') !== null && $protein !== null && $fat !== null && $g('ash') !== null) {
            $carb = max(0.0, 100.0 - $g('water') - $protein - $fat - $g('ash') - ($alcohol ?? 0.0));
            $carbNote = 'carbohydrate by difference';
        }
        [$kcal, $basis] = match (true) {
            $g('kcal') !== null => [$g('kcal'), 'stated'],
            $g('atwater_specific') !== null => [$g('atwater_specific'), 'Atwater specific factors'],
            $g('atwater_general') !== null => [$g('atwater_general'), 'Atwater general factors'],
            $g('kj') !== null => [$g('kj') / 4.184, 'from kJ'],
            $protein !== null && $carb !== null && $fat !== null => [$protein * 4 + $carb * 4 + $fat * 9 + ($alcohol ?? 0) * 7, 'Atwater 4/4/9 from the macros'],
            default => [null, 'none'],
        };
        $this->energy[$basis] = ($this->energy[$basis] ?? 0) + 1;
        $sodium = $g('sodium');
        $per100 = [
            'kcal' => $kcal,
            'protein_g' => $protein,
            'carb_g' => $carb,
            'fat_g' => $fat,
            'saturated_fat_g' => $g('saturated'),
            'fiber_g' => $g('fiber'),
            'sugar_g' => $g('sugar') ?? $g('sugar_nlea'),
            'salt_g' => $sodium === null ? null : $sodium * 2.5 / 1000,
            'ethanol_g' => $alcohol,
        ];
        $notes = array_values(array_filter([$basis !== 'stated' && $basis !== 'none' ? "energy: {$basis}" : null, $carbNote]));
        $sourceNote = "{$this->attribution}, {$this->label} {$this->version}, FDC {$fdcId}".($notes === [] ? '' : ' ('.implode('; ', $notes).')');
        $map = $this->mapping[$fdcId] ?? null;
        $sr = is_array($map) && is_string($map['name'] ?? null) && trim($map['name']) !== '' ? trim($map['name']) : null;

        return new CatalogueRow(
            dataset: 'usda_fdc',
            externalId: $fdcId,
            version: "{$this->label} {$this->version}",
            name: $sr ?? trim($description),
            per100: $per100,
            source: 'web',
            sourceNote: $sourceNote,
            licence: $this->licence,
            attribution: $this->attribution,
            nameEn: $sr !== null && is_string($map['en'] ?? null) && trim($map['en']) !== '' ? trim($map['en']) : trim($description),
            nameOriginal: trim($description),
            language: $sr !== null ? 'sr' : 'en',
            aliases: $sr !== null ? array_values(array_filter((array) ($map['aliases'] ?? []), 'is_string')) : [],
            portions: UsdaUnits::distinct($portions),
        );
    }
}
