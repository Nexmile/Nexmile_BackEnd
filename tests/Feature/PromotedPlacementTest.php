<?php

namespace Tests\Feature;

use App\Enums\BannerPlacement;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Banner;
use App\Models\BannerStat;
use App\Models\Cuisine;
use App\Models\User;
use App\Support\HomeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Promoted placements: banners on screens other than home, and the counts
 * that let somebody be told what their slot did.
 *
 * The feature exists to answer one commercial question — will a restaurant
 * pay for a slot — before any of the machinery for charging per impression is
 * built. So what is tested here is that a paid slot appears where it was sold
 * to appear, never where it was not, is labelled, and is counted honestly.
 */
class PromotedPlacementTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => 'Promo customer '.$n,
            'phone' => '90400000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'email' => "promo.customer{$n}@example.in",
            'password' => 'secret',
            'role' => UserRole::Customer,
            'status' => UserStatus::Active,
        ]);
    }

    private function banner(array $attributes = []): Banner
    {
        static $n = 0;
        $n++;

        return Banner::create(array_merge([
            'image_path' => 'banners/promo'.$n.'.jpg',
            'alt_text' => 'Promo '.$n,
            'action_type' => 'none',
            'position' => $n,
            'is_active' => true,
            'placement' => BannerPlacement::HomeCarousel,
        ], $attributes));
    }

    private function cuisine(string $slug): Cuisine
    {
        return Cuisine::create(['slug' => $slug, 'name' => ucfirst($slug), 'is_active' => true]);
    }

    // ------------------------------------------------------- the right slot

    public function test_a_banner_sold_for_one_slot_does_not_appear_in_another(): void
    {
        /*
         * The whole feature rests on this. A slot is sold as "the top of the
         * home screen" or "the biryani page"; a banner that leaks into other
         * screens is inventory given away, and one that leaks into home is
         * the slot somebody else paid more for.
         */
        $this->banner(['alt_text' => 'Search only', 'placement' => BannerPlacement::Search]);

        Sanctum::actingAs($this->customer());

        $search = $this->getJson('/api/v1/promotions?placement=search')->assertOk()->json('data');
        $home = $this->getJson('/api/v1/promotions?placement=home_carousel')->assertOk()->json('data');

        $this->assertSame(['Search only'], array_column($search, 'alt_text'));
        $this->assertSame([], $home);
    }

    public function test_a_category_banner_narrowed_to_one_cuisine_stays_there(): void
    {
        $biryani = $this->cuisine('biryani');
        $chinese = $this->cuisine('chinese');

        $this->banner([
            'alt_text' => 'Biryani week',
            'placement' => BannerPlacement::Category,
            'cuisine_id' => $biryani->id,
        ]);

        $this->banner([
            'alt_text' => 'Everything',
            'placement' => BannerPlacement::Category,
        ]);

        Sanctum::actingAs($this->customer());

        $onBiryani = $this->getJson('/api/v1/promotions?placement=category&cuisine=biryani')
            ->assertOk()->json('data');

        $onChinese = $this->getJson('/api/v1/promotions?placement=category&cuisine=chinese')
            ->assertOk()->json('data');

        /*
         * The unscoped banner appears on both. That is the point of a null
         * cuisine, and it is why the scope is two conditions rather than an
         * equality: a plain `where cuisine_id = x` would hide every house
         * banner the moment one restaurant bought one category.
         */
        $this->assertEqualsCanonicalizing(['Biryani week', 'Everything'], array_column($onBiryani, 'alt_text'));
        $this->assertSame(['Everything'], array_column($onChinese, 'alt_text'));
    }

    public function test_an_unknown_cuisine_still_returns_the_unscoped_banners(): void
    {
        /*
         * A cuisine renamed or retired while somebody had the screen open.
         * An error would blank a working screen over merchandising.
         */
        $this->banner(['alt_text' => 'Everything', 'placement' => BannerPlacement::Category]);

        Sanctum::actingAs($this->customer());

        $this->getJson('/api/v1/promotions?placement=category&cuisine=no-such-thing')
            ->assertOk()
            ->assertJsonPath('data.0.alt_text', 'Everything');
    }

    public function test_an_unknown_placement_is_refused(): void
    {
        Sanctum::actingAs($this->customer());

        $this->getJson('/api/v1/promotions?placement=inbox')->assertStatus(422);
    }

    public function test_promotions_need_a_signed_in_customer(): void
    {
        $this->getJson('/api/v1/promotions?placement=search')->assertStatus(401);
    }

    // --------------------------------------------------------- the label

    public function test_every_banner_says_whether_it_was_paid_for(): void
    {
        /*
         * Sent on both, including false. An app that had to infer "sponsored"
         * from a missing field would eventually infer it wrongly, and the
         * failure mode is an unlabelled paid placement — which is an
         * advertising-standards problem, not a cosmetic one.
         */
        $this->banner(['alt_text' => 'Paid', 'placement' => BannerPlacement::Search, 'is_sponsored' => true]);
        $this->banner(['alt_text' => 'House', 'placement' => BannerPlacement::Search, 'position' => 99]);

        Sanctum::actingAs($this->customer());

        $items = $this->getJson('/api/v1/promotions?placement=search')->assertOk()->json('data');

        $this->assertTrue(collect($items)->firstWhere('alt_text', 'Paid')['sponsored']);
        $this->assertFalse(collect($items)->firstWhere('alt_text', 'House')['sponsored']);
    }

    public function test_the_home_screen_also_says_whether_a_banner_was_paid_for(): void
    {
        $this->banner(['alt_text' => 'Paid', 'is_sponsored' => true]);

        Sanctum::actingAs($this->customer());

        $response = $this->getJson('/api/v1/home?latitude=9.9195&longitude=78.1193')->assertOk();

        $banners = collect($response->json('data.sections'))->firstWhere('type', 'banners');

        $this->assertNotNull($banners);
        $this->assertTrue($banners['items'][0]['sponsored']);
    }

    public function test_a_banner_for_another_screen_never_reaches_the_home_carousel(): void
    {
        $this->banner(['alt_text' => 'Category only', 'placement' => BannerPlacement::Category]);
        $this->banner(['alt_text' => 'Top of home', 'placement' => BannerPlacement::HomeTop]);

        Sanctum::actingAs($this->customer());

        $sections = collect(
            $this->getJson('/api/v1/home?latitude=9.9195&longitude=78.1193')->assertOk()->json('data.sections')
        );

        $this->assertNull($sections->firstWhere('type', 'banners'), 'the carousel showed another slot');

        $top = $sections->firstWhere('type', 'banner_top');
        $this->assertNotNull($top, 'the home_top slot was not served');
        $this->assertSame('Top of home', $top['items'][0]['alt_text']);
    }

    // ------------------------------------------------------------ counting

    public function test_seeing_a_banner_is_counted_once_per_screen(): void
    {
        $a = $this->banner(['placement' => BannerPlacement::Search]);
        $b = $this->banner(['placement' => BannerPlacement::Search]);

        Sanctum::actingAs($this->customer());

        /*
         * The same id twice is one impression: a customer saw it once,
         * whatever the layout did with it.
         */
        $this->postJson('/api/v1/promotions/impressions', [
            'banner_ids' => [$a->id, $b->id, $a->id],
        ])->assertStatus(202)->assertJsonPath('data.counted', 2);

        $this->assertSame(1, BannerStat::where('banner_id', $a->id)->value('impressions'));
        $this->assertSame(1, BannerStat::where('banner_id', $b->id)->value('impressions'));
    }

    public function test_counts_accumulate_into_one_row_per_day(): void
    {
        $banner = $this->banner(['placement' => BannerPlacement::Search]);

        Sanctum::actingAs($this->customer());

        foreach (range(1, 3) as $ignored) {
            $this->postJson('/api/v1/promotions/impressions', ['banner_ids' => [$banner->id]])
                ->assertStatus(202);
        }

        $this->postJson("/api/v1/promotions/{$banner->id}/click")
            ->assertStatus(202)
            ->assertJsonPath('data.counted', true);

        $this->assertSame(1, BannerStat::where('banner_id', $banner->id)->count());

        $row = BannerStat::where('banner_id', $banner->id)->first();
        $this->assertSame(3, $row->impressions);
        $this->assertSame(1, $row->clicks);
    }

    public function test_a_banner_that_could_not_have_been_on_screen_is_not_counted(): void
    {
        /*
         * The one piece of validation worth having while these numbers are
         * free. A switched-off banner cannot have been drawn, so counting it
         * would inflate the only figure a restaurant is shown.
         */
        $off = $this->banner(['placement' => BannerPlacement::Search, 'is_active' => false]);

        Sanctum::actingAs($this->customer());

        $this->postJson('/api/v1/promotions/impressions', ['banner_ids' => [$off->id]])
            ->assertStatus(202)
            ->assertJsonPath('data.counted', 0);

        $this->postJson("/api/v1/promotions/{$off->id}/click")
            ->assertStatus(202)
            ->assertJsonPath('data.counted', false);

        $this->assertSame(0, BannerStat::count());
    }

    public function test_an_expired_banner_is_not_counted_either(): void
    {
        $expired = $this->banner([
            'placement' => BannerPlacement::Search,
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($this->customer());

        $this->postJson('/api/v1/promotions/impressions', ['banner_ids' => [$expired->id]])
            ->assertStatus(202)
            ->assertJsonPath('data.counted', 0);

        $this->assertSame(0, BannerStat::count());
    }

    public function test_a_tracking_call_never_hands_the_app_an_error(): void
    {
        /*
         * 202 for a banner that does not exist at all. Nobody's dinner should
         * depend on a count, and an app that has to handle a 404 from
         * tracking will eventually show somebody a failure over one.
         */
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/v1/promotions/999999/click')
            ->assertStatus(202)
            ->assertJsonPath('data.counted', false);
    }

    public function test_an_absurd_number_of_impressions_is_capped(): void
    {
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/v1/promotions/impressions', [
            'banner_ids' => range(1, 500),
        ])->assertStatus(422);
    }

    // ------------------------------------------------------------- caching

    public function test_an_admin_edit_is_not_hidden_behind_the_cache(): void
    {
        /*
         * Placements are cached per slot, which is a list nobody can
         * enumerate to clear. The version in the key is what retires all of
         * them at once — without it an admin switching a banner off would
         * watch it keep serving and reasonably conclude the switch is broken.
         */
        $banner = $this->banner(['alt_text' => 'First', 'placement' => BannerPlacement::Search]);

        Sanctum::actingAs($this->customer());

        $this->getJson('/api/v1/promotions?placement=search')
            ->assertOk()
            ->assertJsonPath('data.0.alt_text', 'First');

        $before = HomeCache::version();

        $banner->update(['is_active' => false]);

        $this->assertGreaterThan($before, HomeCache::version(), 'saving a banner did not bump the version');

        $this->getJson('/api/v1/promotions?placement=search')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
