<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

/*
| The Horizon dashboard (queues, failed jobs and their payloads) is for the signed-in account of the
| person who runs the instance: never a guest, never a browser check's throwaway account, and never
| before the sign-in is complete (the gates every route has).
*/

uses(RefreshDatabase::class);

it('opens Horizon to the signed-in real account only', function () {
    $real = User::factory()->withTwoFactor()->create(['email' => 'owner@example.test']);
    $throwaway = User::factory()->withTwoFactor()->create(['email' => 'e2e-shots-x-1@example.com']);

    expect(Gate::forUser($real)->allows('viewHorizon'))->toBeTrue()
        ->and(Gate::forUser($throwaway)->allows('viewHorizon'))->toBeFalse()
        ->and(Gate::forUser(null)->allows('viewHorizon'))->toBeFalse();
});

it('answers a guest and a throwaway account 403 on the dashboard and its API', function () {
    foreach (['/horizon', '/horizon/api/stats'] as $uri) {
        $this->get($uri)->assertForbidden();
    }

    $throwaway = User::factory()->withTwoFactor()->create(['email' => 'e2e-shots-x-1@example.com']);
    $this->actingAs($throwaway);
    foreach (['/horizon', '/horizon/api/stats'] as $uri) {
        $this->get($uri)->assertForbidden();
    }
});

it('lets the real account in, with two-factor or without, but not before a temporary password is replaced', function () {
    $this->actingAs(User::factory()->withTwoFactor()->create());
    $this->getJson('/horizon/api/stats')->assertOk();

    freshGuards();
    $this->actingAs(User::factory()->create());
    $this->getJson('/horizon/api/stats')->assertOk();

    freshGuards();
    $this->actingAs(User::factory()->withTwoFactor()->create(['temporary_password_expires_at' => now()->addDay()]));
    $this->getJson('/horizon/api/stats')->assertForbidden()->assertJsonPath('code', 'password_change_required');
});
