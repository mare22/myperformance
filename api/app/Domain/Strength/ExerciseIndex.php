<?php

declare(strict_types=1);

namespace App\Domain\Strength;

use App\Models\StrengthMax;
use App\Models\StrengthSet;
use App\Models\UserExercise;
use Illuminate\Support\Facades\DB;

/**
 * The movements one user can name: the global catalogue (free-exercise-db) and the user's own
 * exercise book (their aliases, a catalogue link or a movement of their own), read once per
 * request, with how often and how recently each was trained.
 *
 * Identity: a catalogue movement is its catalogue id, whatever book entry wraps it (two entries
 * wrapping one catalogue row are one movement, `ids`); a movement of the user's own is its book
 * entry. Names are English (a wrapped entry takes the catalogue's name); `name_sr` is the
 * catalogue's Serbian gloss, a display line that search may match and resolution never does.
 *
 * - `search()` is the autosuggest: folded words (diacritics both ways), ranked, the user's own
 *   trained movements first. It only proposes; the user picks.
 * - `resolve()` is exact: a folded name equal to a book key, name or alias, else to a catalogue
 *   name, id or alias. Two candidates means neither.
 */
final class ExerciseIndex
{
    /** @var array<string, array<string, mixed>> movement by ref ("ue:{id}" or "ex:{catalogue id}") */
    private array $entries = [];

    /** @var array<int, string> book entry id -> ref */
    private array $byBook = [];

    /** @var array<int, string> catalogue id -> ref */
    private array $byCatalogue = [];

    private function __construct(private readonly string $today) {}

    public static function load(string $today): self
    {
        $index = new self($today);
        $index->build();

        return $index;
    }

    private function build(): void
    {
        $catalogue = DB::table('exercises')
            ->get(['id', 'slug', 'name_en', 'name_sr', 'aliases', 'metric', 'pattern', 'category', 'equipment', 'primary_muscles', 'secondary_muscles']);
        $rows = [];
        foreach ($catalogue as $row) {
            $rows[(int) $row->id] = $row;
        }

        $usage = $this->usage();
        $tested = StrengthMax::query()->distinct()->pluck('user_exercise_id')->map(fn ($id) => (int) $id)->flip()->all();

        $book = UserExercise::query()->orderBy('id')->get();
        foreach ($book as $entry) {
            $cat = $entry->exercise_id !== null ? ($rows[(int) $entry->exercise_id] ?? null) : null;
            $ref = $cat !== null && isset($this->byCatalogue[(int) $cat->id]) ? $this->byCatalogue[(int) $cat->id] : 'ue:'.$entry->id;
            $this->byBook[(int) $entry->id] = $ref;
            if (isset($this->entries[$ref])) {
                // a second book entry wrapping the same catalogue row: the same movement
                $e = &$this->entries[$ref];
                $e['ids'][] = (int) $entry->id;
                $e['book_aliases'] = array_values(array_unique([...$e['book_aliases'], ...($entry->aliases ?? [])]));
                $e['aliases'] = array_values(array_unique([...$e['aliases'], ...($entry->aliases ?? [])]));
                $e['keys'][] = (string) $entry->key;
                $this->mergeUsage($e, $usage[(int) $entry->id] ?? null);
                $e['tested'] = $e['tested'] || isset($tested[(int) $entry->id]);
                unset($e);

                continue;
            }
            $catAliases = $cat !== null ? (json_decode((string) $cat->aliases, true) ?: []) : [];
            $own = $entry->aliases ?? [];
            $e = [
                'ref' => $ref,
                'user_exercise_id' => (int) $entry->id,
                'ids' => [(int) $entry->id],
                'exercise_id' => $cat !== null ? (int) $cat->id : null,
                'slug' => $cat?->slug,
                'name' => $cat !== null ? (string) $cat->name_en : (string) $entry->name,
                'name_sr' => $cat?->name_sr,
                'key' => (string) $entry->key,
                'keys' => [(string) $entry->key],
                'book_name' => (string) $entry->name,
                'book_aliases' => array_values($own),
                'aliases' => array_values(array_unique([...$own, ...$catAliases])),
                'metric' => $entry->metric?->value ?? ($cat?->metric ?? 'weight_reps'),
                'pattern' => $entry->pattern ?? $cat?->pattern,
                'category' => $cat?->category,
                'equipment' => $entry->equipment ?? $cat?->equipment,
                'primary' => $entry->primary_muscles ?? ($cat !== null ? (json_decode((string) $cat->primary_muscles, true) ?: []) : []),
                'secondary' => $entry->secondary_muscles ?? ($cat !== null ? (json_decode((string) $cat->secondary_muscles, true) ?: []) : []),
                'in_book' => true,
                'key_lift' => $cat !== null && in_array($cat->slug, Rules::KEY_LIFTS, true),
                'source' => $entry->source?->value,
                'note' => $entry->note,
                'version' => (int) ($entry->version ?? 1),
                'sessions' => 0,
                'recent' => 0,
                'last_date' => null,
                'tested' => isset($tested[(int) $entry->id]),
            ];
            $this->mergeUsage($e, $usage[(int) $entry->id] ?? null);
            $this->entries[$ref] = $e;
            if ($cat !== null) {
                $this->byCatalogue[(int) $cat->id] = $ref;
            }
        }

        foreach ($rows as $id => $cat) {
            if (isset($this->byCatalogue[$id])) {
                continue;
            }
            $ref = 'ex:'.$cat->slug;
            $this->byCatalogue[$id] = $ref;
            $this->entries[$ref] = [
                'ref' => $ref,
                'user_exercise_id' => null,
                'ids' => [],
                'exercise_id' => $id,
                'slug' => $cat->slug,
                'name' => (string) $cat->name_en,
                'name_sr' => $cat->name_sr,
                'key' => null,
                'keys' => [],
                'book_name' => null,
                'book_aliases' => [],
                'aliases' => array_values(json_decode((string) $cat->aliases, true) ?: []),
                'metric' => (string) ($cat->metric ?? 'weight_reps'),
                'pattern' => $cat->pattern,
                'category' => $cat->category,
                'equipment' => $cat->equipment,
                'primary' => json_decode((string) $cat->primary_muscles, true) ?: [],
                'secondary' => json_decode((string) $cat->secondary_muscles, true) ?: [],
                'in_book' => false,
                'key_lift' => in_array($cat->slug, Rules::KEY_LIFTS, true),
                'source' => null,
                'note' => null,
                'version' => null,
                'sessions' => 0,
                'recent' => 0,
                'last_date' => null,
                'tested' => false,
            ];
        }
    }

