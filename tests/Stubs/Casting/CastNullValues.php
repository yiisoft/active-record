<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use DateTimeImmutable;
use Yiisoft\ActiveRecord\ActiveRecord;

final class CastNullValues extends ActiveRecord
{
    public int $id;
    public ?CustomerStatus $var1 = null;
    public ?int $var2 = null;
    public ?int $var3 = null;
    public ?DateTimeImmutable $stringcol = null;

    public function tableName(): string
    {
        return 'null_values';
    }
}
