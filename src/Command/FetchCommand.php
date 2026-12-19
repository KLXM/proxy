<?php

namespace Klxm\Proxy\Command;

use Klxm\Proxy\Format;
use Klxm\Proxy\Proxy;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal */
#[AsCommand(name: 'proxy:fetch', description: 'Fetches a URL through the proxy (which source allows it, answer from the cache or the upstream)')]
final class FetchCommand extends AbstractCommand
{
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('External URL')] string $url,
        #[Argument('Name of the source (default: the first source that allows the URL)')] ?string $source = null,
    ): int {
        $source ??= Proxy::sourceFor($url);
        if (null === $source || !Proxy::allows($url, $source)) {
            $io->error('No proxy source allows this URL.');

            return Command::FAILURE;
        }
        $result = Proxy::get($url, $source);
        if (null === $result) {
            $io->error('Source "' . $source . '": the upstream did not answer with a usable result.');

            return Command::FAILURE;
        }
        $io->definitionList(
            ['Source' => $source],
            ['Type' => $result->contentType],
            ['Size' => Format::bytes((int) @filesize($result->file), '.', ',')],
            ['State' => $result->cached ? 'from the cache' : ($result->fresh ? 'fetched' : 'expired copy (upstream failed)')],
        );

        return Command::SUCCESS;
    }
}
