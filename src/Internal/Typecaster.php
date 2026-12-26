<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Yiisoft\ActiveRecord\AbstractActiveRecord;
use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\PropertyCasterInterface;
use Yiisoft\Db\Expression\ExpressionInterface;

use function array_intersect_key;
use function array_reverse;
use function is_a;
use function is_subclass_of;
use function sprintf;

/**
 * @internal
 */
final class Typecaster
{
    /**
     * @var array<class-string, array<string, PropertyCasterInterface>>
     */
    private static array $casters = [];

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function cast(array $values, ActiveRecordInterface $model): array
    {
        $columns = $model->tableSchema()->getColumns();

        foreach (array_intersect_key($values, $columns) as $name => $value) {
            $values[$name] = $columns[$name]->phpTypecast($value);
        }

        $casters = self::getCasters($model::class);

        foreach (array_intersect_key($casters, $values) as $name => $caster) {
            $values[$name] = $caster->toPhp($values[$name]);
        }

        return $values;
    }

    public static function castValue(string $propertyName, mixed $value, ActiveRecordInterface $model): mixed
    {
        $caster = self::getCasters($model::class)[$propertyName] ?? null;

        if ($caster === null) {
            return $value;
        }

        return $caster->toPhp($value);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function toDatabase(array $values, ActiveRecordInterface $model): array
    {
        $casters = self::getCasters($model::class);

        foreach (array_intersect_key($casters, $values) as $name => $caster) {
            $value = $values[$name];

            if ($value instanceof ExpressionInterface) {
                continue;
            }

            $values[$name] = $caster instanceof DateTimeCaster
                ? $caster->toDatabaseForColumn($value, $model->column($name), false)
                : $caster->toDatabase($value);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function toDatabaseKeys(array $values, ActiveRecordInterface $model): array
    {
        foreach ($values as $name => $value) {
            $values[$name] = self::toDatabaseKeyValue($value, $name, $model);
        }

        return $values;
    }

    public static function toDatabaseKeyValue(mixed $value, string $propertyName, ActiveRecordInterface $model): mixed
    {
        if ($value === null || $value instanceof ExpressionInterface) {
            return $value;
        }

        $caster = self::getCasters($model::class)[$propertyName] ?? null;

        if ($caster instanceof DateTimeCaster) {
            return $caster->toDatabaseForColumn($value, $model->column($propertyName), true);
        }

        if ($caster !== null) {
            $value = $caster->toDatabase($value);
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $model->column($propertyName)->dbTypecast($value);
        }

        return $value;
    }

    public static function reset(): void
    {
        self::$casters = [];
    }

    /**
     * @param class-string $modelClass
     * @return array<string, PropertyCasterInterface>
     */
    private static function getCasters(string $modelClass): array
    {
        return self::$casters[$modelClass] ??= self::resolveCasters($modelClass);
    }

    /**
     * @param class-string $modelClass
     * @return array<string, PropertyCasterInterface>
     */
    private static function resolveCasters(string $modelClass): array
    {
        $hierarchy = [];
        $reflection = new ReflectionClass($modelClass);

        do {
            $hierarchy[] = $reflection;
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false && $reflection->getName() !== AbstractActiveRecord::class);

        $casters = [];

        foreach (array_reverse($hierarchy) as $classReflection) {
            self::collectTraitClassAttributes($classReflection, $casters);
            self::collectClassPropertiesAutoCasters($classReflection, $casters);
            self::collectClassAttributes($classReflection, $casters);
            self::collectPropertyAttributes($classReflection, $casters);
        }

        return $casters;
    }

    /**
     * @param ReflectionClass<object> $classReflection
     * @param array<string, PropertyCasterInterface> $casters
     */
    private static function collectTraitClassAttributes(ReflectionClass $classReflection, array &$casters): void
    {
        foreach ($classReflection->getTraits() as $traitReflection) {
            self::collectTraitClassAttributes($traitReflection, $casters);
            self::collectClassAttributes($traitReflection, $casters);
        }
    }

    /**
     * @param ReflectionClass<object> $classReflection
     * @param array<string, PropertyCasterInterface> $casters
     */
    private static function collectClassPropertiesAutoCasters(ReflectionClass $classReflection, array &$casters): void
    {
        foreach ($classReflection->getProperties() as $property) {
            if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $classReflection->getName()) {
                continue;
            }

            $autoCaster = self::resolvePropertyTypeCaster($property);
            if ($autoCaster !== null) {
                $casters[$property->getName()] = $autoCaster;
            }
        }
    }

    /**
     * @param ReflectionClass<object> $classReflection
     * @param array<string, PropertyCasterInterface> $casters
     */
    private static function collectClassAttributes(ReflectionClass $classReflection, array &$casters): void
    {
        foreach ($classReflection->getAttributes(Cast::class) as $attribute) {
            $cast = $attribute->newInstance();
            $propertyNames = $cast->getPropertyNames();

            if ($propertyNames === []) {
                throw new InvalidArgumentException(
                    sprintf('Class-level #[Cast] on %s requires at least one property name.', $classReflection->getName()),
                );
            }

            $caster = self::instantiateCaster($cast->caster);

            foreach ($propertyNames as $propertyName) {
                $casters[$propertyName] = $caster;
            }
        }
    }

    /**
     * @param ReflectionClass<object> $classReflection
     * @param array<string, PropertyCasterInterface> $casters
     */
    private static function collectPropertyAttributes(ReflectionClass $classReflection, array &$casters): void
    {
        foreach ($classReflection->getProperties() as $property) {
            if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $classReflection->getName()) {
                continue;
            }

            foreach ($property->getAttributes(Cast::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $cast = $attribute->newInstance();

                if ($cast->getPropertyNames() !== []) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'Property-level #[Cast] on %s::$%s must not specify property names.',
                            $classReflection->getName(),
                            $property->getName(),
                        ),
                    );
                }

                $casters[$property->getName()] = self::instantiateCaster($cast->caster);
            }
        }
    }

    private static function resolvePropertyTypeCaster(ReflectionProperty $property): ?PropertyCasterInterface
    {
        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $typeName = $type->getName();

        if (is_subclass_of($typeName, BackedEnum::class)) {
            return new BackedEnumCaster($typeName);
        }

        if (self::isSupportedDateTimeType($typeName)) {
            /** @var class-string<DateTimeInterface> $typeName */
            return new DateTimeCaster($typeName);
        }

        return null;
    }

    private static function instantiateCaster(PropertyCasterInterface|string $caster): PropertyCasterInterface
    {
        if ($caster instanceof PropertyCasterInterface) {
            return $caster;
        }

        if (is_a($caster, PropertyCasterInterface::class, true)) {
            $reflection = new ReflectionClass($caster);
            $constructor = $reflection->getConstructor();

            if (!$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
                throw new InvalidArgumentException(
                    sprintf('Caster class "%s" must be instantiable without required constructor arguments.', $caster),
                );
            }

            /** @var PropertyCasterInterface */
            return new $caster();
        }

        if (is_subclass_of($caster, BackedEnum::class)) {
            return new BackedEnumCaster($caster);
        }

        if (self::isSupportedDateTimeType($caster)) {
            /** @var class-string<DateTimeInterface> $caster */
            return new DateTimeCaster($caster);
        }

        throw new InvalidArgumentException(
            sprintf(
                'Invalid caster "%s": expected an implementation of %s, a %s enum, or %s.',
                $caster,
                PropertyCasterInterface::class,
                BackedEnum::class,
                DateTimeInterface::class,
            ),
        );
    }

    private static function isSupportedDateTimeType(string $typeName): bool
    {
        if ($typeName === DateTimeInterface::class) {
            return true;
        }

        if (!is_a($typeName, DateTimeImmutable::class, true) && !is_a($typeName, DateTime::class, true)) {
            return false;
        }

        $reflection = new ReflectionClass($typeName);

        return $reflection->isInstantiable();
    }
}
