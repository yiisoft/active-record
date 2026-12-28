<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveRecord;

final class ConstraintTargetModel extends ActiveRecord
{
    public int $C_id_1;
    public int $C_id_2;
    public ?int $C_index_1 = null;
    public ?int $C_index_2_1 = null;
    public ?int $C_index_2_2 = null;

    public function tableName(): string
    {
        return 'T_constraints_2';
    }
}
