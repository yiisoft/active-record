<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\ActiveRecordInterface;

final class OrderItemScopedModel extends ActiveRecord
{
    public int $order_id;
    public int $item_id;
    public int $quantity;
    public float $subtotal;

    public static function query(ActiveRecordInterface|string|null $modelClass = null): ActiveQueryInterface
    {
        return parent::query($modelClass)->andWhere(['>', 'quantity', 1])->asArray();
    }

    public function tableName(): string
    {
        return 'order_item';
    }
}
