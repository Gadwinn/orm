<?php

declare(strict_types=1);

namespace G\Orm\Tests\Unit;

use G\Orm\Exception\QueryException;
use G\Orm\Query\QueryBuilder;
use G\Orm\Tests\OrmTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
/**
 * Injection-prevention guards on the query builder: operators and sort
 * directions are held to closed whitelists, and every column reaching a clause
 * that cannot be parameterised is validated against the identifier pattern.
 * Raw aggregate HAVING expressions remain reachable through the explicit
 * havingRaw() trusted surface.
 */
#[CoversClass(QueryBuilder::class)]
final class QueryBuilderSecurityTest extends OrmTestCase
{
    public function testRejectsOperatorOutsideTheWhitelist(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsupported SQL operator');

        $this->builder()->from('users')->where('id', 'UNION SELECT', 1);
    }

    public function testRejectsSortDirectionOutsideTheWhitelist(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Invalid sort direction');

        $this->builder()->from('users')->orderBy('id', 'ASC; DROP TABLE users');
    }

    public function testRejectsUnsafeIdentifierInWhere(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsafe SQL identifier');

        $this->builder()->from('users')->where('id); DROP TABLE users; --', '=', 1);
    }

    public function testRejectsUnsafeIdentifierInOrderBy(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsafe SQL identifier');

        $this->builder()->from('users')->orderBy('(SELECT password FROM users)');
    }

    public function testRejectsUnsafeIdentifierInGroupBy(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsafe SQL identifier');

        $this->builder()->from('users')->groupBy('id, name FROM users; --');
    }

    public function testNormalisesLowercaseOperatorToCanonicalSql(): void
    {
        $builder = $this->builder()->from('users')->where('name', 'like', '%ada%');

        self::assertSame('SELECT * FROM users WHERE name LIKE ?', $builder->toSql());
        self::assertSame(['%ada%'], $builder->getBindings());
    }

    public function testQualifiedIdentifierIsAccepted(): void
    {
        $builder = $this->builder()
            ->from('users u')
            ->where('u.id', '=', 1)
            ->orderBy('u.name', 'DESC');

        self::assertSame('SELECT * FROM users u WHERE u.id = ? ORDER BY u.name DESC', $builder->toSql());
        self::assertSame([1], $builder->getBindings());
    }

    public function testRejectsNativeFunctionInStandardOrderBy(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsafe SQL identifier');

        $this->builder()->from('users')->orderBy('LOWER(name)', 'DESC');
    }

    public function testRegexpOperatorIsAcceptedOnTheInlineForm(): void
    {
        $builder = $this->builder()->from('users')->where('email', 'REGEXP', '^[a-z]+@');

        self::assertSame('SELECT * FROM users WHERE email REGEXP ?', $builder->toSql());
        self::assertSame(['^[a-z]+@'], $builder->getBindings());
    }

    public function testHavingRawCarriesTrustedAggregateExpression(): void
    {
        $builder = $this->builder()
            ->select('customer_id')
            ->from('orders')
            ->groupBy('customer_id')
            ->havingRaw('COUNT(*) > ?', [5]);

        self::assertSame(
            'SELECT customer_id FROM orders GROUP BY customer_id HAVING (COUNT(*) > ?)',
            $builder->toSql()
        );
        self::assertSame([5], $builder->getBindings());
    }

    public function testWhereRawCarriesNativeFunctionWithBindings(): void
    {
        $builder = $this->builder()
            ->from('users')
            ->where('active', '=', 1)
            ->whereRaw('LOWER(email) = ?', ['ada@example.com']);

        self::assertSame(
            'SELECT * FROM users WHERE active = ? AND (LOWER(email) = ?)',
            $builder->toSql()
        );
        self::assertSame([1, 'ada@example.com'], $builder->getBindings());
    }

    public function testWhereRawCarriesJsonPathLookup(): void
    {
        $builder = $this->builder()
            ->from('users')
            ->whereRaw("JSON_EXTRACT(meta, '$.tier') = ?", ['gold']);

        self::assertSame(
            "SELECT * FROM users WHERE (JSON_EXTRACT(meta, '\$.tier') = ?)",
            $builder->toSql()
        );
        self::assertSame(['gold'], $builder->getBindings());
    }

    public function testRejectsBlankRawExpressions(): void
    {
        $cases = [
            'whereRaw' => fn (QueryBuilder $builder): QueryBuilder => $builder->whereRaw('   '),
            'havingRaw' => fn (QueryBuilder $builder): QueryBuilder => $builder->havingRaw(''),
            'orderByRaw' => fn (QueryBuilder $builder): QueryBuilder => $builder->orderByRaw(' '),
            'groupByRaw' => fn (QueryBuilder $builder): QueryBuilder => $builder->groupByRaw('y', ''),
        ];

        foreach ($cases as $method => $case) {
            try {
                $case($this->builder()->from('users'));
                self::fail(sprintf('Expected %s() to reject a blank expression.', $method));
            } catch (QueryException $exception) {
                self::assertStringContainsString('must not be empty', $exception->getMessage());
            }
        }
    }

    public function testOrderByRawAndGroupByRawEmitNativeExpressionsVerbatim(): void
    {
        $builder = $this->builder()
            ->select('YEAR(created_at) AS y')
            ->from('orders')
            ->groupByRaw('YEAR(created_at)')
            ->orderByRaw('LOWER(status) DESC');

        self::assertSame(
            'SELECT YEAR(created_at) AS y FROM orders GROUP BY YEAR(created_at) ORDER BY LOWER(status) DESC',
            $builder->toSql()
        );
        self::assertSame([], $builder->getBindings());
    }

