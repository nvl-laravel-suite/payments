<?php

declare(strict_types=1);

namespace Nvl\Payments\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Payments\Models\PaymentAttempt;
use Nvl\Payments\Models\PaymentRefund;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionClass;
use ReflectionMethod;

/**
 * Freezes the configured financial roots while retaining native schema and source identity.
 *
 * @api
 */
class PaymentsModelRegistry
{
    /** @var class-string<PaymentAttempt>|null */
    private ?string $attemptClass = null;

    /** @var class-string<PaymentRefund>|null */
    private ?string $refundClass = null;

    private bool $attemptValidated = false;

    private bool $refundValidated = false;

    /** Retain deployment configuration and the canonical native identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /** Freeze both root classes before compiling native resource and provider identities. @internal */
    public function prepare(): void
    {
        $this->prepareAttempt();
        $this->prepareRefund();
    }

    /** Resolve and validate the deployment's effective attempt model.
     * @return class-string<PaymentAttempt>
     */
    public function attemptModel(): string
    {
        $class = $this->prepareAttempt();
        if (! $this->attemptValidated) {
            $this->assertCapabilities(new $class, new PaymentAttempt);
            $this->attemptValidated = true;
        }

        return $class;
    }

    /** Resolve the configured root from native framework entry points.
     * @internal
     *
     * @return class-string<PaymentAttempt>
     */
    public static function attemptClass(): string
    {
        return Container::getInstance()->make(self::class)->attemptModel();
    }

    /** Construct the configured root on its package-owned source.
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function newAttempt(array $attributes = []): PaymentAttempt
    {
        $class = self::attemptClass();

        return new $class($attributes);
    }

    /** Build a canonical native root query.
     * @internal
     *
     * @return Builder<PaymentAttempt>
     */
    public static function attemptQuery(): Builder
    {
        return self::newAttempt()->newQuery();
    }

    /** Find a configured attempt, treating a malformed identifier as absent before it reaches the UUID key.
     * @internal
     */
    public static function findAttemptOrFail(string $id): PaymentAttempt
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(self::attemptClass(), [$id]);
        }

        return self::attemptQuery()->findOrFail($id);
    }

    /** Resolve and validate the deployment's effective refund model.
     * @return class-string<PaymentRefund>
     */
    public function refundModel(): string
    {
        $class = $this->prepareRefund();
        if (! $this->refundValidated) {
            $this->assertCapabilities(new $class, new PaymentRefund);
            $this->refundValidated = true;
        }

        return $class;
    }

    /** Resolve the configured root from native framework entry points.
     * @internal
     *
     * @return class-string<PaymentRefund>
     */
    public static function refundClass(): string
    {
        return Container::getInstance()->make(self::class)->refundModel();
    }

    /** Construct the configured root on its package-owned source.
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function newRefund(array $attributes = []): PaymentRefund
    {
        $class = self::refundClass();

        return new $class($attributes);
    }

    /** Build a canonical native root query.
     * @internal
     *
     * @return Builder<PaymentRefund>
     */
    public static function refundQuery(): Builder
    {
        return self::newRefund()->newQuery();
    }

    /** @return class-string<PaymentAttempt> */
    private function prepareAttempt(): string
    {
        if ($this->attemptClass !== null) {
            return $this->attemptClass;
        }

        return $this->attemptClass = $this->resolveRoot('nvl-payments.models.attempt', PaymentAttempt::class, 'payments.attempts');
    }

    /** @return class-string<PaymentRefund> */
    private function prepareRefund(): string
    {
        if ($this->refundClass !== null) {
            return $this->refundClass;
        }

        return $this->refundClass = $this->resolveRoot('nvl-payments.models.refund', PaymentRefund::class, 'payments.refunds');
    }

    /**
     * Resolve and register one configured concrete subclass.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $base
     * @return class-string<TModel>
     */
    private function resolveRoot(string $path, string $base, string $alias): string
    {
        $configured = $this->configuration->get($path, $base);
        if (! is_string($configured) || ! is_a($configured, Model::class, true) || ! is_a($configured, $base, true)
            || ! (new ReflectionClass($configured))->isInstantiable()) {
            throw new InvalidArgumentException('Configured models must be concrete subclasses of their advertised base.');
        }

        $class = (new ConfiguredModelResolver)->resolve($configured, $base);
        $this->identities->registerReplacement($alias, $base, $class);

        return $class;
    }

    /** Validate required casts, canonical query hooks, UUID identity, and storage source. */
    private function assertCapabilities(Model $configured, Model $base): void
    {
        foreach ($base->getCasts() as $attribute => $cast) {
            if (($configured->getCasts()[$attribute] ?? null) !== $cast) {
                throw new InvalidArgumentException('Configured models must retain required package casts.');
            }
        }
        foreach (['save', 'delete', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
            if ((new ReflectionMethod($configured, $method))->getDeclaringClass()->getName() !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
            }
        }
        if ($configured->getKeyName() !== $base->getKeyName() || $configured->getKeyType() !== 'string' || $configured->getIncrementing()) {
            throw new InvalidArgumentException('Configured models must retain native UUID identity.');
        }
        if ($configured->getConnection() !== $base->getConnection() || $configured->getTable() !== $base->getTable()
            || $configured->getForeignKey() !== $base->getForeignKey()) {
            throw new InvalidArgumentException('Configured financial roots must retain their package table, actual connection and native foreign key.');
        }
    }
}
