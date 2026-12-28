<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord;

use Closure;
use DateTimeInterface;
use InvalidArgumentException;
use Throwable;
use Yiisoft\ActiveRecord\Internal\ModelStateSnapshot;
use Yiisoft\Db\Constant\ColumnType;
use Yiisoft\Db\Exception\InvalidCallException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Schema\TableSchemaInterface;

use function array_combine;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_iterable;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_quote;
use function reset;
use function serialize;
use function strval;

use const ARRAY_FILTER_USE_KEY;

/**
 * Transactional persistence and diff-based synchronization helpers for {@see ActiveRecordInterface} relations.
 *
 * @phpstan-import-type TargetKey from SyncResult
 */
final class RelationSaver
{
    /**
     * Synchronizes a `has-many` or `via` / `viaTable` relation with the given targets inside a transaction.
     *
     * @param ActiveRecordInterface $model Primary model instance.
     * @param string $relationName Case-sensitive name of the relation.
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets Target keys,
     * related models, or `[id => $pivotColumns]` map for junction relations.
     * @param bool $detach Whether existing links missing from `$targets` should be unlinked.
     * @param bool $delete Whether detached junction or child records should be deleted (`true`) or have their foreign
     * keys set to `null` (`false`).
     */
    public static function sync(
        ActiveRecordInterface $model,
        string $relationName,
        iterable $targets,
        bool $detach = true,
        bool $delete = true,
    ): SyncResult {
        $relation = $model->relationQuery($relationName);

        if ($relation->getVia() === null && !$relation->isMultiple()) {
            throw new InvalidCallException(
                "Unable to sync relation \"$relationName\": sync() requires a multiple or via relation.",
            );
        }

        if ($model->isNew()) {
            throw new InvalidCallException(
                "Unable to sync relation \"$relationName\": the primary model cannot be newly created.",
            );
        }

        $snapshot = new ModelStateSnapshot();
        $snapshot->add($model);
        $targets = self::snapshotTargets($snapshot, $targets);

        /** @var SyncResult */
        return self::transaction(
            $model,
            $snapshot,
            static fn(): SyncResult => self::syncRelation($model, $relationName, $relation, $targets, $detach, $delete),
        );
    }

