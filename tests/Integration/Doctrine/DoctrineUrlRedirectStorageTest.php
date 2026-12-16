<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Exception;
use Nowo\RoutingKitBundle\Concurrency\StorageWriteLedger;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineUrlRedirectStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Storage\StaleVersionException;
use Nowo\TransactionContract\TransactionRunnerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

#[Group('databases')]
final class DoctrineUrlRedirectStorageTest extends DatabaseTestCase
{
    public function testCrudHitsAndEnabledMap(): void
    {
        $ledger  = new StorageWriteLedger();
        $storage = new DoctrineUrlRedirectStorage($this->connection, new RoutingKitSchema(), $ledger);
        $at      = new DateTimeImmutable('2026-12-16T10:00:00+00:00');

        $old = $storage->save($this->redirect('/Old', '/new', 302)->setCreatedAt($at)->setUpdatedAt($at)->setCreatedBy('ana')->setUpdatedBy('ana')->setNote('legacy'));
        self::assertSame(1, $old->getVersion());
        self::assertStringStartsWith('rd_', (string) $old->getId());
        $storage->save($this->redirect('/off', '/x')->setEnabled(false));

        self::assertSame(['/Old' => ['target' => '/new', 'status' => 302]], $storage->enabledMap());
        self::assertNull($storage->findBySource('/old'), 'Source paths compare exactly.');
        $found = $storage->findBySource('/Old');
        self::assertInstanceOf(UrlRedirect::class, $found);
        self::assertSame('legacy', $found->getNote());
        self::assertSame('ana', $found->getCreatedBy());
        self::assertEquals($at, $found->getCreatedAt());
        self::assertCount(2, $storage->all());
        self::assertNull($storage->findById('missing'));

        $storage->recordHit('/Old', $at);
        $storage->recordHit('/Old', $at);
        $storage->recordHit('/unknown', $at);
        $hit = $storage->findById((string) $old->getId());
        self::assertSame(2, $hit?->getHits());
        self::assertEquals($at, $hit->getLastHitAt());
        self::assertSame(1, $hit->getVersion(), 'Hits never move the optimistic version.');

        $hit->setTargetUrl('/newer');
        self::assertSame(2, $storage->save($hit)->getVersion());
        self::assertSame(2, $storage->findById((string) $old->getId())?->getHits(), 'An edit keeps the hit count.');
        $blind = $storage->save($this->redirect('/Old', '/blind')->setId($old->getId()));
        self::assertSame(3, $blind->getVersion());

        $storage->delete((string) $old->getId());
        $storage->delete('missing');
        self::assertCount(1, $storage->all());
        self::assertSame(5, $ledger->count());
    }

    /**
     * ZLJ-L-3: rows written by hand or by another tool follow the JSON storage rules, or are skipped with a warning.
     */
    public function testEnabledMapNormalisesAndSkipsInvalidRows(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $row = static fn (string $id, string $source, string $target, int $status, bool $enabled = true): array => [
            'id'   => $id, 'source_path' => $source, 'target_url' => $target, 'status_code' => $status, 'enabled' => $enabled,
            'hits' => 0, 'note' => '', 'version' => 1,
        ];
        $types = ['enabled' => Types::BOOLEAN];
        foreach ([
            $row('r1', '/Old-Page/?a=1', '/new', 302),
            $row('r2', '/teapot', '/new', 418),
            $row('r3', '?only=query', '/new', 301),
            $row('r4', '/empty-target', '', 301),
            $row('r5', '/off', '/new', 301, false),
        ] as $data) {
            $this->connection->insert(RoutingKitSchema::REDIRECT_TABLE, $data, $types);
        }

        $map = (new DoctrineUrlRedirectStorage($this->connection, logger: $logger))->enabledMap();

        self::assertSame(['/Old-Page' => ['target' => '/new', 'status' => 302]], $map);
        self::assertCount(3, $logger->messages);
    }

    public function testStaleVersionIsRefused(): void
    {
        $storage = new DoctrineUrlRedirectStorage($this->connection);
        $row     = $storage->save($this->redirect('/old', '/new'));
        $first   = $storage->findById((string) $row->getId());
        $second  = $storage->findById((string) $row->getId());
        self::assertInstanceOf(UrlRedirect::class, $first);
        self::assertInstanceOf(UrlRedirect::class, $second);

        $storage->save($first->setTargetUrl('/first'));

        $this->expectException(StaleVersionException::class);
        try {
            $storage->save($second->setTargetUrl('/second'));
        } finally {
            self::assertSame('/first', $storage->findById((string) $row->getId())?->getTargetUrl());
        }
    }

    public function testDuplicateSourceIsRefused(): void
    {
        $storage = new DoctrineUrlRedirectStorage($this->connection);
        $storage->save($this->redirect('/old', '/new'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A redirect already exists for "/old".');
        $storage->save($this->redirect('/old', '/other'));
    }

    public function testUniqueViolationOfARaceIsADuplicate(): void
    {
        $runner = new class implements TransactionRunnerInterface {
            public function run(callable $operation): mixed
            {
                throw new UniqueConstraintViolationException(new class('dup') extends Exception implements DriverException {
                    public function getSQLState(): string
                    {
                        return '23000';
                    }
                }, null);
            }
        };

        $this->expectExceptionMessage('A redirect already exists for "/old".');
        (new DoctrineUrlRedirectStorage($this->connection, runner: $runner))->save($this->redirect('/old', '/new'));
    }

    private function redirect(string $source, string $target, int $status = 301): UrlRedirect
    {
        return (new UrlRedirect())->setSourcePath($source)->setTargetUrl($target)->setStatusCode($status);
    }
}
