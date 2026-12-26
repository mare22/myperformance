<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Nutrition\Payloads\ShoppingPayload;
use App\Domain\Nutrition\Support\Pantry;
use App\Domain\Nutrition\Support\Text;
use App\Domain\Nutrition\Writes\MealWrites;
use App\Domain\Nutrition\Writes\RecipeWrites;
use App\Domain\Training\Payloads\Context;
use App\Models\Food;
use App\Models\FoodFavourite;
use App\Models\FoodPortion;
use App\Models\JournalEntry;
use App\Models\Meal;
use App\Models\MealPlan;
use App\Models\MealPlanCooking;
use App\Models\MealPlanEntry;
use App\Models\MealPlanNote;
use App\Models\MealPlanStaple;
use App\Models\MealPlanWish;
use App\Models\NutritionGoal;
use App\Models\Scopes\UserScope;
use App\Models\ShoppingListItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The food half of the demo season (mp:demo-seed), written through the app's own writers
 * (MealWrites::make, RecipeWrites) so it is what the screens would have stored. Everything is
 * invented: generic foods with typical values per 100 g (no brand, no label of anyone's), recipes
 * made up for the fictional runner of DemoSeason, a believable six weeks of eating.
 *
 * - A pantry of ~60 generic foods with portions (kom, kriška, kašika, šolja...) and mixed sources
 *   (web, label, a few weighed by the athlete), five favourites.
 * - Ten recipes, some with the cooked dish weighed (per 100 g known), some not.
 * - Six weeks of meals in all four slots - single foods, recipe servings, a few quick adds, some
 *   meals without a slot, a beer now and then - with days not logged at all and a few sentences
 *   still waiting to be processed (one today), so every "missing is not zero" state is on screen.
 *   Three celebrations (cake and beer on top of the day) go over the kcal and fat goals, so the
 *   over state (the same hue hatched, never red) is drawn too.
 * - Goals: the user's own base kcal and macro goals in g/kg; three weeks ago a -300 kcal row.
 * - Weekly weigh-ins in the journal with two weeks missing.
 * - This week's and next week's meal plans (staples, cookings with their portions, recipe and
 *   words dishes, eating out), this week's past days logged against the plan (eaten, one swap, one
 *   skipped, one not logged), wishes, a note and this week's shopping list with a few checks.
 *
 * Seeded: the same seed and the same today give the same rows. Its words (foods, portions, recipes,
 * plans, sentences) are in the account's language (DemoText: Serbian, or English from EN); the
 * English sentences are written so the pantry reads them into the same foods and grams.
 */
