<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests;

use ArrayIterator;
use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use stdClass;
use Throwable;
use Yiisoft\ActiveRecord\Event\AfterInsert;
use Yiisoft\ActiveRecord\Event\BeforeInsert;
use Yiisoft\ActiveRecord\Event\BeforeSave;
use Yiisoft\ActiveRecord\Event\EventDispatcherProvider;
use Yiisoft\ActiveRecord\Internal\ArArrayHelper;
use Yiisoft\ActiveRecord\RelationSaver;
use Yiisoft\ActiveRecord\SyncResult;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\ConstraintTargetModel;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\CustomerSyncModel;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Dossier;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Employee;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Item;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\NullablePromotion;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Order;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\OrderItemWithEvents;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\OrderSyncModel;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\OrderWithNullFK;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Profile;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Promotion;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\User;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\UserProfile;
use Yiisoft\Db\Exception\InvalidCallException;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Schema\Column\ColumnBuilder;
use Yiisoft\Test\Support\EventDispatcher\SimpleEventDispatcher;

use function array_keys;
use function array_map;
use function intval;

abstract class RelationSaverTest extends TestCase
{
    protected function tearDown(): void
    {
        EventDispatcherProvider::reset();
        parent::tearDown();
    }

    public function testSyncResultHasChanges(): void
    {
        $empty = new SyncResult();
        $this->assertFalse($empty->hasChanges());
        $this->assertSame([], $empty->attached);
        $this->assertSame([], $empty->detached);
        $this->assertSame([], $empty->updated);

        $this->assertTrue((new SyncResult(attached: [1]))->hasChanges());
        $this->assertTrue((new SyncResult(detached: [2]))->hasChanges());
        $this->assertTrue((new SyncResult(updated: [3]))->hasChanges());
    }

    public function testSyncViaTableWithPivotColumnsAndDiff(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(1);
        $this->assertCount(2, $order->relation('itemsViaTable'));

        // Pass '2' as string value inside explicit key map to verify canonical int/string matching against DB int 2.
        $result = $order->sync('itemsViaTable', [
            ['id' => '2', 'quantity' => 2, 'subtotal' => 40.0],
            3 => ['quantity' => 4, 'subtotal' => 60.0],
            4 => ['quantity' => 1, 'subtotal' => 10.0],
        ]);

        $this->assertSame([3, 4], $result->attached);
        $this->assertSame([1], $result->detached);
        $this->assertSame([], $result->updated);
        $this->assertFalse($order->isRelationPopulated('itemsViaTable'));

        $itemIds = ArArrayHelper::getColumn($order->relation('itemsViaTable'), 'id');
        $this->assertSame([2, 3, 4], $itemIds);

        // Update only item 2's quantity while leaving items 3 and 4 unchanged.
        $result2 = $order->sync('itemsViaTable', [
            2 => ['quantity' => 5, 'subtotal' => 40.0],
            3 => ['quantity' => 4, 'subtotal' => 60.0],
            4 => ['quantity' => 1, 'subtotal' => 10.0],
        ]);

        $this->assertSame([], $result2->attached);
        $this->assertSame([], $result2->detached);
        $this->assertSame([2], $result2->updated);

        $qty2 = (new Query(self::db()))
            ->select('quantity')
            ->from('order_item')
            ->where(['order_id' => 1, 'item_id' => 2])
            ->scalar();
        $this->assertEquals(5, $qty2);
    }

    public function testSyncViaTableBatchInsertWithoutExtraColumnsAndFloatKey(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(1);
        $item2 = Item::query()->findByPk(2);
        $this->assertInstanceOf(Item::class, $item2);

        // Explicit key arrays with extra pivot columns
        $result = $order->sync('itemsWithNullFK', new ArrayIterator([
            ['id' => 3, 'quantity' => 2, 'subtotal' => 16.0],
            ['id' => 4, 'subtotal' => 25.0, 'quantity' => 1],
        ]));

        $this->assertSame([3, 4], $result->attached);
        $this->assertEqualsCanonicalizing([1, 2], $result->detached);
        $this->assertSame([], $result->updated);

        // Sync using ActiveRecord instance without detaching
        $result2 = $order->sync('itemsViaTable', [$item2], detach: false);
        $this->assertSame([], $result2->attached);
        $this->assertSame([], $result2->detached);

        // Float target key check via isScalarKey using existing Customer #2 -> T_constraints_3 -> T_constraints_2:
        /** @var CustomerSyncModel $owner */
        $owner = CustomerSyncModel::query()->findByPk(2);

        $t1 = new ConstraintTargetModel();
        $t1->C_id_1 = 3;
        $t1->C_id_2 = 30;
        $t1->C_index_2_1 = 30;
        $t1->insert();

        $t2 = new ConstraintTargetModel();
        $t2->C_id_1 = 4;
        $t2->C_id_2 = 40;
        $t2->C_index_2_1 = 40;
        $t2->insert();

        $batchRes = $owner->sync('targets', [
            ['C_id_1' => 3, 'C_id_2' => 30],
            ['C_id_1' => 4.0, 'C_id_2' => 40],
        ]);
        $this->assertCount(2, $batchRes->attached);
        $this->assertCount(2, $owner->relation('targets'));
    }

