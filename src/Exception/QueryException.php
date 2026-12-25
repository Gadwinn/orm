<?php

declare(strict_types=1);

namespace G\Orm\Exception;

use RuntimeException;

/**
 * Thrown when preparing or executing a statement fails (invalid SQL, binding
 * mismatch, constraint violation surfaced at execution time, ...).
 *
 * Prefer the named static constructors over plain instantiation so messages
 * stay consistent across the package.
 */
final class QueryException extends RuntimeException implements OrmExceptionInterface
{
    /**
     * A single statement mixed element-by-element bind() calls with an
     * array of parameters passed to execute().
     */
    public static function mixedBindingStrategies(): self
    {
        return new self(
            'Do not mix bind() and execute($params) on the same statement: '
            . 'either bind values individually or pass them all to execute().'
        );
    }

    /**
     * A clause was set on a statement that cannot carry it. Ignoring it would
     * silently widen the write (a DELETE losing its LIMIT, for instance).
     */
    public static function unsupportedClause(string $statement, string $clause): self
    {
        return new self(sprintf('%s does not support the %s clause.', $statement, $clause));
    }

    /**
     * The lookup value does not name every primary key column, and nothing
     * else.
     *
     * @param class-string $entityClass
     * @param list<string> $columns
     */
    public static function invalidIdentifier(string $entityClass, array $columns): self
    {
        return new self(
            sprintf(
                'The primary key of %s must be given as exactly: %s.',
                $entityClass,
                implode(', ', $columns)
            )
        );
    }

    /**
     * A bound value has no database representation (array, plain object).
     */
    public static function unsupportedValue(mixed $value): self
    {
        return new self(sprintf('A value of type %s cannot be bound to a statement.', get_debug_type($value)));
    }

    /**
     * An INSERT left the primary key to the database, which did not report
     * the value it generated.
     */
    public static function missingGeneratedKey(string $column): self
    {
        return new self(
            sprintf(
                'The database reported no generated value for "%s"; assign the key before persisting the entity.',
                $column
            )
        );
    }

    /**
     * A whitelisted operator reached a platform whose engine has no reliable
     * native syntax for it. Failing at compile time beats emitting SQL that
     * only breaks once it reaches a production server.
     */
    public static function unsupportedOperator(string $operator, string $platform): self
    {
        return new self(
            sprintf('The %s operator is not supported on the "%s" platform.', $operator, $platform)
        );
    }
}
