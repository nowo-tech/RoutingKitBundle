<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Console;

use Nowo\RoutingKitBundle\Storage\FilesystemRoutePathStorage;
use Nowo\RoutingKitBundle\Storage\FilesystemUrlRedirectStorage;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The way back from the Doctrine backend (since 1.21.0): copies the route paths and URL redirects of the database into
 * the JSON files (`storage.paths_file`, `url_redirects.file`). Idempotent like the copy to the database: a row already
 * in the files (same id, (route, locale) or source path) is left as it is, or replaced with `--overwrite` (the database
 * wins). Run it, as the web-server user, before setting `storage.backend` back to `filesystem`.
 */
#[AsCommand(name: self::NAME, description: 'Copy the RoutingKit route paths and URL redirects from the database into the JSON files (idempotent).')]
final class CopyStorageToFilesystemCommand extends Command
{
    public const NAME = 'nowo:routing-kit:storage:copy-to-filesystem';

    public function __construct(
        private readonly RoutePathStorageInterface $sourcePaths,
        private readonly UrlRedirectStorageInterface $sourceRedirects,
        private readonly FilesystemRoutePathStorage $targetPaths,
        private readonly FilesystemUrlRedirectStorage $targetRedirects,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace the rows the target already has with the source rows (the source wins; the row version is bumped). Without it they are left as they are.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io        = new SymfonyStyle($input, $output);
        $overwrite = $input->getOption('overwrite') === true;

        $paths = StorageCopier::copyPaths($this->sourcePaths, $this->targetPaths, $overwrite);
        $io->writeln(CopyStorageToDatabaseCommand::line('Route paths', $paths, 'files'));

        $redirects = StorageCopier::copyRedirects($this->sourceRedirects, $this->targetRedirects, $overwrite);
        $io->writeln(CopyStorageToDatabaseCommand::line('URL redirects', $redirects, 'files'));

        $io->success($paths[0] + $paths[1] + $redirects[0] + $redirects[1] > 0 ? 'Copied to the JSON files.' : 'Nothing to copy: the files already hold every row.');

        return Command::SUCCESS;
    }
}
