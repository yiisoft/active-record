<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Yiisoft\ActiveRecord\ActiveRecord;

final class CastOrder extends ActiveRecord
{
    public int $id;
    public int $customer_id;
    public DateTimeImmutable $created_at;
    public DateTime $updated_at;
    public ?DateTimeInterface $deleted_at = null;
    public float $total;

    public function tableName(): string
    {
        return 'order';
    }
}
