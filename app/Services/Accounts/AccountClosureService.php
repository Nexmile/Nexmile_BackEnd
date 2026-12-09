<?php

namespace App\Services\Accounts;

use App\Enums\RiderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\RiderPayout;
use App\Models\User;
use App\Models\Wallet;

/**
 * Whether an account may be closed, and what closing it actually does.
 *
 * Google Play requires that a person can delete their account from inside the
 * app. It does not require that they can do so in the middle of a delivery, and
 * the two riders' cases below are the ones where "yes, immediately" would cause
 * real harm: food nobody is carrying any more, and wages nobody is owed to.
 *
 * So this refuses in exactly two situations and allows every other one. A rule
 * that refused more than that would fail the Play requirement; one that refused
 * less would lose somebody's money.
 */
class AccountClosureService
{
    /**
     * Reasons this account cannot close yet.
     *
     * Each is a code and a sentence. The code is for an app that wants to
     * branch — offer "view your order" against ORDER_IN_HAND — and the
     * sentence is written to be shown as it is, because an app cannot word
     * "₹1,240 is still owed to you" without knowing the number.
     *
     * @return list<array{code: string, message: string}>
     */
    public function blockers(User $user): array
    {
        $blockers = [];

        /*
         * An order in hand, either end of it.
         *
         * A customer who deletes mid-delivery has food arriving at an address
         * attached to an account that no longer exists, and a rider standing at
         * their door with nobody to hand it to. A rider who deletes mid-delivery
         * leaves a paid-for order that the dispatch board will not re-offer,
         * because as far as it is concerned the order is assigned.
         */
        if ($this->hasOrderInHand($user)) {
            $blockers[] = [
                'code' => 'ORDER_IN_HAND',
                'message' => $user->role === UserRole::Rider
                    ? 'Finish or hand back the delivery you are carrying before closing your account.'
                    : 'You have an order on its way. You can close your account once it arrives.',
            ];
        }

        if ($user->role === UserRole::Rider) {
            $owed = $this->owedToRider($user);

            /*
             * Money owed.
             *
             * Deleting the account that a payout is calculated against is how
             * earnings quietly disappear: the statement exists, the bank
             * details were on the rider, and nobody is left to chase it. Paid
             * first, closed second — and the sentence carries the amount,
             * because "you are owed money" without a figure is not something
             * anybody can act on.
             */
            if ($owed > 0) {
                $blockers[] = [
                    'code' => 'PAYOUT_OWED',
                    'message' => '₹'.number_format($owed, 2).' is still to be paid to you. '
                        .'Your account can be closed once that payout has been settled.',
                ];
            }
        }

        // Shipped behaviour, left as it is: a merchant with a live storefront
        // cannot vanish mid-service. Answered 422 rather than 409 since before
        // these rules existed, and no app reaches both paths.
        if ($user->role === UserRole::Merchant && $user->merchant?->is_accepting_orders) {
            $blockers[] = [
                'code' => 'STOREFRONT_OPEN',
                'message' => 'Stop accepting orders before closing your account.',
            ];
        }

        return $blockers;
    }

    /**
     * Close it.
     *
     * A soft delete, deliberately. Past orders, invoices, settlement statements
     * and tax records refer to this person, and a hard delete would either
     * orphan them or take them with it — and India's tax rules require the
     * financial records to survive for years after somebody stops using an app.
     *
     * **KYC documents are kept, and that is on purpose.** A rider's licence,
     * PAN and bank proof are what evidence the payments already made to them.
     * They stay in the private bucket, reachable by nobody but an admin
     * answering an audit, and are covered by the retention period in the
     * privacy policy rather than by this request.
     *
     * Every session goes immediately. Whatever else closing an account means,
     * it means the phone in somebody's hand stops working.
     */
    public function close(User $user): void
    {
        /*
         * Off duty first, inside the same action.
         *
         * A deleted rider left `available` sits in the dispatch pool and gets
         * offered orders, because the board reads duty status and knows nothing
         * about soft deletes. The offer would ring on a phone that can no
         * longer sign in.
         */
        if ($user->role === UserRole::Rider && $user->rider !== null) {
            $user->rider->forceFill(['duty_status' => RiderStatus::Offline])->save();
        }

        $user->tokens()->delete();
        $user->delete();
    }

    /**
     * The wallet balance that closing the account gives up, if any.
     *
     * Reported, never a blocker. The balance is closed-loop and cannot be paid
     * out to a bank account by design, so refusing to close the account over it
     * would trap somebody in an app they want to leave — and Play requires that
     * deletion be possible. Naming the amount is the app's cue to confirm
     * before it calls, which is where a warning belongs.
     */
    public function forfeitedBalance(User $user): float
    {
        return (float) (Wallet::where('user_id', $user->id)->value('balance') ?? 0);
    }

    private function hasOrderInHand(User $user): bool
    {
        if ($user->role === UserRole::Rider) {
            return $user->rider !== null
                && Order::query()->where('rider_id', $user->rider->id)->active()->exists();
        }

        return Order::query()->where('user_id', $user->id)->active()->exists();
    }

    /**
     * What a rider is owed and has not been sent.
     *
     * Two halves, because a week that has not been run yet has no statement to
     * read. The first is statements calculated and not paid; the second is
     * deliveries since the last statement ended, which is where a rider who
     * quits on a Wednesday keeps three days of earnings.
     */
    private function owedToRider(User $user): float
    {
        $rider = $user->rider;

        if ($rider === null) {
            return 0.0;
        }

        $unpaidStatements = (float) RiderPayout::query()
            ->where('rider_id', $rider->id)
            ->payable()
            ->sum('net');

        $lastPeriodEnd = RiderPayout::query()
            ->where('rider_id', $rider->id)
            ->max('period_end');

        $sinceLastStatement = (float) Order::query()
            ->where('rider_id', $rider->id)
            ->whereNotNull('delivered_at')
            ->whereNotNull('rider_payout')
            ->when(
                $lastPeriodEnd !== null,
                fn ($q) => $q->whereDate('delivered_at', '>', $lastPeriodEnd),
            )
            ->sum('rider_payout');

        return round($unpaidStatements + $sinceLastStatement, 2);
    }
}
