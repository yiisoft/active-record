<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\EventsTrait;

final class OrderItemWithEvents extends ActiveRecord
{
    use EventsTrait;

    public int $order_id;
    public int $item_id;
    public int $quantity = 1;
    public float $subtotal = 0.0;

    public function tableName(): string
    {
        return 'order_item';
    }
}
