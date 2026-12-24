<?php

declare(strict_types=1);

namespace G\Orm\Repository;

use G\Orm\Compiler\SqlCompilerInterface;
use G\Orm\Contract\Driver\ConnectionInterface;
use G\Orm\Contract\HydratorInterface;
use G\Orm\Contract\MetadataReaderInterface;
use G\Orm\Contract\QueryBuilderInterface;
use G\Orm\Contract\RepositoryInterface;
use G\Orm\Contract\UnitOfWorkInterface;
use G\Orm\Exception\QueryException;
use G\Orm\Query\QueryBuilder;

/**
 * Generic, entity-typed repository.
 *
 * Lookups by primary key consult the identity map before issuing SQL so a row
 * is represented by a single instance for the lifetime of the Unit Of Work.
 * Every hydrated row is registered with the Unit Of Work, which seeds the
 * identity map and captures the original-state snapshot. Persistence is
 * delegated wholesale to the Unit Of Work; the repository never emits write
 * SQL on its own.
 *
 * Custom repositories extend this class so they inherit the constructor and
 * can be auto-wired by the DbManager.
 *
 * @template T of object
 *
 * @implements RepositoryInterface<T>
 */
class Repository implements RepositoryInterface
{
    /**
     * @param class-string<T> $entityClass
     */
    public function __construct(
        private readonly string $entityClass,
        private readonly ConnectionInterface $connection,
        private readonly SqlCompilerInterface $compiler,
        private readonly MetadataReaderInterface $metadata,
        private readonly HydratorInterface $hydrator,
        private readonly UnitOfWorkInterface $unitOfWork,
    ) {
    }

    public function find(int|string|array $id): ?object
    {
        $criteria = $this->identifierCriteria($id);
        if ($criteria === null) {
            return null;
        }

        $known = $this->unitOfWork->identityMap()->get(
            $this->entityClass,
            count($criteria) === 1 ? (string) reset($criteria) : $criteria
        );
        if ($known !== null && !$this->unitOfWork->isPartial($known)) {
            return $known;
        }

        return $this->loadOne($criteria);
    }

    public function findAll(): array
    {
        return $this->loadAll($this->query()->get());
    }

    public function findBy(array $criteria): array
    {
        return $this->loadAll($this->applyCriteria($this->query(), $criteria)->get());
    }

    public function findOneBy(array $criteria): ?object
    {
        return $this->loadOne($criteria);
    }

    public function query(): QueryBuilderInterface
    {
        $builder = new QueryBuilder(
            $this->compiler,
            $this->connection,
            $this->metadata,
            $this->unitOfWork,
        );

        return $builder->from($this->entityClass);
    }

    public function save(object $entity): void
    {
        $this->unitOfWork->persist($entity);
        $this->unitOfWork->flush();
    }

    public function remove(object $entity): void
    {
        $this->unitOfWork->remove($entity);
        $this->unitOfWork->flush();
    }

    /**
     * Build the column => value map of a primary key lookup, or null when no
     * row can have that key.
     *
     * The array often comes straight from a request ("?id[name]=admin"): it
     * must name the key columns and nothing else, or it would search the
     * table on a column of the visitor's choice.
     *
     * @param int|string|array<string, scalar> $id
     *
     * @return array<string, scalar>|null
     *
     * @throws QueryException
     */
    private function identifierCriteria(int|string|array $id): ?array
    {
        $schema = $this->metadata->getSchemaFor($this->entityClass);

        $columns = [];
        foreach ($schema->getPrimaryKeyFields() as $field) {
            $columns[] = $schema->getProperty($field)?->getColumnName() ?? $field;
        }

        if (!is_array($id) && count($columns) === 1) {
            $id = [$columns[0] => $id];
        }

        if (!is_array($id) || count($id) !== count($columns) || array_diff($columns, array_keys($id)) !== []) {
            throw QueryException::invalidIdentifier($this->entityClass, $columns);
        }

        $criteria = [];
        foreach ($columns as $column) {
            $value = $this->hydrator->toColumnValue($this->entityClass, $column, $id[$column]);
            if (!is_scalar($value)) {
                return null;
            }

            $criteria[$column] = $value;
        }

        return $criteria;
    }

    /**
     * @param array<string, mixed> $criteria
     */
    private function applyCriteria(QueryBuilderInterface $builder, array $criteria): QueryBuilderInterface
    {
        foreach ($criteria as $column => $value) {
            if ($value === null) {
                $builder->where($column, 'IS NULL');

                continue;
            }

            $values = [];
            foreach (is_array($value) ? $value : [$value] as $item) {
                $item = $this->hydrator->toColumnValue($this->entityClass, $column, $item);
                if ($item !== null) {
                    $values[] = $item;
                }
            }

            // An empty list matches no row.
            count($values) === 1
                ? $builder->where($column, '=', $values[0])
                : $builder->where($column, 'IN', $values);
        }

        return $builder;
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @return T|null
     */
    private function loadOne(array $criteria): ?object
    {
        $row = $this->applyCriteria($this->query(), $criteria)->first();

        return $row === null ? null : $this->unitOfWork->load($this->entityClass, $row);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<T>
     */
    private function loadAll(array $rows): array
    {
        $entities = [];
        foreach ($rows as $row) {
            $entities[] = $this->unitOfWork->load($this->entityClass, $row);
        }

        return $entities;
    }
}
