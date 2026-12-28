<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\Trait\RelationSyncTrait;

final class CustomerSyncModel extends Customer
{
    use RelationSyncTrait;

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'singleOrder' => $this->hasOne(Order::class, ['customer_id' => 'id'])->orderBy('id'),
            'singleOrderWithNullFK' => $this->hasOne(OrderWithNullFK::class, ['customer_id' => 'id'])->orderBy('id'),
            'belongsToOrder' => $this->hasOne(Order::class, ['id' => 'profile_id']),
            'targets' => $this->hasMany(
                ConstraintTargetModel::class,
                ['C_id_1' => 'C_fk_id_1', 'C_id_2' => 'C_fk_id_2'],
            )->viaTable('T_constraints_3', ['C_id' => 'id']),
            'invalidSingle' => $this->hasOne(Item::class, ['name' => 'name']),
            default => parent::relationQuery($name),
        };
    }
}
