<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

enum CustomerStatus: int
{
    case Inactive = 0;
    case Active = 1;
    case Suspended = 2;
}
