<?php

declare(strict_types=1);

namespace App\Domain\Ai\Tools;

use App\Domain\Ai\McpRun;
use App\Domain\Ai\ToolError;
use App\Domain\Nutrition\Writes\MealWrites;
use App\Models\AiRunToken;
use App\Models\Meal;

/**
 * Processing a meal, the write: cost the run's one meal through MealWrites::applyParse - the same
 * pantry, portion and source-rank rules as the manual writes. The meal is the token's; the tool
 * takes no meal id, so no argument can reach another meal.
 */
final class CostMealTool extends McpTool
{
    protected string $name = 'cost_meal';

    protected string $title = 'Cost the meal';

    protected string $description = <<<'TXT'
        Write the costing of this run's meal (the one meal_to_cost returned; there is no meal id to pass). Send `items` - one per food in the sentence, each with `line` (the words of the sentence it answers, verbatim), `confidence` (high/medium/low: the weaker of composition and portion) and `assumption` (what you assumed, in the athlete's language with a decimal comma, e.g. "parče ~45 g, nije mereno") - and one of: {food_id, amount, unit} (a food from pantry_search; unit g by default, or a portion unit that food has - kg, ml/l, or e.g. "parče", "kom", "kašika"), {food: <ref>, amount, unit} (a food you define in `foods` of this same call), {recipe_id, servings} (a costed recipe of the athlete's, per serving exact), or {name, kcal, protein_g, carb_g, fat_g, grams?} (an estimate with no food behind it, e.g. a restaurant plate; assumption required; always all three macros - figures the restaurant or delivery app states are kept, the missing ones estimated from the ingredients so P x 4 + UH x 4 + M x 9 is near the kcal, and the assumption says which were stated and which estimated). `foods`: new foods per 100 g {ref, name, kcal, protein_g?, carb_g?, fat_g?, fiber_g?, sugar_g?, saturated_fat_g?, salt_g?, ethanol_g?, brand?, source: label|web|estimate, source_note?, aliases?, portions?: [{unit, grams, source, note?}]} - a nutrient you do not know is left out, never 0; if the athlete's own pantry already has exactly that name it is updated under the source rank instead. `portions`: unit -> grams on an existing food {food_id, unit, grams, source, note?} (on a shared catalogue food this makes the athlete's own copy, which this call's items then use). Never source athlete. Photos (meal_to_cost): the figures of a food_label photo, exactly as printed and converted to per 100 g, are a food with source label (with the brand and product name the label shows); a photo of the dish only sizes the portion - its items are estimates (confidence at most medium, the assumption says what you saw); never a number the photo does not show. Or send only `question` (in the athlete's words and units, e.g. "jedan prst ili dva?") when the meal truly cannot be costed: it waits for them, with no numbers. With items, a question is kept beside the costed meal for the athlete to answer later. Alcohol: ethanol_g on the item (ml x abv/100 x 0,789). Answers the costed meal, what the pantry learned (refused = rows a stronger source kept: report them) and the day.
        TXT;

    public function scopes(): array
    {
        return [AiRunToken::SCOPE_MEAL_PARSE];
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        $num = fn (float $max, string $d) => ['type' => 'number', 'minimum' => 0, 'maximum' => $max, 'description' => $d];
        $source = ['type' => 'string', 'enum' => ['label', 'web', 'estimate'], 'description' => 'label (read off a product declaration: quoted in the sentence, or printed on a food_label photo) > web (a food table or lookup) > estimate (reasoned, or judged from a photo of the dish). Never athlete.'];
        $portion = ['type' => 'object', 'additionalProperties' => false, 'required' => ['unit', 'grams', 'source'], 'properties' => [
            'unit' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'The athlete\'s unit: parče, kom, kašika, šolja, ml (a density per ml)...'],
            'grams' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 5000, 'description' => 'Grams in one unit.'],
            'source' => $source,
            'note' => ['type' => 'string', 'maxLength' => 500],
        ]];

        return [
            'items' => ['type' => 'array', 'maxItems' => 40, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['line', 'confidence'], 'properties' => [
                'line' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'The words of the sentence this item answers, verbatim.'],
                'food_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A food from pantry_search (own or shared).'],
                'food' => ['type' => 'string', 'maxLength' => 64, 'description' => 'The ref of a food defined in foods[] of this call.'],
                'amount' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 100000, 'description' => 'How much, in unit.'],
                'unit' => ['type' => 'string', 'maxLength' => 64, 'description' => 'g (default), kg, ml, l, or a portion unit of that food.'],
                'recipe_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'A costed (loggable) recipe of the athlete\'s.'],
                'servings' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 60, 'description' => 'Recipe servings (default 1).'],
                'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Estimate only: what it was.'],
                'kcal' => $num(20000, 'Estimate only: kcal.'),
                'protein_g' => $num(5000, 'Estimate only; always sent with an estimate (stated, else estimated from the ingredients).'),
                'carb_g' => $num(5000, 'Estimate only; always sent with an estimate (stated, else estimated from the ingredients).'),
                'fat_g' => $num(5000, 'Estimate only; always sent with an estimate (stated, else estimated from the ingredients).'),
                'ethanol_g' => $num(1000, 'Estimate only: grams of alcohol.'),
                'grams' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 100000, 'description' => 'Estimate only: the mass, when known.'],
                'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                'assumption' => ['type' => 'string', 'maxLength' => 500, 'description' => 'What you assumed, in the athlete\'s language, decimal comma.'],
            ]]],
            'foods' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['ref', 'name', 'kcal', 'source'], 'properties' => [
                'ref' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Your name for it in this call (items use it as food).'],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'The food\'s name as the athlete would say it; with the brand for a product.'],
                'brand' => ['type' => 'string', 'maxLength' => 255],
                'kcal' => $num(950, 'kcal per 100 g.'),
                'protein_g' => $num(100, 'per 100 g'), 'carb_g' => $num(100, 'per 100 g'), 'fat_g' => $num(100, 'per 100 g'),
                'saturated_fat_g' => $num(100, 'per 100 g'), 'fiber_g' => $num(100, 'per 100 g'), 'sugar_g' => $num(100, 'per 100 g'),
                'salt_g' => $num(100, 'per 100 g'), 'ethanol_g' => $num(100, 'per 100 g'),
                'source' => $source,
                'source_note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Where the numbers came from, in the athlete\'s language, decimal comma.'],
                'aliases' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 128]],
                'portions' => ['type' => 'array', 'maxItems' => 30, 'items' => $portion],
            ]]],
            'portions' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['food_id', 'unit', 'grams', 'source'], 'properties' => [
                'food_id' => ['type' => 'integer', 'minimum' => 1],
            ] + $portion['properties']]],
            'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => 'What only the athlete can answer, in their units. Alone: the meal waits for them.'],
        ];
    }

    protected function run(McpRun $run, array $args): array
    {
        $meal = $run->mealId() === null ? null : Meal::query()->find($run->mealId());
        if ($meal === null) {
            throw ToolError::of('not_found', 'The meal of this run is gone. Stop and say so.');
        }
        $result = MealWrites::applyParse($this->context($run), $meal, $args);

        return $result->body + ['written' => true];
    }
}
