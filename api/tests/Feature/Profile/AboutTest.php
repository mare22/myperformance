<?php

use App\Domain\Profile\About;
use App\Models\AthleteProfile;
use App\Models\Race;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ai\McpFixture;
use Tests\Feature\Training\TrainingFixture as F;

/*
| "About me": the text the athlete writes about themselves and the coach reads through the
| athlete_profile tool. Read and replaced whole by its owner only, under the about_version lock,
| stored as typed (line ends and control characters apart) and limited in size so the tool's
| answer stays under its cap. Synthetic text only.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = F::user();
});

/** The one profile row of a user, read past the scope. */
function aboutRow(User $user): ?AthleteProfile
{
    return AthleteProfile::forUser($user)->first();
}

it('shows an empty text at version 0 before anything was written, without making a row', function () {
    $this->actingAs($this->user)->getJson('/api/v1/profile/about')->assertOk()
        ->assertExactJson(['text' => '', 'version' => 0, 'bytes' => 0, 'max_bytes' => About::MAX_BYTES]);
    expect(aboutRow($this->user))->toBeNull();
});

it('saves the first text, cleaned of carriage returns, control characters and the space around it', function () {
    $typed = "\n ## Ko sam\r\nSintetički trkač,\t38 godina.\u{0}\u{7}\r\n\r\n## Ciljevi\rPolumaraton ispod 1:40.\u{2028}Bez povreda.  \n\n";
    $stored = "## Ko sam\nSintetički trkač,\t38 godina.\n\n## Ciljevi\nPolumaraton ispod 1:40.\nBez povreda.";

    $saved = $this->actingAs($this->user)->putJson('/api/v1/profile/about', ['text' => $typed, 'version' => 0])->assertOk()->json();
    expect($saved['text'])->toBe($stored)
        ->and($saved['version'])->toBe(1)
        ->and($saved['bytes'])->toBe(strlen($stored))
        ->and(aboutRow($this->user)->about_md)->toBe($stored);

    $this->getJson('/api/v1/profile/about')->assertOk()->assertJsonPath('text', $stored)->assertJsonPath('version', 1);
});

it('keeps the anchors of an existing profile and raises only the text and its version', function () {
    AthleteProfile::factory()->for($this->user)->create(['max_hr' => 188, 'about_md' => '## Ko sam', 'about_version' => 4]);

    $this->actingAs($this->user)->putJson('/api/v1/profile/about', ['text' => "## Ko sam\nTrčim.", 'version' => 4])->assertOk()
        ->assertJsonPath('version', 5);
    $row = aboutRow($this->user);
    expect($row->max_hr)->toBe(188)->and($row->about_md)->toBe("## Ko sam\nTrčim.")
        ->and(AthleteProfile::forUser($this->user)->count())->toBe(1);
});

it('refuses a stale version with 409 and the text as it is now, writing nothing', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/about', ['text' => 'prvi', 'version' => 0])->assertOk();
    $this->putJson('/api/v1/profile/about', ['text' => 'drugi', 'version' => 1])->assertOk()->assertJsonPath('version', 2);

    $this->putJson('/api/v1/profile/about', ['text' => 'sa drugog uređaja', 'version' => 1])->assertStatus(409)
        ->assertJsonPath('code', 'stale')->assertJsonPath('version', 2)
        ->assertJsonPath('current.text', 'drugi')->assertJsonPath('current.version', 2);
    // a first save that lost the race for the row is stale too
    $this->putJson('/api/v1/profile/about', ['text' => 'opet prvi', 'version' => 0])->assertStatus(409);
    expect(aboutRow($this->user)->about_md)->toBe('drugi');
});

it('writes nothing and keeps the version when the same text is saved again', function () {
    $this->actingAs($this->user);
    $this->putJson('/api/v1/profile/about', ['text' => "isti tekst\n", 'version' => 0])->assertOk()->assertJsonPath('version', 1);
    $this->putJson('/api/v1/profile/about', ['text' => 'isti tekst', 'version' => 1])->assertOk()->assertJsonPath('version', 1);
});

it('clears the text with an empty one, and the coach is told there is none', function () {
    AthleteProfile::factory()->for($this->user)->create(['about_md' => '## Ko sam', 'about_version' => 1]);

    $this->actingAs($this->user)->putJson('/api/v1/profile/about', ['text' => "  \n", 'version' => 1])->assertOk()
        ->assertJsonPath('text', '')->assertJsonPath('version', 2)->assertJsonPath('bytes', 0);
    expect(aboutRow($this->user)->about_md)->toBeNull();

    $out = McpFixture::read(McpFixture::token($this->user), 'athlete_profile');
    expect($out['about']['text'])->toBeNull()->and($out['caveats'])->toContain('no_about_text');
});