final class DemoNutrition
{
    /**
     * name => [kcal, protein, carb, fat, fiber, sugar, source, portions [unit => grams], ethanol]
     * Typical values per 100 g from public food tables.
     */
    private const FOODS = [
        'Ovsene pahuljice' => [379, 13.2, 67.7, 6.5, 10.1, 1.0, 'web', ['šolja' => 80, 'kašika' => 10]],
        'Musli' => [370, 9.0, 66.0, 6.0, 7.0, 20.0, 'label', ['šolja' => 60]],
        'Kukuruzne pahuljice' => [357, 7.5, 84.0, 0.4, 3.0, 8.0, 'label', ['šolja' => 30]],
        'Jaje' => [143, 12.6, 0.7, 9.5, 0.0, 0.4, 'web', ['kom' => 55]],
        'Belance' => [52, 10.9, 0.7, 0.2, 0.0, 0.7, 'web', ['kom' => 33]],
        'Mleko' => [59, 3.3, 4.7, 2.8, 0.0, 4.7, 'label', ['šolja' => 250, 'ml' => 1.03]],
        'Grčki jogurt' => [97, 9.0, 4.0, 5.0, 0.0, 4.0, 'label', ['čaša' => 200]],
        'Jogurt' => [61, 3.5, 4.7, 3.2, 0.0, 4.7, 'label', ['čaša' => 180]],
        'Kiselo mleko' => [58, 3.2, 4.4, 3.0, 0.0, 4.4, 'web', ['čaša' => 180]],
        'Sir gauda' => [356, 25.0, 2.2, 27.0, 0.0, 0.5, 'web', ['kriška' => 20]],
        'Mladi sir' => [98, 11.0, 3.4, 4.3, 0.0, 2.7, 'web', ['kašika' => 30]],
        'Feta sir' => [264, 14.0, 4.1, 21.0, 0.0, 4.1, 'web', []],
        'Kisela pavlaka' => [193, 2.6, 3.6, 19.0, 0.0, 3.6, 'web', ['kašika' => 20]],
        'Integralni hleb' => [247, 13.0, 41.0, 3.4, 7.0, 5.0, 'athlete', ['kriška' => 38]],
        'Beli hleb' => [265, 9.0, 49.0, 3.2, 2.7, 5.0, 'web', ['kriška' => 35]],
        'Tortilja' => [310, 8.0, 52.0, 8.0, 3.0, 3.0, 'label', ['kom' => 60]],
        'Pirinač' => [360, 7.0, 79.0, 0.6, 1.3, 0.1, 'web', ['šolja' => 185]],
        'Testenina' => [371, 13.0, 75.0, 1.5, 3.2, 2.7, 'label', []],
        'Krompir' => [77, 2.0, 17.0, 0.1, 2.2, 0.8, 'web', ['kom' => 150]],
        'Batat' => [86, 1.6, 20.0, 0.1, 3.0, 4.2, 'web', ['kom' => 200]],
        'Pileći file' => [120, 23.0, 0.0, 2.6, 0.0, 0.0, 'web', []],
        'Ćureća prsa' => [110, 23.0, 0.0, 1.5, 0.0, 0.0, 'web', []],
        'Junetina, mlevena' => [176, 20.0, 0.0, 10.0, 0.0, 0.0, 'label', []],
        'Svinjski file' => [143, 21.0, 0.0, 6.0, 0.0, 0.0, 'web', []],
        'Losos' => [208, 20.0, 0.0, 13.0, 0.0, 0.0, 'web', ['komad' => 150]],
        'Tunjevina u sopstvenom soku' => [116, 26.0, 0.0, 1.0, 0.0, 0.0, 'label', ['konzerva' => 160]],
        'Pasulj, kuvan' => [127, 8.7, 22.8, 0.5, 6.4, 0.3, 'web', []],
        'Sočivo, kuvano' => [116, 9.0, 20.0, 0.4, 7.9, 1.8, 'web', []],
        'Leblebije, kuvane' => [164, 8.9, 27.4, 2.6, 7.6, 4.8, 'web', []],
        'Banana' => [89, 1.1, 22.8, 0.3, 2.6, 12.2, 'web', ['kom' => 120]],
        'Jabuka' => [52, 0.3, 13.8, 0.2, 2.4, 10.4, 'web', ['kom' => 180]],
        'Pomorandža' => [47, 0.9, 11.8, 0.1, 2.4, 9.4, 'web', ['kom' => 200]],
        'Borovnice' => [57, 0.7, 14.5, 0.3, 2.4, 10.0, 'web', ['šolja' => 150]],
        'Grožđe' => [69, 0.7, 18.1, 0.2, 0.9, 15.5, 'web', []],
        'Paradajz' => [18, 0.9, 3.9, 0.2, 1.2, 2.6, 'web', ['kom' => 120]],
        'Krastavac' => [15, 0.7, 3.6, 0.1, 0.5, 1.7, 'web', ['kom' => 200]],
        'Paprika' => [31, 1.0, 6.0, 0.3, 2.1, 4.2, 'web', ['kom' => 150]],
        'Brokoli' => [34, 2.8, 7.0, 0.4, 2.6, 1.7, 'web', []],
        'Spanać' => [23, 2.9, 3.6, 0.4, 2.2, 0.4, 'web', []],
        'Šargarepa' => [41, 0.9, 9.6, 0.2, 2.8, 4.7, 'web', ['kom' => 70]],
        'Crni luk' => [40, 1.1, 9.3, 0.1, 1.7, 4.2, 'web', ['glavica' => 110]],
        'Beli luk' => [149, 6.4, 33.1, 0.5, 2.1, 1.0, 'web', ['čen' => 5]],
        'Tikvica' => [17, 1.2, 3.1, 0.3, 1.0, 2.5, 'web', ['kom' => 250]],
        'Zelena salata' => [15, 1.4, 2.9, 0.2, 1.3, 0.8, 'web', []],
        'Maslinovo ulje' => [884, 0.0, 0.0, 100.0, 0.0, 0.0, 'label', ['kašika' => 10, 'ml' => 0.91]],
        'Puter' => [717, 0.9, 0.1, 81.0, 0.0, 0.1, 'label', ['kašika' => 14]],
        'Kikiriki puter' => [588, 25.0, 20.0, 50.0, 6.0, 9.0, 'label', ['kašika' => 16]],
        'Bademi' => [579, 21.0, 21.6, 49.9, 12.5, 4.4, 'web', ['šaka' => 30]],
        'Orasi' => [654, 15.2, 13.7, 65.2, 6.7, 2.6, 'web', ['šaka' => 30]],
        'Med' => [304, 0.3, 82.4, 0.0, 0.2, 82.1, 'web', ['kašičica' => 7]],
        'Džem' => [250, 0.4, 62.0, 0.1, 1.0, 48.0, 'label', ['kašičica' => 10]],
        'Crna čokolada' => [598, 7.8, 45.9, 42.6, 10.9, 24.0, 'label', ['kockica' => 5]],
        'Protein u prahu' => [380, 80.0, 8.0, 5.0, 0.0, 5.0, 'label', ['merica' => 30]],
        'Humus' => [166, 7.9, 14.3, 9.6, 6.0, 0.3, 'label', ['kašika' => 15]],
        'Ajvar' => [85, 1.5, 8.0, 5.0, 2.5, 6.0, 'label', ['kašika' => 20]],
        'Pileća šunka' => [105, 17.0, 2.0, 3.0, 0.0, 1.0, 'label', ['kriška' => 15]],
        'Pršuta' => [250, 26.0, 0.0, 16.0, 0.0, 0.0, 'web', ['kriška' => 10]],
        'Kečap' => [101, 1.0, 25.0, 0.1, 0.3, 22.0, 'label', ['kašika' => 15]],
        'Sok od pomorandže' => [45, 0.7, 10.4, 0.2, 0.2, 8.4, 'label', ['čaša' => 250, 'ml' => 1.04]],
        'Pivo, svetlo' => [43, 0.5, 3.6, 0.0, 0.0, 0.0, 'web', ['flaša' => 500, 'ml' => 1.01], 3.9],
        'Crno vino' => [85, 0.1, 2.6, 0.0, 0.0, 0.6, 'web', ['čaša' => 150, 'ml' => 0.99], 10.6],
    ];

