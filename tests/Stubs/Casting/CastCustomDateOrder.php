<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveRecord;

final class CastCustomDateOrder extends ActiveRecord
{
    public int $id;
    public int $customer_id;
    public CustomDateTimeImmutable $created_at;
    public CustomDateTime $updated_at;
    public ?CustomDateTimeImmutable $deleted_at = null;
    public float $total;

    public function tableName(): string
    {
        return 'order';
    }
}
