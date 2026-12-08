<?php

namespace App\Http\Controllers\Api\V1\Rider;

use App\Enums\ChatSender;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderMessageResource;
use App\Models\Order;
use App\Models\Rider;
use App\Services\Chat\OrderChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @tags Rider — order chat
 *
 * Talking to the person waiting for the food.
 *
 * A rider sees **their own** thread. An order released and taken by somebody
 * else carries a conversation about a stranger's gate code and front door, and
 * the rider who takes over starts on an empty screen.
 */
class OrderChatController extends Controller
{
    public function __construct(protected OrderChatService $chat) {}

    /**
     * Read the thread
     *
     * Without `after_id`, the whole conversation, oldest first. With it, only
     * what is newer. **Poll every four seconds only while the chat is on
     * screen** — never while riding with it in the background.
     *
     * Reading marks the customer's messages as read and clears the badge.
     */
    public function index(Request $request, int $order): JsonResponse
    {
        $request->validate(['after_id' => ['sometimes', 'nullable', 'integer', 'min:0']]);

        $rider = $this->rider($request);
        $model = $this->assigned($rider, $order);

        $messages = $this->chat->messages(
            $model,
            ChatSender::Rider,
            $rider->id,
            $request->integer('after_id') ?: null,
        );

        return response()->json([
            'data' => OrderMessageResource::collection($messages),
            'meta' => [
                'can_send' => $this->chat->canSend($model),
                'read_up_to_id' => $this->chat->readUpToId($model, ChatSender::Rider, $rider->id),

                /*
                 * Whoever is actually taking the delivery — which is not always
                 * the person who paid.
                 *
                 * A customer ordering for their parents puts their parents'
                 * number in, and a rider who rings the account holder instead
                 * is calling a different city. The delivery screen already
                 * sends these two fields for that reason; the chat header has
                 * to agree with it or the name at the top of the chat and the
                 * name on the delivery card are two different people.
                 */
                'contact' => [
                    'name' => $model->delivery_contact_name,
                    'phone' => $model->delivery_contact_phone,
                ],
                'restaurant_name' => $model->merchant?->business_name,
            ],
        ]);
    }

    /**
     * Send a message
     *
     * - **201** stored, and the customer has been notified.
     * - **409** the thread has closed, an hour after the delivery ended.
     * - **422** too long, empty, or a `quick_reply` code this server does not
     *   know.
     *
     * Send the **code** in `quick_reply` with your wording in `body`. The
     * customer's app renders the code in their language, so a rider tapping
     * "I've arrived" in Hindi is read in Tamil at the other end.
     */
    public function store(Request $request, int $order): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.config('chat.max_body_characters')],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'quick_reply' => [
                'sometimes', 'nullable', 'string',
                Rule::in(config('chat.quick_replies.rider')),
            ],
        ]);

        $rider = $this->rider($request);
        $model = $this->assigned($rider, $order);

        abort_unless(
            $this->chat->canSend($model),
            409,
            'This chat has closed.',
        );

        $message = $this->chat->send(
            $model,
            ChatSender::Rider,
            $request->user(),
            $rider->id,
            $data['body'],
            $data['quick_reply'] ?? null,
            $data['client_id'] ?? null,
        );

        return response()->json(['data' => new OrderMessageResource($message)], 201);
    }

    /** An order currently assigned to this rider, or a 404. */
    protected function assigned(Rider $rider, int $order): Order
    {
        return $rider->orders()->with('merchant')->findOrFail($order);
    }

    protected function rider(Request $request): Rider
    {
        $rider = $request->user()->rider;

        abort_if($rider === null, 404, 'No rider profile found for this account.');

        return $rider;
    }
}
