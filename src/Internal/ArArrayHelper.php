<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use BackedEnum;
use Closure;
use DateTimeInterface;
use RuntimeException;
use Stringable;
use Traversable;
use UnitEnum;
use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\Db\Query\QueryInterface;

use function array_combine;
use function array_key_exists;
use function array_keys;
use function array_map;
use function get_object_vars;
use function is_array;
use function is_int;
use function is_object;
use function is_scalar;
use function is_string;
use function iterator_to_array;
use function property_exists;
use function serialize;
use function strrpos;
use function substr;

/**
 * @internal
 *
 * Array manipulation methods for ActiveRecord.
 *
 * @phpstan-type Row = ActiveRecordInterface|array<string, mixed>
 * @phpstan-import-type IndexBy from QueryInterface
 */
final class ArArrayHelper
{
    /**
     * Returns the values of a specified column in an array.
     *
     * The input array should be multidimensional or an array of {@see ActiveRecordInterface} instances.
     *
     * For example,
     *
     * ```php
     * $array = [
     *     ['id' => '123', 'data' => 'abc'],
     *     ['id' => '345', 'data' => 'def'],
     * ];
     * $result = ArArrayHelper::getColumn($array, 'id');
     * // the result is: ['123', '345']
     * ```
     *
     * @param ActiveRecordInterface[]|array<string, mixed>[] $array Array to extract values from.
     * @param string $name The column name.
     *
     * @return array<mixed> The list of column values.
     */
    public static function getColumn(array $array, string $name): array
    {
        return array_map(
            static fn(ActiveRecordInterface|array $element): mixed => self::getValueByPath($element, $name),
            $array,
        );
    }

    /**
     * Retrieves a value from the array by the given key or from the {@see ActiveRecordInterface} instance
     * by the given property or relation name.
     *
     * If the key doesn't exist, the default value will be returned instead.
     *
     * The key may be specified in a dot format to retrieve the value of a sub-array or a property or relation of the
     * {@see ActiveRecordInterface} instance.
     *
     * In particular, if the key is `x.y.z`, then the returned value would be `$array['x']['y']['z']` or
     * `$array->x->y->z` (if `$array` is an {@see ActiveRecordInterface} instance).
     *
     * Note that if the array already has an element `x.y.z`, then its value will be returned instead of going through
     * the sub-arrays.
     *
     * Below are some usage examples.
     *
     * ```php
     * // working with an array
     * $username = ArArrayHelper::getValueByPath($array, 'username');
     * // working with an {@see ActiveRecordInterface} instance
     * $username = ArArrayHelper::getValueByPath($user, 'username');
     * // using dot format to retrieve the property of an {@see ActiveRecordInterface} instance
     * $street = ArArrayHelper::getValue($users, 'address.street');
     * ```
     *
     * @param ActiveRecordInterface|mixed[] $array Array or an {@see ActiveRecordInterface} instance to extract value from.
     * @param string $key Key name of the array element or a property or relation name
     * of the {@see ActiveRecordInterface} instance.
     * @param mixed|null $default The default value to be returned if the specified `$key` doesn't exist.
     *
     * @return mixed The value of the element if found, default value otherwise
     */
    public static function getValueByPath(ActiveRecordInterface|array $array, string $key, mixed $default = null): mixed
    {
        if ($array instanceof ActiveRecordInterface) {
            if ($array->hasProperty($key)) {
                return $array->get($key);
            }

            if (property_exists($array, $key)) {
                return (Closure::bind(fn(): mixed => $this->$key, $array, $array))();
            }

            if ($array->isRelationPopulated($key)) {
                return $array->relation($key);
            }
        } elseif (array_key_exists($key, $array)) {
            return $array[$key];
        }

        if (!empty($key) && ($pos = strrpos($key, '.')) !== false) {
            $array = self::getValueByPath($array, substr($key, 0, $pos), $default);
            if (!is_array($array) && !($array instanceof ActiveRecordInterface)) {
                throw new RuntimeException(
                    'Trying to get property of non-array or non-ActiveRecordInterface instance.',
                );
            }
            $key = substr($key, $pos + 1);

            return self::getValueByPath($array, $key, $default);
        }

        return $default;
    }

