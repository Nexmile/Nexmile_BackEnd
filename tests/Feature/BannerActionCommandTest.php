<?php

namespace Tests\Feature;

use App\Enums\BannerPlacement;
use App\Models\Banner;
use App\Models\Collection as CuratedCollection;
use App\Models\Cuisine;
use App\Models\Merchant;
use App\Models\User;
use App\Enums\KycStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Repairing a banner whose tap goes nowhere.
 *
 * The admin screen has no edit for a banner, so this is the only way to fix
 * one without deleting it and uploading the image again.
 */
class BannerActionCommandTest extends TestCase
{
    use RefreshDatabase;

    private function banner(string $type, ?string $value, string $alt = 'A banner'): Banner
    {
        return Banner::create([
            'image_path' => 'banners/x.webp',
            'alt_text' => $alt,
            'action_type' => $type,
            'action_value' => $value,
            'placement' => BannerPlacement::HomeCarousel->value,
            'position' => 0,
            'is_active' => true,
        ]);
    }

    private function merchant(): Merchant
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner-banner@nexmile.in',
            'phone' => '9000000055', 'password' => 'x',
            'role' => UserRole::Merchant, 'status' => UserStatus::Active,
        ]);

        return Merchant::create([
            'user_id' => $owner->id, 'business_name' => 'Hotel Target', 'owner_name' => 'Owner',
            'address_line1' => '1 Main Road', 'city' => 'Madurai', 'pincode' => '625001',
            'latitude' => 9.9195, 'longitude' => 78.1193,
            'kyc_status' => KycStatus::Verified, 'is_accepting_orders' => true,
        ]);
    }

    public function test_the_live_bug_is_repairable(): void
    {
        // Exactly what is on production: a restaurant action whose value is
        // the word "none".
        $banner = $this->banner('restaurant', 'none');

        $this->artisan('nexmile:banner-action', ['banner' => $banner->id, 'type' => 'none'])
            ->assertExitCode(0);

        $banner->refresh();

        $this->assertSame('none', $banner->action_type);
        $this->assertNull($banner->action_value);
    }

    public function test_it_repoints_at_a_real_restaurant(): void
    {
        $banner = $this->banner('restaurant', 'none');
        $merchant = $this->merchant();

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'restaurant',
            'value' => (string) $merchant->id,
        ])->assertExitCode(0);

        $this->assertSame((string) $merchant->id, $banner->refresh()->action_value);
    }

    public function test_it_refuses_a_restaurant_that_does_not_exist(): void
    {
        $banner = $this->banner('restaurant', 'none');

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'restaurant',
            'value' => '99999',
        ])->assertExitCode(1);

        // Unchanged: a refusal must not half-apply.
        $this->assertSame('none', $banner->refresh()->action_value);
    }

    public function test_it_says_so_when_there_are_no_collections_at_all(): void
    {
        $banner = $this->banner('collection', 'none');

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'collection',
            'value' => 'under-250',
        ])
            ->expectsOutputToContain('no collections at all')
            ->assertExitCode(1);
    }

    public function test_a_cuisine_is_matched_by_slug_not_id(): void
    {
        $cuisine = Cuisine::create(['name' => 'Biryani', 'slug' => 'biryani']);
        $banner = $this->banner('cuisine', 'none');

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'cuisine',
            'value' => (string) $cuisine->id,
        ])->assertExitCode(1);

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'cuisine',
            'value' => 'biryani',
        ])->assertExitCode(0);

        $this->assertSame('biryani', $banner->refresh()->action_value);
    }

    public function test_a_collection_slug_that_exists_is_accepted(): void
    {
        CuratedCollection::create(['slug' => 'under-250', 'title' => 'Meals under 250']);
        $banner = $this->banner('collection', 'none');

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'collection',
            'value' => 'under-250',
        ])->assertExitCode(0);

        $this->assertSame('under-250', $banner->refresh()->action_value);
    }

    public function test_a_link_has_to_be_https(): void
    {
        $banner = $this->banner('none', null);

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'url',
            'value' => 'http://nexmile.in/riders',
        ])->assertExitCode(1);

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'url',
            'value' => 'https://nexmile.in/riders',
        ])->assertExitCode(0);
    }

    public function test_alt_text_can_be_replaced_at_the_same_time(): void
    {
        $banner = $this->banner('restaurant', 'none', '-');

        $this->artisan('nexmile:banner-action', [
            'banner' => $banner->id,
            'type' => 'none',
            '--alt' => 'Order from our newest kitchen',
        ])->assertExitCode(0);

        $this->assertSame('Order from our newest kitchen', $banner->refresh()->alt_text);
    }

    public function test_an_action_needs_a_target(): void
    {
        $banner = $this->banner('none', null);

        $this->artisan('nexmile:banner-action', ['banner' => $banner->id, 'type' => 'cuisine'])
            ->assertExitCode(1);
    }

    public function test_an_unknown_banner_is_an_error_not_a_silent_success(): void
    {
        $this->artisan('nexmile:banner-action', ['banner' => 4242, 'type' => 'none'])
            ->assertExitCode(1);
    }

    public function test_listing_names_the_banners_whose_taps_go_nowhere(): void
    {
        $this->banner('restaurant', 'none');
        $this->banner('cuisine', 'none');
        $this->banner('none', null);

        $this->artisan('nexmile:banner-action')
            ->expectsOutputToContain('2 banner(s) point at something that does not exist')
            ->assertExitCode(0);
    }
}
