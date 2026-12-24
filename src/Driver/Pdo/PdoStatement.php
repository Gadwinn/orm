<?php

declare(strict_types=1);

namespace G\Orm\Driver\Pdo;

use BackedEnum;
use DateTimeInterface;
use G\Orm\Compiler\Platform\PlatformInterface;
use G\Orm\Compiler\Platform\PostgreSqlPlatform;
use G\Orm\Compiler\Platform\SqlitePlatform;
use G\Orm\Contract\Driver\ResultInterface;
use G\Orm\Contract\Driver\StatementInterface;
use G\Orm\Exception\QueryException;
use G\Orm\Hydrator\Type\DateTimeImmutableConverter;
use PDO;
use PDOException;
use Stringable;

/**
 * PDO-backed prepared statement wrapping a native \PDOStatement.
 *
 * Values may be bound individually with bind() (PDO type inferred from the
 * PHP value) or supplied in bulk at execute() time. Positional bindings use
 * 1-based integer placeholders for bind() and a 0-based list for execute(),
 * matching PDO's own conventions; named bindings use string placeholders.
 * Both paths bind each value with its inferred PDO type - the bulk path never
 * falls back to PDO's everything-is-a-string default. Backed enums, dates and
 * Stringable objects are reduced to their database form, a stream is sent as
 * a binary value, and anything else (array, plain object) is refused.
 *
 * Bind OR Execute rule: choose one binding style per statement. Either chain
 * bind() and then call execute() with no arguments, or pass the full set of
 * parameters to execute(); never mix the two. Mixing is rejected to avoid
 * partially-bound statements with undefined behaviour.
 */
final class PdoStatement implements StatementInterface
{
    private bool $hasBoundValues = false;

    public function __construct(
        private readonly \PDOStatement $statement,
        private readonly PlatformInterface $platform = new SqlitePlatform(),
    ) {
    }

    public function bind(string|int $param, mixed $value): self
    {
        try {
            $this->bindTyped($param, $value);
        } catch (PDOException $exception) {
            throw new QueryException(
                'Unable to bind parameter: ' . $exception->getMessage(),
                0,
                $exception
            );
        }

        $this->hasBoundValues = true;

        return $this;
    }

    public function execute(array $params = []): ResultInterface
    {
        if ($params !== [] && $this->hasBoundValues) {
            throw QueryException::mixedBindingStrategies();
        }

        try {
            // Never delegate the binding to PDOStatement::execute($params):
            // it binds everything as PARAM_STR, silently turning false into ''
            // and null/int into strings on strict engines. Each value is bound
            // individually with its inferred PDO type instead.
            foreach ($params as $key => $value) {
                $param = is_int($key) ? $key + 1 : $key;
                $this->bindTyped($param, $value);
            }

            if (!$this->statement->execute()) {
                throw new QueryException('Unable to execute statement.');
            }
        } catch (PDOException $exception) {
            throw new QueryException(
                'Unable to execute statement: ' . $exception->getMessage(),
                0,
                $exception
            );
        }

        return new PdoResult($this->statement);
    }

    private function bindTyped(string|int $param, mixed $value): void
    {
        $value = $this->toScalar($value);
        $this->statement->bindValue($param, $value, $this->pdoType($value));
    }

    /**
     * @return scalar|resource|null
     */
    private function toScalar(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutableConverter::format($value, $this->platform->getDateTimeFormat());
        }

        if (is_float($value) && is_finite($value)) {
            // PDO would cast it with the "precision" setting (14 digits).
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if ($value !== null && !is_scalar($value) && !is_resource($value)) {
            throw QueryException::unsupportedValue($value);
        }

        return $value;
    }

    private function pdoType(mixed $value): int
    {
        return match (true) {
            is_resource($value), is_string($value) && $this->isPostgreSqlBinary($value) => PDO::PARAM_LOB,
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    /**
     * PostgreSQL receives strings as C strings: a NUL byte would silently
     * truncate a bytea value. No text column accepts such bytes anyway.
     */
    private function isPostgreSqlBinary(string $value): bool
    {
        return $this->platform instanceof PostgreSqlPlatform
            && (str_contains($value, "\0") || preg_match('//u', $value) !== 1);
    }
}
