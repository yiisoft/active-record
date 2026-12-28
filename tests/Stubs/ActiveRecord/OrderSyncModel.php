<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\Trait\RelationSyncTrait;

final class OrderSyncModel extends Order
{
    use RelationSyncTrait;

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'itemsViaTable' => $this->hasMany(Item::class, ['id' => 'item_id'])
                ->viaTable('order_item', ['order_id' => 'id'])
                ->orderBy('item.id'),
            'orderItemsWithEvents' => $this->hasMany(OrderItemWithEvents::class, ['order_id' => 'id']),
            'itemsViaEvents' => $this->hasMany(Item::class, ['id' => 'item_id'])
                ->via('orderItemsWithEvents')
                ->orderBy('item.id'),
            default => parent::relationQuery($name),
        };
    }
}