    /** name => [servings, cooked_g|null, [[food, grams]...]] (invented) */
    private const RECIPES = [
        'Piletina sa pirinčem i povrćem' => [4, 1600, [['Pileći file', 600], ['Pirinač', 300], ['Brokoli', 300], ['Šargarepa', 150], ['Maslinovo ulje', 20]]],
        'Pasulj čorba' => [6, 2400, [['Pasulj, kuvan', 1100], ['Crni luk', 150], ['Šargarepa', 150], ['Paprika', 150], ['Paradajz', 200], ['Maslinovo ulje', 30]]],
        'Bolonjeze' => [4, null, [['Junetina, mlevena', 500], ['Testenina', 400], ['Paradajz', 400], ['Crni luk', 110], ['Maslinovo ulje', 20]]],
        'Ovsena kaša sa voćem' => [2, null, [['Ovsene pahuljice', 120], ['Mleko', 500], ['Banana', 120], ['Borovnice', 100], ['Med', 14]]],
        'Salata sa tunjevinom' => [2, null, [['Tunjevina u sopstvenom soku', 320], ['Krompir', 300], ['Paradajz', 240], ['Krastavac', 200], ['Maslinovo ulje', 20]]],
        'Varivo od sočiva' => [5, 2000, [['Sočivo, kuvano', 900], ['Šargarepa', 140], ['Crni luk', 110], ['Krompir', 300], ['Maslinovo ulje', 20]]],
        'Losos sa batatom' => [2, 900, [['Losos', 300], ['Batat', 400], ['Brokoli', 200], ['Maslinovo ulje', 10]]],
        'Tortilja sa ćuretinom' => [3, null, [['Ćureća prsa', 360], ['Tortilja', 180], ['Paprika', 150], ['Zelena salata', 60], ['Grčki jogurt', 150]]],
        'Leblebije sa spanaćem' => [4, 1500, [['Leblebije, kuvane', 800], ['Spanać', 300], ['Paradajz', 240], ['Crni luk', 110], ['Maslinovo ulje', 20]]],
        'Proteinske palačinke' => [2, null, [['Ovsene pahuljice', 80], ['Jaje', 165], ['Belance', 100], ['Banana', 120], ['Protein u prahu', 30]]],
    ];

    private const FAVOURITES = ['Ovsene pahuljice', 'Grčki jogurt', 'Banana', 'Bademi', 'Integralni hleb'];

    /** [food, amount, unit] lines a slot is made of (picked by the seeded generator) */
    private const BREAKFASTS = [
        [['Ovsene pahuljice', 80, 'g'], ['Mleko', 250, 'ml'], ['Banana', 1, 'kom']],
        [['Jaje', 3, 'kom'], ['Integralni hleb', 2, 'kriška'], ['Paradajz', 1, 'kom']],
        [['Grčki jogurt', 1, 'čaša'], ['Musli', 50, 'g'], ['Borovnice', 80, 'g']],
        [['Integralni hleb', 2, 'kriška'], ['Kikiriki puter', 1, 'kašika'], ['Banana', 1, 'kom']],
        [['Jaje', 2, 'kom'], ['Sir gauda', 2, 'kriška'], ['Beli hleb', 1, 'kriška']],
    ];

    private const SNACKS = [
        [['Jabuka', 1, 'kom'], ['Bademi', 1, 'šaka']],
        [['Banana', 1, 'kom']],
        [['Jogurt', 1, 'čaša'], ['Orasi', 20, 'g']],
        [['Crna čokolada', 4, 'kockica']],
        [['Humus', 3, 'kašika'], ['Šargarepa', 2, 'kom']],
    ];

    private const PLATES = [
        [['Pileći file', 180, 'g'], ['Krompir', 250, 'g'], ['Zelena salata', 100, 'g'], ['Maslinovo ulje', 1, 'kašika']],
        [['Svinjski file', 160, 'g'], ['Pirinač', 80, 'g'], ['Paprika', 1, 'kom']],
        [['Losos', 1, 'komad'], ['Batat', 1, 'kom'], ['Brokoli', 150, 'g']],
        [['Ćureća prsa', 150, 'g'], ['Testenina', 90, 'g'], ['Paradajz', 2, 'kom']],
        [['Tortilja', 2, 'kom'], ['Pileća šunka', 4, 'kriška'], ['Sir gauda', 2, 'kriška'], ['Ajvar', 2, 'kašika']],
    ];

