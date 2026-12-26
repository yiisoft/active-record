<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;

final class CastPromotion extends ActiveRecord
{
    public int $id;

    /**
     * @var list<ItemRef>
     */
    #[Cast(ItemRefListCaster::class)]
    public array $json_item_ids = [];

    public string $title;

    public function tableName(): string
    {
        return 'promotion';
    }
}
