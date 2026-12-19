<?php

namespace Klxm\Proxy\Tests;

use Override;
use Redaxo\Core\Filesystem\DefaultPathProvider;

use function is_dir;
use function mkdir;
use function rtrim;

/** Paths of the core for tests without a REDAXO project: public, media and cache below one temporary directory. */
final class TestPathProvider extends DefaultPathProvider
{
    /** @param non-empty-string $root */
    public function __construct(
        public readonly string $root,
    ) {
        foreach (['public/media', 'public/assets', 'var/cache'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                mkdir($root . '/' . $dir, 0o777, true);
            }
        }
    }

    #[Override]
    public function base(string $file): string
    {
        return rtrim($this->root, '/') . '/' . $file;
    }

    #[Override]
    public function frontend(string $file): string
    {
        return $this->base('public/' . $file);
    }

    #[Override]
    public function media(string $file): string
    {
        return $this->frontend('media/' . $file);
    }

    #[Override]
    public function assets(string $file): string
    {
        return $this->frontend('assets/' . $file);
    }

    #[Override]
    public function addonAssets(string $addon, string $file): string
    {
        return $this->assets('addons/' . $addon . '/' . $file);
    }

    #[Override]
    public function cache(string $file): string
    {
        return $this->base('var/cache/' . $file);
    }

    #[Override]
    public function addonCache(string $addon, string $file): string
    {
        return $this->cache('addons/' . $addon . '/' . $file);
    }
}
