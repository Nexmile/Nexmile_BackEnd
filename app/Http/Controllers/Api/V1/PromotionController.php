<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BannerPlacement;
use App\Http\Controllers\Controller;
use App\Models\Cuisine;
use App\Services\Promotions\PromotionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Promoted placements: the banners on screens other than home.
 *
 * One endpoint the app asks per screen it opens, rather than an ad call
 * embedded in every existing response. That is a deliberate trade: it costs
 * one extra request per screen, and it lets the app adopt slots one at a time
 * without every other endpoint changing shape underneath it.
 *
 * The home screen keeps serving its own banners inside `GET /home`, because
 * they were already there and a second call to draw the screen the customer
 * opened first is the one request worth not making.
 */
class PromotionController extends Controller
{
    public function __construct(protected PromotionService $promotions) {}

    /**
     * Banners for one slot
     *
     * `placement` is one of `home_top`, `home_carousel`, `category`,
     * `search`. On `category`, pass the `cuisine` slug the customer is
     * looking at and the answer includes both that cuisine's banners and the
     * ones not narrowed to any cuisine.
     *
     * Every item carries `sponsored`. When it is true the app **must** draw a
     * Sponsored label — that is an advertising-standards requirement, not a
     * styling choice.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'placement' => ['required', 'string', 'in:'.implode(',', BannerPlacement::values())],
            'cuisine' => ['sometimes', 'string', 'max:40'],
        ]);

        $placement = BannerPlacement::from($data['placement']);

        /*
         * By slug, because that is what the app already holds — the home
         * screen hands it cuisine slugs, never ids. An unknown slug is not an
         * error: it means a cuisine was renamed or retired while somebody had
         * the screen open, and the honest answer is the unscoped banners.
         */
        $cuisineId = isset($data['cuisine'])
            ? Cuisine::where('slug', $data['cuisine'])->value('id')
            : null;

        return response()->json([
            'data' => $this->promotions->forPlacement($placement, $cuisineId),
        ]);
    }

    /**
     * Count banners as seen
     *
     * Send the ids the screen actually drew, once per screen — not once per
     * frame, and not for a banner scrolled past off-screen.
     *
     * Always 202, even when nothing was counted. A tracking call must never
     * give the app an error to handle: nobody's dinner should depend on it.
     */
    public function impressions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'banner_ids' => ['required', 'array', 'max:'.(int) config('promotions.max_impressions_per_request')],
            'banner_ids.*' => ['integer', 'min:1'],
        ]);

        $counted = $this->promotions->recordImpressions(
            array_map('intval', $data['banner_ids']),
        );

        return response()->json(['data' => ['counted' => $counted]], 202);
    }

    /**
     * Count a tap
     *
     * Send it as the app opens the destination, not instead of opening it.
     */
    public function click(int $banner): JsonResponse
    {
        return response()->json([
            'data' => ['counted' => $this->promotions->recordClick($banner)],
        ], 202);
    }
}
