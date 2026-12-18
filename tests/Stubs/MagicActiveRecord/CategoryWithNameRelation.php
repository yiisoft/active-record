<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\MagicActiveRecord;

use Yiisoft\ActiveRecord\ActiveQuery;
use Yiisoft\ActiveRecord\Tests\Stubs\MagicActiveRecord;

/**
 * A relation named after the `name` column of the table.
 *
 * @property int $id
 * @property string $name
 */
final class CategoryWithNameRelation extends MagicActiveRecord
{
    public function tableName(): string
    {
        return 'category';
    }

    public function getNameQuery(): ActiveQuery
    {
        return $this->hasMany(Item::class, ['category_id' => 'id']);
    }

    public function getItemsQuery(): ActiveQuery
    {
        return $this->hasMany(Item::class, ['category_id' => 'id']);
    }
}
