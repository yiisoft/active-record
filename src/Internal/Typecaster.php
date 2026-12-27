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
use function preg_match;
use function sprintf;
use function strrpos;
use function strtolower;
use function strtoupper;
use function strtr;
use function substr;
use function trim;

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
     * Converts the values of a condition with the casters of the model's properties.
     *
     * A value of a column qualified with one of `$otherTableNames` isn't converted, because a column of another table
     * isn't a property of the model.
     *
     * @param array<mixed>|ExpressionInterface|string|null $condition
     * @param string[] $otherTableNames The names and aliases of the other tables the condition is used with.
     * @return array<mixed>|ExpressionInterface|string|null
     */
    public static function toDatabaseCondition(
        array|ExpressionInterface|string|null $condition,
        ActiveRecordInterface $model,
        array $otherTableNames = [],
    ): array|ExpressionInterface|string|null {
        return self::convertCondition($condition, $model, array_map(self::splitTableName(...), $otherTableNames));
    }

    /**
     * Finds the names and aliases of the tables of a query that aren't in `$ownNames`.
     *
     * A table given as an expression or a query is left out: what it selects from isn't known.
     *
     * @param array<mixed> $tables The tables as `FROM` and `JOIN` take them: `'profile p'` or `['p' => 'profile']`.
     * @param string[] $ownNames The name and aliases of the model's table.
     * @return string[]
     */
    public static function findOtherTableNames(array $tables, array $ownNames): array
    {
        $ownTables = array_map(self::splitTableName(...), $ownNames);
        $names = [];

        foreach ($tables as $alias => $table) {
            if (!is_string($table)) {
                continue;
            }

            if (!is_string($alias)) {
                preg_match('/^(\S+)(?:\s+(?:as\s+)?(\S+))?/i', trim($table), $matches);
                $table = $matches[1] ?? '';
                $alias = $matches[2] ?? null;
            }

            if (self::tableMatchesAny($table, $ownTables)) {
                continue;
            }

            $names[] = $table;

            if ($alias !== null && !self::tableMatchesAny($alias, $ownTables)) {
                $names[] = $alias;
            }
        }

        return $names;
    }

    public static function reset(): void
    {
        self::$casters = [];
    }

    /**
     * @param array<mixed>|ExpressionInterface|string|null $condition
     * @param array<array{string, string}> $otherTables
     * @return array<mixed>|ExpressionInterface|string|null
     */
    private static function convertCondition(
        array|ExpressionInterface|string|null $condition,
        ActiveRecordInterface $model,
        array $otherTables,
    ): array|ExpressionInterface|string|null {
        if ($condition === null || is_string($condition)) {
            return $condition;
        }

        if (is_array($condition)) {
            return self::convertArrayCondition($condition, $model, $otherTables);
        }

        return self::convertExpressionCondition($condition, $model, $otherTables);
    }

    /**
     * @param array<array{string, string}> $otherTables
     */
    private static function conditionValue(mixed $value, string $column, ActiveRecordInterface $model, array $otherTables): mixed
    {
        $property = self::extractPropertyName($column, $otherTables);

        return $property === null ? $value : self::toDatabaseKeyValue($value, $property, $model);
    }

    /**
     * @param array<mixed> $values
     * @param array<array{string, string}> $otherTables
     * @return array<mixed>
     */
    private static function conditionValues(array $values, string $column, ActiveRecordInterface $model, array $otherTables): array
    {
        $property = self::extractPropertyName($column, $otherTables);

        if ($property === null) {
            return $values;
        }

        return array_map(
            static fn(mixed $item): mixed => self::toDatabaseKeyValue($item, $property, $model),
            $values,
        );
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
     * @param array<array{string, string}> $otherTables
     * @return array<mixed>
     */
    private static function convertArrayCondition(array $condition, ActiveRecordInterface $model, array $otherTables): array
    {
        if ($condition === []) {
            return [];
        }

        if (isset($condition[0])) {
            return self::convertOperatorCondition($condition, $model, $otherTables);
        }

        foreach ($condition as $column => $value) {
            if (!is_string($column)) {
                continue;
            }

            if (is_array($value)) {
                $condition[$column] = self::conditionValues($value, $column, $model, $otherTables);
            } elseif (!$value instanceof QueryInterface) {
                $condition[$column] = self::conditionValue($value, $column, $model, $otherTables);
            }
        }

        return $condition;
    }

    /**
     * @param array<mixed> $condition
     * @param array<array{string, string}> $otherTables
     * @return array<mixed>
     */
    private static function convertOperatorCondition(array $condition, ActiveRecordInterface $model, array $otherTables): array
    {
        if (!is_string($condition[0])) {
            return $condition;
        }

        $operator = strtoupper($condition[0]);

        if ($operator === 'AND' || $operator === 'OR' || $operator === 'NOT') {
            $count = count($condition);
            for ($i = 1; $i < $count; $i++) {
                if (is_array($condition[$i]) || $condition[$i] instanceof ExpressionInterface) {
                    $condition[$i] = self::convertCondition($condition[$i], $model, $otherTables);
                }
            }

            return $condition;
        }

        if (!isset($condition[1]) || !is_string($condition[1])) {
            return $condition;
        }

        $column = $condition[1];

        if (
            ($operator === '=' || $operator === '!=' || $operator === '<>' || $operator === '>' || $operator === '>=' || $operator === '<' || $operator === '<=')
            && array_key_exists(2, $condition)
        ) {
            $condition[2] = self::conditionValue($condition[2], $column, $model, $otherTables);
            return $condition;
        }

        if (($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') && array_key_exists(2, $condition) && array_key_exists(3, $condition)) {
            $condition[2] = self::conditionValue($condition[2], $column, $model, $otherTables);
            $condition[3] = self::conditionValue($condition[3], $column, $model, $otherTables);
            return $condition;
        }

        if (($operator === 'IN' || $operator === 'NOT IN') && isset($condition[2]) && is_array($condition[2])) {
            $condition[2] = self::conditionValues($condition[2], $column, $model, $otherTables);
        }

        return $condition;
    }

    /**
     * @param array<array{string, string}> $otherTables
     */
    private static function convertExpressionCondition(
        ExpressionInterface $condition,
        ActiveRecordInterface $model,
        array $otherTables,
    ): ExpressionInterface {
        if ($condition instanceof AbstractCompare && is_string($condition->column)) {
            $class = $condition::class;
            return new $class(
                $condition->column,
                self::conditionValue($condition->value, $condition->column, $model, $otherTables),
            );
        }

        if ($condition instanceof AbstractBetween && is_string($condition->column)) {
            $class = $condition::class;
            return new $class(
                $condition->column,
                self::conditionValue($condition->intervalStart, $condition->column, $model, $otherTables),
                self::conditionValue($condition->intervalEnd, $condition->column, $model, $otherTables),
            );
        }

        if ($condition instanceof AbstractIn && is_string($condition->column) && is_array($condition->values)) {
            $class = $condition::class;
            return new $class(
                $condition->column,
                self::conditionValues($condition->values, $condition->column, $model, $otherTables),
            );
        }

        if ($condition instanceof AndX || $condition instanceof OrX) {
            $expressions = [];
            foreach ($condition->expressions as $expr) {
                /** @var array<mixed>|bool|ExpressionInterface|float|int|string $converted */
                $converted = is_bool($expr) || is_int($expr) || is_float($expr)
                    ? $expr
                    : self::convertCondition($expr, $model, $otherTables);
                $expressions[] = $converted;
            }
            $class = $condition::class;
            return new $class(...$expressions);
        }

        if ($condition instanceof Not) {
            return new Not(self::convertCondition($condition->condition, $model, $otherTables));
        }

        return $condition;
    }

    /**
     * @param array<array{string, string}> $otherTables Normalized `[schema, table]` pairs of the other tables.
     *
     * @return string|null The property name, or `null` when the column is qualified with the name of another table.
     */
    private static function extractPropertyName(string $column, array $otherTables): ?string
    {
        $lastDotPos = strrpos($column, '.');

        if ($lastDotPos !== false) {
            if (self::tableMatchesAny(substr($column, 0, $lastDotPos), $otherTables)) {
                return null;
            }

            $column = substr($column, $lastDotPos + 1);
        }

        return self::unquoteName($column);
    }

    private static function unquoteName(string $name): string
    {
        return strtr(
            $name,
            ['{{%' => '', '{{' => '', '}}' => '', '[[' => '', ']]' => '', '[' => '', ']' => '', '"' => '', '`' => ''],
        );
    }

    /**
     * @param array<array{string, string}> $candidates
     */
    private static function tableMatchesAny(string $table, array $candidates): bool
    {
        [$qualified, $bare] = self::splitTableName($table);

        foreach ($candidates as [$candidateQualified, $candidateBare]) {
            if (
                $bare === $candidateBare
                && ($qualified === '' || $candidateQualified === '' || $qualified === $candidateQualified)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Table names are compared without quotes and case, and with the schema prefix when both names specify one.
     *
     * @return array{string, string} `[qualified, table]` where `qualified` is `''` when no schema is given.
     */
    private static function splitTableName(string $name): array
    {
        $name = strtolower(trim(self::unquoteName($name), " \n\r\t,"));
        $lastDotPos = strrpos($name, '.');

        return $lastDotPos === false
            ? ['', $name]
            : [$name, substr($name, $lastDotPos + 1)];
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