    /**
     * Indexes an array of rows with the specified column value as keys.
     *
     * The input array should be multidimensional or an array of {@see ActiveRecordInterface} instances.
     *
     * @template TRow of Row
     * @param array<TRow> $rows Array to populate.
     * @param IndexBy|null $indexBy The column name or anonymous function that specifies the index by which to
     * populate the array of rows.
     *
     * @return ($rows is non-empty-array<TRow> ? non-empty-array<TRow> : array<TRow>)
     */
    public static function index(
        array $rows,
        Closure|string|null $indexBy = null,
        ?ActiveRecordInterface $model = null,
    ): array {
        if ($indexBy === null || $rows === []) {
            return $rows;
        }

        $result = [];

        if ($indexBy instanceof Closure) {
            foreach ($rows as $row) {
                $result[self::normalizeIndexKey($indexBy($row))] = $row;
            }

            return $result;
        }

        foreach ($rows as $row) {
            $value = self::resolvePathKeyValue($row, $indexBy, $model);
            $result[(string) self::normalizeIndexKey($value)] = $row;
        }

        return $result;
    }

    public static function normalizeIndexKey(mixed $value): int|string
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('u') === '000000'
                ? $value->format(DateTimeInterface::ATOM)
                : $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_object($value) || is_array($value)) {
            return serialize($value);
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Converts an object into an array.
     *
     * @param array<string, mixed>|object $object The object to be converted into an array.
     *
     * @return array<string, mixed> The array representation of the object.
     */
    public static function toArray(array|object $object): array
    {
        if (is_array($object)) {
            return $object;
        }

        if ($object instanceof ActiveRecordInterface) {
            return $object->propertyValues();
        }

        if ($object instanceof Traversable) {
            /**
             * @var array<string, mixed> We assume that the traversable object yields string keys.
             */
            return iterator_to_array($object);
        }

        /** @var array<string, mixed> */
        return get_object_vars($object);
    }

    /**
     * Returns the available property values of an Active Record object.
     *
     * @param ActiveRecordInterface $model The ActiveRecord model instance.
     *
     * @return array<string, mixed>
     *
     * @see https://www.php.net/manual/en/language.types.array.php#language.types.array.casting
     */
    public static function propertyValues(ActiveRecordInterface $model): array
    {
        /** @var array<string, mixed> $data */
        $data = (array) $model;
        unset(
            $data["\0Yiisoft\ActiveRecord\AbstractActiveRecord\0oldValues"],
            $data["\0Yiisoft\ActiveRecord\AbstractActiveRecord\0related"],
            $data["\0Yiisoft\ActiveRecord\AbstractActiveRecord\0relationsDependencies"],
        );

        $keys = array_map(self::clearPropertyName(...), array_keys($data));

        return array_combine($keys, $data);
    }

    /**
     * @param ActiveRecordInterface|array<string, mixed> $row
     */
    private static function resolvePathKeyValue(
        ActiveRecordInterface|array $row,
        string $path,
        ?ActiveRecordInterface $model,
    ): mixed {
        $value = self::getValueByPath($row, $path);

        if (($pos = strrpos($path, '.')) === false) {
            $owner = $row instanceof ActiveRecordInterface ? $row : $model;

            return $owner === null ? $value : Typecaster::toDatabaseKeyValue($value, $path, $owner);
        }

        $parent = self::getValueByPath($row, substr($path, 0, $pos));
        $leaf = substr($path, $pos + 1);

        if ($parent instanceof ActiveRecordInterface) {
            return Typecaster::toDatabaseKeyValue($value, $leaf, $parent);
        }

        return $value;
    }

    private static function clearPropertyName(string $propertyName): string
    {
        $pos = strrpos($propertyName, "\0");

        if ($pos === false) {
            return $propertyName;
        }

        return substr($propertyName, $pos + 1);
    }
}
