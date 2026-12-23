<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Models\Enums\SyncSource;
use App\Models\Enums\SyncStatus;
use App\Models\Scopes\UserScope;
use App\Models\SyncRun;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Runs the importers registered in config/import.php over a snapshot folder for one user, in
 * order, as that user (UserScope::actingAs), and records the run in sync_runs (source
 * import). mp:demo-seed runs it on its synthetic season; the Strava and Garmin inboxes use its
 * importers and describe().
 *
 * One importer failing does not stop the others (each is idempotent: the next run picks up what
 * was missed); the run is then "partial", or "failed" when nothing succeeded.
 */
final class ImportRunner
{
    public function __construct(private readonly Container $container) {}

    /**
     * Installed groups and their importer classes, in run order.
     *
     * @return array<string, list<class-string<Importer>>>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ((array) config('import.importers', []) as $group => $entry) {
            $classes = [];
            if (is_string($entry)) {
                if (! class_exists($entry)) {
                    continue; // not installed yet
                }
                $provider = $this->container->make($entry);
                if (! $provider instanceof ImporterGroup) {
                    throw new RuntimeException("{$entry} is not an ".ImporterGroup::class);
                }
                $classes = $provider->importers();
            } elseif (is_array($entry)) {
                $classes = array_values(array_filter($entry, 'class_exists'));
            }
            if ($classes !== []) {
                $groups[(string) $group] = array_values($classes);
            }
        }

        return $groups;
    }

    /**
     * The importers to run: all of them, or those named (by group or importer name).
     *
     * @param  list<string>|null  $only
     * @return list<Importer>
     */
    public function resolve(?array $only = null): array
    {
        $groups = $this->groups();
        $importers = [];
        foreach ($groups as $group => $classes) {
            foreach ($classes as $class) {
                $importer = $this->container->make($class);
                if (! $importer instanceof Importer) {
                    throw new RuntimeException("{$class} is not an ".Importer::class);
                }
                $importers[] = ['group' => $group, 'importer' => $importer];
            }
        }

        if ($only === null || $only === []) {
            return array_column($importers, 'importer');
        }

        $known = array_merge(array_keys($groups), array_map(fn ($i) => $i['importer']->name(), $importers));
        $unknown = array_diff($only, $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown importer or group: %s. Available: %s.', implode(', ', $unknown), implode(', ', $known),
            ));
        }

        return array_values(array_column(array_filter(
            $importers,
            fn ($i) => in_array($i['group'], $only, true) || in_array($i['importer']->name(), $only, true),
        ), 'importer'));
    }

    /**
     * @param  list<Importer>  $importers
     * @return array{status: SyncStatus, reports: list<ImportReport>, sync_run_id: int}
     */
    public function run(User $user, ImportContext $context, array $importers): array
    {
        if (! is_dir($context->root)) {
            throw new RuntimeException('The import snapshot is not at '.$context->root);
        }

        $lock = Cache::lock('mp:import:'.$user->getKey(), 3600);
        if (! $lock->get()) {
            throw new RuntimeException('Another import for this user is running.');
        }

        try {
            return UserScope::actingAs($user, fn () => $this->runAs($user, $context, $importers));
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<Importer>  $importers
     * @return array{status: SyncStatus, reports: list<ImportReport>, sync_run_id: int}
     */
    private function runAs(User $user, ImportContext $context, array $importers): array
    {
        $run = new SyncRun;
        $run->forceFill(['user_id' => $user->getKey()])->fill([
            'source' => SyncSource::Import,
            'mode' => 'incremental',
            'status' => SyncStatus::Running,
            'started_at' => now(),
        ])->save();

        $reports = [];
        foreach ($importers as $importer) {
            try {
                $reports[] = $importer->import($user, $context);
            } catch (Throwable $e) {
                report($e);
                $reports[] = (new ImportReport($importer->name()))->fail(self::describe($e));
            }
        }

        $failed = count(array_filter($reports, fn (ImportReport $r) => $r->failed()));
        $status = match (true) {
            $failed === 0 => SyncStatus::Ok,
            $failed === count($reports) => SyncStatus::Failed,
            default => SyncStatus::Partial,
        };

        $run->fill([
            'status' => $status,
            'finished_at' => now(),
            'counts' => array_map(fn (ImportReport $r) => $r->toArray(), $reports),
            'note' => $this->note($importers, $failed),
        ])->save();

        return ['status' => $status, 'reports' => $reports, 'sync_run_id' => (int) $run->getKey()];
    }

    /**
     * An error for the operator and sync_runs.counts. A database error's message carries the
     * row's values (the user's notes, food names), so only its SQLSTATE and constraint are kept;
     * the full exception goes to the log.
     */
    public static function describe(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $constraint = preg_match('/constraint "([^"]+)"/', $e->getMessage(), $m) ? " ({$m[1]})" : '';

            return 'database error SQLSTATE '.$e->getCode().$constraint;
        }

        return class_basename($e).': '.$e->getMessage();
    }

    /**
     * What the run covered, when it was not everything, and what failed.
     *
     * @param  list<Importer>  $importers
     */
    private function note(array $importers, int $failed): ?string
    {
        $parts = [];
        if (count($importers) < count($this->resolve())) {
            $parts[] = 'only '.implode(',', array_map(fn (Importer $i) => $i->name(), $importers));
        }
        if ($failed > 0) {
            $parts[] = "{$failed} importer(s) failed";
        }

        return $parts === [] ? null : implode('; ', $parts);
    }
}
