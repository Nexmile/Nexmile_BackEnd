<?php

namespace App\Services\Push;

use App\Enums\ChatSender;
use App\Enums\FulfilmentType;
use App\Enums\RiderStatus;
use App\Jobs\RequestOrderReview;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\Rider;
use App\Models\User;

/**
 * The moments worth interrupting someone for.
 *
 * Deliberately short. A notification for every status change trains people to
 * swipe them away, and the one that matters — a rider's order offer — then
 * goes with the rest. Each of these is a moment where someone has to act, or
 * has been waiting for news they cannot get any other way.
 *
 * Translation keys are passed, never rendered text. The wording depends on
 * the recipient's own language, and that is not known here: a rider board
 * goes to several people at once, and all of it is sent from a queue worker
 * long after the request. Rendering here posted English to everybody.
 */
class OrderNotifier
{
    public function __construct(protected PushService $push) {}

    /**
     * A new order landed in a kitchen.
     *
     * The merchant portal already chimes while it is open on a laptop. This is
     * for the shop where the tablet is on a shelf and nobody is watching it.
     */
    public function placed(Order $order): void
    {
        $this->push->toUser(
            $order->merchant?->user,
            PushService::MERCHANT,
            'push.merchant.new_order',
            ['number' => $order->order_number],
            ['type' => 'order.placed', 'order_id' => (string) $order->id],
        );
    }

