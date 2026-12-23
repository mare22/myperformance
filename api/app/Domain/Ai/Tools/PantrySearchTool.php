<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Nutrition\Payloads\FoodSearchPayload;
use App\Domain\Nutrition\Payloads\FoodsPayload;
use App\Domain\Nutrition\Support\Pantry;
use App\Models\AiRunToken;
use App\Models\Food;

/**
 * The pantry and the shared catalogue: the autosuggest search (FoodSearchPayload: own foods first,
 * then the catalogue's tiers; it only proposes) beside the exact resolution the writes use
 * (Pantry::byName / readLine: one exact folded name or alias, own foods first, then the curated
 * catalogue; two candidates mean none).
 */
final class PantrySearchTool extends McpTool
{
    protected string $name = 'pantry_search';

    protected string $title = 'Pantry and food catalogue';

    protected string $description = <<<'TXT'
        Find foods and recipes. `exact` is the one food whose name or alias is exactly q (diacritics folded; the athlete's own foods first, then the curated shared catalogue; two candidates = none): only an exact match, or a food you checked by its name, brand and composition, may be written into a meal. `line` (optional, e.g. "2 parčeta hleba" or "200 g jogurta") is read the way the pantry reads a planned meal: the food, the amount, the unit through the food's own portions, the grams and the kcal - or the reason it cannot (no_food, no_unit, no_quantity). `search` is the autosuggest (every word of q in any order, own foods first, then Serbian catalogue rows, regional products, the rest): it only proposes. Each food carries per_100g composition (a null nutrient is not stated, never 0), portions (unit -> grams, with their source), source and rank (athlete > label > web > estimate), own (false = the shared catalogue, read-only) and provenance. `recipes` are the athlete's recipes whose name has every word (per_serving exact; loggable only when every line is costed).
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_CHAT, AiRunToken::SCOPE_OBRADI_MEAL];
    }

    protected function properties(): array
    {
        return [
            'q' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'A food or recipe name, in the athlete\'s words (Serbian or English).'],
            'line' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Optional: one whole line with an amount and unit, read as the pantry reads it.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'How many search rows (default 8).'],
        ];
    }

    protected function required(): array
    {
        return ['q'];
    }

    protected function run(McpRun $run, array $args): array
    {
        $ctx = $this->context($run);
        $pantry = Pantry::load();
        $exact = $pantry->byName((string) $args['q']);
        $line = null;
        if (isset($args['line']) && trim((string) $args['line']) !== '') {
            $line = $pantry->readLine((string) $args['line']);
        }
        $search = FoodSearchPayload::search($ctx, ['q' => (string) $args['q'], 'limit' => (int) ($args['limit'] ?? 8)]);

        return [
            'q' => $args['q'],
            'exact' => $exact === null ? null : (FoodsPayload::rows($ctx, Food::query()->whereKey($exact->getKey())->get())[0] ?? null),
            'line' => $line === null ? null : ['text' => $args['line']] + $line,
            'search' => $search,
            'rules' => [
                'resolution' => 'exact only for writes: a search row is a proposal; two candidates mean neither - ask',
                'source_rank' => 'athlete > label > web > estimate; a weaker source never overwrites a stronger one; never write athlete on the user\'s behalf',
                'composition_vs_portion' => 'composition is per 100 g; a portion is unit -> grams; they are separate facts',
            ],
        ];
    }
}
