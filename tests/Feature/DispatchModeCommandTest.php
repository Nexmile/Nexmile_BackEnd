<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * nexmile:dispatch-mode — the push dispatch rollout tool.
 *
 * The command exists so push can be switched on one restaurant at a time
 * rather than everywhere at once, which makes the mistakes it refuses to make
 * the point of it: setting the wrong kitchen mid-service would send offers for
 * orders no rider is expecting.
 */
class DispatchModeCommandTest extends TestCase
{
    use RefreshDatabase;

    private function shop(string $name): Merchant
    {
        static $n = 0;
        $n++;

        $user = User::create([
            'name' => $name.' owner',
            'phone' => '98880000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'email' => 'shop'.$n.'@example.in',
            'password' => 'secret',
            'role' => UserRole::Merchant,
            'status' => UserStatus::Active,
        ]);

        return Merchant::create([
            'user_id' => $user->id,
            'business_name' => $name,
            'owner_name' => $name.' owner',
            'business_phone' => $user->phone,
            'address_line1' => '1 Street',
            'city' => 'Madurai',
            'state' => 'Tamil Nadu',
            'pincode' => '625001',
            'latitude' => 9.9252,
            'longitude' => 78.1198,
        ]);
    }

    public function test_it_moves_one_restaurant_to_push(): void
    {
        config(['dispatch.mode' => 'board']);

        $shop = $this->shop('Nowsin Biriyani');

        $this->artisan('nexmile:dispatch-mode', ['merchant' => $shop->id, 'mode' => 'push'])
            ->assertExitCode(0);

        $this->assertSame('push', $shop->fresh()->dispatch_mode);
    }

    public function test_default_clears_the_setting_rather_than_writing_board(): void
    {
        /*
         * The distinction the whole column rests on. A restaurant put back on
         * 'default' must follow DISPATCH_MODE when it next changes; one
         * written as 'board' would stay on the board for ever and nobody
         * would know why.
         */
        config(['dispatch.mode' => 'board']);

        $shop = $this->shop('Hotel Vasanth');
        $shop->forceFill(['dispatch_mode' => 'push'])->save();

        $this->artisan('nexmile:dispatch-mode', ['merchant' => $shop->id, 'mode' => 'default'])
            ->assertExitCode(0);

        $this->assertNull($shop->fresh()->dispatch_mode);
    }

    public function test_it_finds_a_restaurant_by_name(): void
    {
        $shop = $this->shop('Nowsin Biriyani');

        $this->artisan('nexmile:dispatch-mode', ['merchant' => 'nowsin', 'mode' => 'push'])
            ->assertExitCode(0);

        $this->assertSame('push', $shop->fresh()->dispatch_mode);
    }

    public function test_an_ambiguous_name_changes_nothing(): void
    {
        /*
         * Two kitchens with similar names is the ordinary case in a town, and
         * guessing between them during a rollout is how the wrong restaurant
         * ends up on an untested dispatch path.
         */
        $a = $this->shop('Madurai Mess');
        $b = $this->shop('Madurai Mess Annexe');

        $this->artisan('nexmile:dispatch-mode', ['merchant' => 'Madurai Mess', 'mode' => 'push'])
            ->expectsOutputToContain('matches 2 restaurants')
            ->assertExitCode(1);

        $this->assertNull($a->fresh()->dispatch_mode);
        $this->assertNull($b->fresh()->dispatch_mode);
    }

    public function test_an_unknown_mode_changes_nothing(): void
    {
        $shop = $this->shop('Nowsin Biriyani');

        $this->artisan('nexmile:dispatch-mode', ['merchant' => $shop->id, 'mode' => 'pushh'])
            ->assertExitCode(1);

        $this->assertNull($shop->fresh()->dispatch_mode);
    }

    public function test_an_unknown_restaurant_changes_nothing(): void
    {
        $this->artisan('nexmile:dispatch-mode', ['merchant' => '999999', 'mode' => 'push'])
            ->expectsOutputToContain('No merchant with id 999999')
            ->assertExitCode(1);
    }

    public function test_it_lists_what_is_set_individually(): void
    {
        config(['dispatch.mode' => 'board']);

        $shop = $this->shop('Nowsin Biriyani');
        $shop->forceFill(['dispatch_mode' => 'push'])->save();

        $this->shop('Hotel Vasanth');

        $this->artisan('nexmile:dispatch-mode')
            ->expectsOutputToContain('Nowsin Biriyani')
            ->assertExitCode(0);
    }

    public function test_switching_a_restaurant_to_push_warns_about_the_queue_worker(): void
    {
        /*
         * Push with no worker is the one way to make an order disappear: the
         * first wave goes out, every timeout is a delayed job that never
         * runs, and the order sits in "finding a delivery partner" with
         * nobody looking at it. Said at the moment somebody turns it on,
         * rather than in a document they read last month.
         */
        $shop = $this->shop('Nowsin Biriyani');

        $this->artisan('nexmile:dispatch-mode', ['merchant' => $shop->id, 'mode' => 'push'])
            ->expectsOutputToContain('nexmile-worker')
            ->assertExitCode(0);
    }
}
