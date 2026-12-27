<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use DateTimeImmutable;
use DateTimeZone;

final class CompatibleOverrideDateTimeSubclass extends DateTimeImmutable
{
    public function __construct(string|int $datetime = 'now', ?DateTimeZone $timezone = null)
    {
        parent::__construct((string) $datetime, $timezone);
    }
}
