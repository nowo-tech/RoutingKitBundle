<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Infrastructure\Doctrine;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\ExactCollation;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use PHPUnit\Framework\TestCase;

final class ExactCollationTest extends TestCase
{
    public function testBinaryCollationPerPlatform(): void
    {
        self::assertSame(ExactCollation::MARIADB_NOPAD, ExactCollation::columnOptions(new MariaDBPlatform())['platformOptions']['collation'] ?? null);
        self::assertSame(ExactCollation::MYSQL_NOPAD, ExactCollation::columnOptions(new MySQL80Platform())['platformOptions']['collation'] ?? null);
        self::assertSame(ExactCollation::MYSQL_PAD_FALLBACK, ExactCollation::columnOptions(new MySQLPlatform())['platformOptions']['collation'] ?? null);
        self::assertSame([], ExactCollation::columnOptions(new PostgreSQLPlatform()));
        self::assertSame([], ExactCollation::columnOptions(new SQLitePlatform()));
        self::assertSame([], ExactCollation::columnOptions(null));
    }

    public function testKeyColumnsOfTheSchemaAreBinaryOnMySql(): void
    {
        $schema = new Schema();
        (new RoutingKitSchema('app_'))->defineSchema($schema, new MySQL80Platform());

        self::assertTrue($schema->hasTable('app_routing_kit_path'));
        self::assertSame(ExactCollation::MYSQL_NOPAD, $schema->getTable('app_routing_kit_redirect')->getColumn('source_path')->getPlatformOption('collation'));
        self::assertSame(ExactCollation::MYSQL_NOPAD, $schema->getTable('app_routing_kit_path')->getColumn('route_name')->getPlatformOption('collation'));
        self::assertSame(['app_routing_kit_path', 'app_routing_kit_redirect', 'app_routing_kit_version'], (new RoutingKitSchema('app_'))->tables());
    }
}
