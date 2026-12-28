<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;

final class NullablePromotion extends ActiveRecord
{
    public int $id;
    /** @var int[]|null $json_item_ids */
    public ?array $json_item_ids = null;
    public string $title;

    public function tableName(): string
    {
        return '{{%promotion}}';
    }

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'itemsViaJson' => $this->hasMany(Item::class, ['id' => 'json_item_ids']),
            default => parent::relationQuery($name),
        };
    }
}
