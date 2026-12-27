<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests\Driver\Oracle;

use Yiisoft\ActiveRecord\Tests\Support\OracleHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

final class PropertyCastingTest extends \Yiisoft\ActiveRecord\Tests\PropertyCastingTest
{
    public function testUpsert(): void
    {
        $this->markTestSkipped('Oracle does not support RETURNING clause in UPDATE statement.');
    }

    protected static function createConnection(): ConnectionInterface
    {
        return (new OracleHelper())->createConnection();
    }
}
