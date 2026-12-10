<?php

use App\Http\Controllers\Api\Internal\OrderContextController as InternalOrderContextController;
use App\Http\Controllers\Api\Internal\SupportActionController as InternalSupportActionController;
use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\Admin\DispatchController as AdminDispatchController;
use App\Http\Controllers\Api\V1\Admin\KycReviewController;
use App\Http\Controllers\Api\V1\Auth\OtpAuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\FavouriteController;
use App\Http\Controllers\Api\V1\FeedbackController;
use App\Http\Controllers\Api\V1\FilterController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\Merchant\AuthController as MerchantAuthController;
use App\Http\Controllers\Api\V1\Merchant\CategoryController;
use App\Http\Controllers\Api\V1\Merchant\KycController as MerchantKycController;
use App\Http\Controllers\Api\V1\Merchant\MenuItemController;
use App\Http\Controllers\Api\V1\Merchant\OptionGroupController;
use App\Http\Controllers\Api\V1\Merchant\OrderController as MerchantOrderController;
use App\Http\Controllers\Api\V1\Merchant\ProfileController as MerchantProfileController;
use App\Http\Controllers\Api\V1\Merchant\StorefrontController;
use App\Http\Controllers\Api\V1\OrderChatController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PromotionController;
use App\Http\Controllers\Api\V1\RestaurantController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\Rider\EarningsController as RiderEarningsController;
use App\Http\Controllers\Api\V1\Rider\KycController as RiderKycController;
use App\Http\Controllers\Api\V1\Rider\LocationController as RiderLocationController;
use App\Http\Controllers\Api\V1\Rider\OfferController as RiderOfferController;
use App\Http\Controllers\Api\V1\Rider\OrderChatController as RiderOrderChatController;
use App\Http\Controllers\Api\V1\Rider\OrderController as RiderOrderController;
use App\Http\Controllers\Api\V1\Rider\PayoutController as RiderPayoutController;
use App\Http\Controllers\Api\V1\Rider\ProfileController as RiderProfileController;
use App\Http\Controllers\Api\V1\Rider\ReferralController as RiderReferralController;
use App\Http\Controllers\Api\V1\RiderReportController;
use App\Http\Controllers\Api\V1\SpeechController;
use App\Http\Controllers\Api\V1\SupportController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Provider webhooks
|--------------------------------------------------------------------------
| Outside the versioned group and unauthenticated by necessity — Razorpay has
| no token to present. The signature is the only thing between this URL and a
| stranger pushing unpaid orders into kitchens, so it is checked before
| anything else is read.
|
| Also outside `throttle`: the provider retries on failure, and rate-limiting
| a retry storm turns one lost payment into many.
*/
Route::post('webhooks/razorpay', [WebhookController::class, 'razorpay'])->name('webhooks.razorpay');