    /**
     * Saves a model together with the specified relations inside a single database transaction.
     *
     * `belongs-to` relations (where `$model` holds the foreign key) are saved first so their primary keys can be
     * assigned to `$model`; `$model` is saved next; dependent `has-one`, `has-many`, and `via` / `viaTable` relations
     * are synchronized afterwards.
     *
     * @param ActiveRecordInterface $model Primary model instance.
     * @param array<int|string, mixed> $relations List of populated relation names (for example, `['customer', 'items']`)
     * or map of relation name to target model(s) or keys (for example, `['customer' => $customer, 'tags' => [1, 2]]`).
     * @param bool|null $detach Whether existing links missing from `$relations` should be unlinked. By default (`null`),
     * they are unlinked for relations passed with explicit targets and for singular relations populated with a record.
     * Multiple relations and singular relations populated with `null` keep existing links when passed by name, because
     * they may have been loaded with a filter.
     * @param bool $delete Whether detached junction or child records should be deleted (`true`) or have their foreign
     * keys set to `null` (`false`).
     *
     * @return array<string, SyncResult> Synchronization results indexed by relation name.
     */
    public static function save(
        ActiveRecordInterface $model,
        array $relations = [],
        ?bool $detach = null,
        bool $delete = true,
    ): array {
        $orderedNames = [];
        $belongsTo = [];
        $dependentHasOne = [];
        $multiple = [];

        $snapshot = new ModelStateSnapshot();
        $snapshot->add($model);

        foreach ($relations as $key => $value) {
            if (is_int($key)) {
                if (!is_string($value)) {
                    throw new InvalidArgumentException('Relation name must be a string.');
                }

                $name = $value;
                if (!$model->isRelationPopulated($name)) {
                    $modelClass = $model::class;
                    throw new InvalidCallException(
                        "Unable to save relation \"$name\": relation is not populated on $modelClass.",
                    );
                }

                $relatedRecords = $model->relatedRecords();
                $target = $relatedRecords[$name] ?? null;
            } else {
                $name = $key;
                $target = $value;
            }

            $orderedNames[] = $name;
            $relation = $model->relationQuery($name);
            $detachRelation = $detach ?? (!is_int($key) || (!$relation->isMultiple() && $target !== null));

            if ($relation->getVia() !== null || $relation->isMultiple()) {
                if (!is_iterable($target)) {
                    throw new InvalidArgumentException(
                        "Targets for relation \"$name\" must be iterable.",
                    );
                }

                /** @var iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $target */
                $multiple[$name] = [$relation, self::snapshotTargets($snapshot, $target), $detachRelation];
                continue;
            }

            if ($target !== null && !$target instanceof ActiveRecordInterface) {
                throw new InvalidArgumentException(
                    "Target for singular relation \"$name\" must be an ActiveRecordInterface instance or null.",
                );
            }

            if ($target !== null) {
                $snapshot->add($target);
            }

            $link = $relation->getLink();
            $relatedPrototype = $relation->getModel();
            $p1 = $relatedPrototype->isPrimaryKey(array_keys($link));
            $p2 = $model->isPrimaryKey($link);

            if (!$p1 && !$p2) {
                throw new InvalidCallException(
                    "Unable to save relation \"$name\": the link defining the relation does not involve any primary key.",
                );
            }

            if ($p1 && (!$p2 || ($model->isNew() && $target !== null && !$target->isNew()))) {
                $belongsTo[$name] = [$relation, $target, $detachRelation];
            } else {
                $dependentHasOne[$name] = [$relation, $target, $detachRelation];
            }
        }

        /** @var array<string, SyncResult> */
        return self::transaction(
            $model,
            $snapshot,
            static function () use ($model, $orderedNames, $belongsTo, $dependentHasOne, $multiple, $delete): array {
                $computed = [];

                foreach ($belongsTo as $name => [$relation, $target, $detachRelation]) {
                    $computed[$name] = self::saveBelongsTo($model, $name, $relation, $target, $detachRelation);
                }

                $model->save();

                foreach ($dependentHasOne as $name => [$relation, $target, $detachRelation]) {
                    $computed[$name] = self::saveDependentHasOne($model, $name, $relation, $target, $detachRelation, $delete);
                }

                foreach ($multiple as $name => [$relation, $targets, $detachRelation]) {
                    $computed[$name] = self::syncRelation($model, $name, $relation, $targets, $detachRelation, $delete);
                }

                $results = [];
                foreach ($orderedNames as $name) {
                    $results[$name] = $computed[$name];
                }

                return $results;
            },
        );
    }

    /**
     * Runs the callback in a transaction and restores the in-memory state of the models when it is rolled back.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     */
    private static function transaction(
        ActiveRecordInterface $model,
        ModelStateSnapshot $snapshot,
        Closure $callback,
    ): mixed {
        try {
            /** @var T */
            return $model->db()->transaction($callback);
        } catch (Throwable $e) {
            $snapshot->restore();

            throw $e;
        }
    }

    /**
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets
     *
     * @return iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string>
     */
    private static function snapshotTargets(ModelStateSnapshot $snapshot, iterable $targets): iterable
    {
        $pairs = [];
        foreach ($targets as $key => $target) {
            if ($target instanceof ActiveRecordInterface) {
                $snapshot->add($target);
            }

            $pairs[] = [$key, $target];
        }

        // Iterators can be not rewindable and can have duplicate keys.
        return (static function () use ($pairs): iterable {
            foreach ($pairs as [$key, $target]) {
                yield $key => $target;
            }
        })();
    }

