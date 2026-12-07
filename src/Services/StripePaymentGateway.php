<?php

declare(strict_types=1);

namespace Nvl\Payments\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Nvl\Payments\Contracts\PaymentCustomerGateway;
use Nvl\Payments\Contracts\PaymentIntentGateway;
use Nvl\Payments\Contracts\PaymentRefundLookup;
use Nvl\Payments\Exceptions\ProviderRefused;
use Nvl\Payments\Exceptions\ProviderUnavailable;
use Nvl\Payments\ValueObjects\OrderPaymentSnapshot;
use Stripe\Account;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\IdempotencyException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\StripeObject;
use UnexpectedValueException;

/**
 * Stripe SDK adapter with credential identity and remote mode checks.
 *
 * @phpstan-import-type HostedCheckout from \Nvl\Payments\Contracts\PaymentGateway
 * @phpstan-import-type StripeCheckoutState from \Nvl\Payments\Contracts\PaymentGateway
 * @phpstan-import-type StripePaymentState from \Nvl\Payments\Contracts\PaymentGateway
 * @phpstan-import-type StripeRefundState from \Nvl\Payments\Contracts\PaymentGateway
 * @phpstan-import-type StripeIntentState from \Nvl\Payments\Contracts\PaymentIntentGateway
 *
 * @internal
 */
final class StripePaymentGateway implements PaymentCustomerGateway, PaymentIntentGateway, PaymentRefundLookup
{
    public const string API_VERSION = '2026-10-28.endive';

    /** @param list<string> $paymentMethodTypes Explicit Checkout methods; manual capture is limited to cards. */
    public function __construct(
        private readonly StripeClient $client,
        private readonly string $accountId,
        private readonly bool $livemode,
        private readonly array $paymentMethodTypes = ['card'],
    ) {}