    /**
     * The food half's words in English (DemoText). The sentences the pantry reads (staples, the
     * snack, a wish) name the English foods and units exactly: "1 banana" is a count of the food's
     * one portion, as "1 kom banana" is.
     */
    private const EN = [
        // foods
        'Ovsene pahuljice' => 'Porridge oats',
        'Musli' => 'Muesli',
        'Kukuruzne pahuljice' => 'Cornflakes',
        'Jaje' => 'Eggs',
        'Belance' => 'Egg white',
        'Mleko' => 'Milk',
        'Grčki jogurt' => 'Greek yoghurt',
        'Jogurt' => 'Yoghurt',
        'Kiselo mleko' => 'Soured milk',
        'Sir gauda' => 'Gouda',
        'Mladi sir' => 'Cottage cheese',
        'Feta sir' => 'Feta',
        'Kisela pavlaka' => 'Soured cream',
        'Integralni hleb' => 'Wholemeal bread',
        'Beli hleb' => 'White bread',
        'Tortilja' => 'Tortilla wrap',
        'Pirinač' => 'Rice',
        'Testenina' => 'Pasta',
        'Krompir' => 'Potatoes',
        'Batat' => 'Sweet potato',
        'Pileći file' => 'Chicken breast',
        'Ćureća prsa' => 'Turkey breast',
        'Junetina, mlevena' => 'Beef mince',
        'Svinjski file' => 'Pork tenderloin',
        'Losos' => 'Salmon',
        'Tunjevina u sopstvenom soku' => 'Tuna in spring water',
        'Pasulj, kuvan' => 'White beans, cooked',
        'Sočivo, kuvano' => 'Lentils, cooked',
        'Leblebije, kuvane' => 'Chickpeas, cooked',
        'Banana' => 'Banana',
        'Jabuka' => 'Apple',
        'Pomorandža' => 'Orange',
        'Borovnice' => 'Blueberries',
        'Grožđe' => 'Grapes',
        'Paradajz' => 'Tomato',
        'Krastavac' => 'Cucumber',
        'Paprika' => 'Red pepper',
        'Brokoli' => 'Broccoli',
        'Spanać' => 'Spinach',
        'Šargarepa' => 'Carrot',
        'Crni luk' => 'Onion',
        'Beli luk' => 'Garlic',
        'Tikvica' => 'Courgette',
        'Zelena salata' => 'Lettuce',
        'Maslinovo ulje' => 'Olive oil',
        'Puter' => 'Butter',
        'Kikiriki puter' => 'Peanut butter',
        'Bademi' => 'Almonds',
        'Orasi' => 'Walnuts',
        'Med' => 'Honey',
        'Džem' => 'Jam',
        'Crna čokolada' => 'Dark chocolate',
        'Protein u prahu' => 'Protein powder',
        'Humus' => 'Hummus',
        'Ajvar' => 'Ajvar',
        'Pileća šunka' => 'Chicken ham',
        'Pršuta' => 'Prosciutto',
        'Kečap' => 'Ketchup',
        'Sok od pomorandže' => 'Orange juice',
        'Pivo, svetlo' => 'Lager',
        'Crno vino' => 'Red wine',
        // portions
        'kom' => 'pc',
        'kriška' => 'slice',
        'kašika' => 'tbsp',
        'kašičica' => 'tsp',
        'šolja' => 'cup',
        'čaša' => 'glass',
        'šaka' => 'handful',
        'čen' => 'clove',
        'glavica' => 'whole',
        'komad' => 'fillet',
        'konzerva' => 'tin',
        'kockica' => 'square',
        'merica' => 'scoop',
        'flaša' => 'bottle',
        'pak.' => 'pack',
        // recipes
        'Piletina sa pirinčem i povrćem' => 'Chicken with rice and vegetables',
        'Pasulj čorba' => 'Bean soup',
        'Bolonjeze' => 'Bolognese',
        'Ovsena kaša sa voćem' => 'Porridge with fruit',
        'Salata sa tunjevinom' => 'Tuna salad',
        'Varivo od sočiva' => 'Lentil stew',
        'Losos sa batatom' => 'Salmon with sweet potato',
        'Tortilja sa ćuretinom' => 'Turkey wraps',
        'Leblebije sa spanaćem' => 'Chickpeas with spinach',
        'Proteinske palačinke' => 'Protein pancakes',
        // goals, weigh-ins, the plans
        'Blagi deficit do proleća.' => 'A gentle deficit until spring.',
        'Merenje' => 'Weigh-in',
        'Ova nedelja' => 'This week',
        'Sledeća nedelja' => 'Next week',
        'Dva kuvanja, doručci po šemi, u subotu napolju.' => 'Two batch cooks, breakfasts on rotation, out on Saturday.',
        'Čorba i bolonjeze, laka nedelja pred trku.' => 'Soup and bolognese, an easy week before the race.',
        'kancelarija ceo dan' => 'in the office all day',
        'dug trening ujutru' => 'long session in the morning',
        'Kuvanje nedeljom i sredom; porcije u frižideru najviše tri dana.' => 'Cook on Sundays and Wednesdays; portions keep in the fridge for three days at most.',
        'Doručak A' => 'Breakfast A',
        'Doručak B' => 'Breakfast B',
        '80 g ovsene pahuljice, 250 ml mleko, 1 kom banana' => '80 g porridge oats, 250 ml milk, 1 banana',
        '3 kom jaje, 2 kriška integralni hleb, 1 kom paradajz' => '3 eggs, 2 slice wholemeal bread, 1 tomato',
        '1 kom jabuka, 1 šaka bademi' => '1 apple, 1 handful almonds',
        'Večera napolju' => 'Dinner out',
        // the diary
        'pica sa prijateljima i dva piva' => 'pizza with friends and two beers',
        'kafa sa mlekom i dva keksa' => 'coffee with milk and two biscuits',
        'Kafa sa mlekom' => 'Coffee with milk',
        'gulaš iz menze i hleb' => 'canteen goulash and bread',
        'Kolač' => 'Cake',
        'sendvič sa pršutom i sirom, pola' => 'half a prosciutto and cheese sandwich',
        'Torta i grickalice na slavlju' => 'Cake and nibbles at a party',
        // wishes, the note, shopping
        '150 g losos, 1 kom batat' => '150 g salmon, 1 sweet potato',
        'musaka' => 'moussaka',
        'U sredu poslovni ručak, ne treba porcija.' => 'Business lunch on Wednesday, no portion needed.',
        'Kafa' => 'Coffee',
        'Kese za zamrzivač' => 'Freezer bags',
    ];

