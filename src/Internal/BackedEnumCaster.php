<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use BackedEnum;
use ReflectionEnum;
use ReflectionNamedType;
use ValueError;
use Yiisoft\ActiveRecord\PropertyCasterInterface;

use function get_debug_type;
use function is_int;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final class BackedEnumCaster implements PropertyCasterInterface
{
    private readonly bool $isIntBacked;

    /**
     * @param class-string<BackedEnum> $enumClass
     */
    public function __construct(
        private readonly string $enumClass,
    ) {
        $backingType = (new ReflectionEnum($enumClass))->getBackingType();
        $this->isIntBacked = $backingType instanceof ReflectionNamedType && $backingType->getName() === 'int';
    }

    public function toPhp(mixed $value): ?BackedEnum
    {
        if ($value === null || $value instanceof $this->enumClass) {
            return $value;
        }

        $enumClass = $this->enumClass;

        if ($this->isIntBacked) {
            if (is_int($value)) {
                return $enumClass::from($value);
            }

            if (is_string($value) && (string) (int) $value === $value) {
                return $enumClass::from((int) $value);
            }

            throw new ValueError(
                sprintf('Cannot cast value of type "%s" to int-backed enum %s.', get_debug_type($value), $enumClass),
            );
        }

        if (is_string($value)) {
            return $enumClass::from($value);
        }

        if (is_int($value)) {
            return $enumClass::from((string) $value);
        }

        throw new ValueError(
            sprintf('Cannot cast value of type "%s" to string-backed enum %s.', get_debug_type($value), $enumClass),
        );
    }

    public function toDatabase(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
