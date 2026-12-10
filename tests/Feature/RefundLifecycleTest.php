<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nvl\Payments\Contracts\PaymentGateway;
use Nvl\Payments\Contracts\PaymentLedgerProjector;
use Nvl\Payments\Contracts\PaymentManagementAccess;
use Nvl\Payments\Exceptions\PaymentsException;
use Nvl\Payments\Exceptions\ProviderRefused;
use Nvl\Payments\Ledger\PaymentLedgerFact;
use Nvl\Payments\Ledger\PaymentSucceeded;
use Nvl\Payments\Ledger\RefundFailed;
use Nvl\Payments\Ledger\RefundPending;
use Nvl\Payments\Ledger\RefundSucceeded;
use Nvl\Payments\Models\PaymentOperation;
use Nvl\Payments\Models\PaymentRefund;
use Nvl\Payments\Services\DenyPaymentManagementAccess;
use Nvl\Payments\Services\PaymentProjection;
use Nvl\Payments\Services\PaymentReconciliation;
use Nvl\Payments\Services\PaymentRefunds;
use Nvl\Payments\Tests\Fixtures\ReconcilePaymentAction;
use Nvl\Payments\Tests\PaymentsSchemaTestCase;
use Nvl\Support\Exceptions\BindingRequiredException;
use Stripe\Exception\InvalidRequestException;

require_once __DIR__.'/../RefundTestCase.php';
uses(PaymentsSchemaTestCase::class);

beforeEach(function (): void {
    setupRefundHost();
    $this->attempt = createRefundAttempt();
    $this->gateway = Mockery::mock(PaymentGateway::class);
    app()->instance(PaymentGateway::class, $this->gateway);
    $this->uuid = (string) Str::uuid();
});

it('persists full and partial refund outcomes and replays the same UUID without another remote call', function (int $amount, string $status): void {
    $this->gateway->shouldReceive('payment')->once()->andReturnUsing(function () {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return refundPaymentState();
    });
    $this->gateway->shouldReceive('refunds')->once()->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->with('pi_refund', $amount, 'requested_by_customer', 'payments:refund:'.$this->uuid)->andReturnUsing(function () use ($amount, $status): array {
        expect(PaymentRefund::sole()->status)->toBe('reserved')->and(PaymentOperation::sole()->status)->toBe('reserved')->and(DB::connection()->transactionLevel())->toBe(0);

        return remoteRefund(amount: $amount, status: $status);
    });
    $refund = app(PaymentRefunds::class)->refund($this->attempt, $amount, 'requested_by_customer', 'Internal only', $this->uuid, new GenericUser(['id' => 'admin']));
    expect($refund)->toBeInstanceOf(PaymentRefund::class)->and($refund->payment_attempt_id)->toBe($this->attempt->id);
    $result = app(PaymentProjection::class)->refund($refund);
    expect($result['status'])->toBe($status)->and($result['amountMinor'])->toBe($amount)->and($result['stripeRefundId'])->toBe('re_test')
        ->and(refundPayment($amount, $this->uuid, note: 'Internal only'))->toEqual($result)
        ->and(PaymentRefund::sole()->internal_note)->toBe('Internal only')->and(PaymentOperation::sole()->status)->toBe('completed');
})->with([700, 1200])->with(['pending', 'requires_action', 'succeeded', 'failed', 'canceled']);

it('supports repeated partial refunds without double counting known remote refunds', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState(), refundPaymentState(700));
    $this->gateway->shouldReceive('refunds')->andReturn([], [remoteRefund()]);
    $this->gateway->shouldReceive('refund')->with('pi_refund', 700, 'requested_by_customer', Mockery::type('string'))->once()->andReturn(remoteRefund());
    $this->gateway->shouldReceive('refund')->with('pi_refund', 500, 'requested_by_customer', Mockery::type('string'))->once()->andReturn(remoteRefund('re_second', 500));
    refundPayment();
    expect(refundPayment(500)['status'])->toBe('succeeded')->and((int) PaymentRefund::sum('amount_minor'))->toBe(1200);
    expect(fn () => refundPayment(1))->toThrow(DomainException::class);
});

