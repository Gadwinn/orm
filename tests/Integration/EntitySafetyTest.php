<?php

declare(strict_types=1);

namespace G\Orm\Tests\Integration;

use DateTimeImmutable;
use G\Orm\Core\UnitOfWork;
use G\Orm\Exception\OrmException;
use G\Orm\Exception\QueryException;
use G\Orm\Hydrator\Hydrator;
use G\Orm\Query\QueryBuilder;
use G\Orm\Repository\Repository;
use G\Orm\Tests\Fixture\Review;
use G\Orm\Tests\Fixture\Status;
use G\Orm\Tests\Fixture\Order;
use G\Orm\Tests\Fixture\Token;
use G\Orm\Tests\Fixture\User;
use G\Orm\Tests\Fixture\UserRole;
use G\Orm\Tests\OrmTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * An entity is written to its own row or not at all, and a lookup only returns
 * the rows it names, whatever the type of the value.
 */
#[CoversClass(UnitOfWork::class)]
#[CoversClass(Repository::class)]
#[CoversClass(Hydrator::class)]
#[CoversClass(QueryBuilder::class)]
final class EntitySafetyTest extends OrmTestCase
{
    protected function migrate(): void
    {
        parent::migrate();

        $this->pdo->exec(
            "CREATE TABLE tokens (
                id TEXT PRIMARY KEY DEFAULT ('t-' || lower(hex(randomblob(8)))),
                apiKey TEXT,
                status TEXT,
                uses INTEGER,
                expires_at TEXT
            )"
        );
        $this->pdo->exec('CREATE TABLE reviews (id INTEGER PRIMARY KEY, author_id INTEGER, reviewer_id INTEGER)');
        $this->pdo->exec("INSERT INTO users (name, email) VALUES ('Ada', 'ada@x.io'), ('Bob', 'bob@x.io')");
        $this->pdo->exec("INSERT INTO user_roles VALUES (1, 1, 'a'), (1, 2, 'b'), (2, 1, 'c')");
    }

    public function testAModifiedPrimaryKeyNeverWritesAnotherRow(): void
    {
        foreach (['update', 'key only', 'delete'] as $case) {
            $user = $this->manager->repository(User::class)->find(1);
            self::assertNotNull($user);
            $user->id = 2;

            if ($case === 'update') {
                $user->name = 'Mallory';
            }

            if ($case === 'delete') {
                $this->manager->remove($user);
            }

            try {
                $this->manager->flush();
                self::fail('The flush should have been refused: ' . $case);
            } catch (OrmException $exception) {
                self::assertStringContainsString('primary key', $exception->getMessage());
            }

            $this->manager->reset();
        }

        self::assertSame(
            [['name' => 'Ada'], ['name' => 'Bob']],
            $this->manager->query('SELECT name FROM users ORDER BY id')
        );
    }

    public function testFindOnlyAcceptsTheColumnsOfTheKey(): void
    {
        $users = $this->manager->repository(User::class);
        $roles = $this->manager->repository(UserRole::class);

        self::assertSame('Ada', $users->find(['id' => 1])?->name);
        self::assertNotNull($roles->find(['role_id' => 2, 'user_id' => 1]));

        $lookups = [
            fn () => $users->find([]),
            fn () => $users->find(['name' => 'Ada']),
            fn () => $users->find(['id' => 1, 'name' => 'Ada']),
            fn () => $roles->find(1),
            fn () => $roles->find(['user_id' => 1]),
        ];

        foreach ($lookups as $index => $lookup) {
            try {
                $lookup();
                self::fail('Lookup ' . $index . ' should have been refused.');
            } catch (QueryException $exception) {
                self::assertStringContainsString('primary key', $exception->getMessage());
            }
        }
    }

    public function testAnIdentifierOfTheWrongTypeMatchesNothing(): void
    {
        $users = $this->manager->repository(User::class);

        self::assertSame($users->find(1), $users->find('1'));
        self::assertNull($users->find('1abc'));
        self::assertNull($users->find(''));
        self::assertNull($users->find('99999999999999999999'));
    }

    public function testCriteriaFollowTheTypeOfTheProperty(): void
    {
        $this->pdo->exec(
            "INSERT INTO tokens VALUES
                ('a', 'abcSECRET', 'published', 3, '2026-03-04 05:06:07'),
                ('b', '0', 'draft', 0, NULL)"
        );

        self::assertSame(['b'], $this->tokenIds(['apiKey' => 0]));
        self::assertSame([], $this->tokenIds(['apiKey' => true]));
        self::assertSame(['a'], $this->tokenIds(['status' => Status::Published]));
        self::assertSame(['a'], $this->tokenIds(['expires_at' => new DateTimeImmutable('2026-03-04 05:06:07')]));
        self::assertSame(['a'], $this->tokenIds(['uses' => '3']));
        self::assertSame([], $this->tokenIds(['uses' => '3 OR 1=1']));
        self::assertSame(['a'], $this->tokenIds(['uses' => ['3', 'x', ['y'], null]]));
        self::assertSame([], $this->tokenIds(['uses' => []]));
        self::assertSame(['b'], $this->tokenIds(['expires_at' => null]));
    }

    public function testAKeyGeneratedByADefaultIsReadBack(): void
    {
        // Moves last_insert_rowid() away from the row of the token.
        $this->pdo->exec("INSERT INTO addresses (id, city) VALUES (41, 'Paris')");

        $token = new Token();
        $token->apiKey = 'k';
        $this->manager->persist($token);
        $this->manager->flush();

        self::assertIsString($token->id);
        self::assertStringStartsWith('t-', $token->id);

        $token->apiKey = 'k2';
        $this->manager->flush();
        self::assertSame([['apiKey' => 'k2']], $this->manager->query('SELECT apiKey FROM tokens'));
    }

    public function testAPartialSelectionIsCompletedOnTheNextLookup(): void
    {
        $this->pdo->exec("INSERT INTO tokens VALUES ('a', 'SECRET', 'published', 3, NULL)");
        $tokens = $this->manager->repository(Token::class);

        $partial = $this->tokenQuery()->select('id', 'status')->getEntities()[0];
        self::assertInstanceOf(Token::class, $partial);
        self::assertTrue($this->manager->unitOfWork()->isPartial($partial));
        self::assertNull($partial->apiKey);

        // Assigned before the column was ever read: the lookup must keep it.
        $partial->uses = 9;

        self::assertSame($partial, $tokens->find('a'));
        self::assertFalse($this->manager->unitOfWork()->isPartial($partial));
        self::assertSame('SECRET', $partial->apiKey);
        self::assertSame(9, $partial->uses);

        $this->manager->flush();
        self::assertSame(
            [['apiKey' => 'SECRET', 'status' => 'published', 'uses' => 9]],
            $this->manager->query('SELECT apiKey, status, uses FROM tokens')
        );
    }

    public function testColumnsAreMatchedWhateverTheirCase(): void
    {
        $token = $this->manager->unitOfWork()->load(Token::class, ['ID' => 'a', 'apikey' => 'k']);

        self::assertSame('a', $token->id);
        self::assertSame('k', $token->apiKey);
    }

    public function testASchemaQualifiedTableIsAliasedByItsName(): void
    {
        $this->pdo->exec("INSERT INTO tokens (id) VALUES ('a')");

        self::assertCount(1, $this->tokenQuery()->getEntities());
    }

    public function testTwoRelationsToTheSameEntityAreAmbiguous(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Several relations');

        $this->manager->repository(Review::class)->query()->join(User::class, 'u');
    }

    public function testATableMayShareItsNameWithAPhpClass(): void
    {
        $this->pdo->exec('CREATE TABLE attribute (id INTEGER)');

        $query = $this->manager->query();
        self::assertInstanceOf(QueryBuilder::class, $query);
        self::assertSame('SELECT * FROM attribute', $query->from('attribute')->toSql());
    }

    private function tokenQuery(): QueryBuilder
    {
        $query = $this->manager->query();
        self::assertInstanceOf(QueryBuilder::class, $query);

        return $query->from(Token::class);
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @return list<string|null>
     */
    private function tokenIds(array $criteria): array
    {
        return array_map(
            static fn (Token $token): ?string => $token->id,
            $this->manager->repository(Token::class)->findBy($criteria)
        );
    }

    public function testATableNamedByAReservedWord(): void
    {
        $this->pdo->exec('CREATE TABLE "order" (id INTEGER PRIMARY KEY, label TEXT, note TEXT)');
        $order = new Order();
        $order->label = 'first';
        $order->note = 'to do';
        $this->manager->persist($order);
        $this->manager->flush();
        $this->manager->unitOfWork()->clear();

        $orders = $this->manager->repository(Order::class);
        self::assertSame('first', $orders->find((int) $order->id)?->label);

        $query = $this->manager->query();
        self::assertInstanceOf(QueryBuilder::class, $query);
        $query->from(Order::class);
        self::assertStringEndsWith(' FROM main."order" t_order', $query->toSql());

        $query->delete()->where('id', '=', $order->id);
        self::assertSame('DELETE FROM main."order" WHERE id = ?', $query->toSql());
        $query->execute();
        self::assertSame(0, $this->countRows('"order"'));
    }

    public function testNullAssignedToAColumnNotReadYetIsKept(): void
    {
        $this->pdo->exec('CREATE TABLE "order" (id INTEGER PRIMARY KEY, label TEXT, note TEXT)');
        $this->pdo->exec("INSERT INTO \"order\" VALUES (7, 'first', 'to do')");
        $query = $this->manager->query();
        self::assertInstanceOf(QueryBuilder::class, $query);
        $order = $query->select('id', 'label')->from(Order::class)->getEntities()[0];
        self::assertInstanceOf(Order::class, $order);
        $order->note = null;

        // A key typed by a user may hold leading zeros.
        self::assertSame($order, $this->manager->repository(Order::class)->find('007'));
        self::assertNull($order->note);

        $this->manager->flush();
        self::assertSame([['note' => null]], $this->manager->query('SELECT note FROM "order"'));
    }
}
