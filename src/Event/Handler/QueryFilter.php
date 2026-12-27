<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Event\Handler;

use Attribute;
use InvalidArgumentException;
use Yiisoft\ActiveRecord\ActiveQuery;
use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\Event\AfterCreateQuery;
use Yiisoft\Db\Expression\ExpressionInterface;
use Yiisoft\Db\QueryBuilder\Condition\Equals;
use Yiisoft\Db\QueryBuilder\Condition\In;

use function count;
use function is_array;
use function is_callable;
use function is_string;

/**
 * Attribute for registering a named deferred query filter on Active Record models (for example, multi-tenant or
 * status scopes).
 *
 * It can be applied to properties or classes, and repeated for multiple filters or properties. Filters registered
 * with the same `$name` are combined with `AND` and can be disabled per query via {@see ActiveQuery::withoutFilter()}.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
final class QueryFilter extends AttributeHandlerProvider
{
    public function __construct(
        private readonly string $name,
        private readonly mixed $value = null,
        string ...$propertyNames,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Filter name cannot be empty.');
        }

        parent::__construct(...$propertyNames);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEventHandlers(): array
    {
        return [
            AfterCreateQuery::class => $this->afterCreateQuery(...),
        ];
    }

    private function afterCreateQuery(AfterCreateQuery $event): void
    {
        $propertyNames = $this->getPropertyNames();

        if ($propertyNames === []) {
            if (is_string($this->value) || !is_callable($this->value)) {
                throw new InvalidArgumentException(
                    'Class-level #[QueryFilter] without property names requires a callable filter.',
                );
            }

            /** @var callable(ActiveQueryInterface, string): (array<mixed>|ExpressionInterface|string|null) $callback */
            $callback = $this->value;

            if ($event->query instanceof ActiveQuery) {
                $event->query->andFilter(
                    $this->name,
                    static fn(ActiveQueryInterface $query, string $alias): array|ExpressionInterface|string|null => $callback($query, $alias),
                );
            } else {
                $condition = $callback($event->query, $event->model->tableName());
                if (!empty($condition)) {
                    $event->query->andWhere($condition);
                }
            }
        } else {
            $model = $event->model;
            $matchedProperties = [];

            foreach ($propertyNames as $propertyName) {
                if ($model->hasProperty($propertyName)) {
                    $matchedProperties[] = $propertyName;
                }
            }

            if ($matchedProperties === []) {
                return;
            }

            $rawValue = $this->value;
            $isValueCallable = !is_string($rawValue) && is_callable($rawValue);

            if ($event->query instanceof ActiveQuery) {
                $event->query->andFilter(
                    $this->name,
                    static function (ActiveQueryInterface $query, string $alias) use ($matchedProperties, $rawValue, $isValueCallable): array|ExpressionInterface {
                        /** @var callable(ActiveQueryInterface, string): mixed $rawValue */
                        $resolved = $isValueCallable ? $rawValue($query, $alias) : $rawValue;
                        $conditions = [];

                        foreach ($matchedProperties as $property) {
                            $conditions[] = is_array($resolved)
                                ? new In("$alias.$property", $resolved)
                                : new Equals("$alias.$property", $resolved);
                        }

                        return count($conditions) === 1 ? $conditions[0] : ['and', ...$conditions];
                    },
                );

                return;
            }

            $tableName = $model->tableName();
            /** @var callable(ActiveQueryInterface, string): mixed $rawValue */
            $resolved = $isValueCallable ? $rawValue($event->query, $tableName) : $rawValue;

            foreach ($matchedProperties as $property) {
                $event->query->andWhere(
                    is_array($resolved)
                        ? new In("$tableName.$property", $resolved)
                        : new Equals("$tableName.$property", $resolved),
                );
            }
        }
    }
}