it('reserves Dashboard refunds including pending ones without counting the Stripe aggregate twice', function (string $status): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState(700));
    $this->gateway->shouldReceive('refunds')->andReturn([remoteRefund('re_dashboard', 700, $status)]);
    expect(fn () => refundPayment(501))->toThrow(DomainException::class);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund('re_local', 500));
    expect(refundPayment(500)['status'])->toBe('succeeded')->and(PaymentRefund::count())->toBe(1);
})->with(['succeeded', 'pending', 'requires_action']);

it('keeps ambiguous reservations blocked and prevents overdrawing with another UUID', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andThrow(new RuntimeException('timeout'));
    expect(fn () => refundPayment(700, $this->uuid))->toThrow(RuntimeException::class, 'timeout');
    expect(PaymentOperation::sole()->status)->toBe('unknown')->and(PaymentRefund::sole()->status)->toBe('reserved');
    expect(fn () => refundPayment(700, $this->uuid))->toThrow(DomainException::class);
    expect(fn () => refundPayment(501))->toThrow(DomainException::class);
    expect(PaymentRefund::count())->toBe(1);
});

it('releases a pending reservation only after confirmed remote failure', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([], [remoteRefund(status: 'pending')], [remoteRefund(status: 'failed')]);
    $this->gateway->shouldReceive('refund')->andReturn(remoteRefund(status: 'pending'), remoteRefund('re_retry', 1200));
    refundPayment();
    expect(fn () => refundPayment(501))->toThrow(DomainException::class);
    expect(refundPayment(1200)['status'])->toBe('succeeded')->and(PaymentRefund::where('stripe_refund_id', 're_test')->sole()->status)->toBe('failed');
});

it('rejects changed immutable UUID inputs', function (int $amount, string $reason, ?string $note): void {
    $this->gateway->shouldReceive('payment')->once()->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->once()->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund());
    refundPayment(700, $this->uuid);
    expect(fn () => refundPayment($amount, $this->uuid, $reason, $note))->toThrow(DomainException::class);
})->with([[701, 'requested_by_customer', null], [700, 'duplicate', null], [700, 'requested_by_customer', 'changed']]);

it('rejects nonpositive amounts and unsupported reasons before remote access', function (int $amount, string $reason): void {
    expect(fn () => refundPayment($amount, reason: $reason))->toThrow(InvalidArgumentException::class);
    expect(PaymentOperation::count())->toBe(0);
})->with([[0, 'duplicate'], [-1, 'duplicate'], [700, 'invalid reason']]);

it('rejects invalid refund notes before provider access or financial reservation', function (string $note): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->andReturn(remoteRefund());

    expect(fn () => refundPayment(700, $this->uuid, note: $note))->toThrow(InvalidArgumentException::class, 'Refund note');
    $this->gateway->shouldNotHaveReceived('payment');
    $this->gateway->shouldNotHaveReceived('refunds');
    $this->gateway->shouldNotHaveReceived('refund');
    expect(PaymentOperation::count())->toBe(0)
        ->and(PaymentRefund::count())->toBe(0);
})->with([
    'exceeds TEXT byte capacity' => [str_repeat('x', 65536)],
    'multibyte byte overflow' => [str_repeat('😀', 16384)],
    'invalid UTF-8' => ["\xC3\x28"],
    'NUL cannot round trip across native text engines' => ["private\0note"],
]);

