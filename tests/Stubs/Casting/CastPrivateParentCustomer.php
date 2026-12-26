<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\Trait\PrivatePropertiesTrait;

#[Cast(EmailAddressCaster::class, 'email')]
class CastPrivateParentCustomer extends ActiveRecord
{
    use PrivatePropertiesTrait;

    #[Cast(EmailAddressCaster::class)]
    public static CustomerStatus $name_static = CustomerStatus::Inactive;

    protected int $id;
    protected ?string $name = null;
    protected ?string $address = null;
    protected ?bool $bool_status = null;
    protected ?int $profile_id = null;
    private CustomerStatus $status;

    public function tableName(): string
    {
        return 'customer';
    }

    public function getStatus(): CustomerStatus
    {
        return $this->status;
    }

    public function setStatus(CustomerStatus $status): void
    {
        $this->set('status', $status);
    }
}
