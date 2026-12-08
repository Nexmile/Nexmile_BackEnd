<?php

namespace App\Models;

use App\Enums\ChatSender;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in an order's chat.
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $rider_id
 * @property ChatSender $sender
 * @property int|null $sender_user_id
 * @property string $body
 * @property string|null $quick_reply
 * @property string|null $system_code
 * @property \Illuminate\Support\Carbon|null $read_at
 * @property string|null $client_id
 */
class OrderMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id', 'rider_id', 'sender', 'sender_user_id',
        'body', 'quick_reply', 'system_code', 'read_at', 'client_id',
    ];

    protected function casts(): array
    {
        return [
            'sender' => ChatSender::class,
            'read_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    /**
     * The messages one side of the chat is allowed to see.
     *
     * The asymmetry is the point. A rider sees their own thread only: an order
     * released and picked up by somebody else carries a conversation about a
     * customer's gate code, and the new rider has no business reading it. The
     * customer sees everything, because they were a party to all of it.
     */
    public function scopeVisibleTo(Builder $query, ChatSender $side, ?int $riderId): Builder
    {
        return $side === ChatSender::Rider
            ? $query->where('rider_id', $riderId)
            : $query;
    }
}