    private static function saveBelongsTo(
        ActiveRecordInterface $model,
        string $relationName,
        ActiveQueryInterface $relation,
        ?ActiveRecordInterface $target,
        bool $detach,
    ): SyncResult {
        $link = $relation->getLink();
        $oldKey = self::readExistingOwnerForeignKey($model, $link);

        if ($target === null) {
            if (!$detach) {
                return new SyncResult();
            }

            foreach ($link as $ownerFk) {
                $model->set($ownerFk, null);
            }

            $model->populateRelation($relationName, null);

            return new SyncResult(detached: $oldKey !== null ? [$oldKey] : []);
        }

        $wasNew = $target->isNew();
        $wasChanged = !$wasNew && $target->isChanged();

        if ($wasNew || $wasChanged) {
            $target->save();
        }

        $newKeyValues = [];
        foreach ($link as $relatedPk => $ownerFk) {
            $val = $target->get($relatedPk);
            if (!self::isScalarKey($val)) {
                $targetClass = $target::class;
                throw new InvalidCallException(
                    "Unable to save relation \"$relationName\": the primary key \"$relatedPk\" of $targetClass is null.",
                );
            }

            $newKeyValues[$relatedPk] = $val;
            $model->set($ownerFk, $val);
        }

        $newKey = count($newKeyValues) === 1 ? reset($newKeyValues) : $newKeyValues;
        $model->populateRelation($relationName, $target);

        if ($oldKey === null) {
            return new SyncResult(attached: [$newKey]);
        }

        $oldMap = is_array($oldKey) ? $oldKey : [array_key_first($link) => $oldKey];
        if (self::canonicalSignature($oldMap) !== self::canonicalSignature($newKeyValues)) {
            return new SyncResult(
                attached: [$newKey],
                detached: $detach ? [$oldKey] : [],
            );
        }

        return new SyncResult(updated: $wasChanged ? [$newKey] : []);
    }

    /**
     * @param array<string, string> $link
     *
     * @return TargetKey|null
     */
    private static function readExistingOwnerForeignKey(ActiveRecordInterface $model, array $link): array|float|int|string|null
    {
        $values = [];
        foreach ($link as $relatedPk => $ownerFk) {
            $val = $model->oldValue($ownerFk);
            if (!self::isScalarKey($val)) {
                return null;
            }

            $values[$relatedPk] = $val;
        }

        return count($values) === 1 ? reset($values) : $values;
    }

    private static function saveDependentHasOne(
        ActiveRecordInterface $model,
        string $relationName,
        ActiveQueryInterface $relation,
        ?ActiveRecordInterface $target,
        bool $detach,
        bool $delete,
    ): SyncResult {
        $link = $relation->getLink();
        $ownerFkValues = self::extractOwnerLinkValues($model, $link, $relationName);

        $existing = $model->relationQuery($relationName)->one();
        $existingRecord = $existing instanceof ActiveRecordInterface ? $existing : null;

        if ($target === null) {
            $detached = [];
            if ($detach && $existingRecord !== null) {
                $detached[] = self::extractRecordKey($existingRecord);
                self::detachChildRecord($existingRecord, $link, $delete);
            }

            $model->populateRelation($relationName, null);

            return new SyncResult(detached: $detached);
        }

        $sameAsExisting = $existingRecord !== null && $existingRecord->equals($target);
        $detached = [];

        if ($detach && $existingRecord !== null && !$sameAsExisting) {
            $detached[] = self::extractRecordKey($existingRecord);
            self::detachChildRecord($existingRecord, $link, $delete);
        }

        foreach ($ownerFkValues as $childFk => $ownerVal) {
            $target->set($childFk, $ownerVal);
        }

        $wasNew = $target->isNew();
        $wasChanged = !$wasNew && $target->isChanged();

        if ($wasNew || $wasChanged) {
            $target->save();
        }

        $targetKey = self::extractRecordKey($target);
        $model->populateRelation($relationName, $target);

        if ($sameAsExisting) {
            return new SyncResult(
                detached: $detached,
                updated: $wasChanged ? [$targetKey] : [],
            );
        }

        return new SyncResult(attached: [$targetKey], detached: $detached);
    }

    /**
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets
     */
    private static function syncRelation(
        ActiveRecordInterface $model,
        string $relationName,
        ActiveQueryInterface $relation,
        iterable $targets,
        bool $detach,
        bool $delete,
    ): SyncResult {
        $via = $relation->getVia();
        if ($via !== null) {
            return self::syncViaRelation($model, $relationName, $relation, $via, $targets, $detach, $delete);
        }

        $link = $relation->getLink();
        if (count($link) === 1) {
            $relatedProp = array_key_first($link);
            $ownerProp = $link[$relatedProp];
            $ownerValue = $model->get($ownerProp);
            if ($ownerValue === null && self::isArrayColumn($model, $ownerProp)) {
                $ownerValue = [];
            }
            if (is_array($ownerValue)) {
                return self::syncArrayPropertyRelation(
                    $model,
                    $relationName,
                    $relatedProp,
                    $ownerProp,
                    $ownerValue,
                    $targets,
                    $detach,
                );
            }
        }

        return self::syncDirectHasMany($model, $relationName, $relation, $targets, $detach, $delete);
    }

