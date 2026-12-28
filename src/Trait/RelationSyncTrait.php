<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Trait;

use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\ActiveRecord\RelationSaver;
use Yiisoft\ActiveRecord\SyncResult;

/**
 * Trait adding {@see RelationSyncTrait::sync()} and {@see RelationSyncTrait::saveWith()} relation persistence helpers
 * to an {@see ActiveRecordInterface} model.
 *
 * @see RelationSaver
 */
trait RelationSyncTrait
{
    /**
     * Synchronizes a `has-many` or `via` / `viaTable` relation with the given targets inside a transaction.
     *
     * @param string $relationName Case-sensitive name of the relation.
     * @param iterable<array-key, ActiveRecordInterface|array<string, mixed>|float|int|string> $targets Target keys,
     * related models, or `[id => $pivotColumns]` map for junction relations.
     * @param bool $detach Whether existing links missing from `$targets` should be unlinked.
     * @param bool $delete Whether detached junction or child records should be deleted (`true`) or have their foreign
     * keys set to `null` (`false`).
     */
    public function sync(
        string $relationName,
        iterable $targets,
        bool $detach = true,
        bool $delete = true,
    ): SyncResult {
        return RelationSaver::sync($this, $relationName, $targets, $detach, $delete);
    }

    /**
     * Saves this model together with the specified relations inside a single database transaction.
     *
     * @param array<int|string, mixed> $relations List of populated relation names (for example, `['customer', 'items']`)
     * or map of relation name to target model(s) or keys (for example, `['customer' => $customer, 'tags' => [1, 2]]`).
     * @param bool|null $detach Whether existing links missing from `$relations` should be unlinked. By default (`null`),
     * they are unlinked for relations passed with explicit targets and for singular relations populated with a record,
     * and kept for other relations passed by name.
     * @param bool $delete Whether detached junction or child records should be deleted (`true`) or have their foreign
     * keys set to `null` (`false`).
     *
     * @return array<string, SyncResult> Synchronization results indexed by relation name.
     */
    public function saveWith(
        array $relations = [],
        ?bool $detach = null,
        bool $delete = true,
    ): array {
        return RelationSaver::save($this, $relations, $detach, $delete);
    }
}
