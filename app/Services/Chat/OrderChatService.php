<?php

namespace App\Services\Chat;

use App\Enums\ChatSender;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\User;
use App\Services\Push\OrderNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * The rules of an order chat, in one place.
 *
 * Both apps ask the same four questions — may I see it, may I write in it,
 * what is new, how much have they not read — and the answers differ only by
 * which side is asking. Keeping that in a service rather than in two
 * controllers is what stops the customer rules and the rider rules drifting
 * apart, which is how one side ends up able to write into a closed thread.
 */
class OrderChatService
{
    public function __construct(protected OrderNotifier $notifier) {}

    /**
     * The `chat` object both apps read off an order.
     *
     * Sent on every tracking poll, so it is three cheap reads and no joins.
     * `enabled` false means the apps show what they showed before this feature
     * existed — an SMS button for the customer, no chat button for the rider —
     * which is why the whole thing can be switched on from here.
     */
    public function state(Order $order, ChatSender $side, ?int $riderId = null, ?int $unread = null): array
    {
        if ($order->rider_id === null) {
            return ['enabled' => false, 'can_send' => false, 'unread' => 0];
        }

        return [
            'enabled' => true,
            'can_send' => $this->canSend($order),

            /*
             * Counted here unless the caller already has the number.
             *
             * The rider's order list is paginated to fifty, and a count per row
             * is fifty queries to draw one badge. A caller rendering a list
             * passes a `withCount` value instead; a caller with one order lets
             * this do it.
             */
            'unread' => $unread ?? $this->unread($order, $side, $riderId),
        ];
    }

    /**
     * Is the thread still writable?
     *
     * An hour after the delivery ends. The conversation that needs a chat most
     * — "it never came", "you left it at the wrong gate" — begins after the
     * app says delivered, so closing at the moment of delivery would close it
     * exactly when it starts being useful. An hour later the rider is three
     * streets away on somebody else's dinner and support is the right answer.
     */
    public function canSend(Order $order): bool
    {
        if ($order->rider_id === null) {
            return false;
        }

        $closed = $this->closedAt($order);

        return $closed === null
            || $closed->addMinutes((int) config('chat.open_minutes_after_close'))->isFuture();
    }

    /**
     * When the delivery ended, or null while it is still running.
     *
     * Falls back to `updated_at` when a terminal order has no timestamp. That
     * is a data fault rather than a state, but reading it as "never closes"
     * would leave a thread writable forever on exactly the orders most likely
     * to be argued about.
     */
    protected function closedAt(Order $order): ?Carbon
    {
        if ($order->delivered_at !== null) {
            return $order->delivered_at;
        }

        if ($order->cancelled_at !== null) {
            return $order->cancelled_at;
        }

        return in_array($order->status, [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::Rejected], true)
            ? $order->updated_at
            : null;
    }