    /**
     * @param ActiveQueryInterface|array{string, ActiveQueryInterface} $via
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets
     */
    private static function syncViaRelation(
        ActiveRecordInterface $model,
        string $relationName,
        ActiveQueryInterface $relation,
        ActiveQueryInterface|array $via,
        iterable $targets,
        bool $detach,
        bool $delete,
    ): SyncResult {
        if (is_array($via)) {
            [$viaName, $viaRelation] = $via;
            $viaModelPrototype = $viaRelation->getModel();
            $viaTable = $viaModelPrototype->tableName();
        } else {
            $viaName = null;
            $viaRelation = $via;
            $viaModelPrototype = null;
            $from = $viaRelation->getFrom();
            /** @var string $viaTable */
            $viaTable = reset($from);
        }

        if ($viaRelation->getVia() !== null) {
            throw new InvalidCallException(
                "Unable to sync relation \"$relationName\": nested via relations are not supported.",
            );
        }

        $ownerColumns = self::extractOwnerLinkValues($model, $viaRelation->getLink(), $relationName);

        $scopeCondition = $ownerColumns;
        $viaConditions = array_values(array_filter([$viaRelation->getWhere(), $viaRelation->getOn()]));
        if ($viaConditions !== []) {
            $viaCondition = ['and', ...$viaConditions];
            $viaParams = $viaRelation->getParams();
            if ($viaParams !== []) {
                // Keep the bound parameters together with the condition in all queries below.
                $viaSql = $model->db()->getQueryBuilder()->buildCondition($viaCondition, $viaParams);
                // Parameters of other query parts, for example joins, are not used in the condition and cannot be bound.
                $viaParams = array_filter(
                    $viaParams,
                    static fn(int|string $name): bool => is_int($name)
                        || preg_match('/:' . preg_quote(ltrim($name, ':'), '/') . '\b/', $viaSql) === 1,
                    ARRAY_FILTER_USE_KEY,
                );
                $viaCondition = new Expression("($viaSql)", $viaParams);
            }
            $scopeCondition = ['and', $scopeCondition, $viaCondition];
        }

        $link = $relation->getLink();
        $junctionKeyCols = array_values($link);
        $selectColumns = $junctionKeyCols;
        [$desired, $extraColumns] = self::parseViaTargets($targets, $link, $relationName);
        $linkColumns = array_intersect($extraColumns, [...array_keys($ownerColumns), ...$junctionKeyCols]);
        if ($linkColumns !== []) {
            throw new InvalidArgumentException(
                "Pivot columns for relation \"$relationName\" cannot contain link columns: \""
                . implode('", "', $linkColumns) . '".',
            );
        }
        foreach ($extraColumns as $col) {
            if (!in_array($col, $selectColumns, true)) {
                $selectColumns[] = $col;
            }
        }

        /** @var list<array<string, mixed>> $existingRows */
        $existingRows = (new Query($model->db()))
            ->select($selectColumns)
            ->from($viaTable)
            ->where($scopeCondition)
            ->all();

        /** @var TableSchemaInterface $tableSchema */
        $tableSchema = $model->db()->getTableSchema($viaTable);
        $relatedProps = array_keys($link);
        $isSingleKey = count($link) === 1;
        $singleJunctionCol = $junctionKeyCols[0];

        /** @var array<string, array{row: array<string, mixed>, junctionKeys: array<string, float|int|string>, key: TargetKey}> $existing */
        $existing = [];
        foreach ($existingRows as $row) {
            $rowJunctionKeys = [];
            foreach ($link as $juncCol) {
                $typed = self::typecastColumnValue($tableSchema, $juncCol, $row[$juncCol] ?? null);
                if (!self::isScalarKey($typed)) {
                    continue 2;
                }

                $rowJunctionKeys[$juncCol] = $typed;
            }

            $sig = self::canonicalSignature($rowJunctionKeys);
            /** @var TargetKey $existingKey */
            $existingKey = $isSingleKey
                ? $rowJunctionKeys[$singleJunctionCol]
                : array_combine($relatedProps, $rowJunctionKeys);

            $existing[$sig] = [
                'row' => $row,
                'junctionKeys' => $rowJunctionKeys,
                'key' => $existingKey,
            ];
        }

        $detached = [];
        if ($detach) {
            $toDetach = [];
            foreach ($existing as $sig => $ex) {
                if (!isset($desired[$sig])) {
                    $toDetach[] = $ex;
                    $detached[] = $ex['key'];
                }
            }

            if ($toDetach !== []) {
                $targetMatch = [
                    'or',
                    ...array_map(
                        static fn(array $item): array => $item['junctionKeys'],
                        $toDetach,
                    ),
                ];
                $detachCondition = ['and', $scopeCondition, $targetMatch];

                if ($delete) {
                    if ($viaModelPrototype !== null) {
                        $viaModelPrototype->deleteAll($detachCondition);
                    } else {
                        $model->db()->createCommand()->delete($viaTable, $detachCondition)->execute();
                    }
                } else {
                    $nulls = array_fill_keys(array_merge(array_keys($ownerColumns), $junctionKeyCols), null);
                    if ($viaModelPrototype !== null) {
                        $viaModelPrototype->updateAll($nulls, $detachCondition);
                    } else {
                        $model->db()->createCommand()->update($viaTable, $nulls, $detachCondition)->execute();
                    }
                }
            }
        }

        $attached = [];
        $updated = [];

        foreach ($desired as $sig => $item) {
            if (isset($existing[$sig])) {
                $existingRow = $existing[$sig]['row'];
                $changedExtra = [];
                foreach ($item['extra'] as $col => $newVal) {
                    $oldTyped = self::typecastColumnValue($tableSchema, $col, $existingRow[$col] ?? null);
                    $newTyped = self::typecastColumnValue($tableSchema, $col, $newVal);
                    if (!self::isSameValue($tableSchema, $col, $oldTyped, $newTyped)) {
                        $changedExtra[$col] = $newVal;
                    }
                }

                if ($changedExtra !== []) {
                    $rowCondition = ['and', $scopeCondition, $item['junctionKeys']];
                    if ($viaModelPrototype !== null) {
                        $viaModelPrototype->updateAll($changedExtra, $rowCondition);
                    } else {
                        $model->db()->createCommand()->update($viaTable, $changedExtra, $rowCondition)->execute();
                    }

                    $updated[] = $item['key'];
                }

                continue;
            }

            $columns = array_merge($ownerColumns, $item['junctionKeys'], $item['extra']);
            if ($viaModelPrototype !== null) {
                $junctionRecord = $model->createQuery($viaModelPrototype::class)->getModel();
                foreach ($columns as $col => $val) {
                    $junctionRecord->set($col, $val);
                }

                $junctionRecord->insert();
            } else {
                $model->db()->createCommand()->insert($viaTable, $columns)->execute();
            }

            $attached[] = $item['key'];
        }

        if ($viaName !== null) {
            $model->resetRelation($viaName);
        }
        $model->resetRelation($relationName);

        return new SyncResult($attached, $detached, $updated);
    }

