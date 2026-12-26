<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Stringable;
use Yiisoft\ActiveRecord\ActiveQuery;
use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\Db\Query\QueryInterface;

use function array_map;
use function count;
use function is_array;

/**
 * @internal
 *
 * @phpstan-import-type ActiveQueryResult from ActiveQueryInterface
 * @phpstan-import-type IndexBy from QueryInterface
 */
final class RelationPopulator
{
    /**
     * @param non-empty-list<ActiveQueryResult> $primaryModels
     *
     * @return ActiveQueryResult[]
     */
    public static function populate(
        ActiveQueryInterface $query,
        string $name,
        array &$primaryModels,
        ?ActiveRecordInterface $primaryModel = null,
    ): array {
        [$result] = self::populateInternal($query, $name, $primaryModels, $primaryModel);
        return $result;
    }

    /**
     * @param non-empty-list<ActiveQueryResult> $primaryModels
     *
     * @return list{ActiveQueryResult[], array<array<true>>}
     */
    private static function populateInternal(
        ActiveQueryInterface $query,
        string $name,
        array &$primaryModels,
        ?ActiveRecordInterface $primaryModel = null,
    ): array {
        $via = $query->getVia();
        $viaMap = [];
        $viaModels = null;
        $viaQuery = null;

        if ($via instanceof ActiveQueryInterface) {
            $viaQuery = $via;
            $viaModels = JunctionRowsFinder::find($viaQuery, $primaryModels, $primaryModel);
            ModelRelationFilter::apply($query, $viaModels, $viaQuery->getModel());
        } elseif (is_array($via)) {
            [$viaName, $viaQuery] = $via;

            if ($viaQuery->isAsArray() === null) {
                /** inherit asArray from a primary query */
                $viaQuery->asArray($query->isAsArray());
            }

            $viaQuery->primaryModel(null);
            [$viaModels, $viaMap] = self::populateInternal($viaQuery, $viaName, $primaryModels, $primaryModel);
            ModelRelationFilter::apply($query, $viaModels, $viaQuery->getModel());
        } else {
            ModelRelationFilter::apply($query, $primaryModels, $primaryModel);
        }

        if (!$query->isMultiple() && count($primaryModels) === 1) {
            /** @var list{ActiveQueryResult} $models */
            $models = [$query->one()];
            self::populateInverseRelation($query, $models, $primaryModels);

            $firstPrimaryModel = $primaryModels[0];

            if ($firstPrimaryModel instanceof ActiveRecordInterface) {
                $firstPrimaryModel->populateRelation($name, $models[0]);
            } else {
                /** @var non-empty-list<array<string, mixed>> $primaryModels */
                $primaryModels[0][$name] = $models[0];
            }

            return [$models, []];
        }

        /**
         * {@see https://github.com/yiisoft/yii2/issues/3197}
         *
         * Delay indexing related models after buckets are built.
         */
        $indexBy = $query->getIndexBy();
        $query->indexBy(null);
        /** @var list<ActiveQueryResult> $models */
        $models = $query->all();

        self::populateInverseRelation($query, $models, $primaryModels);

        [$buckets, $returnMap] = self::buildBuckets(
            $query->getLink(),
            $models,
            isset($viaModels, $viaQuery) ? [$viaModels, $viaQuery, $viaMap] : null,
            $query->getModel(),
        );

        $query->indexBy($indexBy);

        if ($indexBy !== null && $query->isMultiple()) {
            $buckets = self::indexBuckets($buckets, $indexBy);
        }

        if ($viaQuery !== null) {
            $deepViaQuery = $viaQuery;

            while ($deepViaQueryVia = $deepViaQuery->getVia()) {
                $deepViaQuery = is_array($deepViaQueryVia) ? $deepViaQueryVia[1] : $deepViaQueryVia;
            }

            $link = $deepViaQuery->getLink();
        } else {
            $link = $query->getLink();
        }

        self::populateRelationFromBuckets($query, $primaryModels, $buckets, $name, $link, $primaryModel);

        return [$models, $returnMap];
    }

    /**
     * @param list<ActiveQueryResult> $models
     * @param non-empty-array<ActiveQueryResult> $primaryModels
     */
    private static function populateInverseRelation(
        ActiveQueryInterface $query,
        array &$models,
        array $primaryModels,
    ): void {
        $name = $query->getInverseOf();
        if ($name === null || empty($models)) {
            return;
        }

        $model = reset($models);

        /** @var ActiveQuery $relation */
        $relation = is_array($model)
            ? $query->getModel()->relationQuery($name)
            : $model->relationQuery($name);

        $link = $relation->getLink();
        $indexBy = $relation->getIndexBy();
        [$buckets] = self::buildBuckets($link, $primaryModels, null, $relation->getModel());

        if ($indexBy !== null && $relation->isMultiple()) {
            $buckets = self::indexBuckets($buckets, $indexBy);
        }

        self::populateRelationFromBuckets($relation, $models, $buckets, $name, $link, $query->getModel());
    }