    public function testSyncViaTableWithoutDetachAndWithoutDelete(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(1);

        $result = $order->sync(
            'itemsWithNullFK',
            [
                2 => ['quantity' => 9, 'subtotal' => 90.0],
                3 => ['quantity' => 1, 'subtotal' => 8.0],
            ],
            detach: false,
        );

        $this->assertSame([3], $result->attached);
        $this->assertSame([], $result->detached);
        $this->assertSame([2], $result->updated);

        $count = (new Query(self::db()))
            ->from('order_item_with_null_fk')
            ->where(['order_id' => 1])
            ->count();
        $this->assertSame(3, $count);

        // Detach with delete: false -> sets order_id and item_id to NULL on 1 and 2
        $result2 = $order->sync(
            'itemsWithNullFK',
            [3 => ['quantity' => 1, 'subtotal' => 8.0]],
            detach: true,
            delete: false,
        );

        $this->assertSame([], $result2->attached);
        $this->assertEqualsCanonicalizing([1, 2], $result2->detached);

        $nullRows = (new Query(self::db()))
            ->from('order_item_with_null_fk')
            ->where(['order_id' => null, 'item_id' => null])
            ->count();
        $this->assertSame(2, $nullRows);

        // Insert a row where order_id = 1 and item_id = NULL to ensure null target keys are skipped
        self::db()->createCommand()->insert('order_item_with_null_fk', [
            'order_id' => 1,
            'item_id' => null,
            'quantity' => 1,
            'subtotal' => 5.0,
        ])->execute();

        $result3 = $order->sync('itemsWithNullFK', [3 => ['quantity' => 1, 'subtotal' => 8.0]]);
        $this->assertFalse($result3->hasChanges());
    }

    public function testSyncViaJunctionModelDispatchesEventsUpdatesDbAndResetsViaRelation(): void
    {
        $this->reloadFixtureAfterTest();

        $beforeInsertCount = 0;
        $afterInsertCount = 0;
        $dispatcher = new SimpleEventDispatcher(
            static function (object $event) use (&$beforeInsertCount, &$afterInsertCount): void {
                if ($event instanceof BeforeInsert && $event->model instanceof OrderItemWithEvents) {
                    $beforeInsertCount++;
                }
                if ($event instanceof AfterInsert && $event->model instanceof OrderItemWithEvents) {
                    $afterInsertCount++;
                }
            },
        );
        EventDispatcherProvider::set(OrderItemWithEvents::class, $dispatcher);

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(1);
        $order->relation('orderItemsWithEvents');
        $order->relation('itemsViaEvents');
        $this->assertTrue($order->isRelationPopulated('orderItemsWithEvents'));
        $this->assertTrue($order->isRelationPopulated('itemsViaEvents'));

        $result = $order->sync('itemsViaEvents', [
            2 => ['quantity' => 10, 'subtotal' => 200.0],
            3 => ['quantity' => 2, 'subtotal' => 16.0],
        ]);

        $this->assertSame([3], $result->attached);
        $this->assertSame([1], $result->detached);
        $this->assertSame([2], $result->updated);
        $this->assertSame(1, $beforeInsertCount);
        $this->assertSame(1, $afterInsertCount);
        $this->assertFalse($order->isRelationPopulated('orderItemsWithEvents'));
        $this->assertFalse($order->isRelationPopulated('itemsViaEvents'));

        // Verify updated pivot value was actually persisted in DB by viaModel->updateAll()
        $qty2 = (new Query(self::db()))
            ->select('quantity')
            ->from('order_item')
            ->where(['order_id' => 1, 'item_id' => 2])
            ->scalar();
        $this->assertEquals(10, $qty2);

        $itemIds = ArArrayHelper::getColumn($order->relation('itemsViaEvents'), 'id');
        $this->assertSame([2, 3], $itemIds);
    }

    public function testSyncViaModelWithoutDeleteAndRespectsViaWhereAndOn(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order2 */
        $order2 = OrderSyncModel::query()->findByPk(2);

        $result = $order2->sync('expensiveItemsUsingViaWithCallable', [
            4 => ['quantity' => 1, 'subtotal' => 10.0],
        ]);

        $this->assertSame([], $result->attached);
        $this->assertSame([5], $result->detached);

        $remainingIds = (new Query(self::db()))
            ->select('item_id')
            ->from('order_item')
            ->where(['order_id' => 2])
            ->column();
        $this->assertEqualsCanonicalizing([3, 4], array_map(intval(...), $remainingIds));

        /** @var OrderSyncModel $order1 */
        $order1 = OrderSyncModel::query()->findByPk(1);
        $resultOn = $order1->sync('itemsWithOnCondition', [], detach: true, delete: false);
        $this->assertSame([2], $resultOn->detached);

        $stillLinked = (new Query(self::db()))
            ->select('item_id')
            ->from('order_item_with_null_fk')
            ->where(['order_id' => 1])
            ->column();
        $this->assertSame([1], array_map(intval(...), $stillLinked));
    }

    public function testSyncCompositeViaTable(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CustomerSyncModel $owner */
        $owner = CustomerSyncModel::query()->findByPk(1);

        $t1 = new ConstraintTargetModel();
        $t1->C_id_1 = 1;
        $t1->C_id_2 = 10;
        $t1->C_index_2_1 = 10;
        $t1->insert();

        $t2 = new ConstraintTargetModel();
        $t2->C_id_1 = 1;
        $t2->C_id_2 = 20;
        $t2->C_index_2_1 = 20;
        $t2->insert();

        $t3 = new ConstraintTargetModel();
        $t3->C_id_1 = 2;
        $t3->C_id_2 = 30;
        $t3->C_index_2_1 = 30;
        $t3->insert();

        $res1 = $owner->sync('targets', [
            $t1,
            ['C_id_1' => 1, 'C_id_2' => 20],
            ['C_id_1' => 2, 'C_id_2' => 30],
        ]);

        $this->assertSame(
            [
                ['C_id_1' => 1, 'C_id_2' => 10],
                ['C_id_1' => 1, 'C_id_2' => 20],
                ['C_id_1' => 2, 'C_id_2' => 30],
            ],
            $res1->attached,
        );

        $res2 = $owner->sync('targets', [
            ['C_id_1' => 1, 'C_id_2' => 10],
            ['C_id_1' => 1, 'C_id_2' => 20],
        ]);
        $this->assertSame([['C_id_1' => 2, 'C_id_2' => 30]], $res2->detached);

        $res3 = $owner->sync('targets', []);
        $this->assertCount(2, $res3->detached);
        $this->assertCount(0, $owner->relation('targets'));
    }