    private Randomizer $rng;

    private DemoText $text;

    /** @var array<string, Food> by the Serbian name of FOODS */
    private array $foods = [];

    /** @var array<string, int> recipe name => id */
    private array $recipes = [];

    private Pantry $pantry;

    private Context $ctx;

    /** @var array<string, int> */
    private array $counts = ['foods' => 0, 'portions' => 0, 'recipes' => 0, 'meals' => 0, 'pending' => 0, 'quick' => 0,
        'unlogged_days' => 0, 'feast_days' => 0, 'weights' => 0, 'plan_entries' => 0, 'cookings' => 0, 'wishes' => 0, 'shopping_items' => 0];

    public function __construct(int $seed, private readonly CarbonImmutable $today)
    {
        $this->rng = new Randomizer(new Mt19937($seed + 11));
    }

    /** @return array<string, int> */
    public function seed(User $user): array
    {
        $this->ctx = new Context($user, $this->today->format('Y-m-d'), 'monday', $user->timezone ?: 'Europe/Belgrade');
        $this->text = new DemoText($user->locale, self::EN);

        return UserScope::actingAs($user, fn () => DB::transaction(function () {
            $this->pantry();
            $this->recipes();
            $this->goals();
            $this->weights();
            [$thisWeek, $nextWeek] = $this->plans();
            $this->diary($thisWeek);
            $this->wishesAndNotes();
            $this->shopping($thisWeek);

            return $this->counts;
        }));
    }

    // ------------------------------------------------------------------------------ the pantry

    private function pantry(): void
    {
        foreach (self::FOODS as $name => $row) {
            [$kcal, $p, $c, $f, $fiber, $sugar, $source, $portions] = $row;
            $food = Food::query()->create([
                'key' => Text::slug($this->t($name)), 'name' => $this->t($name), 'kcal' => $kcal, 'protein_g' => $p, 'carb_g' => $c, 'fat_g' => $f,
                'fiber_g' => $fiber, 'sugar_g' => $sugar, 'ethanol_g' => $row[8] ?? null, 'source' => $source, 'aliases' => [],
            ]);
            $this->foods[$name] = $food;
            $this->counts['foods']++;
            foreach ($portions as $unit => $grams) {
                FoodPortion::query()->create(['food_id' => $food->getKey(), 'unit' => $this->unit($unit), 'grams' => $grams,
                    'source' => in_array($unit, ['kriška', 'kom'], true) && $source === 'athlete' ? 'athlete' : 'estimate']);
                $this->counts['portions']++;
            }
        }
        foreach (self::FAVOURITES as $name) {
            FoodFavourite::query()->create(['food_id' => $this->foods[$name]->getKey()]);
        }
        $this->pantry = Pantry::load();
    }

    private function recipes(): void
    {
        foreach (self::RECIPES as $name => [$servings, $cooked, $items]) {
            $body = ['name' => $this->t($name), 'servings' => $servings, 'cooked_g' => $cooked,
                'items' => array_map(fn ($i) => ['food_id' => $this->foods[$i[0]]->getKey(), 'grams' => $i[1]], $items)];
            $result = RecipeWrites::create($this->ctx, $body);
            $this->recipes[$name] = (int) $result->body['recipe']['id'];
            $this->counts['recipes']++;
        }
    }

    private function goals(): void
    {
        $start = $this->today->subDays(55)->format('Y-m-d');
        NutritionGoal::query()->create(['valid_from' => $start, 'base_kcal' => 2500, 'activity_factor' => 1.4, 'adjustment_kcal' => 0,
            'macro_mode' => 'g_per_kg', 'protein_g_per_kg' => 1.8, 'fat_g_per_kg' => 1.0, 'training_credit' => 'same_day',
            'training_credit_pct' => 1.0, 'net_of_resting' => true]);
        NutritionGoal::query()->create(['valid_from' => $this->today->subDays(20)->format('Y-m-d'), 'base_kcal' => 2500, 'activity_factor' => 1.4,
            'adjustment_kcal' => -300, 'macro_mode' => 'g_per_kg', 'protein_g_per_kg' => 2.0, 'fat_g_per_kg' => 1.0,
            'training_credit' => 'same_day', 'training_credit_pct' => 1.0, 'net_of_resting' => true,
            'held_until' => $this->today->addDays(60)->format('Y-m-d'), 'note' => $this->t('Blagi deficit do proleća.')]);
    }

    /** Weekly weigh-ins over eight weeks, two weeks without one. */
    private function weights(): void
    {
        $kg = 73.6;
        for ($w = 8; $w >= 0; $w--) {
            $kg -= $this->rng->getFloat(0.0, 0.35);
            if ($w === 5 || $w === 2) {
                continue;
            }
            $day = $this->today->subDays($w * 7 + $this->rng->getInt(0, 2));
            if ($day > $this->today) {
                continue;
            }
            JournalEntry::query()->create(['local_date' => $day->format('Y-m-d'), 'type' => 'weight', 'label' => $this->t('Merenje'), 'value' => round($kg, 1)]);
            $this->counts['weights']++;
        }
    }

    // ------------------------------------------------------------------------------ the plans

