<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\PropertyCasterInterface;

final class StatefulCounterCaster implements PropertyCasterInterface
{
    private int $calls = 0;

    public function toPhp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $this->calls++;

        return $this->calls . ':' . (string) $value;
    }

    public function toDatabase(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $this->calls++;

        return $this->calls . ':' . (string) $value;
    }
}
