<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a database copy of everything under storage/app (uploaded datasets,
 * corrective-action evidence, profile photos) so files survive on hosts whose
 * disk is wiped on restart.
 *
 *   restore  write every stored file back to storage/app (run at boot)
 *   sync     copy new/changed files into the database, drop deleted ones
 *   watch    restore, then sync every --interval seconds (run under supervisor)
 *
 * Disabled unless FILES_IN_DATABASE=true. Existing upload code is untouched:
 * this only mirrors the files those controllers already write.
 */
class SyncStoredFiles extends Command
{
    protected $signature = 'qualiforge:files
        {action : restore | sync | watch}
        {--interval=5 : Seconds between syncs in watch mode}';

    protected $description = 'Mirror storage/app files to and from the database (for hosts without a persistent disk)';

    private const MAX_BYTES = 26 * 1024 * 1024;

    /** @var array<string, array{size:int, mtime:int}> last seen state per relative path */
    private array $seen = [];

    public function handle(): int
    {
        if (! filter_var(env('FILES_IN_DATABASE', false), FILTER_VALIDATE_BOOL)) {
            $this->line('FILES_IN_DATABASE is not enabled; nothing to do.');

            return self::SUCCESS;
        }

        return match ($this->argument('action')) {
            'restore' => $this->restore(),
            'sync' => $this->sync(),
            'watch' => $this->watch(),
            default => $this->invalid(),
        };
    }

    private function invalid(): int
    {
        $this->error('Action must be restore, sync or watch.');

        return self::INVALID;
    }

    public function restore(): int
    {
        clearstatcache();
        $root = $this->root();
        $count = 0;

        DB::table('stored_files')->orderBy('id')->chunkById(20, function ($rows) use ($root, &$count) {
            foreach ($rows as $row) {
                $relative = $this->safeRelative($row->path);

                if ($relative === null) {
                    continue;
                }

                $target = $root . '/' . $relative;
                $bytes = base64_decode($row->contents, true);

                if ($bytes === false || hash('sha256', $bytes) !== $row->sha256) {
                    $this->warn("Skipped corrupt copy of {$relative}");

                    continue;
                }

                if (! is_file($target) || hash_file('sha256', $target) !== $row->sha256) {
                    @mkdir(dirname($target), 0775, true);
                    file_put_contents($target, $bytes);
                    $count++;
                }
            }
        });

        $this->info("Restored {$count} file(s) from the database.");

        return self::SUCCESS;
    }

    public function sync(bool $quiet = false): int
    {
        clearstatcache();
        $root = $this->root();
        $current = $this->scan($root);
        $added = 0;
        $removed = 0;

        // Nothing changed on disk since the last pass: no database round trip
        // (lets a serverless MySQL such as TiDB Cloud Starter scale to zero).
        if ($this->seen !== [] && $current === $this->seen) {
            return self::SUCCESS;
        }

        foreach ($current as $relative => $meta) {
            $previous = $this->seen[$relative] ?? null;

            if ($previous !== null && $previous === $meta) {
                continue; // unchanged since last pass
            }

            $path = $root . '/' . $relative;

            if ($meta['size'] > self::MAX_BYTES) {
                continue;
            }

            $sha = hash_file('sha256', $path);
            $existing = DB::table('stored_files')->where('path', $relative)->value('sha256');

            if ($existing !== $sha) {
                DB::table('stored_files')->updateOrInsert(
                    ['path' => $relative],
                    [
                        'size' => $meta['size'],
                        'sha256' => $sha,
                        'contents' => base64_encode((string) file_get_contents($path)),
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
                $added++;
            }
        }

        // Files deleted through the app (dataset/evidence/photo delete).
        $gone = array_diff(DB::table('stored_files')->pluck('path')->all(), array_keys($current));

        if ($gone !== []) {
            $removed = DB::table('stored_files')->whereIn('path', $gone)->delete();
        }

        $this->seen = $current;

        if (! $quiet || $added || $removed) {
            $this->info("Synced: {$added} stored, {$removed} removed.");
        }

        return self::SUCCESS;
    }

    private function watch(): int
    {
        $this->restore();
        $this->seen = [];
        $interval = max(1, (int) $this->option('interval'));

        while (true) { // @phpstan-ignore-line supervised long-running process
            try {
                $this->sync(quiet: true);
            } catch (\Throwable $e) {
                $this->error('File sync failed: ' . $e->getMessage());
            }

            sleep($interval);
        }
    }

    /** @return array<string, array{size:int, mtime:int}> */
    private function scan(string $root): array
    {
        $files = [];

        if (! is_dir($root)) {
            return $files;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || str_starts_with($file->getFilename(), '.')) {
                continue;
            }

            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            $files[$relative] = ['size' => $file->getSize(), 'mtime' => $file->getMTime()];
        }

        ksort($files);

        return $files;
    }

    private function root(): string
    {
        $root = rtrim(storage_path('app'), '/');
        $real = realpath($root);

        return $real !== false ? $real : $root;
    }

    /** Reject absolute paths and traversal in stored rows. */
    private function safeRelative(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);

        if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return null;
        }

        return $path;
    }
}
