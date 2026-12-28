<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Tests;

use Yiisoft\ActiveRecord\ActiveRecord;
use Yiisoft\ActiveRecord\Trait\ArrayableTrait;
use Yiisoft\ActiveRecord\Trait\ArrayAccessTrait;
use Yiisoft\ActiveRecord\Trait\ArrayIteratorTrait;
use Yiisoft\ActiveRecord\Trait\CustomConnectionTrait;
use Yiisoft\ActiveRecord\Trait\CustomTableNameTrait;
use Yiisoft\ActiveRecord\Trait\EventsTrait;
use Yiisoft\ActiveRecord\Trait\FactoryTrait;
use Yiisoft\ActiveRecord\Trait\LazyLoadGuardTrait;
use Yiisoft\ActiveRecord\Trait\MagicPropertiesTrait;
use Yiisoft\ActiveRecord\Trait\MagicRelationsTrait;
use Yiisoft\ActiveRecord\Trait\PrivatePropertiesTrait;
use Yiisoft\ActiveRecord\Trait\RelationSyncTrait;
use Yiisoft\ActiveRecord\Trait\RepositoryTrait;

/**
 * Need for correct static analysis.
 */
final class PhpStanTraitHelper extends ActiveRecord
{
    use ArrayableTrait;
    use ArrayAccessTrait;
    use ArrayIteratorTrait;
    use CustomConnectionTrait;
    use CustomTableNameTrait;
    use EventsTrait;
    use FactoryTrait;
    use LazyLoadGuardTrait;
    use MagicPropertiesTrait;
    use MagicRelationsTrait;
    use RelationSyncTrait;
    use RepositoryTrait;
    use PrivatePropertiesTrait {
        MagicPropertiesTrait::get insteadof PrivatePropertiesTrait;
        PrivatePropertiesTrait::get as privatePropertiesGet;
        MagicPropertiesTrait::populateProperty insteadof PrivatePropertiesTrait;
        PrivatePropertiesTrait::populateProperty as privatePropertiesPopulateProperty;
    }
}
