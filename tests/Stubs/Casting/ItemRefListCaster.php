<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\PropertyCasterInterface;

use function array_map;
use function is_array;

final class ItemRefListCaster implements PropertyCasterInterface
{
    /**
     * @return list<ItemRef>
     */
    public function toPhp(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(
            array_map(
                static fn(ItemRef|int|string $item): ItemRef => $item instanceof ItemRef ? $item : new ItemRef((int) $item),
                $value,
            ),
        );
    }

    /**
     * @return list<int>
     */
    public function toDatabase(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(
            array_map(
                static fn(ItemRef|int $item): int => $item instanceof ItemRef ? $item->id : $item,
                $value,
            ),
        );
    }
}
