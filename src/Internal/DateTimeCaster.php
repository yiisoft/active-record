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
use Yiisoft\Db\Schema\Column\DoubleColumn;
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

use const STR_PAD_LEFT;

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
                return self::formatSignedUnixDecimal($value, $column->getScale());
            }

            return $value->format('u') === '000000'
                ? $value->format(DateTimeInterface::ATOM)
                : $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($column instanceof DoubleColumn) {
            return (float) self::formatSignedUnixDecimal($value, 6);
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

    private static function formatSignedUnixDecimal(DateTimeInterface $value, ?int $scale): string
    {
        $seconds = (int) $value->format('U');
        $micros = (int) $value->format('u');

        if ($seconds < 0 && $micros > 0) {
            $absSeconds = -$seconds - 1;
            $absMicros = 1_000_000 - $micros;
            $isNegative = true;
        } else {
            $absSeconds = $seconds < 0 ? -$seconds : $seconds;
            $absMicros = $micros;
            $isNegative = $seconds < 0;
        }

        if ($scale === null || $scale <= 0) {
            return ($isNegative && $absSeconds > 0 ? '-' : '') . $absSeconds;
        }

        $frac = substr(
            str_pad(str_pad((string) $absMicros, 6, '0', STR_PAD_LEFT), $scale, '0'),
            0,
            $scale,
        );
        $sign = $isNegative && ($absSeconds > 0 || (int) $frac > 0) ? '-' : '';

        return $sign . $absSeconds . '.' . $frac;
    }

    private static function fromUnixMicroTimestamp(string $value): DateTimeImmutable
    {
        $isNegative = $value[0] === '-';
        $unsigned = $isNegative ? substr($value, 1) : $value;
        [$wholeSeconds, $fraction] = explode('.', $unsigned);
        $micros = (int) str_pad(substr($fraction, 0, 6), 6, '0');

        $baseTimestamp = $isNegative && $wholeSeconds !== '0' ? '-' . $wholeSeconds : $wholeSeconds;
        $dateTime = (new DateTimeImmutable('@' . $baseTimestamp))->setTimezone(new DateTimeZone('UTC'));

        if ($micros === 0) {
            return $dateTime;
        }

        return $dateTime->modify(($isNegative ? '-' : '+') . $micros . ' microseconds');
    }
}
