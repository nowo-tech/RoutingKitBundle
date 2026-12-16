<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\DependencyInjection\Compiler;

use Nowo\RoutingKitBundle\DependencyInjection\Compiler\CopyCommandsPass;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToDatabaseCommand;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToFilesystemCommand;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class CopyCommandsPassTest extends TestCase
{
    public function testBothCommandsAreRemovedWhenTheConnectionIsMissing(): void
    {
        $container = $this->container();

        (new CopyCommandsPass())->process($container);

        self::assertFalse($container->hasDefinition(CopyStorageToDatabaseCommand::class));
        self::assertFalse($container->hasDefinition(CopyStorageToFilesystemCommand::class));
        self::assertTrue($container->hasDefinition('app.untagged'));
    }

    public function testBothCommandsStayWithTheConnection(): void
    {
        $container = $this->container();
        $container->setDefinition('doctrine.dbal.routing_connection', new Definition(stdClass::class));

        (new CopyCommandsPass())->process($container);

        self::assertTrue($container->hasDefinition(CopyStorageToDatabaseCommand::class));
        self::assertTrue($container->hasDefinition(CopyStorageToFilesystemCommand::class));
    }

    public function testATagWithoutAConnectionRemovesTheCommand(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(CopyStorageToDatabaseCommand::class, (new Definition(CopyStorageToDatabaseCommand::class))->addTag(CopyCommandsPass::TAG));

        (new CopyCommandsPass())->process($container);

        self::assertFalse($container->hasDefinition(CopyStorageToDatabaseCommand::class));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach ([CopyStorageToDatabaseCommand::class, CopyStorageToFilesystemCommand::class] as $command) {
            $container->setDefinition($command, (new Definition($command))->addTag(CopyCommandsPass::TAG, ['connection' => 'doctrine.dbal.routing_connection']));
        }
        $container->setDefinition('app.untagged', new Definition(stdClass::class));

        return $container;
    }
}