    /**
     * @param non-empty-list<ActiveQueryResult> $models
     * @param array<non-empty-array<ActiveQueryResult>> $buckets
     * @param array<string, string> $link
     */
    private static function populateRelationFromBuckets(
        ActiveQueryInterface $query,
        array &$models,
        array $buckets,
        string $name,
        array $link,
        ?ActiveRecordInterface $prototypeModel = null,
    ): void {
        $indexBy = $query->getIndexBy();
        $default = $query->isMultiple() ? [] : null;

        foreach ($models as &$model) {
            $keys = self::getModelKeys($model, $link, $prototypeModel);

            if (empty($keys)) {
                $value = $default;
            } elseif (count($keys) === 1) {
                $value = $query->isMultiple()
                    ? $buckets[$keys[0]] ?? $default
                    : $buckets[$keys[0]][0] ?? $default;
            } elseif ($query->isMultiple()) {
                /** @var non-empty-list<non-empty-list<ActiveQueryResult>> $arrays */
                $arrays = array_values(array_intersect_key($buckets, array_flip($keys)));
                $value = $indexBy === null ? array_merge(...$arrays) : array_replace(...$arrays);
            } else {
                $value = $default;
            }

            if ($model instanceof ActiveRecordInterface) {
                $model->populateRelation($name, $value);
            } else {
                $model[$name] = $value;
            }
        }
    }

    /**
     * @param array<string, string> $link
     * @param array<ActiveQueryResult> $models
     * @param list{array<ActiveQueryResult>, ActiveQueryInterface, array<array<true>>}|null $via
     *
     * @return list{
     *     array<non-empty-list<ActiveQueryResult>>,
     *     array<array<true>>
     * }
     */
    private static function buildBuckets(
        array $link,
        array $models,
        ?array $via = null,
        ?ActiveRecordInterface $prototypeModel = null,
    ): array {
        $buckets = [];
        $linkKeys = array_keys($link);

        if ($via === null) {
            foreach ($models as $model) {
                $keys = self::getModelKeys($model, $linkKeys, $prototypeModel);

                foreach ($keys as $key) {
                    $buckets[$key][] = $model;
                }
            }

            return [$buckets, []];
        }

        $map = [];
        [$viaModels, $viaQuery, $viaMap] = $via;
        $viaLink = $viaQuery->getLink();
        $viaLinkKeys = array_keys($viaLink);
        $viaPrototypeModel = $viaQuery->getModel();

        foreach ($viaModels as $viaModel) {
            $key1 = self::getModelKeys($viaModel, $viaLinkKeys, $viaPrototypeModel);
            $key2 = self::getModelKeys($viaModel, $link, $viaPrototypeModel);
            $map[] = array_fill_keys($key2, array_fill_keys($key1, true));
        }

        if (empty($map)) {
            return [[], []];
        }

        $map = array_replace_recursive(...$map);
        /** @var array<array<true>> $map */

        if (!empty($viaMap)) {
            $map = array_map(
                static fn(array $linkKeys): array => array_replace(...array_intersect_key($viaMap, $linkKeys)),
                $map,
            );
        }

        foreach ($models as $model) {
            $keys = self::getModelKeys($model, $linkKeys, $prototypeModel);
            /** @var bool[][] $filtered */
            $filtered = array_values(array_intersect_key($map, array_fill_keys($keys, null)));

            foreach (array_keys(array_replace(...$filtered)) as $key2) {
                $buckets[$key2][] = $model;
            }
        }

        return [$buckets, $map];
    }

    /**
     * Indexes buckets by a column name.
     *
     * @param array<non-empty-list<ActiveQueryResult>> $buckets
     * @param IndexBy $indexBy the name of the column by which the query results should be indexed by. This can also be
     * a {@see Closure} that returns the index value based on the given models data.
     *
     * @return array<non-empty-array<ActiveQueryResult>>
     */
    private static function indexBuckets(array $buckets, Closure|string $indexBy): array
    {
        return array_map(
            static fn(array $models) => ArArrayHelper::index($models, $indexBy),
            $buckets,
        );
    }

    /**
     * @param ActiveQueryResult $model
     * @param string[] $properties
     *
     * @return array<string|int>
     */
    private static function getModelKeys(
        ActiveRecordInterface|array $model,
        array $properties,
        ?ActiveRecordInterface $prototypeModel = null,
    ): array {
        $key = [];

        if (is_array($model)) {
            foreach ($properties as $property) {
                if (isset($model[$property])) {
                    $value = $prototypeModel === null
                        ? $model[$property]
                        : Typecaster::toDatabaseKeyValue($model[$property], $property, $prototypeModel);
                    $key[] = self::normalizeModelKeyValue($value);
                }
            }
        } else {
            foreach ($properties as $property) {
                $value = Typecaster::toDatabaseKeyValue($model->get($property), $property, $model);
                if ($value !== null) {
                    $key[] = self::normalizeModelKeyValue($value);
                }
            }
        }

        return match (count($key)) {
            0 => [],
            1 => is_array($key[0]) ? $key[0] : [$key[0]],
            default => [serialize($key)],
        };
    }

    /**
     * @return array<int|string>|string
     */
    private static function normalizeModelKeyValue(mixed $value): array|string
    {
        if (is_array($value)) {
            /** @var array<int|string> */
            return array_map(self::stringifyScalarKey(...), $value);
        }

        return self::stringifyScalarKey($value);
    }

    private static function stringifyScalarKey(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('U.u');
        }

        /** @var float|int|string|Stringable $value */
        return (string) $value;
    }
}
