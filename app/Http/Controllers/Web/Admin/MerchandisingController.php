<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\BannerPlacement;
use App\Enums\KycStatus;
use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Models\Collection;
use App\Models\Cuisine;
use App\Models\Merchant;
use App\Services\Media\ImageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The customer home screen, edited by a person rather than by SQL.
 *
 * These tables were built so merchandising could change without an app
 * release. Without this screen they only moved the release from the Play Store
 * to a database client, which is worse: it needs an engineer, at night, with
 * production credentials.
 */
class MerchandisingController extends Controller
{
    /** Where a banner tap can go. Mirrors what the customer app routes. */
    private const ACTIONS = ['none', 'restaurant', 'collection', 'cuisine', 'url'];

    public function index(): View
    {
        /*
         * Seven days, because that is the unit a slot is sold in and the
         * question actually asked is "what did my week do". A lifetime total
         * flatters an old banner and tells a new one's owner nothing.
         */
        $week = now()->subDays(6)->toDateString();

        return view('admin.merchandising', [
            'banners' => Banner::with(['merchant:id,business_name', 'cuisine:id,name'])
                ->withSum(
                    ['stats as impressions_week' => fn ($q) => $q->where('day', '>=', $week)],
                    'impressions',
                )
                ->withSum(
                    ['stats as clicks_week' => fn ($q) => $q->where('day', '>=', $week)],
                    'clicks',
                )
                ->orderBy('placement')
                ->orderBy('position')
                ->get(),
            'placements' => BannerPlacement::cases(),
            'cuisines' => Cuisine::orderBy('position')->get(),
            'collections' => Collection::with('merchants:id,business_name')->orderBy('position')->get(),
            'restaurants' => Merchant::where('kyc_status', KycStatus::Verified->value)
                ->orderBy('business_name')
                ->get(['id', 'business_name']),
            'actions' => self::ACTIONS,
            'images' => app(ImageService::class),
        ]);
    }

    /**
     * What a banner's target has to be, per action type.
     *
     * All six banners on production were entered through this form with
     * `action_value` set to the literal string **"none"** — so a customer
     * tapping the carousel was sent to restaurant "none", cuisine "none" and
     * collection "none". Three of them pointed at collections when no
     * collection existed at all.
     *
     * The old rule was `string|max:255`, and "none" is a perfectly good
     * string. Validating against the thing it has to reference is the only
     * version of this rule that catches a dead tap at the moment somebody
     * creates one, rather than when a customer finds it.
     *
     * Which column each type references is the documented app contract, not
     * a choice made here: `restaurant` is an id, `collection` and `cuisine`
     * are slugs. See docs/HOME_SCREEN_V2.md.
     *
     * @return array<int, mixed>
     */
    private function actionValueRules(Request $request): array
    {
        $base = ['nullable', 'required_unless:action_type,none', 'string', 'max:255'];

        return match ((string) $request->input('action_type')) {
            'restaurant' => [...$base, 'exists:merchants,id'],
            'collection' => [...$base, 'exists:collections,slug'],
            'cuisine' => [...$base, 'exists:cuisines,slug'],

            // A banner is rendered full-bleed to every customer; a plain
            // http:// target on it is a downgrade nobody consented to.
            'url' => [...$base, 'url', 'starts_with:https://'],

            default => $base,
        };
    }

    /** @return array<string, string> */
    private function actionValueMessages(): array
    {
        return [
            'action_value.required_unless' => 'Choose what the banner opens, or set the action to "none".',
            'action_value.starts_with' => 'Links have to be https://, not http://.',
        ];
    }

