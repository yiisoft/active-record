<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord;

/**
 * Converts a model property value between its PHP representation and the value passed to the database layer.
 *
 * Attach a caster to a model class or property with {@see Cast}.
 */
interface PropertyCasterInterface
{
    /**
     * Converts a value retrieved from the database (after column-level typecasting) into the PHP property value.
     *
     * Receives `null` as-is when the database value is `NULL`.
     */
    public function toPhp(mixed $value): mixed;

    /**
     * Converts a PHP property value into a value understood by the database layer.
     *
     * Receives `null` as-is when the property value is `null`.
     *
     * The values of query conditions pass through this method too, for example `'user@example.com'` of
     * `where(['email' => 'user@example.com'])`, so a value that is already a database value must be returned as is.
     */
    public function toDatabase(mixed $value): mixed;
}
