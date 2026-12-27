<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecordInterface;

/**
 * @internal
 */
final class JunctionRowsFinder
{
    /**
     * @param array<ActiveRecordInterface|array<string, mixed>> $models Either array of AR instances or arrays.
     * @return array<string, mixed>[]
     */
    public static function find(
        ActiveQueryInterface $query,
        array $models,
        ?ActiveRecordInterface $primaryModel = null,
    ): array {
        ModelRelationFilter::apply($query, $models, $primaryModel);

        /** @var array<string, mixed>[] */
        return $query->asArray()->all();
    }
}
