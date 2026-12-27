# Create Active Record Model

To create an Active Record model, you need to create a class that extends `Yiisoft\ActiveRecord\ActiveRecord` and define
class properties, the table name and relations.

## Properties

Active Record supports several ways to define and access properties. Each approach has its own trade-offs in terms of
type safety, performance, and convenience. **Magic properties are optional** and provided for convenience, but explicit
property definitions (public, protected, or private) are recommended for better type safety and performance.

### Public properties

To define properties explicitly, you can use `public` properties.

```php
use Yiisoft\ActiveRecord\ActiveRecord;

/**
 * Entity User.
 **/
final class User extends ActiveRecord
{
    public int $id;
    public string $username;
    public string $email;
    public string $status = 'active';

    public function tableName(): string
    {
        return '{{%user}}';
    }
}
```

As with dynamic properties, you can use `$user->id`, `$user->username`, `$user->email` to access the properties.

Notes:
- ✔️ It allows using strict typing and define default values for properties;
- ✔️ It works faster than dynamic properties, optimized by PHP opcache and uses less memory;

### Protected properties (recommended)

To protect properties from being accessed directly, you can use `protected` properties.

```php
use Yiisoft\ActiveRecord\ActiveRecord;

/**
 * Entity User.
 **/
final class User extends ActiveRecord
{
    protected int $id;
    protected string $username;
    protected string $email;
    protected string $status = 'active';

    public function tableName(): string
    {
        return '{{%user}}';
    }
    
    public function getId(): int|null
    {
        return $this->id ?? null;
    }
    
    public function getUsername(): string|null
    {
        return $this->username ?? null;
    }
    
    public function getEmail(): string|null
    {
        return $this->email ?? null;
    }
    
    public function setId(int $id): void
    {
        $this->set('id', $id);
    }
    
    public function setUsername(string $username): void
    {
        $this->username = $username;
    }
    
    public function setEmail(string $email): void
    {
        $this->email = $email;
    }
}
```

Now you can use `$user->getId()`, `$user->getUsername()`, `$user->getEmail()` to access the properties.

```php
$user = new User($db);

$user->setUsername('admin');
$user->setEmail('admin@example.net');

$user->save();
```

Notes:
- To access properties, you need to define getter and setter methods.
- ✔️ It allows using strict typing and define default values for properties;
- ✔️ It allows accessing uninitialized properties, using **null coalescing operator** `return $this->id ?? null;`
- ✔️ It allows resetting relations when setting the property, using `ActiveRecordInterface::set()` method.

### Private properties

To use `private` properties inside the model class, you need to use the [PrivatePropertiesTrait](traits/private-properties.md) trait.

```php
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\PrivatePropertiesTrait;

/**
 * Entity User.
 **/
final class User extends ActiveRecord
{
    use PrivatePropertiesTrait;

    private int $id;
    private string $username;
    private string $email;
    private string $status = 'active';

    public function tableName(): string
    {
        return '{{%user}}';
    }
    
    // Getters and setters as for the protected properties
    // ...
}
```

Private properties have the same benefits as protected properties, and they are more secure.

### Dynamic properties

You can rely on the database schema instead of defining properties explicitly by using dynamic properties.

```php
use Yiisoft\ActiveRecord\ActiveRecord;

/**
 * Entity User.
 *
 * @property int $id
 * @property string $username
 * @property string $email
 * 
 * The properties in PHPDoc are optional and used by static analysis and by IDEs for autocompletion, type hinting, 
 * code generation, and inspection tools. This doesn't affect code execution.
 **/
#[\AllowDynamicProperties]
final class User extends ActiveRecord
{
}
```

Now you can use `$user->id`, `$user->username`, `$user->email` to access the properties.

```php
$user = new User($db);

$user->username = 'admin';
$user->email = 'admin@example.net';

$user->save();
```

Notes:
- It needs to use the `#[\AllowDynamicProperties]` attribute to enable dynamic properties;
- ❌ It doesn't use strict typing and can be a reason of hard-to-detect errors;
- ❌ It is slower than explicitly defined properties, it isn't optimized by PHP opcache and uses more memory;

### Magic properties (optional)

You can optionally use magic properties to access properties via the `MagicPropertiesTrait`. This approach is
**not required** and comes with performance trade-offs.

```php
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\MagicPropertiesTrait;

/**
 * Entity User.
 *
 * @property int $id
 * @property string $username
 * @property string $email
 * 
 * The properties in PHPDoc are optional and used by static analysis and by IDEs for autocompletion, type hinting, 
 * code generation, and inspection tools. This doesn't affect code execution.
 **/
final class User extends ActiveRecord
{
    use MagicPropertiesTrait;
}
```

You can use `$user->id`, `$user->username`, `$user->email` to access the properties as with dynamic properties.

Notes:
- It needs to use the [MagicPropertiesTrait](traits/magic-properties.md) to enable magic properties;
- Compared to dynamic properties, they're stored in the `private array $propertyValues` property;
- ✔️ It allows accessing relations as properties;
- ❌ It doesn't use strict typing and can be a reason of hard-to-detect errors;
- ❌ It is slower than explicitly defined properties, it is not optimized by PHP opcache and uses more memory.
  Sometimes it can be 100 times slower than explicitly defined properties;

## Property Typecasting

