<?php

declare(strict_types=1);

namespace App\Domain\Import;

use Illuminate\Database\Eloquent\Model;

/**
 * What one importer did, per table: created, updated, unchanged, deleted, skipped. Warnings are
 * counted by message, so a message must never carry the user's own values (food names, notes,
 * health text): say which field and how many, not what was in it.
 */
final class ImportReport
{
    public const KINDS = ['created', 'updated', 'unchanged', 'deleted', 'skipped'];

    /** @var array<string, array<string, int>> table => kind => count */
    private array $counts = [];

    /** @var array<string, int> message => how many times */
    private array $warnings = [];

    private ?string $error = null;

    public function __construct(public readonly string $importer) {}

    public function count(string $table, string $kind, int $n = 1): self
    {
        $this->counts[$table] ??= array_fill_keys(self::KINDS, 0);
        $this->counts[$table][$kind] = ($this->counts[$table][$kind] ?? 0) + $n;

        return $this;
    }

    public function created(string $table, int $n = 1): self
    {
        return $this->count($table, 'created', $n);
    }

    public function updated(string $table, int $n = 1): self
    {
        return $this->count($table, 'updated', $n);
    }

    public function unchanged(string $table, int $n = 1): self
    {
        return $this->count($table, 'unchanged', $n);
    }

    public function deleted(string $table, int $n = 1): self
    {
        return $this->count($table, 'deleted', $n);
    }

    public function skipped(string $table, int $n = 1, ?string $why = null): self
    {
        if ($why !== null) {
            $this->warn("{$table}: {$why}", $n);
        }

        return $this->count($table, 'skipped', $n);
    }

    /** Count a model after save(): created, updated or unchanged. */
    public function saved(string $table, Model $model): self
    {
        if ($model->wasRecentlyCreated) {
            return $this->created($table);
        }

        return $model->wasChanged() ? $this->updated($table) : $this->unchanged($table);
    }

    /** Add another report's counts and warnings to this one. */
    public function merge(self $other): self
    {
        foreach ($other->counts as $table => $kinds) {
            foreach ($kinds as $kind => $n) {
                if ($n > 0) {
                    $this->count($table, $kind, $n);
                }
            }
        }
        foreach ($other->warnings as $message => $n) {
            $this->warn($message, $n);
        }

        return $this;
    }

    /** A note for the operator. Field names and counts only, never the user's values. */
    public function warn(string $message, int $n = 1): self
    {
        $this->warnings[$message] = ($this->warnings[$message] ?? 0) + $n;

        return $this;
    }

    public function fail(string $message): self
    {
        $this->error = $message;

        return $this;
    }

    public function failed(): bool
    {
        return $this->error !== null;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    /** @return array<string, array<string, int>> */
    public function counts(): array
    {
        return $this->counts;
    }

    /** Whether anything was written. */
    public function changed(): bool
    {
        foreach ($this->counts as $kinds) {
            if ($kinds['created'] + $kinds['updated'] + $kinds['deleted'] > 0) {
                return true;
            }
        }

        return false;
    }

    /** @return array{importer: string, counts: array<string, array<string, int>>, warnings: array<string, int>, error: ?string} */
    public function toArray(): array
    {
        return [
            'importer' => $this->importer,
            'counts' => $this->counts,
            'warnings' => $this->warnings,
            'error' => $this->error,
        ];
    }
}
