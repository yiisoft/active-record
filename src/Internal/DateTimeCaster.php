<?php

declare(strict_types=1);

namespace Yiisoft\ActiveRecord\Internal;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Yiisoft\ActiveRecord\PropertyCasterInterface;
use Yiisoft\Db\Constant\ColumnType;
use Yiisoft\Db\Schema\Column\ColumnInterface;
use Yiisoft\Db\Schema\Column\StringColumn;

use function explode;
use function get_debug_type;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function str_pad;
use function substr;

/**
 * @internal
 */
final class DateTimeCaster implements PropertyCasterInterface
{
    /**
     * @param class-string<DateTimeInterface> $targetClass
     */
    public function __construct(
        private readonly string $targetClass,
    ) {}

    public function toPhp(mixed $value): ?DateTimeInterface
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $this->instantiateTarget($value);
        }

        if (is_int($value)) {
            return $this->instantiateTarget(
                (new DateTimeImmutable('@' . $value))->setTimezone(new DateTimeZone('UTC')),
            );
        }

        if (is_float($value)) {
            return $this->instantiateTarget(
                self::fromUnixMicroTimestamp(sprintf('%.6F', $value)),
            );
        }

        if (is_string($value)) {
            if ($value === '') {
                return null;
            }

            if (preg_match('/^-?\d+$/', $value) === 1) {
                return $this->instantiateTarget(
                    (new DateTimeImmutable('@' . $value))->setTimezone(new DateTimeZone('UTC')),
                );
            }

            if (preg_match('/^-?\d+\.\d+$/', $value) === 1) {
                return $this->instantiateTarget(
                    self::fromUnixMicroTimestamp($value),
                );
            }

            return $this->instantiateTarget(new DateTimeImmutable($value));
        }

        throw new InvalidArgumentException(
            sprintf('Cannot cast value of type "%s" to %s.', get_debug_type($value), $this->targetClass),
        );
    }

    public function toDatabase(mixed $value): mixed
    {
        return $value;
    }

    public function toDatabaseForColumn(mixed $value, ColumnInterface $column, bool $forCondition): mixed
    {
        if (!$value instanceof DateTimeInterface) {
            return $value;
        }

        if ($column instanceof StringColumn) {
            if ($column->getType() === ColumnType::DECIMAL) {
                $scale = $column->getScale();

                return $scale === null || $scale <= 0
                    ? $value->format('U')
                    : $value->format('U') . '.' . substr(str_pad($value->format('u'), $scale, '0'), 0, $scale);
            }

            return $value->format(DateTimeInterface::ATOM);
        }

        return $forCondition ? $column->dbTypecast($value) : $value;
    }

    private function instantiateTarget(DateTimeInterface $dateTime): DateTimeInterface
    {
        if ($this->targetClass === DateTimeInterface::class) {
            return DateTimeImmutable::createFromInterface($dateTime);
        }

        if ($dateTime instanceof $this->targetClass) {
            return $dateTime;
        }

        if ($this->targetClass === DateTimeImmutable::class) {
            return DateTimeImmutable::createFromInterface($dateTime);
        }

        /** @var class-string<DateTime|DateTimeImmutable> $targetClass */
        $targetClass = $this->targetClass;

        return new $targetClass($dateTime->format('Y-m-d H:i:s.u'), $dateTime->getTimezone());
    }

    private static function fromUnixMicroTimestamp(string $value): DateTimeImmutable
    {
        [$seconds, $fraction] = explode('.', $value);
        $normalized = $seconds . '.' . substr($fraction, 0, 6);

        /** @var DateTimeImmutable $dateTime */
        $dateTime = DateTimeImmutable::createFromFormat('U.u', $normalized, new DateTimeZone('UTC'));

        return $dateTime->setTimezone(new DateTimeZone('UTC'));
    }
}
