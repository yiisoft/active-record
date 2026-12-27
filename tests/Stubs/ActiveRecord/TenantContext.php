<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

final class TenantContext
{
    /** @var int|list<int> */
    public static int|array $customerId = 1;

    /**
     * @return int|list<int>
     */
    public static function getCustomerId(): int|array
    {
        return self::$customerId;
    }
}
