<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\Casting;

use Yiisoft\ActiveRecord\Cast;

final class CastPrivateChildCustomer extends CastPrivateParentCustomer
{
    #[Cast(new EmailAddressCaster('vip:'))]
    private EmailAddress $email;

    public function get(string $propertyName): mixed
    {
        if ($propertyName === 'email') {
            return $this->email ?? null;
        }

        return parent::get($propertyName);
    }

    public function getEmail(): EmailAddress
    {
        return $this->email;
    }

    public function setEmail(EmailAddress $email): void
    {
        $this->set('email', $email);
    }

    protected function populateProperty(string $name, mixed $value): void
    {
        if ($name === 'email') {
            /** @var EmailAddress $value */
            $this->email = $value;
            return;
        }

        parent::populateProperty($name, $value);
    }
}
