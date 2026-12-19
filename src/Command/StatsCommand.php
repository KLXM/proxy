<?php

namespace Klxm\Proxy\Command;

use Klxm\Proxy\Format;
use Klxm\Proxy\Sources;
use Klxm\Proxy\Store;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

use function count;

/** @internal */
#[AsCommand(name: 'proxy:stats', description: 'Lists the sources of the proxy with their cache size')]
final class StatsCommand extends AbstractCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $rows = [];
        foreach (Sources::all() as $source) {
            $s = Store::stats($source);
            $rows[] = [$source->name, $source->public ? 'browser' : 'server', $source->storage->value, (string) count($source->prefixes),
                (string) $s['files'], Format::bytes($s['bytes'], '.', ','), null === $s['oldest'] ? '-' : date('Y-m-d H:i', $s['oldest'])];
        }
        $io->table(['Source', 'Access', 'Storage', 'Prefixes', 'Files', 'Size', 'Oldest'], $rows);
        foreach (Sources::errors() as $error) {
            $io->warning($error);
        }

        return Command::SUCCESS;
    }
}
