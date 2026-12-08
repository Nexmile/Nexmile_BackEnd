<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Customer ↔ rider chat, per order
    |--------------------------------------------------------------------------
    |
    | A thread that exists only while a delivery does. Not a messaging product:
    | two people who need to agree on a doorway for the next twenty minutes.
    */

    /*
     * How long after the delivery ends the thread stays writable.
     *
     * Sixty minutes because the argument that needs the chat — "it never
     * arrived", "it was left at the wrong gate" — starts after the app says
     * delivered, not before. Past that the rider is three deliveries away and
     * answering is support's job, not theirs.
     *
     * History stays readable forever after this; only sending stops.
     */
    'open_minutes_after_close' => env('CHAT_OPEN_MINUTES', 60),

    /*
     * Five hundred characters.
     *
     * A door instruction is one line. This is wide enough for an address
     * somebody pastes and narrow enough that nobody writes a complaint here
     * instead of to support, where it would be answered.
     */
    'max_body_characters' => 500,

    /*
     * Messages per minute, per person.
     *
     * The same number as support, for the same reason: far more than a person
     * types and far less than a loop in a broken build. Each message is a
     * push to somebody riding a motorcycle.
     */
    'messages_per_minute' => env('CHAT_RATE_LIMIT', 20),

    /*
     * How long a thread is kept.
     *
     * Ninety days answers "what did I actually tell him" for a dispute, and
     * is short enough that a chat about somebody's front door is not held for
     * years. Pruning is a scheduled command, not a cascade — an order is kept
     * far longer than its chat.
     */
    'retention_days' => env('CHAT_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Quick replies — codes, never text
    |--------------------------------------------------------------------------
    |
    | The whole point of the feature. A rider taps "I've arrived" in Hindi and
    | a Tamil customer reads it in Tamil, because what crosses the wire is
    | `arrived` and each app holds its own wording. Sending the sentence would
    | make the chat monolingual in whichever language the sender happened to
    | have set.
    |
    | Closed sets, validated on the way in. An unknown code is rejected with a
    | 422 rather than stored: a typo in an app build should fail loudly at the
    | sender rather than arrive as an empty bubble on a stranger's phone, with
    | nothing in the database to explain it.
    |
    | Adding a code is a release on both sides — server first, so a new app can
    | send it the day it ships, and an old app still has a `body` to fall back
    | on.
    */
    'quick_replies' => [

        'customer' => [
            'leave_at_door',
            'call_on_arrival',
            'coming_down',
            'wait_few_minutes',
        ],

        'rider' => [
            'on_my_way',
            'at_restaurant',
            'arrived',
            'traffic',
            'cant_find',
            'come_to_gate',
        ],
    ],

    /*
     * Lines the platform writes into the thread itself.
     *
     * Also codes, and for exactly the same reason — a system line that read
     * "Your delivery partner changed" in English on a Tamil customer's screen
     * would break the one promise this feature makes. `body` carries an
     * English copy for an app that does not know the code yet, and for the
     * support agent reading a transcript a month later.
     */
    'system_codes' => [
        'rider_changed',
        'chat_closed',
    ],
];
