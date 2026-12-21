<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use ArrayAccess;
use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\ArrayAccessTrait;

/**
 * A relation named after the `name` column of the table.
 */
final class CategoryWithNameRelation extends ActiveRecord implements ArrayAccess
{
    use ArrayAccessTrait;

    public ?int $id = null;
    public ?string $name = null;

    public function tableName(): string
    {
        return 'category';
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'name' => $this->hasMany(Item::class, ['category_id' => 'id']),
            default => parent::relationQuery($name),
        };
    }
}