    /**
     * Sessions, the last date and sessions in the last 90 days per book entry.
     *
     * @return array<int, array{sessions: int, recent: int, last_date: string|null}>
     */
    private function usage(): array
    {
        $since = date('Y-m-d', strtotime($this->today.' -90 days'));
        $rows = StrengthSet::query()
            ->join('strength_sessions as s', function ($join) {
                $join->on('s.id', '=', 'strength_sets.strength_session_id')->on('s.user_id', '=', 'strength_sets.user_id');
            })
            ->whereNotNull('strength_sets.user_exercise_id')
            ->groupBy('strength_sets.user_exercise_id')
            ->selectRaw('strength_sets.user_exercise_id as ue, count(distinct strength_sets.strength_session_id) as sessions, '
                .'max(s.local_date) as last_date, count(distinct case when s.local_date >= ? then strength_sets.strength_session_id end) as recent', [$since])
            ->toBase()->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->ue] = ['sessions' => (int) $row->sessions, 'recent' => (int) $row->recent,
                'last_date' => $row->last_date === null ? null : substr((string) $row->last_date, 0, 10)];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $e */
    private function mergeUsage(array &$e, ?array $usage): void
    {
        if ($usage === null) {
            return;
        }
        $e['sessions'] += $usage['sessions'];
        $e['recent'] += $usage['recent'];
        if ($usage['last_date'] !== null && ($e['last_date'] === null || $usage['last_date'] > $e['last_date'])) {
            $e['last_date'] = $usage['last_date'];
        }
    }

    /* ---- lookups ------------------------------------------------------------------------- */

    /** @return array<string, mixed>|null the movement a book entry belongs to */
    public function forBook(int $userExerciseId): ?array
    {
        $ref = $this->byBook[$userExerciseId] ?? null;

        return $ref === null ? null : $this->entries[$ref];
    }

