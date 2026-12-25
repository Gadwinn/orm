<?php

declare(strict_types=1);

namespace G\Orm\Exception;

use RuntimeException;

/**
 * Thrown when a transaction control operation fails (begin, commit, roll
 * back) or is used in an invalid sequence.
 */
final class TransactionException extends RuntimeException implements OrmExceptionInterface
{
    /**
     * An operation failed inside the transaction: committing would persist
     * half of the unit.
     */
    public static function rollbackOnly(): self
    {
        return new self(
            'The transaction was rolled back instead of committed: a nested operation failed inside it.'
        );
    }
}
