<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord;

use Yiisoft\ActiveRecord\Internal\ArArrayHelper;
use Yiisoft\ActiveRecord\Internal\Typecaster;
use Yiisoft\Db\Constant\ColumnType;
use Yiisoft\Db\Exception\InvalidCallException;
use Yiisoft\Db\Exception\InvalidConfigException;
use Yiisoft\Db\Schema\Column\ColumnInterface;
use Yiisoft\Db\Schema\TableSchemaInterface;

use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_merge;
use function is_array;

use const ARRAY_FILTER_USE_KEY;

/**
 * Active Record class which implements {@see ActiveRecordInterface} interface with the minimum set of methods.
 *
 * Active Record implements the [Active Record design pattern](https://en.wikipedia.org/wiki/Active_record).
 *
 * The premise behind Active Record is that an individual {@see ActiveRecord} object is associated with a specific row
 * in a database table. The object's properties are mapped to the columns of the corresponding table.
 *
 * Referencing an Active Record property is equivalent to accessing the corresponding table column for that record.
 *
 * As an example, say that the `Customer` ActiveRecord class is associated with the `customer` table.
 *
 * This would mean that the class's `name` property is automatically mapped to the `name` column in `customer` table.
 * Thanks to Active Record, assuming the variable `$customer` is an object of type `Customer`, to get the value of the
 * `name` column for the table row, you can use the expression `$customer->name`.
 *
 * In this example, Active Record is providing an object-oriented interface for accessing data stored in the database.
 * But Active Record provides much more functionality than this.
 *
 * To declare an ActiveRecord class, you need to extend {@see ActiveRecord} and implement the `tableName` method:
 *
 * ```php
 * class Customer extends ActiveRecord
 * {
 *     public static function tableName(): string
 *     {
 *         return 'customer';
 *     }
 * }
 * ```
 *
 * The `tableName` method only has to return the name of the database table associated with the class.
 *
 * Class instances are obtained in one of two ways:
 *
 * Using the `new` operator to create a new, empty object.
 * Using a method to fetch an existing record (or records) from the database.
 *
 * Below is an example showing some typical usage of ActiveRecord:
 *
 * ```php
 * $user = new User();
 * $user->name = 'Qiang';
 * $user->save(); // a new row is inserted into user table
 *
 * // the following will retrieve the user 'CeBe' from the database
 * $user = User::query()->where(['name' => 'CeBe'])->one();
 *
 * // this will get related records from orders table when relation is defined
 * $orders = $user->orders;
 * ```
 *
 * For more details and usage information on ActiveRecord,
 * {@see the [guide article on ActiveRecord](guide:db-active-record)}
 */
class ActiveRecord extends AbstractActiveRecord
{
    public function get(string $propertyName): mixed
    {
        return $this->$propertyName ?? null;
    }

    public function propertyNames(): array
    {
        return $this->tableSchema()->getColumnNames();
    }

    public function column(string $propertyName): ColumnInterface
    {
        return $this->tableSchema()->getColumn($propertyName)
            ?? $this->db()->getColumnFactory()->fromType(ColumnType::STRING, ['name' => $propertyName]);
    }

    public function tableSchema(): TableSchemaInterface
    {
        $tableSchema = $this->db()->getSchema()->getTableSchema($this->tableName());

        if ($tableSchema === null) {
            throw new InvalidConfigException('The table does not exist: ' . $this->tableName());
        }

        return $tableSchema;
    }

    public function loadDefaultValues(bool $skipIfSet = true): static
    {
        foreach ($this->tableSchema()->getColumns() as $name => $column) {
            if ($column->getDefaultValue() !== null && (!$skipIfSet || $this->get($name) === null)) {
                $this->set($name, Typecaster::castValue($name, $column->getDefaultValue(), $this));
            }
        }

        return $this;
    }

    public function populateRecord(array|object $row): static
    {
        $row = ArArrayHelper::toArray($row);
        $row = Typecaster::cast($row, $this);
        /** @var $this */
        return parent::populateRecord($row);
    }

    public function primaryKey(): array
    {
        return $this->tableSchema()->getPrimaryKey();
    }

    protected function propertyValuesInternal(): array
    {
        return ArArrayHelper::propertyValues($this);
    }

    protected function insertInternal(?array $properties = null): void
    {
        if (!$this->isNew()) {
            throw new InvalidCallException('The record is not new and cannot be inserted.');
        }

        $values = $this->newPropertyValues($properties);
        $dbValues = Typecaster::toDatabase($values, $this);
        $primaryKeys = $this->db()->createCommand()->insertReturningPks(
            $this->tableName(),
            $dbValues,
        );

        $this->populateRawValues($primaryKeys, $values);
    }

    protected function upsertInternal(?array $insertProperties = null, array|bool $updateProperties = true): void
    {
        if (!$this->isNew()) {
            throw new InvalidCallException('The record is not new and cannot be inserted.');
        }

        $insertValues = $this->newPropertyValues($insertProperties);
        $returnProperties = $insertProperties !== null
            ? array_merge($this->primaryKey(), array_keys($insertValues))
            : null;

        $dbUpdateProperties = $updateProperties;

        if (is_array($updateProperties)) {
            /**
             * @var string[] $updateNames Values of `$updateProperties` parameter which are integer keys
             * represent property names
             */
            $updateNames = array_filter($updateProperties, is_int(...), ARRAY_FILTER_USE_KEY);

            if (!empty($updateNames)) {
                $updateProperties = array_diff_key($updateProperties, $updateNames) + $this->newValues($updateNames);
            }
            /** @var array<string, mixed> $updateProperties */

            if ($returnProperties !== null) {
                $returnProperties = array_merge($returnProperties, array_keys($updateProperties));
            }

            $dbUpdateProperties = Typecaster::toDatabase($updateProperties, $this);
        }

        $dbInsertValues = Typecaster::toDatabase($insertValues, $this);
        $returnedValues = $this->db()->createCommand()
            ->upsertReturning(
                $this->tableName(),
                $dbInsertValues,
                $dbUpdateProperties,
                $returnProperties,
            );

        $this->populateRawValues($returnedValues);
    }

    protected function populateProperty(string $name, mixed $value): void
    {
        $this->$name = $value;
    }

    /**
     * @param array<string, mixed> $rawValues
     * @param array<string, mixed> $oldValues
     */
    private function populateRawValues(array $rawValues, array $oldValues = []): void
    {
        $columnValues = Typecaster::castColumns($rawValues, $this);
        $this->assignOldValues(array_merge($oldValues, $columnValues));

        $values = Typecaster::castProperties($columnValues, $this);

        foreach ($values as $name => $value) {
            $this->set($name, $value);
        }

        $this->assignOldValues(array_merge($oldValues, $values));
    }
}
