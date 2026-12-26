<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;

final class OrderWithEventsItems extends Order
{
    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'orderItems' => $this->hasMany(OrderItemEventsModel::class, ['order_id' => 'id']),
            'items' => $this->hasMany(Item::class, ['id' => 'item_id'])->via('orderItems')->orderBy('item.id'),
            'scopedOrderItems' => $this->hasMany(OrderItemScopedModel::class, ['order_id' => 'id']),
            'scopedItems' => $this->hasMany(Item::class, ['id' => 'item_id'])->via('scopedOrderItems')->orderBy('item.id'),
            default => parent::relationQuery($name),
        };
    }
}
