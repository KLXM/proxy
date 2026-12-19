<?php

namespace Klxm\Proxy;

/** Where a source keeps its answers */
enum Storage: string
{
    /** Cache folder of the addon: emptied by cache:clear and deploys – fine for answers that are quickly fetched again */
    case Cache = 'cache';
    /** Data folder of the addon: survives cache:clear – for pre-filled content (e.g. map tiles of an area) */
    case Data = 'data';
}
