<?php

namespace SilverStripe\CMS\Tests\Controllers\CMSMainTest;

use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class LinkWithSearchExtension extends Extension implements TestOnly
{
    protected function updateLinkWithSearch(string &$link): void
    {
        $link = Controller::join_links($link, '?Scope=12');
    }
}
