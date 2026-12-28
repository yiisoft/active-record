# RelationSyncTrait

`RelationSyncTrait` adds `sync()` and `saveWith()` methods to an `ActiveRecord` model for diff-based relation
synchronization and transactional saving of a model with its related records. The same operations are also available
statically through [RelationSaver](../../src/RelationSaver.php) without adding the trait to the model.

```php
use Yiisoft\ActiveRecord\ActiveQueryInterface;
use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\RelationSyncTrait;

final class Order extends ActiveRecord
{
    use RelationSyncTrait;

    public int $id;
    public int $customer_id;
    public float $total = 0.0;

    public function relationQuery(string $name): ActiveQueryInterface
    {
        return match ($name) {
            'customer' => $this->hasOne(Customer::class, ['id' => 'customer_id']),
            'orderItems' => $this->hasMany(OrderItem::class, ['order_id' => 'id']),
            'items' => $this->hasMany(Item::class, ['id' => 'item_id'])
                ->viaTable('order_item', ['order_id' => 'id']),
            default => parent::relationQuery($name),
        };
    }
}
```

## Synchronizing `via` and `viaTable` Relations

`sync()` compares the current links in the database with the desired targets inside a transaction:

- Newly added targets are inserted one by one, using `Command::insert()` for `viaTable()` or junction model `insert()`
  for `via()`, so insert events and handlers of the junction model run.
- Existing links not present in `$targets` are removed when `$detach` is `true`.
- Existing links are removed and updated using `deleteAll()` and `updateAll()` for `via()`, the same as in `unlink()` and
  `unlinkAll()`, so delete and update events of the junction model do not run. In particular, junction records with
  `SoftDelete` are deleted from the database.
- Unchanged links are left untouched, preserving existing pivot columns and timestamps.

Targets can be passed as scalar keys, `ActiveRecordInterface` instances, composite key arrays, or a map of key to extra
pivot columns:

```php
// Scalar IDs
$result = $product->sync('tags', [2, 5, 8]);

// Extra pivot columns per target ID (only rows whose pivot columns changed are updated)
$result = $order->sync('items', [
    2 => ['quantity' => 3, 'subtotal' => 60.0],
    5 => ['quantity' => 1, 'subtotal' => 15.0],
]);

// Attach and update without detaching existing links
$order->sync('items', [8 => ['quantity' => 1, 'subtotal' => 10.0]], detach: false);
```

`sync()` returns a [SyncResult](../../src/SyncResult.php) instance containing `$attached`, `$detached`, and `$updated`
target keys, as well as `hasChanges()`:

```php
if ($result->hasChanges()) {
    // $result->attached, $result->detached, $result->updated
}
```

## Synchronizing `hasMany` Child Collections

For a direct `hasMany()` relation, `sync()` accepts new and existing child models (or existing primary keys):

- New child models have their foreign key populated from the parent and are inserted.
- Existing child models already belonging to the parent are updated only when `isChanged()` is `true`.
- Existing child models missing from `$targets` are deleted (`delete: true`, default) or unlinked by setting their
  foreign key to `null` (`delete: false`).
- Existing child models can be passed as primary keys, but not as arrays with other values. To change a child, pass its
  model.

```php
$result = $order->sync('orderItems', [$existingEditedItem, $newItem]);

// Unassign removed children by setting customer_id = null instead of deleting them
$customer->sync('orders', [$order1, $order2], detach: true, delete: false);
```

## Saving a Model Together With Relations (`saveWith`)

`saveWith()` persists the primary model and the specified relations inside a single database transaction in foreign-key
dependency order:

1. `belongs-to` relations (where the primary model holds the foreign key) are saved first and their primary keys are
   assigned to the primary model.
2. The primary model itself is saved via `save()`.
3. Dependent `has-one`, `has-many`, and `via` / `viaTable` relations are saved and synchronized using the primary
   model's primary key.

Relations can be passed either as a map of relation name to target(s) or as names of relations already populated via
`populateRelation()`:

```php
$customer = new Customer();
$customer->email = 'buyer@example.com';

$order = new Order();
$order->total = 75.0;

$results = $order->saveWith([
    'customer' => $customer,
    'items' => [
        2 => ['quantity' => 3, 'subtotal' => 60.0],
        5 => ['quantity' => 1, 'subtotal' => 15.0],
    ],
]);
```

By default, existing links missing from the targets are removed for relations passed with explicit targets. For
relations passed by name:

- a singular relation populated with a record replaces the existing one;
- a singular relation populated with `null` and multiple relations keep existing links, because they may have been loaded
  with a filter.

Pass `detach: true` to remove existing links in these cases as well:

```php
$customer = Customer::query()->with('orders')->findByPk(1);

$customer->saveWith(['orders']); // Saves populated orders, keeps the others
$customer->saveWith(['orders'], detach: true); // Also removes orders which are not populated
```

If any insert, update, or delete fails, the entire transaction is rolled back and the primary model and the passed
related models return to the state they had before the call, so the call can be repeated. If `saveWith()` or `sync()` is
called inside your own transaction and that transaction is rolled back later, the models are not restored. Readonly
properties and values generated for properties with hooks are not restored either.

Iterable targets, for example generators, are read before the transaction starts.

Back to [Extending Functionality With Traits](traits.md).
