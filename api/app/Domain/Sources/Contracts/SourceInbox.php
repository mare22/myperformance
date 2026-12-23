<?php

declare(strict_types=1);

namespace App\Domain\Sources\Contracts;

use App\Domain\Import\ImportReport;
use App\Domain\Sources\Data\ListedActivity;
use App\Domain\Sources\Data\RawFile;

/**
 * Raw first: what a provider answered is written to a staging folder inside the user's raw store
 * before anything is parsed, then ingest() turns it into rows through the provider's importers and
 * clears what reached the raw store. A run that dies leaves its files staged; the next run ingests
 * them before asking the provider for anything.
 */
interface SourceInbox
{
    /** Merge a listed summary into the record on file; `$detailOwed`: the detail on file is stale. */
    public function stageSummary(ListedActivity $activity, bool $detailOwed = false): void;

    /** @param  array<string, mixed>  $detail */
    public function stageDetail(string $externalId, array $detail): void;

    public function stageFile(string $externalId, RawFile $file): void;

    /** @return list<ImportReport> */
    public function ingest(): array;

    /** Forget what is staged but never reached the raw store (the connection ended mid-run). */
    public function discard(): void;
}
