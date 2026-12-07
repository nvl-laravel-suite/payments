<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Nvl\Payments\Contracts\PaymentGateway;
use Nvl\Payments\Contracts\PaymentManagementAccess;
use Nvl\Payments\Contracts\PaymentOrderProvider;
use Nvl\Payments\Exceptions\PaymentsException;
use Nvl\Payments\Exceptions\ProviderRefused;
use Nvl\Payments\Exceptions\ProviderUnavailable;
use Nvl\Payments\Models\PaymentAttempt;
use Nvl\Payments\Models\PaymentOperation;
use Nvl\Payments\Services\PaymentCheckout;
use Nvl\Payments\Testing\FakePaymentGateway;
use Nvl\Payments\Tests\PaymentsSchemaTestCase;
use Nvl\Payments\ValueObjects\OrderPaymentSnapshot;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\UnknownApiErrorException;

require_once __DIR__.'/../PaymentsTestCase.php';
uses(PaymentsSchemaTestCase::class);

beforeEach(function (): void {
    config(['nvl-payments.allowed_currencies' => ['EUR'], 'nvl-payments.checkout.return_hosts' => ['shop.test'], 'nvl-payments.stripe.account_id' => 'acct_test']);
    $orders = Mockery::mock(PaymentOrderProvider::class);
    $orders->shouldReceive('resolve')->andReturn(new OrderPaymentSnapshot('order-1', 'v1', 1000, 'EUR', 'Order one', null, true));
    app()->instance(PaymentOrderProvider::class, $orders);
    $access = Mockery::mock(PaymentManagementAccess::class);
    $access->shouldReceive('assertCanManage');
    app()->instance(PaymentManagementAccess::class, $access);
    $this->gateway = FakePaymentGateway::fake(app());
    $this->start = fn (): array => app(PaymentCheckout::class)->start('order-1', new GenericUser(['id' => 'admin-1']), 'https://shop.test/success', 'https://shop.test/cancel');
});

it('releases the order reservation when Stripe rejects the Checkout Session before creating it', function (ApiErrorException $rejection): void {
    $this->gateway->willThrow('createCheckout', $rejection);
    expect($this->start)->toThrow(ProviderRefused::class);

    $rejected = PaymentAttempt::sole();
    expect($rejected->state)->toBe('failed')->and($rejected->reservation_key)->toBeNull()->and($rejected->stripe_checkout_session_id)->toBeNull()
        ->and(PaymentOperation::sole()->status)->toBe('failed')->and(PaymentOperation::sole()->resolved_at)->not->toBeNull();

    $this->gateway->willReturn('createCheckout', ['sessionId' => 'cs_retry', 'url' => 'https://checkout.stripe.com/retry', 'expiresAt' => CarbonImmutable::now()->addHour()]);
    expect(($this->start)()['sessionId'])->toBe('cs_retry')
        ->and(PaymentAttempt::query()->count())->toBe(2)
        ->and(PaymentAttempt::query()->whereNotNull('reservation_key')->sole()->state)->toBe('open');
})->with([
    'invalid request' => [fn () => InvalidRequestException::factory('Amount must be at least €0.50 eur', 400, null, null, null, 'amount_too_small')],
    'rejected credential' => [fn () => AuthenticationException::factory('Invalid API Key provided', 401)],
    'restricted credential' => [fn () => PermissionException::factory('The provided key does not have the required permissions', 403)],
]);

it('keeps the reservation when the Checkout Session outcome is uncertain and repeats only the same Session request', function (ApiErrorException $failure, string $reported): void {
    $this->gateway->willThrow('createCheckout', $failure);
    expect($this->start)->toThrow($reported);

    expect(PaymentAttempt::sole()->state)->toBe('reserved')->and(PaymentAttempt::sole()->reservation_key)->not->toBeNull()
        ->and(PaymentOperation::sole()->status)->toBe('unknown');
    $this->gateway->willReturn('createCheckout', ['sessionId' => 'cs_replayed', 'url' => 'https://checkout.stripe.com/replayed', 'expiresAt' => PaymentAttempt::sole()->expires_at->toImmutable()]);
    expect(($this->start)()['sessionId'])->toBe('cs_replayed');

    [$first, $repeat] = $this->gateway->calls('createCheckout');
    expect($repeat->arguments['idempotency_key'])->toBe($first->arguments['idempotency_key'])
        ->and($repeat->arguments['expiresAt']->getTimestamp())->toBe($first->arguments['expiresAt']->getTimestamp())
        ->and($repeat->arguments['order'])->toEqual($first->arguments['order'])
        ->and(PaymentAttempt::query()->count())->toBe(1)
        ->and(PaymentAttempt::sole()->state)->toBe('open')->and(PaymentAttempt::sole()->stripe_checkout_session_id)->toBe('cs_replayed')
        ->and(PaymentOperation::sole()->status)->toBe('completed');
})->with([
    'connection failure' => [fn () => ApiConnectionException::factory('Could not connect to Stripe'), ProviderUnavailable::class],
    'server failure' => [fn () => UnknownApiErrorException::factory('Internal error', 500), ProviderUnavailable::class],
    'rate limited' => [fn () => RateLimitException::factory('Too many requests', 429, null, null, null, 'rate_limit'), ProviderUnavailable::class],
    'idempotency key in use' => [fn () => InvalidRequestException::factory('A request with this key is in progress', 400, null, null, null, 'idempotency_key_in_use'), ProviderRefused::class],
]);