    public function testSyncArrayPropertyRelationPersistsAndResetsRelation(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var Promotion $promotion */
        $promotion = Promotion::query()->findByPk(1);
        $promotion->relation('itemsViaJson');
        $this->assertTrue($promotion->isRelationPopulated('itemsViaJson'));

        $item3 = Item::query()->findByPk(3);
        $this->assertInstanceOf(Item::class, $item3);

        // Detach 1, keep 2, attach 3
        $res1 = RelationSaver::sync($promotion, 'itemsViaJson', [2, $item3]);
        $this->assertSame([3], $res1->attached);
        $this->assertSame([1], $res1->detached);
        $this->assertFalse($promotion->isRelationPopulated('itemsViaJson'));

        /** @var Promotion $reloaded1 */
        $reloaded1 = Promotion::query()->findByPk(1);
        $this->assertSame([2, 3], $reloaded1->json_item_ids);

        // Only attach (no detach)
        $res2 = RelationSaver::sync($promotion, 'itemsViaJson', [4], detach: false);
        $this->assertSame([4], $res2->attached);
        $this->assertSame([], $res2->detached);
        /** @var Promotion $reloaded2 */
        $reloaded2 = Promotion::query()->findByPk(1);
        $this->assertSame([2, 3, 4], $reloaded2->json_item_ids);

        // Only detach (no attach) -> verifies ($attached !== [] || $detached !== []) saves when attached is empty
        $resDetachOnly = RelationSaver::sync($promotion, 'itemsViaJson', [2, 3]);
        $this->assertSame([], $resDetachOnly->attached);
        $this->assertSame([4], $resDetachOnly->detached);
        /** @var Promotion $reloaded3 */
        $reloaded3 = Promotion::query()->findByPk(1);
        $this->assertSame([2, 3], $reloaded3->json_item_ids);

        // Identical list -> no changes, does not save dirty property, and still resets populated relation
        $promotion->title = 'Unsaved in-memory title';
        $promotion->populateRelation('itemsViaJson', []);
        $resNoop = RelationSaver::sync($promotion, 'itemsViaJson', [2, 3]);
        $this->assertFalse($resNoop->hasChanges());
        $this->assertFalse($promotion->isRelationPopulated('itemsViaJson'));
        /** @var Promotion $reloaded4 */
        $reloaded4 = Promotion::query()->findByPk(1);
        $this->assertSame('Discounted items', $reloaded4->title);
    }

    public function testSyncDirectHasManyModelsKeysAndDefaults(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CustomerSyncModel $customer2 */
        $customer2 = CustomerSyncModel::query()->findByPk(2);
        $customer2->relation('ordersWithNullFK');
        $this->assertTrue($customer2->isRelationPopulated('ordersWithNullFK'));

        $order2 = OrderWithNullFK::query()->findByPk(2);
        $order1 = OrderWithNullFK::query()->findByPk(1);
        $this->assertInstanceOf(OrderWithNullFK::class, $order2);
        $this->assertInstanceOf(OrderWithNullFK::class, $order1);

        $order2->set('total', 55.0);

        $newOrder = new OrderWithNullFK();
        $newOrder->set('created_at', 1700000000);
        $newOrder->set('total', 99.0);

        // Put $newOrder FIRST so `continue` vs `break` in loop is exercised, plus duplicate $order1 and $order2
        $result = $customer2->sync(
            'ordersWithNullFK',
            [$newOrder, $order2, $order2, $order1, $order1],
            detach: true,
            delete: false,
        );

        $this->assertFalse($customer2->isRelationPopulated('ordersWithNullFK'));
        $this->assertSame([1, $newOrder->getId()], $result->attached);
        $this->assertSame([3], $result->detached);
        $this->assertSame([2], $result->updated);

        // Verify DB persisted both $order2->update() and $order1 reassignment
        $dbOrder2 = OrderWithNullFK::query()->findByPk(2);
        $this->assertInstanceOf(OrderWithNullFK::class, $dbOrder2);
        $this->assertEquals(55.0, $dbOrder2->getTotal());

        $dbOrder1 = OrderWithNullFK::query()->findByPk(1);
        $this->assertInstanceOf(OrderWithNullFK::class, $dbOrder1);
        $this->assertSame(2, $dbOrder1->getCustomerId());

        $unlinkedOrder3 = OrderWithNullFK::query()->findByPk(3);
        $this->assertInstanceOf(OrderWithNullFK::class, $unlinkedOrder3);
        $this->assertNull($unlinkedOrder3->getCustomerId());

        // Put duplicate PK [2, 2] BEFORE 3 so `continue` vs `break` is exercised
        $resultByPk = RelationSaver::sync($customer2, 'ordersWithNullFK', [2, 2, 3]);
        $this->assertSame([3], $resultByPk->attached);
        $this->assertEqualsCanonicalizing([1, $newOrder->getId()], $resultByPk->detached);
        $this->assertNull(OrderWithNullFK::query()->findByPk(1));

        // Verify DB persisted FK on PK-attached #3
        $reattached3 = OrderWithNullFK::query()->findByPk(3);
        $this->assertInstanceOf(OrderWithNullFK::class, $reattached3);
        $this->assertSame(2, $reattached3->getCustomerId());
    }

    public function testSyncDirectHasManyCompositePrimaryKeys(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order1 */
        $order1 = OrderSyncModel::query()->findByPk(1);
        $result = $order1->sync('orderItems', [
            ['order_id' => 1, 'item_id' => 2],
        ]);

        $this->assertSame([], $result->attached);
        $this->assertSame([['order_id' => 1, 'item_id' => 1]], $result->detached);
        $this->assertCount(1, $order1->relation('orderItems'));
    }

