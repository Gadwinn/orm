<?php

declare(strict_types=1);

namespace G\Orm\Hydrator;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use G\Orm\Contract\EntityMetadataInterface;
use G\Orm\Contract\HydratorInterface;
use G\Orm\Contract\MetadataReaderInterface;
use G\Orm\Contract\PropertyMetadataInterface;
use G\Orm\Hydrator\Type\DateTimeImmutableConverter;
use G\Orm\Hydrator\Type\ValueConverterInterface;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use Stringable;

/**
 * Reflection-based hydrator bridging the column world and the entity world.
 *
 * It maps strictly through the entity metadata. Entities are built without
 * invoking their constructor so partial rows never require constructor
 * arguments. Native enums are converted to and from their backing value.
 *
 * PHP 8.3 safety: extraction never reads an uninitialized typed property
 * (it is skipped, i.e. treated as "unknown"), and hydration only writes the
 * properties actually present in the row, so partial selections never touch
 * absent fields. The primary key is always part of the loaded set.
 *
 * Rich types cross the boundary through {@see ValueConverterInterface}
 * converters, resolved by the property's declared (or inferred) type.
 * Conversion happens at extraction as well as at hydration, so snapshots,
 * change diffs and statement bindings all operate on the scalar database
 * form: an equal-but-distinct object instance is never a phantom change, and
 * no reference type is shared between an entity and its snapshot.
 * DateTimeImmutable ships as the built-in converter; additional ones can be
 * registered through the constructor, keyed by type name.
 */
final class Hydrator implements HydratorInterface
{
    private const INTEGER_PATTERN = '/^-?\d+$/D';
    private const LEADING_ZEROS_PATTERN = '/^(-?)0+(?=\d)/';
    private const INT_TYPE = 'int';
    private const STRING_TYPE = 'string';

    /**
     * Converters by property type name, custom registrations taking
     * precedence over the built-in defaults.
     *
     * @var array<string, ValueConverterInterface>
     */
    private readonly array $converters;

    /**
     * @param array<string, ValueConverterInterface> $converters Additional or
     *        overriding converters, keyed by the property type they handle
     *        (e.g. DateTimeImmutable::class).
     */
    public function __construct(
        private readonly MetadataReaderInterface $metadata,
        array $converters = [],
    ) {
        $dates = new DateTimeImmutableConverter();
        $this->converters = $converters + [
            DateTimeImmutable::class => $dates,
            // A property typed with the interface receives a DateTimeImmutable.
            DateTimeInterface::class => $dates,
        ];
    }

    public function hydrate(string $entityClass, array $row, ?array $loadedFields = null): object
    {
        $reflection = new ReflectionClass($entityClass);

        return $this->hydrateInto($reflection, $this->metadata->getSchemaFor($entityClass), $row, $loadedFields);
    }

    public function hydrateAll(string $entityClass, array $rows, ?array $loadedFields = null): array
    {
        $reflection = new ReflectionClass($entityClass);
        $schema = $this->metadata->getSchemaFor($entityClass);

        $entities = [];
        foreach ($rows as $row) {
            $entities[] = $this->hydrateInto($reflection, $schema, $row, $loadedFields);
        }

        return $entities;
    }

    public function extractState(object $entity, ?array $loadedFields = null): array
    {
        $schema = $this->metadata->getSchemaFor($entity::class);
        $reflection = new ReflectionClass($entity);
        $primaryKeyFields = $schema->getPrimaryKeyFields();

        $state = [];
        foreach ($schema->getProperties() as $propertyName => $propertyMetadata) {
            if (!$this->isWanted($propertyName, $loadedFields, $primaryKeyFields)) {
                continue;
            }

            $property = $reflection->getProperty($propertyName);
            if (!$property->isInitialized($entity)) {
                continue;
            }

            $state[$propertyMetadata->getColumnName()] = $this->toDatabaseValue(
                $propertyMetadata,
                $property->getValue($entity),
            );
        }

        return $state;
    }

    public function extractIdentifier(object $entity): int|string|array|null
    {
        $schema = $this->metadata->getSchemaFor($entity::class);
        $reflection = new ReflectionClass($entity);

        $identifier = [];
        foreach ($schema->getPrimaryKeyFields() as $field) {
            $property = $reflection->getProperty($field);
            if (!$property->isInitialized($entity)) {
                return null;
            }

            $value = $this->toDatabaseValue($schema->getProperty($field), $property->getValue($entity));
            if ($value === null || !is_scalar($value)) {
                return null;
            }

            $column = $schema->getProperty($field)?->getColumnName() ?? $field;
            $identifier[$column] = $value;
        }

        if (count($identifier) === 1) {
            $single = reset($identifier);

            return is_int($single) || is_string($single) ? $single : null;
        }

        return $identifier;
    }

    public function toColumnValue(string $entityClass, string $column, mixed $value): mixed
    {
        $property = $this->propertyFor($entityClass, $column);
        if ($property === null) {
            return $value;
        }

        if ($this->converterFor($property) !== null) {
            return $this->toDatabaseValue($property, $value);
        }

        $value = match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof Stringable => (string) $value,
            default => $value,
        };

