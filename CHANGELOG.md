# Yii Active Record Change Log

## 1.2.1 under development

- New #606, #607: Add named deferred query filters (`ActiveQuery::withFilter()`, `andFilter()`, `withoutFilter()`,
  `withoutFilters()`, `withDeleted()`, `onlyDeleted()`, `withoutDeleted()`, and `#[QueryFilter]`) (@KalimeroMK)
- Enh #602: Remove redundant `ActiveQueryInterface` checks in `JoinsWithBuilder` (@vjik)
- Bug #606, #607: Fix `#[SoftDelete]` breaking `Query::where()`, table aliases, and `LEFT JOIN` in `joinWith()`. The
  condition is no longer a part of `where`: `setWhere()` and `orWhere()` keep it, use `ActiveQuery::withDeleted()` to
  get soft-deleted records (@KalimeroMK)

## 1.2.0 December 26, 2026

- New #590, #594, #596, #599: Add `LazyLoadGuardTrait` and `LazyLoadGuard` to detect N+1 queries (@KalimeroMK)
- Chg #599: Replace Psalm with PHPStan (@vjik)
- Enh #601: Add PHP 8.6 support (@vjik)
- Bug #552: Reset the relation that has the same name as a property when the property is unset (@KalimeroMK)

## 1.1.0 May 14, 2026

- Enh #564: Clarify `$relations` parameter type in `JoinWith::__construct()` from `array<string|Closure>` to
  `array<string|callable(ActiveQueryInterface):void>` (@vjik)
- Enh #571: Optimize performance of `ActiveRecord::get()` method (@Tigrov)
- Enh #575: Remove check for empty string in `AbstractActiveRecord::markPropertyChanged()` method (@Tigrov)
- Enh #576, #577: Add default config for `yiisoft/config` plugin (@Tigrov)
- Bug #550: Relation query should be created by related class, not primary model class (@batyrmastyr)
- Bug #558: Fix `SoftDelete` with initiated custom date (@Tigrov)
- Bug #561: Fix `ActiveRecordInterface::upsert()` with `$updateProperties = false` (@Tigrov)
- Bug #562: Fix `ActiveRecordInterface::upsert()` to prioritize passed associative values during updates (@Tigrov)
- Bug #567: Fix properties with hooks (@Tigrov)

## 1.0.2 March 11, 2026

- Bug #544: Revert changes from #538 related to create model without a constructor (@Tigrov)

## 1.0.1 February 28, 2026

- Enh #532, #533: Remove unnecessary files from Composer package (@mspirkov)
- Enh #538: It is now possible to instantiate AR model with constructor (@Tigrov, @olegbaturin)
- Bug #527: Fix PHPDoc tags `@see` (@mspirkov)
- Bug #538: Remove `Closure` type from parameter `$modelClass` of `EventsTrait::query()` method (@Tigrov)

## 1.0.0 December 09, 2025

- Initial release.