it('preserves portable refund note bytes and idempotent replay at the storage boundary', function (?string $note): void {
    $this->gateway->shouldReceive('payment')->once()->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->once()->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund());

    $refund = refundPayment(700, $this->uuid, note: $note);
    expect(PaymentRefund::sole()->getRawOriginal('internal_note'))->toBe($note)
        ->and(refundPayment(700, $this->uuid, note: $note))->toEqual($refund)
        ->and(PaymentOperation::count())->toBe(1)
        ->and(PaymentRefund::count())->toBe(1);
})->with([
    'null' => [null],
    'empty string' => [''],
    'maximum ASCII bytes' => [str_repeat('x', 65535)],
    'maximum multibyte bytes' => [str_repeat('😀', 16383).'€'],
]);

it('classifies refunds exceeding the original balance before remote access', function (): void {
    try {
        refundPayment(1201, reason: 'duplicate');
        $this->fail('Expected a classified refund balance failure.');
    } catch (PaymentsException $exception) {
        expect($exception->responseCode())->toBe('refund_balance_exceeded')
            ->and($exception->suggestedStatus())->toBe(422);
    }
    expect(PaymentOperation::count())->toBe(0);
});

it('retains default deny authorization', function (): void {
    app()->instance(PaymentManagementAccess::class, new DenyPaymentManagementAccess);
    expect(fn () => refundPayment())->toThrow(BindingRequiredException::class);
    expect(PaymentOperation::count())->toBe(0);
});

it('rejects authorization-only and mismatched remote payments', function (int $captured): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState(captured: $captured));
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    expect(fn () => refundPayment())->toThrow(DomainException::class);
    expect(PaymentOperation::count())->toBe(0);
})->with([0, 500]);

it('marks confirmed Stripe balance rejections failed and refreshes the external refund facts', function (Throwable $failure): void {
    $this->gateway->shouldReceive('payment')->twice()->andReturn(refundPaymentState(), refundPaymentState(1200));
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andThrow($failure);
    expect(fn () => refundPayment(700, $this->uuid))->toThrow($failure::class);
    expect(PaymentRefund::sole()->status)->toBe('failed')->and(PaymentOperation::sole()->status)->toBe('failed')
        ->and($this->attempt->refresh()->refunded_amount_minor)->toBe(1200);
    expect(refundPayment(700, $this->uuid)['status'])->toBe('failed');
})->with([
    'custom Stripe SDK binding' => [InvalidRequestException::factory('Already refunded', 400, null, null, null, 'charge_already_refunded')],
    'built-in provider refusal' => [new ProviderRefused('charge_already_refunded', 400)],
]);

it('keeps malformed refund responses unresolved', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund(amount: 600));
    expect(fn () => refundPayment())->toThrow(DomainException::class);
    expect(PaymentRefund::sole()->status)->toBe('reserved')->and(PaymentOperation::sole()->status)->toBe('unknown');
});

it('rejects an enclosing transaction before remote access', function (): void {
    DB::beginTransaction();
    try {
        expect(fn () => refundPayment())->toThrow(DomainException::class);
        expect(PaymentOperation::count())->toBe(0);
    } finally {
        DB::rollBack();
    }
});

it('honors newer locally synchronized refunded facts when a preflight read completes late', function (): void {
    $this->gateway->shouldReceive('payment')->andReturnUsing(function () {
        $this->attempt->update(['state' => 'refunded', 'refunded_amount_minor' => 1200]);

        return refundPaymentState();
    });
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    expect(fn () => refundPayment())->toThrow(DomainException::class);
    expect(PaymentRefund::count())->toBe(0);
});

it('does not release reservations on an unclassified Stripe rejection', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andThrow(InvalidRequestException::factory('Indeterminate error', 400, null, null, null, 'idempotency_key_in_use'));
    expect(fn () => refundPayment())->toThrow(InvalidRequestException::class);
    expect(PaymentRefund::sole()->status)->toBe('reserved')->and(PaymentOperation::sole()->status)->toBe('unknown');
    expect(fn () => refundPayment(501))->toThrow(DomainException::class);
});

