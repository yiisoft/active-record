<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;

final class CastProfile extends ActiveRecord
{
    #[Cast(ItemRefCaster::class)]
    public ItemRef $id;

    public string $description;

    public function tableName(): string
    {
        return 'profile';
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'customer' => $this->hasOne(CastCustomer::class, ['profile_id' => 'id']),
            default => parent::relationQuery($name),
        };
    }

    public function getCustomer(): ?CastCustomer
    {
        /** @var CastCustomer|null */
        return $this->relation('customer');
    }
}
