<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Trait;

use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecordInterface;
use Yiisoft\ActiveRecord\Event\AfterCreateQuery;
use Yiisoft\ActiveRecord\Event\AfterDelete;
use Yiisoft\ActiveRecord\Event\AfterDeleteAll;
use Yiisoft\ActiveRecord\Event\AfterInsert;
use Yiisoft\ActiveRecord\Event\AfterPopulate;
use Yiisoft\ActiveRecord\Event\AfterSave;
use Yiisoft\ActiveRecord\Event\AfterUpdate;
use Yiisoft\ActiveRecord\Event\AfterUpsert;
use Yiisoft\ActiveRecord\Event\BeforeCreateQuery;
use Yiisoft\ActiveRecord\Event\BeforeDelete;
use Yiisoft\ActiveRecord\Event\BeforeDeleteAll;
use Yiisoft\ActiveRecord\Event\BeforeInsert;
use Yiisoft\ActiveRecord\Event\BeforePopulate;
use Yiisoft\ActiveRecord\Event\BeforeSave;
use Yiisoft\ActiveRecord\Event\BeforeUpdate;
use Yiisoft\ActiveRecord\Event\BeforeUpsert;
use Yiisoft\ActiveRecord\Event\EventDispatcherProvider;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Trait to implement event dispatching for ActiveRecord.
 *
 * @see ActiveRecordInterface::delete()
 * @see ActiveRecordInterface::deleteAll()
 * @see ActiveRecordInterface::insert()
 * @see ActiveRecordInterface::populateRecord()
 * @see ActiveRecordInterface::query()
 * @see ActiveRecordInterface::save()
 * @see ActiveRecordInterface::update()
 * @see ActiveRecordInterface::upsert()
 *
 * @phpstan-import-type ParamsType from ConnectionInterface
 */
trait EventsTrait
{
    public function delete(): int
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforeDelete($this));

        if ($event->isDefaultPrevented()) {
            /** @var int */
            return $event->getReturnValue() ?? 0;
        }

        $result = parent::delete();

        $eventDispatcher->dispatch(new AfterDelete($this, $result));

        return $result;
    }

    /**
     * @param mixed[] $condition
     * @param ParamsType $params
     */
    public function deleteAll(array $condition = [], array $params = []): int
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforeDeleteAll($this, $condition, $params));

        if ($event->isDefaultPrevented()) {
            /** @var int */
            return $event->getReturnValue() ?? 0;
        }

        $result = parent::deleteAll($condition, $params);

        $eventDispatcher->dispatch(new AfterDeleteAll($this, $result, $condition, $params));

        return $result;
    }

    public function insert(?array $properties = null): void
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforeInsert($this, $properties));

        if ($event->isDefaultPrevented()) {
            return;
        }

        parent::insert($properties);

        $eventDispatcher->dispatch(new AfterInsert($this));
    }

    public function populateRecord(array|object $data): static
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforePopulate($this, $data)); // @phpstan-ignore argument.type

        if ($event->isDefaultPrevented()) {
            return $this;
        }

        parent::populateRecord($data);

        $eventDispatcher->dispatch(new AfterPopulate($this, $data));

        return $this;
    }

    public static function query(ActiveRecordInterface|string|null $modelClass = null): ActiveQueryInterface
    {
        $model = $modelClass instanceof ActiveRecordInterface
            ? $modelClass
            : new ($modelClass ?? static::class)();

        $eventDispatcher = EventDispatcherProvider::get($model::class);
        $eventDispatcher->dispatch($event = new BeforeCreateQuery($model));

        if ($event->isDefaultPrevented()) {
            /** @var ActiveQueryInterface */
            return $event->getReturnValue();
        }

        $query = parent::query($model);

        $eventDispatcher->dispatch(new AfterCreateQuery($model, $query));

        return $query;
    }

    public function save(?array $properties = null): void
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforeSave($this, $properties));

        if ($event->isDefaultPrevented()) {
            return;
        }

        parent::save($properties);

        $eventDispatcher->dispatch(new AfterSave($this));
    }

    public function update(?array $properties = null): int
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforeUpdate($this, $properties));

        if ($event->isDefaultPrevented()) {
            /** @var int */
            return $event->getReturnValue() ?? 0;
        }

        $result = parent::update($properties);

        $eventDispatcher->dispatch(new AfterUpdate($this, $result));

        return $result;
    }

    public function upsert(?array $insertProperties = null, array|bool $updateProperties = true): void
    {
        $eventDispatcher = EventDispatcherProvider::get(static::class);
        $eventDispatcher->dispatch($event = new BeforeUpsert($this, $insertProperties, $updateProperties));

        if ($event->isDefaultPrevented()) {
            return;
        }

        parent::upsert($insertProperties, $updateProperties);

        $eventDispatcher->dispatch(new AfterUpsert($this));
    }
}
