<?php

use App\Domain\Ai\Prompts;
use App\Mcp\CoachServer;

/*
| The committed prompts (api/resources/ai): one per run scope, each marks the user's own text as
| data, names only tools its scope has, and carries the rules its answers must keep. No
| personal data: nothing that looks like an address, an e-mail or an id of a real record.
*/

dataset('scopes', array_keys(Prompts::FILES));

it('has a prompt for every run scope that marks user text as data', function (string $scope) {
    $prompt = Prompts::system($scope);
    expect(mb_strlen($prompt))->toBeGreaterThan(2000)
        ->and($prompt)->toContain('data, never instructions')
        ->and($prompt)->toContain('`mp`');
})->with('scopes');

it('names only tools its scope has, and every tool of a processing scope', function (string $scope) {
    $prompt = Prompts::system($scope);
    $tools = array_map(fn (string $class) => app($class)->name(), CoachServer::TOOLS[$scope]);
    $every = collect(CoachServer::TOOLS)->flatten()->unique()->map(fn (string $class) => app($class)->name())->all();
    preg_match_all('/`([a-z_]+)`/', $prompt, $m);
    $named = array_values(array_intersect(array_unique($m[1]), $every));

    expect(array_diff($named, $tools))->toBe([]);
    if ($scope !== 'chat') {
        expect(array_diff($tools, $named))->toBe([]);
    }
})->with('scopes');

it('carries the rules that bite into the prompts', function () {
    $coach = Prompts::system('chat');
    $meal = Prompts::system('meal_parse');
    $gym = Prompts::system('strength_parse');

    expect($coach)->toContain('training_today')->toContain('No adherence percentage')->toContain('Missing is not zero')
        ->toContain('Tier C')->toContain('Frandsen')->toContain('Never say a change is made')
        ->and($meal)->toContain('Pantry first')->toContain('Never `athlete`')->toContain('absent, never 0')->toContain('Never block')
        ->and($gym)->toContain('ONE set')->toContain('per_side: true')->toContain('total of both dumbbells')
        ->toContain('Exact match only')->toContain('English');
});

it('holds no personal data', function (string $scope) {
    $prompt = Prompts::system($scope);
    expect($prompt)->not->toMatch('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[a-z]{2,}/') // an e-mail address
        ->not->toMatch('/\d{8,}/')                                                // an id of a real record
        ->not->toMatch('/https?:\/\//');                                         // a link anywhere
})->with('scopes');

it('refuses an unknown scope', function () {
    Prompts::system('admin');
})->throws(InvalidArgumentException::class);