    /** The kitchen said yes, with a time. */
    public function accepted(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.accepted',
            [
                'restaurant' => $order->merchant?->business_name ?? '',
                'minutes' => (int) $order->estimated_prep_minutes,
            ],
            ['type' => 'order.accepted', 'order_id' => (string) $order->id],
        );
    }

    /** The kitchen said no. Always worth a notification: money is coming back. */
    public function rejected(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.rejected',
            ['reason' => $order->cancellation_reason ?? ''],
            ['type' => 'order.rejected', 'order_id' => (string) $order->id],
        );
    }

    /**
     * Food is ready and needs a rider.
     *
     * The one that justifies the whole feature. Everything else here is
     * courtesy; this is an order that sits going cold until somebody's phone
     * buzzes in their pocket.
     */
    public function readyForPickup(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.ready',
            [],
            ['type' => 'order.ready', 'order_id' => (string) $order->id],
        );

        if ($order->fulfilment_type !== FulfilmentType::Delivery) {
            return;
        }

        /*
         * Board mode only. Under offer dispatch the riders chosen for this
         * order already have a ringing card, and this broadcast would put a
         * second, duller notification about the same food on every other
         * rider's phone — the fastest way to teach riders that the sound
         * means nothing.
         */
        if (config('dispatch.mode') === 'push') {
            return;
        }

        $this->push->toUsers(
            $this->ridersToOffer($order),
            PushService::RIDER,
            'push.rider.offer',
            [
                'restaurant' => $order->merchant?->business_name ?? '',
                'area' => $order->delivery_city ?? '',
            ],
            ['type' => 'order.offer', 'order_id' => (string) $order->id],
        );
    }

    /** A rider took it. The kitchen now knows who is coming. */
    public function riderAssigned(Order $order): void
    {
        $this->push->toUser(
            $order->merchant?->user,
            PushService::MERCHANT,
            'push.merchant.rider_assigned',
            ['rider' => $order->rider?->full_name ?? ''],
            ['type' => 'order.rider_assigned', 'order_id' => (string) $order->id],
        );

        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.rider_assigned',
            ['rider' => $order->rider?->full_name ?? ''],
            ['type' => 'order.rider_assigned', 'order_id' => (string) $order->id],
        );
    }

    /**
     * A rider took it, but the food is not ready yet.
     *
     * The kitchen only. "Somebody is coming, have it bagged" is worth
     * knowing while you are still cooking; the customer was told a time
     * when the order was accepted and will be told again the moment it is
     * really on its way. Sending them both would be the same notification
     * twice for one delivery.
     */
    public function riderAssignedEarly(Order $order): void
    {
        $this->push->toUser(
            $order->merchant?->user,
            PushService::MERCHANT,
            'push.merchant.rider_assigned',
            ['rider' => $order->rider?->full_name ?? ''],
            ['type' => 'order.rider_assigned', 'order_id' => (string) $order->id],
        );
    }

    /**
     * The rider is standing at the counter.
     *
     * The kitchen, not the customer. A merchant who knows somebody is
     * waiting hands the bag over; a customer who knows it learns only that
     * their food is sitting on a shelf.
     */
    public function reachedRestaurant(Order $order): void
    {
        $this->push->toUser(
            $order->merchant?->user,
            PushService::MERCHANT,
            'push.merchant.rider_waiting',
            ['rider' => $order->rider?->full_name ?? ''],
            ['type' => 'order.rider_waiting', 'order_id' => (string) $order->id],
        );
    }

    /**
     * The rider is outside.
     *
     * The one notification in the set that saves somebody time rather than
     * telling them something they could have guessed — a customer who reads
     * this is at the door when the rider gets there, instead of the rider
     * standing in a stairwell on the phone.
     */
    public function reachedCustomer(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.rider_outside',
            ['rider' => $order->rider?->full_name ?? ''],
            ['type' => 'order.rider_outside', 'order_id' => (string) $order->id],
        );
    }

    /** On its way. The customer starts watching the map here. */
    public function pickedUp(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.picked_up',
            [],
            ['type' => 'order.picked_up', 'order_id' => (string) $order->id],
        );
    }

    /** Arrived. Also the prompt to rate it, which is where ratings come from. */
    public function delivered(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.delivered',
            [],
            ['type' => 'order.delivered', 'order_id' => (string) $order->id],
        );

        /*
         * And ask again later. This push lands while the customer is at the
         * door with their hands full, which is why most ratings come from the
         * second ask rather than this one.
         *
         * Scheduled here because this is the method that owns what happens,
         * push-wise, when an order is delivered. The job itself decides
         * whether to send: it re-checks at fire time.
         */
        RequestOrderReview::dispatch($order->id)
            ->delay(now()->addMinutes((int) config('reviews.reminder_after_minutes')));
    }

    /**
     * "How was it?" — the second ask, three quarters of an hour later.
     *
     * Sent only by RequestOrderReview, which has already established that the
     * order is still ratable. Carries the same `order_id` shape as every other
     * order push, because the app opens the order for any of them.
     */
    public function reviewRequested(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.review_requested',
            ['restaurant' => $order->merchant?->business_name ?? ''],
            ['type' => 'order.review_requested', 'order_id' => (string) $order->id],
        );
    }

    /**
     * Support replied while the app was closed.
     *
     * Not an order push, but it rides the same shape — `type` plus an id —
     * so an app that opens the right screen for any of the others needs one
     * more case and no new parsing.
     *
     * No preview of the reply in the body. A notification on a lock screen is
     * read by whoever is holding the phone, and a support conversation can be
     * about a missing delivery, a complaint or a refund.
     */
    public function supportReplied(?User $customer, string $conversationId): void
    {
        $this->push->toUser(
            $customer,
            PushService::CUSTOMER,
            'push.customer.support_reply',
            [],
            ['type' => 'support.reply', 'conversation_id' => $conversationId],
        );
    }

    /** Cancelled by someone other than the customer. */
    public function cancelled(Order $order): void
    {
        $this->push->toUser(
            $order->customer,
            PushService::CUSTOMER,
            'push.customer.cancelled',
            ['reason' => $order->cancellation_reason ?? ''],
            ['type' => 'order.cancelled', 'order_id' => (string) $order->id],
        );
    }

    /**
     * Riders who could actually take this order.
     *
     * The same gates dispatch applies, minus distance — a rider two kilometres
     * away who is on duty is still worth telling, because they may be riding
     * towards it. Offering it to someone whose licence expired is not.
     *
     * @return list<int>
     */
    private function ridersToOffer(Order $order): array
    {
        return Rider::query()
            ->where('duty_status', RiderStatus::Available->value)
            ->when($order->zone_id, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('zone_id')->orWhere('zone_id', $order->zone_id)))
            ->get()
            ->filter(fn (Rider $rider) => $rider->canAcceptOrders())
            /*
             * Never the customer's own order. A rider who ordered dinner
             * getting an offer to deliver it to themselves is the same hole
             * the board already closes.
             */
            ->filter(fn (Rider $rider) => $rider->user_id !== $order->user_id)
            ->pluck('user_id')
            ->all();
    }

    /**
     * Somebody wrote in an order's chat; tell the other end.
     *
     * The interesting case is a quick reply. What crossed the wire was a
     * **code**, so the notification can be worded in the reader's own
     * language — a rider tapping "I've arrived" in Hindi reaches a Tamil
     * customer's lock screen in Tamil. A typed message cannot be translated
     * and is passed through as written, which is the honest fallback: those
     * are the sender's own words.
     *
     * System lines are never pushed. "Your delivery partner changed" is
     * context for somebody who opens the chat, not a reason to buzz a phone.
     */
    public function chatMessage(Order $order, OrderMessage $message): void
    {
        if ($message->sender === ChatSender::System) {
            return;
        }

        $data = [
            'type' => 'order.chat',
            'order_id' => (string) $order->id,
            'message_id' => (string) $message->id,
        ];

        if ($message->sender === ChatSender::Rider) {
            $this->push->toUser(
                $order->customer,
                PushService::CUSTOMER,
                $message->quick_reply === null
                    ? 'push.chat.from_rider'
                    : 'push.chat.quick.rider.'.$message->quick_reply,
                ['rider' => $order->rider?->full_name ?? '', 'message' => $message->body],
                $data,
            );

            return;
        }

        /*
         * The rider's end. Titled with whoever is taking the delivery rather
         * than the account holder — the same person the delivery card names,
         * so a rider is not told "Anand" wrote while the card says "Lakshmi".
         */
        $this->push->toUser(
            $order->rider?->user,
            PushService::RIDER,
            $message->quick_reply === null
                ? 'push.chat.from_customer'
                : 'push.chat.quick.customer.'.$message->quick_reply,
            ['name' => $this->chatFirstName($order), 'message' => $message->body],
            $data,
        );
    }

    /**
     * A first name for a notification title.
     *
     * The delivery contact, then the account holder, then a plain word — a
     * title reading "null" on a lock screen is worse than one reading
     * "Customer".
     */
    private function chatFirstName(Order $order): string
    {
        $full = trim((string) ($order->delivery_contact_name ?: $order->customer?->name));

        if ($full === '') {
            return 'Customer';
        }

        return explode(' ', $full)[0];
    }
}