    /**
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets
     * @param array<string, string> $link
     *
     * @return list{
     *     array<string, array{key: TargetKey, junctionKeys: array<string, float|int|string>, extra: array<string, mixed>}>,
     *     list<string>
     * }
     */
    private static function parseViaTargets(iterable $targets, array $link, string $relationName): array
    {
        $relatedProps = array_keys($link);
        $isSingleKey = count($link) === 1;
        $singleRelatedProp = $relatedProps[0];
        $singleJunctionCol = $link[$singleRelatedProp];

        $desired = [];
        $extraColumns = [];

        foreach ($targets as $k => $v) {
            if ($v instanceof ActiveRecordInterface) {
                if ($v->isNew()) {
                    throw new InvalidCallException(
                        "Unable to sync relation \"$relationName\": related models cannot be newly created.",
                    );
                }

                $targetKeyMap = [];
                $junctionKeys = [];
                foreach ($link as $relProp => $juncCol) {
                    $val = $v->get($relProp);
                    if (!self::isScalarKey($val)) {
                        $targetClass = $v::class;
                        throw new InvalidCallException(
                            "Unable to sync relation \"$relationName\": the link property \"$relProp\" of $targetClass is null.",
                        );
                    }

                    $targetKeyMap[$relProp] = $val;
                    $junctionKeys[$juncCol] = $val;
                }

                $targetKey = $isSingleKey ? $targetKeyMap[$singleRelatedProp] : $targetKeyMap;
                $extra = [];
            } elseif (self::isScalarKey($v)) {
                if (!$isSingleKey) {
                    throw new InvalidArgumentException(
                        "Composite relation \"$relationName\" requires target keys as associative arrays or ActiveRecordInterface instances.",
                    );
                }

                $targetKey = $v;
                $junctionKeys = [$singleJunctionCol => $v];
                $extra = [];
            } elseif (is_array($v)) {
                if ($isSingleKey && !array_key_exists($singleRelatedProp, $v)) {
                    if (!self::isScalarKey($k)) {
                        throw new InvalidArgumentException(
                            "Invalid target key for relation \"$relationName\".",
                        );
                    }
                    $targetKey = $k;
                    $junctionKeys = [$singleJunctionCol => $k];
                    $extra = $v;
                } else {
                    $targetKeyMap = [];
                    $junctionKeys = [];
                    $extra = $v;

                    foreach ($link as $relProp => $juncCol) {
                        if (!array_key_exists($relProp, $v) || !self::isScalarKey($v[$relProp])) {
                            throw new InvalidArgumentException(
                                "Target array for relation \"$relationName\" is missing scalar key \"$relProp\".",
                            );
                        }

                        $val = $v[$relProp];
                        $targetKeyMap[$relProp] = $val;
                        $junctionKeys[$juncCol] = $val;
                        unset($extra[$relProp]);
                    }

                    $targetKey = $isSingleKey ? $targetKeyMap[$singleRelatedProp] : $targetKeyMap;
                }
            } else {
                throw new InvalidArgumentException("Invalid target for relation \"$relationName\".");
            }

            foreach ($extra as $extraCol => $_) {
                if (!in_array($extraCol, $extraColumns, true)) {
                    $extraColumns[] = $extraCol;
                }
            }

            $sig = self::canonicalSignature($junctionKeys);
            $desired[$sig] = [
                'key' => $targetKey,
                'junctionKeys' => $junctionKeys,
                'extra' => $extra,
            ];
        }

        return [$desired, $extraColumns];
    }

