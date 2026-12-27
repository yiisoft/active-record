<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Event;

use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Event triggered before records are deleted from the database via {@see ActiveRecordInterface::deleteAll()}.
 * It allows modifying the condition and parameters that will be used for the delete operation.
 *
 * @see ActiveRecordInterface::deleteAll()
 *
 * @phpstan-import-type ParamsType from ConnectionInterface
 */
final class BeforeDeleteAll extends AbstractEvent
{
    /**
     * @param ActiveRecordInterface $model The model instance used to delete records.
     * @param mixed[] &$condition The condition that matches the records to delete.
     * @param ParamsType &$params The parameters to bind to the SQL statement.
     */
    public function __construct(
        ActiveRecordInterface $model,
        public array &$condition,
        public array &$params = [],
    ) {
        parent::__construct($model);
    }
}