    /** @return array{0: MealPlan, 1: MealPlan} */
    private function plans(): array
    {
        $monday = $this->today->startOfWeek(CarbonImmutable::MONDAY);
        $out = [];
        foreach ([0, 7] as $offset) {
            $start = $monday->addDays($offset);
            $plan = MealPlan::query()->create([
                'week_start' => $start->format('Y-m-d'), 'week_end' => $start->addDays(6)->format('Y-m-d'),
                'title' => $this->t($offset === 0 ? 'Ova nedelja' : 'Sledeća nedelja'),
                'lede' => $this->t($offset === 0 ? 'Dva kuvanja, doručci po šemi, u subotu napolju.' : 'Čorba i bolonjeze, laka nedelja pred trku.'),
                'status' => 'active',
                'days' => [$start->addDays(2)->format('Y-m-d') => $this->t('kancelarija ceo dan'), $start->addDays(5)->format('Y-m-d') => $this->t('dug trening ujutru')],
                'sections' => [['title' => null, 'md' => $this->t('Kuvanje nedeljom i sredom; porcije u frižideru najviše tri dana.')]],
            ]);
            $staples = [
                'A' => MealPlanStaple::query()->create(['meal_plan_id' => $plan->getKey(), 'key' => 'A', 'name' => $this->t('Doručak A'),
                    'sentence' => $this->t('80 g ovsene pahuljice, 250 ml mleko, 1 kom banana'), 'kcal' => 520, 'position' => 0]),
                'B' => MealPlanStaple::query()->create(['meal_plan_id' => $plan->getKey(), 'key' => 'B', 'name' => $this->t('Doručak B'),
                    'sentence' => $this->t('3 kom jaje, 2 kriška integralni hleb, 1 kom paradajz'), 'kcal' => 460, 'position' => 1]),
            ];
            [$first, $second] = $offset === 0 ? ['Piletina sa pirinčem i povrćem', 'Varivo od sočiva'] : ['Pasulj čorba', 'Bolonjeze'];
            $cookA = $this->cooking($plan, 'k1', $first, $start, $offset === 0 ? 4 : 6, 3, 0);
            $cookB = $this->cooking($plan, 'k2', $second, $start->addDays(3), $offset === 0 ? 5 : 4, 3, 1);

            for ($d = 0; $d < 7; $d++) {
                $date = $start->addDays($d)->format('Y-m-d');
                $staple = $staples[$d % 2 === 0 ? 'A' : 'B'];
                $this->entry($plan, $date, 'breakfast', ['title' => $staple->name, 'source_kind' => 'staple', 'source_key' => $staple->key,
                    'meal_plan_staple_id' => $staple->getKey()]);
                $cook = $d < 3 ? $cookA : $cookB;
                if ($d !== 5) {
                    $this->entry($plan, $date, 'lunch', ['title' => $cook->name, 'source_kind' => 'cook', 'source_key' => $cook->key,
                        'meal_plan_cooking_id' => $cook->getKey(), 'frozen' => $d === 6 && $offset === 7]);
                }
                $snack = $this->t('1 kom jabuka, 1 šaka bademi');
                $this->entry($plan, $date, 'snack', ['title' => $snack, 'source_kind' => 'free', 'sentence' => $snack]);
                match ($d) {
                    1 => $this->entry($plan, $date, 'dinner', ['title' => $this->t('Losos sa batatom'), 'source_kind' => 'recipe', 'source_key' => Text::slug($this->t('Losos sa batatom')),
                        'recipe_id' => $this->recipes['Losos sa batatom']]),
                    3 => $this->entry($plan, $date, 'dinner', ['title' => $cookA->name, 'source_kind' => 'cook', 'source_key' => $cookA->key,
                        'meal_plan_cooking_id' => $cookA->getKey()]),
                    5 => $this->entry($plan, $date, 'dinner', ['title' => $this->t('Večera napolju'), 'source_kind' => 'out', 'kcal_min' => 800, 'kcal_max' => 1100, 'drinks' => 2]),
                    default => $this->entry($plan, $date, 'dinner', ['title' => $this->t('Tortilja sa ćuretinom'), 'source_kind' => 'recipe', 'source_key' => Text::slug($this->t('Tortilja sa ćuretinom')),
                        'recipe_id' => $this->recipes['Tortilja sa ćuretinom']]),
                };
            }
            $out[] = $plan;
        }

        return [$out[0], $out[1]];
    }

    private function cooking(MealPlan $plan, string $key, string $recipe, CarbonImmutable $date, int $servings, int $fridge, int $position): MealPlanCooking
    {
        $this->counts['cookings']++;

        return MealPlanCooking::query()->create(['meal_plan_id' => $plan->getKey(), 'key' => $key, 'name' => $this->t($recipe),
            'local_date' => $date->format('Y-m-d'), 'servings' => $servings, 'fridge_days' => $fridge,
            'recipe_id' => $this->recipes[$recipe], 'recipe_key' => Text::slug($this->t($recipe)), 'position' => $position]);
    }

    /** @param array<string, mixed> $attributes */
    private function entry(MealPlan $plan, string $date, string $slot, array $attributes): MealPlanEntry
    {
        $this->counts['plan_entries']++;

        return MealPlanEntry::query()->create($attributes + [
            'meal_plan_id' => $plan->getKey(), 'entry_key' => MealPlanEntry::keyFor($date, $slot, 1), 'local_date' => $date,
            'slot' => $slot, 'n' => 1, 'servings' => 1,
        ]);
    }

    // ------------------------------------------------------------------------------ the diary

