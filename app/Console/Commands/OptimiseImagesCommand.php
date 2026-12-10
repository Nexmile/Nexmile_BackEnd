<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Collection as MenuCollection;
use App\Models\Cuisine;
use App\Models\MenuItem;
use App\Models\Merchant;
use App\Models\MerchantPhoto;
use App\Services\Media\ImageOptimiser;
use App\Services\Media\ImageService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Shrink the images that were stored before anything shrank them.
 *
 * Every upload is resized on the way in now. This is for everything that
 * arrived before that was true: originals straight off a phone, four
 * thousand pixels wide, being downloaded in full to draw a card the width of
 * a thumbnail.
 *
 * **It rewrites in place and the original is gone.** That is deliberate —
 * these are photographs of shops and dishes, not assets anybody will want to
 * re-crop — but it is the reason for `--dry-run`, which is the default way
 * to use this the first time.
 */
class OptimiseImagesCommand extends Command
{
    protected $signature = 'nexmile:optimise-images
        {--dry-run : Report what would change and write nothing}
        {--only= : One group only: menu, storefront, logos, covers, banners, cuisines, collections, categories}';

    protected $description = 'Resize and re-encode images stored before the upload pipeline existed';

    /**
     * Every column holding a customer-facing image, and the settings it
     * should be stored at.
     *
     * KYC documents are deliberately absent. They are identity papers read
     * by a human deciding whether somebody may work, legibility is the whole
     * point of them, and they are not downloaded by customers at all.
     *
     * @return array<string, array{model: class-string<Model>, column: string, variant: string}>
     */
    private function groups(): array
    {
        return [
            'menu' => ['model' => MenuItem::class, 'column' => 'image_path', 'variant' => 'menu'],
            'storefront' => ['model' => MerchantPhoto::class, 'column' => 'image_path', 'variant' => 'storefront'],
            'logos' => ['model' => Merchant::class, 'column' => 'logo_path', 'variant' => 'logo'],
            'covers' => ['model' => Merchant::class, 'column' => 'banner_path', 'variant' => 'storefront'],
            'banners' => ['model' => Banner::class, 'column' => 'image_path', 'variant' => 'banners'],
            'cuisines' => ['model' => Cuisine::class, 'column' => 'image_path', 'variant' => 'cuisines'],
            'collections' => ['model' => MenuCollection::class, 'column' => 'banner_path', 'variant' => 'collections'],

            /*
             * Menu category images, and the reason this line exists: the
             * group was simply missing, so the one prefix nobody was
             * shrinking was `categories/` — 23 objects, 41.9 MB, an average
             * of 1.8 MB each, to draw a card. Every other group here was
             * being handled; this one silently was not, and the command
             * reported success each time.
             */
            'categories' => ['model' => Category::class, 'column' => 'image_path', 'variant' => 'categories'],
        ];
    }