it('rejects malformed refund identity and financial facts without releasing the reservation', function (string $field, mixed $value): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $facts = remoteRefund();
    $facts[$field] = $value;
    $this->gateway->shouldReceive('refund')->once()->andReturn(array_replace(['operationKey' => null], $facts));
    expect(fn () => refundPayment())->toThrow(DomainException::class);
    expect(PaymentRefund::sole()->status)->toBe('reserved')->and(PaymentOperation::sole()->status)->toBe('unknown');
})->with([['refundId', 'pi_wrong'], ['paymentIntentId', 'pi_wrong'], ['chargeId', 'ch_wrong'], ['accountId', 'acct_other'], ['livemode', true], ['currency', 'usd'], ['reason', 'fraudulent'], ['status', 'mystery']]);

it('validates remote Dashboard refund identities before admitting a refund', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([['refundId' => 're_other', 'paymentIntentId' => 'pi_other', 'chargeId' => 'ch_other', 'accountId' => 'acct_test', 'livemode' => false, 'amountMinor' => 700, 'currency' => 'eur', 'status' => 'pending', 'reason' => 'requested_by_customer', 'operationKey' => null]]);
    expect(fn () => refundPayment())->toThrow(DomainException::class);
    expect(PaymentOperation::count())->toBe(0);
});

it('passes only the stored original payment and Stripe reason to the gateway', function (string $reason): void {
    $this->attempt->update(['stripe_payment_intent_id' => null]);
    $this->gateway->shouldReceive('payment')->with('ch_refund')->once()->andReturn(['paymentIntentId' => null, 'chargeId' => 'ch_refund', 'accountId' => 'acct_test', 'livemode' => false, 'amountMinor' => 1200, 'capturedAmountMinor' => 1200, 'refundedAmountMinor' => 0, 'currency' => 'eur', 'status' => 'succeeded', 'captureMethod' => 'automatic', 'amountCapturableMinor' => null, 'paymentMethodType' => null, 'partialAuthorizationStatus' => null]);
    $this->gateway->shouldReceive('refunds')->with('ch_refund')->once()->andReturn([]);
    $this->gateway->shouldReceive('refund')->with('ch_refund', 700, $reason, 'payments:refund:'.$this->uuid)->once()->andReturn(['refundId' => 're_original', 'paymentIntentId' => null, 'chargeId' => 'ch_refund', 'accountId' => 'acct_test', 'livemode' => false, 'amountMinor' => 700, 'currency' => 'eur', 'status' => 'succeeded', 'reason' => $reason, 'operationKey' => null]);
    expect(refundPayment(700, $this->uuid, $reason, 'destination=untrusted note')['stripeRefundId'])->toBe('re_original');
})->with(['duplicate', 'fraudulent']);

it('rejects disabled operation and absent payment identity before gateway calls', function (bool $enabled): void {
    config(['nvl-payments.enabled' => $enabled]);
    if ($enabled) {
        $this->attempt->update(['stripe_payment_intent_id' => null, 'stripe_charge_id' => null]);
    }
    expect(fn () => refundPayment())->toThrow(DomainException::class);
    expect(PaymentOperation::count())->toBe(0);
})->with([true, false]);

it('preserves a reconciled terminal refund when a pending creation response arrives late', function (string $status): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturnUsing(function () use ($status): array {
        PaymentRefund::sole()->update(['stripe_refund_id' => 're_test', 'status' => $status, 'last_synced_at' => now()]);

        return remoteRefund(status: 'pending');
    });
    expect(refundPayment()['status'])->toBe($status)->and(PaymentRefund::sole()->status)->toBe($status);
})->with(['succeeded', 'failed', 'canceled']);

