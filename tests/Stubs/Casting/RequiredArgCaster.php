<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\PropertyCasterInterface;

final class RequiredArgCaster implements PropertyCasterInterface
{
    public function __construct(
        private readonly string $required,
    ) {}

    public function toPhp(mixed $value): mixed
    {
        return $this->required;
    }

    public function toDatabase(mixed $value): mixed
    {
        return $value;
    }
}