    public function handle(ImageOptimiser $optimiser, ImageService $images): int
    {
        $dry = (bool) $this->option('dry-run');
        $only = $this->option('only');

        /*
         * The private disk. Still needed by name because an object can be
         * sitting here even when its path says it belongs in the public
         * bucket — anything uploaded while the public bucket was switched
         * off, or before it existed. Reading falls back to here, writing
         * never does.
         */
        $private = Storage::disk(config('media.disk'));

        /*
         * Checked before anything is read, because without it every single
         * image fails for the same reason and the run prints that reason
         * once per image — which is how 188 identical lines came to say
         * nothing useful about a missing extension.
         */
        if (! extension_loaded('gd')) {
            $this->error('The GD extension is not loaded, so nothing can be re-encoded.');
            $this->line('  sudo apt install -y php8.5-gd && sudo systemctl restart php8.5-fpm');

            return self::FAILURE;
        }

        if (! is_array(config('media.variants'))) {
            $this->error('config/media.php has no variants. The config cache is stale.');
            $this->line('  php artisan config:clear   (and fix bootstrap/cache permissions)');
            $this->line('Continuing with built-in defaults.');
        }

        if ($dry) {
            $this->warn('Dry run: nothing will be written.');
        }

        $totalBefore = 0;
        $totalAfter = 0;
        $changed = 0;
        $skipped = 0;
        $failed = 0;

        /** @var array<string, int> $reasons */
        $reasons = [];
        /** @var array<string, string> $examples */
        $examples = [];

        foreach ($this->groups() as $name => $group) {
            if ($only !== null && $only !== $name) {
                continue;
            }

            /** @var class-string<Model> $model */
            $model = $group['model'];

            $rows = $model::query()->whereNotNull($group['column'])->get(['id', $group['column']]);

            if ($rows->isEmpty()) {
                continue;
            }

            $this->line(" {$name}: {$rows->count()} images");

            foreach ($rows as $row) {
                $path = $row->getAttribute($group['column']);

                try {
                    /*
                     * Read from wherever the object actually is; write to
                     * wherever its path says it belongs. Those differ for
                     * anything stored before the public bucket existed, and
                     * this is what moves it across as a side effect of being
                     * shrunk.
                     */
                    $target = Storage::disk($images->diskFor($path));
                    $public = $images->isPublic($path);

                    $source = $target->exists($path) ? $target : $private;

                    if (! $source->exists($path)) {
                        $skipped++;

                        continue;
                    }

                    $contents = (string) $source->get($path);
                    $before = strlen($contents);

                    $result = $optimiser->optimiseBytes(
                        $contents,
                        pathinfo($path, PATHINFO_EXTENSION),
                        $group['variant'],
                    );

                    // Already small enough, or a format left alone.
                    if ($result === null) {
                        $skipped++;
                        $totalBefore += $before;
                        $totalAfter += $before;

                        continue;
                    }

                    $totalBefore += $before;
                    $totalAfter += strlen($result['contents']);
                    $changed++;

                    if ($dry) {
                        continue;
                    }

                    /*
                     * New object first, then the row, then the old object.
                     *
                     * Any other order can leave a record pointing at
                     * something that is not there. This order's worst case is
                     * an orphan nobody is paying much for, which the next run
                     * of this command does not touch and a person can sweep.
                     */
                    $new = preg_replace('/\.[^.]+$/', '', $path).'.'.$result['extension'];

                    $visibility = $public ? 'public' : 'private';

                    if ($new !== $path) {
                        $target->put($new, $result['contents'], $visibility);
                        $row->forceFill([$group['column'] => $new])->save();

                        // Deleted from where it was read, which is not
                        // necessarily where the new one went.
                        $source->delete($path);
                    } else {
                        $target->put($path, $result['contents'], $visibility);

                        if ($source !== $target) {
                            $source->delete($path);
                        }
                    }
                } catch (Throwable $e) {
                    $failed++;

                    /*
                     * Counted, not printed. When something is wrong it is
                     * almost always wrong for every image, and a line each
                     * buries the one fact that matters under hundreds of
                     * copies of it.
                     */
                    $key = get_class($e).': '.$e->getMessage();
                    $reasons[$key] = ($reasons[$key] ?? 0) + 1;
                    $examples[$key] ??= $path;
                }
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '%s %d images · %s → %s (%s saved)',
            $dry ? 'Would rewrite' : 'Rewrote',
            $changed,
            $this->size($totalBefore),
            $this->size($totalAfter),
            $this->size(max(0, $totalBefore - $totalAfter)),
        ));

        if ($skipped > 0) {
            $this->line("{$skipped} left alone (already small, or an animation).");
        }

        if ($failed > 0) {
            $this->newLine();
            $this->warn("{$failed} could not be read or re-encoded. They are untouched.");

            foreach ($reasons as $reason => $count) {
                $this->line("  {$count}x  {$reason}");
                $this->line("        e.g. {$examples[$reason]}");
            }
        }

        return self::SUCCESS;
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576
            ? round($bytes / 1048576, 1).' MB'
            : round($bytes / 1024).' KB';
    }
}
