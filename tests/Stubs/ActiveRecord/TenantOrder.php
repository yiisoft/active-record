<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord;

use Yiisoft\ActiveRecord\Event\Handler\QueryFilter;
use Yiisoft\ActiveRecord\Event\Handler\SoftDelete;

#[QueryFilter('tenant', [TenantContext::class, 'getCustomerId'], 'customer_id')]
#[SoftDelete]
final class TenantOrder extends Order {}
