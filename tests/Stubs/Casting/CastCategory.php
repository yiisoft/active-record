<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveRecord;

final class CastCategory extends ActiveRecord
{
    public int $id;
    public CategoryName $name;

    public function tableName(): string
    {
        return 'category';
    }
}
