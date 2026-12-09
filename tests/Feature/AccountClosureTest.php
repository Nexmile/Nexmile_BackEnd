<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\FulfilmentType;
use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\RiderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Rider;
use App\Models\RiderPayout;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Closing an account.
 *
 * Google Play requires that this be possible from inside the app, which sets
 * the shape of the whole thing: the rules may refuse for a few minutes, never
 * indefinitely. Anything that could trap somebody in an app they want to leave
 * is a rule written wrongly, however good the reason sounds.
 *
 * The two that genuinely must refuse are a delivery in somebody's hands and
 * wages not yet paid. Both clear on their own.
 */
class AccountClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_customer_with_nothing_outstanding_can_close_their_account(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')->assertOk();

        // Soft deleted: past orders and invoices refer to this person, and tax
        // law needs them to survive somebody leaving the app.
        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_a_customer_with_an_order_on_its_way_is_refused_until_it_arrives(): void
    {
        $user = $this->customer();
        $this->orderFor($user, OrderStatus::PickedUp);

        Sanctum::actingAs($user);

        /*
         * Food is in transit to an address attached to this account, with a
         * rider about to stand at the door. Four hundred and nine, not four
         * twenty-two: nothing is wrong with the request, it conflicts with the
         * state of an order.
         */
        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('blockers.0.code', 'ORDER_IN_HAND');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'deleted_at' => null]);
    }

    public function test_a_delivered_order_is_no_obstacle(): void
    {
        $user = $this->customer();
        $this->orderFor($user, OrderStatus::Delivered, ['delivered_at' => now()->subHour()]);

        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')->assertOk();
        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_a_wallet_balance_is_reported_and_forfeited_but_never_blocks(): void
    {
        $user = $this->customer();
        Wallet::create(['user_id' => $user->id, 'balance' => 240.50]);

        Sanctum::actingAs($user);

        /*
         * Not a blocker, on purpose. The balance is closed-loop and cannot be
         * paid out to a bank account by design, so refusing over it would trap
         * somebody in the app for ₹240 they can never withdraw — and Play
         * requires that deletion be possible.
         *
         * Named in the response instead, so the app can confirm the loss on the
         * screen that asks rather than leaving it to a support ticket a week
         * later.
         */
        $this->getJson('/api/v1/profile/closure')
            ->assertOk()
            ->assertJsonPath('data.can_close', true)
            ->assertJsonPath('data.forfeited_wallet_balance', 240.5);

        $this->deleteJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('forfeited_wallet_balance', 240.5);
    }

    public function test_a_rider_carrying_a_delivery_is_refused(): void
    {
        [$user, $rider] = $this->rider();
        $order = $this->orderFor($this->customer(), OrderStatus::PickedUp);
        $order->forceFill(['rider_id' => $rider->id])->save();

        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('blockers.0.code', 'ORDER_IN_HAND');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'deleted_at' => null]);
    }

    public function test_a_rider_owed_an_unpaid_statement_is_refused_with_the_amount(): void
    {
        [$user, $rider] = $this->rider();

        RiderPayout::create([
            'rider_id' => $rider->id,
            'period_start' => now()->subDays(14)->toDateString(),
            'period_end' => now()->subDays(8)->toDateString(),
            'delivery_earnings' => 1240, 'referral_earnings' => 0, 'carried_in' => 0,
            'gross' => 1240, 'tds' => 0, 'tds_rate' => 0, 'tds_year_to_date' => 0,
            'net' => 1240,
            'status' => RiderPayout::PENDING,
        ]);

        Sanctum::actingAs($user);

        $body = $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('blockers.0.code', 'PAYOUT_OWED')
            ->json();

        /*
         * The figure is in the sentence because an app cannot word it. "You are
         * owed money" with no amount is not something anybody can act on, and
         * it is the sentence the app shows unchanged.
         */
        $this->assertStringContainsString('1,240.00', $body['message']);
    }

    public function test_a_rider_is_refused_for_deliveries_since_the_last_statement(): void
    {
        [$user, $rider] = $this->rider();

        // Paid up to last Sunday...
        RiderPayout::create([
            'rider_id' => $rider->id,
            'period_start' => now()->subDays(14)->toDateString(),
            'period_end' => now()->subDays(8)->toDateString(),
            'delivery_earnings' => 500, 'referral_earnings' => 0, 'carried_in' => 0,
            'gross' => 500, 'tds' => 0, 'tds_rate' => 0, 'tds_year_to_date' => 0,
            'net' => 500,
            'status' => RiderPayout::PAID,
            'paid_at' => now()->subDays(7),
        ]);

        // ...then worked three more days, which no statement covers yet. This
        // is where a rider who quits mid-week loses their money.
        $order = $this->orderFor($this->customer(), OrderStatus::Delivered, [
            'delivered_at' => now()->subDay(),
        ]);
        $order->forceFill(['rider_id' => $rider->id, 'rider_payout' => 90])->save();

        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('blockers.0.code', 'PAYOUT_OWED');
    }

    public function test_a_rider_already_paid_in_full_can_close(): void
    {
        [$user, $rider] = $this->rider();

        RiderPayout::create([
            'rider_id' => $rider->id,
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->toDateString(),
            'delivery_earnings' => 500, 'referral_earnings' => 0, 'carried_in' => 0,
            'gross' => 500, 'tds' => 0, 'tds_rate' => 0, 'tds_year_to_date' => 0,
            'net' => 500,
            'status' => RiderPayout::PAID,
            'paid_at' => now(),
        ]);

        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')->assertOk();
        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_closing_a_rider_account_takes_them_off_duty(): void
    {
        [$user, $rider] = $this->rider();

        $this->assertSame(RiderStatus::Available, $rider->duty_status);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/v1/profile')->assertOk();

        /*
         * Otherwise the dispatch board keeps offering orders to a rider who can
         * no longer sign in: it reads duty status and knows nothing about soft
         * deletes, so the offer rings on a dead phone and the order waits.
         */
        $this->assertSame(RiderStatus::Offline, $rider->fresh()->duty_status);
    }

    public function test_verified_kyc_documents_survive_the_account_closing(): void
    {
        [$user, $rider] = $this->rider();

        $document = $rider->kycDocuments()->create([
            'type' => 'driving_licence',
            'path' => 'kyc/riders/1/licence.jpg',
            'original_name' => 'licence.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 120_000,
            'disk' => 's3',
            'status' => DocumentStatus::Approved,
        ]);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/v1/profile')->assertOk();

        /*
         * Kept on purpose. A licence, PAN and bank proof are the evidence
         * behind payments already made to this person, and an audit asks for
         * them years later. The privacy policy states the retention period;
         * this request does not override it.
         */
        $this->assertDatabaseHas('kyc_documents', ['id' => $document->id]);
    }

    public function test_the_pre_check_explains_the_refusal_before_the_button_is_offered(): void
    {
        [$user, $rider] = $this->rider();
        $order = $this->orderFor($this->customer(), OrderStatus::PickedUp);
        $order->forceFill(['rider_id' => $rider->id])->save();

        Sanctum::actingAs($user);

        /*
         * Asked before the button is drawn, so the settings screen says why
         * rather than explaining it after somebody has tapped "delete my
         * account" and braced themselves for it.
         */
        $this->getJson('/api/v1/profile/closure')
            ->assertOk()
            ->assertJsonPath('data.can_close', false)
            ->assertJsonPath('data.blockers.0.code', 'ORDER_IN_HAND')
            // Said out loud: "delete my account" reads as "erase everything",
            // and for records of money that moved it is not.
            ->assertJsonCount(2, 'data.retained');
    }

    public function test_a_merchant_taking_orders_still_answers_422(): void
    {
        $user = $this->customer(UserRole::Merchant);
        Merchant::create([
            'user_id' => $user->id, 'business_name' => 'Open Kitchen', 'owner_name' => 'X',
            'address_line1' => '1 Road', 'city' => 'Madurai', 'pincode' => '625001',
            'is_accepting_orders' => true,
        ]);

        Sanctum::actingAs($user);

        // Shipped before these rules existed and pinned by a test of its own.
        // Not churned into a 409 as a side effect of adding rider rules.
        $this->deleteJson('/api/v1/profile')
            ->assertStatus(422)
            ->assertJsonPath('blockers.0.code', 'STOREFRONT_OPEN');
    }

    public function test_every_session_goes_immediately(): void
    {
        $user = $this->customer();
        $token = $user->createToken('phone')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/v1/profile')->assertOk();

        // The guarantee itself: there is no longer a row for that bearer token,
        // so nothing can present it successfully again.
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $user->id)->count());

        /*
         * The guard has to be forgotten before asking again.
         *
         * Laravel resolves the authenticated user once per container, and a
         * feature test reuses that container between calls — so without this
         * the second request answers from the user it already resolved and
         * returns 200 against a closed account. That is the test lying, not the
         * code: in production every request resolves the token afresh.
         */
        $this->app['auth']->forgetGuards();

        // Whatever else closing an account means, it means the phone in
        // somebody's hand stops working.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/profile')->assertUnauthorized();
    }

    /* ------------------------------------------------------------------ */

    private function customer(UserRole $role = UserRole::Customer): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => 'Closure Test '.$n,
            'phone' => '96000000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'email' => "closure{$n}@example.in",
            'password' => 'secret',
            'role' => $role,
            'status' => UserStatus::Active,
        ]);
    }

    /** @return array{0: User, 1: Rider} */
    private function rider(): array
    {
        $user = $this->customer(UserRole::Rider);

        $rider = $user->rider()->create([
            'full_name' => 'Selvam K',
            'vehicle_type' => 'motorcycle',
            'vehicle_number' => 'TN59XY'.random_int(1000, 9999),
            'kyc_status' => KycStatus::Verified,
            'kyc_verified_at' => now(),
            'driving_licence_expiry' => now()->addYear(),
            'insurance_expiry' => now()->addYear(),
            'duty_status' => RiderStatus::Available,
        ]);

        return [$user, $rider];
    }

    private function merchantFor(User $owner): Merchant
    {
        return Merchant::create([
            'user_id' => $owner->id,
            'business_name' => 'Ponnusamy Hotel',
            'owner_name' => 'Owner',
            'address_line1' => '1 Main Road',
            'city' => 'Madurai',
            'pincode' => '625001',
            'kyc_status' => KycStatus::Verified,
        ]);
    }

    private function orderFor(User $customer, OrderStatus $status, array $attributes = []): Order
    {
        static $n = 0;
        $n++;

        return Order::create(array_merge([
            'order_number' => 'NXCLOSE'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'user_id' => $customer->id,
            'merchant_id' => $this->merchantFor($this->customer(UserRole::Merchant))->id,
            'status' => $status,
            'fulfilment_type' => FulfilmentType::Delivery,
        ], $attributes));
    }
}
