<?php

/*
|--------------------------------------------------------------------------
| Push notification copy — English
|--------------------------------------------------------------------------
| Read on a lock screen, in a pocket, mid-shift. Short enough to survive
| truncation on a narrow phone, and specific enough to be worth unlocking for:
| a title that says what happened, a body that says what it means.
|
| Sent in the recipient's own locale, so keys here must exist in ta and hi too.
*/

return [

    /*
     * Sent by nexmile:test-push, which is somebody standing next to a
     * phone checking whether any of this works. Translated like the
     * rest so that check also proves the recipient's language is being
     * used, rather than only that a notification arrives.
     */
    'test' => [
        'title' => 'Nexmile test',
        'body' => 'If you can read this, push notifications are working.',
    ],

    'merchant' => [
        'new_order' => [
            'title' => 'New order',
            'body' => 'Order #:number is waiting. Accept it to start cooking.',
        ],
        'rider_assigned' => [
            'title' => 'Rider on the way',
            'body' => ':rider is coming to collect. Have the order ready.',
        ],
        'rider_waiting' => [
            'title' => 'Rider is waiting',
            'body' => ':rider is at your counter for order #:number.',
        ],
        'no_rider' => [
            'title' => 'No rider found',
            'body' => 'Order #:number still has no delivery partner. Call support before the food goes cold.',
        ],
    ],

    'rider' => [
        'offer' => [
            // The one that justifies the feature. Everything else is courtesy;
            // this is food going cold until somebody's phone buzzes.
            'title' => 'Delivery available',
            'body' => 'Pickup from :restaurant, dropping in :area. Open the app to accept.',
        ],
        'auto_offline' => [
            'title' => 'You are now offline',
            'body' => 'Three offers went unanswered. Go online again when you are ready to ride.',
        ],
    ],

    'customer' => [
        'support_reply' => [
            'title' => 'Nexmile support',
            'body' => 'There is a reply waiting for you.',
        ],
        'accepted' => [
            'title' => 'Order accepted',
            'body' => ':restaurant is cooking. About :minutes minutes.',
        ],
        'rejected' => [
            'title' => 'Order could not be accepted',
            'body' => ':reason Any payment is being refunded in full.',
        ],
        'ready' => [
            'title' => 'Your food is ready',
            'body' => 'Waiting for a delivery partner to collect it.',
        ],
        'rider_assigned' => [
            'title' => 'On its way soon',
            'body' => ':rider is collecting your order.',
        ],
        'rider_outside' => [
            'title' => 'Your rider is outside',
            'body' => ':rider has arrived with your order.',
        ],
        'picked_up' => [
            'title' => 'Out for delivery',
            'body' => 'Your order has left the restaurant. Track it in the app.',
        ],
        'delivered' => [
            'title' => 'Delivered',
            'body' => 'Enjoy your food. Tap to rate it.',
        ],
        'review_requested' => [
            'title' => 'How was your order?',
            'body' => 'A moment to rate :restaurant helps the next customer.',
        ],
        'cancelled' => [
            'title' => 'Order cancelled',
            'body' => ':reason Any payment is being refunded in full.',
        ],
    ],

    /*
     * Order chat — the customer and the rider.
     *
     * Two shapes. A typed message cannot be translated, so `:message` carries
     * the sender's own words through unchanged. A quick reply arrives as a
     * code, so each one has its own key here and is read in the recipient's
     * language — which is the whole point of the codes, and it has to hold on
     * the lock screen as much as inside the app.
     *
     * Every code in config('chat.quick_replies') must exist here in all three
     * languages. A test asserts it: a missing key renders as the key itself,
     * and "push.chat.quick.rider.arrived" on somebody's phone is worse than no
     * notification at all.
     */
    'chat' => [

        'from_rider' => [
            'title' => ':rider (Delivery partner)',
            'body' => ':message',
        ],

        'from_customer' => [
            'title' => ':name',
            'body' => ':message',
        ],

        'quick' => [

            'rider' => [
                'on_my_way' => [
                    'title' => ':rider (Delivery partner)',
                    'body' => 'On the way to collect your order.',
                ],
                'at_restaurant' => [
                    'title' => ':rider (Delivery partner)',
                    'body' => 'At the restaurant. Leaving as soon as I have it.',
                ],
                'arrived' => [
                    'title' => ':rider (Delivery partner)',
                    'body' => 'I have arrived with your order.',
                ],
                'traffic' => [
                    'title' => ':rider (Delivery partner)',
                    'body' => 'Stuck in traffic. Running a little late.',
                ],
                'cant_find' => [
                    'title' => ':rider (Delivery partner)',
                    'body' => 'I cannot find your address. Can you help?',
                ],
                'come_to_gate' => [
                    'title' => ':rider (Delivery partner)',
                    'body' => 'Could you come to the gate?',
                ],
            ],

            'customer' => [
                'leave_at_door' => [
                    'title' => ':name',
                    'body' => 'Please leave it at the door.',
                ],
                'call_on_arrival' => [
                    'title' => ':name',
                    'body' => 'Please call when you arrive.',
                ],
                'coming_down' => [
                    'title' => ':name',
                    'body' => 'Coming down now.',
                ],
                'wait_few_minutes' => [
                    'title' => ':name',
                    'body' => 'Please wait a few minutes.',
                ],
            ],
        ],
    ],

];