    /**
     * @param array<array-key, mixed> $currentValues
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets
     */
    private static function syncArrayPropertyRelation(
        ActiveRecordInterface $model,
        string $relationName,
        string $relatedProp,
        string $ownerProp,
        array $currentValues,
        iterable $targets,
        bool $detach,
    ): SyncResult {
        /** @var array<string, float|int|string> $currentMap */
        $currentMap = [];
        foreach ($currentValues as $val) {
            if (self::isScalarKey($val)) {
                $currentMap[self::canonicalSignature([$relatedProp => $val])] = $val;
            }
        }

        /** @var array<string, float|int|string> $desiredMap */
        $desiredMap = [];
        foreach ($targets as $target) {
            if ($target instanceof ActiveRecordInterface) {
                if ($target->isNew()) {
                    throw new InvalidCallException(
                        "Unable to sync relation \"$relationName\": related models cannot be newly created.",
                    );
                }
                $val = $target->get($relatedProp);
            } else {
                $val = $target;
            }

            if (!self::isScalarKey($val)) {
                throw new InvalidArgumentException(
                    "Invalid target key for array property relation \"$relationName\".",
                );
            }

            $desiredMap[self::canonicalSignature([$relatedProp => $val])] = $val;
        }

        $detached = [];
        $finalMap = $detach ? [] : $currentMap;

        if ($detach) {
            foreach ($currentMap as $sig => $val) {
                if (!isset($desiredMap[$sig])) {
                    $detached[] = $val;
                }
            }
        }

        $attached = [];
        foreach ($desiredMap as $sig => $val) {
            if (!isset($currentMap[$sig])) {
                $attached[] = $val;
            }
            $finalMap[$sig] = $val;
        }

        if ($attached !== [] || $detached !== []) {
            $model->set($ownerProp, array_values($finalMap));
            $model->save();
        }

        $model->resetRelation($relationName);

        return new SyncResult(attached: $attached, detached: $detached);
    }

