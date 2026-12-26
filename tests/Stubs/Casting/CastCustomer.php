<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\Db\Expression\ExpressionInterface;

final class CastCustomer extends ActiveRecord
{
    public static CustomerStatus $ignoredStaticStatus = CustomerStatus::Inactive;

    public int $id;

    #[Cast(EmailAddressCaster::class)]
    public EmailAddress $email;

    public ?string $name = null;
    public ?string $address = null;
    public CustomerStatus $status;
    public bool|int|ExpressionInterface|null $bool_status = null;

    #[Cast(ItemRefCaster::class)]
    public ?ItemRef $profile_id = null;

    public function tableName(): string
    {
        return 'customer';
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'profile' => $this->hasOne(CastProfile::class, ['id' => 'profile_id'])->inverseOf('customer'),
            default => parent::relationQuery($name),
        };
    }

    public function getProfile(): ?CastProfile
    {
        /** @var CastProfile|null */
        return $this->relation('profile');
    }
}