    public function testSaveWithNewParentBelongsToHasManyViaTableAndDefaultArgs(): void
    {
        $this->reloadFixtureAfterTest();

        // Test saveWith() and RelationSaver::save() with default empty $relations = []
        $standaloneProfile = new Profile();
        $standaloneProfile->set('description', 'standalone');
        $this->assertSame([], RelationSaver::save($standaloneProfile));
        $this->assertFalse($standaloneProfile->isNew());

        $standaloneCustomer = new CustomerSyncModel();
        $standaloneCustomer->setEmail('standalone@example.com');
        $this->assertSame([], $standaloneCustomer->saveWith());
        $this->assertFalse($standaloneCustomer->isNew());

        $profile = new Profile();
        $profile->set('description', 'brand new profile');

        $customer = new CustomerSyncModel();
        $customer->setEmail('newcustomer@example.com');
        $customer->setName('New Customer');

        $childOrder = new OrderWithNullFK();
        $childOrder->set('created_at', 1700000001);
        $childOrder->set('total', 75.0);

        $results = $customer->saveWith([
            'ordersWithNullFK' => [$childOrder],
            'profile' => $profile,
        ]);

        $this->assertSame(['ordersWithNullFK', 'profile'], array_keys($results));
        $this->assertFalse($profile->isNew());
        $this->assertFalse($customer->isNew());
        $this->assertFalse($childOrder->isNew());
        $this->assertSame($profile->getId(), $customer->getProfileId());
        $this->assertSame($customer->getId(), $childOrder->getCustomerId());
        $this->assertSame([$profile->getId()], $results['profile']->attached);
        $this->assertSame([$childOrder->getId()], $results['ordersWithNullFK']->attached);
        $this->assertSame($profile, $customer->relation('profile'));

        $newOrder = new OrderSyncModel();
        $newOrder->setCreatedAt(1700000002);
        $newOrder->setUpdatedAt(1700000002);
        $newOrder->setTotal(120.0);
        $newOrder->populateRelation('customer', $customer);

        $orderResults = $newOrder->saveWith([
            'customer',
            'itemsViaTable' => [
                1 => ['quantity' => 2, 'subtotal' => 60.0],
                3 => ['quantity' => 1, 'subtotal' => 60.0],
            ],
        ]);

        $this->assertFalse($newOrder->isNew());
        $this->assertSame($customer->getId(), $newOrder->getCustomerId());
        $this->assertSame([$customer->getId()], $orderResults['customer']->attached);
        $this->assertSame([1, 3], $orderResults['itemsViaTable']->attached);
    }

    public function testSaveWithBelongsToEventsNullFkReplaceAndDetachFlag(): void
    {
        $this->reloadFixtureAfterTest();

        // Existing customer #2 starts with profile_id = NULL -> readExistingOwnerForeignKey returns null!
        /** @var CustomerSyncModel $customer2 */
        $customer2 = CustomerSyncModel::query()->findByPk(2);
        $profile1 = Profile::query()->findByPk(1);
        $profile2 = Profile::query()->findByPk(2);
        $this->assertInstanceOf(Profile::class, $profile1);
        $this->assertInstanceOf(Profile::class, $profile2);

        $resAttachFromNull = $customer2->saveWith(['profile' => $profile1]);
        $this->assertSame([1], $resAttachFromNull['profile']->attached);
        $this->assertSame([], $resAttachFromNull['profile']->detached);

        // Verify unchanged belongsTo model does NOT invoke save() (using Order which has EventsTrait)
        $orderSaveCalls = 0;
        EventDispatcherProvider::set(
            Order::class,
            new SimpleEventDispatcher(static function (object $event) use (&$orderSaveCalls): void {
                if ($event instanceof BeforeSave) {
                    $orderSaveCalls++;
                }
            }),
        );
        /** @var Order $existingOrder1 */
        $existingOrder1 = Order::query()->findByPk(1);
        $resBelongsAttach = $customer2->saveWith(['belongsToOrder' => $existingOrder1]);
        $this->assertSame(0, $orderSaveCalls);
        $this->assertSame([], $resBelongsAttach['belongsToOrder']->updated);

        // Save again unchanged when already linked -> updated must be []
        $resBelongsUnchanged = $customer2->saveWith(['belongsToOrder' => $existingOrder1]);
        $this->assertSame(0, $orderSaveCalls);
        $this->assertSame([], $resBelongsUnchanged['belongsToOrder']->updated);

        $existingOrder1->setTotal(123.0);
        $resBelongsChanged = $customer2->saveWith(['belongsToOrder' => $existingOrder1]);
        $this->assertSame(1, $orderSaveCalls);
        $this->assertSame([1], $resBelongsChanged['belongsToOrder']->updated);

        // Replace belongsTo with detach: false -> attached: [2], detached: []
        /** @var CustomerSyncModel $customer1 */
        $customer1 = CustomerSyncModel::query()->findByPk(1);
        $resReplaceNoDetach = $customer1->saveWith(['profile' => $profile2], detach: false);
        $this->assertSame([2], $resReplaceNoDetach['profile']->attached);
        $this->assertSame([], $resReplaceNoDetach['profile']->detached);

        // Replace belongsTo with detach: true -> attached: [1], detached: [2]
        $resReplaceDetach = $customer1->saveWith(['profile' => $profile1], detach: true);
        $this->assertSame([1], $resReplaceDetach['profile']->attached);
        $this->assertSame([2], $resReplaceDetach['profile']->detached);

        // Passing null with detach: false leaves FK untouched
        $resKeep = $customer1->saveWith(['profile' => null], detach: false);
        $this->assertFalse($resKeep['profile']->hasChanges());
        $this->assertSame(1, $customer1->getProfileId());

        // Passing null with default detach=true clears FK and populates relation with null
        $customer1->populateRelation('profile', $profile1);
        $resClear = $customer1->saveWith(['profile' => null]);
        $this->assertSame([1], $resClear['profile']->detached);
        $this->assertNull($customer1->getProfileId());
        $this->assertTrue($customer1->isRelationPopulated('profile'));
        $this->assertNull($customer1->relation('profile'));
    }

