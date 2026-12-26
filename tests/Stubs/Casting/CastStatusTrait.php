<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\Cast;

#[Cast(CustomerStatus::class, 'status')]
#[Cast(EmailAddressCaster::class, 'email')]
trait CastStatusTrait {}
