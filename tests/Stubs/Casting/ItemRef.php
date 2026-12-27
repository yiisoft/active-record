<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

final class ItemRef
{
    public function __construct(
        public readonly int $id,
    ) {}
}
