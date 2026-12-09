<?php

declare(strict_types=1);

namespace Nvl\Payments\Services;

use Nvl\Payments\Models\PaymentRefund;

/**
 * Persists refund reservations and reconciled facts through the configured refund model.
 *
 * @internal
 */
final readonly class PaymentRefundWriter
{
    /**
     * Create one refund record on the configured refund model.
     *
     * @param  array<string,mixed>  $attributes
     */
    public function create(array $attributes): PaymentRefund
    {
        $refund = PaymentsModelRegistry::newRefund();
        $refund->forceFill($attributes)->save();

        return $refund;
    }
}
