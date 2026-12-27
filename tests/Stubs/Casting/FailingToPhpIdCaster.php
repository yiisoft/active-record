<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use InvalidArgumentException;
use Yiisoft\ActiveRecord\PropertyCasterInterface;

final class FailingToPhpIdCaster implements PropertyCasterInterface
{
    public function toPhp(mixed $value): mixed
    {
        throw new InvalidArgumentException('Cannot hydrate generated PK');
    }

    public function toDatabase(mixed $value): mixed
    {
        return $value;
    }
}
