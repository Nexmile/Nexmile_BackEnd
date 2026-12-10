<?php

namespace App\Models;

use App\Enums\BannerPlacement;
use App\Models\Concerns\ClearsHomeCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A merchandising slide: the home carousel, a category screen, search. */
class Banner extends Model
{
    use ClearsHomeCache;

    protected $fillable = [
        'image_path', 'alt_text', 'action_type', 'action_value',
        'starts_at', 'ends_at', 'position', 'is_active',
        'placement', 'is_sponsored', 'merchant_id', 'cuisine_id',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
            'is_sponsored' => 'boolean',
            'position' => 'integer',
            'placement' => BannerPlacement::class,
        ];
    }

    /** The restaurant that paid for the slot. Null for our own merchandising. */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** The cuisine screen this is narrowed to, if any. */
    public function cuisine(): BelongsTo
    {
        return $this->belongsTo(Cuisine::class);
    }

    /** @return HasMany<BannerStat, $this> */
    public function stats(): HasMany
    {
        return $this->hasMany(BannerStat::class);
    }

    /** Switched on, and inside its campaign window if it has one. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            /*
             * A banner with no stored image renders as a hole in the
             * carousel. Rows like that exist from before attach() started
             * failing loudly, so the scope skips them rather than trusting
             * that none were ever created.
             */
            ->whereNotNull('image_path')
            ->where('image_path', '!=', '')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderBy('position');
    }

    /**
     * Live, in one slot, on one screen.
     *
     * A null `$cuisineId` is the customer browsing a screen with no cuisine —
     * search, or all categories at once. It must still show the banners that
     * were not narrowed to a cuisine, which is why this is two conditions
     * rather than a plain equality.
     */
    public function scopeForPlacement(
        Builder $query,
        BannerPlacement $placement,
        ?int $cuisineId = null,
    ): Builder {
        return $query->live()
            ->where('placement', $placement->value)
            ->where(fn ($q) => $q
                ->whereNull('cuisine_id')
                ->when($cuisineId !== null, fn ($w) => $w->orWhere('cuisine_id', $cuisineId)));
    }

    /**
     * A banner a customer could actually have been shown right now.
     *
     * Asked before counting an impression or a click. The app reports what it
     * drew, and a banner switched off an hour ago cannot have been drawn —
     * counting it would quietly inflate the one number a restaurant is shown.
     */
    public static function countable(int $id): ?self
    {
        return static::live()->whereKey($id)->first();
    }
}
