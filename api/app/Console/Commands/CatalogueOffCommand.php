<?php

namespace App\Console\Commands;

use App\Domain\Nutrition\Catalogue\CatalogueWriter;
use App\Domain\Nutrition\Catalogue\OffReader;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Imports the packaged products sold in Serbia and the neighbouring markets (config
 * catalogue.off.countries) from Open Food Facts (ODbL) into the shared food catalogue.
 *
 *   php artisan mp:catalogue-off --download     stream the whole-world export (~1.5 GB gzip), filter
 *                                               it on the fly, import; only the filtered lines are kept
 *   php artisan mp:catalogue-off                re-import the newest filtered extract
 *   php artisan mp:catalogue-off --path=dump.csv.gz --dump-date=2026-11-13
 *   php artisan mp:catalogue-off --dry-run
 *
 * The export is never written to disk whole: it is inflated and read line by line from the
 * network. The products of the region (header + their lines, verbatim) go to
 * {catalogue.path}/off/off-region-<dump date>.tsv.gz with a .meta.json beside it (the dump's
 * date, size and counts) - that extract is the ODbL "derived database" this app holds. Idempotent
 * like mp:catalogue-usda: shared rows by (off, barcode), never a user's own food; products the new
 * dump no longer has (or that no longer pass the filter) are withdrawn.
 *
 * A short read never withdraws anything: a download that stops before its Content-Length or
 * inside a gzip member fails, and so does a run that finds the region more than 20 % smaller than
 * the last extract did (--force accepts a real drop). The last good extract is kept until a run
 * succeeds.
 */
class CatalogueOffCommand extends Command
{
    protected $signature = 'mp:catalogue-off
        {--download : Stream the export from openfoodfacts.org (nothing but the filtered lines is kept)}
        {--path= : An export or a filtered extract (.csv/.tsv, gzip or plain) instead}
        {--dump-date= : The dump date (YYYY-MM-DD) of --path, when its .meta.json does not say}
        {--dry-run : Count what would change and write nothing}
        {--force : Accept a region more than 20 % smaller than the last extract counted}
        {--json : Print the result as JSON}';

    protected $description = 'Import Open Food Facts products of the region into the shared food catalogue (streamed, filtered)';

    public function handle(): int
    {
        // one catalogue import at a time (they write the same shared rows)
        $lock = Cache::lock('mp:catalogue-import', 4 * 3600);
        if (! $lock->get()) {
            $this->error('Another catalogue import is running.');

            return self::FAILURE;
        }
        try {
            return $this->import();
        } finally {
            $lock->release();
        }
    }

