<?php

declare(strict_types=1);

namespace Nvl\Payments\Database\Factories;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Checks canonical payment factory parents. @internal */
final readonly class FactoryGuard
{
    /** Require an unchanged native scalar before fixture lookup. */
    public static function identifier(mixed $key): int|string
    {
        if ((! is_string($key) && ! is_int($key)) || $key === '') {
            throw new InvalidArgumentException('Payment fixtures require a nonempty native scalar identifier.');
        }

        return $key;
    }

    /** Validate the concrete persisted parent on its actual storage source. */
    public static function parent(Model $parent, Model $child): void
    {
        $key = self::identifier($parent->getKey());
        $canonical = new ($parent::class);
        if (! $parent->exists || $parent->getRawOriginal($parent->getKeyName()) !== $key || $parent->getTable() !== $canonical->getTable()
            || $parent->getConnection() !== $canonical->getConnection() || $parent->getConnection() !== $child->getConnection()) {
            throw new InvalidArgumentException('Payment fixture parents require unchanged canonical persistence on their actual source.');
        }
    }
}