    /**
     * @return HostedCheckout
     */
    public function createCheckout(OrderPaymentSnapshot $order, string $captureMethod, string $successUrl, string $cancelUrl, CarbonImmutable $expiresAt, string $idempotencyKey): array
    {
        if (! in_array($captureMethod, ['automatic', 'automatic_async', 'manual'], true) || $this->paymentMethodTypes === [] || ($captureMethod === 'manual' && array_diff($this->paymentMethodTypes, ['card']) !== [])) {
            throw new InvalidArgumentException('Unsupported capture method or payment method combination.');
        }
        $options = $this->options($idempotencyKey);
        $this->verifyAccount();
        $metadata = ['order_reference' => $order->reference, 'order_revision' => $order->revision, 'payment_operation_key' => $idempotencyKey];
        $params = [
            'mode' => 'payment', 'allowed_payment_method_types' => $this->paymentMethodTypes,
            'success_url' => $successUrl, 'cancel_url' => $cancelUrl, 'expires_at' => $expiresAt->getTimestamp(),
            'client_reference_id' => $order->reference, 'metadata' => $metadata,
            'payment_intent_data' => ['capture_method' => $captureMethod, 'metadata' => $metadata],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($order->currency), 'unit_amount' => $order->amountMinor, 'product_data' => ['name' => $order->label]]]],
        ];
        if ($order->email !== null) {
            $params['customer_email'] = $order->email;
        }
        $session = $this->request('create_checkout', fn () => $this->client->checkout->sessions->create($params, $options));
        $this->verifyMode($session);

        return ['sessionId' => $session->id, 'url' => $session->url ?? throw new UnexpectedValueException('Stripe returned no hosted URL.'), 'expiresAt' => CarbonImmutable::createFromTimestampUTC($session->expires_at)];
    }

    public function expireCheckout(string $sessionId, string $idempotencyKey): void
    {
        $options = $this->options($idempotencyKey);
        $this->checkout($sessionId);
        $this->verifyMode($this->request('expire_checkout', fn () => $this->client->checkout->sessions->expire($sessionId, [], $options)));
    }

    /**
     * @return StripeCheckoutState
     */
    public function checkout(string $sessionId): array
    {
        $this->verifyAccount();
        $session = $this->request('retrieve_checkout', fn () => $this->client->checkout->sessions->retrieve($sessionId));
        $this->verifyMode($session);
        if ($session->mode !== 'payment') {
            throw new UnexpectedValueException('Checkout Session is not a one-time payment.');
        }

        return ['sessionId' => $session->id, 'paymentIntentId' => $this->reference($session->payment_intent), 'accountId' => $this->accountId, 'livemode' => $session->livemode, 'amountMinor' => $session->amount_total ?? 0, 'currency' => $session->currency ?? '', 'status' => $session->status ?? throw new UnexpectedValueException('Missing Checkout status.'), 'paymentStatus' => $session->payment_status, 'orderReference' => $this->metadataString($session->metadata, 'order_reference'), 'orderRevision' => $this->metadataString($session->metadata, 'order_revision'), 'expiresAt' => CarbonImmutable::createFromTimestampUTC($session->expires_at), 'operationKey' => $this->metadataString($session->metadata, 'payment_operation_key'), 'url' => $session->url];
    }

    /**
     * @return StripePaymentState
     */
    public function payment(string $paymentReference): array
    {
        $payment = $this->retrievePayment($paymentReference);
        if ($payment instanceof PaymentIntent) {
            return $this->intentState($payment);
        }

        return ['paymentIntentId' => null, 'chargeId' => $payment->id, 'accountId' => $this->accountId, 'livemode' => $payment->livemode, 'amountMinor' => $payment->amount, 'capturedAmountMinor' => $payment->amount_captured, ...$this->capturedRefundFacts($payment), 'currency' => $payment->currency, 'status' => $payment->captured ? $payment->status : ($payment->status === 'succeeded' ? 'requires_capture' : $payment->status), 'captureMethod' => $payment->captured ? 'automatic' : 'manual', 'amountCapturableMinor' => null, 'paymentMethodType' => null, 'partialAuthorizationStatus' => null, ...$this->chargeDetails($payment)];
    }

    /**
     * @return StripePaymentState
     */
    public function resolveExisting(string $reference): array
    {
        if (str_starts_with($reference, 'txn_')) {
            $this->verifyAccount();
            $transaction = $this->request('retrieve_balance_transaction', fn () => $this->client->balanceTransactions->retrieve($reference));
            $source = $this->reference($transaction->source);
            if (! in_array($transaction->type, ['charge', 'payment'], true) || $source === null || ! str_starts_with($source, 'ch_')) {
                throw new InvalidArgumentException('Balance transaction does not refer to a payment.');
            }
            $reference = $source;
        }

        return $this->payment($reference);
    }

    /**
     * @return StripePaymentState
     */
    public function capture(string $paymentIntentId, int $amountMinor, string $idempotencyKey): array
    {
        $this->positiveAmount($amountMinor);
        $options = $this->options($idempotencyKey);
        $this->requireIntent($paymentIntentId);
        $this->payment($paymentIntentId);

        return $this->intentState($this->request('capture_intent', fn () => $this->client->paymentIntents->capture($paymentIntentId, ['amount_to_capture' => $amountMinor, 'expand' => ['latest_charge']], $options)));
    }

    /**
     * @return StripePaymentState
     */
    public function cancel(string $paymentIntentId, string $idempotencyKey): array
    {
        $options = $this->options($idempotencyKey);
        $this->requireIntent($paymentIntentId);
        $payment = $this->payment($paymentIntentId);
        if (! in_array($payment['status'], ['requires_payment_method', 'requires_capture', 'requires_confirmation', 'requires_action'], true)) {
            return $payment;
        }

        try {
            return $this->intentState($this->request('cancel_intent', fn () => $this->client->paymentIntents->cancel($paymentIntentId, ['expand' => ['latest_charge']], $options)));
        } catch (ProviderRefused $failure) {
            if ($failure->stripeCode !== 'payment_intent_unexpected_state') {
                throw $failure;
            }

            return $this->payment($paymentIntentId);
        }
    }

    /**
     * @return StripeRefundState
     */
    public function refund(string $paymentId, int $amountMinor, string $reason, string $idempotencyKey): array
    {
        $this->positiveAmount($amountMinor);
        $this->paymentField($paymentId);
        $options = $this->options($idempotencyKey);
        $payment = $this->payment($paymentId);
        $params = $this->paymentFilter($paymentId) + ['amount' => $amountMinor, 'metadata' => ['payment_operation_key' => $idempotencyKey]];
        if (in_array($reason, ['duplicate', 'fraudulent', 'requested_by_customer'], true)) {
            $params['reason'] = $reason;
        }

        return $this->refundState($this->request('create_refund', fn () => $this->client->refunds->create($params, $options)), $payment['livemode']);
    }

    /**
     * @return list<StripeRefundState>
     */
    public function refunds(string $paymentId): array
    {
        $payment = $this->retrievePayment($paymentId);
        $charge = $payment instanceof PaymentIntent ? $this->latestCharge($payment) : $payment;
        $capturedAmount = $payment instanceof PaymentIntent ? $payment->amount_received : $payment->amount_captured;
        if ($capturedAmount === 0) {
            return [];
        }
        $partial = $charge !== null && $charge->amount_captured < $charge->amount;
        $states = [];
        foreach ($this->providerRefunds($paymentId, $partial) as $refund) {
            if (! $partial || ! $this->isPartialCaptureReversal($refund)) {
                $states[] = $this->refundState($refund, $payment->livemode);
            }
        }

        return $states;
    }

    /** @return StripeRefundState */
    public function readRefund(string $refundId): array
    {
        if (preg_match('/^(re|pyr)_[A-Za-z0-9]+$/D', $refundId) !== 1) {
            throw new InvalidArgumentException('Expected a Stripe Refund ID.');
        }
        $this->verifyAccount();
        $refund = $this->request('retrieve_refund', fn () => $this->client->refunds->retrieve($refundId));
        $reference = $this->reference($refund->payment_intent) ?? $this->reference($refund->charge)
            ?? throw new UnexpectedValueException('Stripe Refund has no payment identity.');

        return $this->refundState($refund, $this->payment($reference)['livemode']);
    }

    /** @return StripeIntentState */
    public function createIntent(OrderPaymentSnapshot $order, string $captureMethod, array $allowedMethods, ?string $customerId, string $idempotencyKey): array
    {
        $options = $this->options($idempotencyKey);
        $this->verifyAccount();
        $params = [
            'amount' => $order->amountMinor,
            'currency' => strtolower($order->currency),
            'capture_method' => $captureMethod,
            'allowed_payment_method_types' => $allowedMethods,
            'expand' => ['latest_charge'],
            'metadata' => ['payment_operation_key' => $idempotencyKey],
        ];
        if ($customerId !== null) {
            $params['customer'] = $customerId;
        }
        $intent = $this->request('create_intent', fn () => $this->client->paymentIntents->create($params, $options));

        return $this->elementState($intent);
    }

    /** @return StripeIntentState */
    public function intent(string $intentId): array
    {
        $this->requireIntent($intentId);
        $intent = $this->retrievePayment($intentId);
        if (! $intent instanceof PaymentIntent) {
            throw new UnexpectedValueException('Expected a PaymentIntent.');
        }

        return $this->elementState($intent);
    }

    public function createCustomer(string $idempotencyKey): string
    {
        $options = $this->options($idempotencyKey);
        $this->verifyAccount();

        return $this->request('create_customer', fn () => $this->client->customers->create([], $options))->id;
    }

    /** @return StripeIntentState */
    private function elementState(PaymentIntent $intent): array
    {
        return $this->intentState($intent) + [
            'clientSecret' => $intent->client_secret,
            'operationKey' => $this->metadataString($intent->metadata ?? null, 'payment_operation_key'),
        ];
    }

    /** @return array{cardBrand:?string,cardLastFour:?string,cardExpiryMonth:?int,cardExpiryYear:?int,wallet:?string,providerOccurredAt:?int} */
    private function chargeDetails(?Charge $charge): array
    {
        $details = $charge->payment_method_details ?? null;
        $card = $details['card'] ?? null;
        $brand = $card instanceof StripeObject ? $card['brand'] : null;
        $lastFour = $card instanceof StripeObject ? $card['last4'] : null;
        $month = $card instanceof StripeObject ? $card['exp_month'] : null;
        $year = $card instanceof StripeObject ? $card['exp_year'] : null;
        $wallet = $card instanceof StripeObject ? $card['wallet'] : null;
        $walletType = $wallet instanceof StripeObject ? $wallet['type'] : null;

        return [
            'cardBrand' => is_string($brand) ? $brand : null,
            'cardLastFour' => is_string($lastFour) ? $lastFour : null,
            'cardExpiryMonth' => is_int($month) ? $month : null,
            'cardExpiryYear' => is_int($year) ? $year : null,
            'wallet' => is_string($walletType) ? $walletType : null,
            'providerOccurredAt' => $charge->created ?? null,
        ];
    }

    /**
     * @template T
     *
     * @param  Closure():T  $send
     * @return T
     */
    private function request(string $operation, Closure $send): mixed
    {
        if (app()->bound('db')) {
            PaymentsAvailability::assertOutsideTransaction();
        }

        $key = $this->client->getApiKey() ?? '';
        $hasConfiguration = app()->bound('config');
        $isLive = str_starts_with($key, 'sk_live_') || str_starts_with($key, 'rk_live_');
        if ($isLive !== $this->livemode || ($hasConfiguration ? ! PaymentsAvailability::allowsKey($key) : preg_match('/^(sk|rk)_test_\S+$/D', $key) !== 1)) {
            throw new ProviderRefused('key_mode_disallowed');
        }
        if ($hasConfiguration && config('nvl-payments.enabled') !== true) {
            throw new ProviderRefused('payments_disabled');
        }

        try {
            return $send();
        } catch (ApiErrorException $failure) {
            $mapped = self::providerFailure($failure);
            if (app()->bound('log')) {
                Log::warning($mapped instanceof ProviderUnavailable ? 'payments.provider_unavailable' : 'payments.provider_refused', [
                    'operation' => $operation, 'stripe_code' => $mapped->stripeCode, 'http_status' => $mapped->httpStatus,
                ]);
            }

            throw $mapped;
        }
    }

    /**
     * Report connection, rate-limit and server failures as retryable with the same operation identity and every
     * other Stripe response as a refusal. A parameter mismatch on a reused idempotency key keeps a distinct code.
     */
    public static function providerFailure(ApiErrorException $failure): ProviderRefused|ProviderUnavailable
    {
        $status = $failure->getHttpStatus();
        $code = $failure instanceof IdempotencyException ? 'idempotency_error' : $failure->getStripeCode();

        return $failure instanceof ApiConnectionException || $status === null || $status === 429 || $status >= 500
            ? new ProviderUnavailable($code, $status)
            : new ProviderRefused($code, $status);
    }

    /**
     * @param  list<string>  $events
     * @return array{stripe_country:bool,stripe_default_currency:bool,stripe_webhook_registration:bool}
     */
    public function inspectStripe(?string $endpointUrl, array $events): array
    {
        $account = $this->account();
        $country = $account['country'];
        $currency = $account['default_currency'];
        $expectedCountry = config('nvl-payments.stripe.country');
        $expectedCurrency = config('nvl-payments.stripe.default_currency');
        $matched = false;
        if ($endpointUrl !== null) {
            $matched = $this->request('list_webhook_endpoints', function () use ($endpointUrl, $events): bool {
                foreach ($this->client->webhookEndpoints->all(['limit' => 100])->autoPagingIterator() as $endpoint) {
                    if ($endpoint->url === $endpointUrl && $endpoint->status === 'enabled' && $endpoint->livemode === $this->livemode
                        && count($endpoint->enabled_events) === count($events) && array_diff($events, $endpoint->enabled_events) === []) {
                        return true;
                    }
                }

                return false;
            });
        }

        return [
            'stripe_country' => is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) === 1 && ($expectedCountry === null || $country === $expectedCountry),
            'stripe_default_currency' => is_string($currency) && preg_match('/^[a-z]{3}$/D', $currency) === 1 && ($expectedCurrency === null || strtoupper($currency) === $expectedCurrency),
            'stripe_webhook_registration' => $matched,
        ];
    }

    /** Read provider objects and check mode before deriving payment or refund facts. */
    private function retrievePayment(string $paymentReference): PaymentIntent|Charge
    {
        $field = $this->paymentField($paymentReference);
        $this->verifyAccount();
        if ($field === 'payment_intent') {
            $intent = $this->request('retrieve_intent', fn () => $this->client->paymentIntents->retrieve($paymentReference, ['expand' => ['latest_charge']]));
            $this->verifyMode($intent);

            return $intent;
        }
        $charge = $this->request('retrieve_charge', fn () => $this->client->charges->retrieve($paymentReference));
        $this->verifyMode($charge);
        if ($charge->payment_intent !== null) {
            return $this->retrievePayment($this->reference($charge->payment_intent) ?? throw new UnexpectedValueException('Missing PaymentIntent ID.'));
        }

        return $charge;
    }

    /** Verify the actual account belonging to the injected credential. */
    private function verifyAccount(): void
    {
        $this->account();
    }

    private function account(): Account
    {
        $account = $this->request('retrieve_account', fn () => $this->client->accounts->retrieve());
        if ($this->accountId === '' || $account->id !== $this->accountId) {
            throw new UnexpectedValueException('Stripe credential account does not match Payments configuration.');
        }

        return $account;
    }

    private function verifyMode(StripeObject $object): void
    {
        if ($object['livemode'] !== $this->livemode) {
            throw new UnexpectedValueException('Stripe object mode does not match Payments configuration.');
        }
    }

    /**
     * @return StripePaymentState
     */
    private function intentState(PaymentIntent $intent): array
    {
        $this->verifyMode($intent);
        $charge = $this->latestCharge($intent);

        $capturable = $intent['amount_capturable'];
        $details = $charge instanceof Charge ? $charge['payment_method_details'] : null;
        $method = $details instanceof StripeObject ? $details['type'] : null;
        $card = $details instanceof StripeObject ? $details['card'] : null;
        $partialAuthorization = $card instanceof StripeObject ? $card['partial_authorization'] : null;
        $partialStatus = $partialAuthorization instanceof StripeObject ? $partialAuthorization['status'] : null;

        return ['paymentIntentId' => $intent->id, 'chargeId' => $this->reference($charge), 'accountId' => $this->accountId, 'livemode' => $intent->livemode, 'amountMinor' => $intent->amount, 'capturedAmountMinor' => $intent->amount_received, ...($charge === null ? ['refundedAmountMinor' => 0] : $this->capturedRefundFacts($charge)), 'currency' => $intent->currency, 'status' => $intent->status, 'captureMethod' => $intent->capture_method, 'amountCapturableMinor' => is_int($capturable) ? $capturable : null, 'paymentMethodType' => is_string($method) ? $method : null, 'partialAuthorizationStatus' => is_string($partialStatus) ? $partialStatus : null, ...$this->chargeDetails($charge),
            'providerOccurredAt' => $intent->canceled_at ?? $charge->created ?? $intent->created ?? null,
            'failureCode' => $intent->last_payment_error->decline_code ?? $intent->last_payment_error->code ?? null,
            'failureReference' => $this->reference($intent->last_payment_error->charge ?? null),
        ];
    }

    /** Return the Charge after checking that it belongs to the configured Stripe mode. */
    private function latestCharge(PaymentIntent $intent): ?Charge
    {
        $charge = $intent->latest_charge;
        if (is_string($charge)) {
            $charge = $this->request('retrieve_charge', fn () => $this->client->charges->retrieve($charge));
        }
        if ($charge !== null) {
            $this->verifyMode($charge);
        }

        return $charge;
    }

    /** Count genuine refunds and identify reversals recorded by older capture requests.
     * @return array{refundedAmountMinor: int, releasedHoldRefundIds?: list<string>}
     */
    private function capturedRefundFacts(Charge $charge): array
    {
        if ($charge->amount_captured === 0) {
            return ['refundedAmountMinor' => 0];
        }
        $refunded = $charge->amount_refunded;
        $reversals = [];
        if ($refunded > 0 && $charge->amount_captured < $charge->amount) {
            foreach ($this->providerRefunds($charge->id, true) as $refund) {
                if ($this->isPartialCaptureReversal($refund)) {
                    if ($this->reference($refund->charge) !== $charge->id || isset($reversals[$refund->id])) {
                        throw new UnexpectedValueException('Stripe returned an unrelated or duplicate partial capture reversal.');
                    }
                    if (! in_array($refund->status, ['failed', 'canceled'], true)) {
                        $refunded -= $refund->amount;
                    }
                    $reversals[$refund->id] = $refund->id;
                }
            }
        }

        return ['refundedAmountMinor' => max(0, $refunded)] + ($reversals === [] ? [] : ['releasedHoldRefundIds' => array_values($reversals)]);
    }

    /** @return iterable<Refund> */
    private function providerRefunds(string $paymentId, bool $expandBalanceTransaction): iterable
    {
        $parameters = $this->paymentFilter($paymentId) + ['limit' => 100];
        if ($expandBalanceTransaction) {
            $parameters['expand'] = ['data.balance_transaction'];
        }

        return $this->request('list_refunds', fn () => iterator_to_array($this->client->refunds->all($parameters)->autoPagingIterator(), false));
    }

    /** Identify the accounting reversal without inferring its purpose from the amount. */
    private function isPartialCaptureReversal(Refund $refund): bool
    {
        $transaction = $refund->balance_transaction;
        if (is_string($transaction)) {
            $transaction = $this->request('retrieve_balance_transaction', fn () => $this->client->balanceTransactions->retrieve($transaction));
        }

        return $transaction instanceof BalanceTransaction && $transaction->reporting_category === 'partial_capture_reversal';
    }

    /**
     * Refund objects have no livemode; their parent payment establishes the mode.
     *
     * @return StripeRefundState
     */
    private function refundState(Refund $refund, bool $livemode): array
    {
        return ['refundId' => $refund->id, 'paymentIntentId' => $this->reference($refund->payment_intent), 'chargeId' => $this->reference($refund->charge), 'accountId' => $this->accountId, 'livemode' => $livemode, 'amountMinor' => $refund->amount, 'currency' => $refund->currency, 'status' => $refund->status ?? 'pending', 'reason' => $refund->reason, 'operationKey' => $this->metadataString($refund->metadata ?? null, 'payment_operation_key'), 'providerOccurredAt' => $refund->created ?? null];
    }

    /** Read optional order correlation without trusting non-string metadata. */
    private function metadataString(?StripeObject $metadata, string $key): ?string
    {
        $value = $metadata[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @return array{payment_intent: string}|array{charge: string} */
    private function paymentFilter(string $reference): array
    {
        return $this->paymentField($reference) === 'payment_intent' ? ['payment_intent' => $reference] : ['charge' => $reference];
    }

    private function reference(string|StripeObject|null $value): ?string
    {
        return $value instanceof StripeObject ? $value->id : $value;
    }

    /** @return array{idempotency_key: string} */
    private function options(string $key): array
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('An explicit idempotency key is required.');
        }

        return ['idempotency_key' => $key];
    }

    private function paymentField(string $reference): string
    {
        return match (true) {
            str_starts_with($reference, 'pi_') => 'payment_intent',
            str_starts_with($reference, 'ch_') => 'charge',
            default => throw new InvalidArgumentException('Expected a PaymentIntent or Charge reference.'),
        };
    }

    private function requireIntent(string $reference): void
    {
        if ($this->paymentField($reference) !== 'payment_intent') {
            throw new InvalidArgumentException('This operation requires a PaymentIntent.');
        }
    }

    private function positiveAmount(int $amountMinor): void
    {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Payment amount must be positive minor units.');
        }
    }
}
