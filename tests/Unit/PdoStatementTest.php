<?php

declare(strict_types=1);

namespace G\Orm\Tests\Unit;

use G\Orm\Contract\Driver\ResultInterface;
use G\Orm\Driver\Pdo\PdoConnection;
use G\Orm\Driver\Pdo\PdoResult;
use G\Orm\Driver\Pdo\PdoStatement;
use G\Orm\Exception\QueryException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The PDO prepared-statement wrapper: per-value binding with PHP-to-PDO type
 * inference, bulk execute() parameters, the mutual exclusion between the two
 * binding strategies, and execution-failure translation.
 */
#[CoversClass(PdoConnection::class)]
#[CoversClass(PdoStatement::class)]
#[CoversClass(PdoResult::class)]
final class PdoStatementTest extends TestCase
{
    private function connection(): PdoConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (i INTEGER, b INTEGER, n TEXT, s TEXT NOT NULL)');

        return new PdoConnection($pdo);
    }

    public function testIndividualBindingInfersPdoTypesAcrossPhpValues(): void
    {
        $connection = $this->connection();

        // One placeholder per inferred type: int, bool, null and string.
        $connection->prepare('INSERT INTO t (i, b, n, s) VALUES (?, ?, ?, ?)')
            ->bind(1, 42)
            ->bind(2, true)
            ->bind(3, null)
            ->bind(4, 'hello')
            ->execute();

        $rows = $connection->prepare('SELECT i, b, n, s FROM t')->execute()->fetchAll();

        self::assertSame([['i' => 42, 'b' => 1, 'n' => null, 's' => 'hello']], $rows);
    }

    public function testBulkExecuteParametersBindPositionally(): void
    {
        $connection = $this->connection();

        $result = $connection->prepare('INSERT INTO t (i, s) VALUES (?, ?)')
            ->execute([7, 'bulk']);

        self::assertInstanceOf(ResultInterface::class, $result);
        self::assertSame(1, $result->rowCount());

        $rows = $connection->prepare('SELECT i, s FROM t')->execute()->fetchAll();
        self::assertSame([['i' => 7, 's' => 'bulk']], $rows);
    }

    /**
     * The bulk path must never delegate binding to PDOStatement::execute(),
     * which types everything PARAM_STR: false would land as '' (a TEXT in
     * SQLite's affinity rules) instead of 0. Each value travels with its
     * inferred PDO type, exactly like the bind() path.
     */
    public function testBulkExecuteBindsEachValueWithItsInferredType(): void
    {
        $connection = $this->connection();

        $connection->prepare('INSERT INTO t (i, b, n, s) VALUES (?, ?, ?, ?)')
            ->execute([42, false, null, 'typed']);

        $rows = $connection
            ->prepare('SELECT b, typeof(i) AS ti, typeof(b) AS tb, typeof(n) AS tn FROM t')
            ->execute()
            ->fetchAll();

        self::assertSame(
            [['b' => 0, 'ti' => 'integer', 'tb' => 'integer', 'tn' => 'null']],
            $rows
        );
    }

    public function testMixingBindAndExecuteParametersIsRejected(): void
    {
        $statement = $this->connection()
            ->prepare('INSERT INTO t (i, s) VALUES (?, ?)')
            ->bind(1, 1);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Do not mix bind() and execute($params)');

        $statement->execute([1, 'oops']);
    }

    public function testFailedExecutionIsTranslatedToQueryException(): void
    {
        // The NOT NULL column "s" is left null, so the driver rejects the row
        // at execution time; the PDOException must surface as a QueryException.
        $statement = $this->connection()->prepare('INSERT INTO t (i, s) VALUES (?, ?)');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unable to execute statement');

        $statement->execute([1, null]);
    }

    public function testRichValuesAreReducedToTheirDatabaseForm(): void
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'text';
            }
        };
        $values = [
            [1234567890.123456, '1234567890.123456'],
            [0.1, '0.1'],
            [5.0, '5'],
            [\G\Orm\Tests\Fixture\Status::cases()[0], \G\Orm\Tests\Fixture\Status::cases()[0]->value],
            [new \DateTimeImmutable('2026-03-04 05:06:07'), '2026-03-04 05:06:07'],
            [$stringable, 'text'],
        ];

        foreach ($values as [$value, $expected]) {
            $rows = $this->connection()->prepare('SELECT ? AS v')->execute([$value])->fetchAll();
            self::assertSame([['v' => $expected]], $rows);
        }
    }

    public function testAStreamIsSentWhole(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, "\x00\x01\xff");
        rewind($stream);

        $rows = $this->connection()->prepare('SELECT ? AS v')->execute([$stream])->fetchAll();

        self::assertSame([['v' => "\x00\x01\xff"]], $rows);
    }

    public function testAnArrayOrAPlainObjectIsRefused(): void
    {
        foreach ([['x'], new \stdClass()] as $value) {
            try {
                $this->connection()->prepare('SELECT ?')->execute([$value]);
                self::fail('The value should have been refused.');
            } catch (QueryException $exception) {
                self::assertStringContainsString('cannot be bound', $exception->getMessage());
            }
        }
    }
}
