<?php

declare(strict_types=1);

namespace G\Orm\Hydrator\Type;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use G\Orm\Exception\OrmException;

/**
 * Reference converter for DateTimeImmutable properties.
 *
 * Persists the value as a temporal literal of the engine, in the default time
 * zone of PHP: a date-time column carries no zone, so every value is converted
 * to that one before being written and is read back in it. Fractions of a
 * second are not stored. A string that is not a date (empty and relative ones
 * included) surfaces as a typed OrmException.
 */
final class DateTimeImmutableConverter implements ValueConverterInterface
{
    /** Every temporal literal starts with a digit; "now" or "" are not dates. */
    private const TEMPORAL_PATTERN = '/^\s*\d/';

    public function __construct(
        private readonly string $format = 'Y-m-d H:i:s',
    ) {
    }

    /**
     * Render a date in the default time zone of PHP.
     *
     * @internal
     */
    public static function format(DateTimeInterface $value, string $format): string
    {
        return DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format($format);
    }

    public function toDatabase(mixed $value): mixed
    {
        // Any DateTimeInterface (a mutable DateTime assigned to a property
        // typed with the interface included).
        return $value instanceof DateTimeInterface ? self::format($value, $this->format) : $value;
    }

    public function fromDatabase(mixed $value): mixed
    {
        if (!is_string($value)) {
            // Null (a nullable column) and already-rich values pass through.
            return $value;
        }

        if (preg_match(self::TEMPORAL_PATTERN, $value) !== 1) {
            throw OrmException::invalidTemporalValue($value);
        }

        try {
            return new DateTimeImmutable($value);
        } catch (DateMalformedStringException $exception) {
            throw OrmException::invalidTemporalValue($value, $exception);
        }
    }
}
