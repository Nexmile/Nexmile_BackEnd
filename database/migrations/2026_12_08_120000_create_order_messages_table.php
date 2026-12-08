<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The chat between a customer and the person bringing their food.
 *
 * One table, no threads table. A thread is "the messages on this order
 * belonging to this rider", and `rider_id` is what makes that true — so a
 * rider who takes over an order released by somebody else starts on an empty
 * screen rather than reading a stranger's conversation about a stranger's
 * front door. The customer keeps the whole history, because they were there
 * for it.
 *
 * `rider_id` null means a line that belongs to no rider's thread: the system
 * message telling the customer their delivery partner changed. The old rider
 * must not see it and the new one has no business knowing there was an old
 * one.
 *
 * Written through the schema builder with no raw SQL: the suite runs on
 * SQLite and the server on MySQL, and a migration only one of them accepts is
 * a migration that passes CI and breaks a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_messages', function (Blueprint $table) {
            $table->id();

            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            /*
             * Which rider's thread this belongs to. Nullable for system lines
             * addressed to the customer alone.
             *
             * Deliberately not `constrained()->cascadeOnDelete()`: a deleted
             * rider account must not silently empty a chat that a refund
             * argument depends on. Null it instead and the transcript stands.
             */
            $table->foreignId('rider_id')->nullable()->constrained()->nullOnDelete();

            /*
             * Who is speaking, as a role rather than a user id.
             *
             * The app needs "mine or theirs" to pick a side of the screen, and
             * that question survives the account being deleted. `sender_user_id`
             * below is for the audit trail — which human, on which account —
             * and may be null for a line nobody typed.
             */
            $table->enum('sender', ['customer', 'rider', 'system']);

            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();

            /*
             * The text as sent, in whatever language the sender was using.
             *
             * For a quick reply this is a *fallback*, not the message: the
             * reader renders `quick_reply` in their own language and ignores
             * this. It is stored anyway because a support agent settling a
             * dispute in three months needs to read something, and a column of
             * bare codes is not a transcript.
             */
            $table->string('body', 500);

            // One of config('chat.quick_replies.*). Null for typed messages.
            $table->string('quick_reply', 40)->nullable();

            // One of config('chat.system_codes'). Null unless sender is system.
            $table->string('system_code', 40)->nullable();

            /*
             * When the other side read it — not when it was delivered.
             *
             * One nullable timestamp is enough because a thread has exactly two
             * ends. It drives both numbers the apps show: `unread` counts the
             * other side's messages where this is null, and `read_up_to_id` is
             * the newest of *my* messages where it is not.
             */
            $table->timestamp('read_at')->nullable();

            /*
             * The sender's own id for this message, echoed back.
             *
             * A phone on a Tier-3 mobile network sends, loses the answer, and
             * retries. Without this the retry is a second message; with it the
             * original is returned and the customer sees what they expected —
             * one bubble.
             */
            $table->string('client_id', 64)->nullable();

            $table->timestamps();

            /*
             * The idempotency guarantee, in the schema rather than in a service.
             *
             * A check-then-insert loses this race: two retries arriving together
             * both find nothing and both write. Here the second one fails, and
             * the service turns that failure into the original message — which
             * is the correct answer to "did my message send?".
             */
            $table->unique(['order_id', 'client_id']);

            // Every read is "this order, this thread, after this id".
            $table->index(['order_id', 'rider_id', 'id']);

            // Counting unread for one side.
            $table->index(['order_id', 'sender', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_messages');
    }
};
