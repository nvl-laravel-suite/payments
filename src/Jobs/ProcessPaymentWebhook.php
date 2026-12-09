<?php

declare(strict_types=1);

namespace Nvl\Payments\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Nvl\Payments\Services\PaymentWebhookInbox;

/** @internal */
final class ProcessPaymentWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $eventId) {}

    public function handle(PaymentWebhookInbox $inbox): void
    {
        $inbox->handle($this->eventId);
    }
}
