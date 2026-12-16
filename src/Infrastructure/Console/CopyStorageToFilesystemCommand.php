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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * The way back from the Doctrine backend (since 1.21.0): copies the route paths and URL redirects of the database into
 * the JSON files (`storage.paths_file`, `url_redirects.file`). Idempotent like the copy to the database: a row already
 * in the files (same id, (route, locale) or source path) is left as it is. Run it before setting `storage.backend`
 * back to `filesystem`.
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

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        [$pathsCopied, $pathsSkipped] = StorageCopier::copyPaths($this->sourcePaths, $this->targetPaths);
        $io->writeln(sprintf('Route paths: %d copied, %d already in the files.', $pathsCopied, $pathsSkipped));

        [$redirectsCopied, $redirectsSkipped] = StorageCopier::copyRedirects($this->sourceRedirects, $this->targetRedirects);
        $io->writeln(sprintf('URL redirects: %d copied, %d already in the files.', $redirectsCopied, $redirectsSkipped));

        $io->success($pathsCopied + $redirectsCopied > 0 ? 'Copied to the JSON files.' : 'Nothing to copy: the files already hold every row.');

        return Command::SUCCESS;
    }
}
