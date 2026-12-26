<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\Trait\MagicPropertiesTrait;

/**
 * @property int $id
 * @property EmailAddress $email
 * @property string|null $name
 * @property string|null $address
 * @property CustomerStatus $status
 * @property bool|null $bool_status
 * @property ItemRef|null $profile_id
 */
#[Cast(new EmailAddressCaster('magic:'), 'email')]
#[Cast(ItemRefCaster::class, 'profile_id')]
final class CastMagicCustomer extends ActiveRecord
{
    use CastNestedTrait;
    use MagicPropertiesTrait;

    public function tableName(): string
    {
        return 'customer';
    }
}
