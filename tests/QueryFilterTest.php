<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests;

use InvalidArgumentException;
use LogicException;
use Yiisoft\ActiveRecord\ActiveQuery;
use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Event\AfterCreateQuery;
use Yiisoft\ActiveRecord\Event\EventDispatcherProvider;
use Yiisoft\ActiveRecord\Event\Handler\QueryFilter;
use Yiisoft\ActiveRecord\Event\Handler\SoftDelete;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Customer;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\CustomerWithSoftDeletedOrders;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Order;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\OrderWithSoftDelete;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\TenantContext;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\TenantOrder;
use Yiisoft\ActiveRecord\Trait\EventsTrait;
use Yiisoft\Db\QueryBuilder\Condition\Equals;

use function array_map;

abstract class QueryFilterTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        EventDispatcherProvider::reset();
        TenantContext::$customerId = 1;
    }

    public function tearDown(): void
    {
        EventDispatcherProvider::reset();
        TenantContext::$customerId = 1;
        parent::tearDown();
    }

    public function testSoftDeleteWorksWithWhereSetWhereAndLifecycleModes(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderWithSoftDelete $order2 */
        $order2 = OrderWithSoftDelete::query()->findByPk(2);
        $order2->delete();

        $activeForCustomer2 = OrderWithSoftDelete::query()->where(['customer_id' => 2])->all();
        $this->assertCount(1, $activeForCustomer2);
        $this->assertSame(3, $activeForCustomer2[0]->get('id'));

        $this->assertNull(OrderWithSoftDelete::query()->setWhere(['id' => 2])->one());

        $reusableQuery = OrderWithSoftDelete::query()->where(['customer_id' => 2])->orderBy('id');
        $clonedOnlyDeleted = (clone $reusableQuery)->onlyDeleted();

        $this->assertSame(1, $reusableQuery->count());
        $this->assertCount(1, $reusableQuery->all());

        $onlyDeleted = $clonedOnlyDeleted->all();
        $this->assertCount(1, $onlyDeleted);
        $this->assertSame(2, $onlyDeleted[0]->get('id'));

        $allForCustomer2 = $reusableQuery->withDeleted()->all();
        $this->assertCount(2, $allForCustomer2);

        $restoredFilter = $reusableQuery->withoutDeleted()->all();
        $this->assertCount(1, $restoredFilter);
        $this->assertSame(3, $restoredFilter[0]->get('id'));
    }

    public function testSoftDeleteRespectsTableAliasesAndMultiTableFrom(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderWithSoftDelete $order1 */
        $order1 = OrderWithSoftDelete::query()->findByPk(1);
        $order1->delete();

        $aliased = OrderWithSoftDelete::query()
            ->alias('o')
            ->where(['o.customer_id' => 2])
            ->orderBy('o.id')
            ->all();
        $this->assertCount(2, $aliased);

        $multiFromKeyed = OrderWithSoftDelete::query()
            ->select(['o.*'])
            ->from(['c' => 'customer', 'order'])
            ->alias('o')
            ->where('[[c]].[[id]] = [[o]].[[customer_id]]')
            ->andWhere(['c.id' => 1])
            ->all();
        $this->assertCount(0, $multiFromKeyed);

        $multiFromUnaliased = OrderWithSoftDelete::query()
            ->select(['order.*'])
            ->from(['c' => 'customer', 'order'])
            ->where('[[c]].[[id]] = [[order]].[[customer_id]]')
            ->andWhere(['c.id' => 2])
            ->all();
        $this->assertCount(2, $multiFromUnaliased);

        $multiFromInlineAlias = OrderWithSoftDelete::query()
            ->select(['o.*'])
            ->from(['c' => 'customer', 'order AS o'])
            ->where('[[c]].[[id]] = [[o]].[[customer_id]]')
            ->andWhere(['c.id' => 2])
            ->all();
        $this->assertCount(2, $multiFromInlineAlias);
    }

    public function testLeftJoinWithPreservesUnmatchedParentRowsAndSupportsRelationFilterOverrides(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderWithSoftDelete $order1 */
        $order1 = OrderWithSoftDelete::query()->findByPk(1);
        $order1->delete();

        /** @var OrderWithSoftDelete $order2 */
        $order2 = OrderWithSoftDelete::query()->findByPk(2);
        $order2->delete();

        /** @var list<CustomerWithSoftDeletedOrders> $customers */
        $customers = CustomerWithSoftDeletedOrders::query()
            ->joinWith('orders')
            ->orderBy('customer.id')
            ->all();

        $this->assertSame([1, 2, 3], array_map(static fn(Customer $c): ?int => $c->getId(), $customers));
        $this->assertCount(0, $customers[0]->getOrders());
        $this->assertCount(1, $customers[1]->getOrders());
        $this->assertSame(3, $customers[1]->getOrders()[0]->getId());
        $this->assertCount(0, $customers[2]->getOrders());

        /** @var list<CustomerWithSoftDeletedOrders> $withDeletedCustomers */
        $withDeletedCustomers = CustomerWithSoftDeletedOrders::query()
            ->joinWith(['orders o' => static fn(ActiveQuery $q) => $q->withDeleted()])
            ->orderBy('customer.id')
            ->all();

        $this->assertCount(1, $withDeletedCustomers[0]->getOrders());
        $this->assertCount(2, $withDeletedCustomers[1]->getOrders());

        /** @var list<CustomerWithSoftDeletedOrders> $onlyDeletedInner */
        $onlyDeletedInner = CustomerWithSoftDeletedOrders::query()
            ->innerJoinWith(['orders o' => static fn(ActiveQuery $q) => $q->onlyDeleted()])
            ->orderBy('customer.id')
            ->all();

        $this->assertSame([1, 2], array_map(static fn(Customer $c): ?int => $c->getId(), $onlyDeletedInner));
        $this->assertSame(1, $onlyDeletedInner[0]->getOrders()[0]->getId());
        $this->assertSame(2, $onlyDeletedInner[1]->getOrders()[0]->getId());
    }

    public function testMultiPropertySoftDeletePartition(): void
    {
        $this->reloadFixtureAfterTest();

        $multiSoftDeleteModel = new #[SoftDelete(100, 'var1', 'var2', 'non_existent')] class extends ActiveRecord {
            use EventsTrait;

            public ?int $id = null;
            public ?int $var1 = null;
            public ?int $var2 = null;
            public ?int $var3 = null;
            public ?string $stringcol = null;

            public function tableName(): string
            {
                return 'null_values';
            }
        };

        $r1 = clone $multiSoftDeleteModel;
        $r1->insert();

        $r2 = clone $multiSoftDeleteModel;
        $r2->var1 = 100;
        $r2->insert();

        $r3 = clone $multiSoftDeleteModel;
        $r3->var1 = 100;
        $r3->var2 = 100;
        $r3->insert();

        $this->assertCount(1, $multiSoftDeleteModel->createQuery()->all());
        $this->assertCount(2, $multiSoftDeleteModel->createQuery()->onlyDeleted()->all());
        $this->assertCount(3, $multiSoftDeleteModel->createQuery()->withDeleted()->all());

        $noMatchingSoftDelete = new #[SoftDelete(100, 'non_existent')] class extends Order {
            use EventsTrait;
        };
        /** @var ActiveQuery $noMatchingQuery */
        $noMatchingQuery = $noMatchingSoftDelete->createQuery();
        $this->assertFalse($noMatchingQuery->hasFilter(SoftDelete::class));

        $multiPropFilterModel = new #[QueryFilter('bothHundred', 100, 'var1', 'var2')] class extends ActiveRecord {
            use EventsTrait;

            public ?int $id = null;
            public ?int $var1 = null;
            public ?int $var2 = null;
            public ?int $var3 = null;
            public ?string $stringcol = null;

            public function tableName(): string
            {
                return 'null_values';
            }
        };
        $this->assertCount(1, $multiPropFilterModel->createQuery()->all());
    }

    public function testDynamicMultiTenantAndNamedQueryFilters(): void
    {
        $this->reloadFixtureAfterTest();

        TenantContext::$customerId = 1;
        $tenant1Orders = TenantOrder::query()->all();
        $this->assertCount(1, $tenant1Orders);
        $this->assertSame(1, $tenant1Orders[0]->getId());
        $this->assertNull(TenantOrder::query()->findByPk(2));

        TenantContext::$customerId = 2;
        $tenant2Orders = TenantOrder::query()->orderBy('id')->all();
        $this->assertCount(2, $tenant2Orders);
        $this->assertSame([2, 3], [$tenant2Orders[0]->getId(), $tenant2Orders[1]->getId()]);

        TenantContext::$customerId = [1, 2];
        $this->assertCount(3, TenantOrder::query()->all());

        TenantContext::$customerId = 1;
        /** @var TenantOrder $order1 */
        $order1 = TenantOrder::query()->findByPk(1);
        $order1->delete();

        $this->assertCount(0, TenantOrder::query()->all());
        $this->assertCount(2, TenantOrder::query()->withoutFilter('tenant')->all());
        $this->assertCount(3, TenantOrder::query()->withoutFilters()->all());
        $this->assertCount(1, TenantOrder::query()->withoutFilters()->onlyDeleted()->all());

        $customReplaced = TenantOrder::query()
            ->withoutFilters()
            ->withFilter(
                'minTotal',
                static function (ActiveQueryInterface $q, string $alias): string {
                    $q->addParams([':min_total' => 40]);
                    return "[[$alias]].[[total]] >= :min_total";
                },
            );
        $this->assertTrue($customReplaced->hasFilter('minTotal'));
        $this->assertFalse($customReplaced->hasFilter('tenant'));
        $this->assertSame(['minTotal'], array_keys($customReplaced->getFilters()));
        $this->assertSame(2, $customReplaced->count());
        $this->assertCount(2, $customReplaced->all());

        /** @var list<CustomerWithSoftDeletedOrders> $joinedWithParamFilter */
        $joinedWithParamFilter = CustomerWithSoftDeletedOrders::query()
            ->innerJoinWith([
                'tenantOrders t' => static function (ActiveQuery $q): void {
                    $q->withoutFilters()->withFilter(
                        'highTotal',
                        static function (ActiveQueryInterface $child, string $alias): string {
                            $child->addParams([':high_total' => 35]);
                            return "[[$alias]].[[total]] >= :high_total";
                        },
                    );
                },
            ])
            ->orderBy('customer.id')
            ->all();
        $this->assertCount(2, $joinedWithParamFilter);
    }

    public function testQueryFilterAttributeVariantsAndAndFilterChaining(): void
    {
        $callableClassFilterModel = new #[QueryFilter('expensive', [self::class, 'filterExpensiveOrders'])] #[QueryFilter('stringNameNotInvokedAsFunction', 'user1', 'non_existent')] class extends Order {
            use EventsTrait;

            /**
             * @return array<mixed>
             */
            public static function filterExpensiveOrders(ActiveQueryInterface $query, string $alias): array
            {
                return ['>=', "$alias.total", 40];
            }
        };

        $filterAttr = new QueryFilter('sample', 1, 'status');
        $this->assertSame('sample', $filterAttr->getName());

        $stringLiteralCustomer = new #[QueryFilter('byGlobalFuncName', 'time', 'name')] class extends Customer {
            use EventsTrait;
        };
        $this->assertCount(0, $stringLiteralCustomer->createQuery()->all());

        /** @var ActiveQuery $query */
        $query = $callableClassFilterModel->createQuery();
        $this->assertFalse($query->hasFilter('stringNameNotInvokedAsFunction'));
        $query->andFilter('expensive', static fn(): ?array => null);
        $query->andFilter('emptyFirst', static fn(): ?array => null);
        $query->andFilter('emptyFirst', static fn(ActiveQueryInterface $q, string $alias): Equals => new Equals("$alias.customer_id", 2));

        $results = $query->all();
        $this->assertCount(1, $results);
        $this->assertSame(3, $results[0]->get('id'));
    }

    public function testCustomActiveQueryInterfaceFallbackInHandlers(): void
    {
        $orderModel = new Order();
        $recordedConditions = [];

        $mockQuery = $this->createMock(ActiveQueryInterface::class);
        $mockQuery->method('andWhere')->willReturnCallback(
            static function (mixed $condition) use (&$recordedConditions, $mockQuery): ActiveQueryInterface {
                $recordedConditions[] = $condition;
                return $mockQuery;
            },
        );

        (new SoftDelete(null, 'deleted_at', 'non_existent'))->getEventHandlers()[AfterCreateQuery::class](
            new AfterCreateQuery($orderModel, $mockQuery),
        );
        (new SoftDelete(null, 'non_existent'))->getEventHandlers()[AfterCreateQuery::class](
            new AfterCreateQuery($orderModel, $mockQuery),
        );
        (new QueryFilter('c', [1, 2], 'customer_id'))->getEventHandlers()[AfterCreateQuery::class](
            new AfterCreateQuery($orderModel, $mockQuery),
        );
        (new QueryFilter('cSingle', 2, 'customer_id'))->getEventHandlers()[AfterCreateQuery::class](
            new AfterCreateQuery($orderModel, $mockQuery),
        );
        (new QueryFilter('cb', static fn(ActiveQueryInterface $q, string $table): array => ['>', "$table.total", 0]))
            ->getEventHandlers()[AfterCreateQuery::class](new AfterCreateQuery($orderModel, $mockQuery));
        (new QueryFilter('cbEmpty', static fn(): array => []))
            ->getEventHandlers()[AfterCreateQuery::class](new AfterCreateQuery($orderModel, $mockQuery));

        $this->assertCount(4, $recordedConditions);
        $this->assertSame(['>', 'order.total', 0], $recordedConditions[3]);
    }

    public function testValidationExceptions(): void
    {
        try {
            Order::query()->onlyDeleted();
            $this->fail('Expected LogicException for onlyDeleted() without SoftDelete.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('has no soft-delete properties configured', $e->getMessage());
        }

        try {
            Order::query()->withoutDeleted();
            $this->fail('Expected LogicException for withoutDeleted() without SoftDelete.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('has no soft-delete properties configured', $e->getMessage());
        }

        try {
            Order::query()->withFilter('', static fn(): ?array => null);
            $this->fail('Expected InvalidArgumentException for empty filter name in withFilter().');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Filter name cannot be empty.', $e->getMessage());
        }

        try {
            Order::query()->andFilter('', static fn(): ?array => null);
            $this->fail('Expected InvalidArgumentException for empty filter name in andFilter().');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Filter name cannot be empty.', $e->getMessage());
        }

        try {
            new QueryFilter('');
            $this->fail('Expected InvalidArgumentException for empty filter name in QueryFilter.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Filter name cannot be empty.', $e->getMessage());
        }

        $invalidIntClassFilterModel = new #[QueryFilter('badInt', 123)] class extends ActiveRecord {
            use EventsTrait;

            public function tableName(): string
            {
                return 'order';
            }
        };

        try {
            $invalidIntClassFilterModel->createQuery();
            $this->fail('Expected InvalidArgumentException for non-callable class-level QueryFilter.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'Class-level #[QueryFilter] without property names requires a callable filter.',
                $e->getMessage(),
            );
        }

        $invalidFuncStringClassFilterModel = new #[QueryFilter('badFunc', 'time')] class extends ActiveRecord {
            use EventsTrait;

            public function tableName(): string
            {
                return 'order';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Class-level #[QueryFilter] without property names requires a callable filter.');
        $invalidFuncStringClassFilterModel->createQuery();
    }
}
