<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Event;

use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Event triggered after records have been deleted from the database via {@see ActiveRecordInterface::deleteAll()}.
 *
 * @see ActiveRecordInterface::deleteAll()
 *
 * @phpstan-import-type ParamsType from ConnectionInterface
 */
final class AfterDeleteAll extends AbstractEvent
{
    /**
     * @param ActiveRecordInterface $model The model instance used to delete records.
     * @param int &$count Number of deleted rows.
     * @param mixed[] $condition The condition that matched the deleted records.
     * @param ParamsType $params The parameters bound to the SQL statement.
     */
    public function __construct(
        ActiveRecordInterface $model,
        public int &$count,
        public readonly array $condition = [],
        public readonly array $params = [],
    ) {
        parent::__construct($model);
    }
}
