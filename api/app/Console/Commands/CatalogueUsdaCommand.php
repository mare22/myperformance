<?php

namespace App\Console\Commands;

use App\Domain\Nutrition\Catalogue\CatalogueWriter;
use App\Domain\Nutrition\Catalogue\UsdaReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Imports USDA FoodData Central (public domain, CC0) into the shared food catalogue: the pinned
 * Foundation Foods and SR Legacy releases (config/catalogue.php), with the committed Serbian names
 * (database/catalogue/usda-sr.json). Idempotent: a re-run updates shared rows by (dataset, FDC
 * id), leaves unchanged ones alone, never reads or touches a user's own food, and withdraws what a
 * release no longer has (retired when anyone uses it, deleted otherwise).
 *
 *   php artisan mp:catalogue-usda --download        fetch both releases, then import them
 *   php artisan mp:catalogue-usda                   import the releases already downloaded
 *   php artisan mp:catalogue-usda --only=sr_legacy --path=/tmp/FoodData_Central_sr_legacy_food_csv_2018-04.zip
 *   php artisan mp:catalogue-usda --dry-run         count what would change, write nothing
 *
 * Downloads go to {catalogue.path}/usda/ (gitignored). Output is counts, sizes and time.
 */
class CatalogueUsdaCommand extends Command
{
    protected $signature = 'mp:catalogue-usda
        {--download : Fetch the pinned releases from fdc.nal.usda.gov first}
        {--path= : A release zip or unpacked folder (with --only naming one part), or a folder holding the zips}
        {--only= : Comma-separated parts: foundation, sr_legacy (default: both)}
        {--dry-run : Count what would change and write nothing}
        {--json : Print the result as JSON}';

    protected $description = 'Import USDA FoodData Central (Foundation Foods, SR Legacy) into the shared food catalogue';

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
        $parts = (array) config('catalogue.usda.datasets');
        $only = $this->option('only') ? array_map('trim', explode(',', (string) $this->option('only'))) : array_keys($parts);
        if (array_diff($only, array_keys($parts)) !== []) {
            $this->error('--only takes: '.implode(', ', array_keys($parts)));

            return self::FAILURE;
        }
        $folder = rtrim((string) config('catalogue.path'), '/').'/usda';
        $path = $this->option('path');
        if ($path !== null && (is_file($path) || is_file("{$path}/food.csv")) && count($only) !== 1) {
            $this->error('A single release file or folder needs --only naming its part.');

            return self::FAILURE;
        }
        $mappingPath = (string) config('catalogue.usda.mapping');
        $mapping = UsdaReader::mapping($mappingPath);

        $report = ['dataset' => 'usda_fdc', 'dry_run' => (bool) $this->option('dry-run'), 'mapping' => count($mapping), 'parts' => []];
        $failed = false;
        foreach ($only as $part) {
            $spec = $parts[$part];
            $started = hrtime(true);
            $file = match (true) {
                $path !== null && (is_file($path) || is_file("{$path}/food.csv")) => $path,
                $path !== null => rtrim($path, '/').'/'.basename((string) $spec['url']),
                default => "{$folder}/".basename((string) $spec['url']),
            };
            $entry = ['part' => $part, 'release' => "{$spec['label']} {$spec['version']}", 'file' => basename($file)];
            try {
                if ($this->option('download')) {
                    $entry['downloaded_bytes'] = $this->download((string) $spec['url'], $file);
                }
                if (! file_exists($file)) {
                    throw new \RuntimeException("{$entry['file']} is not there: run with --download, or give --path.");
                }
                $entry['file_bytes'] = is_file($file) ? filesize($file) : null;
                $reader = new UsdaReader((string) $spec['label'], (string) $spec['version'], $mapping,
                    (string) config('catalogue.usda.licence'), (string) config('catalogue.usda.attribution'));
                $writer = new CatalogueWriter('usda_fdc', (bool) $this->option('dry-run'));
                $named = 0;
                foreach ($reader->read($file) as $row) {
                    $named += $row->language === 'sr' ? 1 : 0;
                    $writer->add($row);
                }
                $writer->finish("{$spec['label']} ", "{$spec['label']} {$spec['version']}");
                $entry += ['counts' => $writer->counts, 'skipped' => $writer->skipped, 'serbian_names' => $named, 'energy' => $reader->energy];
            } catch (Throwable $e) {
                $failed = true;
                $entry['error'] = $e->getMessage();
            }
            $entry['seconds'] = round((hrtime(true) - $started) / 1e9, 1);
            $report['parts'][] = $entry;
        }
        if (! $report['dry_run']) {
            File::ensureDirectoryExists($folder);
            File::put("{$folder}/last-import.json", json_encode($report + ['finished_at' => now()->toIso8601String()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        $this->output($report);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Download a release to $target (through a temporary file), and say how many bytes. */
    private function download(string $url, string $target): int
    {
        File::ensureDirectoryExists(dirname($target));
        $tmp = "{$target}.part";
        Http::withHeaders(['User-Agent' => (string) config('catalogue.user_agent')])
            ->withOptions(['sink' => $tmp, 'connect_timeout' => 30, 'timeout' => 1800])
            ->get($url)->throw();
        rename($tmp, $target);

        return (int) filesize($target);
    }

    /** @param array<string, mixed> $report */
    private function output(array $report): void
    {
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return;
        }
        $this->info(sprintf('USDA FoodData Central -> shared catalogue%s (%d Serbian names in the mapping)', $report['dry_run'] ? ' [dry run]' : '', $report['mapping']));
        foreach ($report['parts'] as $p) {
            $this->line('');
            $this->line(sprintf('%s (%s)%s, %.1f s', $p['release'], $p['file'], isset($p['file_bytes']) ? sprintf(', %.1f MB', $p['file_bytes'] / 1048576) : '', $p['seconds']));
            if (isset($p['error'])) {
                $this->error('  failed: '.$p['error']);

                continue;
            }
            foreach ($p['counts'] as $k => $v) {
                $this->line(sprintf('  %-20s %d', $k, $v));
            }
            $this->line(sprintf('  %-20s %d', 'serbian_names', $p['serbian_names']));
            foreach ($p['skipped'] as $k => $v) {
                $this->line(sprintf('  skipped %-12s %d', $k, $v));
            }
            foreach ($p['energy'] as $k => $v) {
                $this->line(sprintf('  energy %-13s %d', $k, $v));
            }
        }
    }
}