it('reconciles succeeded refunds through requires action and releases only confirmed returned funds', function (string $finalStatus): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState(), refundPaymentState(700), refundPaymentState(700), refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn(
        [],
        [remoteRefund(status: 'requires_action')],
        [remoteRefund(status: 'requires_action'), remoteRefund('re_second', 100, 'pending')],
        [remoteRefund(status: $finalStatus), remoteRefund('re_second', 100, 'pending')],
    );
    $this->gateway->shouldReceive('refund')->with('pi_refund', 700, 'requested_by_customer', Mockery::type('string'))->once()->andReturn(remoteRefund());
    $this->gateway->shouldReceive('refund')->with('pi_refund', 100, 'requested_by_customer', Mockery::type('string'))->once()->andReturn(remoteRefund('re_second', 100, 'pending'));
    $this->gateway->shouldReceive('refund')->with('pi_refund', 1100, 'requested_by_customer', Mockery::type('string'))->once()->andReturn(remoteRefund('re_after_return', 1100));

    refundPayment();
    refundPayment(100);
    expect(PaymentRefund::where('stripe_refund_id', 're_test')->sole()->status)->toBe('requires_action');
    expect(fn () => refundPayment(401))->toThrow(DomainException::class);
    expect(refundPayment(1100)['status'])->toBe('succeeded')
        ->and(PaymentRefund::where('stripe_refund_id', 're_test')->sole()->status)->toBe($finalStatus);
})->with(['failed', 'canceled']);

it('keeps a newer requires action observation when the original succeeded creation response arrives late', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturnUsing(function (): array {
        PaymentRefund::sole()->update(['stripe_refund_id' => 're_test', 'status' => 'requires_action', 'last_synced_at' => now()]);

        return remoteRefund(status: 'succeeded');
    });
    expect(refundPayment()['status'])->toBe('requires_action');
});

it('accepts non-card Stripe refund IDs from creation responses', function (): void {
    $this->gateway->shouldReceive('payment')->once()->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->once()->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund('pyr_noncard', 700, 'requires_action'));
    $result = refundPayment(700, $this->uuid);
    expect($result['stripeRefundId'])->toBe('pyr_noncard')->and($result['status'])->toBe('requires_action')
        ->and(refundPayment(700, $this->uuid))->toEqual($result);
});

it('reserves non-card Dashboard refund amounts using their provider identity', function (): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([remoteRefund('pyr_dashboard', 700, 'requires_action')]);
    expect(fn () => refundPayment(501))->toThrow(DomainException::class);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund('pyr_remainder', 500));
    expect(refundPayment(500)['stripeRefundId'])->toBe('pyr_remainder');
});

it('allows an explicitly authorized refund of confirmed exception money while retaining its block', function (): void {
    $this->attempt->update(['state' => 'payment_exception', 'reservation_key' => 'held']);
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund());
    expect(refundPayment()['status'])->toBe('succeeded')->and($this->attempt->refresh()->state)->toBe('payment_exception')
        ->and($this->attempt->reservation_key)->toBe('held')->and(PaymentOperation::sole()->actor_reference)->toBe('admin');
});

it('recovers the original reservation when reconciliation precedes the refund create response', function (bool $lost): void {
    $this->gateway->shouldReceive('payment')->andReturn(refundPaymentState(), refundPaymentState(700));
    $this->gateway->shouldReceive('refunds')->andReturnUsing(function (): array {
        $operation = PaymentOperation::first();

        return $operation === null ? [] : [['refundId' => 're_test', 'paymentIntentId' => 'pi_refund', 'chargeId' => 'ch_refund', 'accountId' => 'acct_test', 'livemode' => false, 'amountMinor' => 700, 'currency' => 'eur', 'status' => 'succeeded', 'reason' => 'requested_by_customer', 'operationKey' => $operation->idempotency_key]];
    });
    $this->gateway->shouldReceive('refund')->once()->andReturnUsing(function () use ($lost): array {
        app(ReconcilePaymentAction::class)->execute($this->attempt->id);
        if ($lost) {
            throw new RuntimeException('response lost');
        }

        return remoteRefund(status: 'pending');
    });
    if ($lost) {
        expect(fn () => refundPayment(700, $this->uuid))->toThrow(RuntimeException::class);
    } else {
        expect(refundPayment(700, $this->uuid)['status'])->toBe('succeeded');
    }
    expect(refundPayment(700, $this->uuid)['status'])->toBe('succeeded')->and(PaymentRefund::count())->toBe(1)
        ->and(PaymentOperation::sole()->status)->toBe('completed');
    expect(app(ReconcilePaymentAction::class)->execute($this->attempt->id)['refundableAmountMinor'])->toBe(500);
})->with([true, false]);

