<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use DateTimeImmutable;

final class UntypedParamDateTimeSubclass extends DateTimeImmutable
{
    /**
     * @param mixed $datetime
     * @param mixed $timezone
     */
    public function __construct($datetime = 'now', $timezone = null)
    {
        parent::__construct((string) $datetime, $timezone);
    }
}
