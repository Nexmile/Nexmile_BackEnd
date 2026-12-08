<?php

namespace Tests\Feature;

use App\Contracts\PushSender;
use App\Enums\ChatSender;
use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\RiderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Address;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\Rider;
use App\Models\User;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The chat between a customer and the person bringing their food.
 *
 * Two things are being protected here, and neither is "can two people send
 * strings to each other". The first is that a quick reply crosses the wire as a
 * **code**, so a rider's Hindi and a customer's Tamil are the same message read
 * two ways — the moment a sentence is stored instead, the feature is
 * monolingual and nobody notices until a customer complains. The second is that
 * a rider who takes over a released order must not be handed the previous
 * rider's conversation about a stranger's front door.
 */
class OrderChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_is_disabled_until_a_rider_is_assigned(): void
    {
        [$order, , $customer] = $this->orderWithoutRider();

        Sanctum::actingAs($customer);

        $chat = $this->getJson("/api/v1/orders/{$order->id}/track")
            ->assertOk()->json('data.chat');

        /*
         * The whole feature hangs off this object. False here and both apps
         * show what they showed before chat existed — which is why it can be
         * switched on from the server rather than in a release.
         */
        $this->assertFalse($chat['enabled']);
        $this->assertFalse($chat['can_send']);
        $this->assertSame(0, $chat['unread']);
    }

    public function test_chat_opens_the_moment_a_rider_takes_the_order(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);

        $chat = $this->getJson("/api/v1/orders/{$order->id}/track")
            ->assertOk()->json('data.chat');

        $this->assertTrue($chat['enabled']);
        $this->assertTrue($chat['can_send']);
    }

    public function test_a_quick_reply_travels_as_a_code_not_a_sentence(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        Sanctum::actingAs($rider->user);

        $sent = $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", [
            // What a Hindi-speaking rider's app would send: its own wording,
            // plus the code that actually carries the meaning.
            'body' => 'आपका ऑर्डर लेकर पहुँच गए हैं।',
            'quick_reply' => 'arrived',
        ])->assertCreated()->json('data');

        $this->assertSame('arrived', $sent['quick_reply']);
        $this->assertSame('rider', $sent['sender']);

        /*
         * The point of the whole design: the customer receives the code, so
         * their app renders Tamil. The Hindi sentence rides along only as a
         * fallback for an app that does not know the code and for the support
         * agent reading a transcript later.
         */
        Sanctum::actingAs($customer);

        $message = $this->getJson("/api/v1/orders/{$order->id}/chat/messages")
            ->assertOk()->json('data.0');

        $this->assertSame('arrived', $message['quick_reply']);
        $this->assertSame('आपका ऑर्डर लेकर पहुँच गए हैं।', $message['body']);
    }

    public function test_an_unknown_quick_reply_code_is_refused_rather_than_stored(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);

        /*
         * A typo in an app build has to fail at the sender. Stored, it would
         * arrive as a bubble the other app cannot render and there would be
         * nothing in the database to explain the blank.
         */
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => 'Leave it at the door',
            'quick_reply' => 'leev_at_dor',
        ])->assertStatus(422)->assertJsonValidationErrors('quick_reply');

        // And a rider code is not a customer code: each side has its own set.
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => 'I have arrived',
            'quick_reply' => 'arrived',
        ])->assertStatus(422)->assertJsonValidationErrors('quick_reply');

        $this->assertSame(0, OrderMessage::count());
    }

    public function test_typed_messages_travel_both_ways(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => 'Flat 3B, second floor',
        ])->assertCreated();

        Sanctum::actingAs($rider->user);
        $thread = $this->getJson("/api/v1/rider/orders/{$order->id}/chat/messages")
            ->assertOk();

        $thread->assertJsonPath('data.0.body', 'Flat 3B, second floor');
        $thread->assertJsonPath('data.0.sender', 'customer');
        $thread->assertJsonPath('data.0.quick_reply', null);

        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", [
            'body' => 'Coming up now',
        ])->assertCreated();

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->id}/chat/messages")
            ->assertOk()
            ->assertJsonPath('data.1.body', 'Coming up now')
            ->assertJsonPath('data.1.sender', 'rider');
    }

    public function test_the_unread_badge_appears_and_clears_when_the_thread_is_opened(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        Sanctum::actingAs($rider->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'On my way'])->assertCreated();
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'At the gate'])->assertCreated();

        Sanctum::actingAs($customer);

        // The badge the customer sees on the Message button, from the poll they
        // are already making.
        $this->getJson("/api/v1/orders/{$order->id}/track")
            ->assertOk()->assertJsonPath('data.chat.unread', 2);

        // Opening the thread is what marks them read. There is no second call
        // for it: a phone polling every four seconds does not need two.
        $this->getJson("/api/v1/orders/{$order->id}/chat/messages")->assertOk();

        $this->getJson("/api/v1/orders/{$order->id}/track")
            ->assertOk()->assertJsonPath('data.chat.unread', 0);
    }

    public function test_a_riders_own_messages_do_not_count_against_their_badge(): void
    {
        [$order, $rider] = $this->assignedOrder();

        Sanctum::actingAs($rider->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'On my way'])->assertCreated();

        $this->getJson("/api/v1/rider/orders/{$order->id}")
            ->assertOk()->assertJsonPath('data.chat.unread', 0);
    }

    public function test_seen_is_reported_once_the_other_side_opens_the_thread(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);
        $id = $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => 'Please ring the bell',
        ])->assertCreated()->json('data.id');

        /*
         * Null rather than false before the rider has looked. The app shows
         * nothing at all for null — a delivery partner riding a motorcycle has
         * not snubbed anybody, and "unseen" reads like an accusation.
         */
        $this->getJson("/api/v1/orders/{$order->id}/chat/messages")
            ->assertOk()->assertJsonPath('meta.read_up_to_id', null);

        Sanctum::actingAs($rider->user);
        $this->getJson("/api/v1/rider/orders/{$order->id}/chat/messages")->assertOk();

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->id}/chat/messages")
            ->assertOk()->assertJsonPath('meta.read_up_to_id', $id);
    }

    public function test_a_retry_with_the_same_client_id_is_stored_once(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);

        $payload = [
            'body' => 'Flat 3B, second floor',
            'client_id' => 'c1f0a3d2-0000-4000-8000-000000000001',
        ];

        $first = $this->postJson("/api/v1/orders/{$order->id}/chat/messages", $payload)
            ->assertCreated()->json('data.id');

        /*
         * The same request again, which is what a phone on a Tier-3 network
         * does when it loses the response rather than the request. The answer
         * has to be the original message: a second bubble is the bug the
         * `client_id` exists to prevent.
         */
        $second = $this->postJson("/api/v1/orders/{$order->id}/chat/messages", $payload)
            ->assertCreated()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, OrderMessage::count());
    }

    public function test_messages_without_a_client_id_are_never_collapsed_together(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);

        // Two deliberate sends from an app that does not send client_id. The
        // unique index must tolerate repeated nulls or an older build can only
        // ever say one thing per order.
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'Hello'])->assertCreated();
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'Are you close?'])->assertCreated();

        $this->assertSame(2, OrderMessage::count());
    }

    public function test_after_id_returns_only_what_is_new(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        Sanctum::actingAs($rider->user);
        $first = $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'On my way'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'At the gate'])->assertCreated();

        Sanctum::actingAs($customer);

        $new = $this->getJson("/api/v1/orders/{$order->id}/chat/messages?after_id={$first}")
            ->assertOk()->json('data');

        $this->assertCount(1, $new);
        $this->assertSame('At the gate', $new[0]['body']);
    }

    public function test_the_thread_closes_an_hour_after_delivery(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        // Delivered fifty-nine minutes ago: the argument that needs a chat most
        // starts *after* the app says delivered, so it is still open.
        $order->forceFill([
            'status' => OrderStatus::Delivered,
            'delivered_at' => now()->subMinutes(59),
        ])->save();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'It never arrived'])
            ->assertCreated();

        $order->forceFill(['delivered_at' => now()->subMinutes(61)])->save();

        $this->getJson("/api/v1/orders/{$order->id}/track")
            ->assertOk()
            // Still enabled: the history stays readable forever. Only sending
            // stops, and the apps show "this chat has closed" over it.
            ->assertJsonPath('data.chat.enabled', true)
            ->assertJsonPath('data.chat.can_send', false);

        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'Hello?'])
            ->assertStatus(409);

        Sanctum::actingAs($rider->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'Sorry'])
            ->assertStatus(409);
    }

    public function test_a_cancelled_order_closes_on_the_cancellation(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        $order->forceFill([
            'status' => OrderStatus::Cancelled,
            'cancelled_at' => now()->subMinutes(61),
        ])->save();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'Why?'])
            ->assertStatus(409);
    }

    public function test_a_new_rider_cannot_read_the_previous_riders_thread(): void
    {
        [$order, $first, $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => 'Gate code is 4321, come to the back door',
        ])->assertCreated();

        Sanctum::actingAs($first->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'On my way'])->assertCreated();

        // The order is handed back and a different rider takes it.
        $second = $this->rider();
        $order->forceFill(['rider_id' => $second->id])->save();

        Sanctum::actingAs($second->user);

        /*
         * An empty screen. The previous thread names a gate code and a back
         * door — facts about where somebody lives, shared with a rider who no
         * longer has the job.
         */
        $this->getJson("/api/v1/rider/orders/{$order->id}/chat/messages")
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_customer_keeps_the_whole_history_and_is_told_the_partner_changed(): void
    {
        [$order, $first, $customer] = $this->assignedOrder();

        Sanctum::actingAs($first->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", ['body' => 'On my way'])->assertCreated();

        $second = $this->rider();
        $order->forceFill(['rider_id' => $second->id])->save();

        app(\App\Services\Chat\OrderChatService::class)->riderChangedIfNeeded($order->refresh());

        Sanctum::actingAs($customer);
        $thread = $this->getJson("/api/v1/orders/{$order->id}/chat/messages")->assertOk()->json('data');

        // They were party to all of it, so none of it disappears from under
        // them — and a line explains why the bubble above is from someone else.
        $this->assertCount(2, $thread);
        $this->assertSame('rider', $thread[0]['sender']);
        $this->assertSame('system', $thread[1]['sender']);
        $this->assertSame('rider_changed', $thread[1]['system_code']);
    }

    public function test_no_partner_changed_line_when_nothing_was_ever_said(): void
    {
        [$order, , ] = $this->assignedOrder();

        $second = $this->rider();
        $order->forceFill(['rider_id' => $second->id])->save();

        app(\App\Services\Chat\OrderChatService::class)->riderChangedIfNeeded($order->refresh());

        /*
         * Nothing to explain, so nothing is said. The customer was already told
         * a rider was assigned by push; a second notice about a conversation
         * that never happened is noise.
         */
        $this->assertSame(0, OrderMessage::count());
    }

    public function test_a_system_line_is_never_counted_as_unread(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        app(\App\Services\Chat\OrderChatService::class)
            ->system($order, 'rider_changed', 'Your delivery partner changed.');

        Sanctum::actingAs($customer);

        // Nobody needs a badge telling them the platform spoke.
        $this->getJson("/api/v1/orders/{$order->id}/track")
            ->assertOk()->assertJsonPath('data.chat.unread', 0);
    }

    public function test_a_stranger_cannot_read_or_write_the_thread(): void
    {
        [$order] = $this->assignedOrder();

        Sanctum::actingAs($this->customerUser());

        $this->getJson("/api/v1/orders/{$order->id}/chat/messages")->assertNotFound();
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'Hello'])->assertNotFound();

        Sanctum::actingAs($this->rider()->user);
        $this->getJson("/api/v1/rider/orders/{$order->id}/chat/messages")->assertNotFound();
    }

    public function test_the_rider_header_names_whoever_is_taking_the_delivery(): void
    {
        [$order, $rider] = $this->assignedOrder();

        /*
         * Not the account holder. A customer ordering for their parents puts
         * their parents' number in, and a rider who rings the account holder
         * is calling a different city — which is why the delivery screen
         * already sends these two fields and the chat header has to agree.
         */
        Sanctum::actingAs($rider->user);

        $meta = $this->getJson("/api/v1/rider/orders/{$order->id}/chat/messages")
            ->assertOk()->json('meta');

        $this->assertSame($order->delivery_contact_name, $meta['contact']['name']);
        $this->assertSame($order->delivery_contact_phone, $meta['contact']['phone']);
    }

    public function test_the_customer_header_carries_the_rider_and_the_restaurant(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);

        // A chat opened from a notification has nothing else to put on screen.
        $this->getJson("/api/v1/orders/{$order->id}/chat/messages")
            ->assertOk()
            ->assertJsonPath('meta.rider.name', $rider->full_name)
            ->assertJsonPath('meta.rider.phone', $rider->user->phone)
            ->assertJsonPath('meta.restaurant_name', 'Ponnusamy Hotel');
    }

    public function test_a_message_longer_than_the_cap_is_refused(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => str_repeat('a', 501),
        ])->assertStatus(422)->assertJsonValidationErrors('body');

        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('body');
    }

    /**
     * Every quick reply has wording in every language we ship.
     *
     * A missing key renders as the key itself, so the gap does not throw — it
     * posts "push.chat.quick.rider.arrived" to somebody's lock screen, which is
     * worse than sending nothing. The push copy is the one place the codes stop
     * being codes, so it is the one place this can leak.
     */
    public function test_every_quick_reply_code_has_push_copy_in_every_language(): void
    {
        foreach (['customer', 'rider'] as $side) {
            foreach (config("chat.quick_replies.{$side}") as $code) {
                foreach (['en', 'ta', 'hi'] as $locale) {
                    foreach (['title', 'body'] as $part) {
                        $key = "push.chat.quick.{$side}.{$code}.{$part}";

                        $this->assertNotSame(
                            $key,
                            __($key, [], $locale),
                            "Missing {$locale} push copy for {$side} quick reply '{$code}' ({$part}).",
                        );
                    }
                }
            }
        }
    }

    public function test_the_sender_role_survives_as_an_enum(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", ['body' => 'Hello'])->assertCreated();

        $message = OrderMessage::sole();

        $this->assertSame(ChatSender::Customer, $message->sender);
        $this->assertSame(ChatSender::Rider, $message->sender->other());
        $this->assertNull(ChatSender::System->other());
    }

    /* ------------------------------------------------------------------ */

    /** @return array{0: Order, 1: Rider, 2: User} */
    private function assignedOrder(): array
    {
        [$order, $rider, $customer] = $this->orderWithoutRider();

        $rider = $this->rider();

        $order->forceFill([
            'rider_id' => $rider->id,
            'assigned_at' => now(),
            'status' => OrderStatus::RiderAssigned,
        ])->save();

        return [$order->refresh(), $rider, $customer];
    }

    /** @return array{0: Order, 1: null, 2: User} */
    private function orderWithoutRider(): array
    {
        Sanctum::actingAs($customer = $this->customerUser());

        $shop = $this->shop();
        $address = $this->addressFor($customer);

        $dish = $shop->menuItems()->create([
            'name' => 'Chicken Biryani',
            'price' => 200,
            'gst_rate' => 5,
        ]);

        $this->postJson("/api/v1/restaurants/{$shop->id}/cart/items", [
            'menu_item_id' => $dish->id,
            'quantity' => 1,
        ])->assertCreated();

        $id = $this->postJson("/api/v1/restaurants/{$shop->id}/cart/checkout", [
            'fulfilment_type' => 'delivery',
            'payment_method' => 'cod',
            'address_id' => $address->id,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($shop->user);
        $this->postJson("/api/v1/merchant/orders/{$id}/accept")->assertOk();
        $this->postJson("/api/v1/merchant/orders/{$id}/ready")->assertOk();

        Sanctum::actingAs($customer);

        return [Order::find($id), null, $customer];
    }

    private function customerUser(): User
    {
        static $n = 0;
        $n++;

        return User::create([
            'name' => 'Anand R',
            'phone' => '97810000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'email' => "chatcust{$n}@example.in",
            'password' => 'secret',
            'role' => UserRole::Customer,
            'status' => UserStatus::Active,
        ]);
    }

    private function shop(): Merchant
    {
        static $n = 0;
        $n++;

        $owner = User::create([
            'name' => 'Owner '.$n,
            'phone' => '97820000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'email' => "chatowner{$n}@example.in",
            'password' => 'secret',
            'role' => UserRole::Merchant,
            'status' => UserStatus::Active,
        ]);

        return Merchant::create([
            'user_id' => $owner->id,
            'business_name' => 'Ponnusamy Hotel',
            'owner_name' => 'Owner',
            'address_line1' => '1 Main Road',
            'city' => 'Madurai',
            'pincode' => '625001',
            'latitude' => 9.9195,
            'longitude' => 78.1193,
            'kyc_status' => KycStatus::Verified,
            'is_accepting_orders' => true,
            'fssai_license_no' => '12345678901234',
            'fssai_expiry_date' => now()->addYear(),
        ]);
    }

    private function addressFor(User $user): Address
    {
        return $user->addresses()->create([
            'label' => 'home',
            // Deliberately not the account holder's name or number.
            'contact_name' => 'Lakshmi Amma',
            'contact_phone' => '9876543210',
            'line1' => '4 Gandhi Nagar',
            'city' => 'Madurai',
            'pincode' => '625020',
            'latitude' => 9.9200,
            'longitude' => 78.1195,
        ]);
    }

    private function rider(): Rider
    {
        static $n = 0;
        $n++;

        $user = User::create([
            'name' => 'Rider '.$n,
            'phone' => '97850000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'email' => "chatrider{$n}@example.in",
            'password' => 'secret',
            'role' => UserRole::Rider,
            'status' => UserStatus::Active,
        ]);

        return $user->rider()->create([
            'full_name' => 'Nazrul Islam',
            'vehicle_type' => 'motorcycle',
            'vehicle_number' => 'TN59AB'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'kyc_status' => KycStatus::Verified,
            'kyc_verified_at' => now(),
            'driving_licence_expiry' => now()->addYear(),
            'insurance_expiry' => now()->addYear(),
            'duty_status' => RiderStatus::Available,
            'last_latitude' => 9.9195,
            'last_longitude' => 78.1193,
            'last_location_at' => now(),
        ]);
    }

    /* ---------------------------- push ------------------------------- */

    public function test_a_riders_quick_reply_reaches_the_customer_in_the_customers_language(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        // A Tamil customer and a Hindi-speaking rider: the case the whole
        // design exists for.
        $customer->forceFill(['preferred_locale' => 'ta'])->save();
        $this->deviceFor($customer, PushService::CUSTOMER);

        $sender = $this->fakePushSender();

        Sanctum::actingAs($rider->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", [
            'body' => 'आपका ऑर्डर लेकर पहुँच गए हैं।',
            'quick_reply' => 'arrived',
        ])->assertCreated();

        $push = $this->chatNotification($sender);

        $this->assertNotNull($push, 'The customer was not notified.');

        /*
         * Tamil on the lock screen, from a message the rider sent in Hindi.
         * The code is what was stored, so the wording is built in the
         * recipient's locale rather than the sender's — and the Hindi sentence
         * never reaches them.
         */
        $this->assertSame('உங்கள் ஆர்டருடன் வந்துவிட்டேன்.', $push['body']);
        $this->assertStringContainsString('Nazrul Islam', $push['title']);
        $this->assertStringNotContainsString('पहुँच', $push['body']);
    }

    public function test_a_typed_message_is_pushed_as_written(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        $customer->forceFill(['preferred_locale' => 'ta'])->save();
        $this->deviceFor($customer, PushService::CUSTOMER);

        $sender = $this->fakePushSender();

        Sanctum::actingAs($rider->user);
        $this->postJson("/api/v1/rider/orders/{$order->id}/chat/messages", [
            'body' => 'Waiting at the gate',
        ])->assertCreated();

        // Nothing to translate: these are the sender's own words, and
        // paraphrasing somebody's message is worse than showing it as typed.
        $this->assertSame('Waiting at the gate', $this->chatNotification($sender)['body']);
    }

    public function test_the_rider_is_notified_with_the_delivery_contacts_first_name(): void
    {
        [$order, $rider, $customer] = $this->assignedOrder();

        $this->deviceFor($rider->user, PushService::RIDER);

        $sender = $this->fakePushSender();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/chat/messages", [
            'body' => 'Flat 3B',
        ])->assertCreated();

        /*
         * "Lakshmi", not "Anand". The delivery card names the delivery contact,
         * so the notification has to as well — a rider told "Anand" wrote while
         * the card says "Lakshmi" is a rider reading two different stories.
         */
        $this->assertSame('Lakshmi', $this->chatNotification($sender)['title']);
    }

    public function test_a_system_line_is_never_pushed(): void
    {
        [$order, , $customer] = $this->assignedOrder();

        $this->deviceFor($customer, PushService::CUSTOMER);

        $sender = $this->fakePushSender();

        app(\App\Services\Chat\OrderChatService::class)
            ->system($order, 'rider_changed', 'Your delivery partner changed.');

        // Context for somebody who opens the chat, not a reason to buzz a phone.
        $this->assertNull($this->chatNotification($sender));
    }

    /* ------------------------------------------------------------------ */

    private function deviceFor(User $user, string $app): void
    {
        app(PushService::class)->register($user, 'tok-'.$user->id.'-'.$app, 'android', $app);
    }

    /** @return array<string, string>|null */
    private function chatNotification(object $sender): ?array
    {
        foreach ($sender->notifications as $notification) {
            if (($notification['type'] ?? null) === 'order.chat') {
                return $notification;
            }
        }

        return null;
    }

    private function fakePushSender(): object
    {
        $sender = new class implements PushSender
        {
            /** @var list<array<string, string>> */
            public array $notifications = [];

            /** @var list<array<string, string>> */
            public array $payloads = [];

            public function send(
                array $tokens,
                string $title,
                string $body,
                array $data = [],
                ?string $collapseKey = null,
            ): array {
                $this->notifications[] = ['title' => $title, 'body' => $body, ...$data];

                return [];
            }

            public function sendData(
                array $tokens,
                array $data,
                ?string $collapseKey = null,
                ?int $ttlSeconds = null,
            ): array {
                $this->payloads[] = $data;

                return [];
            }
        };

        $this->app->instance(PushSender::class, $sender);

        return $sender;
    }

    /**
     * A rider action still saves after the unread count was loaded alongside it.
     *
     * `assigned()` now carries a `withCount` aggregate on every order it
     * returns, and accept, pickup and deliver all mutate and save that same
     * model. An aggregate is an attribute with no column behind it, so if it
     * ever counted as dirty every one of those actions would try to write
     * `chat_unread_count` to a table that has no such field — and the rider's
     * whole delivery flow would break on a column added for a badge.
     */
    public function test_a_rider_can_still_progress_an_order_after_the_badge_count_is_loaded(): void
    {
        [$order, $rider] = $this->assignedOrder();

        Sanctum::actingAs($rider->user);

        // Loaded through assigned(), aggregate included.
        $this->getJson("/api/v1/rider/orders/{$order->id}")
            ->assertOk()->assertJsonPath('data.chat.unread', 0);

        // And the same loader feeds a write.
        $this->postJson("/api/v1/rider/orders/{$order->id}/reached-restaurant")
            ->assertOk();

        $this->assertNotNull($order->refresh()->reached_restaurant_at);
    }
}