    /** @return array<string, mixed>|null the movement of a catalogue id (wrapped or not) */
    public function forCatalogueSlug(string $slug): ?array
    {
        $e = $this->entries['ex:'.$slug] ?? null;
        if ($e !== null) {
            return $e;
        }
        foreach ($this->byCatalogue as $ref) {
            if (($this->entries[$ref]['slug'] ?? null) === $slug) {
                return $this->entries[$ref];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function get(string $ref): ?array
    {
        return $this->entries[$ref] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return $this->entries;
    }

    /* ---- exact resolution ---------------------------------------------------------------- */

    /**
     * The one movement a typed name means, exactly: the book first (key, name, alias), then the
     * catalogue (name, id, alias). Never the Serbian gloss, never a partial match.
     *
     * @return array{state: 'resolved'|'ambiguous'|'none', movement: array<string, mixed>|null, candidates: list<array<string, mixed>>}
     */
    public function resolve(string $name): array
    {
        $want = Fold::text($name);
        if ($want === '') {
            return ['state' => 'none', 'movement' => null, 'candidates' => []];
        }
        $book = [];
        $catalogue = [];
        foreach ($this->entries as $ref => $e) {
            if ($e['in_book']) {
                $names = [...$e['keys'], $e['book_name'], ...$e['book_aliases']];
                foreach ($names as $n) {
                    if ($n !== null && Fold::text((string) $n) === $want) {
                        $book[$ref] = $e;
                        break;
                    }
                }
            }
            if ($e['exercise_id'] !== null) {
                $catNames = [$e['name'], (string) $e['slug'], ...array_diff($e['aliases'], $e['book_aliases'])];
                foreach ($catNames as $n) {
                    if (Fold::text((string) $n) === $want) {
                        $catalogue[$ref] = $e;
                        break;
                    }
                }
            }
        }
        foreach ([$book, $catalogue] as $tier) {
            if (count($tier) === 1) {
                return ['state' => 'resolved', 'movement' => array_values($tier)[0], 'candidates' => []];
            }
            if (count($tier) > 1) {
                return ['state' => 'ambiguous', 'movement' => null, 'candidates' => array_values($tier)];
            }
        }

        return ['state' => 'none', 'movement' => null, 'candidates' => []];
    }

    /* ---- search -------------------------------------------------------------------------- */

    /**
     * The autosuggest. Without a query: the user's trained movements, most recent first, then the
     * rest of their book. With one: every movement whose name, Serbian gloss, key or alias matches
     * (equal, starts with, every word starting a word, contains), the user's trained movements
     * first, then by how well it matched, how often and how recently it was trained, then the
     * book, then the name.
     *
     * @return list<array<string, mixed>> movements with `matched` {field, text, tier}
     */
    public function search(?string $query, int $limit): array
    {
        $q = Fold::text($query);
        $hits = [];
        foreach ($this->entries as $e) {
            if ($q === '') {
                if ($e['sessions'] > 0 || $e['in_book']) {
                    $hits[] = $e + ['matched' => null];
                }

                continue;
            }
            $match = $this->match($e, $q);
            if ($match !== null) {
                $hits[] = $e + ['matched' => $match];
            }
        }
        usort($hits, function (array $a, array $b): int {
            return [
                $a['sessions'] > 0 ? 0 : 1,
                $a['matched']['tier'] ?? 0,
                $a['matched'] === null ? $b['last_date'] ?? '' : '',
                -$a['recent'],
                -$a['sessions'],
                $b['last_date'] ?? '',
                $a['in_book'] ? 0 : 1,
                mb_strlen($a['name']),
                $a['name'],
            ] <=> [
                $b['sessions'] > 0 ? 0 : 1,
                $b['matched']['tier'] ?? 0,
                $a['matched'] === null ? $a['last_date'] ?? '' : '',
                -$b['recent'],
                -$b['sessions'],
                $a['last_date'] ?? '',
                $b['in_book'] ? 0 : 1,
                mb_strlen($b['name']),
                $b['name'],
            ];
        });

        return array_slice($hits, 0, $limit);
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array{field: string, text: string, tier: int}|null
     */
    private function match(array $e, string $q): ?array
    {
        $names = [['name', $e['name']]];
        if ($e['name_sr'] !== null) {
            $names[] = ['name_sr', (string) $e['name_sr']];
        }
        foreach ($e['aliases'] as $alias) {
            $names[] = ['alias', (string) $alias];
        }
        foreach ($e['keys'] as $key) {
            $names[] = ['key', $key];
        }
        if ($e['book_name'] !== null && $e['book_name'] !== $e['name']) {
            $names[] = ['alias', (string) $e['book_name']];
        }
        $qWords = explode(' ', $q);
        $best = null;
        foreach ($names as [$field, $text]) {
            $folded = Fold::text($text);
            if ($folded === '') {
                continue;
            }
            $tier = null;
            if ($folded === $q) {
                $tier = 0;
            } elseif (str_starts_with($folded, $q)) {
                $tier = 1;
            } else {
                $words = explode(' ', $folded);
                $all = true;
                foreach ($qWords as $qw) {
                    $hit = false;
                    foreach ($words as $w) {
                        if (str_starts_with($w, $qw)) {
                            $hit = true;
                            break;
                        }
                    }
                    if (! $hit) {
                        $all = false;
                        break;
                    }
                }
                if ($all) {
                    $tier = 2;
                } elseif (str_contains($folded, $q)) {
                    $tier = 3;
                }
            }
            if ($tier !== null && ($best === null || $tier < $best['tier'])) {
                $best = ['field' => $field, 'text' => $text, 'tier' => $tier];
            }
        }

        return $best;
    }

    /**
     * A movement as the API ships it (search results, a session line's header, history).
     *
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    public static function shape(array $e): array
    {
        return [
            'ref' => $e['ref'],
            'user_exercise_id' => $e['user_exercise_id'],
            'exercise_id' => $e['slug'],
            'name' => $e['name'],
            'name_sr' => $e['name_sr'],
            'aliases' => $e['aliases'],
            'metric' => $e['metric'],
            'pattern' => $e['pattern'],
            'equipment' => $e['equipment'],
            'primary_muscles' => array_values($e['primary']),
            'secondary_muscles' => array_values($e['secondary']),
            'in_book' => $e['in_book'],
            'key_lift' => $e['key_lift'],
            'sessions' => $e['sessions'],
            'last_date' => $e['last_date'],
            'has_tested_max' => $e['tested'],
        ];
    }
}
