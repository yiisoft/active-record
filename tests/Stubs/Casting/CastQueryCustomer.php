<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\CustomerQuery;

/**
 * Its queries are instances of a subclass of `ActiveQuery`.
 */
final class CastQueryCustomer extends ActiveRecord
{
    public int $id;
    public string $email;
    public ?string $name = null;
    public ?string $address = null;
    public int $status = 0;
    public bool|int|null $bool_status = null;
    #[Cast(ItemRefCaster::class)]
    public ?ItemRef $profile_id = null;

    public function tableName(): string
    {
        return 'customer';
    }

    public static function query(ActiveRecordInterface|string|null $modelClass = null): ActiveQueryInterface
    {
        return new CustomerQuery($modelClass ?? self::class);
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'profile' => (new CustomerQuery(CastProfile::class))->primaryModel($this)->link(['id' => 'profile_id']),
            default => parent::relationQuery($name),
        };
    }
}
