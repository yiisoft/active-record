<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use stdClass;
use ValueError;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\Internal\BackedEnumCaster;
use Yiisoft\ActiveRecord\Internal\DateTimeCaster;
use Yiisoft\ActiveRecord\Internal\Typecaster;
use Yiisoft\ActiveRecord\Tests\Stubs\ActiveRecord\Order;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\AbstractDummyCaster;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastCategory;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastCustomer;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastCustomDateOrder;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastEmployee;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastMagicCustomer;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastNullValues;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastOrder;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastPrivateChildCustomer;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastProfile;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CastPromotion;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CategoryName;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CustomerStatus;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CustomDateTime;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\CustomDateTimeImmutable;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\EmailAddress;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\EmailAddressCaster;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\ItemRef;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\NumericStringCode;
use Yiisoft\ActiveRecord\Tests\Stubs\Casting\RequiredArgCaster;
use Yiisoft\Db\Constant\ColumnType;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Schema\Column\ColumnBuilder;
use Yiisoft\Db\Schema\Column\ColumnInterface;
use Yiisoft\Db\Schema\Column\DateTimeColumn;
use Yiisoft\Db\Schema\Column\StringColumn;

use const SORT_ASC;

abstract class PropertyCastingTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Typecaster::reset();
    }

    public function tearDown(): void
    {
        Typecaster::reset();
        parent::tearDown();
    }

    public function testIntBackedEnumAndCustomCasterFindInsertUpdate(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CastCustomer $customer1 */
        $customer1 = CastCustomer::query()->findByPk(1);
        $this->assertSame(CustomerStatus::Active, $customer1->status);
        $this->assertSame('user1@example.com', $customer1->email->address);
        $this->assertSame(1, $customer1->profile_id?->id);
        $this->assertFalse($customer1->isChanged());

        /** @var CastCustomer $customer3 */
        $customer3 = CastCustomer::query()->findByPk(3);
        $this->assertSame(CustomerStatus::Suspended, $customer3->status);

        $customer1->status = CustomerStatus::Suspended;
        $customer1->email = new EmailAddress('updated1@example.com');
        $this->assertTrue($customer1->isChanged());
        $customer1->save();
        $this->assertFalse($customer1->isChanged());

        /** @var CastCustomer $reloaded */
        $reloaded = CastCustomer::query()->findByPk(1);
        $this->assertSame(CustomerStatus::Suspended, $reloaded->status);
        $this->assertSame('updated1@example.com', $reloaded->email->address);

        $newCustomer = new CastCustomer();
        $newCustomer->email = new EmailAddress('new-enum@example.com');
        $newCustomer->name = 'New Enum User';
        $newCustomer->status = CustomerStatus::Active;
        $newCustomer->profile_id = new ItemRef(2);
        $newCustomer->insert();

        $this->assertFalse($newCustomer->isNew());
        $this->assertFalse($newCustomer->isChanged());
        $this->assertSame(CustomerStatus::Active, $newCustomer->oldValue('status'));

        /** @var CastCustomer $inserted */
        $inserted = CastCustomer::query()->findByPk($newCustomer->id);
        $this->assertSame(CustomerStatus::Active, $inserted->status);
        $this->assertSame('new-enum@example.com', $inserted->email->address);
        $this->assertSame(2, $inserted->profile_id?->id);
    }

    public function testStringBackedEnumAndIndexBy(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var array<string, CastCategory> $categories */
        $categories = CastCategory::query()->indexBy('name')->orderBy('id')->all();
        $this->assertSame(['Books', 'Movies'], array_keys($categories));
        $this->assertSame(CategoryName::Books, $categories['Books']->name);
        $this->assertSame(CategoryName::Movies, $categories['Movies']->name);

        $music = new CastCategory();
        $music->name = CategoryName::Music;
        $music->insert();

        /** @var CastCategory $reloaded */
        $reloaded = CastCategory::query()->findByPk($music->id);
        $this->assertSame(CategoryName::Music, $reloaded->name);
    }

    public function testAsArrayAppliesPropertyCastingAndIndexBy(): void
    {
        /** @var array<string, array<string, mixed>> $rows */
        $rows = CastCategory::query()->asArray()->indexBy('name')->orderBy('id')->all();

        $this->assertSame(['Books', 'Movies'], array_keys($rows));
        $this->assertSame(CategoryName::Books, $rows['Books']['name']);
        $this->assertSame(CategoryName::Movies, $rows['Movies']['name']);
    }

    public function testLoadDefaultValuesCastsDefaultToEnum(): void
    {
        $customer = new CastCustomer();
        $customer->loadDefaultValues();

        $this->assertSame(CustomerStatus::Inactive, $customer->status);

        $customer->status = CustomerStatus::Active;
        $customer->loadDefaultValues();
        $this->assertSame(CustomerStatus::Active, $customer->status);

        $customer->loadDefaultValues(false);
        $this->assertSame(CustomerStatus::Inactive, $customer->status);
    }

    public function testDateTimeInterfaceOnIntegerColumns(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CastOrder $order */
        $order = CastOrder::query()->findByPk(1);
        $this->assertInstanceOf(DateTimeImmutable::class, $order->created_at);
        $this->assertInstanceOf(DateTime::class, $order->updated_at);
        $this->assertSame(1325282384, $order->created_at->getTimestamp());
        $this->assertSame(1325282384, $order->updated_at->getTimestamp());
        $this->assertNull($order->deleted_at);

        $deletedAt = new DateTimeImmutable('2025-06-15 10:20:30 UTC');
        $order->deleted_at = $deletedAt;
        $order->save();

        /** @var CastOrder $reloaded */
        $reloaded = CastOrder::query()->findByPk(1);
        $this->assertInstanceOf(DateTimeImmutable::class, $reloaded->deleted_at);
        $this->assertSame($deletedAt->getTimestamp(), $reloaded->deleted_at->getTimestamp());

        $newOrder = new CastOrder();
        $newOrder->customer_id = 1;
        $newOrder->created_at = new DateTimeImmutable('1965-04-10 08:15:00 UTC');
        $newOrder->updated_at = new DateTime('2026-01-02 03:04:05 UTC');
        $newOrder->total = 55.5;
        $newOrder->insert();

        /** @var CastOrder $inserted */
        $inserted = CastOrder::query()->findByPk($newOrder->id);
        $this->assertSame(-149183100, $inserted->created_at->getTimestamp());
        $this->assertSame(1767323045, $inserted->updated_at->getTimestamp());
    }

    public function testCustomDateTimeSubclasses(): void
    {
        /** @var CastCustomDateOrder $order */
        $order = CastCustomDateOrder::query()->findByPk(1);

        $this->assertInstanceOf(CustomDateTimeImmutable::class, $order->created_at);
        $this->assertInstanceOf(CustomDateTime::class, $order->updated_at);
        $this->assertSame(1325282384, $order->created_at->getTimestamp());
        $this->assertSame(1325282384, $order->updated_at->getTimestamp());
    }

    public function testNullableEnumAndDateTimeOnStringColumn(): void
    {
        $this->reloadFixtureAfterTest();

        $record = new CastNullValues();
        $record->insert();

        /** @var CastNullValues $nullLoaded */
        $nullLoaded = CastNullValues::query()->findByPk($record->id);
        $this->assertNull($nullLoaded->var1);
        $this->assertNull($nullLoaded->stringcol);

        $date = new DateTimeImmutable('2026-05-01T12:30:45+02:00');
        $nullLoaded->var1 = CustomerStatus::Suspended;
        $nullLoaded->stringcol = $date;
        $nullLoaded->save();

        /** @var CastNullValues $updated */
        $updated = CastNullValues::query()->findByPk($record->id);
        $this->assertSame(CustomerStatus::Suspended, $updated->var1);
        $this->assertNotNull($updated->stringcol);
        $this->assertSame($date->getTimestamp(), $updated->stringcol->getTimestamp());
        $this->assertSame('+02:00', $updated->stringcol->format('P'));
    }

    public function testJsonArrayOfObjectsCasting(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CastPromotion $promotion */
        $promotion = CastPromotion::query()->findByPk(1);
        $this->assertCount(2, $promotion->json_item_ids);
        $this->assertInstanceOf(ItemRef::class, $promotion->json_item_ids[0]);
        $this->assertSame(1, $promotion->json_item_ids[0]->id);
        $this->assertSame(2, $promotion->json_item_ids[1]->id);

        $promotion->json_item_ids = [new ItemRef(2), new ItemRef(5)];
        $promotion->save();

        /** @var CastPromotion $reloaded */
        $reloaded = CastPromotion::query()->findByPk(1);
        $this->assertCount(2, $reloaded->json_item_ids);
        $this->assertSame(2, $reloaded->json_item_ids[0]->id);
        $this->assertSame(5, $reloaded->json_item_ids[1]->id);
    }

    public function testMagicPropertiesAndTraitClassLevelCastPrecedence(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CastMagicCustomer $customer */
        $customer = CastMagicCustomer::query()->findByPk(1);
        $this->assertSame(CustomerStatus::Active, $customer->status);
        $this->assertSame('magic:user1@example.com', $customer->email->address);
        $this->assertSame(1, $customer->profile_id?->id);

        $customer->email = new EmailAddress('magic:changed@example.com');
        $customer->status = CustomerStatus::Inactive;
        $customer->save();

        /** @var CastCustomer $rawCheck */
        $rawCheck = CastCustomer::query()->findByPk(1);
        $this->assertSame('changed@example.com', $rawCheck->email->address);
        $this->assertSame(CustomerStatus::Inactive, $rawCheck->status);
    }

    public function testPrivatePropertiesInheritanceAndPropertyLevelPrecedence(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CastPrivateChildCustomer $customer */
        $customer = CastPrivateChildCustomer::query()->findByPk(1);
        $this->assertSame(CustomerStatus::Active, $customer->getStatus());
        $this->assertSame('vip:user1@example.com', $customer->getEmail()->address);

        $customer->setEmail(new EmailAddress('vip:vip-user@example.com'));
        $customer->setStatus(CustomerStatus::Suspended);
        $customer->save();

        /** @var CastCustomer $rawCheck */
        $rawCheck = CastCustomer::query()->findByPk(1);
        $this->assertSame('vip-user@example.com', $rawCheck->email->address);
        $this->assertSame(CustomerStatus::Suspended, $rawCheck->status);
    }

    public function testValueObjectPrimaryKeyOperationsAndRelations(): void
    {
        $this->reloadFixtureAfterTest();

        /** @var CastProfile $profile1 */
        $profile1 = CastProfile::query()->findByPk([new ItemRef(1)]);
        $this->assertInstanceOf(ItemRef::class, $profile1->id);
        $this->assertSame(1, $profile1->id->id);
        $this->assertSame(1, $profile1->primaryKeyValue());
        $this->assertSame(1, $profile1->primaryKeyOldValue());
        $this->assertSame(['id' => 1], $profile1->primaryKeyValues());
        $this->assertSame(['id' => 1], $profile1->primaryKeyOldValues());

        /** @var CastProfile $profile1Copy */
        $profile1Copy = CastProfile::query()->joinWith('customer', false)->findByPk([new ItemRef(1)]);
        $this->assertTrue($profile1->equals($profile1Copy));

        $profile1->description = 'Updated VO PK description';
        $profile1->update();
        $this->assertTrue($profile1->refresh());
        $this->assertSame('Updated VO PK description', $profile1->description);
        $this->assertInstanceOf(ItemRef::class, $profile1->id);

        /** @var list<CastCustomer> $customers */
        $customers = CastCustomer::query()->with('profile')->orderBy('id')->all();
        $this->assertSame('Updated VO PK description', $customers[0]->getProfile()?->description);
        $this->assertSame($customers[0], $customers[0]->getProfile()?->getCustomer());
        $this->assertNull($customers[1]->getProfile());
        $this->assertSame('profile customer 3', $customers[2]->getProfile()?->description);

        /** @var list<array<string, mixed>> $arrayCustomers */
        $arrayCustomers = CastCustomer::query()->with('profile')->asArray()->orderBy('id')->all();
        $this->assertIsArray($arrayCustomers[0]['profile']);
        $this->assertInstanceOf(ItemRef::class, $arrayCustomers[0]['profile']['id']);

        $newProfile = new CastProfile();
        $newProfile->description = 'Deletable profile';
        $newProfile->insert();
        $this->assertInstanceOf(ItemRef::class, $newProfile->id);
        $newPk = $newProfile->id;

        $this->assertSame(1, $newProfile->delete());
        $this->assertNull(CastProfile::query()->findByPk([$newPk]));
    }

    public function testCompositeValueObjectKeysAndRelations(): void
    {
        /** @var CastEmployee $employee */
        $employee = CastEmployee::query()->findByPk([new ItemRef(1), new ItemRef(2)]);
        $this->assertSame('Ann', $employee->first_name);
        $this->assertSame(['id' => 1, 'department_id' => 2], $employee->primaryKeyValues());
        $this->assertSame(['id' => 1, 'department_id' => 2], $employee->primaryKeyOldValues());
        $this->assertSame('Brilliant employee.', $employee->getDossier()?->summary);

        /** @var list<CastEmployee> $employees */
        $employees = CastEmployee::query()->with('dossier')->orderBy(['id' => SORT_ASC, 'department_id' => SORT_ASC])->all();
        $this->assertSame('Excellent employee.', $employees[0]->getDossier()?->summary);
        $this->assertSame('Brilliant employee.', $employees[1]->getDossier()?->summary);
        $this->assertSame('Good employee.', $employees[2]->getDossier()?->summary);

        /** @var list<array<string, mixed>> $employeesArray */
        $employeesArray = CastEmployee::query()->with('dossier')->asArray()->orderBy(['id' => SORT_ASC, 'department_id' => SORT_ASC])->all();
        $this->assertSame('Excellent employee.', $employeesArray[0]['dossier']['summary']);
    }

    public function testUpsertAndUpdateAllWithExpressionPassThrough(): void
    {
        $this->reloadFixtureAfterTest();

        $upsert1 = new CastCustomer();
        $upsert1->email = new EmailAddress('upsert@example.com');
        $upsert1->name = 'First';
        $upsert1->status = CustomerStatus::Active;
        $upsert1->profile_id = new ItemRef(1);
        $upsert1->upsert();

        $this->assertSame(CustomerStatus::Active, $upsert1->status);
        $this->assertSame('upsert@example.com', $upsert1->email->address);
        $this->assertSame(1, $upsert1->profile_id?->id);

        $upsert2 = new CastCustomer();
        $upsert2->email = new EmailAddress('upsert@example.com');
        $upsert2->name = 'Second';
        $upsert2->status = CustomerStatus::Suspended;
        $upsert2->profile_id = new ItemRef(2);
        $upsert2->upsert(updateProperties: ['status' => CustomerStatus::Suspended, 'profile_id', 'name']);

        $this->assertSame(CustomerStatus::Suspended, $upsert2->status);
        $this->assertSame(2, $upsert2->profile_id?->id);
        $this->assertSame('Second', $upsert2->name);

        $affected = (new CastCustomer())->updateAll(
            [
                'status' => new Expression('[[status]] - 1'),
                'email' => new EmailAddress('bulk@example.com'),
            ],
            ['id' => $upsert1->id],
        );
        $this->assertSame(1, $affected);

        /** @var CastCustomer $reloaded */
        $reloaded = CastCustomer::query()->findByPk($upsert1->id);
        $this->assertSame(CustomerStatus::Active, $reloaded->status);
        $this->assertSame('bulk@example.com', $reloaded->email->address);
    }

    public function testBackedEnumCasterUnitEdgeCases(): void
    {
        $intCaster = new BackedEnumCaster(CustomerStatus::class);
        $this->assertNull($intCaster->toPhp(null));
        $this->assertSame(CustomerStatus::Active, $intCaster->toPhp(CustomerStatus::Active));
        $this->assertSame(CustomerStatus::Active, $intCaster->toPhp(1));
        $this->assertSame(CustomerStatus::Active, $intCaster->toPhp('1'));
        $this->assertSame(1, $intCaster->toDatabase(CustomerStatus::Active));
        $this->assertNull($intCaster->toDatabase(null));

        $stringCaster = new BackedEnumCaster(CategoryName::class);
        $this->assertSame(CategoryName::Books, $stringCaster->toPhp('Books'));
        $this->assertSame('Books', $stringCaster->toDatabase(CategoryName::Books));

        $intAsStringEnum = new BackedEnumCaster(NumericStringCode::class);
        $this->assertSame(NumericStringCode::One, $intAsStringEnum->toPhp(1));

        $this->expectException(ValueError::class);
        $intCaster->toPhp('not-an-int');
    }

    public function testStringBackedEnumRejectsUnsupportedType(): void
    {
        $stringCaster = new BackedEnumCaster(CategoryName::class);

        $this->expectException(ValueError::class);
        $stringCaster->toPhp(['Books']);
    }

    public function testDateTimeCasterUnitEdgeCases(): void
    {
        $immutableCaster = new DateTimeCaster(DateTimeImmutable::class);
        $interfaceCaster = new DateTimeCaster(DateTimeInterface::class);
        $mutableCaster = new DateTimeCaster(DateTime::class);

        $this->assertNull($immutableCaster->toPhp(null));
        $this->assertNull($immutableCaster->toPhp(''));

        $existing = new DateTimeImmutable('2026-01-01 00:00:00 UTC');
        $this->assertSame($existing, $immutableCaster->toPhp($existing));
        $this->assertSame($existing, $immutableCaster->toDatabase($existing));

        $fromMutable = $interfaceCaster->toPhp(new DateTime('2026-01-01 00:00:00 UTC'));
        $this->assertInstanceOf(DateTimeImmutable::class, $fromMutable);

        $fromFloat = $immutableCaster->toPhp(1700000000.25);
        $this->assertSame('2023-11-14 22:13:20.250000', $fromFloat?->format('Y-m-d H:i:s.u'));

        $fromIntString = $immutableCaster->toPhp('-86400');
        $this->assertSame('1969-12-31 00:00:00', $fromIntString?->format('Y-m-d H:i:s'));

        $fromDecimalString = $mutableCaster->toPhp('1700000000.1234569');
        $this->assertInstanceOf(DateTime::class, $fromDecimalString);
        $this->assertSame('2023-11-14 22:13:20.123456', $fromDecimalString->format('Y-m-d H:i:s.u'));

        $fromIsoWithFraction = $immutableCaster->toPhp('2026-01-01 12:00:00.5');
        $this->assertSame('2026-01-01 12:00:00.500000', $fromIsoWithFraction?->format('Y-m-d H:i:s.u'));

        $fromTimeWithDotAndTz = $immutableCaster->toPhp('14.30 UTC');
        $this->assertSame('14:30:00', $fromTimeWithDotAndTz?->format('H:i:s'));

        $decimalScaleNull = new StringColumn(ColumnType::DECIMAL);
        $decimalScale0 = new StringColumn(ColumnType::DECIMAL, scale: 0);
        $decimalScale3 = new StringColumn(ColumnType::DECIMAL, scale: 3);
        $intCol = ColumnBuilder::integer();

        $sample = new DateTimeImmutable('2023-11-14 22:13:20.125000', new DateTimeZone('UTC'));
        $this->assertSame('1700000000', $immutableCaster->toDatabaseForColumn($sample, $decimalScaleNull, false));
        $this->assertSame('1700000000', $immutableCaster->toDatabaseForColumn($sample, $decimalScale0, false));
        $this->assertSame('1700000000.125', $immutableCaster->toDatabaseForColumn($sample, $decimalScale3, false));
        $this->assertSame($sample, $immutableCaster->toDatabaseForColumn($sample, $intCol, false));
        $this->assertSame(1700000000, $immutableCaster->toDatabaseForColumn($sample, $intCol, true));
        $this->assertNull($immutableCaster->toDatabaseForColumn(null, $intCol, true));

        $tzAwareModel = new class extends ActiveRecord {
            public DateTimeImmutable $time;

            public function tableName(): string
            {
                return 'type';
            }

            public function column(string $propertyName): ColumnInterface
            {
                return new DateTimeColumn(ColumnType::DATETIME, dbTimezone: 'UTC', phpTimezone: 'Europe/Berlin');
            }
        };
        $berlinTime = new DateTimeImmutable('2026-03-15 15:00:00', new DateTimeZone('Europe/Berlin'));
        $this->assertSame(['time' => $berlinTime], Typecaster::toDatabase(['time' => $berlinTime], $tzAwareModel));

        $staticColumnModel = new class extends ActiveRecord {
            #[Cast(EmailAddressCaster::class)]
            public static CustomerStatus $status = CustomerStatus::Inactive;

            public function tableName(): string
            {
                return 'customer';
            }
        };
        $this->assertSame(['status' => 1], Typecaster::cast(['status' => '1'], $staticColumnModel));

        $expr = new Expression('1');
        $this->assertSame($expr, Typecaster::toDatabaseKeyValue($expr, 'email', new CastCustomer()));
        $this->assertSame(1700000000, Typecaster::toDatabaseKeyValue($sample, 'created_at', new Order()));
        $this->assertSame(
            ['id' => 1, 'extra_field' => 'raw'],
            Typecaster::cast(['id' => '1', 'extra_field' => 'raw'], new CastCustomer()),
        );

        $castAttr = new Cast(EmailAddressCaster::class, first: 'email', second: 'address');
        $this->assertSame(['email', 'address'], $castAttr->getPropertyNames());

        $this->expectException(InvalidArgumentException::class);
        $immutableCaster->toPhp(['invalid']);
    }

    public function testClassLevelCastWithoutPropertyNamesThrows(): void
    {
        $model = new #[Cast(EmailAddressCaster::class)] class extends ActiveRecord {
            public function tableName(): string
            {
                return 'customer';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires at least one property name');
        $model->populateRecord(['id' => 1]);
    }

    public function testPropertyLevelCastWithPropertyNamesThrows(): void
    {
        $model = new class extends ActiveRecord {
            #[Cast(EmailAddressCaster::class, 'email')]
            public ?EmailAddress $email = null;

            public function tableName(): string
            {
                return 'customer';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must not specify property names');
        $model->populateRecord(['email' => 'user1@example.com']);
    }

    public function testInvalidCasterClassThrows(): void
    {
        $model = new #[Cast(stdClass::class, 'email')] class extends ActiveRecord {
            public function tableName(): string
            {
                return 'customer';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid caster');
        $model->populateRecord(['email' => 'user1@example.com']);
    }

    public function testAbstractCasterClassThrows(): void
    {
        $model = new #[Cast(AbstractDummyCaster::class, 'email')] class extends ActiveRecord {
            public function tableName(): string
            {
                return 'customer';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be instantiable without required constructor arguments');
        $model->populateRecord(['email' => 'user1@example.com']);
    }

    public function testCasterWithRequiredConstructorArgumentAsStringThrows(): void
    {
        $model = new #[Cast(RequiredArgCaster::class, 'email')] class extends ActiveRecord {
            public function tableName(): string
            {
                return 'customer';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be instantiable without required constructor arguments');
        $model->populateRecord(['email' => 'user1@example.com']);
    }
}
