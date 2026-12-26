<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Catalogue;

use App\Domain\Nutrition\Payloads\FoodsPayload;
use App\Domain\Nutrition\Support\FoodText;
use App\Domain\Nutrition\Support\Text;
use App\Models\Food;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes catalogue rows as shared foods (user_id null) and keeps them in step with the dataset.
 * Maintenance code (the import commands), never a request path: it reads and writes past the
 * user scope on purpose, and every query here names user_id.
 *
 * - Upsert by (dataset, external_id) among the shared rows only (user_id null; the partial unique
 *   index foods_shared_dataset_unique backs it): a user's own food - a copy of a catalogue row
 *   included - is never matched, read or changed. A row whose figures did not move is left alone
 *   (counted unchanged). One import runs at a time (the commands hold a lock).
 * - Portions: a food's shared portions from the dataset follow the dataset (added, changed,
 *   removed); a shared portion made by hand and every user's own portion stay.
 * - finish(): rows of this dataset part (a version prefix) that the finished run did not write -
 *   gone from a newer release, or no longer passing the filter in the same one - are withdrawn:
 *   retired (archived_at + withdrawn_at) when any user's meal, recipe, star, shopping line, portion
 *   or photo points at them, deleted otherwise. A withdrawn row that comes back is restored.
 */
final class CatalogueWriter
{
    private const CHUNK = 400;

    /** Columns written and compared (the change test), in order. */
    private const COLUMNS = [
        'key', 'name', 'name_en', 'name_original', 'language', 'brand', 'barcode',
        'kcal', 'protein_g', 'carb_g', 'fat_g', 'saturated_fat_g', 'fiber_g', 'sugar_g', 'salt_g', 'ethanol_g',
        'source', 'source_note', 'aliases', 'energy_check', 'dataset', 'external_id', 'dataset_version',
        'licence', 'attribution', 'name_folded', 'search_folded',
    ];

    /** Compared as JSON values, not text (jsonb normalises spacing and key order). */
    private const JSON = ['aliases', 'energy_check'];

    /** @var list<CatalogueRow> */
    private array $buffer = [];

    /** @var array<string, int> */
    public array $counts = [
        'read' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'restored' => 0,
        'portions_inserted' => 0, 'portions_updated' => 0, 'portions_deleted' => 0,
        'withdrawn_archived' => 0, 'withdrawn_deleted' => 0, 'already_withdrawn' => 0,
    ];

    /** @var array<string, int> reason => rows left out */
    public array $skipped = [];

    /** @var array<string, true> external ids this run wrote (or would write) */
    private array $seen = [];

    /**
     * @param  float  $maxKcal  energy per 100 g above which a row is junk (the table's limit is 950;
     *                          Open Food Facts uses 900: pure fat is ~900)
     * @param  bool  $zeroIsJunk  a row with every figure zero is junk (crowd-sourced data)
     */
    public function __construct(
        private readonly string $dataset,
        private readonly bool $dryRun = false,
        private readonly float $maxKcal = 950.0,
        private readonly bool $zeroIsJunk = false,
    ) {}

    /** Take one row (written in chunks); a junk row is counted and left out. */
    public function add(CatalogueRow $row): void
    {
        $this->counts['read']++;
        if (($reason = $row->junk($this->maxKcal, $this->zeroIsJunk)) !== null) {
            $this->skip($reason);

            return;
        }
        $this->buffer[$row->externalId] = $row; // a dataset that repeats an id: the last one wins
        $this->seen[$row->externalId] = true;
        if (count($this->buffer) >= self::CHUNK) {
            $this->flush();
        }
    }

    public function skip(string $reason, int $n = 1): void
    {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + $n;
    }

    public function flush(): void
    {
        $rows = array_values($this->buffer);
        $this->buffer = [];
        if ($rows === []) {
            return;
        }
        if ($this->dryRun) {
            $known = DB::table('foods')->whereNull('user_id')->where('dataset', $this->dataset)
                ->whereIn('external_id', array_map(fn (CatalogueRow $r) => $r->externalId, $rows))->count();
            $this->counts['inserted'] += count($rows) - $known;
            $this->counts['unchanged'] += $known;

            return;
        }

        DB::transaction(function () use ($rows) {
            $this->upsert($rows);
            $this->portions($rows);
        });
    }

