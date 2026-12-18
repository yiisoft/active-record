<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;

/**
 * A relation named after the `name` column of the table.
 */
final class CategoryWithNameRelation extends ActiveRecord
{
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
            'orderItems' => $this->hasMany(OrderItem::class, ['item_id' => 'id'])->via('name'),
            'items' => $this->hasMany(Item::class, ['category_id' => 'id'])->inverseOf('name'),
            default => parent::relationQuery($name),
        };
    }
}