// Names are prefixed with `api.` so they never collide with the web routes.
Route::prefix('v1')->name('api.v1.')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | App configuration — read at startup, no token needed
    |--------------------------------------------------------------------------
    |
    | The support number has to be reachable before anybody has signed in,
    | which is exactly when somebody is stuck and wants to phone a human.
    | Nothing here is private or per-customer.
    */
    Route::get('app/config', [AppConfigController::class, 'show'])->name('app.config');

    /*
    |--------------------------------------------------------------------------
    | Mobile OTP auth — EP2, all roles
    |--------------------------------------------------------------------------
    */
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('otp/request', [OtpAuthController::class, 'request'])->name('otp.request');
        Route::post('otp/verify', [OtpAuthController::class, 'verify'])->name('otp.verify');
        Route::post('refresh', [OtpAuthController::class, 'refresh'])->name('refresh');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('me', [OtpAuthController::class, 'me'])->name('me');
            Route::post('logout', [OtpAuthController::class, 'logout'])->name('logout');
            Route::post('logout-all', [OtpAuthController::class, 'logoutAll'])->name('logout-all');
            Route::get('sessions', [OtpAuthController::class, 'sessions'])->name('sessions');
            Route::delete('sessions/{session}', [OtpAuthController::class, 'revokeSession'])->name('sessions.revoke');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Profile — every role
    |--------------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
        /*
         * Closing an account, which Google Play requires be possible from
         * inside the app.
         *
         * `closure` is asked first, so the settings screen can say why the
         * button is unavailable instead of explaining it after somebody has
         * tapped it and braced themselves.
         */
        Route::get('profile/closure', [ProfileController::class, 'closureState'])->name('profile.closure');
        Route::delete('profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

        // A profile picture. POST to set or replace, DELETE to go back to
        // initials. Resized to 256px before it is stored, like every other
        // image we keep.
        Route::post('profile/photo', [ProfileController::class, 'photo'])->name('profile.photo');
        Route::delete('profile/photo', [ProfileController::class, 'deletePhoto'])->name('profile.photo.destroy');

        // Veg mode and offer notifications. Against the account, so they
        // follow the customer to a new phone.
        Route::get('profile/preferences', [ProfileController::class, 'preferences'])->name('profile.preferences');
        Route::patch('profile/preferences', [ProfileController::class, 'updatePreferences'])
            ->name('profile.preferences.update');

        // Rate the app. Not a review of a restaurant, a rider or an order.
        Route::post('feedback', [FeedbackController::class, 'store'])->name('feedback.store');

        /*
        |----------------------------------------------------------------------
        | In-app support — the bubble
        |----------------------------------------------------------------------
        |
        | Proxied to the BPO platform, which owns the conversation and the AI.
        | Nothing here is stored in Nexmile: this layer establishes who the
        | customer is and whether an order is theirs, and passes the rest on.
        |
        | Sending is throttled because each message may cost a model call — a
        | limit on the bill as much as on load.
        */
        Route::get('support/entry', [SupportController::class, 'entry'])->name('support.entry');
        Route::post('support/conversations', [SupportController::class, 'store'])->name('support.store');
        Route::get('support/conversations/{conversation}', [SupportController::class, 'show'])->name('support.show');
        Route::get('support/conversations/{conversation}/messages', [SupportController::class, 'messages'])->name('support.messages');

        Route::post('support/conversations/{conversation}/messages', [SupportController::class, 'send'])
            ->middleware('throttle:support')->name('support.send');

        // The customer tapping one of the orders the assistant offered.
        // Throttled with sending, because it also asks for a reply.
        Route::post('support/conversations/{conversation}/order', [SupportController::class, 'selectOrder'])
            ->middleware('throttle:support')->name('support.order');

        Route::post('support/conversations/{conversation}/handover', [SupportController::class, 'handover'])->name('support.handover');
        Route::post('support/conversations/{conversation}/close', [SupportController::class, 'close'])->name('support.close');
        Route::post('support/messages/{message}/feedback', [SupportController::class, 'feedback'])->name('support.feedback');

        /*
         * Speaking to the assistant, and hearing it answer.
         *
         * On the server because the speech key is billed per second of
         * audio and a key inside an APK is a key anyone can pull out of
         * it. Neither endpoint talks to the assistant: audio becomes
         * words, the app sends those words as an ordinary message, and
         * reads the reply back. Voice and text stay one conversation.
         *
         * 503 when no provider is configured, which tells the app to use
         * the handset rather than to show an error.
         */
        Route::post('speech/transcribe', [SpeechController::class, 'transcribe'])
            ->middleware('throttle:speech')->name('speech.transcribe');
        Route::post('speech/speak', [SpeechController::class, 'speak'])
            ->middleware('throttle:speech')->name('speech.speak');

        /*
        |----------------------------------------------------------------------
        | Customer address book — EP2, feeds EP4 discovery
        |----------------------------------------------------------------------
        */
        Route::prefix('addresses')->name('addresses.')->group(function () {
            Route::get('/', [AddressController::class, 'index'])->name('index');
            Route::post('/', [AddressController::class, 'store'])->name('store');
            Route::get('{address}', [AddressController::class, 'show'])->name('show');
            Route::patch('{address}', [AddressController::class, 'update'])->name('update');
            Route::post('{address}/default', [AddressController::class, 'makeDefault'])->name('default');

            // A photo of the door, for the rider who has to find it.
            Route::post('{address}/photo', [AddressController::class, 'photo'])->name('photo');
            Route::delete('{address}/photo', [AddressController::class, 'deletePhoto'])->name('photo.destroy');

            Route::delete('{address}', [AddressController::class, 'destroy'])->name('destroy');
        });

        /*
        |----------------------------------------------------------------------
        | Restaurant discovery and menu browsing — EP3, EP4
        |----------------------------------------------------------------------
        | Not role-gated. A rider ordering dinner and a merchant ordering from
        | the shop opposite are both customers here — see docs/ROLES.md.
        */
        /*
         * The home screen as ordered sections, and the filter sheet's own
         * definitions. Both exist so that merchandising and filtering can
         * change from the server rather than through a Play Store release.
         */
        Route::get('home', [HomeController::class, 'index'])->name('home');

        /*
         * Promoted placements: banners on the screens that are not home.
         *
         * Home keeps serving its own inside `GET /home` — a second call to
         * draw the first screen somebody opens is the one request worth not
         * making. Everything else asks here.
         *
         * The two tracking calls are throttled and always answer 202. A count
         * that fails must never become an error the app has to handle; the
         * worst case is a banner undercounted, which is the right way round.
         */
        Route::prefix('promotions')->name('promotions.')->group(function () {
            Route::get('/', [PromotionController::class, 'index'])->name('index');

            Route::post('impressions', [PromotionController::class, 'impressions'])
                ->middleware('throttle:promotions')->name('impressions');

            Route::post('{banner}/click', [PromotionController::class, 'click'])
                ->whereNumber('banner')
                ->middleware('throttle:promotions')->name('click');
        });

        Route::get('filters', [FilterController::class, 'index'])->name('filters');
        Route::get('report-categories', [RiderReportController::class, 'categories'])->name('report-categories');
        Route::get('collections/{slug}', [CollectionController::class, 'show'])->name('collections.show');
        /*
         * Push registration, shared by both apps. A rider's phone is in their
         * pocket with the screen off, and a suspended app's socket is dead —
         * this is the only route to someone who is not looking at a screen.
         */
        Route::post('devices', [DeviceTokenController::class, 'store'])->name('devices.store');
        Route::delete('devices', [DeviceTokenController::class, 'destroy'])->name('devices.destroy');
        Route::get('favourites', [FavouriteController::class, 'index'])->name('favourites.index');

        Route::prefix('restaurants')->name('restaurants.')->group(function () {
            Route::get('/', [RestaurantController::class, 'index'])->name('index');
            // Before {restaurant}, or the literal path is read as an id.
            Route::get('deals', [RestaurantController::class, 'deals'])->name('deals');
            Route::get('{restaurant}', [RestaurantController::class, 'show'])->name('show');
            Route::get('{restaurant}/menu', [RestaurantController::class, 'menu'])->name('menu');
            // What people actually wrote. Without this the comment box asks a
            // customer to write something nobody will ever read.
            Route::get('{restaurant}/reviews', [RestaurantController::class, 'reviews'])->name('reviews');

            // The bookmark on a restaurant card.
            Route::post('{restaurant}/favourite', [FavouriteController::class, 'store'])->name('favourite.store');
            Route::delete('{restaurant}/favourite', [FavouriteController::class, 'destroy'])->name('favourite.destroy');

            /*
             * One cart per restaurant. Glancing at another shop does not empty
             * the basket you already started.
             */
            Route::prefix('{restaurant}/cart')->name('cart.')->group(function () {
                Route::get('/', [CartController::class, 'show'])->name('show');
                Route::post('items', [CartController::class, 'store'])->name('items.store');
                Route::patch('items/{item}', [CartController::class, 'updateItem'])->name('items.update');
                Route::delete('items/{item}', [CartController::class, 'destroyItem'])->name('items.destroy');
                Route::delete('/', [CartController::class, 'clear'])->name('clear');
                Route::post('checkout', [CartController::class, 'checkout'])->name('checkout');
            });
        });

        Route::get('carts', [CartController::class, 'index'])->name('carts.index');

        /*
        |----------------------------------------------------------------------
        | Wallet
        |----------------------------------------------------------------------
        | A closed-loop balance. Money goes in through the gateway and comes
        | out only as food — there is no withdrawal route here, and adding
        | one is a legal decision rather than a product one.
        */
        Route::prefix('wallet')->name('wallet.')->group(function () {
            Route::get('/', [WalletController::class, 'show'])->name('show');
            Route::post('topups', [WalletController::class, 'topup'])->name('topups.store');
            Route::post('topups/{topup}/verify', [WalletController::class, 'verify'])->name('topups.verify');
        });

        /*
        |----------------------------------------------------------------------
        | The customer's own orders — EP5, EP9
        |----------------------------------------------------------------------
        */
        Route::prefix('orders')->name('orders.')->group(function () {
            Route::get('/', [OrderController::class, 'index'])->name('index');
            Route::get('{order}', [OrderController::class, 'show'])->name('show');
            Route::get('{order}/track', [OrderController::class, 'track'])->name('track');
            Route::get('{order}/invoice', [OrderController::class, 'invoice'])->name('invoice');

            // Order again: the same basket back, minus whatever the kitchen
            // no longer sells.
            Route::post('{order}/reorder', [OrderController::class, 'reorder'])->name('reorder');

            /*
             * Payment (EP6). `start` returns what the Razorpay SDK needs;
             * `confirm` reports back what it produced. Neither is the
             * authority — the webhook is — but confirming lets the customer's
             * screen react without waiting for it.
             */
            Route::post('{order}/payment', [PaymentController::class, 'start'])->name('payment.start');
            Route::post('{order}/payment/confirm', [PaymentController::class, 'confirm'])->name('payment.confirm');
            Route::post('{order}/cancel', [OrderController::class, 'cancel'])->name('cancel');

            /*
             * Ratings (EP12). One per order, only after delivery — the order is
             * the proof the person actually ate there.
             */
            Route::get('{order}/review', [ReviewController::class, 'show'])->name('review.show');
            Route::post('{order}/review', [ReviewController::class, 'store'])->name('review.store');

            /*
             * Reporting the rider. A star rating does not carry "he shouted
             * at me", and there was nowhere else to say it.
             */
            Route::post('{order}/report-rider', [RiderReportController::class, 'store'])->name('report-rider');

            /*
             * Chatting to the delivery partner.
             *
             * Nothing appears in either app until the `chat` object on tracking
             * says `enabled` — which happens the moment a rider is assigned, so
             * the feature switches on from here rather than in a release.
             *
             * Reading is not throttled: the screen polls every four seconds
             * while it is open and that is the design, not abuse. Sending is,
             * because each one is a push to somebody on a motorcycle.
             */
            Route::get('{order}/chat/messages', [OrderChatController::class, 'index'])->name('chat.index');
            Route::post('{order}/chat/messages', [OrderChatController::class, 'store'])
                ->middleware('throttle:chat')->name('chat.store');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Rider — EP2
    |--------------------------------------------------------------------------
    */
    Route::prefix('rider')->name('rider.')->middleware(['auth:sanctum', 'role:rider'])->group(function () {
        Route::get('profile', [RiderProfileController::class, 'show'])->name('profile.show');
        Route::patch('profile', [RiderProfileController::class, 'update'])->name('profile.update');
        Route::post('duty-status', [RiderProfileController::class, 'setDutyStatus'])->name('duty-status');

        Route::prefix('kyc')->name('kyc.')->group(function () {
            Route::get('/', [RiderKycController::class, 'show'])->name('show');
            Route::patch('details', [RiderKycController::class, 'updateDetails'])->name('details');
            Route::post('documents', [RiderKycController::class, 'upload'])->name('documents.upload');
            Route::delete('documents/{document}', [RiderKycController::class, 'destroy'])->name('documents.destroy');
            Route::post('submit', [RiderKycController::class, 'submit'])->name('submit');
        });

        /*
        |----------------------------------------------------------------------
        | Working a shift — EP8, EP9, EP10
        |----------------------------------------------------------------------
        */
        Route::post('location', [RiderLocationController::class, 'store'])->name('location');

        /*
         * Earnings (EP13). The first question every delivery partner asks at
         * the end of a shift, and the one the product could not answer at all.
         */
        Route::get('earnings', [RiderEarningsController::class, 'index'])->name('earnings');
        Route::get('orders/{order}/quote', [RiderEarningsController::class, 'quote'])->name('earnings.quote');

        /*
         * Referrals. A rider recruiting a rider is the cheapest hiring there
         * is, and every rupee here is attached to deliveries the new rider
         * actually made rather than to an account existing.
         */
        /*
         * What actually reached the bank, week by week, and what was taken
         * out on the way. Earnings have been visible per order for a while;
         * this is the part a rider checks against their passbook.
         */
        Route::get('payouts', [RiderPayoutController::class, 'index'])->name('payouts.index');
        Route::get('payouts/{payout}', [RiderPayoutController::class, 'show'])->name('payouts.show');

        Route::get('referrals', [RiderReferralController::class, 'index'])->name('referrals.index');
        Route::post('referrals', [RiderReferralController::class, 'store'])->name('referrals.store');
        Route::get('referrals/{referral}', [RiderReferralController::class, 'show'])->name('referrals.show');

        /*
         * Offers — the ringing order card (EP7).
         *
         * A data push starts the ring; these are the truth about it. The app
         * reads \`current\` on cold start and on coming back from the
         * background, because a data message can be dropped, duplicated, or
         * land on a phone that was switched off — and a card for an order
         * somebody else collected ten minutes ago is worse than no card.
         *
         * accept answers 409 when another rider was faster and 410 when the
         * window closed. Those mean different things to the popup.
         */
        Route::prefix('offers')->name('offers.')->group(function () {
            Route::get('current', [RiderOfferController::class, 'current'])->name('current');
            Route::post('{offer}/accept', [RiderOfferController::class, 'accept'])->name('accept');
            Route::post('{offer}/reject', [RiderOfferController::class, 'reject'])->name('reject');
        });

        Route::prefix('orders')->name('orders.')->group(function () {
            // Fixed segment first, or 'available' is read as an order id.
            Route::get('available', [RiderOrderController::class, 'available'])->name('available');
            Route::get('/', [RiderOrderController::class, 'index'])->name('index');
            Route::get('{order}', [RiderOrderController::class, 'show'])->name('show');

            /*
             * Turn-by-turn to the restaurant or the customer, so the rider
             * navigates inside our app rather than being handed to Google
             * Maps with the order screen left behind it.
             *
             * Every call is billed against a ~₹29 delivery fee, which is why
             * there is a cooldown and a per-order ceiling behind it.
             */
            Route::get('{order}/route', [RiderOrderController::class, 'route'])->name('route');
            Route::post('{order}/accept', [RiderOrderController::class, 'accept'])->name('accept');
            Route::post('{order}/reached-restaurant', [RiderOrderController::class, 'reachedRestaurant'])->name('reached-restaurant');
            Route::post('{order}/pickup', [RiderOrderController::class, 'pickup'])->name('pickup');
            Route::post('{order}/reached-customer', [RiderOrderController::class, 'reachedCustomer'])->name('reached-customer');
            Route::post('{order}/release', [RiderOrderController::class, 'release'])->name('release');
            Route::post('{order}/deliver', [RiderOrderController::class, 'deliver'])->name('deliver');

            /*
             * The rider's end of the same conversation.
             *
             * Scoped to this rider's own thread: an order released and taken by
             * somebody else carries talk of a stranger's gate code, and the
             * rider who takes over starts on an empty screen.
             */
            Route::get('{order}/chat/messages', [RiderOrderChatController::class, 'index'])->name('chat.index');
            Route::post('{order}/chat/messages', [RiderOrderChatController::class, 'store'])
                ->middleware('throttle:chat')->name('chat.store');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Admin — EP2 KYC review
    |--------------------------------------------------------------------------
    */
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'role:admin'])->group(function () {
        Route::get('kyc/queue', [KycReviewController::class, 'queue'])->name('kyc.queue');
        Route::get('kyc/{type}/{id}/documents', [KycReviewController::class, 'documents'])->name('kyc.documents');
        Route::post('kyc/documents/{document}/review', [KycReviewController::class, 'reviewDocument'])->name('kyc.documents.review');
        Route::post('kyc/{type}/{id}/verify', [KycReviewController::class, 'verify'])->name('kyc.verify');
        Route::post('kyc/{type}/{id}/reject', [KycReviewController::class, 'reject'])->name('kyc.reject');
        Route::post('kyc/{type}/{id}/status', [KycReviewController::class, 'setUserStatus'])->name('kyc.status');

        /*
         * Orders dispatch could not place (EP7). \`no_rider_found\` is a real
         * outcome, and the alternative to a screen for it is a customer
         * ringing a phone number nobody answers.
         *
         * An order \*stuck\* in \`searching\` rather than failed almost always
         * means the queue worker is not running — every timeout in dispatch
         * is a delayed job — so the list reports both and says which.
         */
        Route::get('dispatch/stranded', [AdminDispatchController::class, 'stranded'])->name('dispatch.stranded');
        Route::post('dispatch/{order}/retry', [AdminDispatchController::class, 'retry'])->name('dispatch.retry');
        Route::post('dispatch/{order}/assign', [AdminDispatchController::class, 'assign'])->name('dispatch.assign');
    });

    /*
    |--------------------------------------------------------------------------
    | Merchant Portal — EP2 Auth & Onboarding
    |--------------------------------------------------------------------------
    */
    Route::prefix('merchant')->name('merchant.')->group(function () {
        Route::post('register', [MerchantAuthController::class, 'register'])->name('register');
        Route::post('login', [MerchantAuthController::class, 'login'])->name('login');

        Route::middleware(['auth:sanctum', 'role:merchant'])->group(function () {
            Route::get('me', [MerchantAuthController::class, 'me'])->name('me');
            Route::post('logout', [MerchantAuthController::class, 'logout'])->name('logout');

            Route::get('profile', [MerchantProfileController::class, 'show'])->name('profile.show');
            Route::patch('profile', [MerchantProfileController::class, 'update'])->name('profile.update');
            Route::post('accepting-orders', [MerchantProfileController::class, 'setAcceptingOrders'])->name('accepting-orders');

            /*
            |------------------------------------------------------------------
            | Storefront presentation and opening hours — EP3, feeds EP4
            |------------------------------------------------------------------
            */
            Route::post('storefront/image', [StorefrontController::class, 'uploadImage'])->name('storefront.image.upload');
            Route::delete('storefront/image/{type}', [StorefrontController::class, 'destroyImage'])->name('storefront.image.destroy');
            Route::get('storefront/hours', [StorefrontController::class, 'hours'])->name('storefront.hours.show');
            Route::put('storefront/hours', [StorefrontController::class, 'setHours'])->name('storefront.hours.update');

            Route::prefix('kyc')->name('kyc.')->group(function () {
                Route::get('/', [MerchantKycController::class, 'show'])->name('show');
                Route::post('documents', [MerchantKycController::class, 'upload'])->name('documents.upload');
                Route::delete('documents/{document}', [MerchantKycController::class, 'destroy'])->name('documents.destroy');
                Route::post('submit', [MerchantKycController::class, 'submit'])->name('submit');
            });

            /*
            |------------------------------------------------------------------
            | EP3 — Menu management
            |------------------------------------------------------------------
            | Every route resolves its record through the authenticated
            | merchant, so another merchant's id is a 404, not an edit.
            */
            Route::apiResource('categories', CategoryController::class)
                ->only(['index', 'store', 'update', 'destroy']);

            Route::prefix('menu-items')->name('menu-items.')->group(function () {
                Route::get('/', [MenuItemController::class, 'index'])->name('index');
                Route::post('/', [MenuItemController::class, 'store'])->name('store');
                // Fixed segment first, or 'reorder' is read as an item id.
                Route::post('reorder', [MenuItemController::class, 'reorder'])->name('reorder');
                Route::get('{item}', [MenuItemController::class, 'show'])->name('show');
                Route::post('{item}', [MenuItemController::class, 'update'])->name('update');
                Route::post('{item}/availability', [MenuItemController::class, 'setAvailability'])->name('availability');
                Route::delete('{item}/image', [MenuItemController::class, 'destroyImage'])->name('image.destroy');
                Route::delete('{item}', [MenuItemController::class, 'destroy'])->name('destroy');

                // Customisation: "Spice level", "Add-ons", "Choose your rice".
                Route::get('{item}/option-groups', [OptionGroupController::class, 'index'])->name('option-groups.index');
                Route::post('{item}/option-groups', [OptionGroupController::class, 'store'])->name('option-groups.store');
            });

            Route::patch('option-groups/{group}', [OptionGroupController::class, 'update'])->name('option-groups.update');
            Route::delete('option-groups/{group}', [OptionGroupController::class, 'destroy'])->name('option-groups.destroy');
            Route::post('options/{option}/availability', [OptionGroupController::class, 'setOptionAvailability'])->name('options.availability');

            /*
            |------------------------------------------------------------------
            | EP5/EP8 — Orders
            |------------------------------------------------------------------
            */
            Route::prefix('orders')->name('orders.')->group(function () {
                Route::get('/', [MerchantOrderController::class, 'index'])->name('index');
                Route::get('{order}', [MerchantOrderController::class, 'show'])->name('show');
                Route::post('{order}/accept', [MerchantOrderController::class, 'accept'])->name('accept');
                Route::post('{order}/reject', [MerchantOrderController::class, 'reject'])->name('reject');
                // Cancelling after accepting is a different act from rejecting.
                Route::post('{order}/cancel', [MerchantOrderController::class, 'cancel'])->name('cancel');
                Route::post('{order}/preparing', [MerchantOrderController::class, 'preparing'])->name('preparing');
                Route::post('{order}/ready', [MerchantOrderController::class, 'ready'])->name('ready');
            });
        });
    });
});

/*
|--------------------------------------------------------------------------
| Internal service API — section 9 of the AI BPO specification
|--------------------------------------------------------------------------
|
| Called by machines, not by people. Everything here is authenticated as a
| ServiceClient holding a named scope, rate limited per client, and written
| to service_api_logs whether it succeeds or fails.
|
| Separate from /api/v1 on purpose. The apps' API answers for whoever is
| holding the token; this one answers about somebody else entirely, which is
| a different enough promise to deserve a different door. It is also excluded
| from the three app documents for the same reason — see
| AppServiceProvider::registerApiDocs().
|
| Nothing here moves money, changes an order's state or exposes a delivery
| address. Those stay where the customer's own consent and the platform's own
| workflows already cover them.
*/
Route::prefix('internal/v1')->name('internal.v1.')->middleware('auth:sanctum')->group(function () {
    Route::get('customers/{customer}', [InternalOrderContextController::class, 'customer'])
        ->middleware('service:customers.read')->name('customers.show');

    Route::get('customers/{customer}/orders', [InternalOrderContextController::class, 'customerOrders'])
        ->middleware('service:orders.read')->name('customers.orders');

    Route::get('orders/{order}', [InternalOrderContextController::class, 'order'])
        ->middleware('service:orders.read')->name('orders.show');

    Route::get('merchants/{merchant}', [InternalOrderContextController::class, 'merchant'])
        ->middleware('service:merchants.read')->name('merchants.show');

    /*
     * Keyed on the order, not the rider. A support system has no business
     * asking where a named rider is; it has every business asking where the
     * food on this order has got to.
     */
    Route::get('orders/{order}/delivery-status', [InternalOrderContextController::class, 'deliveryStatus'])
        ->middleware('service:riders.read')->name('orders.delivery-status');

    Route::post('support-tickets', [InternalSupportActionController::class, 'ticket'])
        ->middleware('service:tickets.write')->name('support-tickets.store');

    // The BPO platform asking us to nudge a customer. No message text
    // crosses this door; see the controller.
    Route::post('support-notifications', [InternalSupportActionController::class, 'notifyReply'])
        ->middleware('service:support.notify')->name('support-notifications.store');

    // Read-only, and staying that way. Nexmile issues refunds; callers ask.
    Route::post('refunds/eligibility-check', [InternalSupportActionController::class, 'refundEligibility'])
        ->middleware('service:refunds.check')->name('refunds.eligibility');
});
