<?php

namespace Klxm\Proxy;

use Override;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Backend\Controller;
use Redaxo\Core\Backend\Page;
use Redaxo\Core\Translation\I18n;

/**
 * Central proxy for external resources (map tiles, fonts, stills, APIs): addons register sources with #[AsProxySource],
 * the overview is a subpage of System (admins).
 */
final class ProxyAddon extends Addon
{
    #[Override]
    public function getPages(): iterable
    {
        Controller::getPageObject('system')?->addSubpage(
            new Page('proxy', I18n::msg('proxy_title'))->setSubPath($this->getPath('pages/system.proxy.php')),
        );

        return [];
    }
}