    public function storeBanner(Request $request, ImageService $images): RedirectResponse
    {
        $data = $request->validate([
            // Animated GIF allowed here and only here — see config/media.php.
            'image' => ImageService::bannerRules(),
            'alt_text' => ['required', 'string', 'max:120', 'regex:/\p{L}/u', 'min:3'],
            'action_type' => ['required', Rule::in(self::ACTIONS)],

            /*
             * Required for every action except "none", and it has to point at
             * something that exists — see actionValueRules().
             */
            'action_value' => [...$this->actionValueRules($request)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'position' => ['nullable', 'integer', 'min:0'],

            /*
             * Which slot, and whether it was paid for.
             *
             * Optional, falling back to the home carousel — the same default
             * the column carries. A banner posted without a slot is the old
             * behaviour, and the old behaviour was always "the home
             * carousel"; requiring it here would break every caller to
             * express a preference the default already states.
             */
            'placement' => ['sometimes', Rule::in(BannerPlacement::values())],
            'is_sponsored' => ['sometimes', 'boolean'],

            // Who paid. Optional: most banners are our own merchandising.
            'merchant_id' => ['nullable', 'integer', 'exists:merchants,id'],

            // Narrows a category banner to one cuisine screen.
            'cuisine_id' => ['nullable', 'integer', 'exists:cuisines,id'],
        ], [
            'image.mimes' => 'Upload a JPG, PNG, WebP or animated GIF.',
            'alt_text.required' => 'Alt text is required — a screen reader has nothing else to announce.',
            'alt_text.regex' => 'Alt text has to describe the banner. "-" tells a blind customer nothing.',
            'alt_text.min' => 'Alt text has to describe the banner, in at least a few words.',
            'ends_at.after' => 'The end of a campaign has to come after its start.',
            'action_value.exists' => 'Nothing with that name or id exists, so the banner would be a dead tap.',
            'action_value.url' => 'A link action needs a full https:// address.',
        ] + $this->actionValueMessages());

        $placement = BannerPlacement::from($data['placement'] ?? BannerPlacement::HomeCarousel->value);

        /*
         * A cuisine on a placement that cannot use one would be a banner that
         * never appears: the home screen never knows which cuisine it is
         * showing, so the condition could not match. Dropped rather than
         * refused — the admin's intent is clear and the slot still works.
         */
        $cuisineId = $placement->acceptsCuisine() ? ($data['cuisine_id'] ?? null) : null;

        /*
         * The file is stored before the row exists.
         *
         * Creating the banner first with an empty path and attaching after
         * meant a failed upload left a permanent banner pointing at nothing —
         * active, inside its dates, and rendering as a hole in the carousel.
         * Now a failed write means no banner, which is the honest outcome.
         */
        $stored = $images->store('banners', $request->file('image'));

        Banner::create([
            'image_path' => $stored,
            'alt_text' => $data['alt_text'],
            'action_type' => $data['action_type'],
            'action_value' => $data['action_type'] === 'none' ? null : $data['action_value'],
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'position' => $data['position'] ?? 0,
            'placement' => $placement,
            'is_sponsored' => $request->boolean('is_sponsored'),
            'merchant_id' => $data['merchant_id'] ?? null,
            'cuisine_id' => $cuisineId,
        ]);

        return back()->with('status', 'Banner added.');
    }

    public function toggleBanner(Banner $banner): RedirectResponse
    {
        $banner->update(['is_active' => ! $banner->is_active]);

        return back()->with('status', $banner->is_active ? 'Banner switched on.' : 'Banner switched off.');
    }

    public function destroyBanner(Banner $banner, ImageService $images): RedirectResponse
    {
        // Drop the file too: an orphaned image is a bill nobody is watching.
        // purge, not detach — detach nulls the column first, and image_path is
        // NOT NULL, so it threw before it ever reached the delete.
        $images->purge($banner->image_path);
        $banner->delete();

        return back()->with('status', 'Banner removed.');
    }

    public function storeCuisine(Request $request, ImageService $images): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            /*
             * The slug is what a restaurant's `cuisines` list has to match and
             * what the app sends back as a filter, so it is lowercase and
             * hyphenated by rule rather than by whoever is typing.
             */
            'slug' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/', 'unique:cuisines,slug'],
            'image' => ['nullable', 'image', 'max:2048'],
            'position' => ['nullable', 'integer', 'min:0'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and hyphens — for example "south-indian".',
        ]);

