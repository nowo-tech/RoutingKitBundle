<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchemaListener;
use PHPUnit\Framework\TestCase;

final class RoutingKitSchemaListenerTest extends TestCase
{
    public function testAddsTheTablesToTheSchemaOfTheConfiguredConnectionOnly(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $listener = new RoutingKitSchemaListener(new RoutingKitSchema(), $connection);

        $other = $this->createMock(EntityManagerInterface::class);
        $other->method('getConnection')->willReturn($this->createMock(Connection::class));
        $schema = new Schema();
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($other, $schema));
        self::assertFalse($schema->hasTable('routing_kit_path'), 'Another entity manager: untouched.');

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($manager, $schema));
        self::assertTrue($schema->hasTable('routing_kit_path'));
        self::assertTrue($schema->hasTable('routing_kit_redirect'));
        self::assertTrue($schema->hasTable('routing_kit_version'));
    }
}
