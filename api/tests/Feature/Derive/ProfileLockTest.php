<?php

use App\Domain\Training\Derive\TrainingProfiles;

/*
| The profile lock lasts until the surrounding transaction ends, so taking it without one would
| protect nothing: it is refused instead. (No database here: the refusal comes before any query.)
*/

it('refuses the profile lock outside a transaction', function (bool $shared) {
    expect(fn () => TrainingProfiles::lock(1, $shared))->toThrow(LogicException::class);
})->with([false, true]);