    private function import(): int
    {
        ini_set('memory_limit', '1024M');
        $folder = rtrim((string) config('catalogue.path'), '/').'/off';
        $countries = array_values((array) config('catalogue.off.countries'));
        $started = hrtime(true);
        $report = ['dataset' => 'off', 'dry_run' => (bool) $this->option('dry-run'), 'countries' => $countries];
        $extract = null;
        $extractPath = null;
        // the region as the last good extract counted it (a short read is never a smaller catalogue)
        $previous = $this->previousRegion($folder);

        try {
            if ($this->option('download')) {
                [$chunks, $meta] = $this->stream((string) config('catalogue.off.url'));
                $version = $meta['version'];
                $gzip = true;
                $report += ['source' => 'download', 'url' => config('catalogue.off.url'), 'last_modified' => $meta['last_modified'], 'dump_bytes' => $meta['bytes']];
                if (! $report['dry_run']) {
                    File::ensureDirectoryExists($folder);
                    $extractPath = "{$folder}/off-region-{$version}.tsv.gz";
                    $extract = gzopen("{$extractPath}.part", 'wb6');
                    if ($extract === false) {
                        throw new RuntimeException('Cannot write the extract.');
                    }
                }
            } else {
                $path = $this->option('path') ?? $this->newestExtract($folder);
                if ($path === null || ! is_file($path)) {
                    throw new RuntimeException('Nothing to import: run with --download, or give --path.');
                }
                $version = $this->versionOf($path);
                $gzip = $this->isGzip($path);
                $chunks = OffReader::fileChunks($path);
                $report += ['source' => basename($path), 'file_bytes' => filesize($path)];
            }

            $reader = new OffReader($countries, $version, (string) config('catalogue.off.licence'), (string) config('catalogue.off.attribution'));
            $writer = new CatalogueWriter('off', (bool) $this->option('dry-run'), maxKcal: 900.0, zeroIsJunk: true);
            $keep = $extract === null ? null : function (string $line) use ($extract): void {
                gzwrite($extract, $line."\n");
            };
            foreach ($reader->read($reader->lines($chunks, $gzip), $keep) as $row) {
                $writer->add($row);
            }
            $region = $reader->stats['in_region'];
            if ($reader->stats['lines'] === 0) {
                throw new RuntimeException('The export has no products (an empty or cut download?); nothing was withdrawn.');
            }
            if ($previous !== null && $region < 0.8 * $previous['in_region'] && ! $this->option('force')) {
                throw new RuntimeException(sprintf('The region has %d products, the last extract (%s) had %d: more than 20 %% fewer. '
                    .'A cut download? Nothing was withdrawn; run again, or with --force if the drop is real.', $region, $previous['version'], $previous['in_region']));
            }
            if ($extract !== null) {
                gzclose($extract);
                $extract = null;
                rename("{$extractPath}.part", $extractPath);
            }
            // the whole export was read: what it no longer has is withdrawn
            $writer->finish('', $version);
            $report += [
                'version' => $version,
                'bytes_read' => $reader->bytesIn,
                'bytes_inflated' => $reader->bytesOut,
                'stats' => $reader->stats,
                'counts' => $writer->counts,
                'skipped' => $writer->skipped,
            ];
            if ($extractPath !== null) {
                $report['extract'] = basename($extractPath);
                $report['extract_bytes'] = filesize($extractPath);
                File::put("{$extractPath}.meta.json", json_encode($report + ['finished_at' => now()->toIso8601String()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $this->pruneExtracts($folder, $extractPath);
            }
        } catch (Throwable $e) {
            if ($extract !== null) {
                gzclose($extract);
                @unlink("{$extractPath}.part");
            }
            $report['error'] = $e->getMessage();
        }
        $report['seconds'] = round((hrtime(true) - $started) / 1e9, 1);
        $this->output($report);

        return isset($report['error']) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The export as a stream of chunks, read from the network as it arrives.
     *
     * @return array{0: Generator<int, string>, 1: array{version: string, last_modified: ?string, bytes: ?int}}
     */
    private function stream(string $url): array
    {
        $response = Http::withHeaders(['User-Agent' => (string) config('catalogue.user_agent')])
            ->withOptions(['stream' => true, 'connect_timeout' => 30, 'read_timeout' => 300, 'timeout' => 0])
            ->get($url)->throw();
        $lastModified = $response->header('Last-Modified') ?: null;
        $version = $this->option('dump-date') ?: ($lastModified !== null ? CarbonImmutable::parse($lastModified)->format('Y-m-d') : now()->format('Y-m-d'));
        $length = $response->header('Content-Length');
        // the length on the wire: a body the client decoded (Content-Encoding) is not comparable
        $expected = $length !== '' && ctype_digit($length) && $response->header('Content-Encoding') === '' ? (int) $length : null;
        $body = $response->toPsrResponse()->getBody();
        $chunks = (function () use ($body, $expected): Generator {
            $read = 0;
            while (! $body->eof()) {
                $chunk = $body->read(1 << 20);
                if ($chunk !== '') {
                    $read += strlen($chunk);
                    yield $chunk;
                }
            }
            if ($expected !== null && $read !== $expected) {
                throw new RuntimeException(sprintf('The download stopped at %d of %d bytes; nothing was withdrawn.', $read, $expected));
            }
        })();

        return [$chunks, ['version' => $this->checkVersion($version), 'last_modified' => $lastModified, 'bytes' => $length === '' ? null : (int) $length]];
    }

    private function versionOf(string $path): string
    {
        if (($v = $this->option('dump-date')) !== null) {
            return $this->checkVersion((string) $v);
        }
        foreach (["{$path}.meta.json", preg_replace('/\.(tsv|csv)(\.gz)?$/', '', $path).'.meta.json'] as $meta) {
            if (is_file($meta)) {
                $data = json_decode((string) file_get_contents($meta), true);
                if (is_string($data['version'] ?? null)) {
                    return $this->checkVersion($data['version']);
                }
            }
        }
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', basename($path), $m)) {
            return $m[1];
        }

        return date('Y-m-d', (int) filemtime($path));
    }

    private function checkVersion(string $version): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $version)) {
            throw new RuntimeException('--dump-date must be the dump date, YYYY-MM-DD.');
        }

        return $version;
    }

    private function isGzip(string $path): bool
    {
        $h = fopen($path, 'rb');
        $magic = $h === false ? '' : (string) fread($h, 2);
        if ($h !== false) {
            fclose($h);
        }

        return $magic === "\x1f\x8b";
    }

    private function newestExtract(string $folder): ?string
    {
        $files = glob("{$folder}/off-region-*.tsv.gz") ?: [];
        sort($files);

        return $files === [] ? null : end($files);
    }

    /**
     * The newest extract's count of the region's products, from its .meta.json (null: none yet).
     *
     * @return array{version: string, in_region: int}|null
     */
    private function previousRegion(string $folder): ?array
    {
        $extract = $this->newestExtract($folder);
        $meta = $extract === null ? null : json_decode((string) @file_get_contents("{$extract}.meta.json"), true);
        $count = is_array($meta) ? ($meta['stats']['in_region'] ?? null) : null;

        return is_int($count) && $count > 0 ? ['version' => (string) ($meta['version'] ?? basename((string) $extract)), 'in_region' => $count] : null;
    }

    /** Keep the newest extract only (each is a complete snapshot of the region). */
    private function pruneExtracts(string $folder, string $keep): void
    {
        foreach (glob("{$folder}/off-region-*.tsv.gz*") ?: [] as $file) {
            if (! str_starts_with($file, $keep)) {
                @unlink($file);
            }
        }
    }

    /** @param array<string, mixed> $report */
    private function output(array $report): void
    {
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return;
        }
        $mb = fn ($b) => $b === null ? '?' : sprintf('%.1f MB', $b / 1048576);
        $this->info(sprintf('Open Food Facts -> shared catalogue%s, %.1f s', $report['dry_run'] ? ' [dry run]' : '', $report['seconds']));
        if (isset($report['error'])) {
            $this->error('failed: '.$report['error']);

            return;
        }
        $this->line(sprintf('dump %s, read %s, inflated %s%s', $report['version'], $mb($report['bytes_read']), $mb($report['bytes_inflated']),
            isset($report['extract']) ? sprintf(', extract %s (%s)', $report['extract'], $mb($report['extract_bytes'])) : ''));
        foreach ([...$report['stats'], ...$report['counts']] as $k => $v) {
            $this->line(sprintf('  %-20s %d', $k, $v));
        }
        foreach ($report['skipped'] as $k => $v) {
            $this->line(sprintf('  skipped %-12s %d', $k, $v));
        }
    }
}
