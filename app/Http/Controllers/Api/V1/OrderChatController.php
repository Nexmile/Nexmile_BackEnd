<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ChatSender;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderMessageResource;
use App\Models\Order;
use App\Services\Chat\OrderChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @tags Customer — order chat
 *
 * Talking to the person bringing the food.
 *
 * The thread exists from the moment a rider is assigned until an hour after
 * the delivery ends. Before assignment there is nobody to talk to, and the
 * `chat` object on tracking says so — the app shows what it always showed.
 */
class OrderChatController extends Controller
{
    public function __construct(protected OrderChatService $chat) {}

    /**
     * Read the thread
     *
     * Without `after_id`, the whole conversation, oldest first. With it, only
     * what is newer — which is what the screen should poll with.
     *
     * **Poll every four seconds only while the chat is open on screen.** An
     * idle thread that polls is a battery complaint and a bill, and there is a
     * push for the case where the screen is shut.
     *
     * Reading marks the rider's messages as read, which is what clears the
     * badge; there is no separate call for it.
     */
    public function index(Request $request, int $order): JsonResponse
    {
        $request->validate(['after_id' => ['sometimes', 'nullable', 'integer', 'min:0']]);

        $model = $this->order($request, $order);

        $messages = $this->chat->messages(
            $model,
            ChatSender::Customer,
            null,
            $request->integer('after_id') ?: null,
        );

        return response()->json([
            'data' => OrderMessageResource::collection($messages),
            'meta' => [
                'can_send' => $this->chat->canSend($model),

                /*
                 * The newest message of the customer's own that the rider has
                 * read — the single word "Seen". Null when none has been, which
                 * the app shows as nothing rather than as "unseen": a rider on
                 * a motorcycle has not ignored anybody.
                 */
                'read_up_to_id' => $this->chat->readUpToId($model, ChatSender::Customer),

                /*
                 * Who the customer is talking to, and where the food is from.
                 *
                 * Here because a chat opened from a notification has nothing
                 * else to put at the top of the screen. The phone number is the
                 * rider's real one, which tracking already shows for the same
                 * reason — somebody standing at a gate needs to ring them.
                 */
                'rider' => $model->rider === null ? null : [
                    'name' => $model->rider->full_name,
                    'phone' => $model->rider->user?->phone,
                ],
                'restaurant_name' => $model->merchant?->business_name,
            ],
        ]);
    }

    /**
     * Send a message
     *
     * - **201** stored, and the rider has been notified.
     * - **409** the thread has closed. Show the history and the closed state;
     *   do not retry.
     * - **422** too long, empty, or a `quick_reply` code this server does not
     *   know. The message is written to be shown as it is.
     *
     * Send `client_id` — a uuid made on the handset, the same one on a retry.
     * A dropped response is the normal case on these networks, and this is
     * what tells a retry apart from somebody tapping send twice: the same
     * `client_id` returns the original message rather than storing a second.
     *
     * For a quick reply send the **code** in `quick_reply`, and put your own
     * wording in `body` as a fallback. The reader renders the code in their own
     * language — that is how a rider's Hindi "I've arrived" is read in Tamil.
     */
    public function store(Request $request, int $order): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.config('chat.max_body_characters')],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'quick_reply' => [
                'sometimes', 'nullable', 'string',
                Rule::in(config('chat.quick_replies.customer')),
            ],
        ]);

        $model = $this->order($request, $order);

        abort_unless(
            $this->chat->canSend($model),
            409,
            'This chat has closed. Contact support if you still need help with this order.',
        );

        $message = $this->chat->send(
            $model,
            ChatSender::Customer,
            $request->user(),
            null,
            $data['body'],
            $data['quick_reply'] ?? null,
            $data['client_id'] ?? null,
        );

        return response()->json(['data' => new OrderMessageResource($message)], 201);
    }

    /** The customer's own order, or a 404. */
    protected function order(Request $request, int $order): Order
    {
        return $request->user()->orders()->with(['rider.user', 'merchant'])->findOrFail($order);
    }
}
