<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Contracts\PushSender;
use App\Contracts\RoadDistanceProvider;
use App\Contracts\RouteProvider;
use App\Contracts\SmsSender;
use App\Contracts\SpeechProvider;
use App\Services\Discovery\RoadDistance\GoogleDistanceMatrix;
use App\Services\Discovery\RoadDistance\NullRoadDistance;
use App\Services\LiveState\Routing\GoogleDirections;
use App\Services\LiveState\Routing\GoogleRoutes;
use App\Services\LiveState\Routing\NullRoute;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\RazorpayGateway;
use App\Services\Push\FcmPushSender;
use App\Services\Push\LogPushSender;
use App\Services\Push\NullPushSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\Msg91SmsSender;
use App\Services\Sms\NullSmsSender;
use App\Services\Speech\NullSpeech;
use App\Services\Speech\SarvamSpeech;
use App\Services\Support\BpoClient;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * The support platform.
         *
         * Built even with no credential, and the client then answers null to
         * everything, which the controller turns into "support is
         * unavailable" and a phone number. Refusing to construct would turn
         * every support request into a 500 on a backend that is otherwise
         * perfectly healthy — and the natural deployment order is this
         * application first, before the token exists on either side.
         *
         * It is not silent: the client logs a warning on each call, so an
         * unconfigured install does not read as an outage.
         */
        $this->app->singleton(BpoClient::class, fn () => new BpoClient(
            baseUrl: (string) config('support.base_url'),
            token: (string) (config('support.token') ?? ''),
            timeout: (int) config('support.timeout_seconds'),
        ));
        /*
         * SMS. A closed vocabulary, and strict about it, because the way
         * this breaks is silent.
         *
         * SMS_DRIVER left at `log` on a production server writes every
         * login code to a file nobody reads. The API still answers 200, the
         * app still says "code sent", and no code arrives. Nothing in that
         * chain looks broken from either end, and the only way to find it is
         * to already suspect it.
         *
         * So a driver that cannot deliver refuses to exist in production,
         * and an unknown name is an error rather than a quiet fallback to
         * the one driver that reaches nobody.
         */
        $this->app->bind(SmsSender::class, function () {
            $driver = (string) config('sms.driver');

            return match ($driver) {
                'msg91' => $this->msg91Sender(),
                'null', 'log' => $this->pretendSmsSender($driver),
                default => throw new RuntimeException(
                    "Unknown SMS_DRIVER [{$driver}]. Use msg91, log or null."
                ),
            };
        });

        // Same shape again. With no PUSH_DRIVER the log driver is bound, so
        // the dispatch chain works end to end without a Firebase project.
        $this->app->bind(PushSender::class, function () {
            return match (config('push.driver')) {
                'fcm' => new FcmPushSender,
                'null' => new NullPushSender,
                default => new LogPushSender,
            };
        });

        /*
         * Road distance. The null driver measures nothing and every caller
         * falls back to the straight line, which is what discovery did before
         * this existed — so an unset key degrades the answer rather than
         * emptying the busiest screen in the product.
         */
        $this->app->bind(RoadDistanceProvider::class, function () {
            return match (config('discovery.road_distance.driver')) {
                'google' => new GoogleDistanceMatrix,
                default => new NullRoadDistance,
            };
        });

        /*
         * The line drawn on a customer's tracking map. The null driver
         * draws nothing and the map falls back to a moving marker with an
         * estimate from the straight line — a missing key must degrade the
         * map, never blank it while somebody waits for dinner.
         */
        /*
         * Speech, on the server rather than the handset.
         *
         * Unset means the app uses Android's own recogniser and voice,
         * which already works — so an unknown driver falls back there too,
         * loudly in the log. Refusing to boot over a typo would take the
         * whole chat down to lose a feature the phone can do itself.
         */
        $this->app->bind(SpeechProvider::class, function () {
            $driver = config('speech.provider');

            return match ($driver) {
                'sarvam' => new SarvamSpeech,
                'null', '', null => new NullSpeech,
                default => tap(new NullSpeech, fn () => Log::error(
                    'Unknown speech provider; the app will use the handset.',
                    ['provider' => $driver, 'known' => ['sarvam', 'null']],
                )),
            };
        });

        $this->app->bind(RouteProvider::class, function () {
            $driver = config('tracking.route.driver');

            return match ($driver) {
                /*
                 * The current API, and the one to use. It has a TWO_WHEELER
                 * mode, which matters at one kilometre — the legacy provider
                 * could only ask for driving and overstated every journey.
                 */
                'routes' => new GoogleRoutes,

                /*
                 * The legacy Directions API, kept for a project that already
                 * has it enabled. A Google Cloud project created today
                 * generally cannot enable it at all, so this is not an
                 * option to reach for on a new deployment.
                 */
                'google', 'directions' => new GoogleDirections,

                'null', '', null => new NullRoute,

                /*
                 * A driver nobody implemented. Logged rather than thrown:
                 * the customer's map degrades to a straight line and an
                 * estimate, which is a worse map but a working one, and a
                 * typo in an env file should not take tracking down. The
                 * line in the log is how it gets noticed, because the
                 * degraded map looks exactly like a route not configured.
                 */
                default => tap(new NullRoute, fn () => Log::error(
                    'Unknown route driver; no route will be drawn.',
                    ['driver' => $driver, 'known' => ['routes', 'google', 'null']],
                )),
            };
        });

        /*
         * Which gateway takes money.
         *
         * This used to be `default => new FakeGateway`, and that default was
         * a trap. `PAYMENT_GATEWAY=Razorpay`, or a trailing space in the
         * `.env`, or `razorpay1` from a fat finger, all fell through to a
         * gateway that issues pretend orders and a publishable key reading
         * `rzp_test_fake` — on production, with no error anywhere. The app
         * would open a checkout that cannot complete and the only symptom
         * would be a customer saying money does not go in.
         *
         * So the vocabulary is now closed. A value we do not recognise is a
         * misconfiguration, and a misconfiguration in the thing that takes
         * money should stop the request, not quietly pretend.
         */
        $this->app->bind(PaymentGateway::class, function () {
            $gateway = config('payments.gateway');

            if ($gateway === 'razorpay') {
                return new RazorpayGateway;
            }

            /*
             * Cash only, which is a real and supported state.
             *
             * Nothing reaches this instance: `topup()` and both payment
             * endpoints refuse on a null gateway before they use it. It is
             * bound rather than left unresolvable so that injecting the
             * contract does not fail on a cash-only deployment.
             */
            if ($gateway === null || $gateway === '') {
                return new FakeGateway;
            }

            if ($gateway === 'fake') {
                /*
                 * Deliberate in tests and local work — the fake signs with a
                 * real HMAC, so the verification path is genuinely exercised.
                 * Never on production, where a gateway that approves its own
                 * payments is a way to order food without paying.
                 */
                if (app()->isProduction()) {
                    throw new RuntimeException(
                        'PAYMENT_GATEWAY=fake on production. The fake gateway approves its own '
                        .'payments and must never take real money. Set PAYMENT_GATEWAY=razorpay, '
                        .'or leave it unset for cash only.'
                    );
                }

                return new FakeGateway;
            }

            throw new RuntimeException(
                "Unknown payment gateway [{$gateway}]. Use 'razorpay', or 'fake' outside "
                .'production, or leave PAYMENT_GATEWAY unset for cash only.'
            );
        });
    }

    /**
     * The real gateway, or a clear reason why not.
     *
     * Both values are checked here rather than at the moment a customer
     * taps "send code", so a half-filled `.env` is a deploy-time error
     * instead of a login that fails for one person at a time.
     */
    private function msg91Sender(): Msg91SmsSender
    {
        $key = (string) (config('sms.providers.msg91.key') ?? '');
        $template = (string) (config('sms.providers.msg91.template_id') ?? '');

        if ($key === '' || $template === '') {
            throw new RuntimeException(
                'SMS_DRIVER=msg91 needs both MSG91_AUTH_KEY and MSG91_TEMPLATE_ID. '
                .'Run `php artisan nexmile:sms-doctor` to see which is missing.'
            );
        }

        return new Msg91SmsSender(
            key: $key,
            templateId: $template,
            url: (string) config('sms.providers.msg91.url'),
            timeout: (int) config('sms.providers.msg91.timeout_seconds'),
            variableNames: (array) config('sms.providers.msg91.variables'),
        );
    }

    /**
     * A driver that does not reach a phone.
     *
     * Useful everywhere except the one place it is indistinguishable from
     * working, so it is refused there.
     */
    private function pretendSmsSender(string $driver): SmsSender
    {
        if ($this->app->environment('production')) {
            throw new RuntimeException(
                "SMS_DRIVER={$driver} refuses to run in production — no customer would ever "
                .'receive a code, and nothing would look broken. Set SMS_DRIVER=msg91.'
            );
        }

        return $driver === 'null' ? new NullSmsSender : new LogSmsSender;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerApiDocs();

        /*
         * Support messages, per customer.
         *
         * Each one may cost a model call, so this caps a bill as much as it
         * caps load. Keyed on the user rather than the IP: a whole hostel on
         * one connection is many customers, and throttling them together
         * would take support away from people who had done nothing.
         */
        RateLimiter::for('support', fn (Request $request) => Limit::perMinute(
            (int) config('support.messages_per_minute')
        )->by((string) $request->user()?->id));

        /*
         * Speech is the most expensive thing per request this platform
         * does — billed by the second of audio — and the app puts a
         * microphone button on screen that a child can lean on. Keyed on
         * the customer, so one phone cannot spend everybody's budget.
         */
        RateLimiter::for('speech', fn (Request $request) => Limit::perMinute(
            (int) config('speech.rate_limit_per_minute')
        )->by((string) $request->user()?->id));

        /*
         * Sending in an order chat. Reading is not limited — the screen polls
         * every four seconds by design — but every message sent is a push to
         * somebody riding a motorcycle, so the write side is.
         *
         * Keyed on the person, not the order: a customer with two live orders
         * is entitled to talk in both.
         */
        RateLimiter::for('chat', fn (Request $request) => Limit::perMinute(
            (int) config('chat.messages_per_minute')
        )->by((string) $request->user()?->id));

        /*
         * Banner impression and click counts.
         *
         * Deliberately loose. A customer moving quickly between screens is
         * ordinary behaviour, and these calls carry nothing anybody is billed
         * for — the limit is here to stop a looping app, not to police a
         * person. Losing a count is cheaper than blocking a screen.
         */
        RateLimiter::for('promotions', fn (Request $request) => Limit::perMinute(
            (int) config('promotions.rate_limit_per_minute')
        )->by((string) $request->user()?->id));
    }

    /**
     * One OpenAPI document per app, alongside the combined one at /docs/api.
     *
     * An app developer reading a single 94-endpoint document has to work out
     * which half belongs to them, and the answer is not obvious — `/profile`
     * is shared, `/auth` is shared, and `/orders` means something different to
     * a customer and a rider. Splitting them is the same reasoning as the
     * three Postman collections.
     */
    private function registerApiDocs(): void
    {
        /*
         * Build the documents at deploy time, not on the request that asks
         * for them.
         *
         * Scramble reflects over every route and controller to build a
         * document. Measured on the production box that is **1.5 seconds and
         * 476 KB for the customer document, on every single request** — and
         * the documents are public by design, so the app developers can read
         * them against the deployed API.
         *
         * PHP-FPM runs five workers there. Five concurrent requests to one
         * documentation URL therefore occupy the entire backend for a second
         * and a half, which is a customer who cannot order rather than a
         * developer who waits. A browser left open on the docs page
         * re-requests the document on every refresh, so that is ordinary use
         * and not an attack.
         *
         * Scramble caches **forever** once warmed, which is why this is
         * wired into `optimize` as well as sitting in the deploy sequence: a
         * deploy that skipped the warm would otherwise serve the previous
         * release's documentation indefinitely, and documentation that is
         * quietly a release behind is worse than documentation that is slow.
         */
        $this->optimizes(
            optimize: 'scramble:cache',
            clear: 'scramble:clear',
            key: 'api-docs',
        );

        /*
         * Shared by customer and rider: both sign in the same way and both
         * edit the same profile. A merchant does neither — they use
         * /merchant/login with a password.
         */
        $shared = ['api/v1/auth', 'api/v1/profile', 'api/v1/devices', 'api/v1/app'];

        $apis = [
            'customer' => [
                'title' => 'Nexmile — Customer app',
                'description' => "Everything the customer app needs.\n\n".
                    "Sign-up and sign-in are the same two calls — there is no separate registration endpoint, and the account is created on first successful verification.\n\n".
                    '**Money is a JSON number** and loses its zero fraction: ₹430.00 arrives as `430`. Read it as `num`, never `double`.

'.
                    'The wallet is closed-loop: money goes in through the gateway and comes out only as food. There is no withdrawal endpoint. Spending a balance works even when online payment is unavailable — topping up does not.',
                'prefixes' => [...$shared, 'api/v1/addresses', 'api/v1/restaurants', 'api/v1/carts', 'api/v1/orders',
                    // Home screen v2: discovery, merchandising and favourites.
                    'api/v1/home', 'api/v1/filters', 'api/v1/collections', 'api/v1/favourites',
                    // Reporting the rider who brought an order.
                    'api/v1/report-categories',
                    // Wallet: balance, statement and topping up.
                    'api/v1/wallet',
                    // Rating the app, from the profile page. Preferences ride
                    // in on the shared api/v1/profile prefix above.
                    'api/v1/feedback',
                    // The support bubble. Proxied to the BPO platform, but it
                    // is the customer app that calls it.
                    'api/v1/support',

                    // Speaking to the assistant and hearing it answer.
                    // Shared with the rider app one day; customer only today.
                    'api/v1/speech',

                    // Promoted placements: the banners a screen asks for, and
                    // the two calls that count what was seen and tapped.
                    'api/v1/promotions'],
            ],
            'rider' => [
                'title' => 'Nexmile — Rider app',
                'description' => "Everything the rider app needs.\n\n".
                    "Auth is identical to the customer app except `intended_role: \"rider\"`. The account comes back `pending` and stays that way until an admin approves the documents, so onboarding is a wizard rather than a single screen.\n\n".
                    "Register for push with `/devices` after signing in, and poll `/rider/orders/available` while the board is on screen — the board is a race between riders, so it is polled rather than pushed.\n\n".
                    'Referral bonuses pay on deliveries the invited rider completes, never on signing up. See `max_per_referral` for the "earn up to" figure rather than printing an amount into the app.',
                'prefixes' => [...$shared, 'api/v1/rider'],
            ],
            'merchant' => [
                'title' => 'Nexmile — Merchant',
                'description' => "Everything a merchant can do over the API.\n\n".
                    "Merchants sign in with a **password**, not an OTP. Registration happens on the website at nexmile.in/merchants/register.\n\n".
                    '**Menu item updates are POST, not PATCH** — PHP does not parse multipart bodies on PATCH, so a PATCH upload arrives with an empty `$_FILES`.',
                'prefixes' => ['api/v1/merchant', 'api/v1/devices'],
            ],
        ];

        foreach ($apis as $name => $api) {
            Scramble::registerApi($name, [
                'info' => [
                    'version' => config('scramble.info.version', '1.0.0'),
                    'description' => $api['description'],
                ],
            ])
                ->routes(fn (Route $route) => Str::startsWith($route->uri(), $api['prefixes']))
                ->afterOpenApiGenerated(function (OpenApi $document) use ($api) {
                    $document->info->title = $api['title'];
                });
        }
    }
}