In addition to database column typecasting from `yiisoft/db`, Active Record casts model properties based on their PHP
types and `#[Cast]` attributes.

### Backed enums and dates

Typed `BackedEnum` and `DateTimeInterface` (`DateTimeImmutable`, `DateTime`, or subclasses) properties are cast
automatically when populating records, loading default values, and querying with `asArray()` — including Unix timestamp
`INTEGER`, `BIGINT`, `FLOAT`, `DECIMAL`, and `VARCHAR` columns:

```php
use DateTimeImmutable;
use Yiisoft\ActiveRecord\ActiveRecord;

enum UserStatus: int
{
    case Inactive = 0;
    case Active = 1;
}

final class User extends ActiveRecord
{
    public int $id;
    public UserStatus $status = UserStatus::Active;
    public DateTimeImmutable $created_at;
    public ?DateTimeImmutable $deleted_at = null;
}
```

> [!NOTE]
> A property is saved when it holds another value than the loaded one. A `DateTime` object changed in place, for
> example with `$model->updated_at->modify('+1 day')`, is the same object, so the change isn't saved. Assign a new
> object or use `DateTimeImmutable`.

### Custom property casters (`#[Cast]`)

For value objects, DTOs, or arrays of objects, implement `Yiisoft\ActiveRecord\PropertyCasterInterface` and attach it
with `#[Cast]`:

```php
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\PropertyCasterInterface;

final class EmailAddress
{
    public function __construct(public readonly string $value) {}
}

final class EmailAddressCaster implements PropertyCasterInterface
{
    public function toPhp(mixed $value): ?EmailAddress
    {
        return $value === null || $value instanceof EmailAddress
            ? $value
            : new EmailAddress((string) $value);
    }

    public function toDatabase(mixed $value): ?string
    {
        return $value instanceof EmailAddress ? $value->value : $value;
    }
}

final class User extends ActiveRecord
{
    public int $id;

    #[Cast(EmailAddressCaster::class)]
    public EmailAddress $email;
}
```

`toDatabase()` is called for the values of query conditions too, so in `where(['email' => 'user@example.com'])` it
receives the string. Return a value that is already a database value as is, like the caster above does.

You can also pass a configured caster instance (`#[Cast(new MoneyCaster('EUR'))]`) or place `#[Cast]` on the class
(or a trait) with property names when using `MagicPropertiesTrait` or dynamic properties:

```php
use DateTimeImmutable;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Cast;
use Yiisoft\ActiveRecord\Trait\MagicPropertiesTrait;

#[Cast(UserStatus::class, 'status')]
#[Cast(DateTimeImmutable::class, 'created_at')]
#[Cast(EmailAddressCaster::class, 'email')]
final class User extends ActiveRecord
{
    use MagicPropertiesTrait;
}
```

## Constructor

Optionally, you can define a constructor to initialize the properties.

```php
use Yiisoft\ActiveRecord\ActiveRecord;

/**
 * Entity User.
 **/
final class User extends ActiveRecord
{
    public ?int $id;

    public function __construct(
        public ?string $username = null,
        public ?string $email = null,
        public string $status = 'active',
    ) {}
}
```

### Limitations

When using the constructor, you should either specify default values or `null` for the arguments, or avoid using the static
`ActiveRecord::query()` method. It will not work correctly. Instead, create a new model instance and create a new query
object by calling the `createQuery()` method on the model instance.

```php
// If the constructor arguments do not have default values
$user = new User('admin', 'admin@example.net', 'active');
/** @var Yiisoft\ActiveRecord\ActiveQueryInterface $query */
$query = $user->createQuery();
```

Then you can use the active query object as usual, for example:

```php
$users = $query->where(['status' => 'active'])->all();
```

Also, if the constructor arguments do not have default values, you cannot use `RepositoryTrait`, because it uses static
`ActiveRecord::query()` method.

## Relations

To define relations, use the `ActiveRecordInterface::relationQuery()` method. This method should return an instance of 
`ActiveQueryInterface` for the relation. You can then define a getter method to access the relation.

To get the related record, use the `ActiveRecordInterface::relation()` method. This method returns the related record(s)
or `null` (empty array for `AbstractActiveRecord::hasMany()` relation type) if the record(s) not found.

```php
use Yiisoft\ActiveRecord\ActiveRecord;

/**
 * Entity User.
 **/
#[\AllowDynamicProperties]
final class User extends ActiveRecord
{
    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'profile' => $this->hasOne(Profile::class, ['id' => 'profile_id']),
            'orders' => $this->hasMany(Order::class, ['user_id' => 'id']),
            default => parent::relationQuery($name),
        };
    }
    
    public function getProfile(): Profile|null
    {
        return $this->relation('profile');
    }
    
    /** @return Order[] */
    public function getOrders(): array
    {
        return $this->relation('orders');
    }
}
```

Now you can use `$user->getProfile()` and `$user->getOrders()` to access the relations.

```php
use Yiisoft\ActiveRecord\ActiveQuery;

$user = User::query()->where(['id' => 1])->one();

$profile = $user->getProfile();
$orders = $user->getOrders();
```

For more information on defining relations, see [Define Relations](define-relations.md).

Also see
- [Extending Functionality With Traits](traits/traits.md);
- [Using Dependency Injection With Active Record Model](using-di.md);
- [Optimistic Locking](optimistic-locking.md).

Back to [README](../README.md)
