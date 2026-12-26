<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

enum CategoryName: string
{
    case Books = 'Books';
    case Movies = 'Movies';
    case Music = 'Music';
}
