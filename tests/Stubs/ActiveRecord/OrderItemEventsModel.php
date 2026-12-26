<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\EventsTrait;

final class OrderItemEventsModel extends ActiveRecord
{
    use EventsTrait;

    public int $order_id;
    public int $item_id;
    public int $quantity;
    public float $subtotal;

    public function tableName(): string
    {
        return 'order_item';
    }
}
