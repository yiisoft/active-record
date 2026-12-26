<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\PropertyCasterInterface;

final class ItemRefCaster implements PropertyCasterInterface
{
    public function toPhp(mixed $value): ?ItemRef
    {
        if ($value === null || $value instanceof ItemRef) {
            return $value;
        }

        /** @var int|numeric-string $value */
        return new ItemRef((int) $value);
    }

    public function toDatabase(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof ItemRef) {
            return $value->id;
        }

        /** @var int|numeric-string $value */
        return (int) $value;
    }
}