    /**
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets
     */
    private static function syncDirectHasMany(
        ActiveRecordInterface $model,
        string $relationName,
        ActiveQueryInterface $relation,
        iterable $targets,
        bool $detach,
        bool $delete,
    ): SyncResult {
        $link = $relation->getLink();
        if (!$model->isPrimaryKey($link)) {
            throw new InvalidCallException(
                "Unable to sync relation \"$relationName\": the link defining the relation does not involve any primary key.",
            );
        }

        $ownerFkValues = self::extractOwnerLinkValues($model, $link, $relationName);
        $relatedPrototype = $relation->getModel();
        $childPkNames = $relatedPrototype->primaryKey();
        $isSingleChildPk = count($childPkNames) === 1;

        /** @var list<ActiveRecordInterface> $existingRecords */
        $existingRecords = $model->relationQuery($relationName)->all();

        /** @var array<string, ActiveRecordInterface> $existingByPk */
        $existingByPk = [];
        foreach ($existingRecords as $record) {
            $existingByPk[self::canonicalSignature($record->primaryKeyValues())] = $record;
        }

        $keptSigs = [];
        /** @var list<ActiveRecordInterface> $newModelsToInsert */
        $newModelsToInsert = [];
        /** @var list<array{record: ActiveRecordInterface, wasExistingChild: bool}> $existingModelsToSave */
        $existingModelsToSave = [];
        /** @var list<array<string, float|int|string>> $pkMapsToAttach */
        $pkMapsToAttach = [];

        foreach ($targets as $target) {
            if ($target instanceof ActiveRecordInterface) {
                if ($target->isNew()) {
                    $newModelsToInsert[] = $target;
                    continue;
                }

                $sig = self::canonicalSignature($target->primaryKeyValues());
                if (in_array($sig, $keptSigs, true)) {
                    continue;
                }
                $keptSigs[] = $sig;
                $existingModelsToSave[] = [
                    'record' => $target,
                    'wasExistingChild' => isset($existingByPk[$sig]),
                ];
                continue;
            }

            if (self::isScalarKey($target)) {
                if (!$isSingleChildPk) {
                    throw new InvalidArgumentException(
                        "Composite primary key relation \"$relationName\" requires target keys as associative arrays or ActiveRecordInterface instances.",
                    );
                }
                $pkMap = [$childPkNames[0] => $target];
            } elseif (is_array($target)) {
                $pkMap = [];
                foreach ($childPkNames as $pkName) {
                    if (!array_key_exists($pkName, $target) || !self::isScalarKey($target[$pkName])) {
                        throw new InvalidArgumentException(
                            "Target array for relation \"$relationName\" is missing primary key \"$pkName\".",
                        );
                    }
                    $pkMap[$pkName] = $target[$pkName];
                }

                $unknownKeys = array_keys(array_diff_key($target, array_flip($childPkNames)));
                if ($unknownKeys !== []) {
                    throw new InvalidArgumentException(
                        "Target array for relation \"$relationName\" can contain only primary keys, got: \""
                        . implode('", "', $unknownKeys) . '".',
                    );
                }
            } else {
                throw new InvalidArgumentException("Invalid target for relation \"$relationName\".");
            }

            $sig = self::canonicalSignature($pkMap);
            if (in_array($sig, $keptSigs, true)) {
                continue;
            }
            $keptSigs[] = $sig;

            if (!isset($existingByPk[$sig])) {
                $pkMapsToAttach[] = $pkMap;
            }
        }

        $detached = [];
        if ($detach) {
            foreach ($existingByPk as $sig => $orphan) {
                if (!in_array($sig, $keptSigs, true)) {
                    $detached[] = self::extractRecordKey($orphan);
                    self::detachChildRecord($orphan, $link, $delete);
                }
            }
        }

        $attached = [];
        $updated = [];

        foreach ($existingModelsToSave as $entry) {
            $record = $entry['record'];
            foreach ($ownerFkValues as $childFk => $ownerVal) {
                $record->set($childFk, $ownerVal);
            }

            if ($entry['wasExistingChild']) {
                if ($record->isChanged()) {
                    $record->update();
                    $updated[] = self::extractRecordKey($record);
                }
            } else {
                $record->save();
                $attached[] = self::extractRecordKey($record);
            }
        }

        foreach ($pkMapsToAttach as $pkMap) {
            $record = $model->createQuery($relatedPrototype::class)->findByPk($pkMap);
            if (!$record instanceof ActiveRecordInterface) {
                $relatedClass = $relatedPrototype::class;
                throw new InvalidCallException(
                    "Unable to sync relation \"$relationName\": related record $relatedClass was not found.",
                );
            }

            foreach ($ownerFkValues as $childFk => $ownerVal) {
                $record->set($childFk, $ownerVal);
            }
            $record->save();
            $attached[] = self::extractRecordKey($record);
        }

        foreach ($newModelsToInsert as $newRecord) {
            foreach ($ownerFkValues as $childFk => $ownerVal) {
                $newRecord->set($childFk, $ownerVal);
            }
            $newRecord->insert();
            $attached[] = self::extractRecordKey($newRecord);
        }

        $model->resetRelation($relationName);

        return new SyncResult($attached, $detached, $updated);
    }

