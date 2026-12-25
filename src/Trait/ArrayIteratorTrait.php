<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Trait;

use ArrayIterator;
use IteratorAggregate;

/**
 * Trait to implement {@see IteratorAggregate} interface for ActiveRecord.
 *
 * @method array<string, mixed> propertyValues(string[]|null $names = null, string[] $except = [])
 * @see ActiveRecordInterface::propertyValues()
 */
trait ArrayIteratorTrait
{
    /**
     * Returns an iterator for traversing the properties in the ActiveRecord.
     *
     * This method is required by the interface {@see IteratorAggregate}.
     *
     * @return ArrayIterator<array-key, mixed> an iterator for traversing the items in the list.
     */
    public function getIterator(): ArrayIterator
    {
        $values = $this->propertyValues();

        return new ArrayIterator($values);
    }
}
