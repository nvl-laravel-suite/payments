<?php

declare(strict_types=1);

use Nvl\Payments\ValueObjects\OrderPaymentSnapshot;

it('preserves canonical provider fingerprint bytes for order snapshots', function (): void {
    $original = ['reference' => 'order-7', 'revision' => 'v1', 'amountMinor' => 1000, 'currency' => 'EUR', 'label' => 'Invoice', 'email' => null, 'payable' => true];
    $snapshot = new OrderPaymentSnapshot(...$original);
    expect(json_encode($snapshot, JSON_THROW_ON_ERROR))->toBe(json_encode($original, JSON_THROW_ON_ERROR));
});
