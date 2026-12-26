<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;

final class CastEmployee extends ActiveRecord
{
    #[Cast(ItemRefCaster::class)]
    public ItemRef $id;

    #[Cast(ItemRefCaster::class)]
    public ItemRef $department_id;

    public string $first_name;
    public string $last_name;

    public function tableName(): string
    {
        return 'employee';
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'dossier' => $this->hasOne(CastDossier::class, ['employee_id' => 'id', 'department_id' => 'department_id']),
            default => parent::relationQuery($name),
        };
    }

    public function getDossier(): ?CastDossier
    {
        /** @var CastDossier|null */
        return $this->relation('dossier');
    }
}
