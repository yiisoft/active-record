<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

final class EmailAddress
{
    public function __construct(
        public readonly string $address,
    ) {}
}