        $cuisine = Cuisine::create([
            'slug' => $data['slug'],
            'name' => $data['name'],
            'position' => $data['position'] ?? 0,
        ]);

        if ($request->hasFile('image')) {
            $images->attach($cuisine, 'image_path', 'cuisines', $request->file('image'));
        }

        return back()->with('status', 'Cuisine added.');
    }

    /**
     * Add or replace a cuisine icon after the fact.
     *
     * The icon is optional at creation — a cuisine is useful for filtering
     * before anyone has drawn one. Without this, the only route to an icon was
     * deleting the cuisine and making it again, which breaks every restaurant
     * already filed under that slug.
     */
    public function uploadCuisineImage(Request $request, Cuisine $cuisine, ImageService $images): RedirectResponse
    {
        $request->validate(['image' => ImageService::rules()], ImageService::messages('image'));

        $images->attach($cuisine, 'image_path', 'cuisines', $request->file('image'));

        return back()->with('status', 'Cuisine icon saved.');
    }

    public function destroyCuisineImage(Cuisine $cuisine, ImageService $images): RedirectResponse
    {
        $images->detach($cuisine, 'image_path');

        return back()->with('status', 'Cuisine icon removed.');
    }

    /** Same gap on a collection tile, for the same reason. */
    public function uploadCollectionImage(Request $request, Collection $collection, ImageService $images): RedirectResponse
    {
        $request->validate(['image' => ImageService::rules()], ImageService::messages('image'));

        $images->attach($collection, 'banner_path', 'collections', $request->file('image'));

        return back()->with('status', 'Collection image saved.');
    }

    public function destroyCuisine(Cuisine $cuisine, ImageService $images): RedirectResponse
    {
        $images->purge($cuisine->image_path);
        $cuisine->delete();

        return back()->with('status', 'Cuisine removed.');
    }

    public function storeCollection(Request $request, ImageService $images): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9-]+$/', 'unique:collections,slug'],
            'subtitle' => ['nullable', 'string', 'max:160'],
            'image' => ['nullable', 'image', 'max:4096'],
            'position' => ['nullable', 'integer', 'min:0'],
            'show_on_home' => ['sometimes', 'boolean'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and hyphens — for example "under-250".',
        ]);

        $collection = Collection::create([
            'slug' => $data['slug'],
            'title' => $data['title'],
            'subtitle' => $data['subtitle'] ?? null,
            'position' => $data['position'] ?? 0,
            'show_on_home' => (bool) ($data['show_on_home'] ?? true),
        ]);

        if ($request->hasFile('image')) {
            $images->attach($collection, 'banner_path', 'collections', $request->file('image'));
        }

        return back()->with('status', 'Collection created.');
    }

    public function updateCollectionMerchants(Request $request, Collection $collection): RedirectResponse
    {
        $data = $request->validate([
            'merchant_ids' => ['nullable', 'array'],
            'merchant_ids.*' => ['integer', 'exists:merchants,id'],
        ]);

        /*
         * The order they were picked in is the order they appear. sync() with
         * pivot data in one call, so a reorder is not a delete and re-add that
         * empties the collection if the second half fails.
         */
        $ids = array_values($data['merchant_ids'] ?? []);

        $collection->merchants()->sync(
            array_combine($ids, array_map(fn ($i) => ['position' => $i], array_keys($ids)))
        );

        return back()->with('status', 'Collection updated.');
    }

    public function toggleCollection(Collection $collection): RedirectResponse
    {
        $collection->update(['is_active' => ! $collection->is_active]);

        return back()->with('status', $collection->is_active ? 'Collection switched on.' : 'Collection switched off.');
    }

    public function destroyCollection(Collection $collection, ImageService $images): RedirectResponse
    {
        $images->purge($collection->banner_path);
        $collection->delete();

        return back()->with('status', 'Collection removed.');
    }
}