it('counts the limit in bytes: the largest text is saved, one letter more is 422 too_long', function () {
    $this->actingAs($this->user);
    $full = str_repeat('š', intdiv(About::MAX_BYTES, 2));
    $this->putJson('/api/v1/profile/about', ['text' => $full, 'version' => 0])->assertOk()->assertJsonPath('bytes', About::MAX_BYTES);

    $this->putJson('/api/v1/profile/about', ['text' => $full.'š', 'version' => 1])->assertStatus(422)
        ->assertJsonPath('code', 'invalid')->assertJsonPath('errors.text', ['too_long'])
        ->assertJsonPath('bytes', About::MAX_BYTES + 2)->assertJsonPath('max_bytes', About::MAX_BYTES);
    expect(strlen(aboutRow($this->user)->about_md))->toBe(About::MAX_BYTES);
});

it('refuses a body it cannot read', function (array $body, string $field, string $code) {
    $this->actingAs($this->user)->putJson('/api/v1/profile/about', $body)->assertStatus(422)->assertJsonPath("errors.{$field}", [$code]);
    expect(aboutRow($this->user))->toBeNull();
})->with([
    'no text' => [['version' => 0], 'text', 'required'],
    'a text that is not a string' => [['text' => ['a'], 'version' => 0], 'text', 'string'],
    'no version' => [['text' => 'a'], 'version', 'required'],
    'a version that is not a whole number' => [['text' => 'a', 'version' => '0'], 'version', 'integer'],
    'a negative version' => [['text' => 'a', 'version' => -1], 'version', 'integer'],
]);

it('reads and writes only the caller\'s own text', function () {
    AthleteProfile::factory()->for($this->user)->create(['about_md' => 'tekst prvog', 'about_version' => 3]);
    $other = F::user();

    $this->actingAs($other)->getJson('/api/v1/profile/about')->assertOk()->assertJsonPath('text', '')->assertJsonPath('version', 0);
    // the other account's version 3 does not exist for this caller
    $this->putJson('/api/v1/profile/about', ['text' => 'tekst drugog', 'version' => 3])->assertStatus(409);
    $this->putJson('/api/v1/profile/about', ['text' => 'tekst drugog', 'version' => 0, 'user_id' => $this->user->id])->assertOk();

    expect(aboutRow($this->user)->about_md)->toBe('tekst prvog')
        ->and(aboutRow($this->user)->about_version)->toBe(3)
        ->and(aboutRow($other)->about_md)->toBe('tekst drugog')
        ->and(aboutRow($other)->user_id)->toBe($other->id);
});

it('needs a signed-in user', function () {
    $this->getJson('/api/v1/profile/about')->assertUnauthorized();
    $this->putJson('/api/v1/profile/about', ['text' => 'a', 'version' => 0])->assertUnauthorized();
});

it('hands the coach the saved text, and the largest one still fits the tool\'s answer with a full race calendar', function () {
    $paragraph = "Trčim četiri puta nedeljno, \"lagano\" znači zona 2; teretana utorkom i petkom.\n";
    $text = "## Ko sam\n".str_repeat($paragraph, intdiv(About::MAX_BYTES, strlen($paragraph)) - 1);
    $this->actingAs($this->user)->putJson('/api/v1/profile/about', ['text' => $text, 'version' => 0])->assertOk();
    Race::factory()->count(30)->for($this->user)->create(['notes' => str_repeat('n', 300), 'goal_note' => str_repeat('g', 200)]);

    $result = McpFixture::tool(McpFixture::token($this->user), 'athlete_profile');
    expect($result['isError'] ?? null)->toBeFalse()
        ->and(strlen((string) $result['content'][0]['text']))->toBeLessThan((int) config('ai.mcp.max_result_bytes'));
    $out = json_decode((string) $result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    expect($out['about']['text'])->toBe(rtrim($text))->and($out['about']['version'])->toBe(1)->and($out['races'])->toHaveCount(30);
});

it('tells the coach to have the text shortened when it alone overflows the tool\'s answer', function () {
    // nothing but quotes: every byte doubles in the JSON the tool sends
    $this->actingAs($this->user)->putJson('/api/v1/profile/about', ['text' => str_repeat('"', About::MAX_BYTES), 'version' => 0])->assertOk();

    expect(McpFixture::error(McpFixture::token($this->user), 'athlete_profile'))
        ->toContain('result_too_large')->toContain('O meni')->toContain('shorten');
});
