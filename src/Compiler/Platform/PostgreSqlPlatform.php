<?php

declare(strict_types=1);

namespace G\Orm\Compiler\Platform;

/**
 * PostgreSQL dialect: SQL-standard double-quote identifier quoting and the
 * native case-insensitive regular-expression match operators (~* / !~*).
 */
final class PostgreSqlPlatform extends AbstractPlatform
{
    /**
     * The offset is what makes a "timestamptz" column store the right instant
     * whatever the time zone of the session; a "timestamp" column ignores it.
     */
    protected const string DATE_TIME_FORMAT = 'Y-m-d H:i:sP';

    /**
     * Architecture note: "~*" is intentionally selected over the
     * case-sensitive "~". MySQL/MariaDB's REGEXP and SQLite's regexp() are
     * case-insensitive by default, so the insensitive variant is the only
     * choice that gives one unified cross-platform matching behaviour: the
     * same builder chain matches the same rows on every engine. Callers who
     * need PostgreSQL's case-sensitive "~" can reach it explicitly through
     * whereRaw().
     */
    public function compileRegexp(string $column, string $placeholder): string
    {
        return $column . ' ~* ' . $placeholder;
    }

    public function compileNotRegexp(string $column, string $placeholder): string
    {
        return $column . ' !~* ' . $placeholder;
    }

    public function compileInsert(string $table, array $columns, ?string $generatedKey = null): string
    {
        return parent::compileInsert($table, $columns)
            . ($generatedKey === null ? '' : ' RETURNING ' . $generatedKey);
    }
}
