<?php

declare(strict_types=1);

namespace Nvl\Payments\Services;

use Illuminate\Database\Query\Builder;
use Nvl\Payments\Models\PaymentOperation;

/**
 * Limits the scheduled reconciliation sweep to attempts whose Stripe facts can still change.
 *
 * A canceled PaymentIntent and an expired, uncollectible Checkout are final at Stripe, and a failed attempt without
 * any Stripe identity never created anything there. Captured and refunded payments stay eligible because refunds can
 * still change, and any attempt stays eligible while one of its journal operations awaits a confirmed outcome.
 *
 * @internal
 */
final class ReconcilableAttempts
{
    /** Constrain a query over the attempts table; pass an Eloquent query's base builder. */
    public static function constrain(Builder $query, string $attemptsTable): void
    {
        $operations = (new PaymentOperation)->getTable();
        $query->where(function (Builder $query) use ($operations, $attemptsTable): void {
            $query->whereNotIn('state', ['canceled', 'expired', 'failed'])
                ->orWhere(fn (Builder $failed) => $failed->where('state', 'failed')->where(fn (Builder $identity) => $identity
                    ->whereNotNull('stripe_checkout_session_id')->orWhereNotNull('stripe_payment_intent_id')->orWhereNotNull('stripe_charge_id')))
                ->orWhereExists(fn (Builder $unresolved) => $unresolved->selectRaw('1')->from($operations)
                    ->whereColumn($operations.'.payment_attempt_id', $attemptsTable.'.id')
                    ->whereIn($operations.'.status', ['reserved', 'unknown']));
        });
    }
}
