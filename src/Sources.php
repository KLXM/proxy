<?php

namespace Klxm\Proxy;

use InvalidArgumentException;
use Klxm\Proxy\ExtensionPoint\ProxySourceConfig;
use Redaxo\Core\ClassDiscovery;
use Redaxo\Core\ExtensionPoint\Extension;
use Throwable;

use function sprintf;

/**
 * Registered sources: classes with #[AsProxySource] (class discovery of the core) and the built-in ones of this addon,
 * each passed through the extension point PROXY_SOURCE.
 *
 * @internal
 */
final class Sources
{
    /** @var array<string, Source>|null */
    private static ?array $sources = null;

    /** @var list<string> problems while registering (shown on the page System › Proxy) */
    private static array $errors = [];

    /** @return array<string, Source> */
    public static function all(): array
    {
        if (null !== self::$sources) {
            return self::$sources;
        }
        self::$sources = [];
        self::$errors = [];
        foreach (ClassDiscovery::getInstance()->discoverByAttribute(AsProxySource::class, ProxySource::class) as $class => $attribute) {
            try {
                self::add($attribute->name, $attribute->label, new $class(), Builtin\VideoStills::class === $class ? Source::ORIGIN_BUILTIN : Source::ORIGIN_CODE);
            } catch (Throwable $e) {
                self::$errors[] = sprintf('%s: %s', $class, $e->getMessage());
            }
        }
        $sources = self::$sources ?? [];
        ksort($sources);

        return self::$sources = $sources;
    }

    public static function get(string $name): ?Source
    {
        return self::all()[$name] ?? null;
    }

    /** First source whose prefixes allow the URL (sources in alphabetical order) */
    public static function forUrl(string $url): ?Source
    {
        foreach (self::all() as $source) {
            if ($source->allows($url)) {
                return $source;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function errors(): array
    {
        self::all();

        return self::$errors;
    }

    /**
     * Register a source without the class discovery – only for tests; sources are registered with #[AsProxySource].
     *
     * @internal
     */
    public static function register(string $name, ProxySource $source, string $label = ''): void
    {
        self::all();
        self::add($name, $label, $source, Source::ORIGIN_CODE);
        $sources = self::$sources ?? [];
        ksort($sources);
        self::$sources = $sources;
    }

    /** @internal forget the registered sources (tests) */
    public static function reset(): void
    {
        self::$sources = [];
        self::$errors = [];
    }

    private static function add(string $name, string $label, ProxySource $definition, string $origin): void
    {
        if (!Source::validName($name)) {
            throw new InvalidArgumentException(sprintf('Invalid proxy source name "%s" (a-z, 0-9, "_", "-", at most 40 characters).', $name));
        }
        if (isset(self::$sources[$name])) {
            throw new InvalidArgumentException(sprintf('The proxy source "%s" is registered twice.', $name));
        }
        $builder = new ProxySourceBuilder();
        $definition->configure($builder);
        Extension::dispatch(new ProxySourceConfig($name, $builder));
        self::$sources[$name] = $builder->build($name, $label, $origin);
    }
}