    /**
     * @param array<string, string> $link
     *
     * @return array<string, float|int|string>
     */
    private static function extractOwnerLinkValues(
        ActiveRecordInterface $model,
        array $link,
        string $relationName,
    ): array {
        $values = [];
        foreach ($link as $foreignCol => $ownerProp) {
            $val = $model->get($ownerProp);
            if (!self::isScalarKey($val)) {
                $modelClass = $model::class;
                throw new InvalidCallException(
                    "Unable to sync relation \"$relationName\": the link property \"$ownerProp\" of $modelClass is null.",
                );
            }

            $values[$foreignCol] = $val;
        }

        return $values;
    }

    /**
     * @param array<string, string> $link
     */
    private static function detachChildRecord(
        ActiveRecordInterface $record,
        array $link,
        bool $delete,
    ): void {
        if ($delete) {
            $record->delete();
            return;
        }

        foreach ($link as $childFk => $_) {
            $record->set($childFk, null);
        }
        $record->save();
    }

    /**
     * @return TargetKey
     */
    private static function extractRecordKey(ActiveRecordInterface $record): array|float|int|string
    {
        $pks = $record->primaryKeyValues();
        if (count($pks) === 1) {
            /** @var float|int|string */
            return reset($pks);
        }

        return $pks;
    }

    private static function typecastColumnValue(
        TableSchemaInterface $tableSchema,
        string $columnName,
        mixed $value,
    ): mixed {
        $column = $tableSchema->getColumn($columnName);

        return $column !== null ? $column->phpTypecast($value) : $value;
    }

    private static function isSameValue(
        TableSchemaInterface $tableSchema,
        string $columnName,
        mixed $old,
        mixed $new,
    ): bool {
        if ($old instanceof DateTimeInterface && $new instanceof DateTimeInterface) {
            // Compare values as they are stored, the column can keep only a part of them, for example only the date.
            $column = $tableSchema->getColumn($columnName);

            return $old == $new || ($column !== null && $column->dbTypecast($old) == $column->dbTypecast($new));
        }

        return $old === $new;
    }

    private static function isArrayColumn(ActiveRecordInterface $model, string $propertyName): bool
    {
        $type = $model->db()->getTableSchema($model->tableName())?->getColumn($propertyName)?->getType();

        return $type === ColumnType::ARRAY || $type === ColumnType::JSON;
    }

    /**
     * @phpstan-assert-if-true float|int|string $value
     */
    private static function isScalarKey(mixed $value): bool
    {
        return is_int($value) || is_string($value) || is_float($value);
    }

    /**
     * @param array<string, float|int|string|null> $values
     */
    private static function canonicalSignature(array $values): string
    {
        return serialize(array_map(strval(...), $values));
    }
}
