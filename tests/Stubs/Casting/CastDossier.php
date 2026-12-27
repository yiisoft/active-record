<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;

final class CastDossier extends ActiveRecord
{
    public int $id;

    #[Cast(ItemRefCaster::class)]
    public ItemRef $department_id;

    #[Cast(ItemRefCaster::class)]
    public ItemRef $employee_id;

    public string $summary;

    public function tableName(): string
    {
        return 'dossier';
    }
}
