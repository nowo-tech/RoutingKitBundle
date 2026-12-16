<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Console;

use Doctrine\DBAL\Connection;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineRoutePathStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineUrlRedirectStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function implode;
use function sprintf;

/**
 * One-off move to the Doctrine backend (since 1.21.0): copies the route paths and URL redirects of the JSON files into
 * the database tables, in one transaction (all rows or none). Idempotent: a row whose id, (route, locale) or source path
 * is already in the database is left as it is (replaced with `--overwrite`: the files win), so running it again copies
 * nothing and changes nothing. Rows keep their ids; hit counts are copied.
 *
 * Every run ends by publishing both shared version markers, also when nothing was copied: every worker then rebuilds
 * its routes and redirect map from the database on its next request. `--create-tables` tolerates another pod creating
 * the same tables at the same time.
 */
#[AsCommand(name: self::NAME, description: 'Copy the RoutingKit route paths and URL redirects from the JSON files into the database (idempotent).')]
final class CopyStorageToDatabaseCommand extends Command
{
    public const NAME = 'nowo:routing-kit:storage:copy-to-database';

    private readonly TransactionRunnerInterface $runner;

    public function __construct(
        private readonly RoutePathStorageInterface $sourcePaths,
        private readonly UrlRedirectStorageInterface $sourceRedirects,
        private readonly DoctrineRoutePathStorage $targetPaths,
        private readonly DoctrineUrlRedirectStorage $targetRedirects,
        private readonly RoutingKitSchema $schema,
        private readonly Connection $connection,
        private readonly SharedVersionMarkerInterface $versionMarker,
        ?TransactionRunnerInterface $runner = null,
    ) {
        parent::__construct();
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
    }

    protected function configure(): void
    {
        $this->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace the rows the target already has with the source rows (the source wins; the row version is bumped). Without it they are left as they are.');
        $this->addOption('create-tables', null, InputOption::VALUE_NONE, 'Create the missing tables first (hosts with migrations run doctrine:migrations:diff instead).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('create-tables') === true) {
            $created = $this->schema->createMissingTables($this->connection);
            $io->writeln($created === [] ? 'Tables: all present.' : sprintf('Tables created: %s.', implode(', ', $created)));
        }

        $overwrite = $input->getOption('overwrite') === true;
        /** @var array{array{int, int, int}, array{int, int, int}} $counts */
        $counts = $this->runner->run(fn (): array => [
            StorageCopier::copyPaths($this->sourcePaths, $this->targetPaths, $overwrite),
            StorageCopier::copyRedirects($this->sourceRedirects, $this->targetRedirects, $overwrite),
        ]);
        [$paths, $redirects] = $counts;
        $io->writeln(self::line('Route paths', $paths, 'database'));
        $io->writeln(self::line('URL redirects', $redirects, 'database'));

        // After the commit, on every run: workers that served an empty table while the copy ran pick the rows up.
        $this->versionMarker->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        $this->versionMarker->publish(SharedVersionMarkerInterface::URL_REDIRECTS);
        $io->writeln('Version markers published: every worker reloads the routes and redirects on its next request.');

        $io->success($paths[0] + $paths[1] + $redirects[0] + $redirects[1] > 0 ? 'Copied to the database.' : 'Nothing to copy: the database already holds every row.');

        return Command::SUCCESS;
    }

    /**
     * @param array{int, int, int} $counts copied, overwritten, skipped
     */
    public static function line(string $label, array $counts, string $target): string
    {
        return sprintf('%s: %d copied, %d overwritten, %d already in the %s.', $label, $counts[0], $counts[1], $counts[2], $target);
    }
}
