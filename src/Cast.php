<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord;

use Attribute;
use BackedEnum;
use DateTimeInterface;
use Yiisoft\ActiveRecord\Trait\MagicPropertiesTrait;

use function array_values;

/**
 * Configures typecasting between the database and PHP for one or more model properties.
 *
 * Can be placed on a property (without `$propertyNames`) or on a model class (passing one or more `$propertyNames`,
 * for example when using {@see MagicPropertiesTrait} or dynamic properties).
 *
 * Accepts:
 * - a {@see PropertyCasterInterface} instance or its class name (instantiated without constructor arguments);
 * - a {@see BackedEnum} class name;
 * - {@see DateTimeInterface}, {@see \DateTimeImmutable}, {@see \DateTime}, or a subclass name.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final class Cast
{
    /**
     * @var list<string>
     */
    private readonly array $propertyNames;

    /**
     * @param PropertyCasterInterface|class-string<BackedEnum|DateTimeInterface|PropertyCasterInterface> $caster
     */
    public function __construct(
        public readonly PropertyCasterInterface|string $caster,
        string ...$propertyNames,
    ) {
        $this->propertyNames = array_values($propertyNames);
    }

    /**
     * @return list<string>
     */
    public function getPropertyNames(): array
    {
        return $this->propertyNames;
    }
}
