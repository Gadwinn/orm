<?php

declare(strict_types=1);

namespace G\Orm\Tests\Integration;

use G\Orm\Core\DbManager;
use G\Orm\Core\UnitOfWork;
use G\Orm\Exception\QueryException;
use G\Orm\Exception\TransactionException;
use G\Orm\Tests\Fixture\User;
use G\Orm\Tests\OrmTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;

/**
 * A failed unit of work is lost as a whole: nothing half-written is committed,
 * nothing stays queued, and the original error is the one reported.
 */
#[CoversClass(DbManager::class)]
#[CoversClass(UnitOfWork::class)]
final class RollbackTest extends OrmTestCase
{
    public function testACaughtInnerFailureStillRollsTheWholeBack(): void
    {
        try {
            $this->manager->transaction(function (): void {
                $this->manager->persist($this->makeUser('Ada', 'ada@x.io'));
                $this->manager->flush();

                try {
                    $this->manager->transaction(static fn () => throw new RuntimeException('inner'));
                } catch (RuntimeException) {
                    // Swallowed by the caller.
                }
            });
            self::fail('The outer transaction should not have been committed.');
        } catch (TransactionException $exception) {
            self::assertStringContainsString('rolled back', $exception->getMessage());
        }

        self::assertFalse($this->pdo->inTransaction());
        self::assertSame(0, $this->countRows('users'));

        // The next transaction starts clean.
        $this->manager->transaction(fn () => $this->manager->persist($this->makeUser('Bob', 'bob@x.io')));
        $this->manager->flush();
        self::assertSame(1, $this->countRows('users'));
    }

    public function testACaughtFlushFailureCannotBeCommitted(): void
    {
        $this->manager->beginTransaction();
        $this->manager->persist($this->makeUser('Ada', 'same@x.io'));
        $this->manager->persist($this->makeUser('Bob', 'same@x.io'));

        try {
            $this->manager->flush();
            self::fail('The duplicate should have been refused.');
        } catch (QueryException) {
            self::assertTrue($this->manager->unitOfWork()->isRollbackOnly());
        }

        // The first INSERT is not replayed.
        $this->manager->flush();
        self::assertSame(1, $this->countRows('users'));

        try {
            $this->manager->commit();
            self::fail('The transaction should not have been committed.');
        } catch (TransactionException) {
            self::assertSame(0, $this->countRows('users'));
        }
    }

    public function testResetRollsBackATransactionLeftOpen(): void
    {
        $this->manager->beginTransaction();
        $this->manager->persist($this->makeUser('Ada', 'ada@x.io'));
        $this->manager->flush();
        $this->manager->persist($this->makeUser('Bob', 'bob@x.io'));

        $this->manager->reset();

        self::assertFalse($this->pdo->inTransaction());
        $this->manager->flush();
        self::assertSame(0, $this->countRows('users'));

        // Harmless when nothing is open.
        $this->manager->reset();
    }

    /**
     * What a lost connection does: the statement fails, then the rollback.
     */
    public function testAFailingRollbackHidesNeitherTheErrorNorTheQueue(): void
    {
        $this->pdo->exec('CREATE TRIGGER t BEFORE INSERT ON users BEGIN SELECT RAISE(ROLLBACK, \'lost\'); END');

        foreach (['flush', 'transaction'] as $case) {
            $user = $this->makeUser('Ada', 'ada@x.io');
            $this->manager->persist($user);

            try {
                $case === 'flush'
                    ? $this->manager->flush()
                    : $this->manager->transaction(fn () => $this->manager->flush());
                self::fail('The insert should have failed.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(QueryException::class, $exception);
                self::assertStringContainsString('lost', $exception->getMessage());
            }

            self::assertFalse($this->manager->unitOfWork()->isManaged($user));
        }
    }

    public function testFindStillWorksAfterAFailure(): void
    {
        $this->manager->persist($this->makeUser('Ada', 'same@x.io'));
        $this->manager->flush();
        $this->manager->persist($this->makeUser('Bob', 'same@x.io'));

        try {
            $this->manager->flush();
            self::fail('The duplicate should have been refused.');
        } catch (QueryException) {
            self::assertSame('Ada', $this->manager->repository(User::class)->find(1)?->name);
        }
    }

    public function testAFlushIsNotCommittedWhenAListenerFailedInItsTransaction(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public ?DbManager $manager = null;

            public function dispatch(object $event): object
            {
                try {
                    $this->manager?->transaction(static fn () => throw new RuntimeException('listener'));
                } catch (RuntimeException) {
                    // Swallowed by the listener.
                }

                return $event;
            }
        };
        $manager = $dispatcher->manager = DbManager::create($this->connection, $dispatcher);
        $manager->persist($this->makeUser('Ada', 'ada@x.io'));

        try {
            $manager->flush();
            self::fail('The flush should not have been committed.');
        } catch (TransactionException) {
            self::assertFalse($this->pdo->inTransaction());
            self::assertSame(0, $this->countRows('users'));
        }
    }
}
