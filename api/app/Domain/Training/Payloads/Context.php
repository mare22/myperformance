<?php

declare(strict_types=1);

namespace App\Domain\Training\Payloads;

use App\Domain\Training\Derive\TrainingProfiles;
use App\Models\Activity;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Who a payload is for and what day it is for them: the signed-in user, today in the user's own
 * time zone, and their week start. Every payload takes one, so "today" is decided once per
 * request and never by the server's clock or zone.
 *
 * Reads go through the models (UserScope), so they see the signed-in user's rows only; the
 * memoised facts here (first activity, sports on file, the zone sets) are read at most once per
 * request.
 */
final class Context
{
    private bool $firstLoaded = false;

    private ?string $first = null;

    /** @var list<string>|null */
    private ?array $sports = null;

    private ?TrainingProfiles $profiles = null;

    private ?ZoneSets $zoneSets = null;

    public function __construct(
        public readonly User $user,
        public readonly string $today,
        public readonly string $weekStart,
        public readonly string $timezone,
    ) {}

    public static function for(User $user): self
    {
        $timezone = $user->timezone ?: User::DEFAULT_TIMEZONE;
        $weekStart = $user->week_start instanceof \BackedEnum ? (string) $user->week_start->value : (string) ($user->week_start ?: 'monday');

        return new self($user, CarbonImmutable::now($timezone)->format('Y-m-d'), $weekStart, $timezone);
    }

    /** The first local date with a live activity, or null when there is none. */
    public function firstActivityDate(): ?string
    {
        if (! $this->firstLoaded) {
            $min = Activity::query()->min('local_date');
            $this->first = $min === null ? null : substr((string) $min, 0, 10);
            $this->firstLoaded = true;
        }

        return $this->first;
    }

    /**
     * Every sport_type the user has on file, in Strava's spelling.
     *
     * @return list<string>
     */
    public function knownSports(): array
    {
        return $this->sports ??= Activity::query()->distinct()->orderBy('sport_type')
            ->pluck('sport_type')->map(fn ($s) => (string) $s)->values()->all();
    }

    /** The analytics profile and zone sets (TrainingProfiles), read once. */
    public function profiles(): TrainingProfiles
    {
        return $this->profiles ??= TrainingProfiles::for($this->user);
    }

    /** The zone sets as explicit bounds (ZoneSets), read once. */
    public function zoneSets(): ZoneSets
    {
        return $this->zoneSets ??= ZoneSets::load();
    }

    public function weekStartOf(string $day): string
    {
        return Dates::weekStart($day, $this->weekStart);
    }

    public function yesterday(): string
    {
        return Dates::shift($this->today, -1);
    }
}