it('delivers the parent before a charge refund and retains host reason and refund identity across reconciliation', function (): void {
    $attempt = $this->attempt;
    $attempt->update(['state' => 'open', 'captured_amount_minor' => 0]);
    config(['nvl-payments.refund_reasons' => ['return.damaged' => 'requested_by_customer']]);
    $projector = new class implements PaymentLedgerProjector
    {
        /** @var list<PaymentLedgerFact> */
        public array $facts = [];

        public function project(PaymentLedgerFact $fact): void
        {
            $this->facts[] = $fact;
        }
    };
    app()->instance(PaymentLedgerProjector::class, $projector);
    $this->gateway->shouldReceive('payment')->once()->with('ch_refund')->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->once()->with('ch_refund')->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->with('ch_refund', 700, 'requested_by_customer', Mockery::type('string'))->andReturn(remoteRefund(status: 'pending'));

    $id = (string) Str::uuid();
    $service = app(PaymentRefunds::class);
    $refund = $service->refund('ch_refund', 700, 'return.damaged', null, $id, new GenericUser(['id' => 'admin']));
    expect($projector->facts)->toHaveCount(2);
    expect($projector->facts[0])->toBeInstanceOf(PaymentSucceeded::class);
    expect($projector->facts[1])->toBeInstanceOf(RefundPending::class)->reason->toBe('return.damaged')->operationId->toBe($id);
    expect($refund->reason)->toBe('return.damaged');

    config(['nvl-payments.refund_reasons' => ['return.damaged' => 'duplicate']]);
    $this->gateway->shouldReceive('payment')->with('pi_refund')->andReturn(refundPaymentState(700), refundPaymentState(700), refundPaymentState());
    $this->gateway->shouldReceive('refunds')->with('pi_refund')->andReturn([remoteRefund()], [remoteRefund(status: 'requires_action')], [remoteRefund(status: 'failed')]);
    $reconciliation = app(PaymentReconciliation::class);
    $reconciliation->reconcile($attempt->id);
    $reconciliation->reconcile($attempt->id);
    $reconciliation->reconcile($attempt->id);

    expect($projector->facts)->toHaveCount(5);
    expect($projector->facts[2])->toBeInstanceOf(RefundSucceeded::class);
    expect($projector->facts[3])->toBeInstanceOf(RefundPending::class);
    expect($projector->facts[4])->toBeInstanceOf(RefundFailed::class)->reason->toBe('return.damaged');
    expect(array_unique(array_map(fn ($fact) => $fact->id(), $projector->facts)))->toHaveCount(5);
});

it('hides internal_note from default refund array and JSON serialization while keeping direct attribute access', function (): void {
    $this->gateway->shouldReceive('payment')->once()->andReturn(refundPaymentState());
    $this->gateway->shouldReceive('refunds')->once()->andReturn([]);
    $this->gateway->shouldReceive('refund')->once()->andReturn(remoteRefund());

    $refund = app(PaymentRefunds::class)->refund($this->attempt, 700, 'requested_by_customer', 'Private support note', $this->uuid, new GenericUser(['id' => 'admin']));

    expect($refund->internal_note)->toBe('Private support note')
        ->and($refund->toArray())->not->toHaveKey('internal_note')
        ->and($refund->toJson())->not->toContain('Private support note');
});