    private function diary(MealPlan $thisWeek): void
    {
        $monday = $thisWeek->week_start->format('Y-m-d');
        $today = $this->today->format('Y-m-d');
        $start = $this->today->subDays(41);
        // days over the goal (a celebration on top of the day), never in this week
        $feasts = array_fill_keys(array_map(fn (int $n) => $this->today->subDays($n)->format('Y-m-d'), [8, 13, 23]), true);
        // days with nothing logged at all (missing, not zero), never in this week
        $unlogged = [];
        while (count($unlogged) < 5) {
            $date = $start->addDays($this->rng->getInt(0, 34))->format('Y-m-d');
            if (! isset($feasts[$date])) {
                $unlogged[$date] = true;
            }
        }
        $pendingDays = [$this->today->subDays(9)->format('Y-m-d') => 'lunch', $this->today->subDays(16)->format('Y-m-d') => 'dinner'];

        for ($day = $start; $day->format('Y-m-d') < $monday; $day = $day->addDay()) {
            $date = $day->format('Y-m-d');
            if (isset($unlogged[$date])) {
                $this->counts['unlogged_days']++;

                continue;
            }
            $this->freeDay($date, $pendingDays[$date] ?? null, isset($feasts[$date]));
            if (isset($feasts[$date])) {
                $this->feast($date);
            }
        }

        // this week: the past days eaten against the plan, with one swap, one skip, one not logged
        $entries = $thisWeek->entries()->get()->groupBy(fn (MealPlanEntry $e) => $e->local_date->format('Y-m-d'));
        $past = 0;
        foreach ($entries as $date => $rows) {
            if ($date > $today) {
                continue;
            }
            foreach ($rows as $e) {
                $slot = $e->slot->value;
                if ($date === $today && $slot !== 'breakfast') {
                    continue; // today: breakfast so far
                }
                $kind = $e->source_kind->value;
                if ($date !== $today && $past === 1 && $slot === 'snack') {
                    $e->update(['skipped_at' => CarbonImmutable::parse($date.' 16:00', $this->ctx->timezone)]);

                    continue;
                }
                if ($date !== $today && $past === 0 && $slot === 'snack') {
                    continue; // not logged: unlogged, never "missed"
                }
                if ($kind === 'out') {
                    $this->sentence($date, $slot, '20:30', $this->t('pica sa prijateljima i dva piva'));

                    continue;
                }
                if ($date !== $today && $past === 1 && $slot === 'dinner') {
                    $meal = $this->foods($date, $slot, '20:00', self::PLATES[0]);
                    $meal?->update(['meal_plan_entry_id' => $e->getKey(), 'plan_match' => false]); // a swap

                    continue;
                }
                $meal = match ($kind) {
                    'cook' => $this->recipe($date, $slot, $slot === 'lunch' ? '13:30' : '20:00', (int) $e->cooking->recipe_id, 1.0),
                    'recipe' => $this->recipe($date, $slot, '20:00', (int) $e->recipe_id, 1.0),
                    'staple' => $this->sentenceFoods($date, $slot, '07:45', (string) $e->staple->sentence),
                    'free' => $this->sentenceFoods($date, $slot, '16:30', (string) $e->sentence),
                    default => null,
                };
                $meal?->update(['meal_plan_entry_id' => $e->getKey(), 'plan_match' => true]);
            }
            $past++;
        }
        // today: one sentence waiting to be processed beside an apple (the slot is a floor: "≥"), and a
        // coffee as a quick add
        $this->foods($today, 'snack', '10:30', [['Jabuka', 150, 'g']]);
        $this->sentence($today, 'snack', '10:30', $this->t('kafa sa mlekom i dva keksa'));
        $this->quick($today, null, '11:00', 60, 3.0, 5.0, 3.0, $this->t('Kafa sa mlekom'));
    }

    /**
     * A day off the plan: breakfast, lunch, a snack, dinner, now and then a beer or a quick add. A
     * celebration day's snack is a food (a quick add without macros would make its macros unknown).
     */
    private function freeDay(string $date, ?string $pendingSlot, bool $feast = false): void
    {
        $this->foods($date, 'breakfast', sprintf('07:%02d', $this->rng->getInt(10, 55)), self::BREAKFASTS[$this->rng->getInt(0, 4)]);
        if ($pendingSlot === 'lunch') {
            $this->sentence($date, 'lunch', '13:15', $this->t('gulaš iz menze i hleb'));
            $this->foods($date, 'lunch', '13:15', [['Zelena salata', 100, 'g'], ['Paradajz', 120, 'g']]);
        } elseif ($this->rng->getInt(0, 2) === 0) {
            $this->foods($date, 'lunch', '13:20', self::PLATES[$this->rng->getInt(0, 4)]);
        } else {
            $names = array_keys(self::RECIPES);
            $this->recipe($date, 'lunch', '13:40', $this->recipes[$names[$this->rng->getInt(0, 8)]], $this->rng->getInt(0, 3) === 0 ? 1.5 : 1.0);
        }
        if ($this->rng->getInt(0, 3) > 0 || $feast) {
            $this->foods($date, $this->rng->getInt(0, 9) === 0 ? null : 'snack', '16:40', self::SNACKS[$this->rng->getInt(0, 4)]);
        } else {
            $this->quick($date, 'snack', '16:40', $this->rng->getInt(2, 5) * 100, null, null, null, $this->t('Kolač'));
        }
        if ($pendingSlot === 'dinner') {
            $this->sentence($date, 'dinner', '20:10', $this->t('sendvič sa pršutom i sirom, pola'));
        } else {
            $this->foods($date, 'dinner', sprintf('20:%02d', $this->rng->getInt(0, 50)), self::PLATES[$this->rng->getInt(0, 4)]);
        }
        if ($this->rng->getInt(0, 8) === 0) {
            $this->foods($date, 'dinner', '21:30', [['Pivo, svetlo', 1, 'flaša']]);
        }
    }

