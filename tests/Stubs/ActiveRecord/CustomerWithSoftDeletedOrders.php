<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;

final class CustomerWithSoftDeletedOrders extends Customer
{
    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'orders' => $this->hasMany(OrderWithSoftDelete::class, ['customer_id' => 'id']),
            'tenantOrders' => $this->hasMany(TenantOrder::class, ['customer_id' => 'id']),
            default => parent::relationQuery($name),
        };
    }

    /**
     * @return list<OrderWithSoftDelete>
     */
    public function getOrders(): array
    {
        /** @var list<OrderWithSoftDelete> */
        return $this->relation('orders');
    }

    /**
     * @return list<TenantOrder>
     */
    public function getTenantOrders(): array
    {
        /** @var list<TenantOrder> */
        return $this->relation('tenantOrders');
    }
}
