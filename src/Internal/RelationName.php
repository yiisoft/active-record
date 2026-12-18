<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use InvalidArgumentException;
use Yiisoft\ActiveRecord\ActiveRecordInterface;

/**
 * @internal
 */
final class RelationName
{
    /**
     * A relation and a property of the same name cannot be told apart by the code that reads either of them by name,
     * so the relation is refused where its name is resolved.
     *
     * @throws InvalidArgumentException If the model has a property with the given name.
     */
    public static function assertIsNotProperty(ActiveRecordInterface $model, string $name): void
    {
        if ($model->hasProperty($name)) {
            throw new InvalidArgumentException(
                $model::class . ' has a property named "' . $name . '", a relation cannot have the same name.',
            );
        }
    }
}
