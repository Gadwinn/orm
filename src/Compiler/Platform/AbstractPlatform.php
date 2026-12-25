<?php

declare(strict_types=1);

namespace G\Orm\Compiler\Platform;

/**
 * Shared identifier-quoting mechanics for every platform.
 *
 * Concrete platforms only declare their delimiters; the splitting of
 * qualified names and the doubling of embedded closing delimiters is
 * identical across engines and lives here once.
 */
abstract class AbstractPlatform implements PlatformInterface
{
    /**
     * Identifier delimiters, defaulting to the SQL-standard double quote.
     * Engines with asymmetric delimiters (SQL Server brackets) or a custom
     * character (MySQL backticks) override the pair.
     */
    protected const string OPENING_QUOTE = '"';
    protected const string CLOSING_QUOTE = '"';

    /**
     * LIMIT value standing for "no limit" on engines that refuse an OFFSET
     * without a LIMIT; null when the engine accepts a lone OFFSET.
     */
    protected const ?string UNLIMITED = null;

    protected const string DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    public function quoteIdentifier(string $identifier): string
    {
        $quoted = array_map(
            static fn (string $part): string => static::OPENING_QUOTE
                . str_replace(static::CLOSING_QUOTE, static::CLOSING_QUOTE . static::CLOSING_QUOTE, $part)
                . static::CLOSING_QUOTE,
            explode('.', $identifier)
        );

        return implode('.', $quoted);
    }

    public function compileLimitOffset(?int $limit, ?int $offset, bool $ordered): string
    {
        $sql = '';

        if ($limit !== null) {
            $sql .= ' LIMIT ' . $limit;
        } elseif ($offset !== null && static::UNLIMITED !== null) {
            $sql .= ' LIMIT ' . static::UNLIMITED;
        }

        if ($offset !== null) {
            $sql .= ' OFFSET ' . $offset;
        }

        return $sql;
    }

    public function compileInsert(string $table, array $columns, ?string $generatedKey = null): string
    {
        return 'INSERT INTO ' . $table . $this->compileInsertValues($columns);
    }

    public function getDateTimeFormat(): string
    {
        return static::DATE_TIME_FORMAT;
    }

    /**
     * @param list<string> $columns
     */
    protected function compileInsertValues(array $columns, string $output = ''): string
    {
        if ($columns === []) {
            return $output . ' DEFAULT VALUES';
        }

        return ' (' . implode(', ', $columns) . ')' . $output
            . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
    }
}
