<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Accounts\AccountClosureService;
use App\Services\Media\ImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Profile shared by every role (EP2).
 *
 * Role-specific detail lives behind /rider/profile and /merchant/profile;
 * this covers the fields every account has.
 */
class ProfileController extends Controller
{
    /**
     * Current profile
     *
     * Includes the merchant or rider profile when the account has one.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(['merchant', 'rider', 'defaultAddress']);

        return response()->json(['data' => new UserResource($user)]);
    }

    /**
     * Update your profile
     *
     * Only name, contact details and language. Role and account status are
     * deliberately not editable here — a user must not be able to promote
     * themselves or lift a suspension.
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => [
                'sometimes', 'nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at'),
            ],
            'phone' => [
                'sometimes', 'nullable', 'string', 'regex:/^[6-9]\d{9}$/',
                Rule::unique('users', 'phone')->ignore($user->id)->whereNull('deleted_at'),
            ],
            'preferred_locale' => ['sometimes', 'in:en,ta,hi'],
        ], [
            'phone.regex' => 'Enter a valid 10-digit Indian mobile number.',
        ]);

        /*
         * Changing a verified contact clears its verification. Otherwise a
         * user could verify one number, swap in another, and appear verified
         * on a number they do not control.
         */
        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            $user->forceFill(['email_verified_at' => null]);
        }

        if (array_key_exists('phone', $data) && $data['phone'] !== $user->phone) {
            $user->forceFill(['phone_verified_at' => null]);
        }

        $user->fill($data)->save();

        return response()->json([
            'message' => 'Profile updated.',
            'data' => new UserResource($user->fresh()->load(['merchant', 'rider'])),
        ]);
    }

    /**
     * Set your profile picture
     *
     * Replaces whatever was there. Returns the whole profile rather than just
     * the new URL, so the app has one shape to bind to and does not need a
     * second call to refresh the account screen.
     *
     * The upload is resized to 256px and re-encoded before it reaches the
     * bucket — a selfie off a phone is three or four megabytes and is drawn in
     * a circle the width of a thumbnail.
     */
    public function photo(Request $request, ImageService $images): JsonResponse
    {
        $request->validate(
            ['photo' => ImageService::rules()],
            ImageService::messages('photo'),
        );

        $user = $request->user();

        /*
         * attach(), unlike the door photo, because nothing snapshots this
         * path. An order copies the address photo and a rider may still be
         * reading it an hour later, so that one cannot delete the old object
         * straight away. An avatar is read live or not at all.
         *
         * forceFill inside attach() is also the point: avatar_path is not
         * fillable, so it cannot be set from request input — see the
         * migration.
         */
        $images->attach($user, 'avatar_path', 'avatars/'.$user->id, $request->file('photo'));

        return response()->json([
            'message' => 'Profile photo saved.',
            'data' => new UserResource($user->fresh()->load(['merchant', 'rider'])),
        ]);
    }

    /**
     * Remove your profile picture
     *
     * Back to initials. The stored object is deleted too — a picture of
     * somebody's face that they have asked us to drop should not sit in a
     * bucket afterwards.
     */
    public function deletePhoto(Request $request, ImageService $images): JsonResponse
    {
        $user = $request->user();

        $images->detach($user, 'avatar_path');

        return response()->json([
            'message' => 'Profile photo removed.',
            'data' => new UserResource($user->fresh()->load(['merchant', 'rider'])),
        ]);
    }

    /**
     * Delete your account
     *
     * Soft delete, so past orders, invoices and settlement records stay intact
     * for tax and accounting purposes. All sessions are revoked.
     */
    public function destroy(Request $request, AccountClosureService $closure): JsonResponse
    {
        $user = $request->user();

        $blockers = $closure->blockers($user);

        if ($blockers !== []) {
            /*
             * 422 for the merchant storefront rule, 409 for everything else.
             *
             * The storefront rule answered 422 from before any of this existed
             * and is pinned by a test; the rest are conflicts with the current
             * state of an order or a payout, which is what 409 means. No app
             * reaches both — the paths are role-specific.
             */
            $status = count($blockers) === 1 && $blockers[0]['code'] === 'STOREFRONT_OPEN' ? 422 : 409;

            return response()->json([
                // Shown as it is. The sentences carry amounts an app cannot
                // word for itself.
                'message' => $blockers[0]['message'],
                'blockers' => $blockers,
            ], $status);
        }

        $forfeited = $closure->forfeitedBalance($user);

        $closure->close($user);

        return response()->json([
            'message' => 'Your account has been closed.',
            // Named so the app can say what was given up, on the screen that
            // confirms it rather than in a support ticket a week later.
            'forfeited_wallet_balance' => $forfeited,
        ]);
    }

    /**
     * Can this account be closed?
     *
     * Asked before the button is offered, so the reason appears on the settings
     * screen rather than after somebody has tapped "delete my account" and
     * steeled themselves for it.
     *
     * `forfeited_wallet_balance` is what closing gives up. The balance is
     * closed-loop and cannot be withdrawn, so it is never a reason to refuse —
     * but it is a number worth putting in front of somebody first.
     */
    public function closureState(Request $request, AccountClosureService $closure): JsonResponse
    {
        $user = $request->user();
        $blockers = $closure->blockers($user);

        return response()->json([
            'data' => [
                'can_close' => $blockers === [],
                'blockers' => $blockers,
                'forfeited_wallet_balance' => $closure->forfeitedBalance($user),
                /*
                 * Said out loud because "delete my account" reads as "erase
                 * everything about me", and that is not what happens — nor what
                 * the law allows for records of money that moved.
                 */
                'retained' => [
                    'Past orders and invoices, for tax and accounting.',
                    'Identity and bank documents already verified, for as long as the privacy policy states.',
                ],
            ],
        ]);
    }

    /**
     * Your preferences
     *
     * Veg mode and whether offers may be pushed. Stored against the account,
     * not the handset, so both follow the customer to a new phone.
     *
     * Theme and app language are not here on purpose: those belong to the
     * device. A customer who picks dark mode on a tablet has said nothing
     * about their phone.
     */
    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->preferenceState($request->user())]);
    }

    /**
     * Change your preferences
     *
     * Send only what changed. Both values come back either way, so the app
     * never has to merge a partial answer into what it already had.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'veg_mode' => ['sometimes', 'boolean'],
            'promotional_notifications' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        /*
         * An empty body is accepted rather than refused. The app sends one
         * field per toggle, and a 422 for "you changed nothing" would be an
         * error message about a tap that did no harm.
         */
        if ($data !== []) {
            $user->fill($data)->save();
        }

        return response()->json([
            'message' => 'Preferences saved.',
            'data' => $this->preferenceState($user),
        ]);
    }

    /**
     * Cast explicitly rather than leaned on the model's casts, so the app is
     * given real JSON booleans and never the 1 and 0 a driver might hand back.
     *
     * @return array<string, bool>
     */
    private function preferenceState(User $user): array
    {
        return [
            'veg_mode' => (bool) $user->veg_mode,
            'promotional_notifications' => (bool) $user->promotional_notifications,
        ];
    }
}
