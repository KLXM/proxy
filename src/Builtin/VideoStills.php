<?php

namespace Klxm\Proxy\Builtin;

use Klxm\Proxy\AsProxySource;
use Klxm\Proxy\ProxySource;
use Klxm\Proxy\ProxySourceBuilder;
use Override;
use Redaxo\Core\Translation\I18n;

/**
 * Stills and oEmbed data of YouTube and Vimeo for the server – shared by all addons that show a still instead of the
 * player (video player, consent placeholders, editor), so every still is fetched once.
 *
 *     Proxy::get('https://i.ytimg.com/vi/<id>/hqdefault.jpg')?->body()
 *
 * @internal
 */
#[AsProxySource('video', label: 'YouTube / Vimeo')]
final class VideoStills implements ProxySource
{
    #[Override]
    public function configure(ProxySourceBuilder $s): void
    {
        $s->allow(
            'https://i.ytimg.com/vi/',
            'https://www.youtube.com/oembed',
            'https://vimeo.com/api/oembed.json',
            'https://i.vimeocdn.com/video/',
        )
            ->serverOnly()
            ->types('image/jpeg', 'image/webp', 'image/png', 'application/json')
            ->maxBytes(3 * 1024 * 1024)
            ->ttl(7 * 86400)
            ->maxAge(30)
            ->maxSize(200)
            ->missTtl(86400)
            ->description(I18n::msg('proxy_source_video'));
    }
}
