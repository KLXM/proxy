<?php

namespace Klxm\Proxy\Command;

use Klxm\Proxy\Format;
use Klxm\Proxy\Proxy;
use Klxm\Proxy\Sources;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal */
#[AsCommand(name: 'proxy:clean', description: 'Cleans up the proxy cache (old entries, size limit) or deletes it with --all')]
final class CleanCommand extends AbstractCommand
{
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Name of the source (default: all sources)')] ?string $source = null,
        #[Option('Delete the whole cache of the source(s)')] bool $all = false,
    ): int {
        if (null !== $source && null === Sources::get($source)) {
            $io->error('Unknown proxy source "' . $source . '". Sources: ' . implode(', ', Proxy::sources()));

            return Command::FAILURE;
        }
        if ($all) {
            if (!Proxy::clear($source)) {
                $io->error('The proxy cache could not be deleted completely.');

                return Command::FAILURE;
            }
            $io->success('Proxy cache deleted.');

            return Command::SUCCESS;
        }
        $d = Proxy::clean($source);
        $io->success($d['files'] . ' entries deleted (' . Format::bytes($d['bytes'], '.', ',') . ').');

        return Command::SUCCESS;
    }
}
