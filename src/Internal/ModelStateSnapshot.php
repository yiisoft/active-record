<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use Closure;
use ReflectionObject;
use ReflectionProperty;
use Yiisoft\ActiveRecord\ActiveRecordInterface;

use function method_exists;
use function spl_object_id;

/**
 * Remembers the in-memory state of models so that it can be restored after a database transaction is rolled back.
 *
 * @internal
 */
final class ModelStateSnapshot
{
    /**
     * @var array<int, array{ActiveRecordInterface, list<array{ReflectionProperty, bool, mixed}>}>
     */
    private array $states = [];

    public function add(ActiveRecordInterface $model): void
    {
        $id = spl_object_id($model);

        if (isset($this->states[$id])) {
            return;
        }

        $values = [];
        $class = new ReflectionObject($model);

        do {
            foreach ($class->getProperties() as $property) {
                if (
                    $property->isStatic()
                    || $property->isReadOnly()
                    || $property->getDeclaringClass()->getName() !== $class->getName()
                    || (method_exists($property, 'isVirtual') && $property->isVirtual())
                ) {
                    continue;
                }

                $isInitialized = $property->isInitialized($model);
                $values[] = [$property, $isInitialized, $isInitialized ? self::read($property, $model) : null];
            }

            $class = $class->getParentClass();
        } while ($class !== false);

        $this->states[$id] = [$model, $values];
    }

    public function restore(): void
    {
        foreach ($this->states as [$model, $values]) {
            foreach ($values as [$property, $wasInitialized, $value]) {
                if ($wasInitialized) {
                    self::write($property, $model, $value);
                } elseif ($property->isInitialized($model) && !self::hasHooks($property)) {
                    self::uninitialize($property, $model);
                }
            }
        }
    }

    private static function read(ReflectionProperty $property, ActiveRecordInterface $model): mixed
    {
        // Bypass property hooks on PHP 8.4+.
        return method_exists($property, 'getRawValue')
            ? $property->getRawValue($model)
            : $property->getValue($model);
    }

    private static function write(ReflectionProperty $property, ActiveRecordInterface $model, mixed $value): void
    {
        // Bypass property hooks on PHP 8.4+.
        if (method_exists($property, 'setRawValue')) {
            $property->setRawValue($model, $value);
        } else {
            $property->setValue($model, $value);
        }
    }

    /**
     * Properties with hooks cannot be unset.
     */
    private static function hasHooks(ReflectionProperty $property): bool
    {
        return method_exists($property, 'hasHooks') && $property->hasHooks();
    }

    private static function uninitialize(ReflectionProperty $property, ActiveRecordInterface $model): void
    {
        $name = $property->getName();

        Closure::bind(
            static function () use ($model, $name): void {
                unset($model->$name);
            },
            null,
            $property->getDeclaringClass()->getName(),
        )();
    }
}