        $enumClass = $property->getEnumClass();
        $type = $property->getType();
        if ($enumClass !== null) {
            $type = $this->isIntBacked($enumClass) ? self::INT_TYPE : self::STRING_TYPE;
        }

        return match ($type) {
            self::INT_TYPE => $this->toInteger($value),
            self::STRING_TYPE => is_string($value) || is_int($value) || is_float($value) ? (string) $value : null,
            'float' => is_numeric($value) ? (float) $value : null,
            'bool' => is_bool($value) || in_array($value, [0, 1, '0', '1'], true) ? (bool) $value : null,
            default => $value,
        };
    }

    public function missingProperties(string $entityClass, array $row): array
    {
        $missing = [];
        foreach ($this->metadata->getSchemaFor($entityClass)->getProperties() as $name => $property) {
            if ($this->keyOf($property->getColumnName(), $row) === null) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * @param class-string $entityClass
     */
    private function propertyFor(string $entityClass, string $column): ?PropertyMetadataInterface
    {
        foreach ($this->metadata->getSchemaFor($entityClass)->getProperties() as $property) {
            if ($property->getColumnName() === $column) {
                return $property;
            }
        }

        return null;
    }

    private function toInteger(mixed $value): ?int
    {
        if (is_bool($value)) {
            return (int) $value;
        }

        // A float is written without a decimal part when it is an integer.
        $literal = is_int($value) || is_float($value) || is_string($value) ? (string) $value : '';

        // Refused by filter_var(), not by the engines.
        $literal = preg_replace(self::LEADING_ZEROS_PATTERN, '$1', $literal) ?? '';

        return preg_match(self::INTEGER_PATTERN, $literal) === 1
            ? filter_var($literal, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            : null;
    }

    /**
     * The key a column has in a row. Identifiers are not quoted, so an engine
     * may return them in another case (PostgreSQL folds them to lower case).
     *
     * @param array<string, mixed> $row
     */
    private function keyOf(string $column, array $row): ?string
    {
        if (array_key_exists($column, $row)) {
            return $column;
        }

        foreach ($row as $key => $value) {
            if (strcasecmp((string) $key, $column) === 0) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @template T of object
     *
     * @param ReflectionClass<T>   $reflection
     * @param array<string, mixed> $row
     * @param list<string>|null    $loadedFields
     *
     * @return T
     */
    private function hydrateInto(
        ReflectionClass $reflection,
        EntityMetadataInterface $schema,
        array $row,
        ?array $loadedFields
    ): object {
        $entity = $reflection->newInstanceWithoutConstructor();
        $primaryKeyFields = $schema->getPrimaryKeyFields();

        foreach ($schema->getProperties() as $propertyName => $propertyMetadata) {
            if (!$this->isWanted($propertyName, $loadedFields, $primaryKeyFields)) {
                continue;
            }

            $column = $this->keyOf($propertyMetadata->getColumnName(), $row);
            if ($column === null) {
                continue;
            }
            $value = $this->toPhpValue($propertyMetadata, $row[$column]);
            $reflection->getProperty($propertyName)->setValue($entity, $value);
        }

        return $entity;
    }

    /**
     * Whether a property is in the loaded set. The primary key is always
     * considered loaded.
     *
     * @param list<string>|null $loadedFields
     * @param list<string>      $primaryKeyFields
     */
    private function isWanted(string $propertyName, ?array $loadedFields, array $primaryKeyFields): bool
    {
        if ($loadedFields === null) {
            return true;
        }

        return in_array($propertyName, $loadedFields, true)
            || in_array($propertyName, $primaryKeyFields, true);
    }

    /**
     * Convert a raw database value to the property's PHP representation:
     * backed enums first, then any converter registered for the property's
     * type, otherwise the value as-is.
     */
    private function toPhpValue(PropertyMetadataInterface $property, mixed $value): mixed
    {
        $enumClass = $property->getEnumClass();
        if ($enumClass !== null && (is_int($value) || is_string($value))) {
            // Some drivers (pdo_sqlsrv, DECIMAL columns...) return integers as
            // strings, which an int-backed enum refuses.
            if (
                is_string($value)
                && $this->isIntBacked($enumClass)
                && preg_match(self::INTEGER_PATTERN, $value) === 1
            ) {
                $value = (int) $value;
            }

            return $enumClass::from($value);
        }

        $converter = $this->converterFor($property);

        return $converter === null ? $value : $converter->fromDatabase($value);
    }

    /**
     * Convert a PHP property value to its scalar database representation:
     * backed enums first, then any converter registered for the property's
     * type, otherwise the value as-is.
     */
    private function toDatabaseValue(?PropertyMetadataInterface $property, mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        $converter = $property === null ? null : $this->converterFor($property);

        return $converter === null ? $value : $converter->toDatabase($value);
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     */
    private function isIntBacked(string $enumClass): bool
    {
        $backing = (new ReflectionEnum($enumClass))->getBackingType();

        return $backing instanceof ReflectionNamedType && $backing->getName() === self::INT_TYPE;
    }

    private function converterFor(PropertyMetadataInterface $property): ?ValueConverterInterface
    {
        $type = $property->getType();

        return $type === null ? null : ($this->converters[$type] ?? null);
    }
}