    /** A celebration on top of the day: cake and three beers, over the kcal and the fat goal. */
    private function feast(string $date): void
    {
        $this->quick($date, 'dinner', '21:00', 1450, 22.0, 150.0, 85.0, $this->t('Torta i grickalice na slavlju'));
        $this->foods($date, 'dinner', '21:40', [['Pivo, svetlo', 3, 'flaša']]);
        $this->counts['feast_days']++;
    }

    /**
     * One manual meal per food line, as the add flow logs them.
     *
     * @param  list<array{0: string, 1: int|float, 2: string}>  $lines  [name in FOODS, amount, unit in FOODS]
     */
    private function foods(string $date, ?string $slot, string $time, array $lines): ?Meal
    {
        return $this->logFoods($date, $slot, $time,
            array_map(fn (array $line) => [(int) $this->foods[$line[0]]->getKey(), $line[1], $this->unit($line[2])], $lines));
    }

    /** @param  list<array{0: int, 1: int|float, 2: string}>  $items  [food id, amount, unit as stored] */
    private function logFoods(string $date, ?string $slot, string $time, array $items): ?Meal
    {
        $first = null;
        foreach ($items as [$foodId, $amount, $unit]) {
            $meal = MealWrites::make(['local_date' => $date, 'slot' => $slot, 'time' => $time],
                ['kind' => 'food', 'food_id' => $foodId, 'amount' => $amount, 'unit' => $unit]);
            $first ??= $meal;
            $this->counts['meals']++;
        }

        return $first;
    }

    /** A staple's or a dish's sentence logged as the foods it names (the pantry reads it). */
    private function sentenceFoods(string $date, string $slot, string $time, string $sentence): ?Meal
    {
        $read = $this->pantry->readSentence($sentence);
        if ($read['unresolved'] !== []) {
            return $this->sentence($date, $slot, $time, $sentence);
        }
        $items = array_map(fn (array $item) => [(int) $item['food_id'], $item['qty'], $item['unit']], $read['items']);

        return $this->logFoods($date, $slot, $time, $items);
    }

    private function recipe(string $date, ?string $slot, string $time, int $recipeId, float $servings): Meal
    {
        $this->counts['meals']++;

        return MealWrites::make(['local_date' => $date, 'slot' => $slot, 'time' => $time],
            ['kind' => 'recipe', 'recipe_id' => $recipeId, 'servings' => $servings]);
    }

    private function sentence(string $date, ?string $slot, string $time, string $text): Meal
    {
        $this->counts['meals']++;
        $this->counts['pending']++;

        return MealWrites::make(['local_date' => $date, 'slot' => $slot, 'time' => $time], ['kind' => 'sentence', 'sentence' => $text]);
    }

    private function quick(string $date, ?string $slot, string $time, int $kcal, ?float $p, ?float $c, ?float $f, string $label): Meal
    {
        $this->counts['meals']++;
        $this->counts['quick']++;

        return MealWrites::make(['local_date' => $date, 'slot' => $slot, 'time' => $time],
            ['kind' => 'quick', 'kcal' => $kcal, 'protein_g' => $p, 'carb_g' => $c, 'fat_g' => $f, 'label' => $label]);
    }

    // ------------------------------------------------------------------------------ wishes, shopping

    private function wishesAndNotes(): void
    {
        foreach ([
            ['text' => 'Proteinske palačinke', 'recipe_id' => $this->recipes['Proteinske palačinke'], 'servings' => 2],
            ['text' => '150 g losos, 1 kom batat', 'recipe_id' => null, 'servings' => 1],
            ['text' => 'musaka', 'recipe_id' => null, 'servings' => 4],
        ] as $wish) {
            MealPlanWish::query()->create(['text' => $this->t($wish['text'])] + $wish);
            $this->counts['wishes']++;
        }
        MealPlanNote::query()->create(['text' => $this->t('U sredu poslovni ručak, ne treba porcija.')]);
    }

    private function shopping(MealPlan $thisWeek): void
    {
        ShoppingPayload::store($thisWeek, ShoppingPayload::lines($thisWeek));
        $rows = ShoppingListItem::query()->where('meal_plan_id', $thisWeek->getKey())->orderBy('position')->get();
        foreach ($rows->take(3) as $row) {
            $row->update(['checked_at' => $this->today->setTime(18, 0)]);
        }
        ShoppingListItem::query()->create(['meal_plan_id' => $thisWeek->getKey(), 'name' => $this->t('Kafa'), 'source' => 'manual', 'position' => 100]);
        ShoppingListItem::query()->create(['name' => $this->t('Kese za zamrzivač'), 'source' => 'manual', 'quantity' => 1, 'unit' => $this->unit('pak.'), 'position' => 101]);
        $this->counts['shopping_items'] = ShoppingListItem::query()->count();
    }

    // ------------------------------------------------------------------------------ words

    /** @param array<string, string|int|float> $with */
    private function t(string $sr, array $with = []): string
    {
        return ($this->text)($sr, $with);
    }

    /** A portion's unit in the account's language; grams and millilitres are the same in both. */
    private function unit(string $sr): string
    {
        return in_array($sr, ['g', 'ml'], true) ? $sr : $this->t($sr);
    }
}