    public function testSaveWithDependentHasOneEventsDetachFlagsAndSharedPrimaryKey(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CustomerSyncModel $customer1 */
        $customer1 = CustomerSyncModel::query()->findByPk(1);

        // Verify unchanged dependent hasOne does NOT call save() on child (using Order with EventsTrait)
        $orderSaveCalls = 0;
        EventDispatcherProvider::set(
            Order::class,
            new SimpleEventDispatcher(static function (object $event) use (&$orderSaveCalls): void {
                if ($event instanceof BeforeSave) {
                    $orderSaveCalls++;
                }
            }),
        );
        /** @var Order $order1ForEvents */
        $order1ForEvents = Order::query()->findByPk(1);
        $resUnchanged = $customer1->saveWith(['singleOrder' => $order1ForEvents]);
        $this->assertSame(0, $orderSaveCalls);
        $this->assertFalse($resUnchanged['singleOrder']->hasChanges());
        $this->assertSame($order1ForEvents, $customer1->relation('singleOrder'));

        $order1ForEvents->setTotal(155.0);
        $resChanged = $customer1->saveWith(['singleOrder' => $order1ForEvents]);
        $this->assertSame(1, $orderSaveCalls);
        $this->assertSame([1], $resChanged['singleOrder']->updated);
        EventDispatcherProvider::reset();

        // Dependent hasOne with nullable FK:
        $nullFkOrder1 = OrderWithNullFK::query()->findByPk(1);
        $this->assertInstanceOf(OrderWithNullFK::class, $nullFkOrder1);

        // target = null with detach: false does NOT detach existing child, still sets populated relation to null
        $customer1->populateRelation('singleOrderWithNullFK', $nullFkOrder1);
        $resNullNoDetach = $customer1->saveWith(['singleOrderWithNullFK' => null], detach: false);
        $this->assertSame([], $resNullNoDetach['singleOrderWithNullFK']->detached);
        $this->assertTrue($customer1->isRelationPopulated('singleOrderWithNullFK'));
        $this->assertNull($customer1->relation('singleOrderWithNullFK'));
        $this->assertNotNull(OrderWithNullFK::query()->findByPk(1));

        // Replace with new child when detach: false -> keeps old child #1 linked AND attaches new child!
        $extraChild = new OrderWithNullFK();
        $extraChild->set('created_at', 1700000009);
        $extraChild->set('total', 50.0);
        $resNoDetachReplace = $customer1->saveWith(['singleOrderWithNullFK' => $extraChild], detach: false);
        $this->assertSame([$extraChild->getId()], $resNoDetachReplace['singleOrderWithNullFK']->attached);
        $this->assertSame([], $resNoDetachReplace['singleOrderWithNullFK']->detached);
        $this->assertSame($extraChild, $customer1->relation('singleOrderWithNullFK'));
        // Clean up $extraChild
        $extraChild->delete();

        // Replace with new child when detach: true, delete: false -> unlinks #1 (customer_id = null)
        $replacement = new OrderWithNullFK();
        $replacement->set('created_at', 1700000010);
        $replacement->set('total', 200.0);
        $resReplace = $customer1->saveWith(['singleOrderWithNullFK' => $replacement], detach: true, delete: false);
        $this->assertSame([$replacement->getId()], $resReplace['singleOrderWithNullFK']->attached);
        $this->assertSame([1], $resReplace['singleOrderWithNullFK']->detached);
        $reloaded1 = OrderWithNullFK::query()->findByPk(1);
        $this->assertInstanceOf(OrderWithNullFK::class, $reloaded1);
        $this->assertNull($reloaded1->getCustomerId());

        // Set null using default arguments ($detach = true, $delete = true) on trait saveWith() -> deletes $replacement!
        $replacementId = $replacement->getId();
        $resDelete = $customer1->saveWith(['singleOrderWithNullFK' => null]);
        $this->assertSame([$replacementId], $resDelete['singleOrderWithNullFK']->detached);
        $this->assertNull(OrderWithNullFK::query()->findByPk($replacementId));

        // Also call RelationSaver::save() directly with default $detach=true, $delete=true when detaching child
        $toDeleteViaStatic = new OrderWithNullFK();
        $toDeleteViaStatic->set('created_at', 1700000011);
        $toDeleteViaStatic->set('total', 10.0);
        RelationSaver::save($customer1, ['singleOrderWithNullFK' => $toDeleteViaStatic]);
        $toDeleteId = $toDeleteViaStatic->getId();
        RelationSaver::save($customer1, ['singleOrderWithNullFK' => null]);
        $this->assertNull(OrderWithNullFK::query()->findByPk($toDeleteId));

        // Shared primary key 1:1 in all 3 cases:
        // Case A: new User + new UserProfile -> User saves first, UserProfile gets User's id
        $user = new User();
        $user->setId(50);
        $user->setUsername('shared_pk_user');

        $userProfile = new UserProfile();
        $userProfile->setBio('Shared bio');

        $sharedRes = RelationSaver::save($user, ['profile' => $userProfile]);
        $this->assertSame(50, $userProfile->getId());
        $this->assertSame([50], $sharedRes['profile']->attached);

        // Case B: existing User (#50) + existing modified UserProfile (#50) -> dependentHasOne updates UserProfile!
        $user->setUsername('shared_pk_user_updated');
        $userProfile->setBio('Updated shared bio');
        $sharedResUpdate = RelationSaver::save($user, ['profile' => $userProfile]);
        $this->assertSame([50], $sharedResUpdate['profile']->updated);

        // Case C: new UserProfile + existing User (#2) -> belongsTo copies User #2's id before inserting UserProfile
        $existingUser2 = User::query()->findByPk(2);
        $this->assertInstanceOf(User::class, $existingUser2);

        $profileFor2 = new UserProfile();
        $profileFor2->setBio('Bio for user 2');

        $sharedRes2 = RelationSaver::save($profileFor2, ['user' => $existingUser2]);
        $this->assertSame(2, $profileFor2->getId());
        $this->assertSame([2], $sharedRes2['user']->attached);

        // Case D: existing User (#1, no profile yet) + existing UserProfile (#2) -> dependentHasOne sets profile id = 1
        $existingUser1 = User::query()->findByPk(1);
        $this->assertInstanceOf(User::class, $existingUser1);
        $sharedResMove = RelationSaver::save($existingUser1, ['profile' => $profileFor2]);
        $this->assertSame(1, $existingUser1->getId());
        $this->assertSame(1, $profileFor2->getId());
        $this->assertSame([1], $sharedResMove['profile']->attached);

        // Composite dependent hasOne (Employee -> Dossier) and composite belongsTo (Dossier -> Employee with partial null oldValue)
        /** @var Employee $employee1 */
        $employee1 = Employee::query()->findByPk([1, 1]);
        /** @var Dossier $existingDossier3 */
        $existingDossier3 = Dossier::query()->where(['id' => 3])->one();
        $empRes = RelationSaver::save($employee1, ['dossier' => $existingDossier3]);
        $this->assertSame(1, $existingDossier3->getDepartmentId());
        $this->assertSame(1, $existingDossier3->getEmployeeId());
        // The primary key of `dossier` is composite on Oracle, so the keys are not compared directly.
        $this->assertCount(1, $empRes['dossier']->attached);
        $this->assertCount(1, $empRes['dossier']->detached);
        $this->assertSame(0, Dossier::query()->where(['id' => 1])->count());

        // Existing Dossier #2 with partial null oldValue on employee_id -> readExistingOwnerForeignKey returns null
        /** @var Dossier $partialDossier */
        $partialDossier = Dossier::query()->where(['id' => 2])->one();
        $partialDossier->assignOldValues(['id' => 2, 'department_id' => 2, 'employee_id' => null, 'summary' => 'old']);
        /** @var Employee $employee22 */
        $employee22 = Employee::query()->findByPk([2, 2]);
        $partialRes = RelationSaver::save($partialDossier, ['employee' => $employee22]);
        $this->assertSame([['department_id' => 2, 'id' => 2]], $partialRes['employee']->attached);
        $this->assertSame([], $partialRes['employee']->detached);
    }

