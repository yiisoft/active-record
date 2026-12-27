<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use DateTimeImmutable;

final class IncompatibleDateTimeSubclass extends DateTimeImmutable
{
    public function __construct(int $year, int $month, int $day)
    {
        parent::__construct("$year-$month-$day 00:00:00 UTC");
    }
}
