<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\PropertyCasterInterface;

use function is_string;
use function strlen;

final class EmailAddressCaster implements PropertyCasterInterface
{
    public function __construct(
        private readonly string $prefix = '',
    ) {}

    public function toPhp(mixed $value): ?EmailAddress
    {
        if ($value === null || $value instanceof EmailAddress) {
            return $value;
        }

        return new EmailAddress($this->prefix . (string) $value);
    }

    public function toDatabase(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof EmailAddress) {
            $address = $value->address;

            if ($this->prefix !== '' && str_starts_with($address, $this->prefix)) {
                return substr($address, strlen($this->prefix));
            }

            return $address;
        }

        return is_string($value) ? $value : (string) $value;
    }
}