    public function testSaveWithRollsBackParentWhenRelationFails(): void
    {
        $this->reloadFixtureAfterTest();

        $customer = new CustomerSyncModel();
        $customer->setEmail('rollback@example.com');
        $customer->setName('Should Roll Back');

        $unsavedItem = new Item();
        $unsavedItem->set('name', 'Unsaved');

        $order = new OrderSyncModel();
        $order->setCustomerId(1);
        $order->setCreatedAt(1700000020);
        $order->setUpdatedAt(1700000020);
        $order->setTotal(50.0);

        try {
            $order->saveWith([
                'customer' => $customer,
                'itemsViaTable' => [$unsavedItem],
            ]);
            $this->fail('Expected InvalidCallException was not thrown.');
        } catch (Throwable $e) {
            $this->assertInstanceOf(InvalidCallException::class, $e);
            $this->assertSame(
                'Unable to sync relation "itemsViaTable": related models cannot be newly created.',
                $e->getMessage(),
            );
        }

        $this->assertSame(
            0,
            CustomerSyncModel::query()->where(['email' => 'rollback@example.com'])->count(),
        );
    }

    public function testSaveWithCanBeRepeatedAfterRollback(): void
    {
        $this->reloadFixtureAfterTest();

        $customer = new CustomerSyncModel();
        $customer->setEmail('retry@example.com');

        $order = new OrderSyncModel();
        $order->setCreatedAt(1700000020);
        $order->setUpdatedAt(1700000020);
        $order->setTotal(50.0);

        try {
            $order->saveWith(['customer' => $customer, 'itemsViaTable' => [new Item()]]);
            $this->fail('Expected InvalidCallException was not thrown.');
        } catch (InvalidCallException) {
        }

        $this->assertTrue($customer->isNew());
        $this->assertTrue($order->isNew());
        $this->assertNull($customer->get('id'));
        $this->assertNull($order->get('id'));
        $this->assertFalse($order->isRelationPopulated('customer'));
        $this->assertSame('retry@example.com', $customer->getEmail());

        $results = $order->saveWith([
            'customer' => $customer,
            'itemsViaTable' => [1 => ['quantity' => 1, 'subtotal' => 50.0]],
        ]);

        $this->assertSame([$customer->getId()], $results['customer']->attached);
        $this->assertSame([1], $results['itemsViaTable']->attached);
        $this->assertSame(1, CustomerSyncModel::query()->where(['email' => 'retry@example.com'])->count());

        $savedOrder = OrderSyncModel::query()->findByPk($order->getId());
        $this->assertInstanceOf(OrderSyncModel::class, $savedOrder);
        $this->assertSame($customer->getId(), $savedOrder->getCustomerId());
        $this->assertCount(1, $savedOrder->relation('itemsViaTable'));
    }

    public function testSyncRestoresTargetsAfterRollback(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CustomerSyncModel $customer */
        $customer = CustomerSyncModel::query()->findByPk(2);
        /** @var OrderWithNullFK $order */
        $order = OrderWithNullFK::query()->findByPk(1);
        $order->set('total', 77.0);

        try {
            $customer->sync('ordersWithNullFK', new ArrayIterator([$order, 999]));
            $this->fail('Expected InvalidCallException was not thrown.');
        } catch (InvalidCallException) {
        }

        $this->assertSame(1, $order->getCustomerId());
        $this->assertSame(['total' => 77.0], $order->newValues());
        $this->assertSame(
            2,
            OrderWithNullFK::query()->where(['customer_id' => 2])->count(),
        );
    }

    public function testSaveWithByNameKeepsNotPopulatedRecords(): void
    {
        $this->reloadFixtureAfterTest();

        $load = static fn(): CustomerSyncModel => CustomerSyncModel::query()
            ->with(['ordersWithNullFK' => static fn($query) => $query->andWhere(['id' => 2])])
            ->findByPk(2);

        $result = $load()->saveWith(['ordersWithNullFK']);
        $this->assertFalse($result['ordersWithNullFK']->hasChanges());
        $this->assertNotNull(OrderWithNullFK::query()->findByPk(3));

        $result = $load()->saveWith(['ordersWithNullFK'], detach: true);
        $this->assertSame([3], $result['ordersWithNullFK']->detached);
        $this->assertNull(OrderWithNullFK::query()->findByPk(3));
    }

