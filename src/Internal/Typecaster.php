<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Yiisoft\ActiveRecord\AbstractActiveRecord;
use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\PropertyCasterInterface;
use Yiisoft\Db\Expression\ExpressionInterface;
use Yiisoft\Db\Query\QueryInterface;
use Yiisoft\Db\QueryBuilder\Condition\AbstractBetween;
use Yiisoft\Db\QueryBuilder\Condition\AbstractCompare;
use Yiisoft\Db\QueryBuilder\Condition\AbstractIn;
use Yiisoft\Db\QueryBuilder\Condition\AndX;
use Yiisoft\Db\QueryBuilder\Condition\Not;
use Yiisoft\Db\QueryBuilder\Condition\OrX;

use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_reverse;
use function count;
use function is_a;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function is_subclass_of;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strrpos;
use function strtoupper;
use function substr;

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
        return self::castProperties(self::castColumns($values, $model), $model);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function castColumns(array $values, ActiveRecordInterface $model): array
    {
        $columns = $model->tableSchema()->getColumns();

        foreach (array_intersect_key($values, $columns) as $name => $value) {
            $values[$name] = $columns[$name]->phpTypecast($value);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function castProperties(array $values, ActiveRecordInterface $model): array
    {
        $casters = self::getCasters($model::class);

        foreach (array_intersect_key($casters, $values) as $name => $caster) {
            $values[$name] = self::invokeToPhp($caster, $values[$name]);
        }

        return $values;
    }

    public static function castValue(string $propertyName, mixed $value, ActiveRecordInterface $model): mixed
    {
        $caster = self::getCasters($model::class)[$propertyName] ?? null;

        if ($caster === null) {
            return $value;
        }

        return self::invokeToPhp($caster, $value);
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
                : self::invokeToDatabase($caster, $value);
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
            $value = self::invokeToDatabase($caster, $value);
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $model->column($propertyName)->dbTypecast($value);
        }

        return $value;
    }

    /**
     * @template TCondition of array<mixed>|ExpressionInterface|string|null
     * @param TCondition $condition
     * @return array<mixed>|ExpressionInterface|string|null
     */
    public static function toDatabaseCondition(
        array|ExpressionInterface|string|null $condition,
        ActiveRecordInterface $model,
    ): array|ExpressionInterface|string|null {
        if ($condition === null || is_string($condition)) {
            return $condition;
        }

        if (is_array($condition)) {
            return self::convertArrayCondition($condition, $model);
        }

        return self::convertExpressionCondition($condition, $model);
    }

    public static function reset(): void
    {
        self::$casters = [];
    }

    private static function invokeToPhp(PropertyCasterInterface $caster, mixed $value): mixed
    {
        if ($caster instanceof BackedEnumCaster || $caster instanceof DateTimeCaster) {
            return $caster->toPhp($value);
        }

        return (clone $caster)->toPhp($value);
    }

    private static function invokeToDatabase(PropertyCasterInterface $caster, mixed $value): mixed
    {
        if ($caster instanceof BackedEnumCaster || $caster instanceof DateTimeCaster) {
            return $caster->toDatabase($value);
        }

        return (clone $caster)->toDatabase($value);
    }

    /**
     * @param array<mixed> $condition
     * @return array<mixed>
     */
    private static function convertArrayCondition(array $condition, ActiveRecordInterface $model): array
    {
        if ($condition === []) {
            return [];
        }

        if (isset($condition[0])) {
            return self::convertOperatorCondition($condition, $model);
        }

        foreach ($condition as $column => $value) {
            if (!is_string($column)) {
                continue;
            }

            $property = self::extractPropertyName($column);

            if (is_array($value)) {
                $condition[$column] = array_map(
                    static fn(mixed $item): mixed => self::toDatabaseKeyValue($item, $property, $model),
                    $value,
                );
            } elseif (!$value instanceof QueryInterface) {
                $condition[$column] = self::toDatabaseKeyValue($value, $property, $model);
            }
        }

        return $condition;
    }

    /**
     * @param array<mixed> $condition
     * @return array<mixed>
     */
    private static function convertOperatorCondition(array $condition, ActiveRecordInterface $model): array
    {
        if (!is_string($condition[0])) {
            return $condition;
        }

        $operator = strtoupper($condition[0]);

        if ($operator === 'AND' || $operator === 'OR' || $operator === 'NOT') {
            $count = count($condition);
            for ($i = 1; $i < $count; $i++) {
                if (is_array($condition[$i]) || $condition[$i] instanceof ExpressionInterface) {
                    $condition[$i] = self::toDatabaseCondition($condition[$i], $model);
                }
            }

            return $condition;
        }

        if (!isset($condition[1]) || !is_string($condition[1])) {
            return $condition;
        }

        $property = self::extractPropertyName($condition[1]);

        if (
            ($operator === '=' || $operator === '!=' || $operator === '<>' || $operator === '>' || $operator === '>=' || $operator === '<' || $operator === '<=')
            && array_key_exists(2, $condition)
        ) {
            $condition[2] = self::toDatabaseKeyValue($condition[2], $property, $model);
            return $condition;
        }

        if (($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') && array_key_exists(2, $condition) && array_key_exists(3, $condition)) {
            $condition[2] = self::toDatabaseKeyValue($condition[2], $property, $model);
            $condition[3] = self::toDatabaseKeyValue($condition[3], $property, $model);
            return $condition;
        }

        if (($operator === 'IN' || $operator === 'NOT IN') && isset($condition[2]) && is_array($condition[2])) {
            $condition[2] = array_map(
                static fn(mixed $item): mixed => self::toDatabaseKeyValue($item, $property, $model),
                $condition[2],
            );
        }

        return $condition;
    }

    private static function convertExpressionCondition(
        ExpressionInterface $condition,
        ActiveRecordInterface $model,
    ): ExpressionInterface {
        if ($condition instanceof AbstractCompare && is_string($condition->column)) {
            $class = $condition::class;
            return new $class(
                $condition->column,
                self::toDatabaseKeyValue($condition->value, self::extractPropertyName($condition->column), $model),
            );
        }

        if ($condition instanceof AbstractBetween && is_string($condition->column)) {
            $class = $condition::class;
            $property = self::extractPropertyName($condition->column);
            return new $class(
                $condition->column,
                self::toDatabaseKeyValue($condition->intervalStart, $property, $model),
                self::toDatabaseKeyValue($condition->intervalEnd, $property, $model),
            );
        }

        if ($condition instanceof AbstractIn && is_string($condition->column) && is_array($condition->values)) {
            $class = $condition::class;
            $property = self::extractPropertyName($condition->column);
            return new $class(
                $condition->column,
                array_map(
                    static fn(mixed $item): mixed => self::toDatabaseKeyValue($item, $property, $model),
                    $condition->values,
                ),
            );
        }

        if ($condition instanceof AndX || $condition instanceof OrX) {
            $expressions = [];
            foreach ($condition->expressions as $expr) {
                /** @var array<mixed>|bool|ExpressionInterface|float|int|string $converted */
                $converted = is_bool($expr) || is_int($expr) || is_float($expr)
                    ? $expr
                    : self::toDatabaseCondition($expr, $model);
                $expressions[] = $converted;
            }
            $class = $condition::class;
            return new $class(...$expressions);
        }

        if ($condition instanceof Not) {
            return new Not(self::toDatabaseCondition($condition->condition, $model));
        }

        return $condition;
    }

    private static function extractPropertyName(string $column): string
    {
        $dotPos = strrpos($column, '.');
        if ($dotPos !== false) {
            $column = substr($column, $dotPos + 1);
        }

        if (str_starts_with($column, '[[') && str_ends_with($column, ']]')) {
            return substr($column, 2, -2);
        }

        return $column;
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

        if (!$reflection->isInstantiable()) {
            return false;
        }

        $constructor = $reflection->getConstructor();

        if (
            $constructor === null
            || $constructor->getDeclaringClass()->getName() === DateTimeImmutable::class
            || $constructor->getDeclaringClass()->getName() === DateTime::class
        ) {
            return true;
        }

        if ($constructor->getNumberOfRequiredParameters() > 2) {
            return false;
        }

        $parameters = $constructor->getParameters();

        return (!isset($parameters[0]) || self::parameterAcceptsType($parameters[0], 'string'))
            && (!isset($parameters[1]) || self::parameterAcceptsType($parameters[1], DateTimeZone::class));
    }

    private static function parameterAcceptsType(ReflectionParameter $parameter, string $expectedType): bool
    {
        return self::reflectionTypeAccepts($parameter->getType(), $expectedType);
    }

    private static function reflectionTypeAccepts(?ReflectionType $type, string $expectedType): bool
    {
        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();

            return $name === 'mixed'
                || $name === $expectedType
                || (!$type->isBuiltin() && is_a($expectedType, $name, true));
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $memberType) {
                if (self::reflectionTypeAccepts($memberType, $expectedType)) {
                    return true;
                }
            }
        }

        return false;
    }
}