    /**
     * Withdraw the rows of this dataset part (dataset_version starts with $versionPrefix) that the
     * finished run did not write: an older release's, and the current release's that no longer
     * pass the filter. Call it only after the whole release was read.
     */
    public function finish(string $versionPrefix, string $current): void
    {
        $this->flush();
        Cache::forget(FoodsPayload::CATALOGUE_COUNT);
        $part = DB::table('foods')->whereNull('user_id')->where('dataset', $this->dataset)
            ->where('dataset_version', 'like', addcslashes($versionPrefix, '%_\\').'%')
            ->get(['id', 'external_id', 'dataset_version', 'withdrawn_at']);
        $stale = $part->filter(fn ($r) => $r->dataset_version !== $current || ! isset($this->seen[(string) $r->external_id]));
        $this->counts['already_withdrawn'] = $stale->whereNotNull('withdrawn_at')->count();
        $ids = $stale->whereNull('withdrawn_at')->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
        if ($this->dryRun || $ids === []) {
            $this->counts['withdrawn_archived'] += $this->dryRun ? count($ids) : 0;

            return;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::transaction(function () use ($chunk) {
                $used = self::referenced($chunk);
                // someone's meal, recipe, star, shopping line, portion or photo points at it: retire
                // it (an archive made earlier keeps its date)
                if ($used !== []) {
                    $this->counts['withdrawn_archived'] += DB::table('foods')->whereNull('user_id')->whereIn('id', $used)
                        ->update(['withdrawn_at' => now(), 'archived_at' => DB::raw('coalesce(archived_at, now())'), 'updated_at' => now()]);
                }
                // nobody's: its shared portions and the row go (a user's copy keeps its own numbers;
                // the foreign key sets its copied_from_id null)
                $free = array_values(array_diff($chunk, $used));
                if ($free !== []) {
                    DB::table('food_portions')->whereNull('user_id')->whereIn('food_id', $free)->delete();
                    $this->counts['withdrawn_deleted'] += DB::table('foods')->whereNull('user_id')->whereNull('withdrawn_at')->whereIn('id', $free)->delete();
                }
            });
        }
    }

    /**
     * Which of these shared foods any user's row points at.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function referenced(array $ids): array
    {
        $used = [];
        foreach (['meal_items', 'recipe_items', 'food_favourites', 'shopping_list_items', 'food_portions'] as $table) {
            $used = [...$used, ...DB::table($table)->whereNotNull('user_id')->whereIn('food_id', $ids)->distinct()->pluck('food_id')->all()];
        }
        $used = [...$used, ...DB::table('photos')->whereNotNull('user_id')->where('photoable_type', (new Food)->getMorphClass())
            ->whereIn('photoable_id', $ids)->distinct()->pluck('photoable_id')->all()];

        return array_values(array_unique(array_map('intval', $used)));
    }

    /**
     * Insert the new rows, update the ones whose figures moved (or that come back after a
     * withdrawal), leave the rest. Only shared rows (user_id null) are read or written.
     *
     * @param  list<CatalogueRow>  $rows
     */
    private function upsert(array $rows): void
    {
        $now = now();
        $have = DB::table('foods')->whereNull('user_id')->where('dataset', $this->dataset)
            ->whereIn('external_id', array_map(fn (CatalogueRow $r) => $r->externalId, $rows))
            ->get(['id', 'withdrawn_at', 'archived_at', ...self::COLUMNS])->keyBy('external_id');
        $insert = [];
        foreach ($rows as $row) {
            $data = $this->columns($row);
            $old = $have->get($row->externalId);
            if ($old === null) {
                $insert[] = ['user_id' => null, ...$data, 'imported_at' => $now, 'created_at' => $now, 'updated_at' => $now];

                continue;
            }
            if (! $this->differs($old, $data) && $old->withdrawn_at === null) {
                $this->counts['unchanged']++;

                continue;
            }
            $update = [...$data, 'imported_at' => $now, 'updated_at' => $now];
            if ($old->withdrawn_at !== null) {
                // the dataset has it again: back in the catalogue
                $update += ['withdrawn_at' => null, 'archived_at' => null];
                $this->counts['restored']++;
            }
            DB::table('foods')->whereNull('user_id')->where('id', $old->id)->update($update);
            $this->counts['updated']++;
        }
        if ($insert !== []) {
            DB::table('foods')->insert($insert);
            $this->counts['inserted'] += count($insert);
        }
    }