    public function testSaveWithByNameSingularRelations(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CustomerSyncModel $customer */
        $customer = CustomerSyncModel::query()->findByPk(1);

        $newOrder = new OrderWithNullFK();
        $newOrder->set('created_at', 1700000000);
        $newOrder->set('total', 10.0);
        $customer->populateRelation('singleOrderWithNullFK', $newOrder);
        $result = $customer->saveWith(['singleOrderWithNullFK']);
        $this->assertSame([$newOrder->getId()], $result['singleOrderWithNullFK']->attached);
        $this->assertSame([1], $result['singleOrderWithNullFK']->detached);
        $this->assertNull(OrderWithNullFK::query()->findByPk(1));

        $customer->populateRelation('singleOrderWithNullFK', null);
        $result = $customer->saveWith(['singleOrderWithNullFK']);
        $this->assertFalse($result['singleOrderWithNullFK']->hasChanges());
        $this->assertNotNull(OrderWithNullFK::query()->findByPk($newOrder->getId()));

        $customer->populateRelation('singleOrderWithNullFK', null);
        $result = $customer->saveWith(['singleOrderWithNullFK'], detach: true);
        $this->assertSame([$newOrder->getId()], $result['singleOrderWithNullFK']->detached);
    }

    public function testSyncViaTableWithScalarKeys(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(1);

        $this->assertFalse($order->sync('itemsViaTable', [1, '2'])->hasChanges());

        $result = $order->sync('itemsViaTable', [2]);
        $this->assertSame([1], $result->detached);
        $this->assertSame([], $result->attached);
    }

    public function testSyncViaTableWithBoundParams(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(2);

        $result = $order->sync('itemsViaTableWithParams', [
            4 => ['quantity' => 3, 'subtotal' => 10.0],
        ]);

        $this->assertSame([], $result->attached);
        $this->assertSame([5], $result->detached);
        $this->assertSame([4], $result->updated);

        // Item 3 with subtotal 8 is out of the relation condition and must stay linked.
        $itemIds = (new Query(self::db()))->select('item_id')->from('order_item')->where(['order_id' => 2])->column();
        $this->assertEqualsCanonicalizing([3, 4], array_map(intval(...), $itemIds));
    }

    public function testSyncViaTableDoesNotUpdateSameDateTime(): void
    {
        $this->reloadFixtureAfterTest();

        $db = self::db();
        $db->createCommand()->createTable('order_item_dated', [
            'order_id' => ColumnBuilder::integer(),
            'item_id' => ColumnBuilder::integer(),
            'added_at' => ColumnBuilder::datetime(),
            'added_on' => ColumnBuilder::date(),
        ])->execute();

        try {
            /** @var OrderSyncModel $order */
            $order = OrderSyncModel::query()->findByPk(1);
            $sync = static fn(string $date): SyncResult => $order->sync(
                'itemsViaDatedTable',
                [1 => ['added_at' => new DateTimeImmutable($date)]],
            );

            $this->assertSame([1], $sync('2026-01-01 10:00:00')->attached);
            $this->assertFalse($sync('2026-01-01 10:00:00')->hasChanges());
            $this->assertSame([1], $sync('2026-01-01 11:00:00')->updated);

            $targets = [1 => ['added_on' => new DateTimeImmutable('2026-01-01 10:00:00')]];
            $this->assertSame([1], $order->sync('itemsViaDatedTable', $targets)->updated);
            $this->assertFalse($order->sync('itemsViaDatedTable', $targets)->hasChanges());
        } finally {
            $db->createCommand()->dropTable('order_item_dated')->execute();
        }
    }

    public function testSyncNullArrayProperty(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var Promotion $source */
        $source = Promotion::query()->findByPk(1);
        $promotion = new NullablePromotion();
        $promotion->title = $source->title;
        $promotion->json_item_ids = [];
        $promotion->insert();
        $promotion->json_item_ids = null;

        $result = RelationSaver::sync($promotion, 'itemsViaJson', [1, 2]);

        $this->assertSame([1, 2], $result->attached);
        $reloaded = Promotion::query()->findByPk($promotion->id);
        $this->assertInstanceOf(Promotion::class, $reloaded);
        $this->assertSame([1, 2], $reloaded->json_item_ids);
    }

    public function testSyncRejectsColumnsWhichCannotBeSaved(): void
    {
        /** @var CustomerSyncModel $customer */
        $customer = CustomerSyncModel::query()->findByPk(1);
        try {
            $customer->sync('orders', [['id' => 1, 'total' => 999.0]]);
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'Target array for relation "orders" can contain only primary keys, got: "total".',
                $e->getMessage(),
            );
        }

