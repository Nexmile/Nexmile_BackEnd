<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copy customer-facing imagery into the public bucket.
 *
 * Run once when the public bucket is created, and again after any upload that
 * happened while the public disk was switched off. It copies rather than
 * moves: the private originals stay where they are until somebody is
 * satisfied, because the reverse of a bad move is restoring from a backup.
 *
 * ## It iterates the allowlist, not the bucket
 *
 * The prefixes come from `media.public_prefixes`. Nothing enumerates the
 * source bucket and decides what looks safe — so `kyc/`, `door-photos/` and
 * `avatars/` are not skipped by a check that could be reordered or inverted,
 * they are simply never named. Adding a prefix to that config is the only way
 * an object can become public, and that is a reviewed change to a file full
 * of warnings.
 */
class MediaPublishCommand extends Command
{
    protected $signature = 'nexmile:media-publish
        {--dry-run : List what would be copied and copy nothing}
        {--prefix=* : Only these prefixes, which must still be on the allowlist}
        {--overwrite : Copy objects that already exist in the public bucket}';

    protected $description = 'Copy customer-facing images into the public media bucket';

    public function handle(): int
    {
        $publicDisk = (string) config('media.public_disk');
        $bucket = config('filesystems.disks.'.$publicDisk.'.bucket');

        if (! $bucket) {
            $this->error('The public bucket is not configured. Set MEDIA_PUBLIC_BUCKET first.');
            $this->line('Nothing was copied.');

            return self::FAILURE;
        }

        $allowed = (array) config('media.public_prefixes', []);
        $asked = (array) $this->option('prefix');

        if ($asked !== []) {
            $refused = array_diff($asked, $allowed);

            if ($refused !== []) {
                $this->error('Not on the allowlist: '.implode(', ', $refused));
                $this->line('Add it to media.public_prefixes if it genuinely belongs in a public bucket.');

                return self::FAILURE;
            }

            $allowed = $asked;
        }

        $dry = (bool) $this->option('dry-run');
        $overwrite = (bool) $this->option('overwrite');

        $from = Storage::disk((string) config('media.disk'));
        $to = Storage::disk($publicDisk);

        $this->line(($dry ? 'Would copy' : 'Copying').' into '.$bucket);
        $this->newLine();

        $copied = $skipped = $failed = $bytes = 0;

        foreach ($allowed as $prefix) {
            $files = $from->allFiles($prefix);
            $this->line("<info>{$prefix}</info> — ".count($files).' object(s)');

            foreach ($files as $path) {
                if (! $overwrite && $to->exists($path)) {
                    $skipped++;

                    continue;
                }

                if ($dry) {
                    $copied++;
                    $bytes += (int) $from->size($path);

                    continue;
                }

                try {
                    /*
                     * Streamed, not read into a string. A storefront photo is
                     * well over a megabyte and this box has 908 MB of RAM.
                     */
                    $stream = $from->readStream($path);

                    if ($stream === null) {
                        throw new \RuntimeException('could not be read');
                    }

                    $to->writeStream($path, $stream, ['visibility' => 'public']);

                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    $copied++;
                    $bytes += (int) $from->size($path);
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("  {$path}: ".$e->getMessage());
                }
            }
        }

        $this->newLine();
        $this->table(
            ['copied', 'already there', 'failed', 'bytes'],
            [[$copied, $skipped, $failed, number_format($bytes)]],
        );

        if ($dry) {
            $this->comment('Dry run: nothing was copied.');

            return self::SUCCESS;
        }

        if ($failed > 0) {
            $this->error("{$failed} object(s) failed. Do not switch MEDIA_PUBLIC_URL on until that is zero —");
            $this->error('a missing object is a broken image on a customer\'s screen.');

            return self::FAILURE;
        }

        $this->info('Done. Every allowlisted object is in the public bucket.');

        return self::SUCCESS;
    }
}