it('releases a repeated Session request only when Stripe refuses its parameters', function (ApiErrorException $refusal, bool $released): void {
    $this->gateway->willThrow('createCheckout', ApiConnectionException::factory('Could not connect to Stripe'))->willThrow('createCheckout', $refusal);
    expect($this->start)->toThrow(ProviderUnavailable::class);
    expect($this->start)->toThrow(ProviderRefused::class);

    expect(PaymentAttempt::sole()->state)->toBe($released ? 'failed' : 'reserved')
        ->and(PaymentAttempt::sole()->reservation_key === null)->toBe($released)
        ->and(PaymentOperation::sole()->status)->toBe($released ? 'failed' : 'unknown');
})->with([
    'window now too short' => [fn () => InvalidRequestException::factory('expires_at must be at least 30 minutes from now', 400, null, null, null, 'parameter_invalid_integer'), true],
    'changed parameters on the stored key' => [fn () => IdempotencyException::factory('Keys for idempotent requests can only be used with the same parameters', 400), false],
    'revoked credential' => [fn () => AuthenticationException::factory('Invalid API Key provided', 401), false],
    'restricted credential' => [fn () => PermissionException::factory('The provided key does not have the required permissions', 403), false],
]);

it('does not repeat an uncertain Session request after its window or with other parameters', function (Closure $change): void {
    $this->gateway->willThrow('createCheckout', ApiConnectionException::factory('Could not connect to Stripe'));
    expect($this->start)->toThrow(ProviderUnavailable::class);
    $change->call($this);

    expect($this->start)->toThrow(PaymentsException::class, 'reconcile before retrying');
    $this->gateway->assertCalled('createCheckout', times: 1);
    expect(PaymentAttempt::sole()->reservation_key)->not->toBeNull()->and(PaymentOperation::sole()->status)->toBe('unknown');
})->with([
    'window elapsed' => [function (): void {
        PaymentAttempt::sole()->update(['expires_at' => now()->subSecond()]);
    }],
    'changed return URL' => [function (): void {
        $this->start = fn (): array => app(PaymentCheckout::class)->start('order-1', new GenericUser(['id' => 'admin-1']), 'https://shop.test/other', 'https://shop.test/cancel');
    }],
    'changed order snapshot' => [function (): void {
        $orders = Mockery::mock(PaymentOrderProvider::class);
        $orders->shouldReceive('resolve')->andReturn(new OrderPaymentSnapshot('order-1', 'v1', 1000, 'EUR', 'Renamed order', null, true));
        app()->instance(PaymentOrderProvider::class, $orders);
    }],
]);

it('lets another authorized actor repeat the original Session request', function (): void {
    $this->gateway->willThrow('createCheckout', UnknownApiErrorException::factory('Internal error', 500))
        ->willReturn('createCheckout', ['sessionId' => 'cs_replayed', 'url' => 'https://checkout.stripe.com/replayed', 'expiresAt' => CarbonImmutable::now()->addHour()]);
    expect($this->start)->toThrow(ProviderUnavailable::class);

    expect(app(PaymentCheckout::class)->start('order-1', new GenericUser(['id' => 'admin-2']), 'https://shop.test/success', 'https://shop.test/cancel')['sessionId'])->toBe('cs_replayed')
        ->and(PaymentOperation::sole()->actor_reference)->toBe('admin-1');
});

it('keeps a rate limited Checkout reserved for a custom Stripe SDK binding', function (): void {
    $gateway = Mockery::mock(PaymentGateway::class);
    $gateway->shouldReceive('createCheckout')->once()->andThrow(RateLimitException::factory('Too many requests', 429, null, null, null, 'rate_limit'));
    app()->instance(PaymentGateway::class, $gateway);

    expect($this->start)->toThrow(RateLimitException::class);
    expect(PaymentAttempt::sole()->reservation_key)->not->toBeNull()->and(PaymentOperation::sole()->status)->toBe('unknown');
});