        /** @var OrderSyncModel $order */
        $order = OrderSyncModel::query()->findByPk(1);
        try {
            $order->sync('itemsViaTable', [1 => ['order_id' => 2, 'item_id' => 3, 'quantity' => 1]]);
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'Pivot columns for relation "itemsViaTable" cannot contain link columns: "order_id", "item_id".',
                $e->getMessage(),
            );
        }
    }

    public function testValidationExceptionsWithExactMessages(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var OrderSyncModel $existingOrder */
        $existingOrder = OrderSyncModel::query()->findByPk(1);
        /** @var CustomerSyncModel $existingCustomer */
        $existingCustomer = CustomerSyncModel::query()->findByPk(1);

        // 1. sync() on singular hasOne relation
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "customer": sync() requires a multiple or via relation.',
            static fn() => $existingOrder->sync('customer', []),
        );

        // 2. sync() on new primary model
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "itemsViaTable": the primary model cannot be newly created.',
            static fn() => (new OrderSyncModel())->sync('itemsViaTable', []),
        );

        // 3. sync() on nested via relation
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "orderItems": nested via relations are not supported.',
            static fn() => $existingCustomer->sync('orderItems', []),
        );

        // 4. sync() on direct hasMany whose link does not involve primary key
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "invalidRelation": the link defining the relation does not involve any primary key.',
            static fn() => $existingOrder->sync('invalidRelation', []),
        );

        // 5. sync() via with invalid target type
        $this->expectExactException(
            InvalidArgumentException::class,
            'Invalid target for relation "itemsViaTable".',
            static fn() => $existingOrder->sync('itemsViaTable', [new stdClass()]),
        );

        // 6. sync() via with existing related model whose link property is null
        $itemWithNullId = new Item();
        $itemWithNullId->markAsExisting();
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "itemsViaTable": the link property "id" of ' . Item::class . ' is null.',
            static fn() => $existingOrder->sync('itemsViaTable', [$itemWithNullId]),
        );

        // 7. sync() via with non-scalar key in generator map
        $badKeyGen = static function (): Generator {
            yield new stdClass() => ['quantity' => 1];
        };
        $this->expectExactException(
            InvalidArgumentException::class,
            'Invalid target key for relation "itemsViaTable".',
            static fn() => $existingOrder->sync('itemsViaTable', $badKeyGen()),
        );

        // 8. sync() composite via with scalar key
        $this->expectExactException(
            InvalidArgumentException::class,
            'Composite relation "targets" requires target keys as associative arrays or ActiveRecordInterface instances.',
            static fn() => $existingCustomer->sync('targets', [1]),
        );

        // 9. sync() composite via with missing scalar key in array
        $this->expectExactException(
            InvalidArgumentException::class,
            'Target array for relation "targets" is missing scalar key "C_id_2".',
            static fn() => $existingCustomer->sync('targets', [['C_id_1' => 1]]),
        );

        // 10. sync() direct hasMany with non-existent PK
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "ordersWithNullFK": related record ' . OrderWithNullFK::class . ' was not found.',
            static fn() => $existingCustomer->sync('ordersWithNullFK', [999999]),
        );

        // 11. sync() composite PK direct hasMany with scalar key
        $this->expectExactException(
            InvalidArgumentException::class,
            'Composite primary key relation "orderItems" requires target keys as associative arrays or ActiveRecordInterface instances.',
            static fn() => $existingOrder->sync('orderItems', [1]),
        );

        // 12. sync() composite PK direct hasMany with missing key in array
        $this->expectExactException(
            InvalidArgumentException::class,
            'Target array for relation "orderItems" is missing primary key "item_id".',
            static fn() => $existingOrder->sync('orderItems', [['order_id' => 1]]),
        );

        // 13. sync() direct hasMany with invalid target type
        $this->expectExactException(
            InvalidArgumentException::class,
            'Invalid target for relation "orderItems".',
            static fn() => $existingOrder->sync('orderItems', [new stdClass()]),
        );

        // 14. saveWith() with non-string relation name
        $this->expectExactException(
            InvalidArgumentException::class,
            'Relation name must be a string.',
            static fn() => $existingOrder->saveWith([123]),
        );

        // 15. saveWith() with unpopulated relation name
        $freshOrder = OrderSyncModel::query()->findByPk(1);
        $this->assertInstanceOf(OrderSyncModel::class, $freshOrder);
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to save relation "customer": relation is not populated on ' . OrderSyncModel::class . '.',
            static fn() => $freshOrder->saveWith(['customer']),
        );

        // 16. saveWith() with non-iterable target for multiple relation
        $this->expectExactException(
            InvalidArgumentException::class,
            'Targets for relation "itemsViaTable" must be iterable.',
            static fn() => $existingOrder->saveWith(['itemsViaTable' => 123]),
        );

        // 17. saveWith() with invalid target for singular relation
        $this->expectExactException(
            InvalidArgumentException::class,
            'Target for singular relation "customer" must be an ActiveRecordInterface instance or null.',
            static fn() => $existingOrder->saveWith(['customer' => 'invalid']),
        );

        // 18. saveWith() with singular relation not involving primary key
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to save relation "invalidSingle": the link defining the relation does not involve any primary key.',
            static fn() => $existingCustomer->saveWith(['invalidSingle' => null]),
        );

        // 19. saveWith() belongsTo when target primary key remains null
        $profileNullId = new Profile();
        $profileNullId->markAsExisting();
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to save relation "profile": the primary key "id" of ' . Profile::class . ' is null.',
            static fn() => $existingCustomer->saveWith(['profile' => $profileNullId]),
        );

        // 20. sync() array property relation with new model or invalid target
        /** @var Promotion $promo */
        $promo = Promotion::query()->findByPk(1);
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "itemsViaJson": related models cannot be newly created.',
            static fn() => RelationSaver::sync($promo, 'itemsViaJson', [new Item()]),
        );
        $this->expectExactException(
            InvalidArgumentException::class,
            'Invalid target key for array property relation "itemsViaJson".',
            static fn() => RelationSaver::sync($promo, 'itemsViaJson', [['bad']]),
        );

        // 21. sync() when owner link property is null
        $orderNullId = new OrderSyncModel();
        $orderNullId->markAsExisting();
        $orderNullId->setId(null);
        $this->expectExactException(
            InvalidCallException::class,
            'Unable to sync relation "itemsViaTable": the link property "id" of ' . OrderSyncModel::class . ' is null.',
            static fn() => $orderNullId->sync('itemsViaTable', []),
        );
    }

    /**
     * @param class-string<Throwable> $exceptionClass
     */
    private function expectExactException(
        string $exceptionClass,
        string $expectedMessage,
        callable $callback,
    ): void {
        try {
            $callback();
            $this->fail('Expected ' . $exceptionClass . ' was not thrown.');
        } catch (Throwable $e) {
            $this->assertInstanceOf($exceptionClass, $e);
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }
}