    /** @return array<string, mixed> the row in the foods table's columns */
    private function columns(CatalogueRow $row): array
    {
        // an alias of no letters has only the word slug() gives for that, which names no food (it was "nepoznato" before)
        $aliases = array_values(array_unique(array_filter(array_map(fn (string $a) => Text::slug($a), $row->aliases), fn ($a) => ! in_array($a, ['unknown', 'nepoznato'], true))));
        sort($aliases);
        $text = FoodText::columns($row->name, $row->nameEn, $row->nameOriginal, $row->brand, $aliases);
        $data = [
            'key' => $row->key(),
            'name' => mb_substr($row->name, 0, 255),
            'name_en' => $row->nameEn === null ? null : mb_substr($row->nameEn, 0, 255),
            'name_original' => $row->nameOriginal,
            'language' => $row->language,
            'brand' => $row->brand === null ? null : mb_substr($row->brand, 0, 255),
            'barcode' => $row->barcode,
            'source' => $row->source,
            'source_note' => $row->sourceNote,
            'aliases' => json_encode($aliases, JSON_UNESCAPED_UNICODE),
            'energy_check' => ($check = $row->energyCheck()) === null ? null : json_encode($check),
            'dataset' => $row->dataset,
            'external_id' => $row->externalId,
            'dataset_version' => $row->version,
            'licence' => $row->licence,
            'attribution' => $row->attribution,
            'name_folded' => $text['name_folded'],
            'search_folded' => $text['search_folded'],
        ];
        foreach (CatalogueRow::NUTRIENTS as $n) {
            $data[$n] = CatalogueRow::round($row->per100[$n] ?? null);
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function differs(object $old, array $data): bool
    {
        foreach (self::COLUMNS as $c) {
            $a = $old->{$c};
            $b = $data[$c];
            if (in_array($c, self::JSON, true)) {
                if (json_decode((string) ($a ?? 'null'), true) != json_decode((string) ($b ?? 'null'), true)) {
                    return true;
                }
            } elseif (in_array($c, CatalogueRow::NUTRIENTS, true)) {
                if (($a === null) !== ($b === null) || ($a !== null && abs((float) $a - (float) $b) > 1e-9)) {
                    return true;
                }
            } elseif ((string) $a !== (string) $b || ($a === null) !== ($b === null)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<CatalogueRow> $rows */
    private function portions(array $rows): void
    {
        $ids = DB::table('foods')->whereNull('user_id')->where('dataset', $this->dataset)
            ->whereIn('external_id', array_map(fn (CatalogueRow $r) => $r->externalId, $rows))
            ->pluck('id', 'external_id');
        $want = [];
        foreach ($rows as $row) {
            $foodId = $ids[$row->externalId] ?? null;
            if ($foodId === null) {
                continue;
            }
            foreach ($row->portions as $p) {
                $unit = mb_substr(mb_strtolower(trim($p['unit'])), 0, 64);
                if ($unit === '' || ! ($p['grams'] > 0) || $p['grams'] > 5000) {
                    continue;
                }
                $want["{$foodId}|{$unit}"] ??= [
                    // a density (grams per ml) keeps three decimals, a measure one
                    'food_id' => (int) $foodId, 'unit' => $unit, 'grams' => round((float) $p['grams'], $unit === 'ml' ? 3 : 1),
                    'source' => $row->source, 'note' => $p['note'] === null ? null : mb_substr($p['note'], 0, 500),
                    'dataset' => $row->dataset, 'external_id' => $p['external_id'], 'dataset_version' => $row->version,
                    'licence' => $row->licence,
                ];
            }
        }
        $have = DB::table('food_portions')->whereNull('user_id')->whereIn('food_id', $ids->values()->all())
            ->get(['id', 'food_id', 'unit', 'grams', 'source', 'note', 'dataset', 'external_id', 'dataset_version', 'licence'])
            ->keyBy(fn ($p) => "{$p->food_id}|{$p->unit}");
        $now = now();
        $insert = [];
        foreach ($want as $k => $p) {
            $old = $have->get($k);
            if ($old === null) {
                $insert[] = $p + ['user_id' => null, 'created_at' => $now, 'updated_at' => $now];

                continue;
            }
            $changed = (float) $old->grams !== $p['grams'] || $old->source !== $p['source'] || $old->note !== $p['note']
                || $old->dataset !== $p['dataset'] || $old->external_id !== $p['external_id']
                || $old->dataset_version !== $p['dataset_version'] || $old->licence !== $p['licence'];
            if ($changed) {
                DB::table('food_portions')->whereNull('user_id')->where('id', $old->id)
                    ->update(array_diff_key($p, ['food_id' => 1, 'unit' => 1]) + ['updated_at' => $now]);
                $this->counts['portions_updated']++;
            }
        }
        if ($insert !== []) {
            DB::table('food_portions')->insert($insert);
            $this->counts['portions_inserted'] += count($insert);
        }
        $gone = $have->filter(fn ($p, $k) => ! isset($want[$k]) && $p->dataset !== null)->map(fn ($p) => (int) $p->id)->values()->all();
        if ($gone !== []) {
            $this->counts['portions_deleted'] += DB::table('food_portions')->whereNull('user_id')->whereIn('id', $gone)->delete();
        }
    }
}
