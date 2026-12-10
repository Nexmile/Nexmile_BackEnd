<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Collection as CuratedCollection;
use App\Models\Cuisine;
use App\Models\Merchant;
use Illuminate\Console\Command;

/**
 * Repoint a banner, or make it non-tappable.
 *
 * ## Why this exists
 *
 * The admin screen can add a banner, switch it off and delete it. It cannot
 * **edit** one — so a banner created with the wrong target could only be
 * fixed by deleting it and uploading the image again, and the six banners on
 * production were all created with `action_value` set to the literal string
 * "none". Every tap on the live home carousel went to restaurant "none",
 * cuisine "none" or collection "none".
 *
 * The form now refuses that (see MerchandisingController::actionValueRules),
 * but refusing new mistakes does not repair old ones.
 *
 * ## It validates the same way the form does
 *
 * `restaurant` is an id; `collection` and `cuisine` are slugs. That is the
 * documented app contract, not a choice made here — docs/HOME_SCREEN_V2.md.
 * A target that does not exist is refused rather than written, because the
 * whole point is to stop a banner pointing at nothing.
 */
class BannerActionCommand extends Command
{
    protected $signature = 'nexmile:banner-action
        {banner? : The banner id. Omit to list every banner and its action}
        {type? : none, restaurant, collection, cuisine or url}
        {value? : The restaurant id, the collection or cuisine slug, or the https:// address}
        {--alt= : Replace the alt text at the same time}';

    protected $description = 'Repoint a banner, or make it non-tappable';

    private const TYPES = ['none', 'restaurant', 'collection', 'cuisine', 'url'];

    public function handle(): int
    {
        $id = $this->argument('banner');

        if ($id === null) {
            return $this->listBanners();
        }

        $banner = Banner::find($id);

        if (! $banner) {
            $this->error("No banner with id {$id}.");

            return self::FAILURE;
        }

        $type = (string) $this->argument('type');

        if (! in_array($type, self::TYPES, true)) {
            $this->error('Type must be one of: '.implode(', ', self::TYPES));

            return self::FAILURE;
        }

        $value = $this->argument('value');

        if ($type === 'none') {
            $value = null;
        } else {
            if ($value === null || $value === '') {
                $this->error("A {$type} action needs a target.");

                return self::FAILURE;
            }

            if (($problem = $this->reject($type, (string) $value)) !== null) {
                $this->error($problem);
                $this->line('Nothing was changed.');

                return self::FAILURE;
            }
        }

        $before = $banner->action_type.($banner->action_value ? ':'.$banner->action_value : '');

        $banner->forceFill([
            'action_type' => $type,
            'action_value' => $value,
        ]);

        if (($alt = $this->option('alt')) !== null) {
            $banner->forceFill(['alt_text' => $alt]);
        }

        $banner->save();

        $after = $type.($value ? ':'.$value : '');

        $this->info("Banner #{$banner->id}: {$before}  ->  {$after}");

        if ($alt !== null) {
            $this->line("  alt text: {$alt}");
        }

        /*
         * The banner cache is keyed per placement and the home payload is
         * cached too, so without this the old action keeps being served for
         * up to a minute and the change looks as though it did not take.
         * ClearsHomeCache on the model covers the home key; this is belt and
         * braces for the promotions keys.
         */
        \App\Support\HomeCache::forget();
        $this->line('  merchandising cache cleared');

        return self::SUCCESS;
    }

    /** The reason this target is unusable, or null when it is fine. */
    private function reject(string $type, string $value): ?string
    {
        return match ($type) {
            'restaurant' => Merchant::whereKey($value)->exists()
                ? null
                : "No restaurant with id {$value}. Run this without arguments to see the ids.",

            'collection' => CuratedCollection::where('slug', $value)->exists()
                ? null
                : "No collection with slug '{$value}'."
                    .(CuratedCollection::count() === 0
                        ? ' There are no collections at all, so no banner can point at one yet.'
                        : ' Existing: '.CuratedCollection::pluck('slug')->implode(', ')),

            'cuisine' => Cuisine::where('slug', $value)->exists()
                ? null
                : "No cuisine with slug '{$value}'. Existing: ".Cuisine::pluck('slug')->implode(', '),

            'url' => str_starts_with($value, 'https://')
                ? null
                : 'A link has to start with https:// — a banner is rendered to every customer.',

            default => null,
        };
    }

    private function listBanners(): int
    {
        $banners = Banner::orderBy('placement')->orderBy('position')->get();

        if ($banners->isEmpty()) {
            $this->line('No banners.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'slot', 'sponsored', 'action', 'target exists', 'alt text', 'live'],
            $banners->map(fn (Banner $b) => [
                $b->id,
                $b->placement->value,
                $b->is_sponsored ? 'yes' : '',
                $b->action_type,
                $b->action_type === 'none'
                    ? '-'
                    : ($this->reject($b->action_type, (string) $b->action_value) === null ? 'yes' : 'NO'),
                (string) $b->alt_text,
                $b->is_active ? 'yes' : 'off',
            ])->all(),
        );

        $broken = $banners->filter(
            fn (Banner $b) => $b->action_type !== 'none'
                && $this->reject($b->action_type, (string) $b->action_value) !== null
        );

        if ($broken->isNotEmpty()) {
            $this->newLine();
            $this->warn($broken->count().' banner(s) point at something that does not exist.');
            $this->line('Each one is a tap that goes nowhere. Repoint it, or make it decorative:');
            $this->line('  php artisan nexmile:banner-action '.$broken->first()->id.' none');
        }

        return self::SUCCESS;
    }
}
