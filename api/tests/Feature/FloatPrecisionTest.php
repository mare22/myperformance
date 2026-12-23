<?php

use App\Models\DailyLoad;
use App\Models\Split;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| PDO binds a float as its string. Under PHP's default precision (14) that string had 14
| significant digits, so Postgres stored 133.18795180722893 as 133.18795180723 and Eloquent saw
| every re-read value as changed (docker/php/php.ini and AppServiceProvider set precision -1).
*/

uses(RefreshDatabase::class);

it('runs with every digit of a float', function () {
    expect(ini_get('precision'))->toBe('-1')
        ->and((string) 133.18795180722893)->toBe('133.18795180722893');
});

it('keeps a 17-digit float exactly through an Eloquent save and read', function () {
    $split = Split::factory()->create(['avg_hr' => 133.18795180722893, 'avg_speed_mps' => 2.9861111111111112]);
    $read = Split::acrossUsers()->findOrFail($split->id);

    expect($read->avg_hr)->toBe(133.18795180722893)
        ->and($read->avg_speed_mps)->toBe(2.9861111111111112);

    // the same value again is not a change, and is not written
    $read->fill(['avg_hr' => 133.18795180722893, 'avg_speed_mps' => 2.9861111111111112]);
    expect($read->isDirty())->toBeFalse();
});

it('keeps a 17-digit float exactly through a query-builder write', function () {
    $load = DailyLoad::factory()->create();
    DB::table('daily_loads')->where('id', $load->id)->update(['ctl' => 41.123456789012345]);

    expect((float) DB::table('daily_loads')->where('id', $load->id)->value('ctl'))->toBe(41.123456789012345);
});
