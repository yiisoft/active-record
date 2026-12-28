<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord;

/**
 * Result of synchronizing a relation via {@see RelationSaver} or {@see Trait\RelationSyncTrait}.
 *
 * @phpstan-type TargetKey = array<string, float|int|string|null>|float|int|string
 */
final class SyncResult
{
    /**
     * @param list<TargetKey> $attached Keys of newly linked records.
     * @param list<TargetKey> $detached Keys of unlinked records.
     * @param list<TargetKey> $updated Keys of already linked records whose pivot or model columns were updated.
     */
    public function __construct(
        public readonly array $attached = [],
        public readonly array $detached = [],
        public readonly array $updated = [],
    ) {}

    public function hasChanges(): bool
    {
        return $this->attached !== [] || $this->detached !== [] || $this->updated !== [];
    }
}
