<?php

namespace App\Services\Promotions;

use App\Enums\BannerPlacement;
use App\Models\Banner;
use App\Models\BannerStat;
use App\Services\Media\ImageService;
use App\Support\HomeCache;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/**
 * Which banners fill a slot, and how many people saw them.
 *
 * The whole promoted-placement feature is this class, one enum and two
 * columns. There is no campaign, no bid, no budget and no invoice, because a
 * restaurant paying a flat weekly fee for the top slot needs none of them —
 * and an auction built before anyone has paid a rupee is machinery built for
 * demand that may never arrive. docs/PROMOTIONS.md says what it would take
 * to turn this into the other thing.
 */
class PromotionService
{
    public function __construct(protected ImageService $images) {}

    /**
     * The banners for one slot, ready to send.
     *
     * Cached per slot and cuisine. The answer is identical for every customer
     * — merchandising is not personalised here — so a cache miss costs one
     * query for everybody rather than one per person.
     *
     * @return list<array<string, mixed>>
     */
    public function forPlacement(BannerPlacement $placement, ?int $cuisineId = null): array
    {
        if (! $placement->acceptsCuisine()) {
            $cuisineId = null;
        }

        $key = sprintf(
            'promotions.v%d.%s.%s',
            HomeCache::version(),
            $placement->value,
            $cuisineId ?? 'all',
        );

        return Cache::remember(
            $key,
            now()->addSeconds((int) config('promotions.cache_seconds')),
            fn () => $this->read($placement, $cuisineId),
        );
    }

    /**
     * Count a screenful of banners as seen.
     *
     * Ids the app reports, filtered to banners that are actually live. A
     * banner switched off an hour ago cannot have been on a screen, and
     * counting it would inflate the one number a restaurant is shown.
     *
     * @param  list<int>  $ids
     * @return int how many were counted
     */
    public function recordImpressions(array $ids): int
    {
        /*
         * Deduplicated first. One screen that draws the same banner twice is
         * one impression: a customer saw it once, whatever the layout did.
         */
        $ids = array_slice(
            array_unique(array_filter($ids, fn ($id) => is_int($id) && $id > 0)),
            0,
            (int) config('promotions.max_impressions_per_request'),
        );

        if ($ids === []) {
            return 0;
        }

        $live = Banner::live()->whereIn('id', $ids)->pluck('id');

        foreach ($live as $id) {
            $this->bump((int) $id, 'impressions');
        }

        return $live->count();
    }

    /** Count a tap. False when the banner is not one that could have been shown. */
    public function recordClick(int $id): bool
    {
        if (Banner::countable($id) === null) {
            return false;
        }

        $this->bump($id, 'clicks');

        return true;
    }

    /**
     * Add one to today's counter, creating the day's row if it is the first.
     *
     * Written as increment-then-create rather than find-then-write: two
     * customers tapping the same banner in the same millisecond is the
     * ordinary case on a busy evening, and a read followed by a write loses
     * one of them. The unique key on (banner_id, day) settles the race, and
     * the loser of it increments the row the winner just made.
     */
    protected function bump(int $bannerId, string $column): void
    {
        $day = now()->toDateString();

        /*
         * whereDate, not a plain equality. The `date` cast hands Eloquent a
         * Carbon, which persists through the model's datetime format — so the
         * column holds `2026-12-10 00:00:00` while the value being matched is
         * `2026-12-10`. A plain `where` misses every time: the first call
         * creates the row, every later one fails to find it, collides on the
         * unique key, and the count sits at one for ever while looking
         * perfectly healthy.
         */
        $updated = BannerStat::where('banner_id', $bannerId)
            ->whereDate('day', $day)
            ->increment($column);

        if ($updated > 0) {
            return;
        }

        try {
            BannerStat::create([
                'banner_id' => $bannerId,
                'day' => $day,
                'impressions' => $column === 'impressions' ? 1 : 0,
                'clicks' => $column === 'clicks' ? 1 : 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Somebody else created today's row between the two statements.
            BannerStat::where('banner_id', $bannerId)->whereDate('day', $day)->increment($column);
        }
    }

    /** @return list<array<string, mixed>> */
    protected function read(BannerPlacement $placement, ?int $cuisineId): array
    {
        return Banner::forPlacement($placement, $cuisineId)
            ->take((int) config('promotions.per_placement'))
            ->get()
            ->map(fn (Banner $b) => [
                'id' => $b->id,
                'image_url' => $this->images->url($b->image_path),
                'alt_text' => $b->alt_text,
                'placement' => $b->placement->value,

                /*
                 * The app must draw a "Sponsored" label when this is true.
                 * Undisclosed paid placement is an advertising-standards
                 * problem in India, so this field is a requirement rather
                 * than a hint, and it is sent for every banner — including
                 * false — so the app never has to infer it from absence.
                 */
                'sponsored' => $b->is_sponsored,

                'action' => array_filter([
                    'type' => $b->action_type,
                    'value' => $b->action_value,
                ], fn ($v) => $v !== null),
            ])
            ->values()
            ->all();
    }
}