    private function builder(): QueryBuilder
    {
        return new QueryBuilder($this->compiler, $this->connection);
    }

    public function testRejectsUnsafeColumnNameInInsertValues(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsafe SQL identifier');

        // Typical mass-assignment input: the array keys come from a submitted form.
        $this->builder()->insert('users')->values(['name' => 'Ada', 'role) VALUES (1, 2); --' => 'x']);
    }

    public function testRejectsUnsafeColumnNameInUpdateSet(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsafe SQL identifier');

        $this->builder()->update('users')->set("name = 'x', is_admin", 1);
    }

    public function testAcceptsPlainColumnNamesInAssignments(): void
    {
        $insert = $this->builder()->insert('users')->values(['name' => 'Ada', 'email' => 'a@b.c']);
        $update = $this->builder()->update('users')->set('name', 'Ada')->set(['email' => 'a@b.c']);

        self::assertSame('INSERT INTO users (name, email) VALUES (?, ?)', $insert->toSql());
        self::assertSame('UPDATE users SET name = ?, email = ?', $update->toSql());
    }

    /**
     * Dropping one of these clauses in silence would write more rows than
     * asked.
     */
    public function testAWriteRefusesTheClausesItCannotCarry(): void
    {
        $delete = fn (): QueryBuilder => $this->builder()->from('logs')->delete();
        $update = fn (): QueryBuilder => $this->builder()->update('logs')->set('a', 1);
        $insert = fn (): QueryBuilder => $this->builder()->insert('logs')->values('a', 1);

        $refused = [
            'DELETE LIMIT' => $delete()->limit(2),
            'DELETE ORDER BY' => $delete()->orderBy('id'),
            'DELETE JOIN' => $delete()->join('users', 'users.id = logs.user_id'),
            'DELETE VALUES/SET' => $delete()->set('a', 1),
            'UPDATE LIMIT' => $update()->limit(2),
            'UPDATE OFFSET' => $update()->offset(2),
            'UPDATE JOIN' => $update()->join('users', 'users.id = logs.user_id'),
            'UPDATE GROUP BY' => $update()->groupBy('id'),
            'UPDATE HAVING' => $update()->havingRaw('COUNT(*) > 1'),
            'INSERT WHERE' => $insert()->whereRaw('1 = 1'),
            'SELECT VALUES/SET' => $this->builder()->from('logs')->set('a', 1),
        ];

        foreach ($refused as $label => $builder) {
            [$statement, $clause] = explode(' ', $label, 2);

            try {
                $builder->toSql();
                self::fail($label . ' should have been refused.');
            } catch (QueryException $exception) {
                self::assertSame(
                    sprintf('%s does not support the %s clause.', $statement, $clause),
                    $exception->getMessage()
                );
            }
        }
    }

    public function testADeleteTargetsASingleTable(): void
    {
        $this->expectException(QueryException::class);

        $this->builder()->from('logs', 'users')->delete()->toSql();
    }

    public function testAnOrInsideARawExpressionStaysInsideIt(): void
    {
        $builder = $this->builder()->from('docs')->whereRaw('kind = ? OR kind = ?', ['a', 'b']);
        $builder->where('owner', '=', 1);

        self::assertSame('SELECT * FROM docs WHERE (kind = ? OR kind = ?) AND owner = ?', $builder->toSql());
    }

    public function testBetweenTakesExactlyTwoValues(): void
    {
        foreach ([[1], [1, 2, 3], [], 1] as $value) {
            try {
                $this->builder()->from('docs')->where('id', 'BETWEEN', $value);
                self::fail('BETWEEN should have refused the value.');
            } catch (QueryException $exception) {
                self::assertStringContainsString('exactly two', $exception->getMessage());
            }
        }

        self::assertSame(
            [1, 2],
            $this->builder()->from('docs')->where('id', 'BETWEEN', ['min' => 1, 'max' => 2])->getBindings()
        );
    }

    public function testAKeyedListIsBoundByPosition(): void
    {
        $builder = $this->builder()->from('docs');
        $builder->where('id')->in(['x' => 1, 'y' => 2]);

        self::assertSame([1, 2], $builder->getBindings());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dataUnsafeTables(): array
    {
        return [
            'second statement' => ['users; DROP TABLE logs'],
            'union' => ['users UNION SELECT secret FROM logs'],
            'subquery' => ['(SELECT 1) t'],
            'comment' => ['users --'],
            'closed quote' => ['`users` x` y'],
            'column list' => ['users (id)'],
            'line feed at the end' => ["users u\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('dataUnsafeTables')]
    public function testRejectsUnsafeTableEverywhere(string $table): void
    {
        $calls = [
            static fn (QueryBuilder $builder) => $builder->from($table),
            static fn (QueryBuilder $builder) => $builder->from('users', $table),
            static fn (QueryBuilder $builder) => $builder->insert($table),
            static fn (QueryBuilder $builder) => $builder->update($table),
            static fn (QueryBuilder $builder) => $builder->from('users')->leftJoin($table, 'a = b'),
        ];

        foreach ($calls as $call) {
            try {
                $call($this->builder());
                $this->fail('Accepted: ' . $table);
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Unsafe SQL table', $exception->getMessage());
            }
        }
    }

    public function testAcceptsQualifiedQuotedAndAliasedTables(): void
    {
        foreach (['users', 'users u', 'shop.users AS u', '"order"', '`my table` t', '[db].[dbo].[order] o'] as $table) {
            $this->assertStringContainsString(' FROM ' . $table, $this->builder()->from($table)->toSql());
        }
    }
}
