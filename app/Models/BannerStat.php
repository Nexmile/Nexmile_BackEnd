<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many people saw a banner on one day, and how many tapped it.
 *
 * One row per banner per day. The alternative — a row per impression — is
 * what an ad platform stores because it bills per impression and every one
 * has to stand up to an audit. Nothing here is billed per impression, so a
 * counter answers the only question anybody asks: "did my slot do anything
 * last week?"
 *
 * **These numbers are not an invoice.** They are incremented by the customer
 * app, and an app can be made to say anything. For a flat weekly fee that is
 * fine — nobody gains by inflating a figure nobody is charged for. The day
 * a rupee depends on one of these counts is the day this needs server-side
 * validation and a real events pipeline. See docs/PROMOTIONS.md.
 */
class BannerStat extends Model
{
    protected $fillable = ['banner_id', 'day', 'impressions', 'clicks'];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'impressions' => 'integer',
            'clicks' => 'integer',
        ];
    }

    public function banner(): BelongsTo
    {
        return $this->belongsTo(Banner::class);
    }
}
