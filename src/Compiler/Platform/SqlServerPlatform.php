<?php

declare(strict_types=1);

namespace G\Orm\Compiler\Platform;

use G\Orm\Exception\QueryException;

/**
 * SQL Server dialect: bracket identifier quoting (the idiomatic T-SQL form,
 * with embedded closing brackets doubled).
 *
 * Regular-expression predicates are rejected at compile time. REGEXP_LIKE()
 * only exists on SQL Server 2025+ and Azure SQL; emitting it would compile
 * fine here and explode at runtime on the 2019/2022 estates still in
 * production. Fail-fast rule: a loud QueryException at the call site beats a
 * silent structural syntax failure on the server. Targets running a build
 * with native regex support can reach it explicitly through whereRaw().
 */
final class SqlServerPlatform extends AbstractPlatform
{
    protected const string OPENING_QUOTE = '[';
    protected const string CLOSING_QUOTE = ']';

    /**
     * With a space instead of the "T", a DATETIME column would read the month
     * and the day according to the language of the login.
     */
    protected const string DATE_TIME_FORMAT = 'Y-m-d\TH:i:s';
    /**
     * Platform name used in compile-time rejection messages.
     */
    private const PLATFORM_NAME = 'sqlsrv';

    public function compileRegexp(string $column, string $placeholder): string
    {
        throw QueryException::unsupportedOperator('REGEXP', self::PLATFORM_NAME);
    }

    public function compileNotRegexp(string $column, string $placeholder): string
    {
        throw QueryException::unsupportedOperator('NOT REGEXP', self::PLATFORM_NAME);
    }

    /**
     * T-SQL has no LIMIT: rows are limited with OFFSET ... FETCH, which only
     * exists as a suffix of ORDER BY. An unordered statement gets the neutral
     * "ORDER BY (SELECT NULL)" so the clause stays valid.
     */
    public function compileLimitOffset(?int $limit, ?int $offset, bool $ordered): string
    {
        if ($limit === null && $offset === null) {
            return '';
        }

        if ($limit === 0) {
            // FETCH refuses zero rows: skip every row instead.
            return ($ordered ? '' : ' ORDER BY (SELECT NULL)')
                . ' OFFSET ' . PHP_INT_MAX . ' ROWS FETCH NEXT 1 ROWS ONLY';
        }
        $sql = ($ordered ? '' : ' ORDER BY (SELECT NULL)') . ' OFFSET ' . ($offset ?? 0) . ' ROWS';

        if ($limit !== null) {
            $sql .= ' FETCH NEXT ' . $limit . ' ROWS ONLY';
        }

        return $sql;
    }

    /**
     * OUTPUT goes through a table variable, the only form a table with
     * triggers accepts. SCOPE_IDENTITY() would miss non-identity defaults.
     */
    public function compileInsert(string $table, array $columns, ?string $generatedKey = null): string
    {
        if ($generatedKey === null) {
            return parent::compileInsert($table, $columns);
        }

        $output = ' OUTPUT INSERTED.' . $generatedKey . ' INTO @generated';

        return 'SET NOCOUNT ON; DECLARE @generated TABLE (id NVARCHAR(4000)); '
            . 'INSERT INTO ' . $table . $this->compileInsertValues($columns, $output) . '; '
            . 'SELECT id FROM @generated; SET NOCOUNT OFF';
    }
}
