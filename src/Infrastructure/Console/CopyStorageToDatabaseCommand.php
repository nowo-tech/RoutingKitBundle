<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Console;

use Doctrine\DBAL\Connection;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineRoutePathStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineUrlRedirectStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function count;
use function implode;
use function sprintf;

/**
 * One-off move to the Doctrine backend (since 1.21.0): copies the route paths and URL redirects of the JSON files into
 * the database tables. Idempotent: a row whose id, (route, locale) or source path is already in the database is left as
 * it is, so running it again copies nothing and changes nothing. Rows keep their ids; hit counts are copied. When a row
 * was copied, the shared version markers move, so every worker rebuilds its routes on its next request.
 */
#[AsCommand(name: self::NAME, description: 'Copy the RoutingKit route paths and URL redirects from the JSON files into the database (idempotent).')]
final class CopyStorageToDatabaseCommand extends Command
{
    public const NAME = 'nowo:routing-kit:storage:copy-to-database';

    public function __construct(
        private readonly RoutePathStorageInterface $sourcePaths,
        private readonly UrlRedirectStorageInterface $sourceRedirects,
        private readonly DoctrineRoutePathStorage $targetPaths,
        private readonly DoctrineUrlRedirectStorage $targetRedirects,
        private readonly RoutingKitSchema $schema,
        private readonly Connection $connection,
        private readonly SharedVersionMarkerInterface $versionMarker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('create-tables', null, InputOption::VALUE_NONE, 'Create the missing tables first (hosts with migrations run doctrine:migrations:diff instead).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('create-tables') === true) {
            $created = $this->schema->createMissingTables($this->connection);
            $io->writeln($created === [] ? 'Tables: all present.' : sprintf('Tables created: %s.', implode(', ', $created)));
        }

        [$pathsCopied, $pathsSkipped] = $this->copyPaths();
        $io->writeln(sprintf('Route paths: %d copied, %d already in the database.', $pathsCopied, $pathsSkipped));

        [$redirectsCopied, $redirectsSkipped] = $this->copyRedirects();
        $io->writeln(sprintf('URL redirects: %d copied, %d already in the database.', $redirectsCopied, $redirectsSkipped));

        if ($pathsCopied > 0) {
            $this->versionMarker->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        }
        if ($redirectsCopied > 0) {
            $this->versionMarker->publish(SharedVersionMarkerInterface::URL_REDIRECTS);
        }

        $io->success($pathsCopied + $redirectsCopied > 0 ? 'Copied to the database.' : 'Nothing to copy: the database already holds every row.');

        return Command::SUCCESS;
    }

    /**
     * @return array{int, int}
     */
    private function copyPaths(): array
    {
        $rows   = $this->sourcePaths->all();
        $copied = 0;
        foreach ($rows as $definition) {
            if ($this->pathPresent($definition)) {
                continue;
            }
            $this->targetPaths->save($definition->withVersion(null));
            ++$copied;
        }

        return [$copied, count($rows) - $copied];
    }

    private function pathPresent(RoutePathDefinition $definition): bool
    {
        return ($definition->id !== null && $this->targetPaths->findById($definition->id) instanceof RoutePathDefinition)
            || $this->targetPaths->find($definition->routeName, $definition->locale) instanceof RoutePathDefinition;
    }

    /**
     * @return array{int, int}
     */
    private function copyRedirects(): array
    {
        $rows   = $this->sourceRedirects->all();
        $copied = 0;
        foreach ($rows as $redirect) {
            $id = $redirect->getId();
            if (($id !== null && $this->targetRedirects->findById($id) instanceof UrlRedirect)
                || $this->targetRedirects->findBySource($redirect->getSourcePath()) instanceof UrlRedirect) {
                continue;
            }
            // Inserted with its id, hit count and last hit.
            $this->targetRedirects->save($redirect->setVersion(null));
            ++$copied;
        }

        return [$copied, count($rows) - $copied];
    }
}
