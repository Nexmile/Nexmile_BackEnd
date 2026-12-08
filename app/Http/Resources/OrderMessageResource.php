<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One chat bubble.
 *
 * @mixin \App\Models\OrderMessage
 */
class OrderMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            /*
             * An increasing integer, and the only thing the apps page on. Both
             * `after_id` and `read_up_to_id` are this value, so it has to stay
             * monotonic — which is why it is the primary key and not a uuid.
             */
            'id' => $this->id,

            // The sender's own id, echoed so a retry can be matched to the
            // bubble already on screen instead of drawing a second one.
            'client_id' => $this->client_id,

            // customer | rider | system
            'sender' => $this->sender->value,

            /*
             * The text as sent, in the sender's language.
             *
             * When `quick_reply` or `system_code` is set this is a fallback,
             * not the message — render the code in the reader's language and
             * ignore this. Showing it would hand a Tamil customer a Hindi
             * sentence, which is the one thing the codes exist to prevent.
             */
            'body' => $this->body,

            // One of config('chat.quick_replies.*'), or null for typed text.
            'quick_reply' => $this->quick_reply,

            /*
             * Set only on `sender: system`. Render centred, in the reader's
             * language, from this code.
             */
            'system_code' => $this->system_code,

            'created_at' => $this->created_at,
        ];
    }
}
