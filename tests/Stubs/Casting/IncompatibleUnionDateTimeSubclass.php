<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use DateTimeImmutable;

final class IncompatibleUnionDateTimeSubclass extends DateTimeImmutable
{
    public function __construct(int|float $timestamp)
    {
        parent::__construct('@' . (int) $timestamp);
    }
}