    /** How many of the other side's messages this person has not read. */
    public function unread(Order $order, ChatSender $side, ?int $riderId = null): int
    {
        $other = $side->other();

        if ($other === null) {
            return 0;
        }

        return OrderMessage::query()
            ->where('order_id', $order->id)
            ->visibleTo($side, $riderId)
            ->where('sender', $other)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * The thread, and the side effect of reading it.
     *
     * Fetching marks the other side's messages read, because there is no
     * separate "I have seen this" call and adding one would mean a second
     * request every four seconds from a phone on a metered connection. The
     * read happens after the rows are selected, so the caller still sees the
     * messages that were unread a moment ago and the badge clears on the next
     * poll rather than mid-screen.
     *
     * @return Collection<int, OrderMessage>
     */
    public function messages(Order $order, ChatSender $side, ?int $riderId = null, ?int $afterId = null): Collection
    {
        $messages = OrderMessage::query()
            ->where('order_id', $order->id)
            ->visibleTo($side, $riderId)
            ->when($afterId !== null, fn ($q) => $q->where('id', '>', $afterId))
            ->orderBy('id')
            ->get();

        $this->markRead($order, $side, $riderId);

        return $messages;
    }

    /**
     * Mark the other side's messages as read by this person.
     *
     * One UPDATE with no select in front of it, so two polls landing together
     * cannot both decide a message is unread and write twice.
     */
    public function markRead(Order $order, ChatSender $side, ?int $riderId = null): void
    {
        $other = $side->other();

        if ($other === null) {
            return;
        }

        OrderMessage::query()
            ->where('order_id', $order->id)
            ->visibleTo($side, $riderId)
            ->where('sender', $other)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /**
     * The newest of this person's own messages the other side has read.
     *
     * Drives the single word "Seen". Null when nothing of theirs has been read
     * yet, which the apps show as nothing at all rather than as "unseen" —
     * a delivery partner riding a motorcycle has not snubbed anybody.
     */
    public function readUpToId(Order $order, ChatSender $side, ?int $riderId = null): ?int
    {
        return OrderMessage::query()
            ->where('order_id', $order->id)
            ->visibleTo($side, $riderId)
            ->where('sender', $side)
            ->whereNotNull('read_at')
            ->max('id');
    }

    /**
     * Store a message and tell the other side.
     *
     * Idempotent on `client_id`. The duplicate is caught from the unique index
     * rather than looked up first: two retries of the same send can arrive in
     * the same millisecond, and a check-then-insert lets both through. Letting
     * the database arbitrate and returning the row that won is the only version
     * of this that is actually safe.
     */
    public function send(
        Order $order,
        ChatSender $side,
        User $sender,
        ?int $riderId,
        string $body,
        ?string $quickReply = null,
        ?string $clientId = null,
    ): OrderMessage {
        $attributes = [
            'order_id' => $order->id,
            'rider_id' => $order->rider_id,
            'sender' => $side,
            'sender_user_id' => $sender->id,
            'body' => $body,
            'quick_reply' => $quickReply,
            'client_id' => $clientId,
        ];

        try {
            $message = OrderMessage::create($attributes);
        } catch (QueryException $e) {
            $existing = $clientId === null ? null : OrderMessage::query()
                ->where('order_id', $order->id)
                ->where('client_id', $clientId)
                ->first();

            // Not the duplicate we were expecting — a real database fault.
            if ($existing === null) {
                throw $e;
            }

            // The retry of a send that already worked. Same answer as the
            // first time, and nothing sent to the other side twice.
            return $existing;
        }

        $this->notifier->chatMessage($order, $message);

        return $message;
    }

    /**
     * A line the platform writes into the thread itself.
     *
     * `body` is English and is not what anybody should be reading: the apps
     * render `system_code` in the reader's own language. It is stored so that
     * an app which does not know a code yet has something to show, and so a
     * transcript read by a support agent in three months is prose rather than
     * a column of identifiers.
     */
    public function system(Order $order, string $code, string $body, ?int $riderId = null): OrderMessage
    {
        return OrderMessage::create([
            'order_id' => $order->id,
            'rider_id' => $riderId,
            'sender' => ChatSender::System,
            'sender_user_id' => null,
            'body' => $body,
            'system_code' => $code,
        ]);
    }

    /**
     * Somebody else is bringing the food now.
     *
     * The customer is told, in their own language, by code. Nothing is written
     * into either rider's thread: the previous rider does not need to know they
     * were replaced, and the new one starts on an empty screen — which is the
     * whole reason `rider_id` is on each message.
     */
    public function riderChanged(Order $order): OrderMessage
    {
        return $this->system($order, 'rider_changed', 'Your delivery partner changed.', null);
    }

    /**
     * Called when a rider takes an order, to say so only if it matters.
     *
     * The line exists to explain why the messages above are from somebody else,
     * so it is written only when there is something above to explain. An order
     * released before a word was exchanged needs no notice — the customer was
     * already told a rider was assigned by push, twice would be noise.
     *
     * Deliberately not keyed on the release: by the time a new rider claims an
     * order, `rider_id` has been null for minutes and the previous holder is
     * unrecoverable from the order itself. The thread remembers instead, which
     * is the only place that still knows.
     */
    public function riderChangedIfNeeded(Order $order): ?OrderMessage
    {
        if ($order->rider_id === null) {
            return null;
        }

        $hadAnotherRider = OrderMessage::query()
            ->where('order_id', $order->id)
            ->whereNotNull('rider_id')
            ->where('rider_id', '!=', $order->rider_id)
            ->exists();

        if (! $hadAnotherRider) {
            return null;
        }

        // Already said, for this rider. Two releases and two handovers should
        // not stack three identical lines in one thread.
        $alreadySaid = OrderMessage::query()
            ->where('order_id', $order->id)
            ->where('system_code', 'rider_changed')
            ->where('id', '>', OrderMessage::query()
                ->where('order_id', $order->id)
                ->where('rider_id', '!=', $order->rider_id)
                ->max('id') ?? 0)
            ->exists();

        return $alreadySaid ? null : $this->riderChanged($order);
    }
}
